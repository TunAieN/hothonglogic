<?php

namespace App\Http\Controllers;

use App\Exceptions\CnPackageInputException;
use App\Models\Order;
use App\Services\Auth\PermissionService;
use App\Services\Orders\CrossBorderShipping;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CrossBorderOrderController extends Controller
{
    public function show(Order $order, CrossBorderShipping $shipping, PermissionService $permissions, Request $request): JsonResponse
    {
        $permissions->authorize($request->user(), 'orders.read');
        $selection = $shipping->present($order, true);
        $canUpdate = $shipping->enabled() && $permissions->allows($request->user(), 'orders.update');

        return response()->json([
            'selection' => $selection,
            'charges' => \App\Models\PaymentVoucherPackage::query()->where('order_id', $order->id)
                ->whereHas('voucher', fn ($query) => $query->where('status', '<>', 'cancelled'))
                ->with('voucher.items')->get()->map(fn ($package) => [
                    'voucher_id' => $package->payment_voucher_id, 'voucher_code' => $package->voucher->voucher_code,
                    'weight' => $package->chargeable_weight, 'rate_id' => $package->shipping_rate_id,
                    'fee' => $package->shipping_fee,
                    'method' => $package->voucher->items->first(fn ($item) => $item->item_type === 'weight_fee' && (int) $item->reference_id === (int) $package->id)?->metadata['cross_border_rate']['calculation_method'] ?? null,
                ]),
            'options' => $selection && $canUpdate ? $shipping->customerOptions() : [],
            'can_update' => $canUpdate,
        ])->header('Cache-Control', 'no-store');
    }

    public function update(Order $order, CrossBorderShipping $shipping, PermissionService $permissions, Request $request): JsonResponse
    {
        $permissions->authorize($request->user(), 'orders.read');
        $permissions->authorize($request->user(), 'orders.update');
        $data = $request->validate([
            'action' => ['required', 'in:confirm,propose'],
            'version' => ['required', 'integer', 'min:1'],
            'service_id' => ['required_if:action,propose', 'integer', 'min:1'],
            'route_id' => ['required_if:action,propose', 'integer', 'min:1'],
            'reason' => ['required_if:action,propose', 'string', 'max:1000'],
        ]);
        try {
            $shipping->staffUpdate($order, (int) $request->user()->id, $data);
        } catch (CnPackageInputException $exception) {
            abort($exception->status, $exception->getMessage());
        }

        return $this->show($order, $shipping, $permissions, $request);
    }
}
