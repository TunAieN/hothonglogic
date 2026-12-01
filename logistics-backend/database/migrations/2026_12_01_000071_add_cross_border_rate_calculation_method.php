<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['partner_rate_cards', 'shipping_rates'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->enum('calculation_method', ['whole_weight', 'progressive'])->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['shipping_rates', 'partner_rate_cards'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('calculation_method'));
        }
    }
};
