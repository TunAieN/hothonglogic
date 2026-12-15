<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\PaymentVoucher;
use App\Models\PaymentVoucherPackage;
use App\Models\TaobaoPurchaseOrder;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ChinaPurchaseShipping
{
    public const ITEM_TYPE = 'china_domestic_shipping';

    public function __construct(private readonly OrderPricingService $pricing) {}

    public static function available(): bool
    {
        return Schema::hasTable('china_purchase_evidence')
            && Schema::hasColumn('taobao_purchase_orders', 'china_shipping_voucher_id');
    }

    public static function version(TaobaoPurchaseOrder $purchase): string
    {
        return hash('sha256', json_encode($purchase->only(['id', 'china_shipping_status', 'china_shipping_cny',
            'china_shipping_refund_cny', 'china_shipping_rate', 'china_shipping_voucher_id']), JSON_THROW_ON_ERROR));
    }

    public function apply(TaobaoPurchaseOrder $purchase, string $status, ?string $amount, ?string $refund): void
    {
        if ($purchase->china_shipping_voucher_id !== null) {
            throw new HttpException(409, 'Phí đã được chốt trên phiếu thanh toán. Cần xử lý điều chỉnh tài chính riêng.');
        }
        if (! in_array($status, ['pending', 'free', 'confirmed'], true)) {
            throw new HttpException(422, 'Trạng thái phí ship Trung Quốc không hợp lệ.');
        }
        $cents = $amount === null ? 0 : $this->cents($amount);
        $refundCents = $refund === null ? $this->cents((string) ($purchase->china_shipping_refund_cny ?? '0')) : $this->cents($refund);
        if (($status === 'confirmed') !== ($cents > 0)
            || ($status === 'pending' && $amount !== null) || $refundCents > $cents) {
            throw new HttpException(422, 'Phí xác nhận phải lớn hơn 0. Phí miễn phí bằng 0 và tiền hoàn không được vượt phí gốc.');
        }

        $rate = $purchase->china_shipping_rate;
        if ($status === 'confirmed' && $rate === null) {
            $rate = $this->pricing->getActiveExchangeRate()?->rate;
            if (! $rate || (float) $rate <= 0) {
                throw new HttpException(422, 'Chưa có tỷ giá CNY → VND hiệu lực để chốt phí.');
            }
        }
        if ($status === 'confirmed' && bccomp(bcmul($this->decimal($cents), (string) $rate, 2), '9000000000000', 2) > 0) {
            throw new HttpException(422, 'Phí quy đổi vượt giới hạn lưu trên phiếu thanh toán.');
        }
        $purchase->forceFill([
            'china_shipping_status' => $status,
            'china_shipping_cny' => $status === 'pending' ? null : $this->decimal($cents),
            'china_shipping_rate' => $rate,
            'china_shipping_vnd' => match ($status) {
                'pending' => null,
                'free' => 0,
                default => $this->pricing->convertCnyToVnd($this->decimal($cents), (string) $rate),
            },
            'china_shipping_refund_cny' => $this->decimal($refundCents),
            'china_shipping_confirmed_at' => $status === 'pending' ? null : ($purchase->china_shipping_confirmed_at ?? now()),
        ]);
    }

    public function purchaseCost(TaobaoPurchaseOrder $purchase): array
    {
        $goods = '0.00';
        $goodsVnd = 0;
        $goodsVndKnown = true;
        $items = $purchase->items->map(function ($line) use (&$goods, &$goodsVnd, &$goodsVndKnown) {
            $source = $line->orderItem;
            if (! $source) {
                return null;
            }
            $quantity = (int) $line->quantity;
            $subtotal = $this->pricing->multiplyCnyByQuantity((string) $source->price_cny, $quantity);
            $goods = $this->pricing->addCny($goods, $subtotal);
            if ($quantity === (int) $source->quantity && $source->subtotal_vnd !== null) {
                $goodsVnd += (int) $source->subtotal_vnd;
            } elseif ((float) $source->exchange_rate > 0) {
                $goodsVnd += $this->pricing->convertCnyToVnd($subtotal, (string) $source->exchange_rate);
            } elseif ((float) $subtotal > 0) {
                $goodsVndKnown = false;
            }

            return ['id' => $line->id, 'name' => $source->product_name, 'quantity' => $quantity];
        })->filter()->values();
        $fee = $purchase->china_shipping_cny === null ? null
            : $this->decimal($this->cents((string) $purchase->china_shipping_cny) - $this->cents((string) $purchase->china_shipping_refund_cny));
        $feeVnd = $fee === null ? null : $this->netVnd($purchase, $fee);

        return [
            'items' => $items,
            'goods_cny' => $goods,
            'net_shipping_cny' => $fee,
            'net_shipping_vnd' => $feeVnd,
            'purchase_total_cny' => $fee === null ? null : $this->pricing->addCny($goods, $fee),
            'purchase_total_vnd' => $feeVnd === null || ! $goodsVndKnown ? null : $goodsVnd + $feeVnd,
        ];
    }

    public function forVoucher(array $orderIds, bool $lock, bool $allowPartial = false, array $itemIds = []): array
    {
        if ($orderIds === [] || ! self::available()) {
            return ['china_domestic_shipping_items' => [], 'china_domestic_shipping_total' => 0, 'china_domestic_shipping_pending' => []];
        }
        if ($lock) {
            Order::query()->whereKey($orderIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
        $query = TaobaoPurchaseOrder::query()->whereIn('order_id', $orderIds)
            ->where('status', 'confirmed')->whereNotNull('china_shipping_status')
            ->when($allowPartial, fn ($q) => $q->whereNull('china_shipping_voucher_id')->whereHas('items', fn ($items) => $items->whereIn('order_item_id', $itemIds)))
            ->orderBy('id');
        $purchases = ($lock ? $query->lockForUpdate() : $query)->get();
        if ($purchases->isNotEmpty() && ! $allowPartial) {
            $links = PaymentVoucherPackage::query()->whereIn('order_id', $purchases->pluck('order_id')->unique())
                ->whereHas('voucher', fn ($query) => $query->where('status', '<>', PaymentVoucher::STATUS_CANCELLED))
                ->orderBy('id');
            if (($lock ? $links->lockForUpdate()->first(['id']) !== null : $links->exists())
                || $purchases->whereNotNull('china_shipping_voucher_id')->isNotEmpty()) {
                throw new HttpException(409, 'Đơn đã thuộc một phiếu thanh toán. Không thể lập phiếu thứ hai vì có thể thu lại tiền hàng và áp dụng lại tiền cọc. Chọn các kiện cùng đơn trên một phiếu.');
            }
        }
        $pending = $purchases->where('china_shipping_status', 'pending')->pluck('external_order_code')->values()->all();
        if ($lock && $pending !== []) {
            throw new HttpException(422, 'Chưa xác nhận phí ship nội địa Trung Quốc cho đơn mua: '.implode(', ', $pending));
        }
        $items = $purchases->where('china_shipping_status', '!=', 'pending')->map(function (TaobaoPurchaseOrder $purchase) {
            $net = $this->cents((string) $purchase->china_shipping_cny) - $this->cents((string) $purchase->china_shipping_refund_cny);

            return [
                'purchase_id' => (string) $purchase->id,
                'purchase_code' => $purchase->external_order_code,
                'amount_cny' => (string) $purchase->china_shipping_cny,
                'refund_cny' => (string) $purchase->china_shipping_refund_cny,
                'exchange_rate' => $purchase->china_shipping_rate,
                'gross_vnd' => (int) $purchase->china_shipping_vnd,
                'confirmed_at' => $purchase->china_shipping_confirmed_at,
                'confirmed_by' => $purchase->china_shipping_confirmed_by,
                'amount_vnd' => $this->netVnd($purchase, $this->decimal($net)),
            ];
        })->values();

        return [
            'china_domestic_shipping_items' => $items->all(),
            'china_domestic_shipping_total' => $items->sum('amount_vnd'),
            'china_domestic_shipping_pending' => $pending,
        ];
    }

    public function releaseCancelledVoucher(PaymentVoucher $voucher): void
    {
        if ($voucher->status !== PaymentVoucher::STATUS_CANCELLED) {
            throw new \LogicException('Only a cancelled voucher can release purchase shipping fees.');
        }
        TaobaoPurchaseOrder::query()->where('china_shipping_voucher_id', $voucher->id)
            ->update(['china_shipping_voucher_id' => null]);
    }

    private function cents(string $value): int
    {
        if (! preg_match('/\A([0-9]{1,10})(?:\.([0-9]{1,2}))?\z/', $value, $parts)) {
            throw new HttpException(422, 'Số tiền CNY phải không âm và có tối đa hai chữ số thập phân.');
        }

        return ((int) $parts[1]) * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    private function netVnd(TaobaoPurchaseOrder $purchase, string $fee): int
    {
        if ($this->cents((string) $purchase->china_shipping_refund_cny) === 0) {
            return (int) $purchase->china_shipping_vnd;
        }

        return $this->pricing->convertCnyToVnd($fee, (string) $purchase->china_shipping_rate);
    }

    private function decimal(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
