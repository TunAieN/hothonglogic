<?php

namespace App\Services\Support;

use App\Models\CaseResolution;
use App\Models\CaseWorkItem;
use App\Models\CnPackage;
use App\Models\CustomerBalanceLedger;
use App\Models\Order;
use App\Models\OrderTracking;
use App\Models\PaymentVoucher;
use App\Models\RefundRequest;
use App\Models\SupportCase;
use App\Models\User;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Services\Auth\PermissionService;
use App\Services\Orders\PurchaseShopIdentity;
use App\Services\Payments\CustomerLedgerService;
use App\Services\Warehouses\Vietnam\VietnamWarehouseReceiptService;

/** Read-through observations. Never persists a guessed state or executes a recommendation. */
class CaseInvestigationService
{
    public function inspect(SupportCase $case, User $actor): array
    {
        app(SupportCaseService::class)->authorize($actor, $case, 'read');
        $permissions = app(PermissionService::class);
        $finance = $permissions->allows($actor, 'support_cases.refund.read');
        $order = $case->order;
        // A corrupt link must not expose a different customer's order or finances.
        $conflicts = [];
        if ($order && (int) $order->customer_id !== (int) $case->customer_id) {
            $conflicts[] = 'Khách sở hữu đơn không khớp hồ sơ. Cần người có quyền xác minh liên kết nguồn.';
            $order = null;
        }
        $cn = CnPackage::query()->where(function ($q) use ($case, $order) {
            $q->whereRaw('1=0');
            if ($order) {
                $q->orWhere('order_id', $order->id);
            }
            if ($case->cn_package_id) {
                $q->orWhere('id', $case->cn_package_id);
            }
            if ($case->vnPackage?->cn_package_id) {
                $q->orWhere('id', $case->vnPackage->cn_package_id);
            }
        })->with(['warehouse', 'creator', 'packageItems', 'batches'])->get();
        $cn = $cn->filter(fn ($p) => ! $p->order_id || ($order && (int) $p->order_id === $order->id))->values();
        $vn = VnPackage::query()->where(function ($q) use ($case, $cn) {
            $q->whereIn('cn_package_id', $cn->pluck('id'));
            if ($case->vn_package_id) {
                $q->orWhere('id', $case->vn_package_id);
            }
        })->with(['receipt.warehouse', 'inspectedItems', 'evidences', 'exportItem.slip'])->get();
        $trackings = $order ? $order->orderTrackings()->with('trackingItems')->get() : collect();
        $purchases = $order ? $order->taobaoPurchaseOrders()->with('items')->get() : collect();
        $items = $order ? $order->items()->get()->map(function ($item) use ($purchases, $cn, $vn) {
            $lines = $purchases->where('status', 'confirmed')->flatMap->items->where('order_item_id', $item->id);
            $inspections = $vn->flatMap->inspectedItems->where('order_item_id', $item->id);
            $declarations = $cn->flatMap->packageItems->where('order_item_id', $item->id);

            return $item->only(['id', 'product_name', 'product_link', 'color', 'size', 'quantity', 'shop_name', 'shop_id']) + [
                'platform' => PurchaseShopIdentity::platform($item->product_link),
                'shop_verification' => $item->shop_source['verification_status'] ?? 'not_verified',
                'purchased_quantity' => $lines->isEmpty() ? null : (int) $lines->sum('quantity'),
                'declared_quantity' => $declarations->isEmpty() ? null : (int) $declarations->sum('quantity'),
                'received_quantity' => $inspections->isEmpty() ? null : (int) $inspections->sum('received_quantity'),
                'inspections' => $inspections->map(fn ($i) => $i->only(['id', 'vn_package_id', 'expected_quantity', 'received_quantity', 'damaged_quantity', 'missing_quantity', 'good_quantity', 'discrepancy_type', 'received_sku', 'received_variant', 'condition_status']))->values()->all(),
                'source' => $this->source('order_items', $item->id, $item->updated_at, '/orders/show/'.$item->order_id),
            ];
        })->all() : [];
        $receipts = VnBatchReceipt::whereIn('id', $vn->pluck('vn_batch_receipt_id')->push($case->vn_batch_receipt_id)->filter()->unique())
            ->with(['batch.packages', 'packages', 'warehouse'])->get();
        $receiptRows = $receipts->map(function ($r) {
            // Reuse the exact source warehouse difference algorithm (pending scans are not loss).
            $summary = app(VietnamWarehouseReceiptService::class)->calculateSummary($r->batch->packages, $r->packages);
            $scanned = $r->packages->whereNotNull('cn_package_id')->pluck('cn_package_id');

            return $r->only(['id', 'cn_batch_id', 'batch_code', 'status', 'updated_at']) + [
                'warehouse' => $r->warehouse?->name,
                'expected' => $summary['expectedCount'], 'received' => $summary['receivedCount'],
                'missing' => $r->batch->packages->whereNotIn('id', $scanned)->map(fn ($p) => ['id' => $p->id, 'tracking_number' => $p->tracking_number, 'state' => in_array($r->status, ['draft', 'checking'], true) ? 'Chưa quét đủ; chưa kết luận thiếu/mất' : 'Chưa nhận theo đối chiếu nguồn; chưa kết luận mất'])->values()->all(),
                'source' => $this->source('vn_batch_receipts', $r->id, $r->updated_at, '/vietnam-warehouse?batch='.rawurlencode($r->batch_code)),
            ];
        })->all();
        $cnRows = $cn->map(fn ($p) => $p->only(['id', 'order_id', 'order_tracking_id', 'tracking_number', 'carrier', 'receiver_name', 'status', 'package_condition', 'received_at', 'updated_at']) + [
            'warehouse' => $p->warehouse?->name, 'scanned_by' => $p->creator?->name,
            'batches' => $p->batches->map(fn ($b) => $b->only(['id', 'batch_code', 'status', 'departed_at', 'arrived_at', 'handed_over_at', 'carrier_name', 'transport_code', 'vehicle_plate']))->all(),
            'source' => $this->source('cn_packages', $p->id, $p->updated_at, '/china-warehouse?package='.$p->id),
        ])->all();
        $vnRows = $vn->map(fn ($p) => $p->only(['id', 'cn_package_id', 'vn_batch_receipt_id', 'tracking_number_snapshot', 'inspection_status', 'item_inspection_status', 'physical_condition', 'error_resolution_status', 'exception_reason', 'scanned_at', 'received_at', 'delivery_status', 'updated_at']) + [
            'warehouse' => $p->receipt?->warehouse?->name,
            'export' => $p->exportItem?->slip?->only(['id', 'export_code', 'status', 'updated_at']),
            'items' => $p->inspectedItems->map(fn ($i) => $i->only(['order_item_id', 'expected_quantity', 'received_quantity', 'damaged_quantity', 'missing_quantity', 'good_quantity', 'discrepancy_type', 'condition_status']))->all(),
            'source' => $this->source('vn_packages', $p->id, $p->updated_at, '/vietnam-warehouse?package='.$p->id),
        ])->all();
        $deliveries = $order ? $order->deliveryRequests()->with('shipments.trackingEvents')->get() : collect();
        $deliveryRows = $deliveries->map(fn ($d) => $d->only(['id', 'status', 'delivery_method', 'updated_at']) + [
            'shipments' => $d->shipments->map(fn ($s) => $s->only(['id', 'tracking_number', 'carrier_code', 'status', 'updated_at']) + [
                'events' => $s->trackingEvents->sortBy('occurred_at')->map(fn ($e) => $e->only(['id', 'carrier_status', 'internal_status', 'description', 'location', 'occurred_at', 'source']))->values()->all(),
            ])->all(),
            'source' => $this->source('delivery_requests', $d->id, $d->updated_at, '/orders/show/'.$order->id),
        ])->all();
        $hasVn = $vn->contains(fn ($p) => $p->receipt?->status !== 'cancelled' && ($p->scanned_at !== null || $p->received_at !== null));
        $international = $cn->flatMap->batches->contains(fn ($b) => $b->departed_at !== null || in_array($b->status, ['exporting', 'arrived_vn', 'completed'], true));
        $delivered = $vn->contains('delivery_status', 'delivered') || $deliveries->contains('status', 'delivered')
            || $deliveries->flatMap->shipments->contains('status', 'delivered');
        // Order purchasing and parcel warehousing are separate lifecycles. Different
        // stage names alone are not contradictory evidence.
        foreach ($cn as $package) {
            $tracking = $trackings->firstWhere('id', $package->order_tracking_id);
            if ($tracking && $tracking->tracking_number !== $package->tracking_number) {
                $conflicts[] = 'Mã trên kiện #'.$package->id.' khác vận đơn liên kết #'.$tracking->id.'. Cần đối chiếu nhãn gốc.';
            }
        }
        $funds = $finance ? $this->finances($case, $order) : null;
        if ($funds && $funds['payment_mismatch']) {
            $conflicts[] = 'Số tiền đã ghi trên phiếu khác tổng giao dịch xác nhận. Kế toán cần đối soát; không lấy một nguồn ghi đè nguồn còn lại.';
        }
        $tasks = CaseWorkItem::where('support_case_id', $case->id)->get();
        $resolution = CaseResolution::where('support_case_id', $case->id)->first();
        $evidence = $vn->flatMap(fn ($p) => $p->evidences->map(fn ($e) => [
            'id' => $e->id, 'package_id' => $p->id, 'name' => $e->original_name, 'category' => $e->evidence_type, 'mime' => $e->mime_type,
            'source' => $this->source('vn_package_evidences', $e->id, $e->updated_at, '/vietnam-warehouse?package='.$p->id),
        ]))->values()->all();
        $context = [
            'observed_at' => now()->toISOString(), 'mode' => 'read_only',
            'order' => $order ? $order->only(['id', 'order_code', 'customer_id', 'status', 'created_at', 'updated_at', 'submitted_at']) + ['source' => $this->source('orders', $order->id, $order->updated_at, '/orders/show/'.$order->id)] : null,
            'items' => $items,
            'purchases' => $purchases->map(fn ($p) => $p->only(['id', 'platform', 'external_order_code', 'shop_id', 'shop_name', 'status', 'purchased_at', 'confirmed_at', 'confirmed_by', 'created_by', 'updated_at']) + ['source' => $this->source('taobao_purchase_orders', $p->id, $p->updated_at, '/orders/show/'.$p->order_id)])->all(),
            'trackings' => $trackings->map(fn ($t) => $t->only(['id', 'tracking_number', 'carrier', 'status', 'dispatched_at', 'updated_at']) + ['items' => $t->trackingItems->map(fn ($i) => $i->only(['order_item_id', 'quantity']))->all(), 'source' => $this->source('order_trackings', $t->id, $t->updated_at, '/orders/show/'.$t->order_id)])->all(),
            'cn_packages' => $cnRows, 'vn_packages' => $vnRows, 'receipts' => $receiptRows, 'deliveries' => $deliveryRows,
            'finance' => $funds, 'source_evidence' => $evidence,
            'conflicts' => array_values(array_unique($conflicts)),
            'related_cases' => app(SupportCaseService::class)->scope(SupportCase::query(), $actor)->where('id', '!=', $case->id)->where(function ($q) use ($order, $case) {
                $q->whereRaw('1=0');
                if ($order) {
                    $q->orWhere('order_id', $order->id);
                }
                if ($case->cn_package_id) {
                    $q->orWhere('cn_package_id', $case->cn_package_id);
                }
                if ($case->vn_package_id) {
                    $q->orWhere('vn_package_id', $case->vn_package_id);
                }
            })->get(['id', 'code', 'type', 'title', 'status'])->all(),
            'candidates' => $case->type === 'cn_warehouse' && ! $order ? $this->candidates($cn, $actor) : [],
        ];
        $context['guidance'] = app(CaseGuidanceService::class)->suggest($case, $actor, $context, [
            'order_present' => (bool) $order, 'has_vn' => $hasVn, 'international' => $international, 'delivered' => $delivered,
            'has_tracking' => $trackings->isNotEmpty() || $cn->isNotEmpty(),
            'purchased' => $purchases->contains('status', 'confirmed'), 'purchase_draft' => $purchases->isNotEmpty(),
            'cn_received' => $cn->contains(fn ($p) => $p->received_at !== null),
            'last_mile' => ! $delivered && ($vn->contains(fn ($p) => in_array($p->delivery_status, ['shipping', 'delivering', 'in_transit'], true)) || $deliveries->flatMap->shipments->contains(fn ($s) => in_array($s->status, ['shipping', 'delivering', 'picked_up', 'in_transit'], true) || $s->trackingEvents->contains(fn ($e) => in_array($e->internal_status, ['picked_up', 'delivering', 'out_for_delivery'], true)))),
        ], $tasks, $resolution);
        $catalog = app(SupportCatalog::class);
        $context['request_group'] = ['key' => $catalog->key($case), ...$catalog->displayGroups()[$catalog->key($case)]];
        $context['request_context'] = $catalog->context($case);

        $context['procedure'] = app(CaseProcedureService::class)->describe($case, $actor, $context);

        return $context;
    }

    private function source(string $table, int $id, $updated, string $url): array
    {
        return ['table' => $table, 'id' => $id, 'updated_at' => $updated?->toISOString(), 'url' => $url, 'verification' => 'source_record', 'note' => 'Đã đọc bản ghi nguồn; không thay cho kết luận xác minh nghiệp vụ.'];
    }

    private function finances(SupportCase $case, ?Order $order): ?array
    {
        // No order means no basis for aggregating every payment of this customer.
        if (! $order) {
            return null;
        }
        $vouchers = PaymentVoucher::where('customer_id',$case->customer_id)
            ->where(fn($q)=>$q->where('order_id',$order->id)->orWhereHas('packages',fn($p)=>$p->where('order_id',$order->id)))
            ->with(['transactions', 'items'])->get();
        $transactions = $vouchers->flatMap->transactions->where('status', 'confirmed');
        $refunds = RefundRequest::whereIn('support_case_id', SupportCase::where('order_id', $order->id)->where('customer_id', $case->customer_id)->select('id'))->get();
        $active = $refunds->where('status', '!=', 'rejected')->whereNull('reversal_ledger_id');
        $regular = $active->where('source_type', '!=', 'compensation');
        $comp = $active->where('source_type', 'compensation');
        $sources = $transactions->map(fn ($t) => app(CaseRefundService::class)->budget($t,$order->id))->values();
        $applied = CustomerBalanceLedger::where('customer_id', $case->customer_id)->where('type', 'debit')->whereNull('transaction_id')->whereIn('payment_voucher_id', $vouchers->pluck('id'))->get();
        $appliedRows = $applied->map(function ($d) use ($vouchers,$order) {
            $voucher = $vouchers->firstWhere('id', $d->payment_voucher_id);
            $requests = RefundRequest::where('source_ledger_id', $d->id)->where('status', '!=', 'rejected')->whereNull('reversal_ledger_id')->get();
            $eligible = $requests->whereNotNull('reviewed_eligible_vnd')->min('reviewed_eligible_vnd') ?? (int) $d->amount;
            $valid = (int) round($voucher->customer_credit_applied) === (int) $d->amount
                && CustomerBalanceLedger::where('payment_voucher_id', $voucher->id)->where('type', 'debit')->whereNull('transaction_id')->count() === 1
                && ! CustomerBalanceLedger::where('payment_voucher_id', $voucher->id)->whereIn('type', ['credit', 'refund', 'wallet_refund', 'compensation'])->whereNotIn('id', RefundRequest::whereNotNull('credited_ledger_id')->select('credited_ledger_id'))->exists();

            $available=$valid ? max(0, min((int) $d->amount - $requests->sum(fn ($r) => $r->amount_vnd + $r->deduction_vnd), $eligible - $requests->sum('amount_vnd'))) : 0;
            if($voucher->financial_version && \App\Services\Finance\FinancialSchema::installed())$available=min($available,app(\App\Services\Finance\FinancialRefundService::class)->sourceCapacity($d,$order->id));
            return ['id' => $d->id, 'payment_voucher_id' => $d->payment_voucher_id, 'amount' => (int) $d->amount, 'available_vnd' => $available];
        });
        $completed = fn ($r) => in_array($r->status, ['executed', 'reconciled'], true);
        $approved = fn ($r) => in_array($r->status, ['approved', 'executed', 'reconciled'], true);
        $credited = fn ($rows) => (int) $rows->filter($completed)->whereNotNull('credited_ledger_id')->sum('amount_vnd');

        $available=(int)$sources->sum('available_vnd')+(int)$appliedRows->sum('available_vnd');
        $position=null;
        if($order->financial_policy_version && \App\Services\Finance\FinancialSchema::installed()){
            $position=app(\App\Services\Finance\FinancialReadService::class)->orderPosition($order);
            $reserved=(int)\App\Models\RefundAllocation::where('status','reserved')->whereHas('paymentAllocation',fn($q)=>$q->where('order_id',$order->id))->sum('amount_vnd');
            $available=($position['trusted']??false)?min($available,max(0,$position['excess_vnd']-$reserved)):0;
        }

        return [
            'product_total_vnd' => $order->exchange_rate_locked_at ? $order->product_total_vnd : null, 'exchange_rate' => $order->exchange_rate_locked_at ? $order->exchange_rate : null, 'exchange_rate_locked_at' => $order->exchange_rate_locked_at,
            'deposit_required_vnd' => $order->deposit_amount_vnd,
            'deposit_confirmed_vnd' => (int) $vouchers->where('voucher_type', 'deposit')->flatMap->transactions->where('status', 'confirmed')->sum('amount'),
            'voucher_due_vnd' => (int) $vouchers->where('status', '!=', 'cancelled')->sum('total_amount'),
            'confirmed_vnd' => (int) $transactions->sum('amount'), 'wallet_applied_vnd' => (int) $applied->sum('amount'),
            'outstanding_vnd' => ($position['trusted']??false) ? $position['remaining_vnd'] : (int) $vouchers->where('status', '!=', 'cancelled')->sum(fn ($v) => $v->remaining_amount),
            'refunded_vnd' => (int) $regular->filter($completed)->sum('amount_vnd'),
            'proposed_refund_vnd' => (int) $regular->sum('amount_vnd'), 'approved_refund_vnd' => (int) $regular->filter($approved)->sum('amount_vnd'),
            'credited_refund_vnd' => $credited($regular), 'reversed_vnd' => (int) $refunds->whereNotNull('reversal_ledger_id')->sum('amount_vnd'),
            'compensation_proposed_vnd' => (int) $comp->sum('amount_vnd'), 'compensation_credited_vnd' => $credited($comp),
            'reserved_vnd' => (int) $regular->whereIn('status', ['proposed', 'reviewed', 'approved'])->sum(fn ($r) => $r->amount_vnd + $r->deduction_vnd),
            'deductions_vnd' => (int) $regular->sum('deduction_vnd'),
            'available_vnd' => $available,
            'wallet_balance_vnd' => app(CustomerLedgerService::class)->balance($case->customer_id),
            'payment_mismatch' => $vouchers->contains(fn ($v) => (int) round($v->paid_amount) !== (int) round($v->transactions->where('status', 'confirmed')->sum('amount'))),
            'formula' => 'Hạn mức từng nguồn = max(0, min(thu gốc − tổng đề xuất hoàn và khấu trừ còn hiệu lực, hạn mức review − tổng đề xuất hoàn)). Cộng các nguồn đủ điều kiện; bồi thường tách riêng. Đây là trần xem xét, chưa phải tiền được duyệt.',
            'sources' => $sources->all(), 'wallet_sources' => $appliedRows->all(),
            'vouchers' => $vouchers->map(fn ($v) => $v->only(['id', 'voucher_code', 'voucher_type', 'status', 'total_amount', 'paid_amount', 'exchange_rate', 'updated_at']) + [
                'remaining_vnd' => $v->remaining_amount,
                'items' => $v->items->map(fn ($i) => $i->only(['id', 'item_type', 'description', 'amount', 'reference_type', 'reference_id']))->all(),
                'transactions' => $v->transactions->map(fn ($t) => $t->only(['id', 'transaction_code', 'amount', 'status', 'payment_method', 'received_at', 'updated_at']))->all(),
                'source' => $this->source('payment_vouchers', $v->id, $v->updated_at, '/payment-vouchers/'.$v->id),
            ])->all(),
        ];
    }

    private function candidates($packages, User $actor): array
    {
        if (! app(PermissionService::class)->allows($actor, 'orders.read')) {
            return [];
        }
        $numbers = $packages->pluck('tracking_number')->filter()->unique();
        if ($numbers->isEmpty()) {
            return [];
        }

        return OrderTracking::whereIn('tracking_number', $numbers)->with('order')->get()->map(fn ($t) => [
            'order_id' => $t->order_id, 'order_code' => $t->order?->order_code, 'tracking_number' => $t->tracking_number,
            'reason' => 'Mã vận đơn trùng chính xác; vẫn cần kiểm nhãn và chứng cứ chủ hàng tại luồng đối khớp kho.',
            'verification' => 'candidate_only', 'url' => '/orders/show/'.$t->order_id,
        ])->all();
    }
}
