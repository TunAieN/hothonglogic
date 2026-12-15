<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_service_charges', function (Blueprint $table) {
            // Quantitative headers group immutable task lines. Null means that
            // percentage/base/tier and an order-wide final amount do not apply.
            $table->unsignedBigInteger('rate_detail_id')->nullable()->change();
            $table->unsignedBigInteger('base_amount_vnd')->nullable()->change();
            $table->decimal('percentage', 8, 4)->nullable()->change();
            $table->unsignedBigInteger('gross_amount_vnd')->nullable()->change();
            $table->unsignedBigInteger('final_amount_vnd')->nullable()->change();
        });
        Schema::create('order_service_charge_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_charge_id')->constrained('order_service_charges')->restrictOnDelete();
            $table->foreignId('service_task_id')->unique()->constrained('order_service_tasks')->restrictOnDelete();
            $table->foreignId('cn_package_id')->constrained('cn_packages')->restrictOnDelete();
            $table->unsignedBigInteger('amount_vnd');
            $table->unsignedBigInteger('confirmed_cost_vnd')->nullable();
            $table->json('calculation_snapshot');
            $table->foreignId('active_voucher_item_id')->nullable()->unique()->constrained('payment_voucher_items')->restrictOnDelete();
            $table->timestamp('confirmed_at');
            $table->timestamps();
            $table->index(['cn_package_id', 'active_voucher_item_id'], 'service_lines_package_billing');
        });
        Schema::table('order_consignment_details', function (Blueprint $table) {
            $table->foreignId('shipping_deposit_voucher_id')->nullable()->unique()->constrained('payment_vouchers')->restrictOnDelete();
            $table->json('shipping_policy_snapshot')->nullable();
            $table->char('confirmed_scope_hash', 64)->nullable();
            $table->unsignedInteger('confirmed_scope_version')->default(1);
        });
    }

    public function down(): void
    {
        if (DB::table('order_service_charge_lines')->exists()
            || DB::table('order_consignment_details')->whereNotNull('shipping_deposit_voucher_id')->exists()
            || DB::table('order_service_charges')->whereNull('percentage')->exists()) {
            throw new RuntimeException('Giữ lịch sử phí/cọc; không rollback xóa dữ liệu tài chính.');
        }
        Schema::table('order_consignment_details', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shipping_deposit_voucher_id');
            $table->dropColumn(['shipping_policy_snapshot', 'confirmed_scope_hash', 'confirmed_scope_version']);
        });
        Schema::dropIfExists('order_service_charge_lines');
        Schema::table('order_service_charges', function (Blueprint $table) {
            $table->unsignedBigInteger('rate_detail_id')->nullable(false)->change();
            $table->unsignedBigInteger('base_amount_vnd')->nullable(false)->change();
            $table->decimal('percentage', 8, 4)->nullable(false)->change();
            $table->unsignedBigInteger('gross_amount_vnd')->nullable(false)->change();
            $table->unsignedBigInteger('final_amount_vnd')->nullable(false)->change();
        });
    }
};
