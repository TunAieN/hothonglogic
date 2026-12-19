<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cn_batches', function (Blueprint $t) {
            $t->string('journey_status', 50)->nullable()->index();
            $t->boolean('journey_required')->default(false);
        });
        Schema::table('partner_transport_events', function (Blueprint $t) {
            $t->unsignedBigInteger('partner_id')->nullable()->change();
            $t->string('previous_status', 50)->nullable();
            $t->uuid('request_key')->nullable();
            $t->char('request_hash', 64)->nullable();
            $t->unique(['cn_batch_id', 'request_key'], 'batch_journey_request_unique');
        });
        Schema::create('batch_customs_records', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cn_batch_id')->constrained();
            $t->foreignId('event_id')->constrained('partner_transport_events');
            $t->string('direction', 10);
            $t->string('reference', 150)->nullable();
            $t->string('procedure_provider', 255)->nullable();
            $t->timestamps();
            $t->index(['cn_batch_id', 'direction']);
        });
        Schema::table('partner_evidences', function (Blueprint $t) {
            $t->unsignedBigInteger('partner_id')->nullable()->change();
            $t->foreignId('transport_event_id')->nullable()->constrained('partner_transport_events');
            $t->string('original_name', 255)->nullable();
            $t->string('mime', 100)->nullable();
            $t->unsignedBigInteger('size')->nullable();
        });
    }

    public function down(): void
    {
        // Never silently discard confirmed history/documents on rollback.
        if (DB::table('partner_transport_events')->whereNotNull('request_key')->exists()
            || DB::table('batch_customs_records')->exists()
            || DB::table('partner_evidences')->whereNotNull('transport_event_id')->exists()
            || DB::table('cn_batches')->where('journey_required', true)->exists()) {
            throw new RuntimeException('Archive journey data and roll back application first; schema rollback refused while in use.');
        }
        Schema::table('partner_evidences', function (Blueprint $t) {
            $t->dropConstrainedForeignId('transport_event_id');
            $t->dropColumn(['original_name', 'mime', 'size']);
        });
        Schema::dropIfExists('batch_customs_records');
        Schema::table('partner_transport_events', function (Blueprint $t) {
            $t->dropUnique('batch_journey_request_unique');
            $t->dropColumn(['previous_status', 'request_key', 'request_hash']);
        });
        Schema::table('cn_batches', function (Blueprint $t) {
            $t->dropIndex(['journey_status']);
            $t->dropColumn(['journey_status', 'journey_required']);
        });
        // Nullable partner IDs are intentionally retained: old events may have no partner.
    }
};
