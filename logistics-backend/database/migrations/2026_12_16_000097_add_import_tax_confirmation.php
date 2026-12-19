<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('cn_batches', function (Blueprint $table) {
            $table->boolean('tax_confirmation_required')->default(false);
        });
        Schema::table('batch_customs_tax_calculations', function (Blueprint $table) {
            $table->foreignId('customs_record_id')->nullable()->unique()->constrained('batch_customs_records')->restrictOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('tax_obligation', 24)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('batch_customs_tax_calculations')->where('status', 'confirmed')->exists()) {
            throw new RuntimeException('Archive confirmed tax records before removing their schema.');
        }
        Schema::table('batch_customs_tax_calculations', function (Blueprint $table) {
            $table->dropForeign(['customs_record_id']);
            $table->dropForeign(['confirmed_by']);
            $table->dropUnique(['customs_record_id']);
            $table->dropColumn(['customs_record_id', 'confirmed_by', 'confirmed_at', 'tax_obligation']);
        });
        Schema::table('cn_batches', fn (Blueprint $table) => $table->dropColumn('tax_confirmation_required'));
    }
};
