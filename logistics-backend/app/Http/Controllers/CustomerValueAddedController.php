<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderServiceRequest;
use App\Models\OrderServiceTask;
use App\Services\Fees\ValueAddedCustomerView;
use App\Services\Fees\ValueAddedService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class CustomerValueAddedController extends Controller
{
    public function index(Request $request, int $order): array
    {
        $owned = Order::where('customer_id', $request->user('customer')->customer_id)->findOrFail($order);

        return ['services' => OrderServiceRequest::with('tasks')->where('order_id', $order)->get()->map(fn ($service) => [
            'id' => $service->id, 'name' => $service->price_snapshot['name'] ?? '', 'status' => $service->status,
            'scope' => $service->scope, 'price_snapshot' => $service->price_snapshot,
            'tasks' => $service->tasks->map(fn ($task) => ValueAddedCustomerView::task($task, $service)),
        ])->all(), 'value_added_options' => \App\Services\Orders\ValueAddedCatalogue::customerOptions($owned)];
    }

    public function acceptParcelScope(Request $request, int $task, ValueAddedService $services): array
    {
        $data = $request->validate(['scope_hash' => 'required|string|regex:/\A[a-f0-9]{64}\z/', 'accepted' => 'required|accepted']);
        $row = $services->acceptParcelScope($task, (int) $request->user('customer')->id, $data['scope_hash']);

        return ['task' => ValueAddedCustomerView::task($row, OrderServiceRequest::findOrFail($row->request_id))];
    }

    public function decideFeeConsent(Request $request, int $task): array
    {
        $data = $request->validate(['token'=>'required|uuid','decision'=>'required|in:accept,reject',
            'reason'=>'nullable|required_if:decision,reject|string|min:5|max:1000']);
        return app(\App\Services\Fees\ConsignmentPriceConsent::class)->decide(
            $task, $request->user('customer'), $data['token'], $data['decision'], $data['reason'] ?? null);
    }

    public function evidence(Request $request, int $task, int $index)
    {
        $row = OrderServiceTask::findOrFail($task);
        $service = OrderServiceRequest::findOrFail($row->request_id);
        Order::where('customer_id', $request->user('customer')->customer_id)->findOrFail($service->order_id);
        $path = \App\Services\Fees\ValueAddedCustomerView::hasCustomerEvidence($row) ? ($row->evidence[$index] ?? null) : null;
        abort_unless(is_string($path) && preg_match('~\Aservice-evidence/'.$task.'/[A-Za-z0-9_-]+\.(?:jpe?g|png|webp)\z~Di', $path) === 1 && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
