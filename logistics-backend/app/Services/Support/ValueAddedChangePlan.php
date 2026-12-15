<?php

namespace App\Services\Support;

use App\Models\{Customer, Order, OrderServiceRequest, SupportCase, User};
use App\Services\Orders\{ConsignmentAccess, ConsignmentScope};
use Illuminate\Support\Facades\DB;

final class ValueAddedChangePlan
{
    public function freeze(SupportCase $case, array $input, User $actor): array
    {
        app(SupportCaseService::class)->authorize($actor, $case);
        abort_unless($case->type === 'support' && $case->category === 'order_change', 422, 'Dùng hồ sơ thay đổi đơn để thống nhất hủy dịch vụ chưa thực hiện.');
        $data = validator($input, ['request_id' => 'required|integer|min:1', 'no_work_performed' => 'required|accepted',
            'reason' => 'required|string|min:10|max:2000', 'task_ids' => 'sometimes|array|min:1|max:100',
            'task_ids.*' => 'integer|min:1|distinct'])->validate();
        $order = Order::where('customer_id', $case->customer_id)->findOrFail($case->order_id);
        ConsignmentAccess::staff($actor->id, 'orders.update');
        ConsignmentScope::assertUnfunded($order->id);
        abort_if(in_array($order->status, ['cancelled', 'shipped', 'delivered', 'completed'], true) || $order->cnPackages()->whereHas('batchPackages')->exists(), 409, 'Đơn đã khóa vận chuyển hoặc kết thúc.');
        $request = OrderServiceRequest::with('tasks')->where('order_id', $order->id)->where('status', 'requested')->findOrFail($data['request_id']);
        foreach ($order->cnPackages as $package) ConsignmentAccess::staff($actor->id, 'orders.update', (int) $package->warehouse_id);
        $ids = array_map('intval', $data['task_ids'] ?? []);
        sort($ids);
        $tasks = $ids ? $request->tasks->whereIn('id', $ids) : $request->tasks;
        abort_unless(! $ids || $tasks->count() === count($ids), 422, 'Kiện đã chọn phải thuộc đúng đăng ký dịch vụ.');
        foreach ($tasks as $task) {
            $work = array_diff_key($task->calculation_snapshot ?? [], ['parcel_consent' => true]);
            abort_unless(in_array($task->status, ['waiting', 'incident'], true) && $task->actual_quantity === null
                && $work === [] && empty($task->evidence) && $task->amount_vnd === null && $task->confirmed_cost_vnd === null,
                409, 'Đã có kết quả, công việc hoặc giá vốn; cần đối soát tài chính trước khi hủy.');
        }
        abort_if(DB::table('order_service_charge_lines')->whereIn('service_task_id', $tasks->modelKeys())->exists(), 409, 'Dịch vụ đã có dòng phí; xử lý qua đối soát tài chính.');
        $hash = \App\Services\Finance\FinancialCommandService::hash(['request' => $request->toArray(),
            'packages' => $order->cnPackages()->with('packageItems')->orderBy('id')->get()->toArray(),
            'consignment' => $order->service_order_kind === 'consignment' ? app(ConsignmentScope::class)->fingerprint($order->id) : null]);

        return ['input' => ['request_id' => $request->id, 'no_work_performed' => true, 'reason' => $data['reason'],
            ...($ids ? ['task_ids' => $ids] : [])], 'source_hash' => $hash,
            'service_name' => $request->price_snapshot['name'], 'package_ids' => $tasks->pluck('cn_package_id')->all(),
            'notice' => $ids
                ? 'Hủy dịch vụ trên các kiện đã chọn khi kho xác nhận chưa thực hiện và chưa phát sinh chi phí. Giữ nguyên kết quả, bằng chứng và số tiền dịch vụ của các kiện khác.'
                : 'Hủy toàn bộ đăng ký dịch vụ này khi kho xác nhận chưa thực hiện và chưa phát sinh chi phí. Giữ lịch sử đăng ký. Đăng ký lại cần chấp thuận bảng giá mới.'];
    }

    public function execute(SupportCase $case, User $actor, int $planId): array
    {
        \App\Support\BusinessWriteGuard::assertEnabled(__METHOD__);
        app(SupportCaseService::class)->authorize($actor, $case);
        return DB::transaction(function () use ($case, $actor, $planId) {
            Customer::lockForUpdate()->findOrFail($case->customer_id);
            $order = Order::lockForUpdate()->findOrFail($case->order_id);
            ConsignmentAccess::staff($actor->id, 'orders.update');
            foreach ($order->cnPackages as $package) ConsignmentAccess::staff($actor->id, 'cn_packages.update', (int) $package->warehouse_id);
            $case = SupportCase::lockForUpdate()->findOrFail($case->id);
            if ($prior = $case->actions()->where('action', 'vas_change_executed')->where('data->plan_id', $planId)->first()) return $prior->data;
            abort_if(in_array($case->status, CaseWorkflow::TERMINAL, true), 409, 'Hồ sơ đã kết thúc.');
            $plan = app(SupportPublicPlan::class)->current($case);
            abort_unless($plan && (int) $plan['id'] === $planId && $plan['state'] === 'accept' && isset($plan['vas_change']), 422, 'Cần phương án dịch vụ hiện hành được khách đồng ý.');
            abort_unless(\App\Models\CaseResolution::where('support_case_id', $case->id)->where('plan', 'source_update')->whereNotNull('approved_by')->whereNotNull('approved_at')->exists(), 422, 'Cần duyệt phương án sửa nguồn.');
            $change = $plan['vas_change'];
            $current = $this->freeze($case, $change['input'], $actor);
            abort_unless(hash_equals($change['source_hash'], $current['source_hash']), 409, 'Dữ liệu dịch vụ đã đổi; công bố và xin chấp thuận lại.');
            $decision = $case->actions()->where('action', 'plan_customer_decision')->where('data->plan_id', $planId)->where('data->decision', 'accept')->latest('id')->firstOrFail();
            abort_unless(DB::table('customer_accounts')->where('id', $decision->customer_account_id)->where('customer_id', $case->customer_id)->exists(), 409, 'Người chấp thuận không thuộc khách hàng.');
            $request = OrderServiceRequest::lockForUpdate()->findOrFail($change['input']['request_id']);
            $before = $request->toArray();
            $ids = $change['input']['task_ids'] ?? [];
            $tasks = $request->tasks();
            if ($ids) {
                $tasks->whereIn('id', $ids);
            } else {
                $request->update(['status' => 'cancelled', 'cancelled_at' => now()]);
            }
            $tasks->update(['status' => 'cancelled', 'note' => $change['input']['reason'], 'updated_at' => now()]);
            $result = ['plan_id' => $planId, 'request_id' => $request->id, 'before' => $before, 'reason' => $change['input']['reason'],
                'customer_account_id' => $decision->customer_account_id, ...($ids ? ['task_ids' => $ids] : [])];
            $event = app(SupportCaseService::class)->record($case, 'vas_change_executed', $result, $actor->id);
            $case->increment('version');
            return $event->fresh()->data;
        }, 3);
    }

    public function assertApplied(SupportCase $case): void
    {
        $plan = app(SupportPublicPlan::class)->current($case);
        abort_unless($plan && $plan['state'] === 'accept' && isset($plan['vas_change']), 422, 'Phương án dịch vụ không còn hiệu lực.');
        $event = $case->actions()->where('action', 'vas_change_executed')->where('data->plan_id', $plan['id'])->latest('id')->firstOrFail();
        $request = OrderServiceRequest::where('order_id', $case->order_id)->findOrFail($event->data['request_id']);
        if ($ids = $event->data['task_ids'] ?? []) {
            abort_unless($request->tasks()->whereIn('id', $ids)->where('status', 'cancelled')->count() === count($ids),
                422, 'Nguồn chưa hủy đúng dịch vụ trên các kiện đã chấp thuận.');

            return;
        }
        abort_unless($request->status === 'cancelled' && ! $request->tasks()->where('status', '!=', 'cancelled')->exists(), 422, 'Nguồn chưa hủy đúng đăng ký dịch vụ.');
    }
}
