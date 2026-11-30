<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('taobao_purchase_orders', function (Blueprint $table) {
            $table->string('china_shipping_status', 16)->nullable();
            $table->decimal('china_shipping_cny', 12, 2)->nullable();
            $table->decimal('china_shipping_rate', 18, 6)->nullable();
            $table->unsignedBigInteger('china_shipping_vnd')->nullable();
            $table->decimal('china_shipping_refund_cny', 12, 2)->default(0);
            $table->timestamp('china_shipping_confirmed_at')->nullable();
            $table->unsignedBigInteger('china_shipping_confirmed_by')->nullable();
            $table->foreignId('china_shipping_voucher_id')->nullable()->constrained('payment_vouchers')->restrictOnDelete();
        });
        Schema::create('china_purchase_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('taobao_purchase_order_id')->constrained('taobao_purchase_orders')->restrictOnDelete();
            $table->string('original_path');
            $table->string('original_filename');
            $table->string('evidence_type', 32);
            $table->string('mime_type', 32);
            $table->unsignedInteger('file_size');
            $table->string('published_path')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->unsignedBigInteger('uploaded_by');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This migration stores financial snapshots and private evidence. Use a forward migration to change its schema.');
    }
};
