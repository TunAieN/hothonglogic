<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('voucher_customs_tax_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tax_item_id')->constrained('batch_customs_tax_items')->restrictOnDelete();
            $table->foreignId('payment_voucher_id')->constrained()->restrictOnDelete();
            $table->foreignId('duty_item_id')->unique()->constrained('payment_voucher_items')->restrictOnDelete();
            $table->foreignId('vat_item_id')->unique()->constrained('payment_voucher_items')->restrictOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->unsignedBigInteger('reserved_tax_item_id')->nullable()
                ->storedAs('case when released_at is null then tax_item_id else null end')->unique('voucher_one_active_tax_source');
            $table->unique(['payment_voucher_id', 'tax_item_id'], 'voucher_tax_source_history');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('voucher_customs_tax_allocations')->exists()) {
            throw new RuntimeException('Archive voucher tax history before removing its schema.');
        }
        Schema::dropIfExists('voucher_customs_tax_allocations');
    }
};
