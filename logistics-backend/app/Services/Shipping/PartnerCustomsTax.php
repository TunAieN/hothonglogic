<?php

namespace App\Services\Shipping;

use App\Models\{AuditLog, CnBatch, User};
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class PartnerCustomsTax
{
    public function view(CnBatch $batch): array
    {
        $official = $this->official($batch);
        $history = DB::table('partner_customs_tax_entries as entry')
            ->leftJoin('users as actor', 'actor.id', '=', 'entry.recorded_by')
            ->where('entry.cn_batch_id', $batch->id)->orderByDesc('entry.occurred_at')->orderByDesc('entry.id')
            ->get(['entry.id', 'entry.kind', 'entry.amount_vnd', 'entry.reference', 'entry.note', 'entry.occurred_at', 'entry.created_at', 'actor.name as actor']);
        $advance = (int) $history->where('kind', 'advance')->sum('amount_vnd');
        $settled = (int) $history->where('kind', 'settlement')->sum('amount_vnd');

        return ['batch_id' => $batch->id, 'batch_code' => $batch->batch_code,
            'partner' => $batch->logistics_partner_id ? DB::table('logistics_partners')->where('id', $batch->logistics_partner_id)->value('name') : null,
            'official' => $official, 'advanced_vnd' => $advance, 'settled_vnd' => $settled, 'payable_vnd' => $advance - $settled,
            'status' => match (true) {
                ! $official => 'unconfirmed', ! $advance => 'no_advance', ! $settled => 'outstanding',
                $settled < $advance => 'partial', default => 'settled',
            }, 'history' => $history];
    }

    public function record(CnBatch $batch, User $actor, array $data): void
    {
        $time = CarbonImmutable::parse($data['occurred_at'])->utc();
        abort_if($time->isFuture(), 422, 'Thời gian chứng từ không được ở tương lai.');
        $kind = $data['kind'];
        $amount = (int) $data['amount_vnd'];
        $reference = mb_strtoupper(trim($data['reference']));
        $note = trim($data['note'] ?? '') ?: null;
        $hash = hash('sha256', json_encode([$batch->id, $actor->id, $kind, $amount, $time->toISOString(), $reference, $note], JSON_THROW_ON_ERROR));
        abort_if($amount <= 0 || $reference === '', 422, 'Cần số tiền dương và mã chứng từ.');

        try {
            DB::transaction(function () use ($batch, $actor, $data, $time, $kind, $amount, $reference, $note, $hash) {
                $batch = CnBatch::query()->lockForUpdate()->findOrFail($batch->id);
                $entries = DB::table('partner_customs_tax_entries');
                $old = (clone $entries)->where('request_key', $data['request_key'])->first();
                if ($old) {
                    abort_unless(hash_equals($old->request_hash, $hash), 409, 'Khóa yêu cầu đã dùng cho dữ liệu khác.');
                    return;
                }
                $official = $this->official($batch);
                abort_unless($official && $batch->logistics_partner_id && $batch->status !== 'cancelled', 409,
                    'Cần lô có đối tác và hồ sơ thuế đã xác nhận.');
                $rows = (clone $entries)->where('cn_batch_id', $batch->id)->orderBy('occurred_at')->orderBy('id')->get();
                abort_if($rows->contains(fn ($row) => (int) $row->partner_id !== (int) $batch->logistics_partner_id), 409,
                    'Đối tác đã thay đổi so với lịch sử đối soát.');
                $advanced = (int) $rows->where('kind', 'advance')->sum('amount_vnd');
                $settled = (int) $rows->where('kind', 'settlement')->sum('amount_vnd');
                if ($kind === 'advance') {
                    abort_if($amount > (int) $official['total_vnd'] - $advanced, 422, 'Khoản ứng vượt nghĩa vụ thuế đã xác nhận.');
                } else {
                    // A late-recorded settlement must fit the balance at every later ledger entry as well.
                    $instant = $time->format('Y-m-d H:i:s');
                    $available = $rows->where('occurred_at', '<=', $instant)->sum(fn ($row) => $row->kind === 'advance' ? $row->amount_vnd : -$row->amount_vnd);
                    $minimum = $available;
                    foreach ($rows->where('occurred_at', '>', $instant) as $row) {
                        $available += $row->kind === 'advance' ? $row->amount_vnd : -$row->amount_vnd;
                        $minimum = min($minimum, $available);
                    }
                    abort_if($amount > $minimum, 422, 'Quyết toán vượt số phải trả theo ngày chứng từ.');
                }
                $id = $entries->insertGetId(['cn_batch_id' => $batch->id, 'partner_id' => $batch->logistics_partner_id,
                    'customs_record_id' => $official['record_id'], 'recorded_by' => $actor->id, 'kind' => $kind, 'amount_vnd' => $amount,
                    'occurred_at' => $time, 'reference' => $reference, 'note' => $note, 'request_key' => $data['request_key'],
                    'request_hash' => $hash, 'created_at' => now()]);
                AuditLog::create(['entity_type' => 'PartnerCustomsTaxEntry', 'entity_id' => $id, 'user_id' => $actor->id,
                    'action' => 'partner_customs_tax_'.$kind, 'created_at' => now(),
                    'before_data' => ['advanced_vnd' => $advanced, 'settled_vnd' => $settled],
                    'after_data' => ['batch_id' => $batch->id, 'amount_vnd' => $amount, 'reference' => $reference,
                        'occurred_at' => $time->toISOString()]]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $exact = DB::table('partner_customs_tax_entries')->where('request_key', $data['request_key'])->value('request_hash');
            abort_unless($exact && hash_equals($exact, $hash), 409, 'Chứng từ hoặc khóa yêu cầu đã được ghi nhận.');
        }
    }

    private function official(CnBatch $batch): ?array
    {
        $row = DB::table('batch_customs_tax_calculations as calc')->join('batch_customs_records as record', 'record.id', '=', 'calc.customs_record_id')
            ->where('calc.cn_batch_id', $batch->id)->where('calc.status', 'confirmed')->where('record.direction', 'import')
            ->first(['record.id', 'record.reference', 'calc.confirmed_at', 'calc.totals']);
        if (! $row) return null;
        $tax = json_decode($row->totals, true, flags: JSON_THROW_ON_ERROR)['batch'];

        return ['record_id' => $row->id, 'reference' => $row->reference, 'confirmed_at' => $row->confirmed_at,
            'duty_vnd' => (string) $tax['duty'], 'vat_vnd' => (string) $tax['vat'], 'total_vnd' => (string) $tax['total']];
    }
}
