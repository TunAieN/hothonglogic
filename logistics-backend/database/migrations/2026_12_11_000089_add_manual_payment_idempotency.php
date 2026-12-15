<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_transactions', function (Blueprint $table) {
            $table->string('manual_idempotency_key', 64)->nullable()->unique('payment_transactions_manual_key_unique');
            $table->char('manual_request_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_transactions', function (Blueprint $table) {
            $table->dropUnique('payment_transactions_manual_key_unique');
            $table->dropColumn(['manual_idempotency_key', 'manual_request_hash']);
        });
    }
};
