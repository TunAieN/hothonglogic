<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('partner_customs_tax_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cn_batch_id')->constrained()->restrictOnDelete();
            $table->foreignId('partner_id')->constrained('logistics_partners')->restrictOnDelete();
            $table->foreignId('customs_record_id')->constrained('batch_customs_records')->restrictOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('kind', 16);
            $table->unsignedBigInteger('amount_vnd');
            $table->timestamp('occurred_at');
            $table->string('reference', 120);
            $table->string('note', 1000)->nullable();
            $table->uuid('request_key')->unique();
            $table->char('request_hash', 64);
            $table->timestamp('created_at');
            $table->unique(['partner_id', 'kind', 'reference'], 'partner_customs_tax_proof_unique');
            $table->index(['cn_batch_id', 'occurred_at']);
            $table->index(['occurred_at', 'kind']);
        });
    }

    public function down(): void
    {
        if (DB::table('partner_customs_tax_entries')->exists()) {
            throw new RuntimeException('Archive partner customs tax entries before removing their storage.');
        }
        Schema::drop('partner_customs_tax_entries');
    }
};
