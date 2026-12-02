<?php

namespace App\GraphQL\Resolvers;

use App\Models\AuditLog;
use App\Models\SepayWebhookEvent;
use App\Services\Payments\SepayWebhookService;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SepayReconciliationResolver
{
    public function __construct(private readonly SepayWebhookService $service) {}

    public function list($_, array $args): Builder
    {
        $filter = $args['filter'] ?? [];
        $sort = in_array($filter['sort_by'] ?? '', ['created_at', 'amount_vnd'], true) ? $filter['sort_by'] : 'created_at';
        $direction = ($filter['sort_direction'] ?? '') === 'asc' ? 'asc' : 'desc';

        return $this->filtered($filter)->with(['intent.customer:id,name', 'intent.voucher:id,voucher_code,voucher_type,customer_id'])
            ->orderBy($sort, $direction)->orderBy('id', $direction);
    }

    private function filtered(array $filter): Builder
    {
        $query = SepayWebhookEvent::query()
            ->when($filter['transaction_type'] ?? null, function (Builder $query, $type) {
                if ($type === 'unknown') {
                    $query->whereDoesntHave('intent', fn (Builder $intent) => $intent->where('type', 'wallet_topup')
                        ->orWhere(fn (Builder $voucher) => $voucher->where('type', 'voucher_payment')->whereHas('voucher')));
                } elseif ($type === 'wallet_topup') {
                    $query->whereHas('intent', fn (Builder $intent) => $intent->where('type', 'wallet_topup'));
                } elseif (in_array($type, ['deposit', 'voucher_payment'], true)) {
                    $query->whereHas('intent', fn (Builder $intent) => $intent->where('type', 'voucher_payment')
                        ->whereHas('voucher', fn (Builder $voucher) => $type === 'deposit'
                            ? $voucher->where('voucher_type', 'deposit')
                            : $voucher->where(fn (Builder $v) => $v->where('voucher_type', '<>', 'deposit')->orWhereNull('voucher_type'))));
                } else {
                    $query->whereRaw('1 = 0');
                }
            })

            ->when($filter['status'] ?? null, fn (Builder $query, $value) => $query->where('status', $value))
            ->when($filter['reference'] ?? null, function (Builder $query, $value) {
                $term = '%'.trim((string) $value).'%';
                $query->where(fn (Builder $inner) => $inner->where('reference', 'like', $term)
                    ->orWhere('provider_transaction_id', 'like', $term)
                    ->orWhereHas('intent', fn (Builder $intent) => $intent->where('reference', 'like', $term)
                        ->orWhereHas('customer', fn (Builder $customer) => $customer->where('name', 'like', $term))
                        ->orWhereHas('voucher', fn (Builder $voucher) => $voucher->where('voucher_code', 'like', $term))));
            })
            ->when($filter['date_from'] ?? null, fn (Builder $query, $value) => $query->where('created_at', '>=', $value))
            ->when($filter['date_to'] ?? null, fn (Builder $query, $value) => $query->where('created_at', '<=', $value));

        return $query;
    }

    public function summary($_, array $args): array
    {
        // Aggregate events only. EXISTS filters cannot multiply events through linked documents.
        $groups = $this->filtered($args['filter'] ?? [])->selectRaw('status, COUNT(*) AS event_count, SUM(CASE WHEN amount_vnd > 0 THEN amount_vnd ELSE 0 END) AS valid_amount')
            ->groupBy('status')->get();
        $counts = $groups->pluck('event_count', 'status');

        return [
            'total_count' => (int) $groups->sum('event_count'),
            'total_amount' => (string) $groups->reduce(fn (BigDecimal $sum, $group) => $sum->plus($group->valid_amount ?? 0), BigDecimal::zero()),
            'processed_count' => (int) ($counts['processed'] ?? 0),
            'processed_amount' => (string) ($groups->firstWhere('status', 'processed')?->getAttribute('valid_amount') ?? 0),
            'review_count' => (int) ($counts['reconciliation_needed'] ?? 0),
            'received_count' => (int) ($counts['received'] ?? 0),
            'processing_count' => (int) ($counts['processing'] ?? 0),
            'failed_count' => (int) ($counts['retryable_failed'] ?? 0),
            // Manual retry has exactly these two statuses; next_retry_at restricts automatic retry only.
            'retryable_count' => (int) ($counts['retryable_failed'] ?? 0) + (int) ($counts['received'] ?? 0),
        ];
    }

    public function context(SepayWebhookEvent $event): array
    {
        $event->loadMissing(['intent.customer:id,name', 'intent.voucher:id,voucher_code,voucher_type,customer_id']);
        $intent = $event->intent;
        $voucher = $intent?->voucher;
        $type = $intent?->type === 'wallet_topup' ? 'wallet_topup' : ($intent?->type === 'voucher_payment' && $voucher
            ? ($voucher->voucher_type === 'deposit' ? 'deposit' : 'voucher_payment') : 'unknown');

        return [
            'transaction_type' => $type,
            'customer_id' => $intent?->customer?->id,
            'customer_name' => $intent?->customer?->name,
            'voucher_id' => $voucher?->id,
            'voucher_code' => $voucher?->voucher_code,
            'masked_account' => $event->account_number ? '•••• '.substr((string) $event->account_number, -4) : null,
        ];
    }

    public function retry($_, array $args): SepayWebhookEvent
    {
        $event = SepayWebhookEvent::query()->findOrFail($args['id']);
        if (! in_array($event->status, ['received', 'retryable_failed'], true)) {
            throw new HttpException(422, 'Chỉ event đang chờ hoặc lỗi kỹ thuật tạm thời mới được retry.');
        }
        $before = $event->toArray();
        $result = $this->service->processEvent((int) $event->id, true);
        AuditLog::query()->create([
            'user_id' => Auth::id(), 'action' => 'retry_sepay_webhook_event',
            'entity_type' => 'SepayWebhookEvent', 'entity_id' => $event->id,
            'before_data' => $before, 'after_data' => $result->toArray(),
            'ip' => request()?->ip(), 'user_agent' => request()?->userAgent(), 'created_at' => now(),
        ]);

        return $result;
    }
}
