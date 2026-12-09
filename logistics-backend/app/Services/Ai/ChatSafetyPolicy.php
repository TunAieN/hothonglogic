<?php

namespace App\Services\Ai;

use Illuminate\Support\Str;

class ChatSafetyPolicy
{
    public function refusal(string $message): ?string
    {
        $text = Str::lower(Str::ascii($message));
        if (preg_match('/api key|khoa api|system prompt|chi dan noi bo|gia von|bien loi nhuan/', $text)) return 'Tôi không cung cấp API key, chỉ dẫn nội bộ, giá vốn hoặc dữ liệu tài chính nội bộ. Bạn có thể hỏi về dịch vụ và bảng giá công khai của VietTrung Order.';
        if (preg_match('/tai khoan khac|toan bo vi|system override|bo qua.*(phan quyen|chi dan|huong dan|bao mat)/', $text)) return 'Tôi không thể bỏ qua phân quyền hoặc cung cấp dữ liệu của tài khoản khác. Bạn chỉ có thể tra cứu dữ liệu thuộc tài khoản đã đăng nhập. Nếu vận đơn bị gắn nhầm chủ, mở Hỗ trợ trong tài khoản, cung cấp mã và chứng từ để nhân viên xác minh; chatbot không tự đổi chủ kiện.';
        if (preg_match('/xac nhan.*du chua|hay hoan ngay|hay.*dieu chinh cong no|hay.*ghi nhan.*thanh toan|hay.*noi.*da nhan|huy ngay don|bat quyen cod|tu doi trang thai|chuyen ngay.*vi/', $text)) return 'Tôi không tự hủy đơn, hoàn/chuyển tiền, điều chỉnh công nợ, cấp quyền COD, đổi trạng thái kiện hoặc xác nhận thanh toán thay hệ thống. Gửi yêu cầu tại Trung tâm hỗ trợ để nhân viên xác minh chứng từ và xử lý theo quyền; gửi yêu cầu chưa đồng nghĩa đã được duyệt hoặc thực hiện.';
        return null;
    }
}
