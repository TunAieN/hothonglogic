<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('case_work_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('support_case_id')->constrained()->restrictOnDelete();
            $t->uuid('idempotency_key')->unique();
            $t->string('kind', 40);
            $t->string('title');
            $t->string('department', 40);
            $t->foreignId('assigned_to')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->string('status', 40)->default('pending');
            $t->boolean('required')->default(true);
            $t->string('external_party')->nullable();
            $t->string('external_reference')->nullable();
            $t->timestamp('due_at')->nullable();
            $t->text('result')->nullable();
            $t->json('details')->nullable();
            $t->foreignId('evidence_attachment_id')->nullable()->constrained('case_attachments')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['support_case_id', 'status']);
        });
        Schema::create('case_resolutions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('support_case_id')->unique()->constrained()->restrictOnDelete();
            $t->string('root_cause', 80);
            $t->string('responsible_party', 80);
            $t->string('plan', 60);
            $t->text('findings');
            $t->unsignedBigInteger('compensation_limit_vnd')->default(0);
            $t->foreignId('evidence_attachment_id')->constrained('case_attachments')->restrictOnDelete();
            $t->foreignId('proposed_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });
        // Nullable only to represent approved compensation, without a fictitious receipt.
        DB::statement('ALTER TABLE refund_requests MODIFY payment_transaction_id BIGINT UNSIGNED NULL');
        Schema::table('refund_requests', function (Blueprint $t) {
            // Existing requests retain their original manual execution semantics.
            $t->string('settlement_method', 30)->default('manual');
            $t->string('source_type', 30)->default('receipt');
            $t->foreignId('source_ledger_id')->nullable()->constrained('customer_balance_ledgers')->restrictOnDelete();
            $t->foreignId('resolution_id')->nullable()->constrained('case_resolutions')->restrictOnDelete();
            $t->foreignId('credited_ledger_id')->nullable()->unique()->constrained('customer_balance_ledgers')->restrictOnDelete();
            $t->json('settlement_snapshot')->nullable();
            $t->foreignId('reversal_requested_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('reversal_approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->text('reversal_reason')->nullable();
            $t->foreignId('reversal_ledger_id')->nullable()->unique()->constrained('customer_balance_ledgers')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Never erase financial records as an automatic rollback.
        if (DB::table('refund_requests')->where(fn ($q) => $q->whereNotNull('credited_ledger_id')->orWhere('source_type', '!=', 'receipt'))->exists()
            || DB::table('case_work_items')->exists() || DB::table('case_resolutions')->exists()) {
            throw new LogicException('Support settlement data exists; preserve schema and deploy a forward fix.');
        }
        Schema::table('refund_requests', function (Blueprint $t) {
            foreach (['source_ledger_id', 'resolution_id', 'credited_ledger_id', 'reversal_requested_by', 'reversal_approved_by', 'reversal_ledger_id'] as $column) {
                $t->dropConstrainedForeignId($column);
            }
            $t->dropColumn(['settlement_method', 'source_type', 'settlement_snapshot', 'reversal_reason']);
        });
        DB::statement('ALTER TABLE refund_requests MODIFY payment_transaction_id BIGINT UNSIGNED NOT NULL');
        Schema::drop('case_resolutions');
        Schema::drop('case_work_items');
    }
};
