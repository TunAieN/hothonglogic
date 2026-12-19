<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        if (DB::getDriverName() !== 'mysql') {
            throw new RuntimeException('Migration 000102 requires MySQL.');
        }

        $invalid = DB::selectOne('SELECT id FROM vn_packages WHERE received_at IS NOT NULL AND cn_package_id IS NULL LIMIT 1');
        $duplicate = DB::selectOne('SELECT cn_package_id FROM vn_packages WHERE cn_package_id IS NOT NULL
            GROUP BY cn_package_id HAVING COUNT(*) > 1 LIMIT 1');
        if ($invalid || $duplicate) {
            throw new RuntimeException('Migration 000102 requires reconciliation of existing VN package sources.');
        }

        DB::unprepared(<<<'SQL'
CREATE TRIGGER vn102_keep_received_source BEFORE UPDATE ON vn_packages FOR EACH ROW
BEGIN
    IF OLD.received_at IS NOT NULL AND (
        NEW.received_at IS NULL OR NOT (NEW.cn_package_id <=> OLD.cn_package_id)
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'VN102_RECEIVED_SOURCE_IMMUTABLE';
    END IF;
END
SQL);

        try {
            DB::statement('ALTER TABLE vn_packages
                ADD UNIQUE INDEX vn_packages_cn_source_unique (cn_package_id),
                ADD CONSTRAINT vn_packages_received_requires_source CHECK (received_at IS NULL OR cn_package_id IS NOT NULL)');
        } catch (Throwable $error) {
            DB::unprepared('DROP TRIGGER vn102_keep_received_source');
            throw $error;
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS vn102_keep_received_source');
        DB::statement('ALTER TABLE vn_packages
            DROP CHECK vn_packages_received_requires_source, DROP INDEX vn_packages_cn_source_unique');
    }
};
