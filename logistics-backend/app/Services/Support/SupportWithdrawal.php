<?php

namespace App\Services\Support;

use App\Models\CaseResolution;
use App\Models\CustomerAccount;
use App\Models\SupportCase;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Facades\DB;

class SupportWithdrawal
{
    private const VERIFICATION = ['customer_verification', 'shop_verification', 'warehouse_verification', 'partner_claim', 'damage', 'missing_items', 'missing_package', 'financial_verification'];

    public function state(SupportCase $case): array
    {
        if ($case->status !== 'closed') {
            return ['withdrawn' => false, 'withdrawn_at' => null];
        }
        $event = $case->actions()->where('action', 'customer_withdrawn')->latest('id')->first();
        $reopened = $event ? $case->actions()->where('action', 'reopened')->latest('id')->value('id') : null;
        $withdrawn = $event && (! $reopened || $event->id > $reopened);

        return ['withdrawn' => (bool) $withdrawn, 'withdrawn_at' => $withdrawn ? $event->created_at?->toISOString() : null];
    }

    public function inspect(SupportCase $case): array
    {
        $state = $this->state($case);
        $withdrawn = $state['withdrawn'];
        $reason = match (true) {
            CaseModuleService::incident($case) => 'Hồ sơ sự cố được bộ phận nghiệp vụ quản lý. Vui lòng liên hệ CSKH thay vì rút hồ sơ này.',
            in_array($case->status, ['resolved', 'closed', 'rejected'], true) => $withdrawn ? 'Bạn đã rút yêu cầu hỗ trợ này.' : 'Hồ sơ đã kết thúc. Vui lòng liên hệ CSKH nếu cần bổ sung.',
            $case->status === 'in_progress' => 'Hồ sơ đang thực hiện nghiệp vụ. Vui lòng liên hệ CSKH để kiểm tra nghĩa vụ trước khi dừng.',
            CaseResolution::where('support_case_id', $case->id)->whereNotNull('approved_by')->exists() => 'Phương án đã được phê duyệt. CSKH cần kiểm tra nghĩa vụ trước khi dừng yêu cầu.',
            $case->refunds()->where(fn ($q) => $q->whereNotNull('approved_by')->orWhereNotNull('credited_ledger_id')->orWhereNotIn('status', ['proposed', 'reviewed', 'rejected']))->exists() => 'Khoản hoàn đã được phê duyệt hoặc thực hiện. Không thể rút hay hoàn nguyên tiền từ thao tác này; vui lòng liên hệ CSKH.',
            $case->workItems()->whereNotIn('kind', self::VERIFICATION)->exists() => 'Hồ sơ có tác vụ thực hiện hàng hóa hoặc dữ liệu nguồn. Bộ phận phụ trách cần kiểm tra trước khi dừng.',
            $case->refunds()->whereIn('status', ['proposed', 'reviewed'])->exists() && ! config('business.financial_writes_enabled') => 'Đang khóa thay đổi tài chính. CSKH cần xử lý đề xuất còn giữ hạn mức trước khi đóng yêu cầu.',
            default => null,
        };

        return ['can_withdraw' => $reason === null, 'withdrawn' => (bool) $withdrawn, 'reason' => $reason, 'withdrawn_at' => $state['withdrawn_at']];
    }

    public function withdraw(SupportCase $case, CustomerAccount $account, array $data): SupportCase
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        abort_unless($case->customer_id === $account->customer_id, 404);

        return DB::transaction(function () use ($case, $account, $data) {
            // Share the customer -> order -> case mutex with refund and source cancellation.
            $case = app(SupportCaseService::class)->lockFinancialContext($case);
            abort_unless($case->customer_id === $account->customer_id, 404);
            $reason = trim($data['reason'] ?? '');
            if ($previous = $case->actions()->where('action', 'customer_withdrawn')->where('data->idempotency_key', $data['idempotency_key'])->first()) {
                abort_unless($previous->customer_account_id === $account->id && ($previous->data['reason'] ?? '') === $reason, 409, 'Mã rút yêu cầu đã dùng với nội dung khác.');

                abort_unless($this->state($case)['withdrawn'], 409, 'Hồ sơ đã được mở lại hoặc thay đổi sau lần rút trước. Vui lòng tải lại để gửi yêu cầu mới.');

                return $case;
            }
            abort_unless($case->version === $data['version'], 409, 'Hồ sơ đã thay đổi. Vui lòng tải lại trước khi rút yêu cầu.');
            $policy = $this->inspect($case);
            abort_unless($policy['can_withdraw'], 422, $policy['reason']);
            $service = app(SupportCaseService::class);
            $before = $case->only(['status', 'result', 'resolved_at', 'version']);
            $at = now()->toISOString();
            $stopped = [];
            foreach ($case->workItems()->orderBy('id')->lockForUpdate()->get() as $work) {
                if (in_array($work->status, ['completed', 'rejected'], true)) {
                    continue;
                }
                $prior = $work->only(['status', 'version', 'assigned_to']);
                $work->fill(['status' => 'rejected', 'result' => trim(($work->result ? $work->result."\n" : '').'Đã dừng xác minh do khách rút yêu cầu hỗ trợ. '.($reason ?: 'Khách không còn yêu cầu xử lý.')),
                    'details' => [...($work->details ?? []), 'customer_withdrawal' => ['at' => $at, 'customer_account_id' => $account->id, 'reason' => $reason, 'previous_status' => $work->status]], 'version' => $work->version + 1])->save();
                $service->record($case, 'work_withdrawn', ['work_id' => $work->id, 'department' => $work->department, 'before' => $prior, 'after' => $work->only(array_keys($prior)), 'reason' => $reason], null, $account->id, true);
                $stopped[] = $work->id;
            }
            $rejected = [];
            foreach ($case->refunds()->whereIn('status', ['proposed', 'reviewed'])->orderBy('id')->lockForUpdate()->get() as $refund) {
                BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
                $prior = $refund->status;
                $refund->update(['status' => 'rejected', 'review_note' => trim(($refund->review_note ? $refund->review_note."\n" : '').'Khách rút yêu cầu trước phê duyệt. '.($reason ?: 'Dừng đề xuất, không thực hiện hoàn tiền.'))]);
                $service->record($case, 'refund_withdrawn', ['refund_id' => $refund->id, 'before' => ['status' => $prior], 'after' => ['status' => 'rejected'], 'reason' => $reason], null, $account->id, true);
                $rejected[] = $refund->id;
            }
            $case->update(['status' => 'closed', 'resolved_at' => now(), 'version' => $case->version + 1, 'result' => 'Khách đã rút yêu cầu hỗ trợ.'.($reason ? ' Lý do: '.$reason : '').' Order, chứng cứ và các nghiệp vụ nguồn được giữ nguyên.']);
            $service->record($case, 'customer_withdrawn', ['reason' => $reason, 'idempotency_key' => $data['idempotency_key'], 'before' => $before, 'after' => $case->only(array_keys($before)), 'stopped_work_ids' => $stopped, 'rejected_refund_ids' => $rejected], null, $account->id);

            return $case;
        }, 3);
    }
}
