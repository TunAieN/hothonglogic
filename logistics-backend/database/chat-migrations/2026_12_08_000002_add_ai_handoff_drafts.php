<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    protected $connection = 'ai_chat';
    public function up(): void
    {
        Schema::connection($this->connection)->table('ai_handoffs', function (Blueprint $t) { $t->uuid('token')->nullable()->unique(); $t->text('encrypted_payload')->nullable(); });
    }
    public function down(): void
    {
        Schema::connection($this->connection)->table('ai_handoffs', function (Blueprint $t) { $t->dropUnique(['token']); $t->dropColumn(['token', 'encrypted_payload']); });
    }
};
