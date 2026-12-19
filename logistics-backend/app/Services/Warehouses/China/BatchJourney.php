<?php

namespace App\Services\Warehouses\China;

use App\Models\{AuditLog, CnBatch, PartnerTransportEvent, User};
use App\Services\Auth\PermissionService;
use App\Support\BusinessWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Storage};
use Ramsey\Uuid\Uuid;
use Illuminate\Validation\ValidationException;

final class BatchJourney
{
    public const STEPS = ['export_customs_processing', 'export_customs_cleared', 'international_in_transit',
        'import_customs_processing', 'import_customs_cleared', 'vn_warehouse_in_transit'];
    public const EXCEPTIONS = ['customs_held', 'customs_missing_documents', 'customs_awaiting_partner', 'customs_partial'];
    public const SUPPLEMENT = 'customs_documents_added';
    public const SOURCES = ['partner_notification', 'partner_tracking', 'customs_document', 'other'];

    public static function permission(string $next): string
    {
        return match ($next) {
            self::SUPPLEMENT => 'cn_batches.customs_documents',
            'export_customs_cleared' => 'cn_batches.customs_export',
            'import_customs_cleared' => 'cn_batches.customs_import',
            default => 'cn_batches.journey_update',
        };
    }

    public static function next(?string $current): ?string
    {
        if ($current === null) return self::STEPS[0];
        $index = array_search($current, self::STEPS, true);
        return $index === false ? null : (self::STEPS[$index + 1] ?? null);
    }

    private static function rank(?string $status): int
    {
        $index = array_search($status, self::STEPS, true);
        return $index === false ? -1 : $index;
    }

    private static function mayAdvance(CnBatch $batch): bool
    {
        return $batch->status === CnBatch::STATUS_EXPORTING && ! $batch->vnBatchReceipt()->exists();
    }

    public function choices(CnBatch $batch, User $actor, iterable $events): array
    {
        if (! $batch->departed_at || ! in_array($batch->status, ['exporting', 'arrived_vn', 'completed'], true)) return [];
        $permissions = app(PermissionService::class);
        $current = self::rank($batch->journey_status);
        $seen = collect($events)->pluck('event_code')->all();
        $canAdvance = self::mayAdvance($batch);
        $result = [];
        foreach (self::STEPS as $rank => $code) {
            if ($rank === $current || in_array($code, $seen, true) || ($rank > $current && ! $canAdvance)) continue;
            if ($code === 'vn_warehouse_in_transit' && ! in_array('import_customs_cleared', $seen, true)) continue;
            if ($permissions->allows($actor, self::permission($code))) {
                $result[] = ['status' => $code, 'mode' => $rank < $current ? 'history' : 'advance'];
            }
        }
        if ($canAdvance && $current < self::rank('import_customs_cleared')
            && $permissions->allows($actor, 'cn_batches.journey_update')) {
            foreach (self::EXCEPTIONS as $code) $result[] = ['status' => $code, 'mode' => 'exception'];
        }
        if (in_array('export_customs_cleared', $seen, true) || in_array('import_customs_cleared', $seen, true)) {
            if ($permissions->allows($actor, 'cn_batches.customs_documents')) {
                $result[] = ['status' => self::SUPPLEMENT, 'mode' => 'documents'];
            }
        }
        return $result;
    }

    public function transition(int $id, array $input, User $actor, array $files = [], ?CarbonImmutable $recordedAt = null): PartnerTransportEvent
    {
        $recordedAt ??= CarbonImmutable::now('UTC');
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $permissions = app(PermissionService::class);
        $permissions->authorize($actor, 'cn_batches.read');
        $permissions->authorize($actor, 'cn_batches.journey_read');
        $permissions->authorize($actor, self::permission($input['next_status']));
        try { app(\App\GraphQL\Resolvers\CnBatchResolver::class)->show(null, ['id' => $id]); }
        catch (\App\Exceptions\CnPackageInputException $e) { abort($e->status, $e->getMessage()); }
        $hashInput = $input;
        unset($hashInput['request_key']);
        if (($hashInput['occurred_at'] ?? null) === null) {
            unset($hashInput['occurred_at']);
        }
        $hashInput['files'] = array_map(fn ($f) => ['name' => $f->getClientOriginalName(), 'sha256' => hash_file('sha256', $f->getRealPath())], $files);
        ksort($hashInput);
        $hash = hash('sha256', json_encode($hashInput, JSON_THROW_ON_ERROR));
        $stored = [];
        try {
            return DB::transaction(function () use ($id, $input, $actor, $hash, $files, $recordedAt, &$stored) {
                $batch = CnBatch::whereKey($id)->lockForUpdate()->firstOrFail();
                // Serialize both same-key retries and independent concurrent staff requests on the batch row.
                $existing = PartnerTransportEvent::where('cn_batch_id', $id)->where('request_key', $input['request_key'])->first();
                if ($existing) {
                    abort_unless((int) $existing->recorded_by === (int) $actor->id && hash_equals($existing->request_hash, $hash), 409,
                        'Khóa yêu cầu đã được sử dụng với dữ liệu khác.');
                    return $existing;
                }
                abort_unless(($input['expected_status'] ?? null) === $batch->journey_status, 409,
                    'Trạng thái đã thay đổi. Vui lòng tải lại hành trình.');
                $events = $batch->partnerTransportEvents()->get();
                $status = $input['next_status'];
                $choice = collect($this->choices($batch, $actor, $events))->firstWhere('status', $status);
                abort_unless($choice, 409, 'Không thể ghi nhận mốc này hoặc mốc đã tồn tại.');
                $occurredAt = isset($input['occurred_at']) ? self::eventTime($input['occurred_at'], $recordedAt) : null;
                $time = $occurredAt ?? $recordedAt;
                abort_if($time->lt($batch->departed_at), 422, 'Thời gian sự kiện phải từ mốc xuất kho trở đi.');
                $details = trim($input['note'] ?? '');
                if ($input['source'] === 'other' && $details === '') {
                    throw ValidationException::withMessages(['note' => 'Cần giải thích nguồn thông tin khác.']);
                }
                $direction = match ($status) { 'export_customs_cleared' => 'export', 'import_customs_cleared' => 'import', default => null };
                $record = null;
                if ($choice['mode'] === 'documents') {
                    $record = DB::table('batch_customs_records')->where('cn_batch_id', $id)->find($input['customs_record_id'] ?? 0);
                    abort_unless($record, 404, 'Không tìm thấy hồ sơ thông quan thuộc lô.');
                    abort_unless($files || trim($input['reference'] ?? '') !== '' || trim($input['procedure_provider'] ?? '') !== '',
                        422, 'Cần bổ sung mã, đơn vị thực hiện hoặc chứng từ.');
                    abort_if(($record->reference && ! empty($input['reference'])) || ($record->procedure_provider && ! empty($input['procedure_provider'])),
                        409, 'Thông tin hồ sơ đã có. Lịch sử hồ sơ được bảo toàn.');
                } else {
                    abort_if(isset($input['customs_record_id']), 422, 'Chỉ chọn hồ sơ khi bổ sung chứng từ.');
                    if ($direction) {
                        abort_if($direction === 'import' && $input['source'] === 'other', 422,
                            'Thông quan nhập khẩu cần nguồn từ đối tác hoặc chứng từ hải quan.');
                        abort_if($details === '' && trim($input['reference'] ?? '') === '' && ! $files,
                            422, 'Cần nêu căn cứ thông quan hoặc cung cấp mã tham chiếu/chứng từ.');
                    } else {
                        abort_if($files || ! empty($input['reference']) || ! empty($input['procedure_provider']), 422,
                            'Chứng từ và hồ sơ chỉ thuộc thao tác thông quan.');
                    }
                }
                if ($choice['mode'] === 'exception') {
                    abort_if($details === '', 422, 'Cần ghi lý do và thông tin xử lý của đối tác.');
                    abort_if($events->contains(fn ($e) => $e->event_code === $status && $e->occurred_at->eq($time)
                        && $e->source === $input['source'] && $e->description === $details), 409, 'Thông tin ngoại lệ đã được ghi nhận.');
                }
                // A system recording time does not establish when a past event happened.
                if ($occurredAt && in_array($choice['mode'], ['advance', 'history'], true)) {
                    $rank = self::rank($status);
                    foreach ($events as $e) {
                        $other = self::rank($e->event_code);
                        if ($other < 0) continue;
                        abort_if(($other < $rank && ! $e->usesRecordedTime() && $occurredAt->lt($e->occurred_at))
                            || ($other > $rank && $occurredAt->gt($e->occurred_at)), 422,
                            'Thời gian sự kiện không phù hợp với các mốc đã ghi nhận.');
                    }
                }
                $returnAt = null;
                if (! empty($input['return_occurred_at'])) {
                    abort_unless($status === 'import_customs_cleared' && $choice['mode'] === 'advance', 422, 'Chỉ ghi nhận đi tiếp khi có kết quả thông quan.');
                    app(PermissionService::class)->authorize($actor, self::permission('vn_warehouse_in_transit'));
                    $returnAt = self::eventTime($input['return_occurred_at'], $recordedAt);
                    abort_if($returnAt->lt($occurredAt ?? $batch->departed_at), 422,
                        $occurredAt ? 'Giờ về kho phải từ mốc thông quan trở đi.' : 'Giờ về kho phải từ mốc xuất kho trở đi.');
                }
                $event = $this->record($batch, $actor, $status, $recordedAt, $occurredAt, $input, $input['request_key'], $hash);
                if ($direction) {
                    DB::table('batch_customs_records')->insert(['cn_batch_id' => $id, 'event_id' => $event->id,
                        'direction' => $direction, 'reference' => $input['reference'] ?? null,
                        'procedure_provider' => $input['procedure_provider'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
                } elseif ($record) {
                    DB::table('batch_customs_records')->where('id', $record->id)->update([
                        'reference' => $record->reference ?: ($input['reference'] ?? null),
                        'procedure_provider' => $record->procedure_provider ?: ($input['procedure_provider'] ?? null), 'updated_at' => now(),
                    ]);
                }
                foreach ($files as $file) {
                    $eventId = $record?->event_id ?? $event->id;
                    $digest = hash_file('sha256', $file->getRealPath());
                    foreach ($batch->partnerEvidences()->where('transport_event_id', $eventId)->pluck('storage_path') as $path) {
                        if (Storage::disk('local')->exists($path)) {
                            abort_if(hash_equals($digest, hash('sha256', Storage::disk('local')->get($path))), 409, 'Chứng từ này đã được ghi nhận.');
                        }
                    }
                    $path = $file->store('customs/'.$id.'/'.$eventId, 'local');
                    abort_unless($path, 500, 'Không lưu được chứng từ.');
                    $stored[] = $path;
                    $evidence = new \App\Models\PartnerEvidence;
                    $evidence->forceFill(['cn_batch_id' => $id, 'partner_id' => $batch->logistics_partner_id,
                        'transport_event_id' => $eventId, 'evidence_type' => 'customs_'.($record?->direction ?? $direction),
                        'storage_path' => $path, 'uploaded_by' => $actor->id,
                        'original_name' => basename(str_replace('\\', '/', $file->getClientOriginalName())),
                        'mime' => $file->getMimeType(), 'size' => $file->getSize()])->save();
                }
                $before = $batch->journey_status;
                $returnEvent = null;
                if ($choice['mode'] === 'advance') {
                    if ($returnAt) {
                        $returnKey = Uuid::uuid5(Uuid::NAMESPACE_URL, 'viettrung:batch-return:'.$event->request_key)->toString();
                        $returnEvent = $this->record($batch, $actor, 'vn_warehouse_in_transit', $recordedAt, $returnAt,
                            ['source' => $input['source']], $returnKey, $hash, $status);
                    }
                    $batch->forceFill(['journey_status' => $returnEvent?->event_code ?? $status, 'journey_required' => true])->save();
                }
                AuditLog::create(['user_id' => $actor->id, 'action' => 'cn_batch_journey_confirmed',
                    'entity_type' => CnBatch::class, 'entity_id' => $id,
                    'before_data' => ['journey_status' => $before, 'customs_reference' => $record?->reference],
                    'after_data' => ['journey_status' => $batch->journey_status, 'event_id' => $event->id,
                        'return_event_id' => $returnEvent?->id, 'mode' => $choice['mode'], 'request_key' => $event->request_key,
                        'customs_record_id' => $record?->id, 'reference' => $input['reference'] ?? null, 'documents_added' => count($files),
                        'time_source' => $occurredAt ? 'event' : 'recorded', 'occurred_at' => $occurredAt?->toIso8601String(),
                        'recorded_at' => $recordedAt->toIso8601String()],
                    'created_at' => now()]);
                if ($status === 'import_customs_cleared') {
                    DB::afterCommit(fn () => rescue(fn () => app(\App\Services\Customer\CustomerCustomsNotifications::class)->batchCleared($batch)));
                }

                return $event;
            });
        } catch (\Throwable $exception) {
            foreach ($stored as $path) \Illuminate\Support\Facades\Storage::disk('local')->delete($path);
            throw $exception;
        }
    }

    private function record(CnBatch $batch, User $actor, string $status, CarbonImmutable $recordedAt, ?CarbonImmutable $occurredAt,
        array $input, string $key, string $hash, ?string $previous = null): PartnerTransportEvent
    {
        $event = new PartnerTransportEvent;
        $event->forceFill(['cn_batch_id' => $batch->id, 'partner_id' => $batch->logistics_partner_id,
            'event_code' => $status, 'previous_status' => $previous ?? $batch->journey_status,
            // Keep the existing non-null tracking timestamp for warehouse and Customer readers.
            'occurred_at' => $occurredAt ?? $recordedAt, 'recorded_at' => $recordedAt,
            'recorded_by' => $actor->id, 'source' => $input['source'],
            'event_key' => $occurredAt ? $key : PartnerTransportEvent::RECORDED_TIME_KEY_PREFIX.$key,
            'request_key' => $key, 'request_hash' => $hash, 'location' => $input['location'] ?? null,
            'description' => $input['note'] ?? null])->save();
        return $event;
    }

    public static function eventTime(string $value, ?CarbonImmutable $receivedAt = null): CarbonImmutable
    {
        // Require explicit timezone and reject normalization of impossible dates.
        if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D', $value)) {
            throw ValidationException::withMessages(['occurred_at' => 'Cần ngày giờ ISO 8601 có múi giờ.']);
        }
        try {
            $time = CarbonImmutable::parse($value);
            if ($time->format('Y-m-d\TH:i:s') !== substr($value, 0, 19) || $time->gt($receivedAt ?? CarbonImmutable::now('UTC'))) throw new \InvalidArgumentException;
            return $time->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['occurred_at' => 'Thời gian không hợp lệ hoặc ở tương lai.']);
        }
    }
}
