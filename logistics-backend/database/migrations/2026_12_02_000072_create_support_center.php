<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_cases', function (Blueprint $t) {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('type', 30)->index();
            $t->string('category', 80);
            $t->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('cn_package_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('vn_package_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('source_key', 100)->nullable()->unique();
            $t->uuid('idempotency_key')->unique();
            $t->string('request_hash', 64);
            $t->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('customer_account_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('assigned_to')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('department', 40)->default('customer_service');
            $t->string('priority', 20)->default('normal');
            $t->string('status', 30)->default('open')->index();
            $t->string('title');
            $t->text('description');
            $t->text('result')->nullable();
            $t->timestamp('due_at')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['customer_id', 'updated_at']);
        });
        Schema::create('case_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('support_case_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('customer_account_id')->nullable()->constrained()->restrictOnDelete();
            $t->boolean('internal')->default(false);
            $t->text('body');
            $t->uuid('idempotency_key')->unique();
            $t->timestamps();
        });
        Schema::create('case_attachments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('support_case_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('customer_account_id')->nullable()->constrained()->restrictOnDelete();
            $t->boolean('internal')->default(false);
            $t->string('path');
            $t->string('name');
            $t->string('mime', 100);
            $t->unsignedInteger('size');
            $t->timestamps();
        });
        Schema::create('case_actions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('support_case_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('customer_account_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('action', 60);
            $t->boolean('internal')->default(false);
            $t->json('data')->nullable();
            $t->timestamps();
        });
        Schema::create('refund_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('support_case_id')->constrained()->restrictOnDelete();
            $t->foreignId('payment_transaction_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('amount_vnd');
            $t->unsignedBigInteger('deduction_vnd')->default(0);
            $t->text('reason');
            $t->text('review_note')->nullable();
            $t->string('status', 30)->default('proposed');
            $t->foreignId('proposed_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('executed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('reconciled_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('receipt_attachment_id')->nullable()->constrained('case_attachments')->restrictOnDelete();
            $t->string('payment_reference', 150)->nullable()->unique();
            $t->uuid('idempotency_key')->unique();
            $t->timestamp('executed_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['refund_requests', 'case_actions', 'case_attachments', 'case_messages', 'support_cases'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
