<?php

namespace App\Services\Fees;

use App\Models\AuditLog;
use App\Models\FeeRateCard;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Facades\DB;

final class PurchaseFeeRevision
{
    public function __construct(private PurchaseFeeService $fees, private PurchaseFeeCalculator $calculator) {}

    public static function bands(FeeRateCard $card): array
    {
        return $card->details->map(fn ($detail) => $detail->only([
            'amount_from_vnd', 'amount_to_vnd', 'percentage', 'sort_order',
        ]))->values()->all();
    }

    /** CLI cutover only. Rollback publishes a successor rather than rewriting agreements. */
    public function replace(int $expectedId, int $expectedVersion, array $approvedBands, string $reason, bool $rollback = false): FeeRateCard
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        abort_unless(app()->runningInConsole() && trim($reason) !== '', 403);

        return DB::transaction(function () use ($expectedId, $expectedVersion, $approvedBands, $reason, $rollback) {
            $old = $this->fees->activeCard(true);
            abort_unless($old && $old->id === $expectedId && (int) $old->version === $expectedVersion
                && $old->calculation_method === ($rollback ? 'progressive_tier' : 'flat_tier')
                && self::bands($old) === $approvedBands, 409, 'Phiên bản hoặc bậc giá đã đổi.');
            $this->calculator->validate($approvedBands);
            $cards = FeeRateCard::where('service_id', $old->service_id)->lockForUpdate()->get();
            abort_if($cards->contains(fn ($c) => $c->id !== $old->id && $c->status === 'published'
                && (!$c->effective_to || $c->effective_to->isFuture())), 409, 'Trùng lịch công bố.');
            abort_unless((int) $cards->max('version') === $expectedVersion, 409, 'Đã có bản mới hơn.');
            $time = now();
            $next = FeeRateCard::create([
                'service_id' => $old->service_id, 'version' => $expectedVersion + 1,
                'name' => $rollback ? 'Phí mua hộ tiêu chuẩn' : 'Phí mua hộ lũy tiến từng phần',
                'calculation_method' => $rollback ? 'flat_tier' : 'progressive_tier',
                'effective_from' => $time, 'effective_to' => $old->effective_to, 'status' => 'draft',
            ]);
            $next->details()->createMany($approvedBands);
            $before = $old->toArray();
            $old->update(['status' => 'retired']);
            $next->update(['status' => 'published', 'approved_at' => $time]);
            $active = $this->fees->activeCard(true);
            abort_unless($active?->id === $next->id && self::bands($active) === $approvedBands, 409);
            foreach ([[$old, 'purchase_rate_retire', $before], [$active, 'purchase_rate_publish', null]] as [$card, $action, $prior]) {
                AuditLog::create([
                    'action' => $action, 'entity_type' => 'FeeRateCard', 'entity_id' => $card->id,
                    'before_data' => $prior, 'after_data' => $card->toArray() + ['reason' => $reason, 'previous_version' => $expectedVersion],
                    'user_agent' => 'Main Local CLI / purchase fee revision', 'created_at' => $time,
                ]);
            }

            return $active;
        });
    }
}
