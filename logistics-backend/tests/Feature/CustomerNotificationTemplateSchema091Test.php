<?php

namespace Tests\Feature;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** DDL tests use uniquely prefixed scratch tables on the existing QA3311 database. */
class CustomerNotificationTemplateSchema091Test extends TestCase
{
    private Connection $scratch;

    private string $prefix;

    private array $before;

    private object $migration;

    private const FILE = 'database/migrations/2026_12_13_000091_create_customer_notification_templates.php';

    private const SHA = 'c31cf26249e53ead47561bbb52b784eb5b8142d2c807b16fff1fcdd8813447da';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        $this->assertSame(self::SHA, hash_file('sha256', base_path(self::FILE)));
        $this->before = $this->legacyFingerprint();
        $this->prefix = 'q91_'.bin2hex(random_bytes(3)).'_';
        $config = config('database.connections.mysql');
        $config['prefix'] = $this->prefix;
        config(['database.connections.schema091' => $config]);
        $this->scratch = DB::connection('schema091');
        $identity = $this->scratch->selectOne('SELECT DATABASE() db, @@port port, CURRENT_USER() account');
        $this->assertSame('logistics_system_test', $identity->db);
        $this->assertSame(3311, (int) $identity->port);
        $this->assertSame('viettrung_qa_runner@127.0.0.1', $identity->account);
        Schema::swap($this->scratch->getSchemaBuilder());
        Schema::create('users', fn (Blueprint $table) => $table->id());
        $this->scratch->table('users')->insert(['id' => 1]);
        $this->migration = require base_path(self::FILE);
        $this->migration->up();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->scratch)) {
                // Never interpolate a caller-provided or unprefixed destructive target.
                $this->assertMatchesRegularExpression('/^q91_[a-f0-9]{6}_$/D', $this->prefix);
                $this->assertSame($this->prefix, $this->scratch->getTablePrefix());
                $identity = $this->scratch->selectOne('SELECT DATABASE() db, @@port port');
                $this->assertSame('logistics_system_test', $identity->db);
                $this->assertSame(3311, (int) $identity->port);
                $builder = $this->scratch->getSchemaBuilder();
                $builder->dropIfExists('customer_notification_templates');
                $builder->dropIfExists('users');
                Schema::swap(DB::connection('mysql')->getSchemaBuilder());
                $this->assertSame($this->before, $this->legacyFingerprint(), 'Existing notification/template/migration data changed.');
                $this->evidence('legacy_preserved', ['before' => $this->before, 'after' => $this->legacyFingerprint()]);
                DB::purge('schema091');
            }
        } finally {
            parent::tearDown();
        }
    }

    private function legacyFingerprint(): array
    {
        $result = [];
        $db = DB::connection('mysql');
        foreach (['customer_notifications', 'customer_notification_templates', 'migrations'] as $table) {
            if (! $db->getSchemaBuilder()->hasTable($table)) {
                $result[$table] = null;

                continue;
            }
            $digest = hash_init('sha256');
            $count = 0;
            foreach ($db->table($table)->orderBy('id')->cursor() as $row) {
                hash_update($digest, json_encode((array) $row, JSON_THROW_ON_ERROR)."\n");
                $count++;
            }
            $result[$table] = ['rows' => $count, 'sha256' => hash_final($digest)];
        }

        return $result;
    }

    private function evidence(string $kind, array $data): void
    {
        $directory = getenv('SCHEMA091_EVIDENCE_DIR');
        if (! $directory) {
            return;
        }
        $directory = realpath($directory);
        $root = realpath(base_path('../artifacts'));
        $this->assertNotFalse($directory);
        $this->assertStringStartsWith($root.DIRECTORY_SEPARATOR, $directory.DIRECTORY_SEPARATOR);
        $record = ['kind' => $kind, 'database' => 'logistics_system_test', 'port' => 3311,
            'account' => 'viettrung_qa_runner@127.0.0.1', 'migration_sha256' => self::SHA,
            'test_sha256' => hash_file('sha256', __FILE__), 'generated_ns' => (int) (microtime(true) * 1000000000),
            'scratch_prefix' => $this->prefix, 'data' => $data];
        file_put_contents($directory.DIRECTORY_SEPARATOR.$this->prefix.$kind.'.json', json_encode($record, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    public function test_exact_ddl_primary_foreign_key_index_and_compatibility(): void
    {
        $table = $this->prefix.'customer_notification_templates';
        $columns = $this->scratch->select('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]);
        $this->assertSame(['id', 'type', 'title', 'body', 'created_by', 'created_at', 'updated_at'], array_column($columns, 'COLUMN_NAME'));
        $this->assertSame('bigint unsigned', $columns[0]->COLUMN_TYPE);
        $this->assertSame(50, (int) $columns[1]->CHARACTER_MAXIMUM_LENGTH);
        $this->assertSame(180, (int) $columns[2]->CHARACTER_MAXIMUM_LENGTH);
        $this->assertSame('text', $columns[3]->COLUMN_TYPE);
        $this->assertSame('bigint unsigned', $columns[4]->COLUMN_TYPE);
        $this->assertSame('NO', $columns[4]->IS_NULLABLE);
        $indexes = $this->scratch->select('SHOW INDEX FROM `'.$table.'`');
        $this->assertContains('PRIMARY', array_column($indexes, 'Key_name'));
        $this->assertContains('created_by', array_column($indexes, 'Column_name'));
        $foreign = $this->scratch->selectOne('SELECT k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=? AND k.COLUMN_NAME=?', [$table, 'created_by']);
        $this->assertSame($this->prefix.'users', $foreign->REFERENCED_TABLE_NAME);
        $this->assertSame('id', $foreign->REFERENCED_COLUMN_NAME);
        $this->assertSame('RESTRICT', $foreign->DELETE_RULE);
        $ddl = (array) $this->scratch->selectOne('SHOW CREATE TABLE `'.$table.'`');
        $this->evidence('ddl', ['columns' => $columns, 'indexes' => $indexes, 'foreign' => $foreign, 'ddl' => array_values($ddl)[1]]);
    }

    public function test_up_down_preserves_all_existing_notifications_and_migration_repository(): void
    {
        $this->scratch->table('customer_notification_templates')->insert(['type' => 'general', 'title' => 'QA091', 'body' => 'Scratch only', 'created_by' => 1]);
        $this->migration->down();
        $this->assertFalse(Schema::hasTable('customer_notification_templates'));
        $this->assertSame($this->before, $this->legacyFingerprint());
        $this->evidence('rollback_empty_or_disposable', ['scratch_table_removed' => true]);
    }

    public function test_foreign_key_restricts_missing_or_deleted_staff(): void
    {
        try {
            $this->scratch->table('customer_notification_templates')->insert(['type' => 'general', 'title' => 'QA091', 'body' => 'Scratch only', 'created_by' => 99]);
            $this->fail('Missing staff was accepted.');
        } catch (QueryException $error) {
            $this->assertSame('23000', (string) $error->getCode());
        }
        $this->scratch->table('customer_notification_templates')->insert(['type' => 'general', 'title' => str_repeat('a', 180), 'body' => 'Scratch only', 'created_by' => 1]);
        try {
            $this->scratch->table('users')->where('id', 1)->delete();
            $this->fail('Referenced staff deletion was accepted.');
        } catch (QueryException $error) {
            $this->assertSame('23000', (string) $error->getCode());
        }
        $this->evidence('foreign_key', ['missing_staff_rejected' => true, 'referenced_staff_delete_rejected' => true]);
    }

    public function test_scratch_backup_restore_round_trip_preserves_template_contents(): void
    {
        $table = $this->prefix.'customer_notification_templates';
        $this->scratch->table('customer_notification_templates')->insert(['type' => 'general', 'title' => 'QA091 bảo toàn mẫu', 'body' => "Nội dung QA\n{{chi_tiet}}", 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $rows = $this->scratch->table('customer_notification_templates')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $ddl = array_values((array) $this->scratch->selectOne('SHOW CREATE TABLE `'.$table.'`'))[1];
        $backup = json_encode(['ddl' => $ddl, 'rows' => $rows], JSON_THROW_ON_ERROR);
        $this->migration->down();
        $decoded = json_decode($backup, true, 512, JSON_THROW_ON_ERROR);
        $this->scratch->unprepared($decoded['ddl']);
        $this->scratch->table('customer_notification_templates')->insert($decoded['rows']);
        $restored = $this->scratch->table('customer_notification_templates')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $this->assertSame($rows, $restored);
        $this->evidence('restore', ['backup_sha256' => hash('sha256', $backup), 'row_count' => count($restored), 'round_trip_equal' => true]);
    }
}
