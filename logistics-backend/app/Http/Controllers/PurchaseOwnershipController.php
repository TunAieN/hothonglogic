<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Orders\PurchaseOwnershipService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class PurchaseOwnershipController extends Controller
{
    public function index(Request $r, PurchaseOwnershipService $service)
    {
        app(PermissionService::class)->authorize($r->user(), 'orders.read');
        abort_unless(Schema::hasTable('order_purchase_assignments'), 503, 'Chưa triển khai phân công mua hàng.');
        $canAssign = app(PermissionService::class)->allows($r->user(), 'orders.purchase.assign');
        $rows = Order::whereIn('status', ['pending', 'awaiting_deposit', 'deposited', 'purchasing'])->when(! $canAssign, fn ($q) => $q->where(fn ($q) => $q->whereDoesntHave('purchaseAssignment')->orWhereHas('purchaseAssignment', fn ($a) => $a->where('owner_id', $r->user()->id))))->latest('id')->limit(50)->get();

        return response()->json(['data' => $rows->map(fn ($o) => $o->only(['id', 'order_code', 'status']) + ['assignment' => $service->describe($o)]), 'can_assign' => $canAssign])->header('Cache-Control', 'no-store');
    }

    public function show(Request $r, int $order, PurchaseOwnershipService $service)
    {
        app(PermissionService::class)->authorize($r->user(), 'orders.read');
        $record = Order::findOrFail($order);
        $assign = app(PermissionService::class)->allows($r->user(), 'orders.purchase.assign');
        $assignment = $service->describe($record);

        $eligible = $service->eligible($r->user());
        $own = ! $assignment['owner'] || $assignment['owner']['id'] === $r->user()->id;
        return response()->json(['assignment' => $assignment, 'can_assign' => $assign,
            'can_confirm' => $record->status === 'pending' && $eligible && $own && ! $assignment['accepted_at'],
            'can_setup_deposit' => $record->status === 'pending' && $eligible && $own && (bool) $assignment['accepted_at'],
            'confirmation_block_reason' => ! $eligible ? 'Cần quyền tiếp nhận Mua hàng hoặc Super Admin.' : (! $own ? 'Đơn đã phân công cho người khác; cần chuyển giao có lý do.' : null),
            'can_accept' => ! in_array($record->status, ['cancelled', 'completed', 'delivered'], true) && ($assignment['owner']['id'] ?? null) === $r->user()->id && $eligible && ! $assignment['accepted_at'],
            'staff' => $assign ? User::with('role')->where('status', 'active')->get()->filter(fn ($u) => $service->eligible($u))->map(fn ($u) => $u->only(['id', 'name']))->values() : []])->header('Cache-Control', 'no-store');
    }

    public function update(Request $r, int $order, PurchaseOwnershipService $service)
    {
        $data = $r->validate(['action' => 'required|in:assign,accept', 'version' => 'required|integer|min:0', 'owner_id' => 'required_if:action,assign|integer|min:1', 'reason' => 'required_if:action,assign|string|min:5|max:2000', 'idempotency_key' => 'required|uuid']);

        return response()->json(['assignment' => $service->change(Order::findOrFail($order), $data, $r->user())]);
    }

    public function receive(Request $r, int $order, PurchaseOwnershipService $service)
    {
        $data = $r->validate(['idempotency_key' => 'required|uuid']);
        return response()->json(['assignment' => $service->confirmReceipt(Order::findOrFail($order), $r->user(), $data['idempotency_key'])]);
    }
}
