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
        $labels = ['sales' => 'Tổng cấu phần dương (gồm hàng hóa, cọc)', 'services' => 'Cước Trung–Việt, phí mua hộ, dịch vụ gia tăng và phụ phí quản trị',
            'adjustments' => 'Điều chỉnh / cấn trừ', 'payable' => 'Tổng tiền phải trả theo phiếu', 'cash' => 'Tiền thực nhận trong kỳ',
            'remaining' => 'Công nợ hiện tại của tập phiếu', 'confirmedCost' => 'Giá vốn phân bổ đã xác nhận',
            'contribution' => 'Chênh lệch cước có giá vốn', 'coverage' => 'Bao phủ giá vốn (%)', 'orders' => 'Số đơn', 'vouchers' => 'Số phiếu', 'packages' => 'Số kiện',
            'deposit_received' => 'Đặt cọc thực nhận', 'voucher_payment' => 'Tiền mới thanh toán phiếu', 'wallet_topup' => 'Nạp ví thực nhận',
            'wallet_used' => 'Dùng ví (cấn trừ nội bộ)', 'qa_cod' => 'COD QA (loại khỏi tiền thực nhận)',
            'postpaid' => 'Trả sau được phê duyệt', 'cod' => 'COD còn phải thu', 'overdue' => 'Trả sau quá hạn có căn cứ',
            'costPackages' => 'Số kiện trong phạm vi giá vốn', 'costCoveredPackages' => 'Số kiện đã có giá vốn xác nhận'];
        $labels+=['goods_reductions'=>'Giảm tiền hàng đã ghi sổ trong kỳ (sau đảo)', 'purchase_fee_reductions'=>'Giảm phí mua hộ đã ghi sổ trong kỳ (sau đảo)',
            'adjustment_reversals'=>'Chứng từ đảo khoản giảm trong kỳ', 'refund_external'=>'Hoàn ra ngoài có chứng từ trong kỳ',
            'refund_wallet'=>'Hoàn vào ví trong kỳ còn hiệu lực', 'net_external_cash'=>'Thực nhận trừ hoàn ra ngoài trong kỳ'];
        $metrics = [];
        $labels += ['vasRevenue' => 'Phí dịch vụ gia tăng sau điều chỉnh', 'vasConfirmedCost' => 'Giá vốn dịch vụ gia tăng đã đủ căn cứ',
            'vasContribution' => 'Chênh lệch dịch vụ gia tăng có đủ giá vốn', 'vasCostCoverage' => 'Bao phủ giá vốn dịch vụ gia tăng (%)'];
        $labels += ['taxBilled' => 'Thuế đã lập phiếu theo ngày lập', 'taxRecovered' => 'Thuế thu lại theo phân bổ trong kỳ',
            'partnerTaxSettled' => 'Thuế đã quyết toán đối tác theo ngày chứng từ'];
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
            'metrics' => $metrics, 'timeline' => $timeline, 'groups' => [...$this->sales->groups($s), ...$this->cash->groups($s), ...$this->freight->groups($s), ...app(FinancialAdjustmentReporting::class)->groups($s), ...app(ValueAddedReporting::class)->groups($s)],
            'sales' => $this->sales->rows($s), 'components' => $this->sales->components($s), 'cash' => $this->cash->rows($s), 'receivables' => $this->receivables->rows($s),
            'freight' => $this->freight->rows($s), 'quality' => $this->quality->rows($s), 'notes' => self::notes()];
    }

    private function totals(FinancialReportScope $s): array
    {
        $cash=$this->cash->totals($s);$adjustments=app(FinancialAdjustmentReporting::class)->totals($s);
        return [...$this->sales->totals($s), ...$cash, ...$this->receivables->totals($s), ...$this->freight->totals($s), ...$adjustments, ...app(ValueAddedReporting::class)->totals($s),
            ...app(CustomsTaxReporting::class)->management($s),
            'net_external_cash'=>$cash['cash']-$adjustments['refund_external']];
    }

    public static function notes(): array
    {
        return [
            'Đơn vị VND; dữ liệu lưu UTC, kỳ báo cáo theo Asia/Bangkok (+07), khoảng ngày đầu kỳ đến trước ngày kế tiếp cuối kỳ.',
            'Doanh số: cấu phần phiếu waiting_payment/partial_paid/paid theo created_at. Hàng hóa, đặt cọc, ship nội địa Trung Quốc/Việt Nam tách riêng; không phải doanh thu thuần kế toán.',
            'Nếu có phiếu thiếu toàn bộ dòng cấu phần, KPI cấu phần dương/cấn trừ/dịch vụ trả Chưa đủ dữ liệu. Tổng phải trả vẫn theo chứng từ; sai lệch cấu phần được trình bày trong mục đối soát.',
            'Cước/dịch vụ quản trị = shipping_fee + weight_fee + surcharge + purchase_fee + vas_fee + storage_fee; ship nội địa chưa có bằng chứng principal/agent nên để ngoài doanh thu dịch vụ. Không ghi nhận lợi nhuận ròng.',
            'Thuế trên phiếu thuộc nghĩa vụ thanh toán và được trình bày riêng. Phân bổ thuế và quyết toán đối tác nằm ngoài doanh thu, giá vốn và biên dịch vụ. Phân bổ thuế dùng ngày nhận tiền của giao dịch, hoặc ngày ghi sổ với cấn trừ, hoàn và đảo.',
            'Dịch vụ gia tăng dùng khoản phí theo task và chứng từ giảm/đảo trỏ về đúng dòng gốc. Giá vốn chưa có nguồn không được xem là 0. KPI và nhóm VAS chỉ gồm dịch vụ/loại đơn đã lọc; dòng thiếu nguồn không được tự gán khi lọc chi tiết.',
            'Tiền thực nhận: payment_transactions confirmed theo received_at, loại customer_balance và GHN QA; cộng nạp ví có intent completed, ledger và webhook processed theo occurred_at. Không cộng intent/webhook của thanh toán phiếu lần nữa.',
            'Phân bổ tin cậy trình bày cấu phần và nguồn cọc/ví/khoản thu còn áp dụng của tập phiếu, gồm các dịch chuyển và hoàn đã ghi sổ; không phải dòng tiền nhận mới theo kỳ. Nguồn lịch sử chưa phân bổ không tự gán cho dịch vụ. Phương thức thiếu chứng từ ngân hàng không gọi là tiền vào ngân hàng.',
            'Công nợ lấy nghĩa vụ sau điều chỉnh và phân bổ còn hiệu lực; dữ liệu cũ giữ max(total_amount − paid_amount, 0). Đây là số dư hiện tại của tập phiếu, không phải snapshot công nợ lịch sử.',
            'Phiếu có snapshot tài chính dùng nghĩa vụ sau điều chỉnh, đã thanh toán gồm nguồn cọc/ví còn áp dụng. Cọc đã chuyển vào phiếu cuối không cộng lại vào tổng nghĩa vụ; giao dịch cọc gốc vẫn ở dòng tiền ngày thực nhận.',
            'Cấu phần báo cáo gồm dòng gốc và khoản điều chỉnh được ghi sổ liên kết; không sửa giá trị chứng từ gốc. Tổng theo ngày lập phiếu phản ánh điều chỉnh hiện tại; các KPI giảm tiền hàng/phí và đảo chứng từ riêng lấy ngày ghi sổ.',
            'Hoàn ra ngoài cần chứng từ thực hiện; hoàn vào ví là chuyển nghĩa vụ nội bộ, không phải tiền ngân hàng ra. KPI thực nhận trừ hoàn ra ngoài chưa bao gồm dòng hoàn lịch sử chưa có phân bổ tin cậy.',
            'Kỳ trước có cùng số ngày lịch ngay trước kỳ chọn. Biểu đồ ghép các nhóm thời gian theo thứ tự trong kỳ, điền 0 cho nhóm không phát sinh; nhóm không có kỳ trước tương ứng để trống.',
            'due_at chỉ dùng từ phê duyệt trả sau còn hiệu lực hoặc đã giao việc/bàn giao, chưa thu hồi/hoàn hàng. Không có hạn: Chưa xác định hạn. COD approved không phải tiền đã thu; GHN staging không xác nhận tiền ngân hàng.',
            'Lọc dịch vụ/tuyến/giá vốn chọn tập phiếu có kiện phù hợp; tổng phiếu vẫn gồm tất cả cấu phần. Phân tích cước và giá vốn chỉ gồm kiện phù hợp, không phân bổ hàng hóa cấp phiếu theo suy đoán.',
            'Giá vốn: allocation confirmed VND nối đúng kiện CN qua kiện VN, loại quan hệ sử dụng kiện mơ hồ. CNY thiếu hợp đồng snapshot tỷ giá: Chưa đủ dữ liệu; không dùng tỷ giá hiện hành.',
            'Giá vốn dự kiến hiển thị ở cấp lô, không cộng lặp cho từng kiện. Chênh lệch cước = cước snapshot kiện − allocation confirmed trong phạm vi bao phủ; không phải lãi thực nhận.',
            'Demo xác định qua cờ is_demo của dịch vụ/tuyến/đối tác/bảng giá vốn và quan hệ bảng cước đã áp dụng. Main Local mặc định tính cả nghiệp vụ dùng danh mục demo và lọc mã kiểm thử. Production mặc định loại toàn phiếu có danh mục demo.',
            'Kho NULL thuộc Chưa xác định. Số đơn distinct từ order_id của phiếu/kiện; số phiếu và số kiện đếm riêng. Đối soát chỉ cảnh báo, không sửa lịch sử.',
        ];
    }
}
