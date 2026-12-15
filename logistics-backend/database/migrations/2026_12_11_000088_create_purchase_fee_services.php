<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fee_services', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique();
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('calculation_type')->default('percentage');
            $t->string('billing_scope')->default('order');
            $t->boolean('is_optional')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('fee_rate_cards', function (Blueprint $t) {
            $t->id();
            $t->foreignId('service_id')->constrained('fee_services')->restrictOnDelete();
            $t->string('name');
            $t->unsignedInteger('version');
            $t->string('calculation_method')->default('flat_tier');
            $t->timestamp('effective_from');
            $t->timestamp('effective_to')->nullable();
            $t->string('status')->default('draft');
            $t->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->unique(['service_id', 'version']);
            $t->index(['service_id', 'status', 'effective_from']);
        });
        Schema::create('fee_rate_details', function (Blueprint $t) {
            $t->id();
            $t->foreignId('rate_card_id')->constrained('fee_rate_cards')->restrictOnDelete();
            $t->unsignedBigInteger('amount_from_vnd');
            $t->unsignedBigInteger('amount_to_vnd')->nullable();
            $t->decimal('percentage', 8, 4);
            $t->unsignedInteger('sort_order');
            $t->timestamps();
        });
        Schema::table('orders', function (Blueprint $t) {
            $t->string('service_order_kind')->nullable();
            $t->boolean('purchase_fee_eligible')->default(false);
        });
        Schema::create('order_service_charges', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $t->foreignId('service_id')->constrained('fee_services')->restrictOnDelete();
            $t->foreignId('rate_card_id')->constrained('fee_rate_cards')->restrictOnDelete();
            $t->foreignId('rate_detail_id')->constrained('fee_rate_details')->restrictOnDelete();
            $t->string('charge_key')->unique();
            $t->unsignedBigInteger('base_amount_vnd');
            $t->decimal('percentage', 8, 4);
            $t->unsignedBigInteger('gross_amount_vnd');
            $t->unsignedBigInteger('discount_amount_vnd')->default(0);
            $t->unsignedBigInteger('final_amount_vnd');
            $t->unsignedBigInteger('confirmed_cost_vnd')->nullable();
            $t->json('calculation_snapshot');
            $t->string('status');
            $t->foreignId('active_voucher_id')->nullable()->constrained('payment_vouchers')->restrictOnDelete();
            $t->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
            $t->unique(['order_id', 'service_id']);
        });
        Schema::table('payment_voucher_items', function (Blueprint $t) {
            $t->foreignId('service_charge_id')->nullable()->constrained('order_service_charges')->restrictOnDelete();
            $t->unique(['payment_voucher_id', 'service_charge_id'], 'voucher_service_charge_unique');
        });
        $service = DB::table('fee_services')->insertGetId(['code' => 'PURCHASE', 'name' => 'Phí mua hộ', 'calculation_type' => 'percentage', 'billing_scope' => 'order', 'is_optional' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $card = DB::table('fee_rate_cards')->insertGetId(['service_id' => $service, 'name' => 'Phí mua hộ tiêu chuẩn', 'version' => 1, 'calculation_method' => 'flat_tier', 'effective_from' => now(), 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[0, 2000000, '3.0000'], [2000001, 20000000, '2.5000'], [20000001, 100000000, '2.0000'], [100000001, null, '1.0000']] as $i => $band) {
            DB::table('fee_rate_details')->insert(['rate_card_id' => $card, 'amount_from_vnd' => $band[0], 'amount_to_vnd' => $band[1], 'percentage' => $band[2], 'sort_order' => $i, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Giữ nguyên lịch sử tài chính. Rollback bằng source và tắt tiếp nhận phí mới; không xóa bảng phí.');
    }
};
