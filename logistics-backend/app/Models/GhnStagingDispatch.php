<?php

namespace App\Models;

use App\Services\Shipping\GhnCodQaReconciliation;
use App\Services\Shipping\GhnStagingEnvironment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GhnStagingDispatch extends Model
{
    public const PARTIAL_RETURN_REVIEW = 'partial_return_review';
    protected $fillable = [
        'shipping_task_id', 'payment_voucher_id', 'shipment_id', 'shop_id', 'client_order_code',
        'order_code', 'state', 'payload', 'cod_vnd', 'carrier_status', 'carrier_cod_state', 'carrier_updated_at',
        'attempted_at', 'failure', 'demo_state', 'demo_settlement',
        'cod_collected_at', 'cod_transferred_at',
    ];

    protected $casts = [
        'payload' => 'encrypted:array', 'attempted_at' => 'datetime', 'carrier_updated_at' => 'immutable_datetime',
        'demo_settlement' => 'array', 'cod_vnd' => 'integer',
        'cod_collected_at' => 'immutable_datetime', 'cod_transferred_at' => 'immutable_datetime',
    ];

    protected $hidden = ['payload'];

    public static function paymentHeld(int $voucherId, bool $lock = false): bool
    {
        return Schema::hasTable('ghn_staging_dispatches') && self::query()
            ->where('payment_voucher_id', $voucherId)->whereIn('state', ['sending', 'uncertain', 'created'])
            ->when($lock, fn ($query) => $query->lockForUpdate())->first(['id']) !== null;
    }

    public static function assertDirectPaymentAvailable(int $voucherId): void
    {
        if (self::paymentHeld($voucherId, lock: true)) {
            throw new HttpException(409, 'Phiếu đang do GHN Staging giữ COD. Cần xử lý vận đơn trước khi thu trực tiếp.');
        }
    }

    public function shipment()
    {
        return $this->belongsTo(Shipment::class);
    }

    public function partialReturnPending(): bool
    {
        return ShipmentTrackingEvent::query()->where('shipment_id', $this->shipment_id)
            ->whereIn('internal_status', [self::PARTIAL_RETURN_REVIEW, 'update_partial_return'])->exists();
    }

    public function reconciliationState(): string
    {
        return match ($this->carrier_cod_state) {
            'transferred' => app(GhnCodQaReconciliation::class)->stateFor($this->id) ?? 'awaiting_bank_reconciliation',
            'collected' => 'awaiting_carrier_transfer',
            default => 'awaiting_collection',
        };
    }

    public static function customerSummary(int $voucherId): ?array
    {
        if (! GhnStagingEnvironment::enabled() || ! Schema::hasTable('ghn_staging_dispatches')) {
            return null;
        }
        $row = self::query()->where('payment_voucher_id', $voucherId)->latest('id')->first();

        return $row ? [
            'order_code' => $row->order_code,
            'carrier_status' => $row->carrier_status,
            'carrier_cod_state' => $row->carrier_cod_state,
            'reconciliation_state' => $row->reconciliationState(),
            'cod_vnd' => $row->cod_vnd,
            'demo_state' => config('services.ghn.demo_simulation_enabled') === true ? $row->demo_state : null,
        ] : null;
    }
}
