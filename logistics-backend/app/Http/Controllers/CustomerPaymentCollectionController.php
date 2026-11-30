<?php

namespace App\Http\Controllers;

use App\Models\DeliveryRequest;
use App\Models\GhnStagingDispatch;
use App\Models\PaymentVoucher;
use App\Services\Payments\PaymentCollectionService;
use App\Services\Shipping\DispatchEligibilityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class CustomerPaymentCollectionController extends Controller
{
    public function __construct(private readonly PaymentCollectionService $service) {}

    public function show(Request $request, int $voucher): JsonResponse
    {
        $row = PaymentVoucher::query()->where('customer_id', $this->customerId($request))->findOrFail($voucher);

        $authorization = $this->service->installed() ? $row->collectionAuthorization()->first() : null;
        $view = $this->service->present($row, $authorization, true);
        $view['dispatch_readiness'] = app(DispatchEligibilityService::class)->voucherReadiness($row, $authorization);
        $view['ghn_staging'] = GhnStagingDispatch::customerSummary($row->id);
        $view['direct_payment_held'] = GhnStagingDispatch::paymentHeld($row->id);

        return response()->json($view)
            ->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, int $voucher): JsonResponse
    {
        $input = $request->validate([
            'method' => ['required', Rule::in(PaymentCollectionService::METHODS)],
            'delivery_method' => ['sometimes', 'required', Rule::in([DeliveryRequest::METHOD_DELIVERY, DeliveryRequest::METHOD_PICKUP])],
        ]);
        $this->service->request($voucher, $input['method'], $this->customerId($request), $input['delivery_method'] ?? null);

        return $this->show($request, $voucher);
    }

    public function cancel(Request $request, int $voucher): JsonResponse
    {
        $this->service->cancelRequest($voucher, $this->customerId($request));

        return $this->show($request, $voucher);
    }

    public function confirmReceipt(Request $request, int $voucher): JsonResponse
    {
        $this->service->confirmReceipt($voucher, $this->customerId($request));

        return $this->show($request, $voucher);
    }

    private function customerId(Request $request): int
    {
        return (int) $request->user('customer')->customer_id;
    }
}
