<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    protected $connection = 'ai_chat';
    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        $schema->create('ai_conversations', function (Blueprint $t) {
            $t->uuid('id')->primary(); $t->string('owner_key')->index();
            $t->unsignedBigInteger('customer_account_id')->nullable()->index(); $t->unsignedBigInteger('customer_id')->nullable();
            $t->timestamp('expires_at')->index(); $t->timestamps();
        });
        $schema->create('ai_messages', function (Blueprint $t) {
            $t->bigIncrements('id'); $t->uuid('conversation_id'); $t->uuid('request_id'); $t->string('role', 16); $t->text('encrypted_payload'); $t->timestamp('created_at');
            $t->foreign('conversation_id')->references('id')->on('ai_conversations')->cascadeOnDelete(); $t->unique(['conversation_id', 'request_id', 'role']);
        });
        $schema->create('ai_tool_logs', function (Blueprint $t) {
            $t->bigIncrements('id'); $t->uuid('correlation_id')->index(); $t->string('tool'); $t->unsignedInteger('card_count'); $t->timestamp('created_at')->index();
        });
        $schema->create('ai_knowledge_documents', function (Blueprint $t) {
            $t->string('document_id')->primary(); $t->string('content_hash'); $t->text('metadata'); $t->timestamp('updated_at');
        });
        $schema->create('ai_knowledge_chunks', function (Blueprint $t) {
            $t->bigIncrements('id'); $t->string('document_id'); $t->text('content'); $t->text('embedding')->nullable();
            $t->foreign('document_id')->references('document_id')->on('ai_knowledge_documents')->cascadeOnDelete();
        });
        $schema->create('ai_feedback', function (Blueprint $t) {
            $t->bigIncrements('id'); $t->uuid('conversation_id'); $t->uuid('request_id'); $t->string('rating', 10); $t->timestamp('created_at');
            $t->foreign('conversation_id')->references('id')->on('ai_conversations')->cascadeOnDelete(); $t->unique(['conversation_id', 'request_id']);
        });
        $schema->create('ai_handoffs', function (Blueprint $t) {
            $t->bigIncrements('id'); $t->uuid('conversation_id'); $t->string('destination'); $t->timestamp('created_at');
            $t->foreign('conversation_id')->references('id')->on('ai_conversations')->cascadeOnDelete();
        });
    }
    public function down(): void
    {
        foreach (['ai_handoffs', 'ai_feedback', 'ai_knowledge_chunks', 'ai_knowledge_documents', 'ai_tool_logs', 'ai_messages', 'ai_conversations'] as $table) Schema::connection($this->connection)->dropIfExists($table);
    }
};
