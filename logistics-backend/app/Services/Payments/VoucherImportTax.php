<?php

namespace App\Services\Payments;

use App\Models\{PaymentVoucher, PaymentVoucherItem};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Schema};

final class VoucherImportTax
{
    public const DUTY = 'import_duty';
    public const VAT = 'import_vat';
    public const TYPES = [self::DUTY, self::VAT];
    public const MAX_VOUCHER_VND = 9_999_999_999_999;
    private const ALLOCATIONS = 'voucher_customs_tax_allocations';

    public function eligibility(Collection $packages): array
    {
        return array_map(fn ($row) => array_diff_key($row, ['lines' => true]), $this->assess($packages));
    }

    public function quote(Collection $packages, int $customer, bool $reserve): array
    {
        $lines = [];
        foreach ($this->assess($packages, $customer, $reserve) as $row) {
            if (! $row['eligible']) {
                throw new \App\Exceptions\VoucherTaxEligibilityException($row['reason'], $row['message']);
            }
            foreach ($row['lines'] as $line) {
                if (isset($lines[$line['tax_item_id']])) {
                    throw new \App\Exceptions\VoucherTaxEligibilityException('duplicate_tax_line', 'Các vận đơn đã chọn tham chiếu trùng cùng dòng thuế.');
                }
                $lines[$line['tax_item_id']] = $line;
            }
        }
        ksort($lines);

        return array_values($lines);
    }

    private function assess(Collection $packages, ?int $customer = null, bool $reserve = false): array
    {
        (new \Illuminate\Database\Eloquent\Collection($packages->all()))->loadMissing($customer === null ? ['receipt', 'cnPackage.order'] : ['receipt']);
        $batchOf = fn ($package) => $package->cn_batch_id ?: $package->receipt?->cn_batch_id;
        $batchIds = $packages->map($batchOf)->filter()->unique();
        $rows = [];
        $batches = collect();
        $calculations = collect();
        $sources = collect();
        $actual = collect();
        $reserved = collect();
        $previous = collect();
        $canAllocate = false;
        if ($batchIds->isNotEmpty()) {
            $batchQuery = DB::table('cn_batches')->whereIn('id', $batchIds)->orderBy('id');
            $batches = ($reserve ? $batchQuery->lockForUpdate() : $batchQuery)->get()->keyBy('id');
            if (Schema::hasTable('batch_customs_tax_calculations')) {
                $query = DB::table('batch_customs_tax_calculations')->whereIn('cn_batch_id', $batchIds)->orderBy('id');
                $calculations = ($reserve ? $query->lockForUpdate() : $query)->get()->keyBy('cn_batch_id');
            }
            $confirmed = $calculations->where('status', 'confirmed');
            if ($confirmed->isNotEmpty() && ($canAllocate = Schema::hasTable(self::ALLOCATIONS))) {
                $taxQuery = DB::table('batch_customs_tax_items')->whereIn('calculation_id', $confirmed->pluck('id'))->orderBy('id');
                $taxRows = ($reserve ? $taxQuery->lockForUpdate() : $taxQuery)->get();
                foreach ($taxRows as $row) {
                    $row->saved = json_decode((string) $row->goods_snapshot, true);
                }
                $sources = $taxRows->groupBy(['calculation_id', fn ($row) => (int) ($row->saved['package_id'] ?? 0)]);
                $cnIds = $packages->filter(fn ($p) => $confirmed->has($batchOf($p)))->pluck('cn_package_id')->filter()->unique();
                $goodsQuery = DB::table('cn_package_items as item')->join('order_items as product', 'product.id', '=', 'item.order_item_id')
                    ->join('orders as sale', 'sale.id', '=', 'product.order_id')->whereIn('item.cn_package_id', $cnIds)
                    ->select('item.id', 'item.cn_package_id', 'item.order_item_id', 'item.quantity', 'sale.id as order_id', 'sale.customer_id');
                $actual = ($reserve ? $goodsQuery->lockForUpdate() : $goodsQuery)->get()->groupBy('cn_package_id');
                $reservationQuery = DB::table(self::ALLOCATIONS)->whereIn('reserved_tax_item_id', $taxRows->pluck('id'))->orderBy('id');
                $reserved = ($reserve ? $reservationQuery->lockForUpdate() : $reservationQuery)->pluck('reserved_tax_item_id')->flip();
                $priorQuery = DB::table('payment_voucher_packages as package')->join('payment_vouchers as voucher', 'voucher.id', '=', 'package.payment_voucher_id')
                    ->join('vn_packages as warehouse', 'warehouse.id', '=', 'package.vn_package_id')->whereIn('warehouse.cn_package_id', $cnIds)
                    ->whereNull('voucher.cancelled_at')->where('voucher.status', '!=', PaymentVoucher::STATUS_CANCELLED);
                $previous = ($reserve ? $priorQuery->lockForUpdate() : $priorQuery)->pluck('warehouse.cn_package_id')->flip();
            }
        }
        foreach ($packages as $package) {
            $batchId = $batchOf($package);
            $batch = $batches->get($batchId);
            $tax = $calculations->get($batchId);
            $prefix = 'Vận đơn '.$package->tracking_number_snapshot.($batch ? ' thuộc lô '.$batch->batch_code : '');
            $base = ['package_id' => $package->id, 'batch_id' => $batch?->id, 'state' => 'not_applicable',
                'eligible' => true, 'reason' => null, 'message' => null, 'lines' => []];
            if ($tax?->status !== 'confirmed') {
                $rows[$package->id] = $batch?->tax_confirmation_required
                    ? $this->blocked($base, $tax ? 'draft' : 'awaiting', 'tax_unconfirmed', $prefix.' chưa được xác nhận thuế nhập khẩu. Vui lòng hoàn tất đối chiếu thuế trước khi lập phiếu thanh toán.')
                    : $base;
                continue;
            }
            if (! $package->cn_package_id && ! $batch?->tax_confirmation_required) {
                $rows[$package->id] = $base;
                continue;
            }
            $base['state'] = $tax->tax_obligation === 'no_tax' ? 'no_tax' : 'confirmed';
            $goods = $actual->get($package->cn_package_id, collect())->keyBy('id');
            $lines = [];
            $reason = $canAllocate ? null : 'allocation_unavailable';
            $owner = $customer ?? (int) $package->cnPackage?->order?->customer_id;
            foreach ($sources->get($tax->id, collect())->get($package->cn_package_id, []) as $row) {
                $saved = $row->saved;
                $current = $goods->get($row->allocation_key);
                if (! $current || (int) $row->cn_package_item_id !== (int) $current->id
                    || (int) ($saved['quantity'] ?? 0) !== (int) $current->quantity
                    || (int) ($saved['product_id'] ?? 0) !== (int) $current->order_item_id
                    || (int) ($saved['order_id'] ?? 0) !== (int) $current->order_id
                    || (int) ($saved['customer_id'] ?? 0) !== $owner || (int) $current->customer_id !== $owner
                    || $row->duty === null || $row->vat === null || $row->unsupported
                    || $row->duty < 0 || $row->vat < 0 || $row->duty > self::MAX_VOUCHER_VND || $row->vat > self::MAX_VOUCHER_VND) {
                    $reason = 'invalid_tax_allocation';
                    break;
                }
                if ($reserved->has($row->id) || $previous->has($current->cn_package_id)) {
                    $reason = 'tax_already_vouchered';
                    break;
                }
                $lines[] = ['tax_item_id' => $row->id, 'calculation_id' => $tax->id,
                    'customs_record_id' => $tax->customs_record_id, 'batch_id' => $batch->id, 'batch_code' => $batch->batch_code,
                    'allocation_id' => $current->id, 'cn_package_id' => $current->cn_package_id, 'vn_package_id' => $package->id,
                    'order_id' => (int) $current->order_id, 'order_item_id' => (int) $current->order_item_id,
                    'customer_id' => $owner, 'quantity' => (int) $current->quantity, 'tracking' => $package->tracking_number_snapshot,
                    'duty' => (int) $row->duty, 'vat' => (int) $row->vat];
            }
            if ($lines === [] || count($lines) !== $goods->count()) {
                $reason ??= 'missing_tax_allocation';
            }
            $rows[$package->id] = $reason
                ? $this->blocked($base, $base['state'], $reason, $reason === 'tax_already_vouchered'
                    ? $prefix.' đã có dòng thuế trên phiếu thanh toán. Vui lòng kiểm tra phiếu hiện hành.'
                    : $prefix.' chưa có phân bổ thuế hợp lệ. Vui lòng đối soát trước khi lập phiếu thanh toán.')
                : array_replace($base, ['lines' => $lines]);
        }

        return $rows;
    }

    private function blocked(array $base, string $state, string $reason, string $message): array
    {
        return array_replace($base, ['state' => $state, 'eligible' => false, 'reason' => $reason, 'message' => $message]);
    }


    public function allocate(PaymentVoucher $voucher, array $lines): void
    {
        foreach ($lines as $line) {
            $ids = [];
            foreach ([self::DUTY => ['duty', 'Thuế nhập khẩu'], self::VAT => ['vat', 'VAT nhập khẩu']] as $type => [$key, $label]) {
                $item = $voucher->items()->create(['item_type' => $type, 'quantity' => 1, 'description' => $label.' · '.$line['batch_code'].' · '.$line['tracking'],
                    'unit_price' => $line[$key], 'amount' => $line[$key], 'reference_type' => 'BatchCustomsTaxItem',
                    'reference_id' => $line['tax_item_id'], 'metadata' => $line]);
                $ids[$key] = $item->id;
            }
            DB::table(self::ALLOCATIONS)->insert(['payment_voucher_id' => $voucher->id, 'tax_item_id' => $line['tax_item_id'],
                'duty_item_id' => $ids['duty'], 'vat_item_id' => $ids['vat'], 'created_at' => now()]);
        }
    }

    public function release(PaymentVoucher $voucher): void
    {
        if (Schema::hasTable(self::ALLOCATIONS)) {
            DB::table(self::ALLOCATIONS)->where('payment_voucher_id', $voucher->id)->whereNull('released_at')->update(['released_at' => now()]);
        }
    }
}
