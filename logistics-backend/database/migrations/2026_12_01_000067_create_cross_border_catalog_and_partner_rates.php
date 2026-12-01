<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $catalog = [
            'cross_border_services' => ['cross_border_services_code_unique', 'cross_border_service_eta_check'],
            'cross_border_routes' => ['cross_border_routes_code_unique', 'cross_border_routes_cn_warehouse_id_foreign', 'cross_border_routes_vn_warehouse_id_foreign'],
            'logistics_partners' => ['logistics_partners_code_unique'],
            'partner_service_offerings' => ['partner_offerings_partner_route_service_unique', 'partner_offerings_partner_id_unique', 'partner_service_offerings_partner_id_foreign', 'partner_service_offerings_route_id_foreign', 'partner_service_offerings_service_id_foreign'],
            'partner_rate_cards' => ['partner_rate_cards_code_unique', 'partner_rate_cards_partner_id_unique', 'partner_rate_cards_offering_fk', 'partner_rate_card_dates_check'],
            'partner_rate_tiers' => ['partner_rate_tiers_rate_card_id_sort_order_unique', 'partner_rate_tiers_rate_card_id_foreign', 'partner_rate_tier_bounds_check'],
        ];

        if (array_filter(array_keys($catalog), fn ($table) => Schema::hasTable($table))) {
            // MySQL committed the six empty tables before the initial trigger deployment failed.
            foreach ($catalog as $table => $constraints) {
                $actual = DB::table('information_schema.table_constraints')
                    ->where('constraint_schema', DB::getDatabaseName())
                    ->where('table_name', $table)
                    ->selectRaw('CONSTRAINT_NAME AS name')->pluck('name')->all();
                if (array_diff(['PRIMARY', ...$constraints], $actual) || DB::table($table)->exists()) {
                    throw new RuntimeException("Unexpected partial cross-border schema in {$table}.");
                }
            }

            return;
        }

        Schema::create('cross_border_services', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('eta_min_days');
            $table->unsignedSmallInteger('eta_max_days');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(false);
            $table->boolean('is_demo')->default(false);
            $table->timestamps();
        });

        Schema::create('cross_border_routes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 150);
            $table->foreignId('cn_warehouse_id')->constrained();
            $table->foreignId('vn_warehouse_id')->constrained();
            $table->text('description')->nullable();
            $table->string('status', 20)->default('inactive');
            $table->boolean('is_demo')->default(false);
            $table->timestamps();
        });

        Schema::create('logistics_partners', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 150);
            $table->string('contact_name', 150)->nullable();
            $table->string('contact_phone', 30)->nullable();
            $table->string('contact_email')->nullable();
            $table->string('status', 20)->default('inactive');
            $table->boolean('is_demo')->default(false);
            $table->text('note')->nullable();
            $table->timestamps();
        });

        Schema::create('partner_service_offerings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->constrained('logistics_partners');
            $table->foreignId('route_id')->constrained('cross_border_routes');
            $table->foreignId('service_id')->constrained('cross_border_services');
            $table->boolean('is_active')->default(false);
            $table->timestamps();
            $table->unique(['partner_id', 'route_id', 'service_id'], 'partner_offerings_partner_route_service_unique');
            $table->unique(['partner_id', 'id'], 'partner_offerings_partner_id_unique');
        });

        Schema::create('partner_rate_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id');
            $table->foreignId('partner_service_offering_id');
            $table->string('code', 60)->unique();
            $table->string('name', 150);
            $table->char('currency', 3);
            $table->string('pricing_basis', 40);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_demo')->default(false);
            $table->timestamps();
            $table->foreign(['partner_id', 'partner_service_offering_id'], 'partner_rate_cards_offering_fk')
                ->references(['partner_id', 'id'])->on('partner_service_offerings');
            $table->unique(['partner_id', 'id'], 'partner_rate_cards_partner_id_unique');
        });

        Schema::create('partner_rate_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rate_card_id')->constrained('partner_rate_cards');
            $table->decimal('min_weight', 12, 3);
            $table->decimal('max_weight', 12, 3)->nullable();
            $table->decimal('unit_price', 15, 2);
            $table->unsignedSmallInteger('sort_order');
            $table->timestamps();
            $table->unique(['rate_card_id', 'sort_order']);
            $table->index(['rate_card_id', 'min_weight']);
        });

        DB::statement('ALTER TABLE cross_border_services ADD CONSTRAINT cross_border_service_eta_check CHECK (eta_min_days <= eta_max_days)');
        DB::statement('ALTER TABLE partner_rate_cards ADD CONSTRAINT partner_rate_card_dates_check CHECK (effective_to IS NULL OR effective_to >= effective_from)');
        DB::statement('ALTER TABLE partner_rate_tiers ADD CONSTRAINT partner_rate_tier_bounds_check CHECK (min_weight >= 0 AND (max_weight IS NULL OR max_weight > min_weight) AND unit_price >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_rate_tiers');
        Schema::dropIfExists('partner_rate_cards');
        Schema::dropIfExists('partner_service_offerings');
        Schema::dropIfExists('logistics_partners');
        Schema::dropIfExists('cross_border_routes');
        Schema::dropIfExists('cross_border_services');
    }
};
