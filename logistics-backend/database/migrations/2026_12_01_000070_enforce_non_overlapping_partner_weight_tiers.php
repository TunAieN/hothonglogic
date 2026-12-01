<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Ranges use (min_weight, max_weight]. Each tier after the first starts at
        // the previous tier's upper bound, so an unbounded tier must come last.
        DB::statement('
            ALTER TABLE partner_rate_tiers
                ADD previous_sort_order SMALLINT UNSIGNED
                    GENERATED ALWAYS AS (CASE WHEN sort_order > 1 THEN sort_order - 1 END) STORED,
                ADD CONSTRAINT partner_rate_tiers_positive_sort_check CHECK (sort_order >= 1),
                ADD UNIQUE KEY partner_rate_tiers_card_sort_upper_unique (rate_card_id, sort_order, max_weight)
        ');
        // MySQL resolves self-referencing foreign keys against existing indexes.
        DB::statement('
            ALTER TABLE partner_rate_tiers
                ADD CONSTRAINT partner_rate_tiers_previous_bound_fk
                    FOREIGN KEY (rate_card_id, previous_sort_order, min_weight)
                    REFERENCES partner_rate_tiers (rate_card_id, sort_order, max_weight)
        ');
    }

    public function down(): void
    {
        DB::statement('
            ALTER TABLE partner_rate_tiers
                DROP FOREIGN KEY partner_rate_tiers_previous_bound_fk,
                DROP INDEX partner_rate_tiers_card_sort_upper_unique,
                DROP CHECK partner_rate_tiers_positive_sort_check,
                DROP COLUMN previous_sort_order
        ');
    }
};
