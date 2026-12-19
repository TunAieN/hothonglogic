<?php

namespace App\Services\Support;

use App\Models\{Customer, Order, PaymentTransaction, RefundRequest, SupportCase, User};
use App\Services\Auth\PermissionService;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Coordinates existing financial commands; never posts an independent wallet entry. */
final class WalletCancellationWorkflow
{
    public const PREFIX = 'wallet-cancellation:';

    public function applies(SupportCase $case): bool
    {
        return str_starts_with((string) $case->source_key, self::PREFIX);
    }

    public function active(Order $order): bool
    {
        return SupportCase::where('order_id', $order->id)->where('customer_id', $order->customer_id)
            ->where('source_key', 'like', self::PREFIX.'%')
            ->where(function ($query) {
                $query->whereNotIn('status', ['rejected', 'closed', 'resolved'])
                    ->orWhereHas('refunds', fn ($refunds) => $refunds->whereNotNull('credited_ledger_id'));
            })->exists() && $order->status !== 'cancelled';
    }

    public function publicStatus(Order $order): ?array
    {
        $case = SupportCase::where('order_id', $order->id)->where('customer_id', $order->customer_id)
            ->where('source_key', 'like', self::PREFIX.'%')->latest('id')->first();
        if (! $case) return null;
        $refunds = $case->refunds()->whereNotNull('credited_ledger_id')->whereNull('reversal_ledger_id')->get();
        return ['active' => $this->active($order), 'case_code' => $case->code,
            'state' => $order->status === 'cancelled' ? 'completed' : ($case->status === 'rejected' ? 'rejected' : ($refunds->isNotEmpty() ? 'credited' : 'pending')),
            'refunded_vnd' => (int) $refunds->sum('amount_vnd'), 'reference' => $refunds->last()?->payment_reference,
            'executed_at' => $refunds->last()?->executed_at?->toISOString()];
    }

    public function assertPurchaseAllowed(Order $order): void
    {
        abort_if($this->active($order), 409, 'Đơn hàng đang được xử lý yêu cầu hủy. Tạm dừng thao tác mua hàng cho đến khi có kết quả.');
    }

    public function assertSourceAvailable(SupportCase $case, int $transactionId): void
    {
        $held = SupportCase::where('customer_id', $case->customer_id)->where('id', '!=', $case->id)
            ->where('source_key', 'like', self::PREFIX.'%')->whereNotIn('status', ['rejected', 'resolved', 'closed'])
            ->whereHas('actions', fn ($q) => $q->where('action', 'wallet_cancellation_started')
                ->whereJsonContains('data->source_transaction_ids', $transactionId))->exists();
        abort_if($held, 409, 'Nguồn tiền đang được giữ cho yêu cầu hoàn và hủy đơn khác.');
    }

    public function assertReceiptsUnchanged(SupportCase $case): void
    {
        if (! $this->applies($case)) return;
        $started = $case->actions()->where('action', 'wallet_cancellation_started')->firstOrFail()->data;
        $receipts = PaymentTransaction::whereHas('voucher', fn ($q) => $q->where('order_id', $case->order_id)->where('customer_id', $case->customer_id)
            ->where('voucher_type', 'deposit')->whereNull('cancelled_at')->where('status', '!=', 'cancelled'))
            ->where('status', 'confirmed')->orderBy('id')->get();
        $expected = array_map('intval', $started['source_transaction_ids']); sort($expected);
        $current = array_map('intval', $receipts->modelKeys()); sort($current);
        abort_unless($expected === $current && (int) $receipts->sum('amount') === (int) $started['source_received_vnd'],
            409, 'Nguồn thu đã thay đổi sau khi gửi yêu cầu; cần đối chiếu lại trước khi phê duyệt hoặc hoàn tiền.');
    }

    public function approvePendingAdjustments(SupportCase $case, User $actor, string $note): void
    {
        if (! $this->applies($case) || ! app(PermissionService::class)->allows($actor, 'support_cases.refund.approve')) return;
        $this->assertApprovedPlan($case);
        foreach (\App\Models\FinancialAdjustment::where('support_case_id', $case->id)->where('status', 'pending_approval')->orderBy('id')->get() as $document) {
            app(\App\Services\Finance\FinancialAdjustmentService::class)->act($case->fresh(), $document,
                ['action' => 'approve', 'version' => $document->version, 'note' => $note, 'idempotency_key' => (string) Str::uuid()], $actor);
        }
    }

    public function preparePostedRefunds(SupportCase $source, \App\Models\FinancialAdjustment $document, User $actor): void
    {
        if (! $this->applies($source) || ! app(PermissionService::class)->allows($actor, 'support_cases.refund.propose')) return;
        DB::transaction(function () use ($source, $document, $actor) {
            $case = app(SupportCaseService::class)->lockFinancialContext($source);
            $this->assertApprovedPlan($case);
            abort_unless($document->status === 'posted' && (int) $document->support_case_id === (int) $case->id, 422, 'Cần chứng từ giảm đã ghi sổ thuộc hồ sơ.');
            $service = app(CaseRefundService::class);
            $ids = $case->actions()->where('action', 'wallet_cancellation_started')->firstOrFail()->data['source_transaction_ids'];
            foreach (PaymentTransaction::whereIn('id', $ids)->orderBy('id')->get() as $transaction) {
                if ($case->refunds()->where('payment_transaction_id', $transaction->id)->where('status', '!=', 'rejected')->exists()) continue;
                $budget = $service->budget($transaction, $case->order_id);
                if ($budget['available_vnd'] <= 0) continue;
                $refund = $service->propose($case, ['payment_transaction_id' => $transaction->id, 'source_type' => $budget['source_type'],
                    'source_ledger_id' => $budget['source_ledger_id'], 'financial_adjustment_id' => $document->id, 'settlement_method' => 'wallet',
                    'amount_vnd' => $budget['available_vnd'], 'deduction_vnd' => 0, 'reason' => $case->description,
                    'idempotency_key' => (string) Str::uuid()], $actor);
                if (app(CaseProcedureService::class)->canAct($actor, 'accounting', 'refund.review')) {
                    $service->advance($case, $refund->id, ['action' => 'review', 'note' => $case->description,
                        'reviewed_eligible_vnd' => $refund->amount_vnd, 'basis_attachment_id' => $document->evidence_attachment_id,
                        'idempotency_key' => (string) Str::uuid()], $actor);
                }
            }
        }, 3);
    }

    public function assertApprovedPlan(SupportCase $case): void
    {
        if (! $this->applies($case)) return;
        $this->assertReceiptsUnchanged($case);
        $resolution = $case->resolution()->first();
        abort_unless($resolution && $resolution->plan === 'cancel' && $resolution->approved_by && $resolution->approved_at
            && (((int) $resolution->approved_by !== (int) $case->created_by
                && (int) $resolution->approved_by !== (int) $resolution->proposed_by)
                || app(WalletCancellationActorPolicy::class)->recorded($case, 'resolution_approve', 'approve_plan', (int) $resolution->approved_by, 'resolution_id', $resolution->id)),
            422, 'Cần phương án hủy và hoàn tiền được phê duyệt độc lập.');
        app(SupportApproval::class)->assertFinancialExecution($case);
    }

    public function assertIndependent(SupportCase $case, User $actor): void
    {
        if ($this->applies($case)) {
            abort_if((int) $case->created_by === (int) $actor->id && ! app(WalletCancellationActorPolicy::class)->allows($case, $actor), 403, 'Người tạo yêu cầu hoàn và hủy đơn không được tự phê duyệt.');
        }
    }

    /** Called with the order lock, shared with purchase confirmation. */
    private function assertOperationalBasis(Order $order): void
    {
        abort_if($order->service_order_kind === 'consignment', 422, 'Đơn ký gửi không có tiền cọc mua hộ để hoàn theo quy trình này.');
        abort_unless(in_array($order->status, ['awaiting_deposit', 'deposited', 'purchasing', 'awaiting_tracking'], true), 422, 'Trạng thái đơn cần xử lý theo hồ sơ hỗ trợ hiện hành.');
        abort_if(\App\Models\CnPackage::whereHas('packageItems.orderItem', fn ($q) => $q->where('order_id', $order->id))->exists(), 422, 'Sản phẩm đã thuộc kiện kho; cần xử lý hồ sơ logistics trước.');
        abort_if($order->cnPackages()->exists() || $order->orderTrackings()->exists() || $order->shippingTasks()->exists(), 422, 'Đơn đã có kiện, vận đơn hoặc nhiệm vụ xuất giao; cần xử lý ngoại lệ.');
        // A cancelled supplier row alone never proves money was returned by the supplier.
        abort_if($order->taobaoPurchaseOrders()->exists() || DB::table('purchase_execution_items')->where('order_id', $order->id)->exists(),
            422, 'Có lịch sử mua hàng. Cần hồ sơ xác minh giao dịch nhà cung cấp và nguồn tiền đã thu hồi trước khi hoàn.');
    }

    public function begin(Order $source, array $input, User $actor): SupportCase
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        app(PermissionService::class)->authorize($actor, 'support_cases.refund.propose');
        app(PermissionService::class)->authorize($actor, 'orders.read');
        app(PermissionService::class)->authorize($actor, 'support_cases.create');
        abort_unless(Str::isUuid($input['idempotency_key'] ?? ''), 422, 'Mã yêu cầu không hợp lệ.');
        return DB::transaction(function () use ($source, $input, $actor) {
            Customer::lockForUpdate()->findOrFail($source->customer_id);
            $order = Order::lockForUpdate()->findOrFail($source->id);
            $key = self::PREFIX.$input['idempotency_key'];
            if ($existing = SupportCase::where('source_key', $key)->first()) {
                abort_unless((int) $existing->order_id === (int) $order->id && (int) $existing->created_by === (int) $actor->id
                    && $existing->description === $input['reason'], 409, 'Mã yêu cầu đã dùng cho nội dung khác.');
                return $existing;
            }
            $this->assertOperationalBasis($order);
            abort_if($this->active($order), 409, 'Đơn đã có yêu cầu hoàn và hủy đang xử lý.');
            $sources = PaymentTransaction::whereHas('voucher', fn ($q) => $q->where('order_id', $order->id)
                ->where('customer_id', $order->customer_id)->where('voucher_type', 'deposit')->whereNull('cancelled_at')->where('status', '!=', 'cancelled'))
                ->where('status', 'confirmed')->orderBy('id')->lockForUpdate()->get();
            abort_if($sources->isEmpty() || $sources->sum('amount') <= 0, 422, 'Không có nguồn cọc thực thu đã xác nhận.');
            abort_if(RefundRequest::whereIn('payment_transaction_id', $sources->modelKeys())->where('status', '!=', 'rejected')->whereNull('reversal_ledger_id')->exists(), 409, 'Nguồn cọc đã có khoản hoàn hoặc yêu cầu hoàn khác.');
            $case = app(SupportCaseService::class)->create([
                'type' => 'cancel', 'category' => 'order', 'title' => 'Hoàn cọc và hủy đơn '.$order->order_code,
                'description' => $input['reason'], 'order_id' => $order->id, 'priority' => 'normal',
                'source_key' => $key, 'idempotency_key' => $input['idempotency_key'],
            ], $actor, $order->customer_id, null);
            app(SupportCaseService::class)->record($case, 'wallet_cancellation_started', [
                'order_status' => $order->status, 'source_transaction_ids' => $sources->modelKeys(),
                'source_received_vnd' => (int) $sources->sum('amount'),
                'purchase_hold' => true,
            ], $actor->id, null, true);
            return $case;
        }, 3);
    }

    public function reject(SupportCase $source, User $actor, int $version, string $reason): SupportCase
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        abort_unless($this->applies($source), 404);
        $cases = app(SupportCaseService::class);
        $cases->authorize($actor, $source, 'refund.reject');
        return DB::transaction(function () use ($source, $actor, $version, $reason, $cases) {
            $case = $cases->lockFinancialContext($source);
            abort_unless((int) $case->version === $version && mb_strlen(trim($reason)) >= 10, 409, 'Cần đúng phiên bản hồ sơ và lý do từ chối.');
            abort_if($case->refunds()->whereNotNull('credited_ledger_id')->exists(), 422, 'Ví đã ghi có; cần tiếp tục đối soát và hoàn tất hồ sơ.');
            $documents = \App\Models\FinancialAdjustment::where('support_case_id', $case->id)->orderBy('id')->lockForUpdate()->get();
            abort_if($documents->contains('status', 'posted'), 422, 'Đã ghi sổ điều chỉnh nghĩa vụ; cần xử lý chứng từ đảo theo quy trình hiện hành trước khi giải phóng khóa.');
            foreach ($case->refunds()->where('status', '!=', 'rejected')->get() as $refund) {
                app(CaseRefundService::class)->advance($case, $refund->id, ['action' => 'reject', 'note' => $reason, 'idempotency_key' => (string) Str::uuid()], $actor);
            }
            foreach ($documents->whereIn('status', ['draft', 'pending_approval', 'approved']) as $document) {
                app(\App\Services\Finance\FinancialAdjustmentService::class)->act($case->fresh(), $document,
                    ['action' => 'reject', 'version' => $document->version, 'note' => $reason, 'idempotency_key' => (string) Str::uuid()], $actor);
            }
            return $cases->update($case->fresh(), ['version' => $case->fresh()->version, 'status' => 'rejected', 'result' => $reason], $actor);
        }, 3);
    }

    public function prepare(SupportCase $source, User $actor): SupportCase
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        return DB::transaction(function () use ($source, $actor) {
            $cases = app(SupportCaseService::class);
            $case = $cases->lockFinancialContext($source);
            abort_unless($this->applies($case), 404);
            $cases->authorize($actor, $case, 'update');
            if ($case->actions()->where('action', 'wallet_cancellation_prepared')->exists()) return $case;
            $order = Order::findOrFail($case->order_id);
            $this->assertOperationalBasis($order);
            $sources = PaymentTransaction::whereHas('voucher', fn ($q) => $q->where('order_id', $order->id)->where('customer_id', $order->customer_id)->where('voucher_type', 'deposit')->whereNull('cancelled_at')->where('status', '!=', 'cancelled'))
                ->where('status', 'confirmed')->get();
            $snapshot = ['order' => $order->only(['id', 'order_code', 'customer_id', 'status', 'product_total_vnd']),
                'receipts' => $sources->map(fn ($t) => $t->only(['id', 'transaction_code', 'payment_voucher_id', 'amount', 'status', 'received_at']))->all(), 'observed_at' => now()->toISOString()];
            $path = 'support-private/'.$case->id.'/financial-source-'.Str::uuid().'.json';
            abort_unless(\Illuminate\Support\Facades\Storage::disk('local')->put($path, json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)), 500, 'Khong luu duoc chung cu doi chieu nguon tien.');
            $proof = $case->attachments()->create(['path' => $path, 'name' => 'Đối chiếu nguồn cọc thực thu.json', 'mime' => 'application/json', 'size' => strlen(json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)), 'internal' => true]);
            $cases->record($case, 'evidence_added', ['category' => 'payment', 'attachment_ids' => [$proof->id]], $actor->id, null, true);
            app(CaseHandlingService::class)->resolution($case, ['action' => 'propose', 'version' => 0,
                'root_cause' => 'customer_request', 'responsible_party' => 'customer', 'plan' => 'cancel',
                'handling_direction' => 'cancel_refund', 'findings' => $case->description,
                'compensation_limit_vnd' => 0, 'evidence_attachment_id' => $proof->id,
                'idempotency_key' => (string) Str::uuid()], $actor);
            if ($order->financial_policy_version) {
                $goods = $order->items()->orderBy('id')->get()->map(fn ($item) => ['order_item_id' => $item->id, 'amount_vnd' => (int) $item->subtotal_vnd, 'affected_quantity' => (int) $item->quantity])->all();
                $service = app(\App\Services\Finance\FinancialAdjustmentService::class);
                $document = $service->propose($case->fresh(), ['order_id' => $order->id, 'policy_reason' => 'before_purchase_cancel',
                    'goods' => $goods, 'reason' => $case->description, 'evidence_attachment_id' => $proof->id,
                    'idempotency_key' => (string) Str::uuid()], $actor);
                $service->act($case->fresh(), $document, ['action' => 'submit', 'version' => $document->version,
                    'note' => $case->description, 'idempotency_key' => (string) Str::uuid()], $actor);
            }
            $case = $case->fresh();
            if ($case->status === 'open') $case = $cases->update($case, ['version' => $case->version, 'status' => 'verifying'], $actor);
            if ($case->status === 'verifying') $case = $cases->update($case, ['version' => $case->version, 'status' => 'pending_approval'], $actor);
            $cases->record($case, 'wallet_cancellation_prepared', ['basis_attachment_id' => $proof->id], $actor->id, null, true);
            return $case->fresh();
        }, 3);
    }

    public function advanceRefund(SupportCase $source, int $refundId, array $input, User $actor): array
    {
        abort_unless($this->applies($source), 404);
        $cases = app(SupportCaseService::class);
        $cases->authorize($actor, $source, 'refund.read');
        $result = DB::transaction(function () use ($source, $refundId, $input, $actor, $cases) {
            $case = $cases->lockFinancialContext($source);
            $requestHash = hash('sha256', json_encode([$refundId, $input], JSON_THROW_ON_ERROR));
            $prior = $case->actions()->where('action', 'wallet_cancellation_command')
                ->where('data->idempotency_key', $input['idempotency_key'])->first();
            if ($prior) {
                abort_unless((int) $prior->user_id === (int) $actor->id && hash_equals($prior->data['request_hash'], $requestHash), 409, 'Mã thao tác đã dùng cho nội dung khác.');
                return $prior->data['result'];
            }
            abort_unless((int) $case->version === (int) $input['version'], 409, 'Hồ sơ đã thay đổi. Vui lòng tải lại.');
            $refund = $case->refunds()->findOrFail($refundId);
            abort_unless($refund->settlement_method === 'wallet', 422, 'Quy trình này chỉ hoàn vào ví khách hàng.');
            if ($input['action'] === 'execute') app(SupportApproval::class)->assertFinancialExecution($case);
            $refund = app(CaseRefundService::class)->advance($case, $refundId, $input, $actor);
            app(SupportApproval::class)->sync($case->fresh(), $actor);
            $case->increment('version');
            $result = ['refund_id' => $refund->id, 'status' => $refund->status, 'version' => $case->version];
            $cases->record($case, 'wallet_cancellation_command', ['idempotency_key' => $input['idempotency_key'], 'request_hash' => $requestHash, 'result' => $result], $actor->id, null, true);
            return $result;
        }, 3);
        if ($result['status'] === 'reconciled') {
            try {
                $result['cancellation'] = $this->finish($source->fresh(), $actor, $source->fresh()->version);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                // Reconciliation and credit are already committed. A later retry may
                // finalize cancellation, but must never repeat the wallet posting.
                $cases->record($source->fresh(), 'wallet_cancellation_needs_finalization', ['reason' => $error->getMessage()], $actor->id, null, true);
                $result['cancellation'] = ['completed' => false, 'requires_final_approver' => true];
            }
        }
        return $result;
    }

    public function finish(SupportCase $source, User $actor, int $version): array
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        app(SupportCaseService::class)->authorize($actor, $source, 'refund.read');
        abort_unless($this->applies($source), 404);
        return DB::transaction(function () use ($source, $actor, $version) {
            $case = app(SupportCaseService::class)->lockFinancialContext($source);
            $order = Order::findOrFail($case->order_id);
            if ($order->status === 'cancelled' && $case->status === 'resolved') {
                return ['completed' => true, 'case_id' => $case->id];
            }
            abort_unless((int) $case->version === $version, 409, 'Hồ sơ đã thay đổi. Vui lòng tải lại.');
            $this->assertApprovedPlan($case);
            $this->assertOperationalBasis($order);
            abort_if($case->refunds()->whereNotIn('status', ['reconciled', 'rejected'])->exists()
                || ! $case->refunds()->where('status', 'reconciled')->where('settlement_method', 'wallet')->exists(),
                422, 'Cần hoàn vào ví và đối soát đầy đủ trước khi hủy đơn.');
            foreach ($case->refunds()->where('status', 'reconciled')->get() as $refund) {
                abort_unless($refund->settlement_method === 'wallet', 422, 'Cần đối soát đúng giao dịch ví.');
                app(CaseRefundService::class)->verifyCredit($case, $refund);
            }
            // The real actor must hold the existing cancellation permission. Otherwise
            // leave the credited refund intact for an authorized person to finalize.
            if (! app(PermissionService::class)->allows($actor, 'support_cases.approve')) {
                return ['completed' => false, 'requires_final_approver' => true, 'case_id' => $case->id];
            }
            $this->assertIndependent($case, $actor);
            if ((int) $case->created_by === (int) $actor->id) {
                $audit = app(WalletCancellationActorPolicy::class)->metadata($case, $actor, 'finish_cancel', 'Hoàn tiền và đối soát đầy đủ.');
                app(SupportCaseService::class)->record($case, 'wallet_cancellation_demo_finish', $audit, $actor->id, null, true);
            }
            app(SupportCaseService::class)->cancelOrder($case, $actor, $version, 'Hoàn tiền vào ví đã đối soát; hoàn tất hủy theo phương án được duyệt.');
            return ['completed' => true, 'case_id' => $case->id];
        }, 3);
    }
}
