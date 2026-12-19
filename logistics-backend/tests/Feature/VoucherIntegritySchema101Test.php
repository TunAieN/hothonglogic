<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class VoucherIntegritySchema101Test extends TestCase
{
    public function test_exact_voucher_integrity_101(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $db = DB::getFacadeRoot();
        $c = $db->connection();
        $who = $c->selectOne('SELECT DATABASE() db, @@port port, CURRENT_USER() account, @@foreign_key_checks fk');
        $this->assertSame(['logistics_system_test',3311,'viettrung_qa_runner@127.0.0.1',1],
            [$who->db,(int)$who->port,$who->account,(int)$who->fk]);
        $path = base_path('database/migrations/2026_12_17_000101_guard_current_shipping_voucher.php');
        $prefix = 'q101_'.bin2hex(random_bytes(3)).'_';
        $tables = ['payment_vouchers','vn_packages','payment_voucher_packages','payment_transactions'];
        $proxy = new class($c,$prefix,$tables) {
            public function __construct(private $c, private $prefix, private $tables) {}
            public function __call($method,$args) {
                if ($method === 'getDriverName') return $this->c->getDriverName();
                $sql = preg_replace_callback('/\b(payment_vouchers|vn_packages|payment_voucher_packages|payment_transactions|pv101_\w*)\b/',
                    fn($m) => $this->prefix.$m[1], $args[0]);
                $sql = str_replace('LEFT(trigger_name,6)', 'LEFT(trigger_name,'.(6+strlen($this->prefix)).')', $sql);
                return $this->c->$method($sql);
            }
        };
        $fingerprint = function () use ($c,$tables) {
            $h = hash_init('sha256');
            foreach ([...$tables,'migrations'] as $table) {
                foreach ($c->table($table)->orderBy('id')->cursor() as $row) hash_update($h,serialize($row));
            }
            return hash_final($h);
        };
        $before = $fingerprint();
        $m = require $path;
        $created = [];
        try {
            DB::swap($proxy);
            foreach ([
                'payment_vouchers'=>'id BIGINT PRIMARY KEY, voucher_type VARCHAR(30), status VARCHAR(30), cancelled_at DATETIME, paid_amount INT NOT NULL DEFAULT 0',
                'vn_packages'=>'id BIGINT PRIMARY KEY, payment_voucher_id BIGINT, payment_status VARCHAR(30)',
                'payment_voucher_packages'=>'id BIGINT PRIMARY KEY, payment_voucher_id BIGINT NOT NULL, vn_package_id BIGINT NOT NULL, UNIQUE(payment_voucher_id,vn_package_id), FOREIGN KEY(payment_voucher_id) REFERENCES payment_vouchers(id) ON DELETE CASCADE, FOREIGN KEY(vn_package_id) REFERENCES vn_packages(id) ON DELETE RESTRICT',
                'payment_transactions'=>'id BIGINT PRIMARY KEY, payment_voucher_id BIGINT, status VARCHAR(30)',
            ] as $name=>$cols) {
                $proxy->statement("CREATE TABLE $name ($cols) ENGINE=InnoDB");
                $created[] = $name;
            }
            $proxy->statement("INSERT INTO payment_vouchers VALUES(1,'shipping','waiting_payment',NULL,0),(2,'shipping','waiting_payment',NULL,0)");
            $proxy->statement("INSERT INTO vn_packages VALUES(1,NULL,'unpaid')");
            $m->up();
            $this->assertSame(7,(int)$c->selectOne('SELECT count(*) n FROM information_schema.triggers WHERE trigger_schema=database() AND LEFT(trigger_name,?)=?',[strlen($prefix),$prefix])->n);
            $proxy->statement('INSERT INTO payment_voucher_packages VALUES(1,1,1)');
            foreach (['INSERT INTO payment_voucher_packages VALUES(2,2,1)'=>1644,
                      'DELETE FROM payment_vouchers WHERE id=1'=>1644,
                      'DELETE FROM vn_packages WHERE id=1'=>1451] as $sql=>$errno) {
                try { $proxy->statement($sql); $this->fail($sql); }
                catch (\Illuminate\Database\QueryException $e) { $this->assertSame($errno,$e->errorInfo[1]); }
            }
            $proxy->statement("UPDATE payment_vouchers SET status='cancelled',cancelled_at=NOW() WHERE id=1");
            $proxy->statement('INSERT INTO payment_voucher_packages VALUES(2,2,1)');
            $this->assertSame([], $m->preflight());
            $m->down();
            $this->assertSame(0,(int)$c->selectOne('SELECT count(*) n FROM information_schema.triggers WHERE trigger_schema=database() AND LEFT(trigger_name,?)=?',[strlen($prefix),$prefix])->n);
            $this->assertSame(2,(int)$proxy->selectOne('SELECT count(*) n FROM payment_voucher_packages')->n);
            $m->up();
            $this->assertSame(2,(int)$proxy->selectOne('SELECT payment_voucher_id FROM vn_packages')->payment_voucher_id);
            $m->down();
        } finally {
            DB::swap($db);
            if (in_array('vn_packages',$created,true) && $c->selectOne('SELECT 1 FROM information_schema.referential_constraints WHERE constraint_schema=database() AND table_name=? AND constraint_name=?',[$prefix.'vn_packages',$prefix.'pv101_detail'])) {
                $c->statement("ALTER TABLE {$prefix}vn_packages DROP FOREIGN KEY {$prefix}pv101_detail");
            }
            foreach (array_reverse($created) as $name) $c->statement("DROP TABLE {$prefix}{$name}");
        }
        $after = $fingerprint();
        $this->assertSame($before,$after);
        if ($dir = getenv('SCHEMA101_EVIDENCE_DIR')) {
            $this->assertSame(realpath(base_path('../artifacts/development-workflow')),dirname(realpath($dir)));
            $data = ['account'=>$who->account,'port'=>(int)$who->port,'database'=>$who->db,
                'migration_sha256'=>hash_file('sha256',$path),'test_sha256'=>hash_file('sha256',__FILE__),
                'scratch_prefix'=>$prefix,'generated_ns'=>(int)(microtime(true)*1e9),
                'checks'=>['triggers'=>7,'blocked'=>3,'history'=>2,'current'=>2,'rollback'=>true],
                'before'=>$before,'after'=>$after];
            $this->assertNotFalse(file_put_contents($dir.'/'.$prefix.'checks.json',json_encode($data,JSON_THROW_ON_ERROR)));
        }
    }
}
