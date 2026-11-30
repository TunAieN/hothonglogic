<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('vip_tiers', function (Blueprint $table) {
            $table->boolean('cod_enabled')->default(false);
            $table->unsignedBigInteger('cod_total_limit_vnd')->nullable();
            $table->unsignedBigInteger('cod_shipment_limit_vnd')->nullable();
            $table->timestamp('cod_effective_at')->nullable();
        });
        foreach (['bronze' => 5_000_000, 'silver' => 10_000_000, 'gold' => 25_000_000, 'platinum' => 50_000_000] as $code => $limit) {
            DB::table('vip_tiers')->where('code', $code)->update([
                'cod_total_limit_vnd' => $limit, 'cod_shipment_limit_vnd' => $limit,
            ]);
        }
        Schema::table('customer_collection_policies', function (Blueprint $table) {
            $table->unsignedBigInteger('cod_exception_vnd')->nullable();
            $table->timestamp('cod_exception_until')->nullable();
        });
        Schema::table('payment_collection_authorizations', function (Blueprint $table) {
            $table->json('vip_cod_snapshot')->nullable();
            $table->timestamp('vip_cod_released_at')->nullable();
            $table->index(['customer_id', 'method', 'status'], 'collection_customer_cod_exposure');
        });
    }

    public function down(): void
    {
        Schema::table('payment_collection_authorizations', function (Blueprint $table) {
            $table->dropIndex('collection_customer_cod_exposure');
            $table->dropColumn(['vip_cod_snapshot', 'vip_cod_released_at']);
        });
        Schema::table('customer_collection_policies', fn (Blueprint $table) => $table->dropColumn(['cod_exception_vnd', 'cod_exception_until']));
        Schema::table('vip_tiers', fn (Blueprint $table) => $table->dropColumn(['cod_enabled', 'cod_total_limit_vnd', 'cod_shipment_limit_vnd', 'cod_effective_at']));
    }
};
