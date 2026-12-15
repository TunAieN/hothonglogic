<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_service_requests', fn (Blueprint $t) => $t->unsignedTinyInteger('active_slot')->nullable()->default(1));
        DB::table('order_service_requests')->where('status', 'cancelled')->update(['active_slot' => null]);
        Schema::table('order_service_requests', function (Blueprint $t) {
            $t->unique(['order_id', 'service_id', 'active_slot'], 'service_request_active_unique');
            $t->dropUnique(['order_id', 'service_id']);
        });
        DB::statement("ALTER TABLE order_service_requests ADD CONSTRAINT service_request_active_state CHECK ((status = 'cancelled' AND active_slot IS NULL) OR (status <> 'cancelled' AND active_slot IS NOT NULL AND active_slot = 1))");
    }

    public function down(): void
    {
        if (DB::table('order_service_requests')->select('order_id', 'service_id')->groupBy('order_id', 'service_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Giữ lịch sử đăng ký lại dịch vụ; không rollback schema bằng cách xóa dữ liệu.');
        }
        DB::statement('ALTER TABLE order_service_requests DROP CHECK service_request_active_state');
        Schema::table('order_service_requests', function (Blueprint $t) {
            $t->unique(['order_id', 'service_id']);
            $t->dropUnique('service_request_active_unique');
            $t->dropColumn('active_slot');
        });
    }
};
