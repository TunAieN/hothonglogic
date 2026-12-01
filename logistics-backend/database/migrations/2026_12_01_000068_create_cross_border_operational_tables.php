<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_cross_border_services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained();
            $table->foreignId('service_id')->constrained('cross_border_services');
            $table->enum('status', ['requested', 'confirmed', 'change_requested', 'cancelled'])->default('requested');
            $table->dateTime('selected_at');
            $table->dateTime('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->text('note')->nullable();
            $table->timestamps();
        });

        Schema::create('partner_batch_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cn_batch_id')->unique()->constrained();
            $table->foreignId('partner_id')->constrained('logistics_partners');
            $table->foreignId('rate_card_id')->nullable();
            $table->char('currency', 3);
            $table->decimal('chargeable_weight', 12, 3);
            $table->decimal('estimated_total', 16, 2)->nullable();
            $table->decimal('confirmed_total', 16, 2)->nullable();
            $table->decimal('surcharge_total', 16, 2)->default(0);
            $table->string('status', 30)->default('draft');
            $table->json('rate_snapshot')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('confirmed_at')->nullable();
            $table->timestamps();
            $table->foreign(['partner_id', 'rate_card_id'], 'partner_batch_costs_rate_card_fk')
                ->references(['partner_id', 'id'])->on('partner_rate_cards');
        });

        Schema::create('partner_batch_cost_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_batch_cost_id')->constrained();
            $table->foreignId('cn_package_id')->constrained();
            $table->decimal('allocated_weight', 12, 3);
            $table->decimal('allocated_amount', 16, 2);
            $table->timestamps();
            $table->unique(['partner_batch_cost_id', 'cn_package_id'], 'partner_cost_allocations_cost_package_unique');
        });

        Schema::create('partner_transport_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cn_batch_id')->constrained();
            $table->foreignId('partner_id')->constrained('logistics_partners');
            $table->string('event_code', 50);
            $table->text('description')->nullable();
            $table->string('location', 255)->nullable();
            $table->dateTime('occurred_at');
            $table->dateTime('recorded_at')->useCurrent();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 40);
            $table->string('event_key', 150);
            $table->timestamps();
            $table->unique(['cn_batch_id', 'partner_id', 'source', 'event_key'], 'partner_events_source_key_unique');
            $table->index(['cn_batch_id', 'occurred_at']);
        });

        Schema::create('partner_evidences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cn_batch_id')->constrained();
            $table->foreignId('cn_package_id')->nullable()->constrained();
            $table->foreignId('partner_id')->constrained('logistics_partners');
            $table->string('evidence_type', 50);
            $table->string('storage_path', 512);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('partner_user_warehouses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->constrained('logistics_partners');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cn_warehouse_id')->constrained();
            $table->timestamps();
            $table->unique(['user_id', 'partner_id', 'cn_warehouse_id'], 'partner_user_warehouses_assignment_unique');
        });

        DB::statement('ALTER TABLE order_cross_border_services ADD CONSTRAINT order_cross_border_service_version_check CHECK (version >= 1)');
        DB::statement('ALTER TABLE partner_batch_costs ADD CONSTRAINT partner_batch_costs_amount_check CHECK (chargeable_weight >= 0 AND estimated_total >= 0 AND confirmed_total >= 0 AND surcharge_total >= 0)');
        DB::statement('ALTER TABLE partner_batch_cost_allocations ADD CONSTRAINT partner_cost_allocations_amount_check CHECK (allocated_weight >= 0 AND allocated_amount >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_user_warehouses');
        Schema::dropIfExists('partner_evidences');
        Schema::dropIfExists('partner_transport_events');
        Schema::dropIfExists('partner_batch_cost_allocations');
        Schema::dropIfExists('partner_batch_costs');
        Schema::dropIfExists('order_cross_border_services');
    }
};
