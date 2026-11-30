<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ghn_staging_dispatches', function (Blueprint $table) {
            $table->timestamp('cod_collected_at')->nullable();
            $table->timestamp('cod_transferred_at')->nullable();
        });
        Schema::create('ghn_cod_qa_settlements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->string('statement_reference', 100);
            $table->date('period_from');
            $table->date('period_to');
            $table->string('statement_evidence', 250);
            $table->unsignedBigInteger('expected_vnd');
            $table->string('bank_reference', 150)->nullable()->unique();
            $table->string('bank_evidence', 250)->nullable();
            $table->timestamp('bank_received_at')->nullable();
            $table->unsignedBigInteger('received_vnd')->nullable();
            $table->string('status', 32)->index();
            $table->foreignId('submitted_by')->constrained('users');
            $table->foreignId('bank_recorded_by')->nullable()->constrained('users');
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'statement_reference'], 'ghn_qa_statement_unique');
        });
        Schema::create('ghn_cod_qa_settlement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('settlement_id')->constrained('ghn_cod_qa_settlements');
            $table->foreignId('dispatch_id')->unique()->constrained('ghn_staging_dispatches');
            $table->unsignedBigInteger('gross_vnd');
            $table->unsignedBigInteger('fee_vnd');
            $table->bigInteger('adjustment_vnd');
            $table->string('adjustment_reason', 250)->nullable();
            $table->unsignedBigInteger('net_vnd');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ghn_cod_qa_settlement_lines');
        Schema::dropIfExists('ghn_cod_qa_settlements');
        Schema::table('ghn_staging_dispatches', fn (Blueprint $table) => $table->dropColumn(['cod_collected_at', 'cod_transferred_at']));
    }
};
