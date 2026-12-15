<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cn_warehouses', function (Blueprint $t) {
            $t->boolean('consignment_enabled')->default(false);
            $t->json('consignment_address')->nullable();
        });
        Schema::table('fee_rate_cards', function (Blueprint $t) {
            // Versioned quantitative rules; PURCHASE continues to use fee_rate_details.
            $t->json('quantity_rules')->nullable();
        });
        Schema::create('order_consignment_details', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->unique()->constrained('orders')->restrictOnDelete();
            $t->foreignId('cn_warehouse_id')->constrained('cn_warehouses')->restrictOnDelete();
            $t->foreignId('vn_warehouse_id')->constrained('vn_warehouses')->restrictOnDelete();
            $t->foreignId('route_id')->constrained('cross_border_routes')->restrictOnDelete();
            $t->foreignId('transport_service_id')->constrained('cross_border_services')->restrictOnDelete();
            $t->string('customer_code');
            $t->json('warehouse_snapshot');
            $t->string('terms_version', 80);
            $t->timestamp('accepted_at');
            $t->foreignId('accepted_by_account_id')->nullable()->constrained('customer_accounts')->restrictOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->text('consent_evidence')->nullable();
            $t->unsignedInteger('declaration_version')->default(1);
            $t->timestamp('assembled_at')->nullable();
            $t->uuid('idempotency_key')->unique();
            $t->char('request_hash', 64);
            $t->timestamps();
        });
        Schema::create('consignment_item_declarations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $t->foreignId('order_item_id')->unique()->constrained('order_items')->restrictOnDelete();
            $t->decimal('declared_value', 20, 4)->nullable();
            $t->string('declared_currency', 3)->nullable();
            $t->json('attributes')->nullable();
            $t->timestamps();
        });
        Schema::create('order_service_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $t->foreignId('service_id')->constrained('fee_services')->restrictOnDelete();
            $t->foreignId('rate_card_id')->constrained('fee_rate_cards')->restrictOnDelete();
            $t->string('scope', 16)->default('order');
            $t->json('item_ids');
            $t->json('price_snapshot');
            $t->string('status', 24)->default('requested');
            $t->foreignId('requested_by_account_id')->nullable()->constrained('customer_accounts')->restrictOnDelete();
            $t->foreignId('requested_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->text('consent_evidence');
            $t->timestamp('accepted_at');
            $t->timestamp('cancelled_at')->nullable();
            $t->timestamps();
            $t->unique(['order_id', 'service_id']);
        });
        Schema::create('order_service_tasks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('request_id')->constrained('order_service_requests')->restrictOnDelete();
            $t->foreignId('cn_package_id')->constrained('cn_packages')->restrictOnDelete();
            $t->string('status', 24)->default('waiting');
            $t->decimal('actual_quantity', 18, 6)->nullable();
            $t->unsignedBigInteger('amount_vnd')->nullable();
            $t->unsignedBigInteger('confirmed_cost_vnd')->nullable();
            $t->json('calculation_snapshot')->nullable();
            $t->json('evidence')->nullable();
            $t->text('note')->nullable();
            $t->foreignId('performed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->unique(['request_id', 'cn_package_id']);
        });
        Schema::create('cn_package_measurements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cn_package_id')->constrained('cn_packages')->restrictOnDelete();
            $t->foreignId('service_task_id')->nullable()->constrained('order_service_tasks')->restrictOnDelete();
            $t->string('stage', 32);
            foreach (['weight_kg', 'length_cm', 'width_cm', 'height_cm', 'volume_m3', 'volumetric_kg', 'chargeable_kg'] as $column) {
                $t->decimal($column, 20, 9);
            }
            $t->decimal('volumetric_divisor', 12, 4);
            $t->string('policy_version', 80);
            $t->foreignId('measured_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('measured_at');
            $t->text('reason');
            $t->uuid('idempotency_key')->unique();
            $t->char('request_hash', 64);
            $t->index(['cn_package_id', 'stage', 'id']);
        });
        Schema::create('consignment_receipt_verifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cn_package_id')->unique()->constrained('cn_packages')->restrictOnDelete();
            $t->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $t->json('verified_items');
            $t->string('status', 24);
            $t->text('evidence');
            $t->foreignId('verified_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('verified_at');
            $t->timestamps();
        });
        foreach ([['INSPECTION', 'Kiểm đếm hàng hóa', 'item'], ['WOOD_PACKING', 'Đóng gỗ', 'package'], ['SHOCK_PROTECTION', 'Bọc chống sốc', 'package']] as [$code, $name, $scope]) {
            DB::table('fee_services')->insert(['code' => $code, 'name' => $name, 'calculation_type' => 'quantity', 'billing_scope' => $scope,
                'is_optional' => true, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (['order_consignment_details', 'consignment_item_declarations', 'order_service_requests', 'order_service_tasks', 'cn_package_measurements', 'consignment_receipt_verifications'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Không rollback xóa lịch sử ký gửi/dịch vụ. Tắt tiếp nhận mới và giữ dữ liệu.');
            }
        }
        $services = DB::table('fee_services')->whereIn('code', ['INSPECTION', 'WOOD_PACKING', 'SHOCK_PROTECTION'])->pluck('id');
        if (DB::table('fee_rate_cards')->whereIn('service_id', $services)->exists()
            || DB::table('order_service_charges')->whereIn('service_id', $services)->exists()) {
            throw new RuntimeException('Không rollback khi đã có bảng giá/khoản phí dịch vụ. Giữ lịch sử và tắt tiếp nhận mới.');
        }
        foreach (['consignment_receipt_verifications', 'cn_package_measurements', 'order_service_tasks', 'order_service_requests', 'consignment_item_declarations', 'order_consignment_details'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::table('fee_services')->whereIn('code', ['INSPECTION', 'WOOD_PACKING', 'SHOCK_PROTECTION'])->delete();
        Schema::table('fee_rate_cards', fn (Blueprint $t) => $t->dropColumn('quantity_rules'));
        Schema::table('cn_warehouses', fn (Blueprint $t) => $t->dropColumn(['consignment_enabled', 'consignment_address']));
    }
};
