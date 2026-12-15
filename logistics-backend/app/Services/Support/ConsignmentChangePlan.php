<?php

namespace App\Services\Support;

use App\Models\{AuditLog, CaseResolution, Customer, Order, OrderConsignmentDetail, OrderServiceRequest, SupportCase, User};
use App\Services\Finance\FinancialCommandService;
use App\Services\Orders\{ConsignmentAccess, ConsignmentAmendment, ConsignmentScope, CrossBorderShipping};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ConsignmentChangePlan
{
    public function freeze(SupportCase $case, array $input, User $actor): array
    {
        app(SupportCaseService::class)->authorize($actor, $case);
        abort_unless($case->category === 'order_change' && $case->type === 'support', 422, 'Thay đổi khai báo/tách ký gửi cần hồ sơ thay đổi đơn.');
        ConsignmentAccess::staff($actor->id, 'orders.update');
        $data = validator($input, ['operation' => 'required|in:amend,split,exclude', 'expected_version' => 'required|integer|min:1', 'preserve_advance' => 'sometimes|boolean',
            'split_item_ids' => 'sometimes|array|min:1|max:100', 'split_item_ids.*' => 'integer|distinct', 'transfer_services' => 'required_if:operation,split|boolean',
            'exclude_item_ids' => 'required_if:operation,exclude|array|min:1|max:100', 'exclude_item_ids.*' => 'integer|distinct',
            'shop_confirmed_non_delivery' => 'accepted_if:operation,exclude',
            'items' => 'sometimes|array|min:1|max:100', 'items.*.id' => 'required|integer|distinct', 'items.*.product_name' => 'required|string|max:255',
            'items.*.quantity' => 'required|integer|min:1|max:100000', 'items.*.declared_value' => 'nullable|decimal:0,4|min:0|max:9999999999999',
            'items.*.declared_currency' => 'nullable|required_with:items.*.declared_value|in:CNY,VND,USD'])->validate();
        $order = Order::where('customer_id', $case->customer_id)->where('service_order_kind', 'consignment')->findOrFail($case->order_id);
        $detail = OrderConsignmentDetail::where('order_id', $order->id)->firstOrFail();
        ConsignmentAccess::staff($actor->id, 'orders.update', (int) $detail->cn_warehouse_id);
        $revision = app(ConsignmentAdvanceRevision::class);
        $retainAdvance = (bool) ($data['preserve_advance'] ?? false);
        abort_if($retainAdvance && $data['operation'] !== 'amend', 422, 'Bảo lưu cọc chỉ áp dụng khi điều chỉnh giá trị khai báo.');
        $preservedAdvance = $retainAdvance ? $revision->preservableSource($detail) : null;
        $refundedAdvance = $retainAdvance ? null : $revision->reconciledSource($case, $detail);
        if (! $preservedAdvance && ! $refundedAdvance && ! \App\Services\Payments\ConsignmentShippingDeposit::hasZeroPolicy($detail)) {
            ConsignmentScope::assertUnfunded($order->id);
        }
        abort_unless((int) $detail->declaration_version === (int) $data['expected_version'], 409, 'Phạm vi đã thay đổi; lập phương án mới.');
        abort_if(in_array($order->status, ['cancelled', 'shipped', 'delivered', 'completed'], true)
            || $order->cnPackages()->whereHas('batchPackages')->exists(), 409, 'Đơn đã khóa vận chuyển hoặc đã kết thúc.');
        $requests = OrderServiceRequest::where('order_id', $order->id)->where('status', 'requested')->get();
        $hasWork = app(\App\Services\Fees\ValueAddedService::class)->hasRecordedWork($order->id);
        $valuesOnly = $hasWork || $retainAdvance;
        if ($data['operation'] === 'amend') {
            $ids = array_map('intval', array_column($data['items'] ?? [], 'id')); sort($ids);
            $items = $order->items()->where('quantity', '>', 0)->orderBy('id')->get()->keyBy('id');
            abort_unless($ids !== [] && $ids === $items->keys()->all(), 422, 'Phương án điều chỉnh phải ghi đủ các dòng khai báo đang áp dụng.');
            foreach ($data['items'] as $item) {
                $current = $items->get($item['id']);
                abort_if($valuesOnly && ($current->product_name !== $item['product_name'] || (int) $current->quantity !== (int) $item['quantity']),
                    409, 'Phương án chỉ được điều chỉnh giá trị và loại tiền khai báo. Giữ nguyên sản phẩm và số lượng.');
                $received = (int) DB::table('cn_package_items')->where('order_item_id', $item['id'])->sum('quantity');
                $tracked = (int) DB::table('order_tracking_items')->where('order_item_id', $item['id'])->sum('quantity');
                abort_if($item['quantity'] < max($received, $tracked), 422, 'Số lượng đề xuất nhỏ hơn hàng thực nhận hoặc đã phân bổ vận đơn.');
            }
            $display = $data['items'];
        } else {
            abort_if($hasWork, 409, 'Đã ghi nhận công việc; cần đối soát nghĩa vụ dịch vụ trước khi thu hẹp phạm vi.');
            $excluding = $data['operation'] === 'exclude';
            $key = $excluding ? 'exclude_item_ids' : 'split_item_ids';
            $ids = array_map('intval', $data[$key] ?? []); sort($ids);
            $active = $order->items()->where('quantity', '>', 0);
            abort_unless($ids !== [] && count($ids) < (clone $active)->count() && (clone $active)->whereIn('id', $ids)->count() === count($ids),
                422, 'Chọn sản phẩm thuộc đơn và giữ lại ít nhất một sản phẩm ở đơn gốc.');
            abort_if(DB::table('cn_package_items')->whereIn('order_item_id', $ids)->exists() || DB::table('order_tracking_items')->whereIn('order_item_id', $ids)->exists(), 409, 'Sản phẩm đã gắn kiện/vận đơn; cần xử lý cả nhóm vật lý qua hỗ trợ, không nhân bản hoặc tách một phần kiện.');
            if ($excluding) {
                abort_unless(CaseResolution::where('support_case_id', $case->id)->where('plan', 'source_update')
                    ->whereNotNull('approved_at')->whereNotNull('evidence_attachment_id')->exists(),
                    422, 'Cần bằng chứng shop xác nhận không giao trong phương án đã duyệt.');
            }
            $data[$key] = $ids;
            $display = $active->whereIn('id', $ids)->orderBy('id')->get(['id', 'product_name', 'quantity'])->toArray();
        }
        $data['transfer_services'] = $data['operation'] === 'split' && (bool) ($data['transfer_services'] ?? false);
        $notice = match ($data['operation']) {
            'split' => 'Chỉ chuyển các sản phẩm chưa có kiện/vận đơn sang đơn ký gửi mới. Mỗi đơn phải nhận đủ và đặt cọc riêng. Dịch vụ được chuyển theo lựa chọn này áp dụng bảng giá đã chấp thuận độc lập trên từng đơn, gồm mức tối thiểu/cố định nếu có.',
            'exclude' => 'Loại các sản phẩm shop xác nhận không giao khỏi số lượng cần nhận. Giữ lịch sử khai báo và tiếp tục xử lý những sản phẩm còn lại trên đơn hiện tại.',
            'amend' => 'Cập nhật phiên bản khai báo theo đúng các dòng bên dưới; bảo toàn phiếu đã phát hành và kết quả dịch vụ đã khóa.',
        };
        if ($valuesOnly) {
            $notice = 'Điều chỉnh giá trị và loại tiền khai báo. Giữ nguyên sản phẩm, số lượng, kết quả dịch vụ và khoản phí đã ghi nhận.';
        }
        if ($preservedAdvance) {
            $notice .= ' Bảo lưu '.number_format($preservedAdvance['paid_vnd'], 0, ',', '.').'đ từ phiếu '.$preservedAdvance['voucher_code'].'.';
        }
        if ($refundedAdvance) {
            $notice .= ' Phiếu cọc '.$refundedAdvance['voucher_code'].' đã hoàn và đối soát '
                .number_format($refundedAdvance['refunded_vnd'], 0, ',', '.').'đ. Tiền cọc mới được tính theo phạm vi đã điều chỉnh.';
        }
        return ['input' => $data, 'source_hash' => app(ConsignmentScope::class)->fingerprint($order->id), 'order_code' => $order->order_code,
            'items' => $display, 'services' => ($data['transfer_services'] ?? false) ? $requests->map(fn ($request) => $request->price_snapshot)->all() : [],
            ...($refundedAdvance ? ['refunded_advance' => $refundedAdvance] : []),
            ...($preservedAdvance ? ['preserved_advance' => $preservedAdvance] : []), 'values_only' => $valuesOnly, 'notice' => $notice];
    }

    public function execute(SupportCase $case, User $actor, int $planId): array
    {
        \App\Support\BusinessWriteGuard::assertEnabled(__METHOD__);
        app(SupportCaseService::class)->authorize($actor, $case);
        ConsignmentAccess::staff($actor->id, 'orders.update');
        return DB::transaction(function () use ($case, $actor, $planId) {
            Customer::lockForUpdate()->findOrFail($case->customer_id);
            $order = Order::lockForUpdate()->findOrFail($case->order_id);
            $case = SupportCase::lockForUpdate()->findOrFail($case->id);
            $detailAccess = OrderConsignmentDetail::where('order_id', $order->id)->lockForUpdate()->firstOrFail();
            ConsignmentAccess::staff($actor->id, 'orders.update', (int) $detailAccess->cn_warehouse_id);
            if ($prior = $case->actions()->where('action', 'consignment_scope_change_executed')->where('data->plan_id', $planId)->first()) return $prior->data;
            abort_if(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 409, 'Hồ sơ đã kết thúc.');
            $plan = app(SupportPublicPlan::class)->current($case);
            abort_unless($plan && (int) $plan['id'] === $planId && $plan['state'] === 'accept' && ! empty($plan['consignment_change']), 422, 'Cần phương án ký gửi hiện hành đã được khách đồng ý.');
            $resolution = CaseResolution::where('support_case_id', $case->id)->where('plan', 'source_update')->whereNotNull('approved_by')->firstOrFail();
            abort_unless($resolution->approved_at, 422, 'Phương án chưa được duyệt.');
            $change = $plan['consignment_change'];
            abort_unless(hash_equals($change['source_hash'], app(ConsignmentScope::class)->fingerprint($order->id)), 409, 'Dữ liệu nguồn đã đổi; công bố và xin chấp thuận phương án mới.');
            if ($detailAccess->shipping_deposit_voucher_id) {
                \App\Models\PaymentVoucher::lockForUpdate()->findOrFail($detailAccess->shipping_deposit_voucher_id);
            }
            $current = $this->freeze($case, $change['input'], $actor);
            abort_unless(($change['values_only'] ?? false) === $current['values_only'],
                409, 'Trạng thái công việc đã thay đổi; cần công bố và lấy chấp thuận mới.');
            $refundedAdvance = $current['refunded_advance'] ?? null;
            $preservedAdvance = $current['preserved_advance'] ?? null;
            abort_unless(hash_equals(FinancialCommandService::hash($change['refunded_advance'] ?? []),
                FinancialCommandService::hash($refundedAdvance ?? []))
                && hash_equals(FinancialCommandService::hash($change['preserved_advance'] ?? []), FinancialCommandService::hash($preservedAdvance ?? [])),
                409, 'Nguồn cọc đã thay đổi; cần công bố và chấp thuận lại.');
            $decision = $case->actions()->where('action', 'plan_customer_decision')->where('data->plan_id', $planId)->where('data->decision', 'accept')->latest('id')->firstOrFail();
            $accountId = (int) $decision->customer_account_id;
            abort_unless(DB::table('customer_accounts')->where('id', $accountId)->where('customer_id', $order->customer_id)->exists(), 409, 'Thiếu người chấp thuận thuộc đúng khách hàng.');
            $before = $order->items()->get()->toArray();
            $zeroPolicyBefore = null;
            $previousPaidAdvance = null;
            if ($refundedAdvance) {
                $previousPaidAdvance = $refundedAdvance + ['shipping_policy_snapshot' => $detailAccess->shipping_policy_snapshot,
                    'confirmed_scope_hash' => $detailAccess->confirmed_scope_hash, 'confirmed_scope_version' => $detailAccess->confirmed_scope_version];
                $detailAccess->update(['shipping_deposit_voucher_id' => null, 'shipping_policy_snapshot' => null, 'confirmed_scope_hash' => null]);
            }
            if (\App\Services\Payments\ConsignmentShippingDeposit::hasZeroPolicy($detailAccess)) {
                $zeroPolicyBefore = $detailAccess->shipping_policy_snapshot;
                $detailAccess->update(['shipping_policy_snapshot' => null, 'confirmed_scope_hash' => null]);
            }
            $child = null;
            if ($change['input']['operation'] === 'amend') {
                app(ConsignmentAmendment::class)->amend($order, ['idempotency_key' => (string) Str::uuid(),
                    'expected_version' => $change['input']['expected_version'], 'accept_change' => true,
                    'reason' => 'Thực hiện phương án khách đã chấp thuận của hồ sơ '.$case->code, 'items' => $change['input']['items']],
                    $accountId, null, approvedValuesOnly: $current['values_only'], preservedVoucherId: $preservedAdvance['voucher_id'] ?? null);
                if ($preservedAdvance) {
                    $scope = app(ConsignmentScope::class);
                    abort_unless(hash_equals($change['source_hash'], $scope->fingerprint($order->id, (int) $detailAccess->declaration_version)),
                        409, 'Phạm vi vật lý hoặc tài chính đã thay đổi; chưa thể bảo lưu tiền cọc.');
                    AuditLog::create(['user_id' => $actor->id, 'action' => 'consignment_deposit_scope_preserved',
                        'entity_type' => 'Order', 'entity_id' => $order->id, 'created_at' => now(),
                        'after_data' => $preservedAdvance + ['original_scope_hash' => $detailAccess->confirmed_scope_hash,
                            'current_scope_hash' => $scope->fingerprint($order->id), 'support_case_id' => $case->id,
                            'plan_id' => $planId, 'customer_account_id' => $accountId]]);
                }
            } elseif ($change['input']['operation'] === 'exclude') {
                $ids = $change['input']['exclude_item_ids'];
                foreach ($order->items()->whereIn('id', $ids)->lockForUpdate()->get() as $item) {
                    $item->update(['quantity' => 0]);
                }
                foreach (OrderServiceRequest::where('order_id', $order->id)->where('status', 'requested')
                    ->where('scope', 'items')->lockForUpdate()->get() as $request) {
                    $remaining = array_values(array_diff($request->item_ids, $ids));
                    if ($remaining !== $request->item_ids) {
                        $request->update($remaining ? ['item_ids' => $remaining] : ['status' => 'cancelled', 'cancelled_at' => now()]);
                        if ($remaining === []) {
                            $request->tasks()->whereIn('status', ['waiting', 'incident'])->update([
                                'status' => 'cancelled', 'note' => 'Shop xác nhận không giao sản phẩm thuộc phạm vi dịch vụ.', 'updated_at' => now(),
                            ]);
                        }
                    }
                }
                $detailAccess->increment('declaration_version');
                $state = app(\App\Services\Orders\ConsignmentReadiness::class)->inspect($order);
                $detailAccess->update(['assembled_at' => $state['received_all'] ? now() : null]);
            } else {
                $detail = OrderConsignmentDetail::where('order_id', $order->id)->lockForUpdate()->firstOrFail();
                $child = Order::create(['order_code' => 'KG-'.Str::upper((string) Str::ulid()), 'customer_id' => $order->customer_id,
                    'creation_source' => Order::SOURCE_ADMIN_PORTAL, 'created_by' => $actor->id, 'status' => 'waiting_cn_warehouse',
                    'submitted_by_customer_account_id' => $accountId, 'submitted_at' => now(), 'note' => 'Tách từ '.$order->order_code.' theo '.$case->code]);
                $child->forceFill(['service_order_kind' => 'consignment', 'purchase_fee_eligible' => false, 'financial_policy_version' => 2])->save();
                $childDetail = $detail->replicate();
                $childDetail->forceFill(['order_id' => $child->id, 'accepted_by_account_id' => $accountId, 'created_by' => $actor->id, 'accepted_at' => now(),
                    'consent_evidence' => 'Phương án #'.$planId.' hồ sơ '.$case->code, 'declaration_version' => 1, 'assembled_at' => null,
                    'shipping_deposit_voucher_id' => null, 'shipping_policy_snapshot' => null, 'confirmed_scope_hash' => null, 'confirmed_scope_version' => 1,
                    'idempotency_key' => (string) Str::uuid(), 'request_hash' => \App\Services\Finance\FinancialCommandService::hash($change)])->save();
                $ids = $change['input']['split_item_ids'];
                foreach ($order->items()->whereIn('id', $ids)->lockForUpdate()->get() as $item) $item->forceFill(['order_id' => $child->id])->save();
                DB::table('consignment_item_declarations')->where('order_id', $order->id)->whereIn('order_item_id', $ids)->update(['order_id' => $child->id, 'updated_at' => now()]);
                foreach (OrderServiceRequest::where('order_id', $order->id)->where('status', 'requested')->lockForUpdate()->get() as $request) {
                    $selected = $request->scope === 'order' ? $ids : array_values(array_intersect($request->item_ids, $ids));
                    if ($selected === []) continue;
                    if ($change['input']['transfer_services']) {
                        $copy = $request->replicate();
                        $copy->forceFill(['order_id' => $child->id, 'item_ids' => $request->scope === 'order' ? [] : $selected,
                            'requested_by_account_id' => $accountId, 'requested_by' => $actor->id, 'accepted_at' => now(),
                            'consent_evidence' => 'Chấp thuận chuyển dịch vụ theo phương án #'.$planId.' hồ sơ '.$case->code])->save();
                    }
                    if ($request->scope === 'items') {
                        $remaining = array_values(array_diff($request->item_ids, $ids));
                        $request->update($remaining === [] ? ['status' => 'cancelled', 'cancelled_at' => now()] : ['item_ids' => $remaining]);
                    }
                }
                app(CrossBorderShipping::class)->requestSelection($child, $accountId, ['cross_border_service_id' => $detail->transport_service_id, 'cross_border_route_id' => $detail->route_id], $actor->id);
                $detail->increment('declaration_version');
                $state = app(\App\Services\Orders\ConsignmentReadiness::class)->inspect($order);
                $detail->update(['assembled_at' => $state['received_all'] ? now() : null]);
            }
            $result = ['plan_id' => $planId, 'order_id' => $order->id, 'child_order_id' => $child?->id, 'child_order_code' => $child?->order_code,
                'approved_resolution_id' => $resolution->id, 'approved_resolution_version' => $resolution->version, 'customer_account_id' => $accountId, 'before_items' => $before,
                'result_item_hash' => $this->itemHash($order), 'child_item_hash' => $child ? $this->itemHash($child) : null,
                'result_declaration_hash' => $this->declarationHash($order), 'child_declaration_hash' => $child ? $this->declarationHash($child) : null,
                'previous_zero_deposit_policy' => $zeroPolicyBefore, 'previous_paid_advance' => $previousPaidAdvance,
                'preserved_advance' => $preservedAdvance,
                'after_items' => $order->items()->get()->toArray(), 'change' => $change];
            $event = app(SupportCaseService::class)->record($case, 'consignment_scope_change_executed', $result, $actor->id, null, true);
            app(\App\Services\Orders\ConsignmentNotifications::class)->send($order, 'scope-change:'.$planId, 'Đã thực hiện phương án thay đổi ký gửi',
                $child ? 'Đã tách đơn '.$child->order_code.' theo phương án bạn đồng ý trong hồ sơ '.$case->code.'.' : 'Đã cập nhật khai báo theo phương án bạn đồng ý trong hồ sơ '.$case->code.'.', ['support_case_id' => $case->id, 'child_order_id' => $child?->id]);
            return $event->refresh()->data;
        }, 3);
    }

    public function assertApplied(SupportCase $case): void
    {
        $plan = app(SupportPublicPlan::class)->current($case);
        abort_unless($plan && $plan['state'] === 'accept', 422, 'Phương án ký gửi không còn được chấp thuận.');
        $event = $case->actions()->where('action', 'consignment_scope_change_executed')->where('data->plan_id', $plan['id'])->latest('id')->firstOrFail();
        $resolution = CaseResolution::where('support_case_id', $case->id)->firstOrFail();
        abort_unless((int) $resolution->id === (int) $event->data['approved_resolution_id'] && (int) $resolution->version === (int) $event->data['approved_resolution_version'], 409, 'Phương án đã đổi sau thực hiện.');
        $order = Order::where('customer_id', $case->customer_id)->findOrFail($event->data['order_id']);
        abort_unless(hash_equals($event->data['result_item_hash'], $this->itemHash($order)), 409, 'Khai báo nguồn khác kết quả đã thực hiện.');
        abort_if(isset($event->data['result_declaration_hash']) && ! hash_equals($event->data['result_declaration_hash'], $this->declarationHash($order)),
            409, 'Giá trị khai báo nguồn khác phương án đã thực hiện.');
        if ($event->data['child_order_id']) {
            $child = Order::where('customer_id', $case->customer_id)->findOrFail($event->data['child_order_id']);
            abort_unless(hash_equals($event->data['child_item_hash'], $this->itemHash($child)), 409, 'Khai báo đơn tách khác kết quả đã thực hiện.');
            abort_if(isset($event->data['child_declaration_hash']) && ! hash_equals($event->data['child_declaration_hash'], $this->declarationHash($child)),
                409, 'Giá trị khai báo đơn tách khác phương án đã thực hiện.');
        }
    }

    private function declarationHash(Order $order): string
    {
        return FinancialCommandService::hash(DB::table('consignment_item_declarations')->where('order_id', $order->id)
            ->orderBy('order_item_id')->get(['order_item_id', 'declared_value', 'declared_currency'])
            ->map(fn ($row) => (array) $row)->all());
    }

    private function itemHash(Order $order): string
    {
        return \App\Services\Finance\FinancialCommandService::hash(['items' => $order->items()->orderBy('id')->get(['id', 'order_id', 'product_name', 'quantity'])->toArray(),
            'declarations' => DB::table('consignment_item_declarations')->where('order_id', $order->id)->orderBy('order_item_id')->get(['order_item_id', 'declared_value', 'declared_currency'])->toArray()]);
    }
}
