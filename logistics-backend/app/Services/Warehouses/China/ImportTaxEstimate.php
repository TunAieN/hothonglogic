<?php

namespace App\Services\Warehouses\China;

use App\Models\{AuditLog, CnBatch, User};
use Brick\Math\{BigDecimal, RoundingMode};
use Illuminate\Support\Facades\DB;

final class ImportTaxEstimate
{
    public const OBLIGATIONS = ['fulfilled', 'no_tax', 'other_eligibility'];

    private const TABLE = 'batch_customs_tax_calculations';
    private const ITEMS = 'batch_customs_tax_items';
    private const ELIGIBLE = ['import_customs_processing', 'import_customs_cleared', 'vn_warehouse_in_transit'];

    public static function eligible(CnBatch $batch): bool
    {
        return in_array($batch->journey_status, self::ELIGIBLE, true)
            && in_array($batch->status, ['exporting', 'arrived_vn', 'completed'], true);
    }

    public static function amounts(array $input): ?array
    {
        if (($input['unsupported'] ?? false) || ! isset($input['customs_value'], $input['duty_rate'], $input['vat_rate'])) {
            return null;
        }
        $value = BigDecimal::of($input['customs_value']);
        $tax = static fn (BigDecimal $base, string $rate) => $base->multipliedBy($rate)
            ->dividedBy(100, 0, RoundingMode::HALF_UP);
        $duty = $tax($value, $input['duty_rate']);
        $vatBase = $value->plus($duty);
        $vat = $tax($vatBase, $input['vat_rate']);
        return ['customs_value' => (string) $value, 'duty' => (string) $duty, 'vat_base' => (string) $vatBase,
            'vat' => (string) $vat, 'total' => (string) $duty->plus($vat)];
    }

    private function cargo(CnBatch $batch, bool $lock = false): array
    {
        $packages = DB::table('cn_batch_packages as bp')->join('cn_packages as p', 'p.id', '=', 'bp.cn_package_id')
            ->where('bp.cn_batch_id', $batch->id)->orderBy('p.id')->select('p.id', 'p.tracking_number');
        $packages = ($lock ? $packages->lockForUpdate() : $packages)->get();
        $items = DB::table('cn_package_items as pi')->whereIn('pi.cn_package_id', $packages->pluck('id'))
            ->join('order_items as i', 'i.id', '=', 'pi.order_item_id')
            ->join('orders as o', 'o.id', '=', 'i.order_id')
            ->join('customers as c', 'c.id', '=', 'o.customer_id')
            ->leftJoin('consignment_item_declarations as d', function ($join) {
                $join->on('d.order_item_id', '=', 'i.id')->on('d.order_id', '=', 'o.id');
            })->orderBy('pi.id')->select([
                'pi.id', 'pi.quantity', 'pi.cn_package_id as package_id', 'i.id as product_id',
                'i.quantity as ordered_quantity', 'i.product_name', 'i.product_image', 'i.size', 'i.color',
                'i.unit_price_vnd', 'i.price_cny', 'i.note as item_note', 'i.product_link', 'o.id as order_id', 'o.order_code', 'o.service_order_kind',
                'c.id as customer_id', 'c.code as customer_code', 'c.name as customer_name',
                'd.declared_value', 'd.declared_currency', 'd.attributes',
            ]);
        $items = ($lock ? $items->lockForUpdate() : $items)->get();
        $byPackage = $items->groupBy('package_id');
        $rows = [];
        $display = [];
        $allocationPrior = [];
        $cumulative = [];
        foreach (DB::table('cn_package_items')->whereIn('order_item_id', $items->where('service_order_kind', 'consignment')->pluck('product_id'))
            ->orderBy('id')->get(['id', 'order_item_id', 'quantity']) as $part) {
            $allocationPrior[$part->id] = $cumulative[$part->order_item_id] ?? 0;
            $cumulative[$part->order_item_id] = $allocationPrior[$part->id] + max(0, (int) $part->quantity);
        }
        $warnings = [];
        foreach ($packages as $package) {
            $allocations = $byPackage->get($package->id, collect());
            if ($allocations->isEmpty() || $allocations->contains(fn ($item) => $item->quantity <= 0)) {
                $warnings[] = $package->tracking_number ?: '#'.$package->id;
            }
            foreach ($allocations as $item) {
                if ($item->quantity <= 0) continue;
                $row = (array) $item;
                $attributes = json_decode($item->attributes ?? '{}', true) ?: [];
                $note = \App\Services\Orders\ShopSourceSnapshot::humanNote($item->item_note, $item->product_link);
                preg_match('/^SKU nguồn: ([^\r\n]+)$/mu', $note ?? '', $sku);
                preg_match('/^Phân loại: ([^\r\n]+)$/mu', $note ?? '', $variant);
                unset($row['attributes'], $row['item_note'], $row['product_link']);
                $row['sku'] = $attributes['sku'] ?? ($sku[1] ?? null);
                $row['category'] = $attributes['category'] ?? ($variant[1] ?? null);
                $row['tracking_number'] = $package->tracking_number;
                $row['kind'] = $item->service_order_kind === 'consignment' ? 'consignment' : 'purchase';
                $row['goods_value'] = $row['kind'] === 'purchase' && $item->unit_price_vnd !== null
                    ? (string) BigDecimal::of($item->unit_price_vnd)->multipliedBy($item->quantity) : null;
                $row['goods_value_cny'] = $row['kind'] === 'purchase' && $item->price_cny !== null
                    ? (string) BigDecimal::of($item->price_cny)->multipliedBy($item->quantity)->stripTrailingZeros() : null;
                $rows[] = $row;
                $display[] = $row['kind'] === 'consignment' ? $row + \App\Services\Orders\ConsignmentDeclaredMoney::project(
                    $item, $attributes, (int) $item->ordered_quantity, (int) $item->quantity, $allocationPrior[$item->id] ?? 0) : $row;
            }
        }
        $token = hash('sha256', json_encode([$rows, $warnings], JSON_THROW_ON_ERROR));
        return ['goods' => $rows, 'display_goods' => $display, 'warnings' => $warnings, 'cargo_token' => $token];
    }

    private function importRecord(CnBatch $batch): ?object
    {
        $records = DB::table('batch_customs_records')->where('cn_batch_id', $batch->id)->where('direction', 'import')->limit(2)->get();
        return $records->count() === 1 ? $records->first() : null;
    }

    public function view(CnBatch $batch): array
    {
        return DB::transaction(function () use ($batch) {
            $batch = CnBatch::whereKey($batch->id)->sharedLock()->firstOrFail();
            $estimate = DB::table(self::TABLE)->where('cn_batch_id', $batch->id)->first();
            $saved = $estimate
                ? DB::table(self::ITEMS)->where('calculation_id', $estimate->id)->orderBy('allocation_key')->get()->map(function ($row) {
                    return [
                        'id' => $row->allocation_key, 'snapshot' => json_decode($row->goods_snapshot, true, 512, JSON_THROW_ON_ERROR),
                        'customs_value' => $row->customs_value, 'duty_rate' => $row->duty_rate, 'vat_rate' => $row->vat_rate,
                        'unsupported' => (bool) $row->unsupported, 'note' => $row->note,
                        'duty' => $row->duty, 'vat' => $row->vat,
                    ];
                })->all() : [];
            $cargo = $this->cargo($batch);
            $confirmation = null;
            if ($estimate?->status === 'confirmed') {
                $record = DB::table('batch_customs_records')->find($estimate->customs_record_id);
                $confirmation = ['actor' => User::find($estimate->confirmed_by)?->name,
                    'at' => \Illuminate\Support\Carbon::parse($estimate->confirmed_at, 'UTC')->toIso8601String(),
                    'reference' => $record?->reference, 'record_id' => $estimate->customs_record_id,
                    'tax_obligation' => $estimate->tax_obligation];
            }
            $record = $this->importRecord($batch);
            $totals = $estimate ? json_decode($estimate->totals, true, 512, JSON_THROW_ON_ERROR) : null;
            return [
                'entry_method' => $totals['entry_method'] ?? ($estimate ? 'legacy_rates' : null),
                'document_reference' => $record?->reference,
                'customs_record_id' => $record?->id,
                'signoff_blocker' => $record && trim($record->reference ?? '') === ''
                    && ! $batch->partnerEvidences()->where('transport_event_id', $record->event_id)->exists()
                    ? 'Cần bổ sung mã tham chiếu hoặc chứng từ thông quan trước khi xác nhận thuế.' : null,
                'goods' => $cargo['display_goods'], 'warnings' => $cargo['warnings'], 'cargo_token' => $cargo['cargo_token'], 'confirmation' => $confirmation,
                'confirmation_blocker' => $batch->tax_confirmation_required
                    ? $this->confirmationBlocker($estimate, $cargo, array_column($saved, 'snapshot')) : null, 'eligible' => self::eligible($batch), 'version' => (int) ($estimate->version ?? 0),
                'status' => $estimate->status ?? null, 'journey_status' => $batch->journey_status,
                'totals' => $totals,
                'saved' => $saved,
            ];
        });
    }

    public function saveDirect(CnBatch $batch, User $actor, array $input): array
    {
        return $this->save($batch, $actor, $input, true);
    }

    public function save(CnBatch $batch, User $actor, array $input, bool $direct = false): array
    {
        $result = DB::transaction(function () use ($batch, $actor, $input, $direct) {
            $batch = CnBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            abort_unless(self::eligible($batch), 409, 'Lô chưa đủ điều kiện ghi bản tính thuế.');
            $existing = DB::table(self::TABLE)->where('cn_batch_id', $batch->id)->first();
            abort_if($existing?->status === 'confirmed', 409, 'Bản tính thuế đã xác nhận và đã khóa.');
            $hash = hash('sha256', json_encode($direct ? ['entry_method' => 'direct_vnd'] + $input : $input, JSON_THROW_ON_ERROR));
            if ($existing?->request_key === $input['request_key']) {
                abort_unless((int) $existing->updated_by === (int) $actor->id && hash_equals($existing->request_hash, $hash), 409, 'Khóa yêu cầu đã được sử dụng.');
                return ['version' => (int) $existing->version, 'status' => $existing->status];
            }
            abort_unless((int) ($existing->version ?? 0) === $input['version'], 409, 'Bản tính đã thay đổi. Hãy tải lại trước khi lưu.');
            $cargo = $this->cargo($batch, true);
            abort_unless(hash_equals($cargo['cargo_token'], $input['cargo_token']), 409, 'Dữ liệu hàng trong lô đã thay đổi. Hãy tải lại.');
            $goods = collect($cargo['display_goods'])->keyBy('id');
            $submitted = collect($input['items'])->keyBy('id');
            abort_if($submitted->keys()->diff($goods->keys())->isNotEmpty(), 422, 'Có dòng hàng không thuộc lô.');
            $summary = ['batch' => $this->emptyTotal(), 'orders' => [], 'customers' => []];
            if ($direct) $summary['entry_method'] = 'direct_vnd';
            $records = [];
            foreach ($goods as $id => $row) {
                $values = $submitted->get($id, []);
                $amounts = $direct ? $this->directAmounts($values) : self::amounts($values);
                $this->add($summary['batch'], $amounts);
                $summary['orders'][$row['order_id']] ??= $this->emptyTotal();
                $this->add($summary['orders'][$row['order_id']], $amounts);
                $summary['customers'][$row['customer_id']] ??= $this->emptyTotal();
                $this->add($summary['customers'][$row['customer_id']], $amounts);
                $records[] = [
                    'cn_package_item_id' => $id, 'allocation_key' => $id,
                    'goods_snapshot' => json_encode($row, JSON_THROW_ON_ERROR),
                    'customs_value' => $direct ? null : ($values['customs_value'] ?? null),
                    'duty_rate' => $direct ? null : ($values['duty_rate'] ?? null),
                    'vat_rate' => $direct ? null : ($values['vat_rate'] ?? null),
                    'unsupported' => ! $direct && ($values['unsupported'] ?? false),
                    'note' => $values['note'] ?? null, 'duty' => $amounts['duty'] ?? null, 'vat' => $amounts['vat'] ?? null,
                ];
            }
            $complete = $goods->isNotEmpty() && $cargo['warnings'] === [] && $summary['batch']['complete'] === $goods->count();
            $status = $complete ? 'estimated' : 'draft';
            $version = $input['version'] + 1;
            $values = ['status' => $status, 'version' => $version, 'totals' => json_encode($summary, JSON_THROW_ON_ERROR),
                'request_key' => $input['request_key'], 'request_hash' => $hash, 'updated_by' => $actor->id, 'updated_at' => now()];
            if ($existing) {
                $calculation = $existing->id;
                DB::table(self::TABLE)->where('id', $calculation)->update($values);
                DB::table(self::ITEMS)->where('calculation_id', $calculation)->delete();
            } else {
                $calculation = DB::table(self::TABLE)->insertGetId($values + ['cn_batch_id' => $batch->id, 'created_by' => $actor->id, 'created_at' => now()]);
            }
            foreach (array_chunk($records, 200) as $chunk) {
                DB::table(self::ITEMS)->insert(array_map(fn ($record) => $record + ['calculation_id' => $calculation], $chunk));
            }
            AuditLog::create(['user_id' => $actor->id, 'action' => 'cn_batch_tax_estimate_saved', 'entity_type' => CnBatch::class,
                'entity_id' => $batch->id, 'before_data' => $existing ? ['version' => (int) $existing->version, 'status' => $existing->status,
                    'totals' => json_decode($existing->totals, true, 512, JSON_THROW_ON_ERROR)] : [],
                'after_data' => ['version' => $version, 'status' => $status, 'totals' => $summary, 'calculation_id' => $calculation], 'created_at' => now()]);
            return compact('version', 'status');
        });
        return $result;
    }

    private function confirmationBlocker(?object $estimate, array $cargo, array $snapshots): ?string
    {
        if ($estimate?->status === 'confirmed') return 'Bản tính thuế đã được xác nhận.';
        if ($cargo['goods'] === [] || $cargo['warnings'] !== []) {
            return 'Lô thiếu dữ liệu phân bổ sản phẩm. Hoàn tất kiểm item trước khi xác nhận.';
        }
        if ($estimate?->status !== 'estimated') {
            return 'Cần lưu bản tính đầy đủ và xử lý các dòng thuế đặc biệt trước khi xác nhận.';
        }
        $structural = array_map(static fn ($row) => array_diff_key($row,
            array_flip(['unit_cny', 'unit_vnd', 'total_cny', 'total_vnd'])), $snapshots);
        if (array_column($cargo['goods'], null, 'id') != array_column($structural, null, 'id')) {
            return 'Dữ liệu hàng đã thay đổi. Hãy tải lại và cập nhật bản tính thuế.';
        }
        return null;
    }

    public function confirm(CnBatch $batch, User $actor, array $input): void
    {
        DB::transaction(function () use ($batch, $actor, $input) {
            $batch = CnBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            abort_unless(self::eligible($batch), 409, 'Lô chưa đủ điều kiện xác nhận thuế.');
            $record = $this->importRecord($batch);
            abort_unless($record && (int) $record->id === (int) $input['customs_record_id'], 409,
                'Cần hồ sơ thông quan nhập khẩu của lô trước khi xác nhận thuế.');
            $event = $batch->partnerTransportEvents()->where('event_code', 'import_customs_cleared')->find($record->event_id);
            abort_unless($event && in_array($event->source, ['partner_notification', 'partner_tracking', 'customs_document'], true),
                422, 'Cần nguồn xác nhận thông quan thực tế từ đối tác hoặc chứng từ.');
            abort_if(trim($record->reference ?? '') === '' && ! $batch->partnerEvidences()->where('transport_event_id', $event->id)->exists(),
                422, 'Cần bổ sung mã tờ khai, mã tham chiếu hoặc chứng từ để đối chiếu.');
            $this->confirmLocked($batch, $actor, (int) $record->id, $input);
        });
    }

    private function confirmLocked(CnBatch $batch, User $actor, int $record, array $input): void
    {
        $estimate = DB::table(self::TABLE)->where('cn_batch_id', $batch->id)->first();
        $cargo = $this->cargo($batch, true);
        $snapshots = $estimate ? DB::table(self::ITEMS)->where('calculation_id', $estimate->id)->pluck('goods_snapshot')
            ->map(fn ($snapshot) => json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR))->all() : [];
        if ($estimate?->status === 'confirmed') {
            abort_unless((int) $estimate->confirmed_by === (int) $actor->id
                && (int) $estimate->customs_record_id === $record && $estimate->tax_obligation === $input['tax_obligation']
                && DB::table('audit_logs')
                    ->where('action', 'cn_batch_tax_confirmed')->where('entity_type', CnBatch::class)->where('entity_id', $batch->id)
                    ->where('after_data->request_key', $input['request_key'])->where('after_data->request_hash', $input['request_hash'])->exists(),
                409, 'Bản tính thuế đã xác nhận và đã khóa.');
            return;
        }
        $totals = $estimate ? json_decode($estimate->totals, true, 512, JSON_THROW_ON_ERROR) : null;
        if (($totals['entry_method'] ?? null) === 'direct_vnd') {
            $missing = count($cargo['goods']) - (int) $totals['batch']['complete'];
            abort_if($missing > 0, 409, "Còn {$missing} dòng sản phẩm chưa nhập đủ tiền thuế. Vui lòng hoàn thành trước khi xác nhận.");
        }
        $blocker = $this->confirmationBlocker($estimate, $cargo, $snapshots);
        abort_if($blocker !== null, 409, $blocker ?? 'Bản tính chưa sẵn sàng.');
        abort_unless((int) ($input['tax_version'] ?? 0) === (int) $estimate->version
            && hash_equals($cargo['cargo_token'], $input['cargo_token'] ?? ''), 409,
            'Phiên bản hoặc dữ liệu hàng đã đổi. Hãy tải lại bản tính thuế.');
        $obligation = $input['tax_obligation'];
        abort_if($obligation === 'no_tax' && BigDecimal::of($totals['batch']['total'])->isPositive(), 422,
            'Chỉ chọn không phát sinh thuế khi tổng tiền thuế bằng 0.');
        $at = now();
        DB::table(self::TABLE)->where('id', $estimate->id)->update([
            'status' => 'confirmed', 'version' => $estimate->version + 1,
            'customs_record_id' => $record, 'confirmed_by' => $actor->id, 'confirmed_at' => $at,
            'tax_obligation' => $obligation, 'updated_at' => $at,
        ]);
        AuditLog::create(['user_id' => $actor->id, 'action' => 'cn_batch_tax_confirmed', 'entity_type' => CnBatch::class,
            'entity_id' => $batch->id, 'before_data' => ['status' => $estimate->status, 'version' => $estimate->version],
            'after_data' => ['status' => 'confirmed', 'version' => $estimate->version + 1, 'customs_record_id' => $record,
                'tax_obligation' => $obligation, 'totals' => $totals, 'note' => $input['note'] ?? null,
                'request_key' => $input['request_key'], 'request_hash' => $input['request_hash']], 'created_at' => $at]);
    }

    private function directAmounts(array $values): array
    {
        $duty = $values['duty'] ?? null;
        $vat = $values['vat'] ?? null;
        foreach ([$duty, $vat] as $amount) {
            abort_if($amount !== null && (! is_string($amount) || ! preg_match('/\A[0-9]{1,13}\z/', $amount)), 422,
                'Tiền thuế phải là số VND nguyên không âm, tối đa 13 chữ số.');
        }
        return ['duty' => $duty, 'vat' => $vat,
            'total' => $duty === null && $vat === null ? null : (string) BigDecimal::of($duty ?? '0')->plus($vat ?? '0')];
    }

    private function emptyTotal(): array
    {
        return ['customs_value' => null, 'duty' => null, 'vat' => null, 'total' => null, 'lines' => 0, 'complete' => 0];
    }

    private function add(array &$total, ?array $amounts): void
    {
        $total['lines']++;
        if (! $amounts) return;
        if ($amounts['duty'] !== null && $amounts['vat'] !== null) $total['complete']++;
        foreach (['customs_value', 'duty', 'vat', 'total'] as $key) {
            if (! isset($amounts[$key])) continue;
            $total[$key] = (string) BigDecimal::of($total[$key] ?? '0')->plus($amounts[$key]);
        }
    }
}
