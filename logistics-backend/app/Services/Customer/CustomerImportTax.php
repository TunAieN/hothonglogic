<?php

namespace App\Services\Customer;

use App\Models\{Order, PaymentVoucher};
use App\Services\Payments\VoucherImportTax;
use Brick\Math\BigInteger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Schema};

final class CustomerImportTax
{
    public function forOrder(Order $order, int $customerId, array $visibleParcels): ?array
    {
        abort_unless((int) $order->customer_id === $customerId, 404);
        if (! Schema::hasColumn('cn_batches', 'tax_confirmation_required')) return null;

        $products = $order->items->keyBy('id');
        $parcelById = collect($visibleParcels)->keyBy('package_id');
        $items = DB::table('batch_customs_tax_items as tax')->join('batch_customs_tax_calculations as calculation', 'calculation.id', '=', 'tax.calculation_id')
            ->join('cn_batches as batch', 'batch.id', '=', 'calculation.cn_batch_id')
            ->where('calculation.status', 'confirmed')->where('tax.goods_snapshot->customer_id', $customerId)
            ->where('tax.goods_snapshot->order_id', $order->id)->whereNotNull('tax.duty')->whereNotNull('tax.vat')->where('tax.unsupported', false)
            ->orderBy('tax.id')->get(['tax.id', 'tax.goods_snapshot', 'tax.duty', 'tax.vat', 'calculation.cn_batch_id', 'batch.batch_code'])
            ->map(function ($row) use ($products) {
                $row->goods = json_decode($row->goods_snapshot, true, flags: JSON_THROW_ON_ERROR);
                return $products->has($row->goods['product_id'] ?? null) ? $row : null;
            })->filter()->values();

        // Only current non-cancelled batch links count as pending; confirmed history remains visible.
        $scope = DB::table('cn_packages as parcel')
            ->leftJoin('order_trackings as tracking', 'tracking.id', '=', 'parcel.order_tracking_id')
            ->where(fn ($query) => $query->where('parcel.order_id', $order->id)->orWhere('tracking.order_id', $order->id)
                ->orWhereExists(fn ($query) => $query->selectRaw('1')->from('cn_package_items as item')
                    ->join('order_items as product', 'product.id', '=', 'item.order_item_id')->whereColumn('item.cn_package_id', 'parcel.id')
                    ->where('product.order_id', $order->id)));
        $latestLinks = DB::table('cn_batch_packages as link')->join('cn_batches as batch', 'batch.id', '=', 'link.cn_batch_id')
            ->where('batch.status', '!=', 'cancelled')->whereIn('link.cn_package_id', $scope->select('parcel.id'))
            ->orderByDesc('link.id')->get(['link.cn_package_id', 'link.cn_batch_id', 'batch.tax_confirmation_required'])
            ->unique('cn_package_id')->where('tax_confirmation_required', true);
        $confirmedByParcel = $items->mapWithKeys(fn ($row) => [($row->goods['package_id'] ?? '').':'.$row->cn_batch_id => true]);
        $pending = $latestLinks->filter(fn ($link) => ! $confirmedByParcel->has($link->cn_package_id.':'.$link->cn_batch_id))->count();
        if ($items->isEmpty() && ! $pending) return null;

        $allocated = Schema::hasTable('voucher_customs_tax_allocations') && $items->isNotEmpty()
            ? DB::table('voucher_customs_tax_allocations as allocation')->join('payment_vouchers as voucher', 'voucher.id', '=', 'allocation.payment_voucher_id')
                ->where('voucher.customer_id', $customerId)->whereNull('voucher.cancelled_at')->where('voucher.status', '!=', PaymentVoucher::STATUS_CANCELLED)
                ->whereIn('allocation.reserved_tax_item_id', $items->pluck('id'))->pluck('voucher.voucher_code', 'allocation.reserved_tax_item_id')
            : collect();

        $duty = $vat = $billed = BigInteger::zero();
        $lines = $items->map(function ($row) use (&$duty, &$vat, &$billed, $allocated, $parcelById, $products) {
            $tax = BigInteger::of($row->duty)->plus($row->vat);
            $duty = $duty->plus($row->duty);
            $vat = $vat->plus($row->vat);
            $voucherCode = $allocated->get($row->id);
            if ($voucherCode !== null) $billed = $billed->plus($tax);
            $parcel = $parcelById->get($row->goods['package_id'] ?? null);

            return ['id' => (int) $row->id, 'product_name' => $products->get($row->goods['product_id'])->product_name,
                'quantity' => (int) ($row->goods['quantity'] ?? 0), 'batch_code' => $parcel ? $row->batch_code : null,
                'tracking_number' => $parcel['tracking_number'] ?? null, 'duty_vnd' => (string) $row->duty, 'vat_vnd' => (string) $row->vat,
                'total_vnd' => (string) $tax, 'voucher_code' => $voucherCode];
        });
        $total = $duty->plus($vat);

        return ['status' => $pending ? ($items->isEmpty() ? 'pending' : 'partially_confirmed') : 'confirmed',
            'pending_packages' => $pending, 'duty_vnd' => $items->isEmpty() ? null : (string) $duty,
            'vat_vnd' => $items->isEmpty() ? null : (string) $vat, 'total_vnd' => $items->isEmpty() ? null : (string) $total,
            'invoiced_vnd' => $items->isEmpty() ? null : (string) $billed,
            'uninvoiced_vnd' => $items->isEmpty() ? null : (string) $total->minus($billed), 'lines' => $lines];
    }

    public function voucherBreakdowns(Collection $vouchers, int $customerId): array
    {
        $ownedIds = $vouchers->filter(fn ($voucher) => (int) $voucher->customer_id === $customerId)->pluck('id');
        if ($ownedIds->isEmpty() || ! Schema::hasTable('voucher_customs_tax_allocations')) return [];

        $rows = DB::table('voucher_customs_tax_allocations as allocation')
            ->join('payment_vouchers as voucher', 'voucher.id', '=', 'allocation.payment_voucher_id')
            ->join('batch_customs_tax_items as tax', 'tax.id', '=', 'allocation.tax_item_id')
            ->join('batch_customs_tax_calculations as calculation', 'calculation.id', '=', 'tax.calculation_id')
            ->join('orders as sale', 'sale.id', '=', DB::raw("JSON_UNQUOTE(JSON_EXTRACT(tax.goods_snapshot, '$.order_id'))"))
            ->join('payment_voucher_items as duty', 'duty.id', '=', 'allocation.duty_item_id')
            ->join('payment_voucher_items as vat', 'vat.id', '=', 'allocation.vat_item_id')
            ->whereIn('voucher.id', $ownedIds)->where('voucher.customer_id', $customerId)->where('sale.customer_id', $customerId)
            ->where('tax.goods_snapshot->customer_id', $customerId)->where('calculation.status', 'confirmed')
            ->where('duty.item_type', VoucherImportTax::DUTY)->where('vat.item_type', VoucherImportTax::VAT)
            ->whereColumn('duty.payment_voucher_id', 'voucher.id')->whereColumn('vat.payment_voucher_id', 'voucher.id')
            ->whereColumn('duty.reference_id', 'tax.id')->whereColumn('vat.reference_id', 'tax.id')
            ->get(['voucher.id', 'duty.amount as duty', 'vat.amount as vat'])->groupBy('id');

        return $rows->map(fn (Collection $items) => [
            'duty_vnd' => (int) $items->sum('duty'), 'vat_vnd' => (int) $items->sum('vat'),
            'total_vnd' => (int) $items->sum('duty') + (int) $items->sum('vat'),
        ])->all();
    }
}
