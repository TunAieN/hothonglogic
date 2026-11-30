<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ghn_cod_qa_settlement_lines', function (Blueprint $table) {
            $table->foreignId('payment_transaction_id')->nullable()->unique('ghn_qa_line_payment_unique')
                ->constrained('payment_transactions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ghn_cod_qa_settlement_lines', function (Blueprint $table) {
            $table->dropForeign(['payment_transaction_id']);
            $table->dropUnique('ghn_qa_line_payment_unique');
            $table->dropColumn('payment_transaction_id');
        });
    }
};
