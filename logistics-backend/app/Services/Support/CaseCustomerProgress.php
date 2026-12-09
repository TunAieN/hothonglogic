<?php

namespace App\Services\Support;

use App\Models\CaseResolution;
use App\Models\CaseWorkItem;
use App\Models\SupportCase;

class CaseCustomerProgress
{
    /** Deliberate allowlist: no internal titles, findings, parties, costs or employee identities. */
    public function describe(SupportCase $case): array
    {
        $labels = ['open' => 'Yêu cầu đã tiếp nhận', 'assigned' => 'Đã phân công xử lý', 'verifying' => 'Đang xác minh', 'waiting_customer' => 'Đang chờ bạn bổ sung thông tin hoặc bằng chứng', 'pending_approval' => 'Đang chờ phê duyệt', 'in_progress' => 'Đang thực hiện', 'resolved' => 'Đã có kết quả xử lý', 'closed' => 'Đã hoàn tất', 'rejected' => 'Đã từ chối; xem lý do trong kết quả xử lý'];
        $state = $case->status;
        $label = $labels[$state] ?? 'Đang tiếp nhận và xác minh';
        if (! in_array($state, CaseWorkflow::TERMINAL, true)) {
            if ($case->refunds()->whereIn('status', ['approved', 'executed'])->exists()) {
                $state = 'refunding';
                $label = 'Đang thực hiện hoặc đối soát khoản hoàn tiền';
            } elseif (CaseWorkItem::where('support_case_id', $case->id)->whereIn('status', ['waiting_shop', 'waiting_partner'])->exists()) {
                $state = 'working_with_source';
                $label = 'Đang làm việc với shop, kho hoặc đơn vị liên quan';
            }
        }
        $resolution = CaseResolution::where('support_case_id', $case->id)->whereNotNull('approved_by')->first();
        $plans = ['investigate' => 'Tiếp tục xác minh', 'cancel' => 'Xử lý hủy khi đủ điều kiện', 'reship' => 'Theo dõi gửi bổ sung', 'exchange' => 'Xử lý đổi hàng', 'return' => 'Xử lý trả hàng', 'refund' => 'Hoàn phần đủ điều kiện theo phê duyệt', 'compensate' => 'Xử lý bồi thường theo phê duyệt', 'reject_claim' => 'Kết luận theo kết quả xác minh', 'continue_delivery' => 'Tiếp tục giao theo thỏa thuận'];

        $public = app(SupportPublicPlan::class)->current($case);
        if (($public['state'] ?? '') === 'waiting') {
            $state = 'waiting_acceptance';
            $label = 'Đang chờ bạn xác nhận phương án';
        }

        $approvalNeeded = $case->type !== 'support' || ($resolution && $resolution->plan !== 'explain');
        $steps = $approvalNeeded ? ['Tiếp nhận', 'Xác minh', 'Phê duyệt và thực hiện', 'Kết quả'] : ['Tiếp nhận', 'CSKH xác minh và phản hồi', 'Kết quả'];
        $current = in_array($case->status, ['resolved', 'closed', 'rejected'], true) ? count($steps) - 1 : ($case->status === 'open' ? 0 : ($approvalNeeded && in_array($case->status, ['pending_approval', 'in_progress'], true) ? 2 : 1));

        if (app(SupportWithdrawal::class)->state($case)['withdrawn']) { $state = 'withdrawn'; $label = 'Bạn đã rút yêu cầu hỗ trợ'; }
        return ['state' => $state, 'label' => $label, 'steps' => $steps, 'current_step' => $current, 'approved_plan' => $resolution ? ($plans[$resolution->plan] ?? null) : null, 'can_supplement' => ! in_array($case->status, CaseWorkflow::TERMINAL, true)];
    }
}
