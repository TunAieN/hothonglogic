<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('batch_customs_tax_calculations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cn_batch_id')->unique()->constrained();
            $table->unsignedInteger('version');
            $table->string('status', 20);
            $table->char('currency', 3)->default('VND');
            $table->json('totals');
            $table->uuid('request_key');
            $table->char('request_hash', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('batch_customs_tax_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calculation_id')->constrained('batch_customs_tax_calculations')->cascadeOnDelete();
            $table->foreignId('cn_package_item_id')->nullable()->constrained('cn_package_items')->nullOnDelete();
            $table->unsignedBigInteger('allocation_key');
            $table->json('goods_snapshot');
            $table->decimal('customs_value', 15, 0)->nullable();
            $table->decimal('duty_rate', 8, 4)->nullable();
            $table->decimal('vat_rate', 8, 4)->nullable();
            $table->decimal('duty', 19, 0)->nullable();
            $table->decimal('vat', 19, 0)->nullable();
            $table->boolean('unsupported')->default(false);
            $table->string('note', 1000)->nullable();
            $table->unique(['calculation_id', 'allocation_key'], 'customs_tax_allocation_unique');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('batch_customs_tax_calculations')->exists()) {
            throw new RuntimeException('Archive tax estimates before removing their storage.');
        }
        Schema::dropIfExists('batch_customs_tax_items');
        Schema::dropIfExists('batch_customs_tax_calculations');
    }
};
