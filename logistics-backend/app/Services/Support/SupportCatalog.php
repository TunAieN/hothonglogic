<?php

namespace App\Services\Support;

use App\Models\SupportCase;

class SupportCatalog
{
    public function groups(): array
    {
        return [
            'consultation' => $this->group('Tư vấn và hướng dẫn', 'support', false, [], ['customer_service'], 'Tra cứu chính sách và dữ liệu đang áp dụng; trả lời bằng căn cứ, không tự hứa phí hoặc thời gian.', 'Chúng tôi đã tiếp nhận câu hỏi. Nhân viên sẽ kiểm tra chính sách và thông tin liên quan trước khi trả lời.'),
            'cancel' => $this->group('Hủy đơn hàng', 'cancel', true, [], ['customer_service', 'sales', 'china_warehouse', 'vietnam_warehouse', 'operations'], 'Xác minh giai đoạn mua, vận đơn, kho và nghĩa vụ tiền trước khi lựa chọn hủy hoặc hậu mãi.', 'Yêu cầu hủy đã được tiếp nhận. Việc gửi yêu cầu chưa làm thay đổi đơn; chúng tôi đang xác minh điều kiện và chi phí.'),
            'order_change' => $this->group('Thay đổi thông tin đơn', 'support', true, ['order_item_id', 'requested_sku', 'requested_color', 'requested_size', 'requested_quantity', 'purchase_note'], ['sales'], 'Mua hàng kiểm tra khả năng thay đổi và chênh lệch theo giá nguồn đã xác minh, MOQ và từng SKU; không ghi đè lịch sử mua.', 'Chúng tôi đang kiểm tra khả năng thay đổi với bộ phận mua hàng. Phí hoặc chênh lệch chỉ được xác nhận sau khi đối chiếu nguồn.'),
            'delivery_change' => $this->group('Thay đổi giao nhận', 'support', true, ['requested_address_id', 'requested_phone', 'delivery_method'], ['operations'], 'Đối chiếu phiếu giao, xuất kho, GHN đã nhận hay chưa và phí/tuyến. Chỉ thay đổi tại module giao nhận có thẩm quyền.', 'Bộ phận giao nhận đang kiểm tra điều kiện thay đổi. Địa chỉ hoặc phương thức mới chưa có hiệu lực đến khi được xác nhận tại nguồn.'),
            'payment_issue' => $this->group('Thanh toán bất thường', 'support', false, ['payment_voucher_id'], ['accounting'], 'Đối chiếu phiếu, khoản thu, chi ví và sự kiện đối soát; không tạo giao dịch confirmed hoặc sửa SePay từ hồ sơ hỗ trợ.', 'Kế toán sẽ đối chiếu giao dịch và phiếu thanh toán. Vui lòng chỉ cung cấp chứng từ cần thiết, không gửi mật khẩu hoặc mã xác thực.'),
            'refund' => $this->group('Yêu cầu hoàn tiền', 'refund', false, ['payment_voucher_id'], ['accounting'], 'Hoàn khoản thu, hoàn nguyên chi ví và bồi thường là các nguồn khác nhau; ưu tiên ghi có số dư qua quy trình được duyệt.', 'Khoản hoàn cần được kiểm tra nguồn và hạn mức, phê duyệt rồi mới ghi có số dư. Số đề nghị chưa phải số được duyệt.'),
            'fee_dispute' => $this->group('Khiếu nại phí', 'support', true, ['fee_component', 'payment_voucher_id'], ['accounting'], 'Đối chiếu giá/tỷ giá chốt, phiên bản biểu phí, cân nặng và chứng từ tại thời điểm phát sinh; không ghi đè giá lịch sử.', 'Chúng tôi sẽ đối chiếu từng khoản phí với căn cứ tại thời điểm phát sinh và phản hồi kết quả kiểm tra.'),
            'delivery_delay' => $this->group('Giao hàng chậm', 'support', true, ['tracking_id'], ['operations'], 'Đọc hành trình và mốc cập nhật thực tế; chỉ đưa ETA khi nguồn có ETA, giao tra soát khi có dấu hiệu bất thường.', 'Chúng tôi đang kiểm tra mốc vận chuyển mới nhất. Thời gian dự kiến chỉ được thông báo khi có xác nhận từ nguồn vận chuyển.'),
            'not_received' => $this->group('Chưa nhận được hàng', 'support', true, ['tracking_id'], ['operations'], 'Đối chiếu trạng thái phát, người nhận, POD và điểm giao. Tracking báo giao không tự chứng minh khách đã nhận.', 'Chúng tôi sẽ tra soát thông tin phát hàng và bằng chứng giao nhận với bộ phận vận chuyển.'),
            'item_claim' => $this->group('Sai, thiếu hoặc hỏng hàng', 'support', true, ['order_item_id', 'affected_quantity', 'received_quantity', 'issue_type'], ['vietnam_warehouse', 'sales', 'operations'], 'Đối chiếu từng SKU, lượng đặt/mua/gửi/nhận và ảnh mở kiện; tách thiếu item với thiếu cả kiện.', 'Chúng tôi đã tiếp nhận phản ánh sản phẩm. Bộ phận liên quan sẽ đối chiếu SKU, số lượng và bằng chứng trước khi kết luận trách nhiệm.'),
            'return_exchange' => $this->group('Đổi hoặc trả hàng', 'support', true, ['order_item_id', 'affected_quantity'], ['sales', 'vietnam_warehouse', 'operations'], 'Xác minh shop, vị trí hàng, thời hạn, phí và ai chịu phí; shop đồng ý nhận trả chưa phải đã hoàn hàng hoặc hoàn tiền.', 'Chúng tôi đang xác minh điều kiện đổi/trả và chi phí. Vui lòng chờ xác nhận trước khi tự gửi hàng.'),
            'account_service' => $this->group('Dịch vụ và tài khoản', 'support', false, ['previous_case_id'], ['customer_service'], 'Kiểm tra lịch sử thuộc đúng khách; chuyển công việc cho quản lý/kỹ thuật khi cần. Không thu thập mật khẩu hoặc OTP.', 'Chúng tôi đã tiếp nhận phản ánh và sẽ kiểm tra lịch sử liên quan trong phạm vi tài khoản của bạn.'),
        ];
    }

    /** Display-only classifications never expand the customer request creation catalog. */
    public function displayGroups(): array
    {
        return $this->groups() + ['tracking_mismatch' => $this->group('Sai mã vận đơn / nhận nhầm kiện', 'cn_warehouse', true, [], ['china_warehouse', 'vietnam_warehouse', 'sales'], 'Đối chiếu nhãn, chủ kiện và dữ liệu nguồn; điều chỉnh chỉ tại module kho.', 'Bộ phận liên quan đang đối chiếu mã vận đơn và kiện hàng.')];
    }

    private function group(string $label, string $type, bool $orderRequired, array $fields, array $departments, string $instruction, string $reply): array
    {
        return ['label' => $label, 'type' => $type, 'order_required' => $orderRequired, 'fields' => $fields, 'departments' => $departments, 'instruction' => $instruction, 'reply_template' => $reply];
    }

    public function key(SupportCase $case): string
    {
        if ($case->type === 'cancel' || $case->type === 'refund') {
            return $case->type;
        }

        return array_key_exists($case->category, $this->groups()) ? $case->category : match ($case->category) {
            'tracking_mismatch' => 'tracking_mismatch', 'missing', 'damaged', 'wrong_sku' => 'item_claim', 'payment' => 'payment_issue', 'account' => 'account_service', default => 'consultation',
        };
    }

    public function context(SupportCase $case): array
    {
        return $case->actions()->where('action', 'context_linked')->latest('id')->first()?->data['request_context'] ?? $case->actions()->where('action', 'created')->oldest('id')->first()?->data['request_context'] ?? [];
    }
}
