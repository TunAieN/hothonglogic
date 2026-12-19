<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class VietnamPackageSource102Test extends TestCase
{
    public function test_source_constraints_reject_invalid_writes_and_rollback_cleanly(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $manager = DB::getFacadeRoot();
        $db = $manager->connection();
        $prefix = 'q102_'.bin2hex(random_bytes(4)).'_';
        $proxy = new class($db, $prefix) {
            public function __construct(private $db, private string $prefix) {}
            public function __call(string $method, array $args): mixed
            {
                if (isset($args[0]) && is_string($args[0])) {
                    $args[0] = preg_replace('/\b(vn_packages|vn_packages_received_requires_source|vn102_keep_received_source)\b/',
                        $this->prefix.'$1', $args[0]);
                }
                return $this->db->$method(...$args);
            }
        };
        $migration = require database_path('migrations/2026_12_18_000102_guard_vietnam_package_source.php');
        $cn = $prefix.'cn';
        $vn = $prefix.'vn_packages';
        $db->statement("CREATE TABLE $cn (id BIGINT PRIMARY KEY) ENGINE=InnoDB");
        try {
            $db->statement("CREATE TABLE $vn (id BIGINT PRIMARY KEY, cn_package_id BIGINT NULL, received_at TIMESTAMP NULL,
                INDEX cn_package_id (cn_package_id), FOREIGN KEY (cn_package_id) REFERENCES $cn (id) ON DELETE RESTRICT) ENGINE=InnoDB");
            $db->statement("INSERT INTO $cn VALUES (1),(2)");
            $db->statement("INSERT INTO $vn VALUES (1,1,NOW()),(2,NULL,NULL),(3,NULL,NULL)");
            $before = $db->select("SELECT * FROM $vn ORDER BY id");
            DB::swap($proxy);
            $migration->up();
            foreach ([
                "INSERT INTO $vn VALUES (4,1,NULL)" => 1062,
                "INSERT INTO $vn VALUES (4,100,NULL)" => 1452,
                "UPDATE $vn SET received_at=NOW() WHERE id=2" => 3819,
                "UPDATE $vn SET cn_package_id=2 WHERE id=1" => 1644,
                "UPDATE $vn SET received_at=NULL WHERE id=1" => 1644,
                "DELETE FROM $cn WHERE id=1" => 1451,
            ] as $sql => $code) {
                try {
                    $db->statement($sql);
                    $this->fail($sql);
                } catch (QueryException $error) {
                    $this->assertSame($code, $error->errorInfo[1]);
                }
            }
            $migration->down();
            $this->assertEquals($before, $db->select("SELECT * FROM $vn ORDER BY id"));
            $this->assertTrue($db->statement("INSERT INTO $vn VALUES (4,1,NULL)"));
        } finally {
            DB::swap($manager);
            $db->statement("DROP TABLE IF EXISTS $vn");
            $db->statement("DROP TABLE $cn");
        }
    }
}
