<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('
            ALTER TABLE shipping_rates
                ADD cross_border_service_id BIGINT UNSIGNED NULL,
                ADD cross_border_route_id BIGINT UNSIGNED NULL,
                ADD CONSTRAINT shipping_rates_cross_border_service_fk FOREIGN KEY (cross_border_service_id) REFERENCES cross_border_services(id),
                ADD CONSTRAINT shipping_rates_cross_border_route_fk FOREIGN KEY (cross_border_route_id) REFERENCES cross_border_routes(id)
        ');

        // Restore the nullability declared by migration 045 for open-ended ranges.
        DB::statement('ALTER TABLE shipping_rate_details MODIFY weight_to DECIMAL(8, 2) NULL');

        DB::statement('
            ALTER TABLE cn_packages
                ADD cross_border_service_id BIGINT UNSIGNED NULL,
                ADD service_locked_at DATETIME NULL,
                ADD service_snapshot JSON NULL,
                ADD CONSTRAINT cn_packages_cross_border_service_fk FOREIGN KEY (cross_border_service_id) REFERENCES cross_border_services(id)
        ');

        $creatorColumns = Schema::hasColumn('cn_batches', 'created_by') ? '' : '
                ADD created_by BIGINT UNSIGNED NULL,
                ADD CONSTRAINT cn_batches_creator_fk FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,';
        DB::statement("
            ALTER TABLE cn_batches
                ADD logistics_partner_id BIGINT UNSIGNED NULL,
                ADD cross_border_route_id BIGINT UNSIGNED NULL,
                ADD cross_border_service_id BIGINT UNSIGNED NULL,
                {$creatorColumns}
                ADD partner_confirmed_by BIGINT UNSIGNED NULL,
                ADD partner_confirmed_at DATETIME NULL,
                ADD CONSTRAINT cn_batches_logistics_partner_fk FOREIGN KEY (logistics_partner_id) REFERENCES logistics_partners(id),
                ADD CONSTRAINT cn_batches_cross_border_route_fk FOREIGN KEY (cross_border_route_id) REFERENCES cross_border_routes(id),
                ADD CONSTRAINT cn_batches_cross_border_service_fk FOREIGN KEY (cross_border_service_id) REFERENCES cross_border_services(id),
                ADD CONSTRAINT cn_batches_partner_confirmer_fk FOREIGN KEY (partner_confirmed_by) REFERENCES users(id) ON DELETE SET NULL
        ");

        DB::statement('
            ALTER TABLE payment_voucher_packages
                ADD service_code_snapshot VARCHAR(30) NULL,
                ADD service_name_snapshot VARCHAR(150) NULL
        ');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE payment_voucher_packages DROP COLUMN service_code_snapshot, DROP COLUMN service_name_snapshot');
        $ownsCreatorColumn = DB::table('information_schema.table_constraints')
            ->where('constraint_schema', DB::getDatabaseName())
            ->where('table_name', 'cn_batches')
            ->where('constraint_name', 'cn_batches_creator_fk')
            ->exists();
        $creatorColumns = $ownsCreatorColumn ? 'DROP FOREIGN KEY cn_batches_creator_fk, DROP COLUMN created_by,' : '';
        DB::statement("
            ALTER TABLE cn_batches
                DROP FOREIGN KEY cn_batches_logistics_partner_fk,
                DROP FOREIGN KEY cn_batches_cross_border_route_fk,
                DROP FOREIGN KEY cn_batches_cross_border_service_fk,
                {$creatorColumns}
                DROP FOREIGN KEY cn_batches_partner_confirmer_fk,
                DROP COLUMN logistics_partner_id,
                DROP COLUMN cross_border_route_id,
                DROP COLUMN cross_border_service_id,
                DROP COLUMN partner_confirmed_by,
                DROP COLUMN partner_confirmed_at
        ");
        DB::statement('
            ALTER TABLE cn_packages
                DROP FOREIGN KEY cn_packages_cross_border_service_fk,
                DROP COLUMN cross_border_service_id,
                DROP COLUMN service_locked_at,
                DROP COLUMN service_snapshot
        ');
        DB::statement('
            ALTER TABLE shipping_rates
                DROP FOREIGN KEY shipping_rates_cross_border_service_fk,
                DROP FOREIGN KEY shipping_rates_cross_border_route_fk,
                DROP COLUMN cross_border_service_id,
                DROP COLUMN cross_border_route_id
        ');
        // Preserve nullable weight_to because open-ended rates may now exist.
    }
};
