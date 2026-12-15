<?php

namespace App\Services\Support;

use App\Models\CaseResolution;
use App\Models\CaseWorkItem;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Auth\PermissionService;

class CaseProcedureService
{
    public function describe(SupportCase $case, User $actor, array $context): array
    {
        $stage = $context['guidance']['stage'];
        $incident = CaseModuleService::incident($case);
        $ownerDepartment = $incident ? $case->department : 'customer_service';
        $caseIds = [$case->id, ...app(SupportCaseService::class)->scope(SupportCase::whereIn('id', app(CaseModuleService::class)->linkedIds($case)), $actor)->pluck('id')->all()];
        $tasks = CaseWorkItem::whereIn('support_case_id', $caseIds)->with('assignee')->get();
        $workEvents = $case->actions()->whereIn('action', ['work_updated', 'work_withdrawn'])->with('author')->orderBy('id')->get()->keyBy(fn ($a) => (string) $a->data['work_id']);
        $resolution = CaseResolution::where('support_case_id', $case->id)->first();
        $financialState=app(SupportApproval::class)->financialCaseSettled($case);
        $definitions = $this->verificationSteps($case, $stage);
        $steps = [['key' => 'intake', 'title' => 'CSKH tiếp nhận', 'department' => 'customer_service', 'kind' => null, 'instruction' => 'Nhân viên CSKH đủ quyền tiếp nhận bằng tài khoản đăng nhập; tạo công việc phối hợp độc lập khi cần.', 'evidence' => 'Yêu cầu của khách và đơn/kiện nguồn', 'completion' => 'Có người quản lý và đã tiếp nhận; chưa phải đã giải quyết.']];
        foreach ($definitions as $definition) {
            $steps[] = $definition;
        }
        $steps[] = ['key' => 'proposal', 'title' => 'CSKH tổng hợp phương án', 'department' => 'customer_service', 'kind' => null, 'instruction' => 'Tách yêu cầu của khách, kết quả điều tra, trách nhiệm và phương án; chọn chứng cứ, trao đổi kết luận dự kiến với khách.', 'evidence' => 'Kết quả các bộ phận và chứng cứ phương án', 'completion' => 'Có phương án đề xuất dựa trên xác minh; chưa phải đã được duyệt.'];
        $steps[] = ['key' => 'approval', 'title' => 'Người có thẩm quyền duyệt', 'department' => null, 'kind' => null, 'instruction' => 'Người độc lập kiểm điều kiện, phạm vi thực hiện, chứng cứ và ngân sách. Không tự duyệt phương án mình đề xuất.', 'evidence' => 'Chứng cứ quyết định và xác minh bổ sung nếu cần', 'completion' => 'Phương án đã được phê duyệt độc lập.'];
        $publicPlan = app(SupportPublicPlan::class)->current($case);
        if (($publicPlan['requires_acceptance'] ?? false) || $resolution?->plan === 'source_update') {
            $steps[] = ['key' => 'customer_confirmation', 'title' => 'Công bố và chờ khách xác nhận', 'department' => 'customer_service', 'kind' => null, 'instruction' => 'Gửi nội dung công khai đã được phép; khách xác nhận đúng phiên bản trước khi thực hiện.', 'evidence' => 'Phương án công khai và phản hồi của khách', 'completion' => 'Khách đồng ý phiên bản đang có hiệu lực.'];
        }
        if ($resolution?->plan === 'source_update') {
            $group = app(SupportCatalog::class)->key($case);
            $department = ['order_change' => 'sales', 'delivery_change' => 'operations', 'payment_issue' => 'accounting', 'fee_dispute' => 'accounting'][$group] ?? 'customer_service';
            $steps[] = $this->step('source_execution', 'source_update', $department, 'Thực hiện thay đổi tại nghiệp vụ nguồn', 'Mở module nguồn có thẩm quyền. Chỉ xác nhận sau khi dữ liệu nguồn thực sự đổi đúng yêu cầu; không sửa đơn/tiền từ biểu mẫu hỗ trợ.', 'Chứng cứ, mã đối chiếu và dữ liệu nguồn thay đổi', 'Nguồn đã cập nhật và đáp ứng thay đổi đã đề nghị.');
        }
        if ($resolution && in_array($resolution->plan, ['return', 'reship', 'exchange'], true)) {
            $kind = ['return' => 'return', 'reship' => 'reshipment', 'exchange' => 'exchange'][$resolution->plan];
            $steps[] = $this->step('goods_execution', $kind, in_array($stage, ['vietnam_warehouse', 'item_reconciliation', 'damage_inspection', 'delivered', 'last_mile'], true) ? 'vietnam_warehouse' : 'china_warehouse', 'Bộ phận hàng hóa thực hiện', 'Thực hiện đúng phương án tại nguồn; ghi mã trả/gửi bù, kết quả bàn giao và bằng chứng.', 'Biên bản giao nhận, mã vận chuyển và bằng chứng thực hiện', 'Có kết quả, mã đối chiếu và chứng cứ; không tự xác nhận hàng đã nhận.');
        }
        $steps[] = ['key' => 'finance', 'title' => 'Kế toán quyết toán', 'department' => 'accounting', 'kind' => null, 'instruction' => 'Chỉ hoàn phần được duyệt qua quy trình ví; người thực hiện và đối soát độc lập. Trần nguồn thu không phải tiền mặc định phải hoàn.', 'evidence' => 'Chứng từ gốc, căn cứ mức hoàn, quyết định được duyệt và ledger', 'completion' => 'Các đề xuất đã reconciled/rejected; nghĩa vụ bồi thường được quyết toán.'];
        if ($case->type === 'cancel' && $resolution?->plan === 'cancel') {
            $steps[] = ['key' => 'order_execution', 'title' => 'Người có quyền thực hiện hủy nguồn', 'department' => null, 'kind' => null, 'instruction' => 'Sau khi quyết toán, phê duyệt hủy qua service hiện có. Giữ chứng từ đã thu.', 'evidence' => 'Căn cứ hủy và kết quả quyết toán', 'completion' => 'Service nguồn đã hủy đơn an toàn.'];
        }
        $steps[] = ['key' => 'conclusion', 'title' => 'CSKH kết luận', 'department' => 'customer_service', 'kind' => null, 'instruction' => 'Thông báo kết quả công khai, kiểm nghĩa vụ nguồn và tài chính rồi đóng hồ sơ.', 'evidence' => 'Kết quả thực hiện và đối soát', 'completion' => 'Không còn việc bắt buộc/khoản hoàn/điều chỉnh chờ; có kết luận cho khách.'];
        if ($case->type === 'support' && $definitions === [] && ! $resolution && ! $case->refunds()->exists()) {
            $steps = array_values(array_filter($steps, fn ($s) => in_array($s['key'], ['intake', 'customer_confirmation', 'conclusion'], true)));
        }
        if ($case->type === 'support' && ! $incident && $resolution?->plan === 'explain') {
            $steps = array_values(array_filter($steps, fn ($s) => ! in_array($s['key'], ['approval', 'finance'], true)));
        }
        if ($case->type === 'refund' && $financialState===null) {
            $steps = [$steps[0],
                ['key' => 'refund_proposal', 'title' => 'CSKH đề xuất khoản hoàn', 'department' => 'customer_service', 'kind' => null, 'instruction' => 'Chọn nguồn thu thật, khoản đề xuất và căn cứ; không mặc định hoàn toàn bộ.', 'evidence' => 'Chứng từ và căn cứ phần đủ điều kiện', 'completion' => 'Có đề xuất hoàn được lưu.'],
                ['key' => 'refund_review', 'title' => 'Kế toán kiểm tra tài chính', 'department' => 'accounting', 'kind' => null, 'instruction' => 'Xác minh hạn mức, khấu trừ và bằng chứng trên đề xuất hiện có.', 'evidence' => 'Nguồn thu, số đủ điều kiện và chứng cứ review', 'completion' => 'Đã review có người thực hiện và căn cứ.'],
                ['key' => 'refund_approval', 'title' => 'Người có quyền duyệt khoản hoàn', 'department' => null, 'kind' => null, 'instruction' => 'Duyệt độc lập khoản được đề nghị, không ghi có tại bước này.', 'evidence' => 'Căn cứ đã được kế toán kiểm tra', 'completion' => 'Khoản hoàn đã được duyệt độc lập.'],
                collect($steps)->firstWhere('key', 'finance'), collect($steps)->firstWhere('key', 'conclusion')];
        }
        if ($incident) {
            foreach ($steps as &$definition) {
                if (in_array($definition['key'], ['intake', 'proposal', 'conclusion'], true)) {
                    $definition['department'] = $ownerDepartment;
                    $definition['title'] = ['intake' => 'Bộ phận phụ trách tiếp nhận sự cố', 'proposal' => 'Người xử lý tổng hợp phương án', 'conclusion' => 'Bộ phận phụ trách kết luận sự cố'][$definition['key']];
                    $definition['instruction'] = match ($definition['key']) {
                        'intake' => 'Chọn người quản lý thuộc bộ phận phụ trách; xác nhận nguồn, thời điểm phát hiện và công việc điều tra.',
                        'proposal' => 'Tổng hợp nguyên nhân, trách nhiệm sau điều tra, phương án hàng hóa và nghĩa vụ tài chính; không kết luận thay yêu cầu khách liên quan.',
                        default => 'Ghi nguyên nhân, trách nhiệm, kết quả hàng hóa, tài chính và các nghĩa vụ còn lại; chỉ kết thúc khi đã đủ điều kiện.',
                    };
                }
            }
            unset($definition);
        }
        $previous = true;
        $current = null;
        foreach ($steps as &$step) {
            $matches = $step['kind'] ? $tasks->filter(fn ($w) => $w->kind === $step['kind'] && $w->department === $step['department']) : collect();
            $done = match ($step['key']) {
                'intake' => $case->assigned_to && $case->status !== 'open',
                'proposal' => $resolution && $resolution->plan !== 'investigate',
                'approval' => (bool) $resolution?->approved_by,
                'finance' => $financialState ?? (($case->refunds()->exists() || ($resolution?->approved_by && ! in_array($resolution->plan, ['refund', 'compensate'], true))) && ! $case->refunds()->whereNotIn('status', ['reconciled', 'rejected'])->exists() && (! $resolution || ! in_array($resolution->plan, ['refund', 'compensate'], true) || $case->refunds()->where('status', 'reconciled')->exists())),
                'conclusion' => in_array($case->status, ['resolved', 'closed', 'rejected'], true),
                'order_execution' => $case->order?->status === 'cancelled',
                'customer_confirmation' => ($publicPlan['state'] ?? '') === 'accept',
                'source_execution', 'goods_execution' => $matches->contains(fn ($w) => $w->status === 'completed' && $w->evidence_attachment_id && trim($w->result ?? '') !== '' && trim($w->external_reference ?? '') !== ''),
                'refund_proposal' => $case->refunds()->exists(),
                'refund_review' => $case->refunds()->exists() && ! $case->refunds()->whereNull('reviewed_by')->where('status', '!=', 'rejected')->exists(),
                'refund_approval' => $case->refunds()->exists() && ! $case->refunds()->whereNull('approved_by')->where('status', '!=', 'rejected')->exists(),
                default => $matches->contains(fn ($w) => in_array($w->status, ['completed', 'rejected'], true) && empty($w->details['customer_withdrawal']) && $w->evidence_attachment_id && trim($w->result ?? '') !== ''),
            };
            if($step['key']==='finance'&&$tasks->contains(fn($w)=>($w->details['execution_role']??null)==='financial_settlement'))$done=$tasks->filter(fn($w)=>($w->details['execution_role']??null)==='financial_settlement')->every(fn($w)=>$w->status==='completed');
            $step['done'] = (bool) $done;
            $unlocked = in_array($step['key'], array_column($definitions, 'key'), true) ? (bool) ($case->assigned_to && $case->status !== 'open') : $previous;
            if ($step['key'] === 'proposal') {
                $unlocked = $unlocked && $this->verificationComplete($case, $stage);
            }
            if (! $incident) {
                // Independent verification jobs do not inherit a previous card's state.
                // Execution and finalisation remain guarded by their domain services.
                $unlocked = ! in_array($case->status, ['closed', 'rejected'], true) && ($case->status !== 'resolved' || $step['key'] === 'conclusion') && ($step['key'] === 'intake' || (bool) $case->assigned_to);
                if ($step['key'] === 'approval') $unlocked = $unlocked && (bool) $resolution;
            }
            $step['unlocked'] = $unlocked;
            if (! $done && $previous && ! $current) {
                $current = $step['key'];
            }
            $step['can_act'] = $unlocked && (! $done || ($step['key'] === 'conclusion' && $case->status === 'resolved')) && $this->canAct($actor, $step['department'], in_array($step['key'], ['approval', 'order_execution', 'refund_approval'], true) ? 'approve' : 'update');
            $step['work'] = $matches->map(fn ($w) => app(SupportWorkAccess::class)->present($w, $actor) + ['linked_case' => $w->support_case_id !== $case->id, 'assignee_name' => $w->assignee?->name, 'completed_by' => in_array($w->status, ['completed', 'rejected'], true) ? $workEvents->get((string) $w->id)?->user_id : null, 'completed_at' => in_array($w->status, ['completed', 'rejected'], true) ? $workEvents->get((string) $w->id)?->created_at : null, 'can_act' => $w->support_case_id === $case->id && $unlocked && $this->canAct($actor, $w->department) && (! $w->assigned_to || $w->assigned_to === $actor->id || $this->admin($actor))])->values()->all();
            $previous = $previous && (bool) $done;
        }
        unset($step);

        return ['key' => $case->type.'_'.$stage, 'title' => $this->title($case, $stage), 'steps' => $steps, 'current' => $current ?? 'conclusion', 'manager' => $case->assignee?->only(['id', 'name']), 'intake_owner' => $incident ? 'Bộ phận phụ trách điều tra sự cố' : 'CSKH quản lý hồ sơ và liên hệ khách', 'can_manage' => $this->canAct($actor, $ownerDepartment), 'verification_complete' => $this->verificationComplete($case, $stage), 'closed' => in_array($case->status, ['closed', 'rejected'], true)];
    }

    public function verifiedCancellation(SupportCase $case): bool
    {
        return $case->type==='cancel'&&in_array($case->status,['resolved','closed'],true)&&$case->order?->status==='cancelled'
            &&$case->actions()->where('action','order_cancelled')->where('data->order_id',$case->order_id)->exists()
            &&CaseResolution::where('support_case_id',$case->id)->where('plan','cancel')->whereNotNull('approved_by')->exists();
    }

    public function verificationSteps(SupportCase $case, string $stage): array
    {
        if($this->verifiedCancellation($case))return [];
        $warehouse = fn ($dept, $title) => $this->step('warehouse_check', 'warehouse_verification', $dept, $title, 'Đối chiếu vị trí, nhãn, quét nhận và khả năng giữ/thu hồi tại nghiệp vụ kho.', 'Ảnh nhãn, lịch sử quét và biên bản kho', 'Nhân viên kho ghi kết quả có chứng cứ; không sửa tồn kho để hoàn tất.');
        $shop = $this->step('shop_check', 'shop_verification', 'sales', 'Mua hàng xác minh với shop', 'Liên hệ đúng shop; ghi đồng ý/từ chối hủy hoặc nhận trả, điều kiện và phí. Không gán trách nhiệm cho shop khi chưa điều tra.', 'Xác nhận shop và mã đơn nguồn', 'Có kết quả shop đồng ý/từ chối và chứng cứ.');
        if (CaseModuleService::incident($case) && $case->type === 'support') {
            return $case->department === 'sales' ? [$shop] : [$this->step('transport_check', 'partner_claim', 'operations', 'Vận chuyển điều tra sự cố mất / hỏng', 'Đối chiếu lô, điểm bàn giao và đối tác. Tách yêu cầu bồi thường với khoản đã nhận.', 'Biên bản giao nhận, ảnh và phản hồi đối tác', 'Có kết quả điều tra và chứng cứ, chưa tự kết luận hỗ trợ khách.')];
        }
        if ($case->type === 'cancel') {
            return match ($stage) {
                'before_purchase' => [],
                'purchased', 'purchase_unconfirmed' => [$shop],
                'vietnam_warehouse' => [$warehouse('vietnam_warehouse', 'Kho VN xác minh vị trí và giữ kiện'), $shop],
                'china_warehouse' => [$warehouse('china_warehouse', 'Kho TQ xác minh giữ kiện và điều kiện trả'), $shop],
                'dispatched' => [$shop, $this->step('tracking_check', 'partner_claim', 'operations', 'Xác minh vận đơn trước khi nhận kho TQ', 'Tra vị trí vận đơn và khả năng chặn/thu hồi; chưa giả định kiện đã ở kho.', 'Hành trình và phản hồi vận chuyển', 'Có vị trí, điều kiện xử lý và chứng cứ.')],
                'last_mile' => [$this->step('transport_check', 'partner_claim', 'operations', 'Vận chuyển xác minh dừng phát / hoàn hàng', 'Kiểm mốc nhận của hãng, giao lại, POD và phí; không tự hủy GHN.', 'POD, lịch sử phát và xác nhận hãng', 'Có kết quả vận chuyển và chứng cứ.'), $shop],
                'delivered' => [$this->step('customer_check', 'customer_verification', 'customer_service', 'CSKH xác minh yêu cầu trả hàng', 'Ghi tình trạng khách nhận và điều kiện trả theo chính sách.', 'Ảnh nhận hàng, yêu cầu và điều kiện trả', 'Có kết quả xác minh và chứng cứ.'), $shop],
                'international' => [$this->step('transport_check', 'partner_claim', 'operations', 'Vận chuyển xác minh vị trí và thu hồi', 'Đối chiếu lô, phương tiện và điểm giao nhận; xác minh khả năng thu hồi thực tế.', 'Biên bản vận chuyển và phản hồi đối tác', 'Có kết quả đối tác và chứng cứ.'), $warehouse('china_warehouse', 'Kho TQ phối hợp giữ/thu hồi'), $shop],
                default => [$warehouse('china_warehouse', 'Kho TQ xác minh kiện và vị trí'), $shop],
            };
        }
        if ($case->type === 'support' && ! CaseModuleService::incident($case)) {
            $key = app(SupportCatalog::class)->key($case);
            $verification = fn ($name, $kind, $department, $title, $instruction) => $this->step($name, $kind, $department, $title, $instruction, 'Dữ liệu nguồn, biên bản hoặc chứng từ kiểm tra', 'Người đúng bộ phận ghi kết quả và chứng cứ.');
            if ($key === 'order_change') {
                return [$verification('order_check', 'shop_verification', 'sales', 'Mua hàng kiểm tra thay đổi sản phẩm', 'Kiểm SKU, lượng, MOQ/giá bậc theo từng SKU và trạng thái mua; nếu đã mua phải xác minh shop, không sửa lịch sử.')];
            }
            if ($key === 'delivery_change') {
                return [$verification('delivery_check', 'partner_claim', 'operations', 'Giao nhận kiểm tra điều kiện thay đổi', 'Đối chiếu phiếu giao, xuất kho, GHN nhận hàng, địa chỉ/tuyến, phương thức và phí. Thay đổi chỉ qua nghiệp vụ nguồn.')];
            }
            if (in_array($key, ['payment_issue', 'fee_dispute'], true)) {
                return [$verification('finance_check', 'financial_verification', 'accounting', $key === 'payment_issue' ? 'Kế toán đối chiếu bất thường thanh toán' : 'Kế toán kiểm căn cứ phí lịch sử', 'Đối chiếu chứng từ, khoản confirmed, chi ví, sự kiện đối soát, giá/tỷ giá chốt và trọng lượng. Không sửa lịch sử SePay/giá từ Support.')];
            }
            if ($key === 'not_received') {
                return [$verification('delivery_investigation', 'partner_claim', 'operations', 'Tra soát chưa nhận hàng và POD', 'Đối chiếu người nhận, địa chỉ, mốc phát, POD và phản hồi hãng; trạng thái giao chưa đủ để kết luận hoặc bồi thường.')];
            }
            if ($key === 'delivery_delay') {
                $abnormal = ['exception', 'lost', 'delayed', 'failed_delivery', 'returning', 'returned'];
                $order = $case->order;
                $needsTrace = $order && ($order->orderTrackings()->whereIn('status', $abnormal)->exists() || $order->deliveryRequests()->whereHas('shipments', fn ($q) => $q->whereIn('status', $abnormal)->orWhereHas('trackingEvents', fn ($e) => $e->whereIn('internal_status', $abnormal)))->exists());

                return $needsTrace ? [$verification('delay_check', 'partner_claim', 'operations', 'Tra soát hành trình bất thường', 'Đọc mốc cập nhật và phản hồi hãng. Chỉ thông báo ETA có nguồn; không tự tạo thời gian giao dự kiến.')] : [];
            }
            if ($key === 'return_exchange') {
                if (! in_array($stage, ['delivered', 'last_mile', 'vietnam_warehouse', 'china_warehouse', 'international'], true)) {
                    return [$shop];
                }

                return in_array($stage, ['delivered', 'last_mile'], true)
                    ? [$verification('return_check', 'partner_claim', 'operations', 'Xác minh thu hồi hàng đang giao / đã nhận', 'Xác minh tình trạng nhận, thời hạn, phí và khả năng thu hồi để phối hợp xác minh với shop.'), $shop]
                    : [$warehouse($stage === 'vietnam_warehouse' ? 'vietnam_warehouse' : 'china_warehouse', 'Kho xác minh vị trí, giữ và điều kiện đổi trả'), $shop];
            }
        }
        if ($case->type === 'cn_warehouse') {
            return [$warehouse('china_warehouse', 'Kho TQ đối khớp chủ kiện và nhãn')];
        }
        if ($case->category === 'missing_package') {
            return [$this->step('missing_check', 'missing_package', 'vietnam_warehouse', 'Kho VN đối chiếu kiện dự kiến/thực nhận', 'Liệt kê từng mã chưa nhận và trạng thái phiếu; chưa quét không đồng nghĩa thất lạc.', 'Danh sách dự kiến, quét nhận và biên bản', 'Có kết quả đối chiếu có chứng cứ.'), $this->step('transport_check', 'partner_claim', 'operations', 'Vận chuyển điều tra kiện chưa về', 'Tra lô, xuất CN, phương tiện và xác nhận đối tác.', 'Biên bản giao nhận và phản hồi đối tác', 'Có kết luận điều tra, không tự nhập kiện thiếu.')];
        }
        if ($stage === 'customer_report') {
            return [$this->step('customer_check', 'customer_verification', 'customer_service', 'CSKH xác minh khai báo và chứng cứ', 'Lấy ảnh, SKU và điểm nhận thực tế để chuyển đúng nguồn xác minh.', 'Ảnh khách cung cấp và thông tin giao nhận', 'Có căn cứ khai báo, chưa kết luận bên chịu trách nhiệm.'), $shop];
        }
        if ($stage === 'damage_inspection') {
            return [$this->step('item_check', 'damage', 'vietnam_warehouse', 'Kho VN xác minh hư hỏng và đóng gói', 'Đối chiếu ảnh mở kiện, số lượng hỏng và điểm giao nhận; chưa quy trách nhiệm.', 'Ảnh trước/sau nhận, đóng gói và biên bản theo SKU', 'Có kết quả kiểm hàng và chứng cứ.'), $this->step('transport_check', 'partner_claim', 'operations', 'Vận chuyển điều tra hư hỏng', 'Đối chiếu bàn giao, tình trạng bao bì và phản hồi đối tác để làm rõ trách nhiệm vận chuyển.', 'Biên bản các điểm bàn giao và phản hồi đối tác', 'Có kết luận điều tra và chứng cứ; chưa phải đã thu bồi thường.'), $shop];
        }
        if ($case->type === 'vn_warehouse' || in_array($case->category, ['missing', 'damaged', 'item_claim'], true)) {
            return [$this->step('item_check', $stage === 'damage_inspection' ? 'damage' : 'missing_items', 'vietnam_warehouse', $stage === 'damage_inspection' ? 'Kho VN xác minh hư hỏng' : 'Kho VN xác minh SKU và số lượng', 'Đối chiếu dự kiến, thực nhận, thiếu/hỏng và SKU tại nguồn kiểm hàng.', 'Ảnh kiểm, đóng gói và biên bản theo SKU', 'Ghi kết quả, số lượng ảnh hưởng và chứng cứ.'), $shop];
        }
        // Refund review already records the accountant and source evidence. Reuse
        // that financial workflow instead of requiring a duplicate investigation task.
        if ($case->type === 'refund') {
            return [];
        }

        return [];
    }

    private function step(string $key, string $kind, string $department, string $title, string $instruction, string $evidence, string $completion): array
    {
        return compact('key', 'kind', 'department', 'title', 'instruction', 'evidence', 'completion');
    }

    private function title(SupportCase $case, string $stage): string
    {
        if (CaseModuleService::incident($case) && $case->type === 'support') {
            return $case->department === 'sales' ? 'Sự cố mua hàng / shop' : 'Sự cố vận chuyển · điều tra mất / hỏng';
        }
        if ($case->type === 'cancel') {
            return 'Hủy / trả đơn · '.(['cancelled'=>'Đã hủy tại nguồn','before_purchase' => 'Trước mua', 'purchased' => 'Đã mua, chưa phát', 'china_warehouse' => 'Đã nhận tại kho TQ', 'last_mile' => 'Đang giao nội địa VN', 'purchase_unconfirmed' => 'Cần xác minh mua', 'international' => 'Đang vận chuyển quốc tế', 'vietnam_warehouse' => 'Đã có mốc nhận tại kho VN', 'delivered' => 'Đã giao khách'][$stage] ?? 'Đã có vận đơn / cần xác minh');
        }

        return ['cn_warehouse' => 'Đối khớp kiện tại kho TQ', 'vn_warehouse' => $case->category === 'missing_package' ? 'Thiếu kiện khi nhận lô' : ($stage === 'damage_inspection' ? 'Hư hỏng trong giao nhận' : 'Thiếu / sai sản phẩm trong kiện'), 'refund' => 'Hoàn tiền / bồi thường có phê duyệt'][$case->type] ?? app(SupportCatalog::class)->displayGroups()[app(SupportCatalog::class)->key($case)]['label'];
    }

    public function admin(User $user): bool
    {
        return app(PermissionService::class)->isSuperAdmin($user);
    }

    public function canAct(User $user, ?string $department, string $permission = 'update'): bool
    {
        return app(PermissionService::class)->allows($user, 'support_cases.'.$permission) && ($this->admin($user) || $department === null || app(SupportWorkAccess::class)->department($user) === $department);
    }

    public function verificationComplete(SupportCase $case, string $stage): bool
    {
        if (CaseWorkItem::whereIn('support_case_id', [$case->id, ...app(CaseModuleService::class)->linkedIds($case)])->where('required', true)->whereNull('details->approval_request_id')->whereNotIn('kind', ['source_update', 'return', 'exchange', 'reshipment'])->whereNotIn('status', ['completed', 'rejected'])->exists()) {
            return false;
        }
        // Stopped work remains in history, but is not verification evidence after reopening.
        foreach ($this->verificationSteps($case, $stage) as $step) {
            if (! CaseWorkItem::whereIn('support_case_id', [$case->id, ...app(CaseModuleService::class)->linkedIds($case)])->where('kind', $step['kind'])->where('department', $step['department'])->whereIn('status', ['completed', 'rejected'])->whereNull('details->customer_withdrawal')->whereNotNull('result')->whereNotNull('evidence_attachment_id')->exists()) {
                return false;
            }
        }

        return true;
    }

    public function assertStep(SupportCase $case, User $user, string $key): array
    {
        $context = app(CaseInvestigationService::class)->inspect($case->fresh(), $user);
        $step = collect($context['procedure']['steps'])->firstWhere('key', $key);
        abort_unless($step && $step['unlocked'], 422, CaseModuleService::incident($case) ? 'Chưa hoàn tất bước trước: cần kết quả và chứng cứ của đúng bộ phận.' : 'Hành động chưa đủ điều kiện về tiếp nhận, trạng thái hoặc phê duyệt. Các công việc xác minh độc lập không chặn nhau.');

        return $step;
    }

    public function assertResolution(SupportCase $case, User $user, string $plan): void
    {
        abort_unless($this->canAct($user, CaseModuleService::incident($case) ? $case->department : 'customer_service'), 403, 'Người quản lý đúng bộ phận tổng hợp phương án; không ghi kết quả thay bộ phận khác.');
        if ($plan !== 'investigate') {
            $context = app(CaseInvestigationService::class)->inspect($case->fresh(), $user);
            if ($plan === 'cancel') {
                abort_unless($case->type === 'cancel' && ! in_array($context['guidance']['stage'], ['dispatched', 'china_warehouse', 'international', 'vietnam_warehouse', 'last_mile', 'delivered'], true), 422, 'Nguồn đã có giao nhận: xem xét thu hồi/đổi/trả, không dùng hủy trực tiếp.');
            }
            abort_unless($this->verificationComplete($case, $context['guidance']['stage']), 422, 'Chưa đủ kết quả xác minh và chứng cứ của các bộ phận để trình phương án.');
        }
    }
}
