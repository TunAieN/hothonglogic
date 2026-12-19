<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function preflight(): array
    {
        $errors = [];
        foreach ([
            'detail' => "SELECT p.id,p.vn_package_id,p.payment_voucher_id FROM payment_voucher_packages p
                LEFT JOIN vn_packages n ON n.id=p.vn_package_id LEFT JOIN payment_vouchers v ON v.id=p.payment_voucher_id
                WHERE n.id IS NULL OR v.id IS NULL OR v.voucher_type<>'shipping'
                OR (v.status='cancelled')<>(v.cancelled_at IS NOT NULL)
                OR (v.status<>'cancelled' AND NOT(n.payment_voucher_id <=> v.id))",
            'pointer' => "SELECT n.id,n.payment_voucher_id FROM vn_packages n
                LEFT JOIN payment_vouchers v ON v.id=n.payment_voucher_id
                LEFT JOIN payment_voucher_packages p ON p.vn_package_id=n.id AND p.payment_voucher_id=v.id
                WHERE (n.payment_voucher_id IS NOT NULL AND (p.id IS NULL OR v.status='cancelled'
                OR v.cancelled_at IS NOT NULL OR v.voucher_type<>'shipping'
                OR (v.status='paid')<>(COALESCE(n.payment_status,'')='paid')))
                OR (n.payment_voucher_id IS NULL AND n.payment_status='paid')",
            'multiple' => "SELECT p.vn_package_id,GROUP_CONCAT(p.id) ids FROM payment_voucher_packages p
                JOIN payment_vouchers v ON v.id=p.payment_voucher_id WHERE v.status<>'cancelled'
                GROUP BY p.vn_package_id HAVING COUNT(*)>1",
            'duplicate' => "SELECT vn_package_id,payment_voucher_id,GROUP_CONCAT(id) ids
                FROM payment_voucher_packages GROUP BY vn_package_id,payment_voucher_id HAVING COUNT(*)>1",
        ] as $key => $sql) {
            if ($rows = DB::select($sql)) $errors[$key] = $rows;
        }

        return $errors;
    }

    private function guards(): array
    {
        return [
            // A current, locking UPDATE serializes even two writers using distinct UUIDs.
            'claim' => <<<'SQL'
AFTER INSERT ON payment_voucher_packages FOR EACH ROW
BEGIN
    UPDATE vn_packages SET payment_voucher_id=NEW.payment_voucher_id
      WHERE id=NEW.vn_package_id AND payment_voucher_id IS NULL;
    IF ROW_COUNT()<>1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='PV101_ALREADY_CLAIMED';
    END IF;
END
SQL,
            'pointer' => <<<'SQL'
BEFORE UPDATE ON vn_packages FOR EACH ROW
BEGIN
    IF NOT (NEW.payment_voucher_id <=> OLD.payment_voucher_id) THEN
        IF OLD.payment_voucher_id IS NOT NULL AND
            (NEW.payment_voucher_id IS NOT NULL OR NOT EXISTS (
                SELECT 1 FROM payment_vouchers WHERE id=OLD.payment_voucher_id
                AND status='cancelled' AND cancelled_at IS NOT NULL
            )) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='PV101_RELEASE_REQUIRES_CANCEL';
        END IF;
        IF NEW.payment_voucher_id IS NOT NULL AND NOT EXISTS (
            SELECT 1 FROM payment_vouchers WHERE id=NEW.payment_voucher_id
            AND voucher_type='shipping' AND status<>'cancelled' AND cancelled_at IS NULL FOR SHARE
        ) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='PV101_INVALID_POINTER';
        END IF;
    END IF;
END
SQL,
            'immutable' => <<<'SQL'
BEFORE UPDATE ON payment_voucher_packages FOR EACH ROW
BEGIN
    IF NEW.payment_voucher_id<>OLD.payment_voucher_id OR NEW.vn_package_id<>OLD.vn_package_id OR NEW.id<>OLD.id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='PV101_IMMUTABLE_PAIR';
    END IF;
END
SQL,
            'history' => "BEFORE DELETE ON payment_voucher_packages FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='PV101_KEEP_HISTORY'",
            'parent' => <<<'SQL'
BEFORE DELETE ON payment_vouchers FOR EACH ROW
BEGIN
    IF OLD.voucher_type='shipping' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='PV101_KEEP_VOUCHER';
    END IF;
END
SQL,
            'transition' => <<<'SQL'
BEFORE UPDATE ON payment_vouchers FOR EACH ROW
BEGIN
    IF OLD.voucher_type='shipping' AND (
        NEW.voucher_type<>OLD.voucher_type OR NEW.id<>OLD.id
        OR (NEW.status='cancelled')<>(NEW.cancelled_at IS NOT NULL)
        OR (OLD.status='cancelled' AND NEW.status<>'cancelled')
        OR (NEW.status='cancelled' AND OLD.status<>'cancelled' AND (
            OLD.status NOT IN ('waiting_payment','partial_paid')
            OR OLD.paid_amount<>0 OR NEW.paid_amount<>0
            OR EXISTS (SELECT 1 FROM payment_transactions
                WHERE payment_voucher_id=OLD.id AND status='confirmed' FOR SHARE)
        ))
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='PV101_INVALID_TRANSITION';
    END IF;
END
SQL,
            'release' => <<<'SQL'
AFTER UPDATE ON payment_vouchers FOR EACH ROW
BEGIN
    IF NEW.voucher_type='shipping' AND NEW.status='cancelled' AND OLD.status<>'cancelled' THEN
        UPDATE vn_packages SET payment_voucher_id=NULL WHERE payment_voucher_id=NEW.id;
    END IF;
END
SQL,
        ];
    }

    // Quiesce writers before preflight. MySQL DDL commits independently.
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') return;
        if (DB::getDriverName() !== 'mysql') throw new RuntimeException('PV101 requires MySQL 8');
        if ($errors = $this->preflight()) throw new RuntimeException('PV101 '.json_encode($errors, JSON_THROW_ON_ERROR));
        if (DB::selectOne("SELECT 1 FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND LEFT(trigger_name,6)='pv101_'")
            || DB::selectOne("SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='vn_packages' AND index_name='pv101_pair'")) {
            throw new RuntimeException('Inspect previous PV101 DDL');
        }
        $existing = DB::selectOne("SELECT 1 FROM information_schema.key_column_usage
            WHERE table_schema=DATABASE() AND table_name='vn_packages' AND column_name='payment_voucher_id'
            AND referenced_table_name='payment_vouchers' AND referenced_column_name='id'");
        $direct = $existing ? '' : ', ADD CONSTRAINT pv101_voucher FOREIGN KEY (payment_voucher_id) REFERENCES payment_vouchers(id) ON DELETE RESTRICT';
        DB::statement("ALTER TABLE vn_packages ADD INDEX pv101_pair (payment_voucher_id,id),
            ADD CONSTRAINT pv101_detail FOREIGN KEY (payment_voucher_id,id)
            REFERENCES payment_voucher_packages(payment_voucher_id,vn_package_id) ON DELETE RESTRICT".$direct);
        foreach ($this->guards() as $name => $definition) {
            DB::unprepared("CREATE TRIGGER pv101_{$name} ".$definition);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') return;
        foreach (array_reverse(array_keys($this->guards())) as $name) {
            DB::unprepared("DROP TRIGGER IF EXISTS pv101_{$name}");
        }
        $direct = DB::selectOne("SELECT 1 FROM information_schema.referential_constraints
            WHERE constraint_schema=DATABASE() AND table_name='vn_packages' AND constraint_name='pv101_voucher'")
            ? 'DROP FOREIGN KEY pv101_voucher, ' : '';
        DB::statement("ALTER TABLE vn_packages ".$direct."DROP FOREIGN KEY pv101_detail, DROP INDEX pv101_pair");
    }
};
