<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderServiceRequest;
use App\Models\OrderTracking;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ConsignmentDeclarationItems
{
    public function totals(Order $order): array
    {
        $totals = [];
        foreach ($this->list($order) as $row) {
            $amounts = ['CNY' => $row['total_cny'], 'VND' => $row['total_vnd']];
            if ($row['declared_currency'] === 'USD') $amounts['USD'] = $row['declared_value'];
            foreach ($amounts as $currency => $amount) {
                if ($amount !== null) $totals[$currency] = ($totals[$currency] ?? \Brick\Math\BigDecimal::zero())->plus($amount);
            }
        }
        ksort($totals);
        return array_map(static fn ($currency, $amount) => ['currency' => $currency, 'amount' => (string) $amount->stripTrailingZeros()],
            array_keys($totals), array_values($totals));
    }

    public function list(Order $order): array
    {
        return DB::table('consignment_item_declarations as d')->where('d.order_id', $order->id)
            ->join('order_items as i', 'i.id', '=', 'd.order_item_id')->where('i.quantity', '>', 0)
            ->orderBy('d.order_item_id')->get(['d.order_item_id', 'd.declared_value', 'd.declared_currency', 'd.attributes', 'i.quantity'])
            ->map(function ($row) {
                $metadata = json_decode($row->attributes ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $money = ConsignmentDeclaredMoney::project($row, $metadata, (int) $row->quantity);
                unset($row->attributes, $row->quantity);

                return (array) $row + $money + [
                    'category' => $metadata['category'] ?? null,
                    'sku' => $metadata['sku'] ?? null,
                    'has_image' => isset($metadata['image_path']),
                    'declared_trackings' => $metadata['declared_trackings'] ?? [],
                ];
            })->all();
    }

    public function supplementVnd(Order $order, int $account, array $input): array
    {
        \App\Support\BusinessWriteGuard::assertEnabled(__METHOD__);
        $data = \Illuminate\Support\Facades\Validator::make($input, [
            'vnd_supplement' => 'required|array|list|min:1|max:100',
            'vnd_supplement.*' => 'required|array:order_item_id,unit_vnd',
            'vnd_supplement.*.order_item_id' => 'required|integer|min:1|distinct',
            'vnd_supplement.*.unit_vnd' => ConsignmentDeclaredMoney::VND_RULE,
        ])->validate();

        return DB::transaction(function () use ($order, $account, $data) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            abort_unless($order->service_order_kind === 'consignment'
                && DB::table('customer_accounts')->where('id', $account)->where('customer_id', $order->customer_id)->exists(), 404);
            $this->assertVndSupplementOpen($order, true);
            $before = $after = [];
            foreach ($data['vnd_supplement'] as $item) {
                $row = DB::table('consignment_item_declarations as d')
                    ->join('order_items as i', 'i.id', '=', 'd.order_item_id')
                    ->where('d.order_id', $order->id)->where('d.order_item_id', $item['order_item_id'])
                    ->where('i.quantity', '>', 0)->select('d.*')->lockForUpdate()->first();
                abort_unless($row && $row->declared_currency === 'CNY' && $row->declared_value !== null,
                    422, 'Sản phẩm không thuộc khai báo CNY cần bổ sung.');
                $metadata = json_decode($row->attributes ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $unit = ConsignmentDeclaredMoney::multiply((string) $item['unit_vnd'], 1);
                if (isset($metadata['declared_unit_vnd'])) {
                    abort_unless($metadata['declared_unit_vnd'] === $unit, 409, 'Đơn giá VND đã được ghi. Liên hệ hỗ trợ để điều chỉnh.');
                    continue;
                }
                $metadata['declared_unit_vnd'] = $unit;
                DB::table('consignment_item_declarations')->where('id', $row->id)->update([
                    'attributes' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_at' => now(),
                ]);
                $before[] = ['order_item_id' => (int) $row->order_item_id, 'declared_cny' => $row->declared_value, 'unit_vnd' => null];
                $after[] = ['order_item_id' => (int) $row->order_item_id, 'declared_cny' => $row->declared_value, 'unit_vnd' => $unit];
            }
            if ($after !== []) {
                \App\Models\AuditLog::create(['action' => 'consignment_declaration_vnd_supplemented',
                    'entity_type' => 'Order', 'entity_id' => $order->id, 'created_at' => now(),
                    'before_data' => ['items' => $before], 'after_data' => ['customer_account_id' => $account, 'items' => $after]]);
            }

            return ['declared_items' => $this->list($order), 'declared_totals' => $this->totals($order)];
        }, 3);
    }

    public function vndSupplementAllowed(Order $order): bool
    {
        return $this->vndSupplementBlocker($order) === null;
    }

    private function assertVndSupplementOpen(Order $order, bool $lock): void
    {
        $reason = $this->vndSupplementBlocker($order, $lock);
        abort_if($reason !== null, 409, $reason ?? '');
    }

    private function vndSupplementBlocker(Order $order, bool $lock = false): ?string
    {
        if (in_array($order->status, ['cancelled', 'completed'], true)
            || $order->paymentVouchers()->whereNotIn('status', ['cancelled'])->exists()) {
            return 'Đơn đã có chứng từ hoặc đã kết thúc. Liên hệ hỗ trợ để điều chỉnh.';
        }
        $packageIds = $order->cnPackages()->pluck('id');
        if (DB::table('vn_packages')->whereIn('cn_package_id', $packageIds)->whereNotNull('payment_voucher_id')->exists()) {
            return 'Kiện đã có phiếu quyết toán. Liên hệ hỗ trợ để điều chỉnh.';
        }
        $batchIds = DB::table('cn_batch_packages')->whereIn('cn_package_id', $packageIds)->pluck('cn_batch_id');
        $batches = DB::table('cn_batches')->whereIn('id', $batchIds)->orderBy('id');
        if ($lock) $batches->lockForUpdate();
        $batches = $batches->get(['id', 'journey_status']);
        if ($batches->contains(fn ($batch) => in_array($batch->journey_status, [
            'import_customs_cleared', 'vn_warehouse_in_transit', 'vn_warehouse_arrived', 'completed',
        ], true)) || DB::table('batch_customs_records')->whereIn('cn_batch_id', $batches->pluck('id'))->where('direction', 'import')->exists()
            || DB::table('batch_customs_tax_calculations')->whereIn('cn_batch_id', $batches->pluck('id'))->where('status', 'confirmed')->exists()) {
            return 'Hồ sơ hải quan đã chốt. Liên hệ hỗ trợ để điều chỉnh theo chứng từ.';
        }
        return null;
    }


    public function trackingProducts(OrderTracking $tracking): array
    {
        $tracking->loadMissing('trackingItems.orderItem', 'order');
        $declarations = collect($this->list($tracking->order))->keyBy('order_item_id');
        $services = OrderServiceRequest::where('order_id', $tracking->order_id)
            ->where('status', '!=', 'cancelled')->get(['scope', 'item_ids', 'price_snapshot']);

        return $tracking->trackingItems->filter(fn ($allocation) => $allocation->orderItem !== null)
            ->map(function ($allocation) use ($declarations, $services) {
                $item = $allocation->orderItem;
                $declaration = $declarations->get($item->id, []);
                return [
                    'id' => $item->id, 'name' => $item->product_name,
                    'sku' => $declaration['sku'] ?? null, 'color' => $item->color, 'size' => $item->size,
                    'category' => $declaration['category'] ?? null, 'has_image' => $declaration['has_image'] ?? false,
                    'quantity' => (int) $allocation->quantity,
                    'services' => $services->filter(fn ($service) => $service->scope === 'order'
                        || in_array((int) $item->id, array_map('intval', $service->item_ids ?? []), true))
                        ->map(fn ($service) => $service->price_snapshot['name'] ?? null)->filter()->values()->all(),
                ];
            })->values()->all();
    }

    public function image(Order $order, int $itemId): StreamedResponse
    {
        $metadata = DB::table('consignment_item_declarations')->where('order_id', $order->id)
            ->where('order_item_id', $itemId)->value('attributes');
        $path = json_decode($metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR)['image_path'] ?? '';
        $disk = Storage::disk('local');
        abort_unless(is_string($path) && preg_match('~\Aconsignment-product-images/[a-zA-Z0-9]+\.(?:jpe?g|png|webp)\z~', $path)
            && $disk->exists($path), 404);
        $mime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($path, PATHINFO_EXTENSION)];

        return $disk->response($path, null, ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff']);
    }
}
