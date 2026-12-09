<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\AuditLog;
use App\Services\Orders\CustomerOrderCancellation;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomerOrderCancellationController extends Controller
{
    public function eligibility(Request $r, int $order, CustomerOrderCancellation $service)
    {
        $data = $r->validate(['idempotency_key' => 'sometimes|uuid']);
        $record = Order::where('customer_id', $r->user('customer')->customer_id)->findOrFail($order);
        $result = $service->inspect($record);
        if (isset($data['idempotency_key'])) {
            $audit = AuditLog::where('entity_type', 'Order')->where('entity_id', $record->id)->where('action', 'customer_self_cancel')
                ->where('after_data->customer_account_id', $r->user('customer')->id)->where('after_data->idempotency_key', $data['idempotency_key'])->first();
            $result['cancellation_result'] = $audit ? ['cancelled' => true, 'order' => $record->only(['id', 'order_code', 'status'])] : null;
        }
        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function cancel(Request $r, int $order, CustomerOrderCancellation $service)
    {
        if (is_string($r->input('reason_detail'))) $r->merge(['reason_detail' => trim($r->input('reason_detail'))]);
        $data = $r->validate([
            'reason' => 'required_without:reason_code|string|min:5|max:2000',
            'reason_code' => ['sometimes', 'required', Rule::in(array_keys(CustomerOrderCancellation::REASONS))],
            'reason_detail' => 'required_if:reason_code,other|nullable|string|max:2000',
            'idempotency_key' => 'required|uuid', 'customer_id' => 'prohibited', 'user_id' => 'prohibited',
        ]);
        if (($data['reason_code'] ?? null) === 'other') {
            $r->validate(['reason_detail' => 'required|string|min:5|max:2000']);
        }
        $record = Order::where('customer_id', $r->user('customer')->customer_id)->findOrFail($order);

        return response()->json($service->cancel($record, $r->user('customer'), $data));
    }
}
