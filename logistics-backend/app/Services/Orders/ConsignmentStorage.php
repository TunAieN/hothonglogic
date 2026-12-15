<?php

namespace App\Services\Orders;

use App\Models\CnBatch;
use App\Models\Order;
use App\Models\OrderConsignmentDetail;
use App\Models\SupportCase;
use App\Models\VnPackage;
use App\Models\User;
use App\Services\Finance\FinancialCommandService;
use App\Services\Support\SupportCaseService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ConsignmentStorage
{
    public function policySnapshot(): array
    {
        $result = [];
        foreach (['cn', 'vn'] as $site) {
            $policy = config('consignment.storage.'.$site, []);
            if (filled($policy['version'] ?? null) && filter_var($policy['free_days'] ?? null, FILTER_VALIDATE_INT) !== false && (int) $policy['free_days'] >= 0) {
                $result[$site] = ['version' => $policy['version'], 'free_days' => (int) $policy['free_days'],
                    'warning_days' => max(0, (int) ($policy['warning_days'] ?? 0)), 'fee_policy' => $this->publishedFee($site)];
            }
        }
        return $result;
    }

    public function consentHash(array $policies): ?string
    {
        return collect($policies)->contains(fn ($policy) => isset($policy['fee_policy']))
            ? FinancialCommandService::hash($policies) : null;
    }

    private function publishedFee(string $site): ?array
    {
        $fee = config('consignment.storage_fee.'.$site, []);
        $daily = filter_var($fee['daily_vnd'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000000]]);
        $days = filter_var($fee['max_billable_days'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
        $version = $fee['version'] ?? null;
        if (($fee['published'] ?? false) !== true || ! is_string($version) || trim($version) === '' || strlen($version) > 80
            || $daily === false || $days === false) return null;

        return ['version' => $version, 'daily_vnd' => $daily, 'max_billable_days' => $days,
            'cutoff' => $site === 'cn' ? 'actual_handover' : 'first_active_settlement'];
    }

    public function inspect(Order $order): array
    {
        $detail = OrderConsignmentDetail::where('order_id', $order->id)->firstOrFail();
        $policies = $detail->warehouse_snapshot['storage_policies'] ?? [];
        $accepted = $this->consentHash($policies);
        if ($accepted === null || ! hash_equals($accepted, (string) ($detail->warehouse_snapshot['storage_fee_consent_hash'] ?? ''))) {
            foreach ($policies as &$policy) $policy['fee_policy'] = null;
            unset($policy);
        }
        $packages = $order->cnPackages()->with(['batchPackages.batch', 'vnPackages.paymentVoucher'])->orderBy('id')->get();
        $rows = [];
        foreach ($packages as $package) {
            $departed = $package->batchPackages->pluck('batch')->filter(fn ($batch) => $batch
                && in_array($batch->status, [CnBatch::STATUS_EXPORTING, CnBatch::STATUS_ARRIVED_VN, CnBatch::STATUS_COMPLETED], true))
                ->pluck('handed_over_at')->filter()->min();
            if ($package->received_at) $rows[] = $this->row($package->id, 'cn', $package->received_at, $departed, $policies['cn'] ?? null);
            foreach ($package->vnPackages as $vn) {
                if (! $vn->received_at) continue;
                $closed = in_array($vn->delivery_status, ['delivered', 'completed', 'handed_over'], true);
                $voucher = $vn->paymentVoucher;
                $cutoff = $voucher && ! $voucher->cancelled_at ? $voucher->created_at : null;
                $rows[] = $this->row($package->id, 'vn', $vn->received_at, $closed ? $vn->updated_at : null,
                    $policies['vn'] ?? null, $vn->id, $cutoff);
            }
        }
        return $rows;
    }

    public function settlementLines(Collection $packages): array
    {
        $orders = $packages->map(fn (VnPackage $package) => $package->cnPackage?->order)
            ->filter(fn (?Order $order) => $order?->service_order_kind === 'consignment')->unique('id');
        $lines = [];
        foreach ($orders->sortBy('id') as $order) {
            $selected = $packages->filter(fn (VnPackage $package) => (int) $package->cnPackage?->order_id === $order->id)->keyBy('cn_package_id');
            foreach ($this->inspect($order) as $row) {
                $package = $selected->get($row['cn_package_id']);
                if (! $package || ! $row['fee_vnd']) continue;
                if ($row['site'] === 'cn') {
                    abort_unless($row['state'] === 'departed', 409, 'Chưa xác nhận giờ bàn giao kiện khỏi kho Trung Quốc.');
                } elseif ($row['vn_package_id'] !== $package->id) {
                    continue;
                }
                $lines[] = ['order_id' => $order->id, 'cn_package_id' => $row['cn_package_id'], 'vn_package_id' => $package->id,
                    'site' => $row['site'], 'billable_days' => $row['billable_days'], 'amount_vnd' => $row['fee_vnd'],
                    'calculated_through' => $row['fee_calculated_through'], 'policy' => $row['policy']['fee_policy']];
            }
        }
        return $lines;
    }

    private function row(int $packageId, string $site, Carbon $received, ?Carbon $ended, ?array $policy, ?int $vnPackageId = null, ?Carbon $cutoff = null): array
    {
        $timezone = config('app.business_timezone', 'Asia/Bangkok');
        $start = $received->copy()->setTimezone($timezone)->startOfDay();
        $at = ($ended ?? now())->copy()->setTimezone($timezone)->startOfDay();
        $days = max(0, (int) $start->diffInDays($at, false));
        $until = $policy ? $start->copy()->addDays($policy['free_days']) : null;
        $state = $ended ? 'departed' : (! $until ? 'unconfigured' : ($at->gt($until) ? 'overdue' : ($at->gte($until->copy()->subDays($policy['warning_days'])) ? 'due_soon' : 'free')));
        $fee = $policy['fee_policy'] ?? null;
        $feeAt = $cutoff ? $cutoff->copy()->setTimezone($timezone)->startOfDay() : $at;
        $billable = $fee ? min($fee['max_billable_days'], max(0, (int) $until->diffInDays($feeAt, false))) : 0;
        return ['cn_package_id' => $packageId, 'vn_package_id' => $vnPackageId, 'site' => $site, 'received_at' => $received->toISOString(),
            'storage_days' => $days, 'free_until' => $until?->toDateString(), 'state' => $state, 'policy' => $policy,
            'billable_days' => $billable, 'fee_vnd' => $fee ? $billable * $fee['daily_vnd'] : null,
            'fee_calculated_through' => $fee ? $feeAt->toDateString() : null,
            'fee_notice' => $fee ? 'Áp dụng chính sách lưu kho đã chấp thuận. Khoản phí chốt trên phiếu quyết toán.'
                : 'Chưa có chính sách phí lưu kho đã được khách chấp thuận; không tự động thu phí.'];
    }

    public function remind(Order $order, User $actor): array
    {
        \App\Support\BusinessWriteGuard::assertEnabled(__METHOD__);
        app(\App\Services\Auth\PermissionService::class)->authorize($actor, 'orders.read');
        return DB::transaction(function () use ($order, $actor) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            $detail = OrderConsignmentDetail::where('order_id', $order->id)->firstOrFail();
            ConsignmentAccess::staff($actor->id, 'orders.read', (int) $detail->cn_warehouse_id);
            $rows = $this->inspect($order);
            foreach ($rows as $row) {
                if (! in_array($row['state'], ['due_soon', 'overdue'], true)) continue;
                $key = 'storage:'.$row['site'].':'.$row['cn_package_id'].':'.$row['free_until'].':'.$row['state'];
                app(ConsignmentNotifications::class)->send($order, $key, $row['state'] === 'overdue' ? 'Hàng đã quá thời gian lưu kho miễn phí' : 'Hàng sắp hết thời gian lưu kho miễn phí',
                    'Kiện #'.$row['cn_package_id'].' tại kho '.($row['site'] === 'cn' ? 'Trung Quốc' : 'Việt Nam').', miễn phí đến '.$row['free_until'].'. Liên hệ CSKH để thống nhất phương án.', $row);
                if ($row['state'] === 'overdue') {
                    app(\App\Services\Auth\PermissionService::class)->authorize($actor, 'support_cases.create');
                    app(\App\Services\Support\SupportCaseService::class)->create(['type' => 'support', 'category' => 'consultation',
                        'title' => 'Liên hệ khách về hàng lưu kho quá hạn '.$order->order_code,
                        'description' => 'Kiện #'.$row['cn_package_id'].' đã quá thời gian miễn phí tại kho '.$row['site'].'. Cần ghi lịch sử liên hệ, xác minh chi phí và phương án có thẩm quyền; không tự thanh lý hoặc tịch thu cọc.',
                        'priority' => 'normal', 'order_id' => $order->id, 'source_key' => 'consignment:'.$order->id.':'.$key,
                        'idempotency_key' => (string) Str::uuid()], $actor, $order->customer_id, null);
                }
            }
            return $rows;
        }, 3);
    }

    public function reportUnclaimed(int $orderId, User $actor, array $input): array
    {
        \App\Support\BusinessWriteGuard::assertEnabled(__METHOD__);
        return DB::transaction(function () use ($orderId, $actor, $input) {
            $order = Order::where('service_order_kind', 'consignment')->lockForUpdate()->findOrFail($orderId);
            $detail = OrderConsignmentDetail::where('order_id', $orderId)->firstOrFail();
            ConsignmentAccess::staff($actor->id, 'support_cases.create', (int) $detail->cn_warehouse_id);
            ConsignmentAccess::staff($actor->id, 'cn_packages.read', (int) $detail->cn_warehouse_id);
            if ($input['site'] === 'vn') app(\App\Services\Auth\PermissionService::class)->authorize($actor, 'vn_warehouse.read');
            $key = 'consignment:'.$orderId.':unclaimed:'.$input['site'].':'.($input['vn_package_id'] ?? $input['cn_package_id']);
            $prior = SupportCase::where('source_key', $key)->lockForUpdate()->first();
            $hash = FinancialCommandService::hash($input);
            if ($prior && ($event = $prior->actions()->where('action', 'storage_contact_logged')
                ->where('data->idempotency_key', $input['idempotency_key'])->first())) {
                abort_unless($event->user_id === $actor->id && $event->data['hash'] === $hash, 409, 'Mã yêu cầu đã dùng cho nội dung khác.');
                return $prior->only(['id', 'code', 'status']);
            }
            $row = collect($this->inspect($order))->first(fn ($row) => $row['site'] === $input['site']
                && $row['cn_package_id'] === (int) $input['cn_package_id']
                && $row['vn_package_id'] === (isset($input['vn_package_id']) ? (int) $input['vn_package_id'] : null));
            abort_unless($row && $row['state'] === 'overdue', 422, 'Chỉ ghi nhận kiện đang lưu kho quá hạn thuộc đúng đơn.');
            abort_if(Carbon::parse($input['contacted_at'])->lt(Carbon::parse($row['received_at'])),
                422, 'Thời điểm liên hệ phải sau khi tiếp nhận kiện.');
            $cases = app(SupportCaseService::class);
            $case = $prior ?? $cases->create(['type' => 'support', 'category' => 'consultation',
                'title' => 'Rà soát kiện chưa được nhận của '.$order->order_code,
                'description' => 'Kiện #'.$row['cn_package_id'].' đã quá hạn lưu kho. CSKH cần xác minh liên hệ, nghĩa vụ và phương án có thẩm quyền.',
                'priority' => 'normal', 'order_id' => $orderId, 'source_key' => $key, 'idempotency_key' => (string) Str::uuid()],
                $actor, $order->customer_id, null);
            abort_if(in_array($case->status, ['closed', 'resolved', 'rejected'], true), 409, 'Hồ sơ đã kết thúc. Xem lại bằng quyền xử lý hồ sơ.');
            $cases->record($case, 'storage_contact_logged', ['site' => $row['site'], 'cn_package_id' => $row['cn_package_id'],
                'vn_package_id' => $row['vn_package_id'], 'contacted_at' => $input['contacted_at'], 'channel' => $input['channel'],
                'outcome' => $input['outcome'], 'note' => $input['note'], 'quoted_storage_fee_vnd' => $row['fee_vnd'],
                'shipping_deposit_voucher_id' => $detail->shipping_deposit_voucher_id,
                'idempotency_key' => $input['idempotency_key'], 'hash' => $hash], $actor->id, null, true);
            return $case->only(['id', 'code', 'status']);
        }, 3);
    }
}
