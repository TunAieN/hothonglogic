<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $status = collect(Schema::getColumns('exports'))->firstWhere('name', 'status');
        if (($status['type'] ?? null) === 'varchar(30)') {
            return;
        }
        if (($status['type_name'] ?? null) !== 'enum') {
            throw new RuntimeException('Kiểu cột exports.status không phù hợp. Cần đối chiếu schema trước khi triển khai.');
        }

        Schema::table('exports', function (Blueprint $table) use ($status) {
            $table->string('status', 30)
                ->collation($status['collation'])
                ->nullable($status['nullable'])
                ->default($status['default'])
                ->comment($status['comment'])
                ->change();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Rollback mã ứng dụng với exports.status dạng VARCHAR(30) để giữ lịch sử và các trạng thái đã ghi.');
    }
};
