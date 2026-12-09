<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('order_purchase_assignments')) {
            Schema::create('order_purchase_assignments', function (Blueprint $t) {
                $t->foreignId('order_id')->primary()->constrained('orders')->restrictOnDelete();
                $t->foreignId('owner_id')->constrained('users')->restrictOnDelete();
                $t->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
                $t->timestamp('assigned_at');
                $t->timestamp('accepted_at')->nullable();
                $t->timestamp('started_at')->nullable();
                $t->unsignedInteger('version')->default(1);
                $t->timestamps();
                $t->index(['owner_id', 'accepted_at']);
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Giữ lịch sử phân công mua hàng; không tự xóa ownership khi rollback source.');
    }
};
