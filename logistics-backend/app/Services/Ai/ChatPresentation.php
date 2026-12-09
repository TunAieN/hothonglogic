<?php

namespace App\Services\Ai;

/** Localizes server-owned tracking projections without sending customer data to AI. */
class ChatPresentation
{
    public function localize(array $reply, string $message, array $history = []): array
    {
        $language = $message;
        foreach (array_reverse($history) as $turn) {
            if ($turn['role'] === 'user') $language .= ' '.$turn['text'];
        }
        if (! preg_match('/\b(in English|English please|tiếng Anh)\b/iu', $language)) return $reply;
        if (! empty($reply['cards'])) $reply['text'] = 'The information below comes from the system. Review the results and available actions.';
        $labels = [
            'Cần thông tin kiện hàng'=>'Shipment reference required',
            'Vui lòng cung cấp mã vận đơn hoặc mã đơn hàng.'=>'Please provide your tracking number or order code so I can look up the shipment owned by your account.',
            'Cần mã đơn hàng'=>'Order code required', 'Bạn muốn tra cứu mã đơn nào?'=>'Which order code would you like to check?',
            'Đăng nhập để tra cứu'=>'Sign in to look up your data',
            'Vui lòng đăng nhập để tra cứu dữ liệu thuộc tài khoản của bạn.'=>'Please sign in to access data owned by your account.',
            'Không tìm thấy thông tin'=>'Information not found',
            'Không tìm thấy dữ liệu thuộc tài khoản của bạn. Vui lòng kiểm tra lại mã.'=>'No matching data was found in your account. Please check the reference.',
            'Chưa có dữ liệu'=>'No data found', 'Không tìm thấy dữ liệu phù hợp thuộc tài khoản của bạn.'=>'No matching data was found in your account.',
            'Hướng dẫn'=>'Instructions', 'Kết quả'=>'Result', 'Trạng thái'=>'Status',
            'Vị trí hiện tại'=>'Current location', 'Vận đơn'=>'Tracking number', 'Đơn hàng'=>'Order',
            'Cập nhật'=>'Updated', 'Chưa xác nhận'=>'Not yet confirmed', 'Chưa có thời gian xác nhận'=>'No confirmed timestamp',
            'Chưa có mã'=>'No reference available', 'Đã ghi nhận'=>'Recorded',
            'Đã giao'=>'Delivered', 'Đã đến kho Việt Nam'=>'Received at the Vietnam warehouse',
            'Lô đã đến Việt Nam'=>'Shipment batch arrived in Vietnam', 'Đã nhận tại kho Trung Quốc'=>'Received at the China warehouse',
            'Kho Việt Nam nhận kiện'=>'Vietnam warehouse received the parcel', 'Kho Trung Quốc nhận kiện'=>'China warehouse received the parcel',
            'Số dư ví'=>'Wallet balance', 'Cần thanh toán'=>'Outstanding balance', 'Ví và công nợ'=>'Wallet and outstanding balance',
            'Tổng tiền'=>'Total', 'Đã trả'=>'Paid', 'Còn lại'=>'Remaining',
        ];
        if (empty($reply['cards'])) return $reply;
        foreach ($reply['cards'] as &$card) {
            $card['title'] = $labels[$card['title']] ?? $card['title'];
            $fields = [];
            foreach ($card['fields'] as $key=>$value) $fields[$labels[$key] ?? preg_replace('/^Mốc /u', 'Event ', $key)] = $labels[$value] ?? $value;
            $card['fields'] = $fields;
        }
        unset($card);
        return $reply;
    }
}
