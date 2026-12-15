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
        return DB::table('consignment_item_declarations')->where('order_id', $order->id)
            ->whereNotNull('declared_value')->whereNotNull('declared_currency')
            ->selectRaw('declared_currency AS currency, SUM(declared_value) AS amount')
            ->groupBy('declared_currency')->orderBy('declared_currency')->get()->all();
    }

    public function list(Order $order): array
    {
        return DB::table('consignment_item_declarations')->where('order_id', $order->id)
            ->get(['order_item_id', 'declared_value', 'declared_currency', 'attributes'])
            ->map(function ($row) {
                $metadata = json_decode($row->attributes ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                unset($row->attributes);

                return (array) $row + [
                    'category' => $metadata['category'] ?? null,
                    'sku' => $metadata['sku'] ?? null,
                    'has_image' => isset($metadata['image_path']),
                    'declared_trackings' => $metadata['declared_trackings'] ?? [],
                ];
            })->all();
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
