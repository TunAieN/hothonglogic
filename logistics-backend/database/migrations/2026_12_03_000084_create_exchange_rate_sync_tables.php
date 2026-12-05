<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // No ALTER of exchange_rates, orders, items or vouchers. Each CREATE is resumable on MySQL.
        if (! Schema::hasTable('exchange_rate_policies')) {
            Schema::create('exchange_rate_policies', function (Blueprint $t) {
                $t->unsignedBigInteger('id')->primary();
                $t->json('settings');
                $t->unsignedInteger('version')->default(1);
                $t->unsignedBigInteger('approved_by')->nullable();
                $t->timestamp('approved_at')->nullable();
                $t->timestamps();
            });
        }
        DB::table('exchange_rate_policies')->insertOrIgnore(['id' => 1, 'version' => 1,
            'settings' => json_encode(\App\Services\ExchangeRates\ExchangeRateSyncService::defaults()),
            'created_at' => now(), 'updated_at' => now()]);
        if (! Schema::hasTable('exchange_rate_observations')) {
            Schema::create('exchange_rate_observations', function (Blueprint $t) {
                $t->id();
                $t->string('provider', 32);
                $t->char('from_currency', 3);
                $t->char('to_currency', 3);
                $t->string('rate_type', 32);
                $t->decimal('reference_rate', 15, 6);
                $t->decimal('buy_cash', 15, 6)->nullable();
                $t->decimal('buy_transfer', 15, 6)->nullable();
                $t->decimal('sell', 15, 6)->nullable();
                $t->timestamp('provider_updated_at');
                $t->timestamp('fetched_at');
                $t->timestamp('next_update_at')->nullable();
                $t->timestamp('eol_at')->nullable();
                $t->string('validation_status', 32);
                $t->string('error_reason', 500)->nullable();
                $t->decimal('suggested_customer_rate', 15, 4)->nullable();
                $t->unsignedInteger('policy_version');
                $t->unsignedBigInteger('approved_by')->nullable();
                $t->timestamp('approved_at')->nullable();
                $t->unsignedBigInteger('exchange_rate_id')->nullable();
                $t->unique(['provider', 'rate_type', 'provider_updated_at'], 'fx_observation_unique');
            });
        }
        if (! Schema::hasTable('exchange_rate_sync_runs')) {
            Schema::create('exchange_rate_sync_runs', function (Blueprint $t) {
                $t->id();
                $t->string('provider', 32);
                $t->string('status', 32);
                $t->string('error_reason', 500)->nullable();
                $t->unsignedBigInteger('observation_id')->nullable();
                $t->timestamp('created_at')->index();
            });
        }
    }

    public function down(): void
    {
        // Financial audit history is retained. Roll back application code instead of deleting evidence.
        throw new RuntimeException('Không tự xóa lịch sử tỷ giá. Rollback source; giữ ba bảng mới để khôi phục.');
    }
};
