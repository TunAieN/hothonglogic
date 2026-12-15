<?php

namespace App\Services\Finance;

use App\Models\{CustomerBalanceLedger, FinancialAdjustmentApplication, FinancialAdjustmentItem, PaymentAllocation, PaymentTransaction, PaymentVoucher, RefundAllocation};
use App\Services\Payments\CustomerLedgerService;
use Illuminate\Support\Facades\DB;

final class PaymentAllocationService
{
    public function initialize(PaymentVoucher $voucher): bool
    {
        $this->inTransaction();
        if ($voucher->financial_version) {
            return true;
        }
        $snapshot=app(FinancialSnapshotFactory::class)->build($voucher);
        if ($snapshot === null) {
            return false;
        }
        abort_if($voucher->transactions()->exists(), 409, 'Phiếu lịch sử cần đối soát riêng, không tự tái dựng phân bổ.');
        $orderIds=array_keys($snapshot['orders']);
        if (! $voucher->isDeposit()) {
            $other=PaymentVoucher::where('customer_id', $voucher->customer_id)->where('id', '!=', $voucher->id)
                ->whereNotIn('voucher_type', ['deposit', 'shipping_deposit'])->whereNotNull('financial_version')->whereNull('cancelled_at')
                ->where(fn($q)=>$q->whereIn('order_id',$orderIds)->orWhereHas('packages', fn ($p) => $p->whereIn('order_id', $orderIds)))->exists();
            abort_if($other && ! isset($snapshot['partial_scope']), 409, 'Đơn đã có phiếu tài chính đang hoạt động; không ghi nhận tiền hàng hoặc điều chỉnh hai lần.');
            $sources=PaymentVoucher::whereIn('order_id', $orderIds)->whereIn('voucher_type', ['deposit', 'shipping_deposit'])->whereNull('cancelled_at')
                ->where('paid_amount', '>', 0)->orderBy('id')->lockForUpdate()->get();
            if ($snapshot['original_deposit_applied_vnd'] > 0 && $sources->contains(fn ($source) => ! $source->financial_version)) {
                // A newly issued legacy voucher can retain compatibility. An
                // enrolled purchase cannot pretend an unproven deposit is allocated.
                $required=collect($snapshot['orders'])->contains(fn ($o) => (bool) $o['policy_version']);
                abort_if($required, 409, 'Tiền cọc lịch sử chưa đủ căn cứ phân bổ. Cần đối soát nguồn trước khi phát hành.');
                return false;
            }
        }
        $voucher->forceFill(['financial_version' => 1, 'financial_snapshot' => $snapshot])->save();
        $this->attachAdjustments($voucher);
        if (! $voucher->isDeposit()) {
            $this->transferDeposits($voucher);
            $credit=(int) $snapshot['original_credit_applied_vnd'];
            if ($credit > 0) {
                $debits=CustomerBalanceLedger::where('payment_voucher_id', $voucher->id)->where('type', 'debit')->whereNull('transaction_id')->get();
                abort_unless($debits->count() === 1 && $this->vnd($debits->first()->amount) === $credit, 409, 'Không khớp chứng từ áp dụng số dư gốc.');
                $this->distribute($voucher, $credit, null, $debits->first()->id, 'wallet_credit', 'wallet_credit', 'credit:'.$debits->first()->id);
            }
        }
        $this->refresh($voucher);

        return true;
    }

    /** Return only the new receipt's unallocated overpayment, never an old excess. */
    public function receipt(PaymentVoucher $voucher, PaymentTransaction $transaction): ?int
    {
        if (! $voucher->financial_version) {
            return null;
        }
        $this->inTransaction();
        abort_unless((int) $transaction->payment_voucher_id === (int) $voucher->id && $transaction->status === 'confirmed', 422, 'Sai nguồn giao dịch phân bổ.');
        $amount=$this->vnd($transaction->getRawOriginal('amount'));
        $existing=PaymentAllocation::where('payment_transaction_id', $transaction->id)->where('allocation_type', 'receipt')->get();
        if ($existing->isNotEmpty()) {
            return $amount-(int) $existing->sum('amount_vnd');
        }
        $position=$this->position($voucher);
        $usable=min($amount, $position['remaining_vnd']);
        $role=$voucher->isDeposit() ? 'deposit' : 'receipt';
        $this->distribute($voucher, $usable, $transaction->id, null, $role, 'receipt', 'receipt:'.$transaction->id);
        $this->refresh($voucher);

        return $amount-$usable;
    }

    public function attachAdjustments(PaymentVoucher $voucher): void
    {
        if (! $voucher->financial_version || $voucher->voucher_type === 'deposit') {
            return;
        }
        $this->inTransaction();
        $items=$this->adjustmentItems($voucher);
        $existing=FinancialAdjustmentApplication::whereIn('adjustment_item_id', $items->modelKeys())->get()->keyBy('adjustment_item_id');
        foreach ($items as $item) {
            if ($existing->has($item->id)) {
                $link=$existing[$item->id];
                if ((int) $link->payment_voucher_id !== (int) $voucher->id) {
                    $old=PaymentVoucher::findOrFail($link->payment_voucher_id);
                    $net=$items->where('order_id', $item->order_id)->sum(fn ($r) => ($r->adjustment->adjustment_type === 'credit' ? 1 : -1)*$r->amount_vnd);
                    abort_unless($old->status === 'cancelled' && $net === 0, 409, 'Điều chỉnh đã áp dụng vào phiếu khác. Cần đảo và đối soát trước khi hủy/lập lại.');
                }
                continue;
            }
            FinancialAdjustmentApplication::create(['adjustment_item_id' => $item->id, 'payment_voucher_id' => $voucher->id,
                'application_key' => 'adjustment-item:'.$item->id, 'created_at' => now()]);
        }
    }

    public function components(PaymentVoucher $voucher): array
    {
        $snapshot=$this->snapshot($voucher);$components=$snapshot['components'];
        foreach ($this->adjustmentItems($voucher) as $item) {
            $key=$item->calculation_snapshot['component_key'] ?? ($item->component_type === 'order_amount'
                ? FinancialSnapshotFactory::goodsKey($item->order_id, $item->order_item_id)
                : FinancialSnapshotFactory::feeKey($item->order_id, $item->service_charge_id));
            abort_unless(isset($components[$key]), 409, 'Điều chỉnh không khớp cấu phần gốc của phiếu.');
            $components[$key]['amount_vnd']-=($item->adjustment->adjustment_type === 'credit' ? 1 : -1)*$item->amount_vnd;
            abort_if($components[$key]['amount_vnd'] < 0, 409, 'Điều chỉnh vượt cấu phần gốc.');
        }

        return $components;
    }

    public function position(PaymentVoucher $voucher): array
    {
        return $this->computePosition($voucher, $this->components($voucher));
    }

    public function previewCredit(PaymentVoucher $voucher, array $items): array
    {
        $components=$this->components($voucher);
        foreach ($items as $item) {
            $source = $item['calculation_snapshot']['source_voucher_id'] ?? null;
            if ($source !== null && (int) $source !== (int) $voucher->id) continue;
            $key=$item['calculation_snapshot']['component_key'] ?? ($item['component_type'] === 'order_amount'
                ? FinancialSnapshotFactory::goodsKey($item['order_id'], $item['order_item_id'])
                : FinancialSnapshotFactory::feeKey($item['order_id'], $item['service_charge_id']));
            abort_unless(isset($components[$key]), 409, 'Không khớp cấu phần cần điều chỉnh.');
            $components[$key]['amount_vnd']-=$item['amount_vnd'];
            abort_if($components[$key]['amount_vnd'] < 0, 409, 'Vượt cấu phần còn được điều chỉnh.');
        }
        return $this->computePosition($voucher, $components);
    }

    private function computePosition(PaymentVoucher $voucher, array $components): array
    {
        $snapshot=$this->snapshot($voucher);
        $rows=PaymentAllocation::where('payment_voucher_id', $voucher->id)->orderBy('id')->get();
        $orders=[];$settledByComponent=[];$refunded=0;$componentTotals=[];$depositApplied=0;$walletApplied=0;
        foreach ($components as $key => $component) {
            $oid=(string) $component['order_id'];
            $orders[$oid] ??= ['order_id' => $component['order_id'], 'obligation_vnd' => 0, 'settled_vnd' => 0, 'prepaid_vnd' => 0, 'transferred_vnd' => 0];
            $orders[$oid]['obligation_vnd']+=$component['amount_vnd'];
            $componentTotals[$component['component_type']]=($componentTotals[$component['component_type']]??0)+$component['amount_vnd'];
            $settledByComponent[$key]=0;
        }
        foreach ($rows as $row) {
            $oid=(string) $row->order_id;
            abort_unless(isset($orders[$oid], $settledByComponent[$row->component_key]), 409, 'Phân bổ không khớp snapshot phiếu.');
            $orders[$oid]['settled_vnd']+=$row->amount_vnd;
            $settledByComponent[$row->component_key]+=$row->amount_vnd;
            if ($voucher->isDeposit() && in_array($row->allocation_type, ['deposit_transfer_release', 'cancel_restore'], true)) {
                $orders[$oid]['transferred_vnd']-=$row->amount_vnd;
            }
            if (in_array($row->allocation_snapshot['source_role'], ['deposit', 'wallet_credit'], true)) {
                $orders[$oid]['prepaid_vnd']+=$row->amount_vnd;
                if($row->allocation_snapshot['source_role']==='deposit')$depositApplied+=$row->amount_vnd;
                else $walletApplied+=$row->amount_vnd;
            }
            if (in_array($row->allocation_type, ['refund_release', 'refund_reversal'], true)) {
                $refunded-=$row->amount_vnd;
            }
        }
        $remaining=0;$excess=0;$payable=0;$applied=0;
        foreach ($orders as &$order) {
            $gross=$order['obligation_vnd'];
            $transferred=$order['transferred_vnd'];
            $target=$voucher->isDeposit() ? max(0, min($snapshot['original_payable_vnd'], $gross)-$transferred) : $gross;
            abort_if($order['settled_vnd'] < 0 || $order['prepaid_vnd'] < 0, 409, 'Tất toán nguồn bị âm, cần đối soát.');
            $order['remaining_vnd']=max(0, $target-$order['settled_vnd']);
            // Deposits are an advance, not a charge for the unpurchased balance.
            $order['excess_vnd']=max(0, $order['settled_vnd']-max(0, $gross-$transferred));
            $order['net_payable_vnd']=$voucher->isDeposit() ? $target : max(0, $gross-$order['prepaid_vnd']);
            $order['net_paid_vnd']=min($order['net_payable_vnd'], max(0, $order['settled_vnd']-($voucher->isDeposit() ? 0 : $order['prepaid_vnd'])));
            $remaining+=$order['remaining_vnd'];$excess+=$order['excess_vnd'];$payable+=$order['net_payable_vnd'];$applied+=$order['net_paid_vnd'];
        }
        unset($order);

        return ['version' => 1, 'original_gross_vnd' => $snapshot['original_gross_vnd'], 'original_payable_vnd' => $snapshot['original_payable_vnd'],
            'net_obligation_vnd' => array_sum(array_column($orders, 'obligation_vnd')),
            'adjustments_vnd' => $snapshot['original_gross_vnd']-array_sum(array_column($orders, 'obligation_vnd')),
            'net_payable_vnd' => $payable, 'net_paid_vnd' => $applied, 'remaining_vnd' => $remaining, 'excess_vnd' => $excess,
            'settled_vnd' => array_sum(array_column($orders, 'settled_vnd')), 'prepaid_vnd' => array_sum(array_column($orders, 'prepaid_vnd')),
            'refunded_vnd' => $refunded, 'transferred_vnd' => array_sum(array_column($orders, 'transferred_vnd')), 'orders' => $orders, 'component_settled_vnd' => $settledByComponent,
            'component_obligation_vnd'=>$componentTotals,'deposit_applied_vnd'=>$depositApplied,'wallet_credit_applied_vnd'=>$walletApplied];
    }

    public function refresh(PaymentVoucher $voucher): array
    {
        $this->inTransaction();$position=$this->position($voucher);
        $voucher->forceFill(['financial_position' => $position])->save();
        if(! $voucher->isDeposit()){
            \App\Models\VnPackage::where('payment_voucher_id',$voucher->id)->update(['payment_status'=>$position['remaining_vnd']===0?'paid':'unpaid']);
            $packages=\App\Models\VnPackage::where('payment_voucher_id',$voucher->id)->whereDoesntHave('exportItem');
            if($position['remaining_vnd']===0)$packages->where('delivery_status','waiting_payment')->update(['delivery_status'=>'ready_for_delivery']);
            else $packages->where('delivery_status','ready_for_delivery')->update(['delivery_status'=>'waiting_payment']);
        }

        return $position;
    }

    /** Move freed paid value only within the same order, retaining every source. */
    public function rebalance(PaymentVoucher $voucher, string $event): void
    {
        $this->inTransaction();$components=$this->components($voucher);$position=$this->position($voucher);
        $available=$this->availableRows($voucher);$deficits=[];$surplus=[];
        foreach ($components as $key => $component) {
            $paid=$position['component_settled_vnd'][$key];$oid=(string) $component['order_id'];
            if ($paid < $component['amount_vnd']) $deficits[$oid][$key]=$component['amount_vnd']-$paid;
            if ($paid > $component['amount_vnd']) $surplus[$key]=$paid-$component['amount_vnd'];
        }
        foreach ($available as $entry) {
            $row=$entry['allocation'];$oid=(string) $row->order_id;
            $movable=min($entry['available_vnd'], $surplus[$row->component_key] ?? 0, array_sum($deficits[$oid] ?? []));
            if ($movable <= 0) continue;
            $shares=app(FinancialMath::class)->allocate($movable, $deficits[$oid]);
            $role=$row->allocation_snapshot['source_role'];
            $this->append($voucher, $components[$row->component_key], -$movable, $row->payment_transaction_id, $row->source_ledger_id,
                $role, 'rebalance_release', 'rebalance:'.$event.':out:'.$row->id, $row->id);
            foreach ($shares as $key => $amount) {
                if ($amount <= 0) continue;
                $this->append($voucher, $components[$key], $amount, $row->payment_transaction_id, $row->source_ledger_id,
                    $role, 'rebalance_apply', 'rebalance:'.$event.':in:'.$row->id.':'.$key, null, ['parent_allocation_id' => $row->id, 'event' => $event]);
                $deficits[$oid][$key]-=$amount;
            }
            $surplus[$row->component_key]-=$movable;
        }
    }

    public function releaseOnCancel(PaymentVoucher $voucher): void
    {
        if (! $voucher->financial_version) return;
        $this->inTransaction();$snapshot=$this->snapshot($voucher);$components=$this->components($voucher);
        $items=$this->adjustmentItems($voucher);
        abort_if($items->sum(fn ($item) => ($item->adjustment->adjustment_type === 'credit' ? 1 : -1)*$item->amount_vnd) !== 0,
            409, 'Phiếu có điều chỉnh đã ghi sổ. Cần đảo/đối soát chứng từ trước khi hủy và lập lại.');
        abort_if(FinancialAdjustmentItem::whereIn('order_id', array_keys($snapshot['orders']))->whereHas('adjustment',
            fn ($q) => $q->whereIn('status', ['draft', 'pending_approval', 'approved']))->exists(), 409, 'Đơn còn chứng từ điều chỉnh đang xử lý.');
        $entries=$this->availableRows($voucher);
        $walletRestore=array_sum(array_map(fn ($entry) => $entry['allocation']->allocation_snapshot['source_role'] === 'wallet_credit' ? $entry['available_vnd'] : 0, $entries));
        $restoreLedger=$walletRestore > 0 ? app(CustomerLedgerService::class)->credit((int) $voucher->customer_id, $walletRestore, 'credit',
            'Hoàn số dư chưa sử dụng khi hủy phiếu '.$voucher->voucher_code.' · FIN-CANCEL-'.$voucher->id, $voucher->id) : null;
        foreach ($entries as $entry) {
            $row=$entry['allocation'];$amount=$entry['available_vnd'];$role=$row->allocation_snapshot['source_role'];
            abort_unless(in_array($role, ['deposit', 'wallet_credit'], true), 409, 'Có khoản thu mới cần hoàn/đối soát trước khi hủy.');
            $this->append($voucher, $components[$row->component_key], -$amount, $row->payment_transaction_id, $row->source_ledger_id,
                $role, 'cancel_release', 'cancel:'.$voucher->id.':'.$row->id, $row->id,
                $role === 'wallet_credit' ? ['settlement_ledger_id' => $restoreLedger?->id] : []);
            if ($role === 'deposit') {
                $parent=PaymentAllocation::findOrFail($row->allocation_snapshot['parent_allocation_id'] ?? 0);
                $source=PaymentVoucher::lockForUpdate()->findOrFail($parent->payment_voucher_id);
                abort_unless($source->isDeposit() && (int) $source->customer_id === (int) $voucher->customer_id, 409, 'Không khớp nguồn cọc cần trả về.');
                $sourceComponents=$this->components($source);
                $this->append($source, $sourceComponents[$row->component_key], $amount, $row->payment_transaction_id, $row->source_ledger_id,
                    'deposit', 'cancel_restore', 'cancel-restore:'.$voucher->id.':'.$row->id, null, ['parent_allocation_id' => $row->id]);
                $this->refresh($source);
            }
        }
    }

    /** Positive, unspent allocations; reservations reduce capacity, not paid money. */
    public function availableRows(PaymentVoucher $voucher): array
    {
        $all=PaymentAllocation::where('payment_voucher_id', $voucher->id)->orderBy('id')->get();
        $used=$all->where('amount_vnd', '<', 0)->groupBy('reversal_of_id')->map(fn ($rows) => -(int) $rows->sum('amount_vnd'));
        $reserved=RefundAllocation::whereIn('payment_allocation_id', $all->modelKeys())->where('status', 'reserved')->get()->groupBy('payment_allocation_id')->map(fn ($rows) => (int) $rows->sum('amount_vnd'));
        $result=[];
        foreach ($all->where('amount_vnd', '>', 0) as $row) {
            $available=$row->amount_vnd-($used[$row->id] ?? 0)-($reserved[$row->id] ?? 0);
            abort_if($available < 0, 409, 'Nguồn phân bổ đã bị sử dụng vượt mức.');
            if ($available > 0) {
                $result[]=['allocation' => $row, 'available_vnd' => $available];
            }
        }

        return $result;
    }

    private function distribute(PaymentVoucher $voucher, int $amount, ?int $transactionId, ?int $ledgerId, string $role, string $type, string $prefix): void
    {
        if ($amount === 0) return;
        $components=$this->components($voucher);$position=$this->position($voucher);$weights=[];
        foreach ($components as $key => $component) {
            if ($voucher->voucher_type === 'deposit' && $component['component_type'] !== 'order_amount') continue;
            $weights[$key]=max(0, $component['amount_vnd']-($position['component_settled_vnd'][$key] ?? 0));
        }
        foreach (app(FinancialMath::class)->allocate($amount, $weights) as $key => $share) {
            if ($share <= 0) continue;
            $this->append($voucher, $components[$key], $share, $transactionId, $ledgerId, $role, $type, $prefix.':'.$key);
        }
    }

    private function transferDeposits(PaymentVoucher $voucher): void
    {
        $snapshot=$this->snapshot($voucher);$components=$this->components($voucher);$transferred=0;
        $expectedCredit = (int) ($snapshot['shipping_deposit_credit_vnd'] ?? 0);
        if ((int) $snapshot['original_deposit_applied_vnd'] === 0 && $expectedCredit === 0) return;
        $byComponent = [];
        $credited = 0;
        $consignmentSource = false;
        $sourceIds=app(\App\Services\Orders\ConsignmentSettlement::class)->sourceVouchers(array_keys($snapshot['orders']))->modelKeys();
        $sources=PaymentVoucher::whereIn('id', $sourceIds)->orderBy('id')->lockForUpdate()->get();
        foreach ($sources as $source) {
            abort_if(RefundAllocation::where('status', 'reserved')->whereHas('paymentAllocation', fn ($q) => $q->where('payment_voucher_id', $source->id))->exists(), 409, 'Cọc đang giữ để hoàn, cần xử lý trước khi lập phiếu.');
            if ($source->voucher_type === 'shipping_deposit') {
                $consignmentSource = true;
                $sourceComponents = $this->components($source);
            }
            foreach ($this->availableRows($source) as $entry) {
                $row=$entry['allocation'];$amount=$entry['available_vnd'];
                if ($source->voucher_type === 'shipping_deposit') {
                    $key = $row->component_key;
                    abort_unless(isset($components[$key]), 409, 'Nguồn cọc không khớp kiện và cước quyết toán.');
                    $amount = min($amount, max(0, $components[$key]['amount_vnd'] - ($byComponent[$key] ?? 0)));
                    $byComponent[$key] = ($byComponent[$key] ?? 0) + $amount;
                    $surplus = $entry['available_vnd'] - $amount;
                    if ($surplus > 0) {
                        abort_if($credited + $surplus > $expectedCredit, 409, 'Khoản cọc dư khác dự toán; vui lòng tính lại phiếu.');
                        $credit = app(CustomerLedgerService::class)->credit((int) $source->customer_id, $surplus, 'credit',
                            'Ghi có cọc vận chuyển dư theo phiếu '.$voucher->voucher_code, $voucher->id, $row->payment_transaction_id, $voucher->created_by);
                        $this->append($source, $sourceComponents[$key], -$surplus, $row->payment_transaction_id, $row->source_ledger_id,
                            'deposit', 'deposit_transfer_release', 'credit-out:'.$voucher->id.':'.$row->id, $row->id,
                            ['settlement_ledger_id' => $credit->id, 'settlement_voucher_id' => $voucher->id]);
                        $credited += $surplus;
                    }
                    if ($amount === 0) continue;
                } elseif (isset($snapshot['partial_scope'])) {
                    if (! isset($components[$row->component_key])) continue;
                    $amount = min($amount, max(0, $components[$row->component_key]['amount_vnd'] - ($byComponent[$row->component_key] ?? 0)));
                    if ($amount === 0) continue;
                    $byComponent[$row->component_key] = ($byComponent[$row->component_key] ?? 0) + $amount;
                }
                abort_unless(isset($components[$row->component_key]), 409, 'Nguồn cọc không khớp cấu phần phiếu cuối.');
                $sourceComponent = $source->voucher_type === 'shipping_deposit' ? $sourceComponents[$row->component_key] : $components[$row->component_key];
                $this->append($source, $sourceComponent, -$amount, $row->payment_transaction_id, $row->source_ledger_id,
                    $row->allocation_snapshot['source_role'], 'deposit_transfer_release', 'transfer-out:'.$voucher->id.':'.$row->id, $row->id);
                $this->append($voucher, $components[$row->component_key], $amount, $row->payment_transaction_id, $row->source_ledger_id,
                    'deposit', 'deposit_applied', 'transfer-in:'.$voucher->id.':'.$row->id, null, ['parent_allocation_id' => $row->id]);
                $transferred+=$amount;
            }
            $this->refresh($source);
        }
        abort_if($credited !== $expectedCredit || ($consignmentSource && $transferred !== $snapshot['original_deposit_applied_vnd']),
            409, 'Tiền cọc áp dụng hoặc ghi có đã thay đổi. Vui lòng đối soát và tính lại phiếu.');
        abort_if($transferred < $snapshot['original_deposit_applied_vnd'], 409, 'Tiền cọc còn áp dụng đã thay đổi. Vui lòng đối soát và tính lại phiếu.');
    }

    public function append(PaymentVoucher $voucher, array $component, int $amount, ?int $transactionId, ?int $ledgerId, string $role, string $type, string $key, ?int $reversalOf = null, array $extra = []): PaymentAllocation
    {
        $this->inTransaction();
        abort_unless($amount !== 0 && ($transactionId || $ledgerId) && isset($this->snapshot($voucher)['orders'][(string) $component['order_id']]), 422, 'Thiếu nguồn hoặc cấu phần phân bổ hợp lệ.');
        if ($transactionId) {
            $transaction=PaymentTransaction::with('voucher')->findOrFail($transactionId);
            abort_unless($transaction->status === 'confirmed' && (int) $transaction->voucher->customer_id === (int) $voucher->customer_id, 422, 'Nguồn thu không thuộc khách hàng hoặc chưa xác nhận.');
            if ((int) $transaction->payment_voucher_id !== (int) $voucher->id && $amount > 0) {
                $parent=PaymentAllocation::findOrFail($extra['parent_allocation_id'] ?? 0);
                abort_unless((int) $parent->payment_transaction_id === $transactionId && (int) $parent->order_id === (int) $component['order_id'], 422, 'Không có nguồn chuyển phân bổ thuộc đúng đơn.');
            }
        }
        if ($ledgerId) {
            $ledger=CustomerBalanceLedger::findOrFail($ledgerId);
            abort_unless((int) $ledger->customer_id === (int) $voucher->customer_id && $ledger->type === 'debit'
                && ($transactionId ? (int) $ledger->transaction_id === $transactionId : ! $ledger->transaction_id), 422, 'Nguồn sổ cái không hợp lệ hoặc đang đếm trùng nguồn thu.');
            if(!$transactionId && (int)$ledger->payment_voucher_id !== (int)$voucher->id && $amount>0){
                $parent=PaymentAllocation::findOrFail($extra['parent_allocation_id'] ?? 0);
                abort_unless((int)$parent->source_ledger_id===$ledgerId && (int)$parent->order_id===(int)$component['order_id'],422,'Không có nguồn chuyển số dư thuộc đúng đơn.');
            }
        }
        if ($amount < 0) {
            $parent=PaymentAllocation::findOrFail($reversalOf ?? 0);
            abort_unless($parent->amount_vnd > 0 && (int) $parent->payment_voucher_id === (int) $voucher->id
                && $parent->component_key === $component['key'] && (int) $parent->order_id === (int) $component['order_id']
                && $parent->payment_transaction_id === $transactionId && $parent->source_ledger_id === $ledgerId, 422, 'Giải phóng phải liên kết đúng phân bổ và nguồn gốc.');
            $released=-(int) PaymentAllocation::where('reversal_of_id', $parent->id)->where('amount_vnd', '<', 0)->sum('amount_vnd');
            abort_if(-$amount > $parent->amount_vnd-$released, 409, 'Giải phóng vượt khoản phân bổ gốc.');
        }
        return PaymentAllocation::create(['payment_transaction_id' => $transactionId, 'source_ledger_id' => $ledgerId, 'payment_voucher_id' => $voucher->id,
            'payment_voucher_item_id' => $component['payment_voucher_item_id'], 'order_id' => $component['order_id'], 'order_item_id' => $component['order_item_id'],
            'service_charge_id' => $component['service_charge_id'], 'component_type' => $component['component_type'], 'component_key' => $component['key'],
            'amount_vnd' => $amount, 'allocation_type' => $type, 'allocation_key' => $key, 'reversal_of_id' => $reversalOf, 'created_at' => now(),
            'allocation_snapshot' => ['source_role' => $role, 'snapshot_hash' => $this->snapshot($voucher)['snapshot_hash'], ...$extra]]);
    }

    private function adjustmentItems(PaymentVoucher $voucher)
    {
        return FinancialAdjustmentItem::with('adjustment')->whereIn('order_id', array_keys($this->snapshot($voucher)['orders']))
            ->whereHas('adjustment', fn ($q) => $q->where('status', 'posted'))->orderBy('id')->get()
            ->filter(fn ($item) => ! isset($item->calculation_snapshot['source_voucher_id']) || (int) $item->calculation_snapshot['source_voucher_id'] === (int) $voucher->id);
    }

    private function snapshot(PaymentVoucher $voucher): array
    {
        $snapshot=$voucher->financial_snapshot;
        abort_unless($snapshot && $voucher->financial_version && (int) $snapshot['customer_id'] === (int) $voucher->customer_id, 409, 'Thiếu snapshot phân bổ tin cậy.');
        $hash=$snapshot['snapshot_hash'];$payload=$snapshot;unset($payload['snapshot_hash']);
        abort_unless(hash_equals($hash, FinancialCommandService::hash($payload)), 409, 'Snapshot phân bổ không còn nguyên vẹn.');

        return $snapshot;
    }

    private function vnd(mixed $value): int
    {
        try { return app(CustomerLedgerService::class)->vnd($value); }
        catch (\LogicException|\OverflowException) { abort(422, 'Số tiền phân bổ phải là số nguyên VND trong giới hạn an toàn.'); }
    }

    private function inTransaction(): void
    {
        abort_unless(DB::transactionLevel() > 0, 409, 'Phân bổ tài chính cần transaction và khóa customer/order.');
    }
}
