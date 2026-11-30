<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipping_tasks', function (Blueprint $table) {
            $table->string('staging_cargo_description', 500)->nullable();
        });
        Schema::create('ghn_staging_dispatches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipping_task_id')->unique()->constrained();
            $table->foreignId('payment_voucher_id')->constrained();
            $table->foreignId('shipment_id')->unique()->constrained();
            $table->unsignedBigInteger('shop_id');
            $table->string('client_order_code', 50)->unique();
            $table->string('order_code', 50)->nullable();
            $table->unique(['shop_id', 'order_code']);
            $table->string('state', 20);
            $table->text('payload');
            $table->unsignedInteger('cod_vnd');
            $table->string('carrier_status', 40)->nullable();
            $table->string('carrier_cod_state', 24)->nullable();
            $table->timestamp('carrier_updated_at', 6)->nullable();
            $table->timestamp('attempted_at')->nullable();
            $table->string('failure', 40)->nullable();
            $table->string('demo_state', 32)->default('ready');
            $table->json('demo_settlement')->nullable();
            $table->index(['payment_voucher_id', 'state']);
            $table->timestamps();
        });
        Schema::table('shipment_tracking_events', function (Blueprint $table) {
            $table->string('source', 30)->nullable();
            $table->string('event_key', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('shipment_tracking_events', function (Blueprint $table) {
            $table->dropUnique(['event_key']);
            $table->dropColumn(['source', 'event_key']);
        });
        Schema::dropIfExists('ghn_staging_dispatches');
        Schema::table('shipping_tasks', fn (Blueprint $table) => $table->dropColumn('staging_cargo_description'));
    }
};
