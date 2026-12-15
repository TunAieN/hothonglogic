<?php

namespace App\Services\Fees;

use App\Models\OrderServiceCharge;
use App\Models\OrderServiceChargeLine;
use App\Models\OrderServiceRequest;
use App\Models\OrderServiceTask;
use App\Models\PaymentVoucher;
use App\Models\PaymentVoucherItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ServiceChargeBilling
{
    public function record(OrderServiceTask $task, OrderServiceRequest $request): OrderServiceChargeLine
    {
        abort_unless(DB::transactionLevel() > 0 && $task->status === 'completed', 409, 'Ghi phí cần nhiệm vụ hoàn tất và transaction khóa đơn.');
        $existing = OrderServiceChargeLine::where('service_task_id', $task->id)->first();
        if ($existing) {
            abort_unless($existing->amount_vnd === $task->amount_vnd, 409, 'Kết quả nhiệm vụ không khớp khoản phí đã khóa.');
            return $existing;
        }
        $header = OrderServiceCharge::firstOrCreate(['order_id' => $request->order_id, 'service_id' => $request->service_id], [
            'rate_card_id' => $request->rate_card_id, 'rate_detail_id' => null, 'charge_key' => 'VAS:'.$request->order_id.':'.$request->service_id,
            'base_amount_vnd' => null, 'percentage' => null, 'gross_amount_vnd' => null, 'final_amount_vnd' => null,
            'status' => 'quantitative', 'calculation_snapshot' => ['kind' => 'immutable_task_lines', 'request_id' => $request->id, 'accepted_price' => $request->price_snapshot],
            'confirmed_by' => $task->performed_by, 'confirmed_at' => $task->completed_at,
        ]);
        abort_unless($header->rate_card_id === $request->rate_card_id && $header->status === 'quantitative', 409, 'Nguồn khoản phí không khớp yêu cầu dịch vụ.');
        return OrderServiceChargeLine::create(['service_charge_id' => $header->id, 'service_task_id' => $task->id,
            'cn_package_id' => $task->cn_package_id, 'amount_vnd' => $task->amount_vnd, 'confirmed_cost_vnd' => $task->confirmed_cost_vnd,
            'calculation_snapshot' => $task->calculation_snapshot, 'confirmed_at' => $task->completed_at]);
    }

    public function forPackages(array $cnPackageIds, bool $lock = false): array
    {
        if (! Schema::hasTable('order_service_charge_lines')) {
            return ['vas_total' => 0, 'vas_lines' => []];
        }
        $lines = OrderServiceChargeLine::with('charge')->whereIn('cn_package_id', $cnPackageIds)->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        foreach ($lines as $line) {
            abort_if($line->active_voucher_item_id !== null, 409, 'Phí dịch vụ của kiện đã nằm trong phiếu khác.');
        }
        return ['vas_total' => (int) $lines->sum('amount_vnd'), 'vas_lines' => $lines->toArray()];
    }

    public function bill(PaymentVoucher $voucher, array $lines): void
    {
        abort_unless(DB::transactionLevel() > 0 && ! $voucher->isDeposit(), 409, 'Phí dịch vụ chỉ ghi trên phiếu quyết toán.');
        foreach ($lines as $row) {
            $line = OrderServiceChargeLine::with('charge')->lockForUpdate()->findOrFail($row['id']);
            abort_if($line->active_voucher_item_id || (int) $line->charge->order_id !== (int) ($row['charge']['order_id'] ?? 0), 409, 'Phí đã được lập phiếu hoặc thay đổi phạm vi.');
            $item = PaymentVoucherItem::create(['payment_voucher_id' => $voucher->id, 'item_type' => 'vas_fee',
                'description' => $line->calculation_snapshot['price']['name'].' · kiện #'.$line->cn_package_id,
                'quantity' => 1, 'unit_price' => $line->amount_vnd, 'amount' => $line->amount_vnd,
                'reference_type' => 'OrderServiceChargeLine', 'reference_id' => $line->id,
                'metadata' => ['order_id' => $line->charge->order_id, 'cn_package_id' => $line->cn_package_id, 'service_charge_id' => $line->service_charge_id,
                    'service_task_id' => $line->service_task_id, 'service_code' => $line->calculation_snapshot['price']['code'], 'calculation_snapshot' => $line->calculation_snapshot]]);
            $line->update(['active_voucher_item_id' => $item->id]);
        }
    }

    public function release(PaymentVoucher $voucher): void
    {
        if (! Schema::hasTable('order_service_charge_lines')) return;
        abort_unless(DB::transactionLevel() > 0, 409);
        $lines = OrderServiceChargeLine::whereIn('active_voucher_item_id', $voucher->items()->select('id'))->lockForUpdate()->get();
        if ($lines->isEmpty()) return;
        abort_if($voucher->paid_amount > 0 || $voucher->invoice()->exists(), 409, 'Phí đã có thanh toán/hóa đơn; cần đối soát qua hỗ trợ.');
        foreach ($lines as $line) $line->update(['active_voucher_item_id' => null]);
    }
}
