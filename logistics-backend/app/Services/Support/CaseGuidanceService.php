<?php

namespace App\Services\Support;

use App\Models\SupportCase;
use App\Models\User;
use App\Services\Auth\PermissionService;

/** Explainable rules, evaluated from current source observations; never a financial decision. */
class CaseGuidanceService
{
    public function suggest(SupportCase $case, User $actor, array $data, array $facts, $tasks, $resolution): array
    {
        $missing = [];
        $met = [];
        $blocked = [];
        $work = [];
        $plan = 'investigate';
        $stage = 'unknown';
        $reason = 'Chưa đủ dữ liệu để xác định. Cần liên kết đơn hoặc kiểm tra hồ sơ nguồn.';
        $departments = ['customer_service'];
        $task = function (string $kind, string $department, string $title) use (&$work, $tasks) {
            $existing = $tasks->first(fn ($w) => $w->kind === $kind && $w->department === $department && ! in_array($w->status, ['completed', 'rejected'], true));
            $work[] = ['kind' => $kind, 'department' => $department, 'title' => $title, 'existing_work_id' => $existing?->id];
        };
        if ($facts['order_present']) {
            $met[] = 'Đơn liên quan và khách sở hữu đã được đối chiếu.';
        }
        if ($case->type === 'cancel') {
            if(app(CaseProcedureService::class)->verifiedCancellation($case)){
                $stage='cancelled';$plan='cancel';$reason='Order đã hủy thành công theo quyết định và audit nguồn. Kiểm tra kết quả thực hiện, khoản hoàn và nghĩa vụ còn lại trước khi đóng hồ sơ.';
            } elseif ($facts['delivered']) {
                $stage = 'delivered';
                $plan = 'return';
                $reason = 'Nguồn giao nhận đã ghi nhận giao khách. Xử lý trả hàng/khiếu nại theo điều kiện được duyệt; không đảo giao dịch bằng hủy đơn thường.';
                $departments = ['customer_service', 'operations'];
                $task('return', 'customer_service', 'Xác minh điều kiện trả hàng và tình trạng khách đã nhận');
            } elseif ($facts['last_mile'] ?? false) {
                $stage = 'last_mile';
                $plan = 'return';
                $reason = 'Nguồn giao nhận có mốc đang phát hàng. Vận chuyển kiểm tra khả năng dừng/giao lại/hoàn, phí và POD; không hủy đơn gốc từ yêu cầu hỗ trợ.';
                $departments = ['operations', 'customer_service', 'sales'];
                $task('partner_claim', 'operations', 'Xác minh trạng thái phát, khả năng hoàn và phí thực tế');
            } elseif ($facts['has_vn']) {
                $stage = 'vietnam_warehouse';
                $plan = 'return';
                $reason = 'Có sự kiện quét/nhận kiện tại kho Việt Nam. Cần kho xác minh lưu giữ, kiểm hàng, phí và khả năng trả hàng; không tự xóa kiện hoặc phiếu xuất.';
                $departments = ['vietnam_warehouse', 'sales', 'customer_service'];
                $task('warehouse_verification', 'vietnam_warehouse', 'Xác minh vị trí kiện, giữ hàng và điều kiện trả hàng tại kho Việt Nam');
            } elseif ($facts['international']) {
                $stage = 'international';
                $plan = 'investigate';
                $reason = 'Lô nguồn có mốc xuất/vận chuyển quốc tế. Chưa đủ điều kiện hủy trực tiếp; xác minh thu hồi/trả hàng với shop, kho và vận chuyển.';
                $departments = ['sales', 'china_warehouse', 'operations'];
                $task('partner_claim', 'operations', 'Tra soát lô quốc tế và khả năng thu hồi kiện với đối tác');
                $task('shop_verification', 'sales', 'Xác minh shop chấp nhận thu hồi hoặc trả hàng và phí phát sinh');
            } elseif ($facts['cn_received'] ?? false) {
                $stage = 'china_warehouse';
                $plan = 'return';
                $reason = 'Có mốc nhận tại kho Trung Quốc. Kho kiểm vị trí/giữ hàng, mua hàng xác minh shop và phí trả; chưa tự hủy đơn hoặc hoàn tiền.';
                $departments = ['china_warehouse', 'sales'];
                $task('warehouse_verification', 'china_warehouse', 'Xác minh giữ kiện, tình trạng và khả năng trả tại kho TQ');
            } elseif ($facts['has_tracking']) {
                $stage = 'dispatched';
                $reason = 'Đã có vận đơn hoặc kiện nguồn. Chưa thể hủy trực tiếp; cần xác minh vị trí thực tế, shop và phương án nhận/giữ/trả tại luồng kho.';
                $departments = ['sales', 'china_warehouse'];
                $task('shop_verification', 'sales', 'Xác minh shop và mã vận đơn trước phương án thu hồi hoặc trả hàng');
                $task('warehouse_verification', 'china_warehouse', 'Đối chiếu quét kiện, vị trí và điều kiện nhận hoặc giữ kiện');
            } elseif ($facts['purchased'] || $facts['purchase_draft']) {
                $stage = $facts['purchased'] ? 'purchased' : 'purchase_unconfirmed';
                $reason = $facts['purchased'] ? 'Có dòng mua hàng đã xác nhận, chưa có vận đơn/kiện. Cần shop đồng ý hủy, chứng cứ, phí và phê duyệt phương án trước khi quyết toán.' : 'Đã có bản ghi mua nhưng chưa xác nhận hoàn tất. Cần nhân viên mua hàng xác minh nghĩa vụ với shop; không suy ra chưa mua chỉ từ trạng thái đơn.';
                $departments = ['sales', 'customer_service'];
                $task('shop_verification', 'sales', 'Xác minh shop đồng ý hay từ chối hủy và khoản phí/hoàn có chứng cứ');
                if ($resolution?->root_cause === 'shop_cancel_rejected') {
                    $missing[] = 'Shop đã từ chối: cần phương án thay thế, không dùng hủy trực tiếp.';
                }
                if ($resolution?->root_cause === 'shop_cancel_accepted' && $resolution?->approved_by) {
                    $met[] = 'Phương án shop đồng ý hủy đã được phê duyệt.';
                    $plan = 'cancel';
                } else {
                    $missing[] = 'Chưa có kết quả shop đồng ý hủy và phương án được duyệt.';
                }
            } elseif ($facts['order_present'] && in_array($data['order']['status'], ['pending', 'awaiting_deposit', 'deposited'], true)) {
                $stage = 'before_purchase';
                $plan = 'cancel';
                $reason = 'Chưa có bản ghi mua, vận đơn hoặc kiện trong các nguồn đã kiểm tra. Có thể đề xuất hủy; khoản thu/cọc phải quyết toán theo service hiện hữu trước khi thực hiện.';
                $departments = ['customer_service', 'sales'];
                $met[] = 'Chưa ghi nhận mua, vận đơn và kiện nguồn.';
            } else {
                $missing[] = 'Cần xác minh trạng thái mua và vận chuyển chưa có mốc nguồn đủ tin cậy.';
                $task('shop_verification', 'sales', 'Xác minh trạng thái mua thực tế và nghĩa vụ với shop');
            }
        } elseif ($case->type === 'cn_warehouse') {
            $stage = $facts['order_present'] ? 'cn_linked' : 'cn_unmatched';
            $reason = $facts['order_present'] ? 'Kiện đã có liên kết đơn nguồn. Kiểm nhãn, người nhận và lịch sử đối khớp trước khi kết thúc.' : 'Kiện chưa xác minh được chủ hàng. Đối chiếu gợi ý mã trùng với nhãn và khai báo; chỉ liên kết qua nghiệp vụ đối khớp kho Trung Quốc.';
            $departments = ['china_warehouse', 'customer_service'];
            $task('warehouse_verification', 'china_warehouse', 'Đối chiếu nhãn, chủ hàng và chứng cứ tại luồng khớp kiện kho Trung Quốc');
            $missing[] = 'Cần chứng cứ chủ hàng/nhãn kiện và xác nhận tại nghiệp vụ kho; gợi ý không phải liên kết đã xác nhận.';
        } elseif (CaseModuleService::incident($case) && $case->type === 'support') {
            $stage = 'operational_incident';
            $reason = 'Sự cố thực tế đã được bộ phận ghi nhận. Điều tra căn cứ nguồn trước khi kết luận trách nhiệm, hàng hóa hoặc tài chính.';
            $departments = [$case->department];
            $task($case->department === 'sales' ? 'shop_verification' : 'partner_claim', $case->department, 'Điều tra sự cố và ghi kết quả có chứng cứ');
        } elseif ($case->category === 'missing_package') {
            $stage = 'package_reconciliation';
            $reason = 'Đối chiếu danh sách kiện dự kiến và quét thực nhận theo phiếu nhận nguồn. Mã chưa quét không đồng nghĩa đã mất.';
            $departments = ['vietnam_warehouse', 'operations'];
            $task('missing_package', 'vietnam_warehouse', 'Kiểm các mã kiện chưa nhận, lịch sử xuất CN và biên bản giao nhận');
            $task('partner_claim', 'operations', 'Tra soát lô, phương tiện và xác nhận đối tác về kiện chưa về');
        } elseif ($case->type === 'support' && in_array($case->category, ['missing', 'damaged'], true) && ! count($data['vn_packages'])) {
            $stage = 'customer_report';
            $reason = 'Khách báo thiếu/hỏng nhưng chưa có kết quả kiểm nguồn. CSKH lấy chứng cứ và xác định điểm giao nhận, chưa kết luận trách nhiệm.';
            $task('customer_verification', 'customer_service', 'Xác minh ảnh, SKU và điểm nhận hàng khách khai báo');
        } elseif ($case->type === 'vn_warehouse' || ($case->type === 'support' && in_array($case->category, ['missing', 'damaged'], true))) {
            $damaged = collect($data['vn_packages'])->contains(fn ($p) => in_array($p['physical_condition'], ['damaged', 'broken', 'wet', 'torn', 'dented', 'opened'], true) || collect($p['items'])->contains(fn ($i) => ($i['damaged_quantity'] ?? 0) > 0 || ($i['discrepancy_type'] ?? null) === 'damaged'));
            $stage = $damaged ? 'damage_inspection' : 'item_reconciliation';
            $reason = $damaged ? 'Có ghi nhận hư hỏng từ kiểm hàng nguồn. Đối chiếu điểm giao nhận, đóng gói và số lượng bị ảnh hưởng trước khi xác định trách nhiệm.' : 'Đối chiếu từng SKU và số lượng tại phiếu kiểm. Không dùng thiếu sản phẩm để kết luận thiếu cả kiện hoặc hoàn toàn bộ đơn.';
            $departments = ['vietnam_warehouse', 'sales', 'operations'];
            $task($damaged ? 'damage' : 'missing_items', 'vietnam_warehouse', $damaged ? 'Xác minh số lượng hỏng, ảnh đóng gói và các điểm giao nhận' : 'Xác minh SKU, số đặt/mua/gửi/thực nhận và bằng chứng kiểm hàng');
            $task('shop_verification', 'sales', 'Xác minh trách nhiệm shop và phương án gửi bù/đổi/trả/hoàn phần có căn cứ');
        } elseif ($case->type === 'refund') {
            $stage = 'financial_review';
            $plan = 'refund';
            $departments = ['accounting'];
            $reason = 'Đối chiếu chứng từ đã xác nhận và nghĩa vụ nguồn; trần có thể xem xét chưa phải số được duyệt.';
        }
        if (! CaseModuleService::incident($case) && $case->type === 'support' && array_key_exists($case->category, app(SupportCatalog::class)->groups())) {
            $group = app(SupportCatalog::class)->groups()[$case->category];
            $reason = $group['instruction'];
            $departments = $group['departments'];
            if (! in_array($case->category, ['item_claim', 'return_exchange'], true)) {
                $stage = $case->category;
            } elseif ($case->category === 'item_claim') {
                $claim = app(SupportCatalog::class)->context($case);
                $stage = count($data['vn_packages']) ? (($claim['issue_type'] ?? '') === 'damaged' ? 'damage_inspection' : 'item_reconciliation') : 'customer_report';
            } else {
                $stage = $facts['delivered'] ? 'delivered' : (($facts['last_mile'] ?? false) ? 'last_mile' : ($facts['has_vn'] ? 'vietnam_warehouse' : (($facts['cn_received'] ?? false) ? 'china_warehouse' : ($facts['has_tracking'] ? 'dispatched' : ($facts['purchased'] ? 'purchased' : 'before_purchase')))));
            }
            foreach (app(CaseProcedureService::class)->verificationSteps($case, $stage) as $definition) {
                $task($definition['kind'], $definition['department'], $definition['title']);
            }
        }
        $pending = $tasks->where('required', true)->whereNotIn('status', ['completed', 'rejected'])->values();
        if ($pending->isNotEmpty()) {
            $missing[] = 'Còn '.$pending->count().' công việc bắt buộc: '.$pending->pluck('title')->join('; ');
        }
        if (! $case->attachments()->exists() && ! count($data['source_evidence'])) {
            $missing[] = 'Cần ảnh/biên bản hoặc chứng từ làm căn cứ phương án.';
        }
        if ($resolution && $resolution->approved_by) {
            $met[] = 'Đã có phương án được phê duyệt độc lập.';
        } elseif ($resolution) {
            $missing[] = 'Phương án đang chờ người có thẩm quyền phê duyệt.';
        }
        if (count($data['conflicts'])) {
            $missing[] = 'Cần giải thích các mâu thuẫn nguồn đang hiển thị.';
        }
        $finance = $data['finance'];
        if ($finance && ($finance['confirmed_vnd'] > 0 || $finance['wallet_applied_vnd'] > 0)) {
            $met[] = 'Đã đọc giao dịch xác nhận và sổ cái; giữ nguyên lịch sử khoản thu.';
            $departments[] = 'accounting';
            if ($finance['available_vnd'] > 0 && $case->type === 'cancel') {
                $missing[] = 'Khoản thu còn cần xét hoàn/khấu trừ, phê duyệt, thực hiện và đối soát trước hủy.';
            }
        }
        $permission = app(PermissionService::class);
        $allowed = [];
        $action = function (string $key, string $label, bool $condition, string $why) use (&$allowed, &$blocked) {
            $entry = ['key' => $key, 'label' => $label, 'reason' => $why];
            if ($condition) {
                $allowed[] = $entry;
            } else {
                $blocked[] = $entry;
            }
        };
        $editable = ! in_array($case->status, ['resolved', 'closed', 'rejected'], true);
        $action('create_work', 'Giao việc xác minh theo gợi ý', $editable && $permission->allows($actor, 'support_cases.update'), 'Cần quyền cập nhật đúng nhóm hồ sơ; không tự gán nhân viên.');
        $action('propose_resolution', 'Đề xuất phương án có chứng cứ', $editable && $permission->allows($actor, 'support_cases.update'), 'Phương án cần căn cứ, trách nhiệm và chứng cứ.');
        $cancel = $case->order && $facts['order_present'] ? app(CancellationEligibility::class)->inspect($case->order) : ['can_cancel' => false, 'reason' => 'Chưa đủ dữ liệu liên kết đơn.'];
        $action('cancel_order', 'Phê duyệt hủy qua nghiệp vụ đơn', $case->type === 'cancel' && $case->status === 'pending_approval' && $cancel['can_cancel'] && $pending->isEmpty() && ! count($data['conflicts']) && $permission->allows($actor, 'support_cases.approve'), $cancel['reason']);
        $action('propose_refund', 'Đề xuất hoàn phần đủ điều kiện', $editable && $finance && ! $finance['payment_mismatch'] && $finance['available_vnd'] > 0 && $permission->allows($actor, 'support_cases.refund.propose'), 'Giới hạn theo nguồn thu, các đề xuất đã giữ chỗ và khoản khấu trừ; không tự ghi có.');
        $blocked[] = ['key' => 'automatic_settlement', 'label' => 'Tự động hủy/ghi có theo gợi ý', 'reason' => 'Luôn cần thao tác có quyền, chứng cứ và phê duyệt trong ứng dụng.'];
        $step = $pending->isNotEmpty() ? 1 : ($resolution?->approved_by ? 4 : ($resolution ? 3 : (count($data['conflicts']) || $stage === 'unknown' ? 0 : 2)));
        if (in_array($case->status, ['resolved', 'closed'], true)) {
            $step = 5;
        }

        return [
            'rule_version' => '2026-12-05.1', 'issue_type' => $case->type, 'stage' => $stage,
            'certainty' => $stage === 'unknown' || count($data['conflicts']) ? 'needs_verification' : 'source_observed',
            'severity' => count($data['conflicts']) ? 'high' : ($stage === 'damage_inspection' ? 'high' : $case->priority),
            'plan' => $plan, 'reason' => $reason, 'met' => $met, 'missing' => $missing,
            'departments' => array_values(array_unique($departments)), 'suggested_work' => $work,
            'allowed_actions' => $allowed, 'blocked_actions' => $blocked,
            'workflow_step' => $step, 'waiting_for' => $pending->pluck('title')->all(),
            'evidence_needed' => ['Chứng cứ nhãn/kiểm hàng hoặc giao nhận theo loại sự cố', 'Kết quả shop/đối tác và phí nếu có', 'Chứng từ và căn cứ số tiền cho phương án tài chính'],
        ];
    }
}
