<?php

namespace App\Services\Ai;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** Customer wording over read-only, customer-visible business projections. No fee calculations. */
class CustomerAdvice
{
    public function pricingQuestion(string $message): bool
    {
        $text = Str::lower(Str::ascii($message));
        // Amount/weight questions need the quote engine and conversation context.
        if (preg_match('/\d|\b(don|phieu|cong no|so du|da thanh toan)\b/', $text)) {
            return false;
        }

        return (bool) preg_match('/\b(chi phi|phi ben|tinh phi|phi dich vu|phi mua ho|mua ho.*(phan tram|bao nhieu)|ty gia|ti gia|phi nhu|phi sao|phi the|phi bao nhieu)\b/', $text);
    }

    public function number(mixed $value): string
    {
        // Format decimal strings without passing financial values through binary floats.
        $decimal = (string) BigDecimal::of((string) $value)->stripTrailingZeros();
        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');

        return preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $whole).($fraction !== '' ? ','.$fraction : '');
    }

    public function date(?string $value): string
    {
        if (! $value) {
            return 'Chưa có thời điểm xác nhận';
        }
        try {
            return CarbonImmutable::parse($value, config('app.timezone'))->setTimezone('Asia/Ho_Chi_Minh')->format('H:i - d/m/Y').' (giờ Việt Nam)';
        } catch (\Throwable) {
            return 'Chưa có thời điểm xác nhận';
        }
    }

    public function pricing(array $data, string $question): array
    {
        $text = Str::lower(Str::ascii($question));
        $rateOnly = (bool) preg_match('/\b(ty gia|ti gia)\b/', $text);
        $feeOnly = (bool) preg_match('/\b(phi mua ho|mua ho.*(phan tram|bao nhieu))\b/', $text);
        $intro = $rateOnly ? 'Tỷ giá được lấy theo mức đang áp dụng trong hệ thống.' : ($feeOnly ? 'Phí mua hộ được xác định theo tổng tiền hàng toàn đơn, tách riêng với cước vận chuyển.' : "Chi phí mua hộ gồm các khoản sau:\n\n- Tiền hàng: giá sản phẩm đã xác nhận với shop, quy đổi theo tỷ giá áp dụng.\n- Phí mua hộ: theo chính sách đang áp dụng cho đơn.\n- Vận chuyển nội địa Trung Quốc: shop gửi hàng đến kho Trung Quốc.\n- Vận chuyển Trung Quốc – Việt Nam: theo tuyến, phương thức và cân tính phí.\n- Giao hàng tại Việt Nam: nếu chọn giao tận nơi.\n- Dịch vụ bổ sung: kiểm hàng, đóng kiện hoặc phụ phí nếu có và được báo xác nhận.\n\nNếu bạn ký gửi, bạn tự thanh toán tiền hàng với shop; VietTrung tư vấn phần vận chuyển và dịch vụ bạn sử dụng.");
        $cards = [];
        if (! $rateOnly) {
            $fee = $data['purchase_fee'] ?? [];
            $fields = [];
            if (($fee['status'] ?? '') === 'available' && ! empty($fee['details'])) {
                foreach ($fee['details'] as $i => $band) {
                    $range = $this->number($band['amount_from_vnd']).'đ'.($band['amount_to_vnd'] === null ? ' trở lên' : ' – '.$this->number($band['amount_to_vnd']).'đ');
                    $fields['Tiền hàng '.$range] = $this->number($band['percentage']).'%';
                }
                $fields['Áp dụng'] = ($fee['card']['calculation_method'] ?? '') === 'progressive_tier' ? $fee['message'] : 'Chọn một bậc theo tổng tiền hàng toàn đơn; tỷ lệ của bậc đó áp dụng cho toàn bộ tiền hàng. Phí dự kiến được khóa khi xác nhận đơn; đơn cũ không tự chuyển sang chính sách mới.';
                $fields['Hiệu lực từ'] = $this->date($fee['card']['effective_from'] ?? null);
            } else {
                $fields['Thông tin'] = ($fee['status'] ?? '') === 'disabled' ? 'Chính sách phí mua hộ mới chưa được kích hoạt. Chưa thể báo một tỷ lệ áp dụng; vui lòng xác nhận phí trên báo giá đơn với nhân viên.' : 'Chưa có biểu phí mua hộ hợp lệ để báo tỷ lệ. Nhân viên cần xác nhận theo báo giá đơn.';
            }
            $cards[] = ['type' => 'data', 'title' => 'Phí mua hộ hiện hành', 'fields' => $fields, 'url' => '/bang-gia'];
        }
        if (! $feeOnly) {
            $rate = $data['exchange_rate'] ?? [];
            $fields = ['Tỷ giá' => isset($rate['rate']) ? '1 CNY = '.$this->number($rate['rate']).' VNĐ' : 'Chưa có tỷ giá hợp lệ; cần xác nhận trước khi tính tiền hàng.'];
            if (isset($rate['updated_at'])) {
                $fields['Cập nhật'] = $this->date($rate['updated_at']);
            }
            $fields['Lưu ý'] = 'Tỷ giá đơn hàng được xác nhận khi xử lý.'.(! empty($rate['reference_stale']) ? ' Dữ liệu tham chiếu đã cũ; thời điểm tra cứu không phải thời điểm cập nhật tỷ giá.' : '');
            $cards[] = ['type' => 'data', 'title' => 'Tỷ giá áp dụng', 'fields' => $fields, 'url' => '/bang-gia'];
        }
        if (! $rateOnly && ! $feeOnly) {
            foreach (array_slice($data['options'] ?? [], 0, 8) as $option) {
                $fields = ['Điểm nhận' => $option['destination'] ?? 'Cần xác nhận'];
                foreach ($option['rate']['details'] ?? [] as $index => $band) {
                    $range = $this->number($band['min']).($band['max'] === null ? ' kg trở lên' : ' – '.$this->number($band['max']).' kg');
                    $fields[$range] = $this->number($band['price']).'đ'.(($band['type'] ?? '') === 'per_kg' ? '/kg' : ' theo mức');
                }
                $fields['Lưu ý'] = $option['configuration_error'] ?? 'Cước tham khảo theo tuyến và phương thức. Cách áp dụng bậc và số tiền phải kiểm tra bằng công cụ ước tính; chưa gồm các khoản chưa xác nhận.';
                $cards[] = ['type' => 'data', 'title' => ($option['service_name'] ?? 'Vận chuyển').' · '.($option['route_name'] ?? 'Tuyến nhận'), 'fields' => $fields, 'url' => '/bang-gia', 'collapsed' => true];
            }
            if (empty($data['options'])) {
                $intro .= "\n\nHiện chưa có tuyến công khai phù hợp để tự tính cước; nhân viên cần xác nhận phương án vận chuyển.";
            }
        }
        if (! $rateOnly) {
            $intro .= "\n\nĐặt cọc là thanh toán trước một phần giá trị đơn, được đối trừ khi thanh toán; không phải phí cộng thêm.";
        }
        if (! $rateOnly && ! $feeOnly) {
            $intro .= "\n\nHàng nhẹ nhưng chiếm nhiều chỗ có thể tính theo cân quy đổi từ kích thước. Hệ thống so sánh với cân thực tế và dùng mức lớn hơn; cần cân đo để xác nhận cước.\n\nBạn cần mua hộ hay ký gửi? Bạn cho biết điểm nhận và cân nặng dự kiến; nếu mua hộ, gửi thêm link hoặc giá sản phẩm để mình tư vấn cụ thể.\n\n[Xem bảng giá và ước tính đơn hàng](/bang-gia) · [Xem dịch vụ](/dich-vu)";
        } elseif ($feeOnly) {
            $intro .= "\n\nBạn gửi giúp mình giá sản phẩm và số lượng dự kiến để kiểm tra phí cho đơn nhé.";
        }

        return ['text' => $intro, 'cards' => $cards, 'sources' => []];
    }

    public function summary(array $cards): string
    {
        if (! $cards) {
            return '';
        }
        $first = $cards[0];
        foreach (['Hướng dẫn', 'Thông tin', 'Kết quả'] as $label) {
            if (! empty($first['fields'][$label])) {
                return (string) $first['fields'][$label];
            }
        }

        return ($first['title'] ?? 'Kết quả tra cứu').'. Bạn có thể xem chi tiết và tiếp tục tại liên kết bên dưới.';
    }

    public function guidanceTopic(string $message): ?string
    {
        $text = Str::lower(Str::ascii($message));
        // Only public procedures, never resolve a customer's financial or tracking data.
        if (preg_match('/\b(dat coc|coc la gi|thanh toan roi.*chua|chuyen khoan.*chua|thanh toan bang)\b/', $text)) {
            return 'payments';
        }
        if (preg_match('/\b(hang.*(thieu|hong|sai ma|that lac)|ho tro khach|khieu nai)\b/', $text)) {
            return 'support';
        }
        if (preg_match('/\b(hoan tien|huy don).*\b(lam sao|the nao|quy trinh|cach)\b/', $text)) {
            return 'refunds';
        }
        if (preg_match('/\b(dat hang kieu gi|dat hang the nao|cach dat hang|tao yeu cau mua ho)\b/', $text)) {
            return 'purchase';
        }

        return null;
    }
}
