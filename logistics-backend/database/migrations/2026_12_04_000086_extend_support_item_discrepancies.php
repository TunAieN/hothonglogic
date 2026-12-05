<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vn_package_items', function (Blueprint $t) {
            $t->unsignedInteger('damaged_quantity')->nullable();
            $t->string('discrepancy_type', 30)->nullable();
            $t->string('received_sku')->nullable();
            $t->string('received_variant')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('vn_package_items')->whereNotNull('damaged_quantity')->orWhereNotNull('discrepancy_type')->orWhereNotNull('received_sku')->orWhereNotNull('received_variant')->exists()) {
            throw new LogicException('Inspection evidence exists; preserve additive columns and deploy a forward fix.');
        }
        Schema::table('vn_package_items', fn (Blueprint $t) => $t->dropColumn(['damaged_quantity', 'discrepancy_type', 'received_sku', 'received_variant']));
    }
};
