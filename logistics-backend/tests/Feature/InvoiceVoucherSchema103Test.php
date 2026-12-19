<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class InvoiceVoucherSchema103Test extends TestCase
{
    public function test_exact_invoice_voucher_constraint_and_reversible_legacy_transition(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $manager = DB::getFacadeRoot();
        $db = $manager->connection();
        $prefix = 'q103_'.bin2hex(random_bytes(4)).'_';
        $parent = $prefix.'payment_vouchers';
        $child = $prefix.'invoices';
        $legacy = 'invoices_payment_voucher_id_foreign';
        $proxy = new class($db, $prefix) {
            public function __construct(private $db, private string $prefix) {}
            public function __call(string $method, array $args): mixed
            {
                if (isset($args[0]) && is_string($args[0])) {
                    $args[0] = preg_replace(
                        '/\b(invoices|payment_vouchers|invoices_(?:payment_voucher_id_foreign|payment_voucher_v2_fk|voucher_restrict(?:_from_0(?:19|46))?_fk))\b/',
                        $this->prefix.'$1',
                        $args[0],
                    );
                }
                $result = $this->db->$method(...$args);
                if (is_array($result)) {
                    foreach ($result as $row) {
                        foreach (['constraint_name', 'target'] as $field) {
                            if (isset($row->$field) && str_starts_with($row->$field, $this->prefix)) {
                                $row->$field = substr($row->$field, strlen($this->prefix));
                            }
                        }
                    }
                }
                return $result;
            }
        };
        $migration = require database_path('migrations/2026_12_18_000103_restrict_invoice_voucher_reference.php');
        $this->assertSame(1, (int) $db->selectOne('SELECT @@foreign_key_checks enabled')->enabled);
        $db->statement("CREATE TABLE $parent (id BIGINT PRIMARY KEY) ENGINE=InnoDB");
        try {
            $db->statement("CREATE TABLE $child (id BIGINT PRIMARY KEY, payment_voucher_id BIGINT NULL UNIQUE) ENGINE=InnoDB");
            $db->statement("INSERT INTO $parent VALUES (1),(2),(3)");
            $db->statement("INSERT INTO $child VALUES (1,1),(2,NULL),(3,NULL),(4,99)");
            DB::swap($proxy);
            try {
                $migration->up();
                $this->fail('Orphan must fail preflight');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('missing payment voucher', $error->getMessage());
            }
            $db->statement("DELETE FROM $child WHERE id=4");
            $before = $db->select("SELECT * FROM $child ORDER BY id");
            $migration->up();
            $this->assertEquals($before, $db->select("SELECT * FROM $child ORDER BY id"));
            $db->statement("INSERT INTO $child VALUES (4,2)");
            $this->assertSame(4, (int) $db->selectOne("SELECT COUNT(*) n FROM $child")->n);
            foreach ([
                "INSERT INTO $child VALUES (5,99)" => 1452,
                "INSERT INTO $child VALUES (5,2)" => 1062,
                "DELETE FROM $parent WHERE id=2" => 1451,
                "UPDATE $parent SET id=20 WHERE id=2" => 1451,
            ] as $sql => $code) {
                try {
                    $db->statement($sql);
                    $this->fail($sql);
                } catch (QueryException $error) {
                    $this->assertSame($code, $error->errorInfo[1]);
                }
            }
            $db->statement("DELETE FROM $child WHERE id=4");
            $migration->down();
            $this->assertEquals($before, $db->select("SELECT * FROM $child ORDER BY id"));
            $this->assertStringNotContainsString('FOREIGN KEY', (array_values((array) $db->selectOne("SHOW CREATE TABLE $child")))[1]);

            $proxy->statement("ALTER TABLE invoices ADD CONSTRAINT $legacy FOREIGN KEY (payment_voucher_id)
                REFERENCES payment_vouchers (id) ON DELETE SET NULL ON UPDATE NO ACTION");
            $migration->up();
            $ddl = (array_values((array) $db->selectOne("SHOW CREATE TABLE $child")))[1];
            $this->assertStringContainsString('invoices_voucher_restrict_from_019_fk', $ddl);
            $this->assertStringNotContainsString('SET NULL', $ddl);
            $migration->down();
            $ddl = (array_values((array) $db->selectOne("SHOW CREATE TABLE $child")))[1];
            $this->assertStringContainsString($legacy, $ddl);
            $this->assertStringContainsString('ON DELETE SET NULL', $ddl);
            $this->assertEquals($before, $db->select("SELECT * FROM $child ORDER BY id"));
        } finally {
            DB::swap($manager);
            $db->statement("DROP TABLE IF EXISTS $child");
            $db->statement("DROP TABLE $parent");
        }
    }
}
