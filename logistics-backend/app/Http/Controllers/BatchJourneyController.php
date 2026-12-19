<?php

namespace App\Http\Controllers;

use App\GraphQL\Resolvers\CnBatchResolver;
use App\Models\{CnBatch, PartnerEvidence, PartnerTransportEvent};
use App\Services\Auth\PermissionService;
use App\Services\Warehouses\China\BatchJourney;
use App\Support\BusinessWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema, Storage};
use Illuminate\Validation\Rule;

class BatchJourneyController extends Controller
{
    private function authorizeBatch(Request $request, CnBatch $batch, string $permission = 'cn_batches.journey_read'): void
    {
        app(PermissionService::class)->authorize($request->user(), 'cn_batches.read');
        app(PermissionService::class)->authorize($request->user(), $permission);
        try { app(CnBatchResolver::class)->show(null, ['id' => $batch->id]); }
        catch (\App\Exceptions\CnPackageInputException $e) { abort($e->status, $e->getMessage()); }
        abort_unless(Schema::hasTable('batch_customs_records'), 503, 'Hồ sơ hành trình chưa được triển khai trên môi trường này.');
    }

    public function show(Request $request, CnBatch $batch)
    {
        $this->authorizeBatch($request, $batch);
        $permissions = app(PermissionService::class);
        $canDocuments = $permissions->allows($request->user(), 'cn_batches.customs_documents');
        // A consistent projection while other staff are confirming events.
        $result = DB::transaction(function () use ($request, $batch, $permissions, $canDocuments) {
            $batch = CnBatch::whereKey($batch->id)->sharedLock()->firstOrFail();
            $events = $batch->partnerTransportEvents()->with('recorder')->orderByDesc('occurred_at')->orderByDesc('id')->get();
            $documents = $canDocuments ? $batch->partnerEvidences()->whereNotNull('transport_event_id')->get()->groupBy('transport_event_id') : collect();
            $customs = DB::table('batch_customs_records')->where('cn_batch_id', $batch->id)->get()->groupBy('event_id');
            $choices = BusinessWriteGuard::enabled() ? app(BatchJourney::class)->choices($batch, $request->user(), $events) : [];
            $next = BatchJourney::next($batch->journey_status);
            return [
                'status' => $batch->status, 'journey_status' => $batch->journey_status,
                'tax_confirmation_required' => (bool) $batch->tax_confirmation_required,
                'legacy' => ! $batch->journey_required && $batch->journey_status === null,
                'next_status' => collect($choices)->contains(fn ($row) => $row['status'] === $next && $row['mode'] === 'advance') ? $next : null,
                'choices' => $choices,
                'can_record_return' => $permissions->allows($request->user(), 'cn_batches.journey_update'),
                'can_receive' => BusinessWriteGuard::enabled() && $batch->status === 'exporting' && $batch->journey_status === 'vn_warehouse_in_transit'
                    && $permissions->allows($request->user(), 'vn_warehouse.receive'),
                'events' => $events->map(fn ($e) => [
                    'id' => $e->id, 'status' => $e->event_code, 'previous_status' => $e->previous_status,
                    ...$this->timestamps($e),
                    'actor' => $e->recorder?->name, 'kind' => $e->request_key ? 'staff' : 'partner',
                    'source' => $e->source, 'location' => $e->location, 'note' => $e->description,
                    'customs' => ($customs[$e->id] ?? collect())->map(fn ($c) => ['id' => $c->id, 'direction' => $c->direction,
                        'reference' => $c->reference, 'procedure_provider' => $c->procedure_provider])->values(),
                    'documents' => ($documents[$e->id] ?? collect())->map(fn ($d) => ['id' => $d->id,
                        'name' => $d->original_name, 'mime' => $d->mime, 'size' => $d->size])->values(),
                ])->concat($this->warehouseMilestones($batch))->sortByDesc('effective_at')->values(),
            ];
        });
        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    private function warehouseMilestones(CnBatch $batch): array
    {
        // Read-through projection of official warehouse facts; no historical rows are invented or backfilled.
        $milestones = [];
        foreach ([['departed', $batch->departed_at, $batch->handed_over_by],
            ['arrived_vn', in_array($batch->status, ['arrived_vn', 'completed'], true) ? $batch->arrived_at : null, $batch->vnBatchReceipt?->handled_by]] as [$status, $time, $actor]) {
            if (!$time) continue;
            $milestones[] = ['id' => 'warehouse:'.$status, 'status' => $status, 'previous_status' => null,
                'occurred_at' => $time->toIso8601String(), 'effective_at' => $time->toIso8601String(),
                'recorded_at' => null, 'time_source' => 'event',
                'actor' => $actor ? \App\Models\User::find($actor)?->name : null, 'kind' => 'business',
                'source' => 'Nghiệp vụ kho', 'location' => null, 'note' => null, 'customs' => [], 'documents' => []];
        }
        return $milestones;
    }

    private function timestamps(PartnerTransportEvent $event): array
    {
        $recorded = $event->usesRecordedTime();
        return [
            'occurred_at' => $recorded ? null : $event->occurred_at->toIso8601String(),
            'recorded_at' => $event->recorded_at->toIso8601String(),
            'effective_at' => $event->occurred_at->toIso8601String(),
            'time_source' => $recorded ? 'recorded' : 'event',
        ];
    }

    public function store(Request $request, CnBatch $batch)
    {
        $recordedAt = CarbonImmutable::now('UTC');
        $this->authorizeBatch($request, $batch);
        $data = $request->validate([
            'request_key' => ['required', 'uuid'],
            'expected_status' => ['nullable', Rule::in(BatchJourney::STEPS)],
            'next_status' => ['required', Rule::in([...BatchJourney::STEPS, ...BatchJourney::EXCEPTIONS, BatchJourney::SUPPLEMENT])],
            'occurred_at' => ['nullable', 'string', 'max:40'],
            'source' => ['required', Rule::in(BatchJourney::SOURCES)],
            'location' => ['nullable', 'string', 'max:255'], 'note' => ['nullable', 'string', 'max:4000'],
            'reference' => ['nullable', 'string', 'max:150'], 'procedure_provider' => ['nullable', 'string', 'max:255'],
            'return_occurred_at' => ['nullable', 'string', 'max:40'],
            'customs_record_id' => ['nullable', 'integer', 'min:1'],
            'tax_version' => ['prohibited'], 'cargo_token' => ['prohibited'],
            'tax_reconciled' => ['prohibited'], 'tax_obligation' => ['prohibited'],
            'documents' => ['nullable', 'array', 'max:5'],
            'documents.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:10240'],
        ]);
        unset($data['documents']);
        $event = app(BatchJourney::class)->transition($batch->id, $data, $request->user(), $request->file('documents', []), $recordedAt);
        return response()->json(['event_id' => $event->id, 'journey_status' => $batch->fresh()->journey_status, ...$this->timestamps($event)])->header('Cache-Control', 'no-store');
    }

    public function document(Request $request, CnBatch $batch, int $evidence)
    {
        $this->authorizeBatch($request, $batch, 'cn_batches.customs_documents');
        $document = PartnerEvidence::where('cn_batch_id', $batch->id)->whereNotNull('transport_event_id')->findOrFail($evidence);
        abort_unless(str_starts_with($document->storage_path, 'customs/'.$batch->id.'/')
            && Storage::disk('local')->exists($document->storage_path), 404);
        return Storage::disk('local')->download($document->storage_path, $document->original_name,
            ['Content-Type' => $document->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
