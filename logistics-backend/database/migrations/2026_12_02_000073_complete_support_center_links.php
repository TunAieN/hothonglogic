<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_cases', function (Blueprint $t) {
            $t->foreignId('vn_batch_receipt_id')->nullable()->constrained()->restrictOnDelete();
        });
        Schema::table('refund_requests', function (Blueprint $t) {
            $t->unsignedBigInteger('reviewed_eligible_vnd')->nullable();
            $t->foreignId('basis_attachment_id')->nullable()->constrained('case_attachments')->restrictOnDelete();
        });
        Schema::create('case_staff_notifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('support_case_id')->constrained()->restrictOnDelete();
            $t->foreignId('case_action_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->unique(['case_action_id', 'user_id']);
            $t->index(['user_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('case_staff_notifications');
        Schema::table('refund_requests', function (Blueprint $t) {
            $t->dropConstrainedForeignId('basis_attachment_id');
            $t->dropColumn('reviewed_eligible_vnd');
        });
        Schema::table('support_cases', function (Blueprint $t) {
            $t->dropConstrainedForeignId('vn_batch_receipt_id');
        });
    }
};
