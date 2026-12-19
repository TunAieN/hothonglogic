<?php

namespace App\Http\Controllers;

use App\Models\{Order, SupportCase};
use App\Services\Auth\PermissionService;
use App\Services\Support\{SupportCaseService, WalletCancellationWorkflow};
use Illuminate\Http\Request;

final class WalletCancellationController extends Controller
{
    public function index(Request $request, SupportCaseService $cases)
    {
        app(PermissionService::class)->authorize($request->user(), 'support_cases.refund.read');
        $input = $request->validate(['q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1', 'state' => 'nullable|in:all,proposed,approved,executed,reconciled,completed,rejected']);
        $query = $cases->scope(SupportCase::query(), $request->user())
            ->where(fn ($q) => $q->where('source_key', 'like', WalletCancellationWorkflow::PREFIX.'%')->orWhereHas('refunds', fn ($refunds) => $refunds->where('settlement_method', 'wallet')));
        if ($q = trim($input['q'] ?? '')) {
            $query->where(fn ($x) => $x->where('code', 'like', '%'.$q.'%')
                ->orWhereHas('order', fn ($o) => $o->where('order_code', 'like', '%'.$q.'%'))
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', '%'.$q.'%')->orWhere('code', 'like', '%'.$q.'%')->orWhere('phone', 'like', '%'.$q.'%')));
        }
        $candidates = (clone $query)->with(['order:id,status', 'refunds'])->get();
        $state = function ($case) {
            if (in_array($case->status, ['resolved', 'closed'], true) && ($case->type !== 'cancel' || $case->order?->status === 'cancelled')) return 'completed';
            if ($case->status === 'rejected') return 'rejected';
            $statuses = $case->refunds->where('status', '!=', 'rejected')->pluck('status');
            foreach (['proposed', 'reviewed', 'approved', 'executed', 'reconciled'] as $status) if ($statuses->contains($status)) return $status === 'reviewed' ? 'proposed' : $status;
            return 'proposed';
        };
        $counts = $candidates->countBy($state)->all(); $counts['all'] = $candidates->count();
        if (($input['state'] ?? 'all') !== 'all') $query->whereIn('id', $candidates->filter(fn ($case) => $state($case) === $input['state'])->modelKeys());
        $result = $query->with(['customer:id,code,name', 'order:id,order_code,status', 'refunds', 'actions' => fn ($q) => $q->where('action', 'wallet_cancellation_started')])->latest('id')->paginate(20)->toArray();
        foreach ($result['data'] as &$row) {
            $row['requested_vnd'] = $row['actions'][0]['data']['source_received_vnd'] ?? null;
            unset($row['actions']);
        }
        unset($row);
        $result['counts'] = $counts;
        return response()->json($result);
    }

    public function orders(Request $request)
    {
        app(PermissionService::class)->authorize($request->user(), 'orders.read');
        app(PermissionService::class)->authorize($request->user(), 'support_cases.refund.propose');
        $input = $request->validate(['q' => 'nullable|string|max:100']);
        $query = Order::with('customer:id,name,code')->where(fn ($q) => $q->whereNull('service_order_kind')->orWhere('service_order_kind', '!=', 'consignment'));
        if ($q = trim($input['q'] ?? '')) $query->where('order_code', 'like', '%'.$q.'%');
        $orders = $query->latest('id')->limit(25)->get(['id', 'order_code', 'customer_id', 'status', 'product_total_vnd']);
        foreach ($orders as $order) $order->setAttribute('received_deposit_vnd', app(\App\Services\Payments\CustomerLedgerService::class)->vnd(
            \App\Models\PaymentTransaction::whereHas('voucher', fn ($q) => $q->where('order_id', $order->id)->where('customer_id', $order->customer_id)->where('voucher_type', 'deposit')->whereNull('cancelled_at')->where('status', '!=', 'cancelled'))->where('status', 'confirmed')->sum('amount')));
        return $orders;
    }

    public function store(Request $request, WalletCancellationWorkflow $workflow)
    {
        $input = $request->validate(['order_id' => 'required|integer|min:1', 'reason' => 'required|string|min:10|max:4000', 'idempotency_key' => 'required|uuid']);
        $case = \Illuminate\Support\Facades\DB::transaction(function () use ($workflow, $input, $request) {
            $case = $workflow->begin(Order::findOrFail($input['order_id']), $input, $request->user());
            return $workflow->prepare($case, $request->user());
        }, 3);
        return response()->json(['id' => $case->id, 'version' => $case->version], 201);
    }

    public function advanceRefund(Request $request, SupportCaseService $cases, WalletCancellationWorkflow $workflow, int $case, int $refund)
    {
        $input = $request->validate(['version' => 'required|integer|min:1', 'idempotency_key' => 'required|uuid',
            'action' => 'required|in:review,approve,execute,reconcile,reject', 'note' => 'required|string|min:10|max:4000',
            'reviewed_eligible_vnd' => 'nullable|integer|min:1', 'basis_attachment_id' => 'nullable|integer|min:1']);
        $record = $cases->scope(SupportCase::query(), $request->user())->findOrFail($case);
        return response()->json($workflow->advanceRefund($record, $refund, $input, $request->user()));
    }

    public function reject(Request $request, SupportCaseService $cases, WalletCancellationWorkflow $workflow, int $case)
    {
        $input = $request->validate(['version' => 'required|integer|min:1', 'reason' => 'required|string|min:10|max:4000']);
        $record = $cases->scope(SupportCase::query(), $request->user())->findOrFail($case);
        $result = $workflow->reject($record, $request->user(), $input['version'], $input['reason']);
        return response()->json(['id' => $result->id, 'version' => $result->version]);
    }

    public function finish(Request $request, SupportCaseService $cases, WalletCancellationWorkflow $workflow, int $case)
    {
        $input = $request->validate(['version' => 'required|integer|min:1']);
        $record = $cases->scope(SupportCase::query(), $request->user())->findOrFail($case);
        return response()->json($workflow->finish($record, $request->user(), $input['version']));
    }
}
