<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const RESTRICT_FK = 'invoices_voucher_restrict_fk';

    // DDL is applied with application writers drained. Encode the predecessor
    // in the new constraint name so down() can restore the exact old policy.
    private const LEGACY = [
        'invoices_payment_voucher_id_foreign' => 'invoices_voucher_restrict_from_019_fk',
        'invoices_payment_voucher_v2_fk' => 'invoices_voucher_restrict_from_046_fk',
    ];

    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        if (DB::getDriverName() !== 'mysql' || (int) DB::selectOne('SELECT @@foreign_key_checks AS enabled')->enabled !== 1) {
            throw new RuntimeException('Migration 000103 requires MySQL with foreign key checks enabled.');
        }

        $unique = DB::selectOne("SELECT index_name FROM information_schema.statistics
            WHERE table_schema=DATABASE() AND table_name='invoices' AND non_unique=0
            GROUP BY index_name HAVING COUNT(*)=1 AND MAX(column_name)='payment_voucher_id'
            AND MAX(sub_part) IS NULL");
        if (! $unique) {
            throw new RuntimeException('Migration 000103 requires one unique index on invoices.payment_voucher_id.');
        }
        if (DB::selectOne('SELECT i.id FROM invoices i LEFT JOIN payment_vouchers v ON v.id=i.payment_voucher_id
            WHERE i.payment_voucher_id IS NOT NULL AND v.id IS NULL LIMIT 1')) {
            throw new RuntimeException('Migration 000103 found an invoice with a missing payment voucher.');
        }

        $keys = $this->voucherKeys();
        if (! $keys) {
            $this->add(self::RESTRICT_FK, 'RESTRICT', 'RESTRICT');
            return;
        }
        if (count($keys) !== 1 || ! $this->validTarget($keys[0])) {
            throw new RuntimeException('Migration 000103 found an unexpected invoice foreign key.');
        }
        $old = $keys[0];
        if (in_array($old->delete_rule, ['RESTRICT', 'NO ACTION'], true)
            && in_array($old->update_rule, ['RESTRICT', 'NO ACTION'], true)) {
            return;
        }
        if (! isset(self::LEGACY[$old->constraint_name])
            || $old->delete_rule !== 'SET NULL' || $old->update_rule !== 'NO ACTION') {
            throw new RuntimeException('Migration 000103 cannot replace this legacy foreign key safely.');
        }
        $new = self::LEGACY[$old->constraint_name];
        $this->add($new, 'RESTRICT', 'RESTRICT');
        try {
            $this->drop($old->constraint_name);
        } catch (Throwable $error) {
            $this->drop($new);
            throw $error;
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        foreach ($this->voucherKeys() as $row) {
            if ($row->constraint_name === self::RESTRICT_FK) {
                $this->drop(self::RESTRICT_FK);
                return;
            }
            $legacy = array_search($row->constraint_name, self::LEGACY, true);
            if ($legacy !== false) {
                $this->add($legacy, 'SET NULL', 'NO ACTION');
                try {
                    $this->drop($row->constraint_name);
                } catch (Throwable $error) {
                    $this->drop($legacy);
                    throw $error;
                }
                return;
            }
        }
    }

    private function voucherKeys(): array
    {
        return DB::select("SELECT k.constraint_name AS constraint_name, k.referenced_table_name AS target,
                k.referenced_column_name AS target_column, k.referenced_table_schema=DATABASE() AS local_target,
                r.delete_rule AS delete_rule, r.update_rule AS update_rule,
                (SELECT COUNT(*) FROM information_schema.key_column_usage j
                    WHERE j.constraint_schema=k.constraint_schema AND j.table_name=k.table_name
                    AND j.constraint_name=k.constraint_name) AS column_count
            FROM information_schema.key_column_usage k
            JOIN information_schema.referential_constraints r ON r.constraint_schema=k.constraint_schema
                AND r.table_name=k.table_name AND r.constraint_name=k.constraint_name
            WHERE k.table_schema=DATABASE() AND k.table_name='invoices' AND k.column_name='payment_voucher_id'
                AND k.referenced_table_name IS NOT NULL");
    }

    private function validTarget(object $row): bool
    {
        return $row->target === 'payment_vouchers' && $row->target_column === 'id'
            && (int) $row->local_target === 1 && (int) $row->column_count === 1;
    }

    private function add(string $name, string $delete, string $update): void
    {
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT `$name` FOREIGN KEY (payment_voucher_id)
            REFERENCES payment_vouchers (id) ON DELETE $delete ON UPDATE $update");
    }

    private function drop(string $name): void
    {
        DB::statement("ALTER TABLE invoices DROP FOREIGN KEY `$name`");
    }
};
