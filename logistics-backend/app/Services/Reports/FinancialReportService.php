<?php

namespace App\Services\Reports;

final class FinancialReportService
{
    public function __construct(
        private readonly SalesReporting $sales,
        private readonly CashCollectionReporting $cash,
        private readonly ReceivablesReporting $receivables,
        private readonly FreightContributionReporting $freight,
        private readonly FinancialReconciliationReporting $quality,
    ) {}

    public function report(array $input): array
    {
        $s = new FinancialReportScope($input);
        $previous = $s->previous();
        $current = $this->totals($s);
        $old = $this->totals($previous);
        $labels = ['sales' => 'Tổng cấu phần dương (gồm hàng hóa, cọc)', 'services' => 'Cước Trung–Việt và phụ phí quản trị',
            'adjustments' => 'Điều chỉnh / cấn trừ', 'payable' => 'Tổng tiền phải trả theo phiếu', 'cash' => 'Tiền thực nhận trong kỳ',
            'remaining' => 'Công nợ hiện tại của tập phiếu', 'confirmedCost' => 'Giá vốn phân bổ đã xác nhận',
            'contribution' => 'Chênh lệch cước có giá vốn', 'coverage' => 'Bao phủ giá vốn (%)', 'orders' => 'Số đơn', 'vouchers' => 'Số phiếu', 'packages' => 'Số kiện',
            'deposit_received' => 'Đặt cọc thực nhận', 'voucher_payment' => 'Tiền mới thanh toán phiếu', 'wallet_topup' => 'Nạp ví thực nhận',
            'wallet_used' => 'Dùng ví (cấn trừ nội bộ)', 'qa_cod' => 'COD QA (loại khỏi tiền thực nhận)',
            'postpaid' => 'Trả sau được phê duyệt', 'cod' => 'COD còn phải thu', 'overdue' => 'Trả sau quá hạn có căn cứ',
            'costPackages' => 'Số kiện trong phạm vi giá vốn', 'costCoveredPackages' => 'Số kiện đã có giá vốn xác nhận'];
        $metrics = [];
        foreach ($labels as $key => $label) {
            $value = $current[$key] ?? null;
            $prior = $old[$key] ?? null;
            $metrics[] = ['key' => $key, 'label' => $label, 'value' => $value, 'previous' => $prior,
                'changePercent' => $value !== null && $prior !== null && $prior > 0 ? round(($value - $prior) / $prior * 100, 2) : null];
        }
        $sales = $this->sales->timeline($s);
        $cash = $this->cash->timeline($s);
        $oldSales = $this->sales->timeline($previous);
        $oldKeys = $previous->periodKeys();
        $periods = $s->periodKeys();
        $timeline = [];
        foreach ($periods as $index => $period) {
            $timeline[] = ['period' => $period, 'sales' => $sales[$period] ?? 0, 'cash' => $cash[$period] ?? 0,
                'previousSales' => isset($oldKeys[$index]) ? ($oldSales[$oldKeys[$index]] ?? 0) : null];
        }

        return ['version' => 2, 'timezone' => $s->timezone, 'generatedAt' => now('UTC')->toIso8601String(),
            'dateFrom' => $s->from->copy()->setTimezone($s->timezone)->toDateString(), 'dateTo' => $s->until->copy()->subSecond()->setTimezone($s->timezone)->toDateString(),
            'metrics' => $metrics, 'timeline' => $timeline, 'groups' => [...$this->sales->groups($s), ...$this->cash->groups($s), ...$this->freight->groups($s)],
            'sales' => $this->sales->rows($s), 'components' => $this->sales->components($s), 'cash' => $this->cash->rows($s), 'receivables' => $this->receivables->rows($s),
            'freight' => $this->freight->rows($s), 'quality' => $this->quality->rows($s), 'notes' => self::notes()];
    }

    private function totals(FinancialReportScope $s): array
    {
        return [...$this->sales->totals($s), ...$this->cash->totals($s), ...$this->receivables->totals($s), ...$this->freight->totals($s)];
    }

    public static function notes(): array
    {
        return [
            'Đơn vị VND; dữ liệu lưu UTC, kỳ báo cáo theo Asia/Bangkok (+07), khoảng ngày đầu kỳ đến trước ngày kế tiếp cuối kỳ.',
            'Doanh số: cấu phần phiếu waiting_payment/partial_paid/paid theo created_at. Hàng hóa, đặt cọc, ship nội địa Trung Quốc/Việt Nam tách riêng; không phải doanh thu thuần kế toán.',
            'Nếu có phiếu thiếu toàn bộ dòng cấu phần, KPI cấu phần dương/cấn trừ/dịch vụ trả Chưa đủ dữ liệu. Tổng phải trả vẫn theo chứng từ; sai lệch cấu phần được trình bày trong mục đối soát.',
            'Cước/dịch vụ quản trị = shipping_fee + weight_fee + surcharge; ship nội địa chưa có bằng chứng principal/agent nên để ngoài doanh thu dịch vụ. Không ghi nhận lợi nhuận ròng.',
            'Tiền thực nhận: payment_transactions confirmed theo received_at, loại customer_balance và GHN QA; cộng nạp ví có intent completed, ledger và webhook processed theo occurred_at. Không cộng intent/webhook của thanh toán phiếu lần nữa.',
            'Phân bổ tiền thu theo dịch vụ: Chưa phân bổ. Không gán toàn bộ thanh toán phiếu cho một dịch vụ. Phương thức chưa có chứng từ ngân hàng không tự gọi là tiền vào ngân hàng.',
            'Công nợ là số dư hiện tại max(total_amount − paid_amount, 0) của tập phiếu tạo trong kỳ; không phải snapshot công nợ lịch sử. So sánh kỳ trước cũng là số dư hiện tại của tập phiếu kỳ trước.',
            'Kỳ trước có cùng số ngày lịch ngay trước kỳ chọn. Biểu đồ ghép các nhóm thời gian theo thứ tự trong kỳ, điền 0 cho nhóm không phát sinh; nhóm không có kỳ trước tương ứng để trống.',
            'due_at chỉ dùng từ phê duyệt trả sau còn hiệu lực hoặc đã giao việc/bàn giao, chưa thu hồi/hoàn hàng. Không có hạn: Chưa xác định hạn. COD approved không phải tiền đã thu; GHN staging không xác nhận tiền ngân hàng.',
            'Lọc dịch vụ/tuyến/giá vốn chọn tập phiếu có kiện phù hợp; tổng phiếu vẫn gồm tất cả cấu phần. Phân tích cước và giá vốn chỉ gồm kiện phù hợp, không phân bổ hàng hóa cấp phiếu theo suy đoán.',
            'Giá vốn: allocation confirmed VND nối đúng kiện CN qua kiện VN, loại quan hệ sử dụng kiện mơ hồ. CNY thiếu hợp đồng snapshot tỷ giá: Chưa đủ dữ liệu; không dùng tỷ giá hiện hành.',
            'Giá vốn dự kiến hiển thị ở cấp lô, không cộng lặp cho từng kiện. Chênh lệch cước = cước snapshot kiện − allocation confirmed trong phạm vi bao phủ; không phải lãi thực nhận.',
            'Demo xác định qua cờ is_demo của dịch vụ/tuyến/đối tác/bảng giá vốn và quan hệ bảng cước đã áp dụng. Phiếu hỗn hợp có demo được loại toàn phiếu khi không chọn demo; legacy không tự gắn demo.',
            'Kho NULL thuộc Chưa xác định. Số đơn distinct từ order_id của phiếu/kiện; số phiếu và số kiện đếm riêng. Đối soát chỉ cảnh báo, không sửa lịch sử.',
        ];
    }
}
