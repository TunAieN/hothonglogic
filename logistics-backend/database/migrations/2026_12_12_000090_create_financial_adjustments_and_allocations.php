<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->unsignedSmallInteger('financial_policy_version')->nullable();
        });
        Schema::table('payment_vouchers', function (Blueprint $t) {
            $t->unsignedSmallInteger('financial_version')->nullable();
            $t->json('financial_snapshot')->nullable();
            $t->json('financial_position')->nullable();
        });
        Schema::create('financial_adjustments', function (Blueprint $t) {
            $t->id();
            $t->string('adjustment_code', 40)->unique();
            $t->foreignId('customer_id')->constrained()->restrictOnDelete();
            $t->foreignId('support_case_id')->constrained('support_cases')->restrictOnDelete();
            $t->foreignId('resolution_id')->nullable()->constrained('case_resolutions')->restrictOnDelete();
            $t->foreignId('original_voucher_id')->nullable()->constrained('payment_vouchers')->restrictOnDelete();
            $t->foreignId('original_invoice_id')->nullable()->constrained('invoices')->restrictOnDelete();
            $t->foreignId('evidence_attachment_id')->constrained('case_attachments')->restrictOnDelete();
            $t->string('adjustment_type', 12);
            $t->string('policy_reason', 40);
            $t->unsignedBigInteger('total_amount_vnd');
            $t->text('reason');
            $t->string('status', 24)->default('draft');
            $t->unsignedInteger('version')->default(1);
            foreach (['created_by', 'approved_by', 'posted_by'] as $actor) {
                $t->foreignId($actor)->nullable()->constrained('users')->restrictOnDelete();
            }
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('posted_at')->nullable();
            $t->foreignId('reversal_of_id')->nullable()->unique()->constrained('financial_adjustments')->restrictOnDelete();
            $t->string('idempotency_key', 64)->unique();
            $t->char('request_hash', 64);
            $t->json('metadata');
            $t->timestamps();
            $t->index(['customer_id', 'status', 'created_at'], 'financial_adjustment_customer_status');
            $t->index(['support_case_id', 'status']);
        });
        Schema::create('financial_adjustment_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('adjustment_id')->constrained('financial_adjustments')->restrictOnDelete();
            $t->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $t->foreignId('order_item_id')->nullable()->constrained('order_items')->restrictOnDelete();
            $t->foreignId('payment_voucher_item_id')->nullable()->constrained('payment_voucher_items')->restrictOnDelete();
            $t->foreignId('invoice_item_id')->nullable()->constrained('invoice_items')->restrictOnDelete();
            $t->foreignId('service_charge_id')->nullable()->constrained('order_service_charges')->restrictOnDelete();
            $t->string('component_type', 40);
            $t->string('reduction_kind', 24);
            $t->unsignedInteger('affected_quantity')->default(0);
            $t->unsignedBigInteger('eligible_goods_vnd')->default(0);
            $t->unsignedBigInteger('amount_vnd');
            $t->json('calculation_snapshot');
            $t->text('reason');
            $t->timestamps();
            $t->index(['order_id', 'component_type']);
            $t->index(['order_item_id', 'reduction_kind']);
        });
        // An append-only application link keeps posted adjustment items immutable
        // when a pre-voucher adjustment is later attached to its final voucher.
        Schema::create('financial_adjustment_applications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('adjustment_item_id')->unique()->constrained('financial_adjustment_items')->restrictOnDelete();
            $t->foreignId('payment_voucher_id')->constrained('payment_vouchers')->restrictOnDelete();
            $t->string('application_key', 100)->unique();
            $t->timestamp('created_at');
        });
        Schema::create('payment_allocations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payment_transaction_id')->nullable()->constrained('payment_transactions')->restrictOnDelete();
            $t->foreignId('source_ledger_id')->nullable()->constrained('customer_balance_ledgers')->restrictOnDelete();
            $t->foreignId('payment_voucher_id')->constrained('payment_vouchers')->restrictOnDelete();
            $t->foreignId('payment_voucher_item_id')->nullable()->constrained('payment_voucher_items')->restrictOnDelete();
            $t->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $t->foreignId('order_item_id')->nullable()->constrained('order_items')->restrictOnDelete();
            $t->foreignId('service_charge_id')->nullable()->constrained('order_service_charges')->restrictOnDelete();
            $t->string('component_type', 40);
            $t->string('component_key', 120);
            $t->bigInteger('amount_vnd');
            $t->string('allocation_type', 32);
            $t->string('allocation_key', 191)->unique();
            $t->json('allocation_snapshot');
            $t->foreignId('reversal_of_id')->nullable()->constrained('payment_allocations')->restrictOnDelete();
            $t->timestamp('created_at');
            $t->index(['payment_voucher_id', 'component_key'], 'payment_allocation_voucher_component');
            $t->index(['order_id', 'component_type']);
        });
        Schema::table('refund_requests', function (Blueprint $t) {
            $t->foreignId('financial_adjustment_id')->nullable()->constrained('financial_adjustments')->restrictOnDelete();
        });
        Schema::create('refund_allocations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('refund_request_id')->nullable()->constrained('refund_requests')->restrictOnDelete();
            $t->foreignId('financial_adjustment_item_id')->constrained('financial_adjustment_items')->restrictOnDelete();
            $t->foreignId('payment_allocation_id')->nullable()->constrained('payment_allocations')->restrictOnDelete();
            $t->foreignId('settlement_ledger_id')->nullable()->constrained('customer_balance_ledgers')->restrictOnDelete();
            $t->unsignedBigInteger('amount_vnd');
            $t->string('settlement_method', 24);
            $t->string('status', 24);
            $t->string('idempotency_key', 191)->unique();
            $t->foreignId('reversal_of_id')->nullable()->constrained('refund_allocations')->restrictOnDelete();
            $t->timestamp('reservation_at')->nullable();
            $t->timestamp('executed_at')->nullable();
            $t->timestamp('reconciled_at')->nullable();
            $t->json('settlement_snapshot')->nullable();
            $t->timestamps();
            $t->index(['financial_adjustment_item_id', 'status'], 'refund_allocation_adjustment_status');
            $t->index(['payment_allocation_id', 'status'], 'refund_allocation_source_status');
        });
        // Purchase facts survive cancellation of mutable purchase records (B08).
        Schema::create('purchase_execution_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $t->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            $t->foreignId('purchase_order_id')->constrained('taobao_purchase_orders')->restrictOnDelete();
            $t->foreignId('purchase_order_item_id')->unique()->constrained('taobao_purchase_order_items')->restrictOnDelete();
            $t->unsignedInteger('quantity');
            $t->unsignedBigInteger('goods_value_vnd');
            $t->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('confirmed_at');
            $t->json('execution_snapshot');
            $t->timestamp('created_at');
            $t->index(['order_id', 'order_item_id']);
        });
        // Durable per-action receipts: approval/posting/reversal have no payment
        // transaction on which the existing manual-receipt key could be stored.
        Schema::create('financial_action_receipts', function (Blueprint $t) {
            $t->id();
            $t->string('idempotency_key', 64)->unique();
            $t->char('request_hash', 64);
            $t->string('action', 48);
            $t->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $t->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('adjustment_id')->nullable()->constrained('financial_adjustments')->restrictOnDelete();
            $t->foreignId('refund_request_id')->nullable()->constrained('refund_requests')->restrictOnDelete();
            $t->json('response_snapshot');
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Không xóa lịch sử tài chính. Dùng rollback source tương thích hoặc forward-fix có kiểm chứng.');
    }
};
