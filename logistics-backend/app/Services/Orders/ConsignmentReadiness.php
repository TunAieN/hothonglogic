<?php

namespace App\Services\Orders;

use App\Models\CnPackage;
use App\Models\CnPackageMeasurement;
use App\Models\Order;
use App\Models\OrderConsignmentDetail;
use App\Models\OrderServiceRequest;
use App\Services\Payments\ConsignmentShippingDeposit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Collection;

final class ConsignmentReadiness
{
    public const HOLD_REASON = 'Đơn đang tạm khóa tài chính; cần kiểm tra hồ sơ trước khi gom hoặc xuất lô.';

    /** Caller holds the order lock when this decision authorizes a write. */
    public function inspect(Order $order, ?array $loaded = null): array
    {
        abort_unless($order->service_order_kind === 'consignment', 422, 'Chỉ áp dụng cho đơn ký gửi.');
        abort_unless($loaded || Schema::hasTable('order_consignment_details'), 503, 'Chưa triển khai cấu trúc ký gửi.');
        $detail = $loaded['detail'] ?? OrderConsignmentDetail::where('order_id', $order->id)->firstOrFail();
        $packages = $loaded['packages'] ?? CnPackage::with('packageItems')->where('order_id', $order->id)->orderBy('id')->get();
        $verifications = $loaded['verifications'] ?? DB::table('consignment_receipt_verifications')->where('order_id', $order->id)->get()->keyBy('cn_package_id');
        $received = [];
        $reasons = [];
        $orderItems = $loaded['items'] ?? $order->items()->where('quantity', '>', 0)->orderBy('id')->get();
        $known = $orderItems->pluck('quantity', 'id')->all();
        foreach ($packages as $package) {
            $verification = $verifications->get($package->id);
            if ((int) $package->warehouse_id !== (int) $detail->cn_warehouse_id || ! $package->received_at
                || in_array($package->status, ['unmatched', 'cancelled'], true) || ! $verification || $verification->status !== 'verified') {
                $reasons[] = 'Kiện #'.$package->id.' chưa được xác minh đúng kho/chủ hàng.';

                continue;
            }
            $actual = $package->packageItems->groupBy('order_item_id')->map(fn ($rows) => (int) $rows->sum('quantity'))->all();
            $verified = json_decode($verification->verified_items, true, flags: JSON_THROW_ON_ERROR);
            ksort($actual);
            ksort($verified);
            if ($actual !== $verified) {
                $reasons[] = 'Kiện #'.$package->id.' có số lượng thay đổi sau xác minh.';

                continue;
            }
            foreach ($actual as $id => $quantity) {
                if (! isset($known[$id])) {
                    $reasons[] = 'Kiện #'.$package->id.' chứa sản phẩm ngoài khai báo.';
                }
                $received[$id] = ($received[$id] ?? 0) + $quantity;
            }
        }
        $items = [];
        foreach ($orderItems as $item) {
            $quantity = $received[$item->id] ?? 0;
            $items[] = ['id' => $item->id, 'name' => $item->product_name, 'expected' => $item->quantity, 'verified' => $quantity];
            if ($quantity !== $item->quantity) {
                $reasons[] = $item->product_name.': đã xác minh '.$quantity.'/'.$item->quantity.'.';
            }
        }
        if ($items === [] || $packages->isEmpty()) {
            $reasons[] = 'Chưa có đầy đủ sản phẩm/kiện thực tế.';
        }
        $receivedAll = $reasons === [];
        $requests = $loaded['requests'] ?? OrderServiceRequest::with('tasks')->where('order_id', $order->id)->where('status', '!=', 'cancelled')->get();
        $dispatchFees = [];
        $noAdvance = ConsignmentShippingDeposit::settlementOnly($detail);
        $sourceAmounts = $noAdvance ? ($loaded['service_costs'] ?? $this->serviceCosts($packages->modelKeys())) : collect();
        foreach ($requests as $request) {
            $scopePackages = $packages->filter(fn ($p) => $request->scope === 'order' || $p->packageItems->whereIn('order_item_id', $request->item_ids)->isNotEmpty());
            foreach ($scopePackages as $package) {
                $task = $request->tasks->firstWhere('cn_package_id', $package->id);
                if (! $task || ! in_array($task->status, ['completed', 'cancelled'], true)) {
                    $reasons[] = 'Dịch vụ #'.$request->id.' chưa hoàn thành cho kiện #'.$package->id.'.';
                } elseif ($noAdvance && $task->status === 'completed') {
                    $name = $request->price_snapshot['name'] ?? 'dịch vụ đã đăng ký';
                    if ($task->amount_vnd === null) {
                        $dispatchFees[] = 'Kiện #'.$package->id.' chưa xác định phí '.$name.'.';
                    } elseif (! $sourceAmounts->has($task->id) || (int) $sourceAmounts->get($task->id) !== (int) $task->amount_vnd) {
                        $dispatchFees[] = 'Kiện #'.$package->id.' cần đối chiếu nguồn phí '.$name.' trước khi gom lô.';
                    }
                }
            }
        }
        $measurements = $loaded['measurements'] ?? CnPackageMeasurement::whereIn('cn_package_id', $packages->modelKeys())->orderBy('id')->get()->groupBy('cn_package_id');
        $assembly = app(ConsignmentAssembly::class)->inspect($order, $packages, $verifications, $requests, $measurements, $loaded);
        if ($assembly['tracking_complete'] < $assembly['tracking_total']) {
            $receivedAll = false;
            $reasons[] = sprintf('Còn %d vận đơn chưa nhận đủ theo từng SKU.', $assembly['tracking_total'] - $assembly['tracking_complete']);
        }
        if ($assembly['incident']) {
            $receivedAll = false;
            $reasons[] = 'Có sự cố hàng hóa đang cần đối chiếu.';
        }
        foreach ($packages as $package) {
            $history = $measurements->get($package->id, collect())->sortBy(fn ($m) => [$m->measured_at->format('Y-m-d H:i:s.u'), $m->stage === 'final' ? 1 : 0, $m->id])->values();
            $final = $history->last(fn ($m) => $m->stage === 'final');
            $latestMeasurementId = $history->last()?->id;
            $unpricedLaterWork = $final && $requests->flatMap->tasks->where('cn_package_id', $package->id)->contains(function ($task) use ($final) {
                if (! $task->completed_at || ! $final->measured_at->lt($task->completed_at)) return false;
                $snapshot = $task->calculation_snapshot ?? [];
                return ($snapshot['price']['rules']['measurement_basis'] ?? null) !== 'final'
                    || (int) ($snapshot['measurement_id'] ?? 0) !== (int) $final->id || empty($snapshot['work_confirmed_at'])
                    || \Carbon\CarbonImmutable::parse($snapshot['work_confirmed_at'])->gt($final->measured_at);
            });
            $parcel = collect($assembly['packages'])->firstWhere('id', $package->id);
            $woodMeasurementMissing = $noAdvance && ($parcel['freight_stage'] ?? null) === 'after_wood'
                && (! ($parcel['after_wood'] ?? null) || ($final && $final->only(['weight_kg', 'length_cm', 'width_cm', 'height_cm'])
                    !== $parcel['after_wood']->only(['weight_kg', 'length_cm', 'width_cm', 'height_cm'])));
            if ($woodMeasurementMissing || ! $final || (int) $final->id !== (int) $latestMeasurementId || $unpricedLaterWork) {
                $reasons[] = 'Kiện #'.$package->id.' chưa cân đo cuối sau dịch vụ.';
            }
        }
        $unfinished = $assembly['package_total'] - $assembly['package_complete'];
        if ($assembly['tracking_total'] && $unfinished) {
            $reasons[] = sprintf('Còn %d kiện chưa hoàn tất xử lý.', $unfinished);
        }
        $assembly['declared_quantity'] = array_sum(array_column($items, 'expected'));
        $assembly['verified_quantity'] = array_sum(array_column($items, 'verified'));
        $assembly['processed'] = $receivedAll && $assembly['package_total'] > 0 && $unfinished === 0;
        $assembly['status'] = match (true) {
            $assembly['incident'] => 'incident', $assembly['processed'] => 'done',
            $receivedAll => 'received', $assembly['package_total'] > 0 => 'assembling', default => 'waiting',
        };

        if (($detail->warehouse_snapshot['finance_hold'] ?? false) === true) {
            $reasons[] = self::HOLD_REASON;
        }

        return ['received_all' => $receivedAll, 'ready_for_dispatch' => $reasons === [] && $dispatchFees === [],
            'ready_for_deposit' => $reasons === [], 'items' => $items, 'assembly' => $assembly,
            'package_ids' => $packages->modelKeys(), 'package_count' => $packages->count(),
            'dispatch_fee_reasons' => array_values(array_unique($dispatchFees)),
            'reasons' => array_values(array_unique([...$reasons, ...$dispatchFees]))];
    }

    public function inspectPage(Collection $orders): array
    {
        if ($orders->isEmpty()) return [];
        $orders->load(['consignmentDetail', 'items' => fn ($q) => $q->orderBy('id'), 'cnPackages.packageItems', 'orderTrackings.trackingItems.orderItem']);
        $packageIds = $orders->flatMap(fn ($order) => $order->cnPackages->modelKeys());
        $costs = $this->serviceCosts($packageIds->all());
        $verified = DB::table('consignment_receipt_verifications')->whereIn('order_id', $orders->modelKeys())->get()->groupBy('order_id');
        $requests = OrderServiceRequest::with('tasks')->whereIn('order_id', $orders->modelKeys())->where('status', '!=', 'cancelled')->get()->groupBy('order_id');
        // The outer keys identify packages; its values are measurement groups, not models.
        $measures = CnPackageMeasurement::whereIn('cn_package_id', $packageIds)->orderBy('id')->get()->groupBy('cn_package_id')->toBase();
        $cases = DB::table('support_cases')->whereIn('order_id', $orders->modelKeys())->whereIn('type', ['cancel', 'cn_warehouse'])->get()->groupBy('order_id');
        $audit = \App\Models\AuditLog::where('action', ConsignmentAssembly::COMPLETED)->where('entity_type', 'CnPackage')
            ->whereIn('entity_id', $packageIds)->orderByDesc('id')->get()->unique('entity_id')->keyBy('entity_id')->toBase();
        $states = [];
        foreach ($orders as $order) {
            if (! $order->consignmentDetail) continue;
            $ids = $order->cnPackages->modelKeys();
            $states[$order->id] = $this->inspect($order, ['detail' => $order->consignmentDetail, 'packages' => $order->cnPackages->sortBy('id')->values(),
                'items' => $order->items->where('quantity', '>', 0), 'verifications' => $verified->get($order->id, collect())->keyBy('cn_package_id'),
                'requests' => $requests->get($order->id, collect()), 'measurements' => $measures->only($ids), 'completion' => $audit->only($ids),
                'trackings' => $order->orderTrackings->filter(fn ($row) => $row->status !== 'cancelled')->sortBy('id')->values(),
                'cases' => $cases->get($order->id, collect()), 'service_costs' => $costs]);
        }
        return $states;
    }

    private function serviceCosts(array $packageIds): \Illuminate\Support\Collection
    {
        return Schema::hasTable('order_service_charge_lines')
            ? DB::table('order_service_charge_lines')->whereIn('cn_package_id', $packageIds)->pluck('amount_vnd', 'service_task_id')
            : collect();
    }

    public function assertWholeScope(Order $order, array $packageIds): void
    {
        $state = $this->inspect($order);
        $expected = array_map('intval', $state['package_ids']);
        $selected = array_values(array_unique(array_map('intval', $packageIds)));
        sort($expected);
        sort($selected);
        abort_unless($expected === $selected && $state['ready_for_deposit'], 422,
            'Đơn ký gửi phải nhận đủ, hoàn tất dịch vụ/cân đo và chọn toàn bộ kiện. '.implode(' ', $state['reasons']));
    }
}
