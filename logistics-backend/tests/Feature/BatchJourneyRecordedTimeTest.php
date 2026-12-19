<?php

namespace Tests\Feature;

use App\Models\{AuditLog, CnBatch, CnWarehouse, Role, User};
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class BatchJourneyRecordedTimeTest extends TestCase
{
    use DatabaseTransactions;

    private CnBatch $batch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        config(['business.writes_enabled' => true]);
        $role = Role::create(['name' => 'Journey time QA '.Str::random(8), 'permissions' => ['all']]);
        $user = User::query()->create(['name' => 'Journey time QA', 'email' => Str::uuid().'@qa.test',
            'password' => Str::random(32), 'role_id' => $role->id, 'status' => 'active']);
        Sanctum::actingAs($user, ['*'], 'api');
        $warehouse = CnWarehouse::create(['code' => 'JT'.Str::random(8), 'name' => 'Kho QA', 'status' => 'active']);
        $this->batch = CnBatch::create(['batch_code' => 'QA-JT-'.Str::uuid(), 'warehouse_id' => $warehouse->id,
            'status' => 'exporting', 'shipping_type' => 'normal', 'departed_at' => '2026-12-18 12:00:00',
            'total_weight' => 5]);
        $this->at('2026-12-18T12:00:00Z');
    }

    public function test_wait_before_save_uses_server_receipt_time_and_replay_keeps_it(): void
    {
        $this->getJson($this->url())->assertOk()->assertJsonPath('events.0.occurred_at', '2026-12-18T12:00:00+00:00');
        $this->at('2026-12-18T12:03:00Z');
        $input = $this->input('export_customs_processing');
        $created = $this->postJson($this->url(), $input)->assertOk()
            ->assertJsonPath('occurred_at', null)
            ->assertJsonPath('recorded_at', '2026-12-18T12:03:00+00:00')
            ->assertJsonPath('effective_at', '2026-12-18T12:03:00+00:00')
            ->assertJsonPath('time_source', 'recorded');
        $event = $this->batch->partnerTransportEvents()->sole();
        $this->assertSame('2026-12-18 12:03:00', $event->getRawOriginal('recorded_at'));
        $this->assertSame('2026-12-18 12:03:00', $event->getRawOriginal('occurred_at'));
        $this->assertSame('18/12/2026 19:03:00', $event->recorded_at->copy()->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i:s'));
        $audit = AuditLog::where('entity_id', $this->batch->id)->where('action', 'cn_batch_journey_confirmed')->sole();
        $this->assertSame('recorded', $audit->after_data['time_source']);
        $this->assertNull($audit->after_data['occurred_at']);

        $this->at('2026-12-18T12:06:00Z');
        $this->postJson($this->url(), $input + ['occurred_at' => null])->assertOk()
            ->assertJsonPath('event_id', $created->json('event_id'))
            ->assertJsonPath('recorded_at', '2026-12-18T12:03:00+00:00');
        $this->getJson($this->url())->assertOk()->assertJsonPath('events.0.time_source', 'recorded')
            ->assertJsonPath('events.0.occurred_at', null);
        $this->assertSame(1, $this->batch->partnerTransportEvents()->count());
    }

    public function test_immediately_after_dispatch_and_sequential_customs_states_use_server_time(): void
    {
        $this->postJson($this->url(), $this->input('export_customs_cleared'))->assertOk()
            ->assertJsonPath('recorded_at', '2026-12-18T12:00:00+00:00');
        $this->at('2026-12-18T12:00:01Z');
        $this->postJson($this->url(), $this->input('international_in_transit'))->assertOk();
        $this->at('2026-12-18T12:00:02Z');
        $this->postJson($this->url(), $this->input('import_customs_cleared'))->assertOk()
            ->assertJsonPath('journey_status', 'import_customs_cleared')
            ->assertJsonPath('recorded_at', '2026-12-18T12:00:02+00:00');
        $this->assertSame(3, $this->batch->partnerTransportEvents()->count());
        $this->assertDatabaseMissing('batch_customs_tax_calculations', ['cn_batch_id' => $this->batch->id]);
    }

    public function test_explicit_vietnam_time_is_persisted_as_utc_and_keeps_the_original_audit_time(): void
    {
        $this->at('2026-12-18T12:04:00Z');
        $this->postJson($this->url(), $this->input('export_customs_processing') + ['occurred_at' => '2026-12-18T19:01:24+07:00'])
            ->assertOk()->assertJsonPath('occurred_at', '2026-12-18T12:01:24+00:00')
            ->assertJsonPath('recorded_at', '2026-12-18T12:04:00+00:00')
            ->assertJsonPath('time_source', 'event');
        $event = $this->batch->partnerTransportEvents()->sole();
        $this->assertSame('2026-12-18 12:01:24', $event->getRawOriginal('occurred_at'));
        $this->assertSame('2026-12-18 12:04:00', $event->getRawOriginal('recorded_at'));
    }

    public function test_invalid_chronology_preserves_the_batch_and_rejects_unqualified_local_time(): void
    {
        $this->at('2026-12-18T12:04:00Z');
        $this->postJson($this->url(), $this->input('international_in_transit') + ['occurred_at' => '2026-12-18T18:59:59+07:00'])
            ->assertUnprocessable()->assertJsonPath('message', 'Thời gian sự kiện phải từ mốc xuất kho trở đi.');
        $this->postJson($this->url(), $this->input('international_in_transit') + ['occurred_at' => '2026-12-18T19:04:01+07:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
        $this->postJson($this->url(), $this->input('international_in_transit') + ['occurred_at' => '2026-12-18 19:03:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
        $this->assertNull($this->batch->fresh()->journey_status);
        $this->assertSame(0, $this->batch->partnerTransportEvents()->count());
    }

    public function test_late_history_with_no_partner_time_does_not_move_current_status_back(): void
    {
        $this->at('2026-12-18T12:06:00Z');
        $this->postJson($this->url(), $this->input('import_customs_cleared') + ['occurred_at' => '2026-12-18T19:02:00+07:00'])->assertOk();
        $this->at('2026-12-18T12:08:00Z');
        $this->postJson($this->url(), $this->input('export_customs_cleared'))->assertOk()
            ->assertJsonPath('journey_status', 'import_customs_cleared')->assertJsonPath('occurred_at', null);
        $this->postJson($this->url(), $this->input('international_in_transit') + ['occurred_at' => '2026-12-18T19:03:00+07:00'])
            ->assertUnprocessable()->assertJsonPath('message', 'Thời gian sự kiện không phù hợp với các mốc đã ghi nhận.');
    }

    private function url(): string
    {
        return "/api/cn-batches/{$this->batch->id}/journey";
    }

    private function input(string $next): array
    {
        return ['request_key' => (string) Str::uuid(), 'expected_status' => $this->batch->fresh()->journey_status,
            'next_status' => $next, 'source' => 'partner_notification', 'note' => 'QA thông báo từ đối tác.'];
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time));
    }
}
