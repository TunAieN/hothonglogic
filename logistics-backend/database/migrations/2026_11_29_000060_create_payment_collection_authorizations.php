<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_collection_policies', function (Blueprint $table) {
            $table->foreignId('customer_id')->primary()->constrained()->restrictOnDelete();
            $table->boolean('cod_allowed')->default(false);
            $table->unsignedBigInteger('credit_limit_vnd')->default(0);
            $table->unsignedSmallInteger('payment_term_days')->default(0);
            $table->timestamps();
        });

        Schema::create('payment_collection_authorizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_voucher_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('method', 24);
            $table->string('status', 24);
            $table->unsignedBigInteger('requested_vnd');
            $table->unsignedBigInteger('approved_vnd')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('approval_expires_at')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedSmallInteger('payment_term_days')->nullable();
            $table->foreignId('shipping_task_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('handed_over_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamp('receipt_confirmed_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->text('pickup_code')->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'method', 'status'], 'collection_customer_method_status');
        });

        Schema::create('collection_released_exports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('source_export_item_id')->unique();
            $table->foreignId('export_id')->constrained('exports')->restrictOnDelete();
            $table->foreignId('vn_package_id')->constrained()->restrictOnDelete();
            $table->timestamp('reserved_at')->nullable();
            $table->timestamp('released_at');
            $table->unique(['export_id', 'vn_package_id'], 'collection_released_export_package');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_released_exports');
        Schema::dropIfExists('payment_collection_authorizations');
        Schema::dropIfExists('customer_collection_policies');
    }
};
