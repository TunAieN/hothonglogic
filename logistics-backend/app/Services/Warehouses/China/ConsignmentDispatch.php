<?php

namespace App\Services\Warehouses\China;

use App\Exceptions\CnPackageInputException;
use App\Models\CnBatch;
use App\Models\Order;
use App\Models\OrderConsignmentDetail;
use App\Models\PaymentVoucher;
use App\Services\Orders\ConsignmentReadiness;
use App\Services\Orders\ConsignmentScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ConsignmentDispatch
{
    public function recordDeparture(CnBatch $batch, Collection $packages): void
    {
        \App\Support\BusinessWriteGuard::assertEnabled(__METHOD__);
        abort_unless(DB::transactionLevel() > 0 && $batch->exists && $batch->status === CnBatch::STATUS_EXPORTING && $batch->handed_over_at, 409, 'Chỉ ghi nhận hành trình sau khi xác nhận xuất lô trong giao dịch.');
        $this->assertBatchScope($batch, $packages);
        $orders = Order::whereIn('id', $packages->pluck('order_id')->filter()->unique())
            ->where('service_order_kind', 'consignment')->orderBy('id')->lockForUpdate()->get();
        foreach ($orders as $order) {
            if ($order->status === 'shipped') continue;
            abort_unless(in_array($order->status, ['waiting_cn_warehouse', 'receiving'], true), 409, 'Trạng thái đơn không phù hợp xác nhận xuất kho.');
            $before = $order->status;
            $order->update(['status' => 'shipped']);
            \App\Models\AuditLog::create(['user_id' => auth()->id(), 'action' => 'consignment_departed', 'entity_type' => 'Order', 'entity_id' => $order->id,
                'before_data' => ['status' => $before], 'after_data' => ['status' => 'shipped', 'cn_batch_id' => $batch->id], 'created_at' => now()]);
            app(\App\Services\Orders\ConsignmentNotifications::class)->send($order, 'batch-dispatched:'.$batch->id,
                'Đơn ký gửi đã xuất kho Trung Quốc', 'Toàn bộ kiện của đơn đã xuất cùng lô '.$batch->batch_code.'. Theo dõi hành trình trong chi tiết đơn.', ['cn_batch_id' => $batch->id]);
        }
    }

    public function assertBatchScope(CnBatch $batch, Collection $packages): void
    {
        if (! Schema::hasTable('order_consignment_details')) return;
        $orders = Order::whereIn('id', $packages->pluck('order_id')->filter()->unique())->where('service_order_kind', 'consignment')->orderBy('id')
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get();
        foreach ($orders as $order) {
            $detail = OrderConsignmentDetail::where('order_id', $order->id)->firstOrFail();
            $selected = $packages->where('order_id', $order->id)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $all = $order->cnPackages()->orderBy('id')->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->pluck('id')->map(fn ($id) => (int) $id)->all();
            $state = app(ConsignmentReadiness::class)->inspect($order);
            if ($selected !== $all || ! $state['ready_for_dispatch']) $this->reject($order, 'Phải nhận đủ từng SKU, hoàn tất dịch vụ/cân đo và gom toàn bộ kiện. '.implode(' ', $state['reasons']));
            $assigned = DB::table('cn_batch_packages')->whereIn('cn_package_id', $all)->where('cn_batch_id', '!=', $batch->id)
                ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->exists();
            if ($assigned) $this->reject($order, 'Một phần kiện đang thuộc lô khác; cần chuyển cả nhóm trong cùng giao dịch.');
            if ((int) $batch->warehouse_id !== (int) $detail->cn_warehouse_id || (int) $batch->destination_warehouse_id !== (int) $detail->vn_warehouse_id
                || (int) $batch->cross_border_service_id !== (int) $detail->transport_service_id || (int) $batch->cross_border_route_id !== (int) $detail->route_id) $this->reject($order, 'Lô không khớp tuyến, phương thức hoặc kho đã chọn.');
            // New consignments do not prepay. Keep the scope of a historical advance intact for later reconciliation.
            if ($detail->shipping_deposit_voucher_id) {
                $advance = PaymentVoucher::find($detail->shipping_deposit_voucher_id);
                if (! $advance || $advance->voucher_type !== 'shipping_deposit'
                    || (int) $advance->customer_id !== (int) $order->customer_id
                    || (int) $advance->order_id !== (int) $order->id) {
                    $this->reject($order, 'Cần đối chiếu chứng từ cọc lịch sử của đơn.');
                }
                if ((int) $advance->paid_amount > 0 && ! app(ConsignmentScope::class)->matchesConfirmed($detail)) {
                    $this->reject($order, 'Cần đối soát phạm vi của khoản cọc đã thu.');
                }
            }
            if (DB::table('support_cases')->where('order_id', $order->id)->whereIn('type', ['cancel', 'cn_warehouse'])->whereNotIn('status', ['closed', 'resolved', 'rejected'])->exists()) $this->reject($order, 'Có sự cố đang chặn xuất lô.');
        }
        // Optional services also gate purchase packages, without imposing the
        // consignment full-order/deposit policy on ordinary purchase orders.
        if (Schema::hasTable('order_service_tasks')) {
            $pending = DB::table('order_service_tasks')->whereIn('cn_package_id', $packages->pluck('id'))->whereNotIn('status', ['completed', 'cancelled'])->first();
            if ($pending) throw new CnPackageInputException('Kiện #'.$pending->cn_package_id.' còn dịch vụ chưa hoàn thành.');

            $packing = \App\Models\OrderServiceTask::query()
                ->join('order_service_requests as request', 'request.id', '=', 'order_service_tasks.request_id')
                ->whereIn('order_service_tasks.cn_package_id', $packages->pluck('id'))
                ->whereIn('request.price_snapshot->code', ['SHOCK_PROTECTION', 'WOOD_PACKING'])
                ->where('order_service_tasks.status', 'completed')->select('order_service_tasks.*')->get()->groupBy('cn_package_id');
            $measurements = \App\Models\CnPackageMeasurement::whereIn('cn_package_id', $packing->keys())
                ->where('stage', 'final')->orderByDesc('id')->get()->unique('cn_package_id')->keyBy('cn_package_id');
            foreach ($packing as $packageId => $tasks) {
                $measurement = $measurements->get($packageId);
                $pack = $packages->firstWhere('id', $packageId);
                $dimensions = \App\Services\Orders\ConsignmentAssembly::intake($pack);
                $fieldsMatch = $measurement && \App\Services\Orders\ConsignmentAssembly::validDimensions($dimensions)
                    && collect($dimensions)->every(fn ($value, $field) => (float) $value === round((float) $measurement->$field, 2));
                if (! $fieldsMatch || $tasks->contains(function ($task) use ($measurement) {
                    $workAt = $task->calculation_snapshot['work_confirmed_at'] ?? $task->completed_at;
                    return ! $workAt || \Carbon\Carbon::parse($workAt)->gt($measurement->measured_at);
                })) {
                    throw new CnPackageInputException('Kiện #'.$packageId.' cần ghi nhận cân và đủ ba kích thước sau khi hoàn thành dịch vụ.');
                }
            }
        }
    }

    private function reject(Order $order, string $reason): never
    {
        throw new CnPackageInputException($order->order_code.': '.$reason, null, 'CONSIGNMENT_DISPATCH_BLOCKED', 422);
    }
}
