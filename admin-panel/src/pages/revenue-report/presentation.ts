import dayjs from 'dayjs';
import type { FinancialReport, FinancialRow, RevenueReportInput } from './api';

export const money = (value?: number | null) => value == null ? 'Chưa đủ dữ liệu' : `${value.toLocaleString('vi-VN', { maximumFractionDigits: 0 })} ₫`;
export const number = (value?: number | null) => value == null ? '—' : value.toLocaleString('vi-VN', { maximumFractionDigits: 2 });
export const compactMoney = (value: number) => Math.abs(value) >= 1e9 ? `${number(value / 1e9)} tỷ` : Math.abs(value) >= 1e6 ? `${number(value / 1e6)} tr` : Math.abs(value) >= 1e3 ? `${number(value / 1e3)} nghìn` : `${number(value)} ₫`;

const labels: Record<string, string> = {
  waiting_payment: 'Chưa thanh toán', partial_paid: 'Đã thu một phần', paid: 'Đã thanh toán',
  confirmed: 'Đã xác nhận', estimated: 'Giá vốn dự kiến', missing: 'Chưa chốt giá vốn',
  missing_fx_snapshot: 'Chưa có tỷ giá được chốt', ambiguous_package: 'Cần kiểm tra liên kết kiện', allocation_mismatch: 'Cần đối chiếu phân bổ chi phí',
  cod_approved_not_delivered: 'COD đã duyệt, chưa bàn giao', cod_waiting_collection: 'COD chờ thu hộ', cod_waiting_transfer: 'COD đã giao, chờ chuyển tiền',
  postpaid_unknown_due: 'Trả sau, chưa xác định hạn', postpaid_overdue: 'Trả sau quá hạn', postpaid_not_due: 'Trả sau chưa đến hạn',
  prepayment: 'Chờ thanh toán trước', pickup: 'Nhận tại kho', wallet_used: 'Thanh toán nội bộ từ ví', qa_cod: 'Thu hộ thử nghiệm',
  deposit_received: 'Tiền đặt cọc', voucher_payment: 'Thanh toán phiếu', wallet_topup: 'Tiền nạp ví',
  invoice_mismatch: 'Hóa đơn lệch chi tiết', voucher_reconciliation: 'Phiếu cần đối chiếu', missing_invoice: 'Phiếu đã trả, chưa có hóa đơn', missing_received_at: 'Chưa xác định ngày nhận tiền',
  purchase_fee: 'Phí mua hộ', order_amount: 'Giá trị hàng hóa', weight_fee: 'Cước Trung–Việt', shipping_fee: 'Cước Trung–Việt',
  china_domestic_shipping: 'Phí giao nội địa Trung Quốc', domestic_shipping: 'Phí giao nội địa Việt Nam', surcharge: 'Phụ phí',
  deposit: 'Tiền đặt cọc', shipping_deposit: 'Cọc vận chuyển ký gửi', vas_fee: 'Dịch vụ gia tăng', INSPECTION: 'Kiểm đếm', WOOD_PACKING: 'Đóng gỗ', SHOCK_PROTECTION: 'Chống sốc', deposit_applied: 'Tiền đặt cọc đã cấn trừ', customer_credit: 'Số dư ví đã sử dụng', legacy_reconciliation: 'Điều chỉnh dữ liệu cũ',
  invoice: 'Hóa đơn', transaction: 'Giao dịch', voucher_item: 'Khoản phải trả', invoice_item: 'Chi tiết hóa đơn', order: 'Đơn hàng', voucher: 'Phiếu thanh toán',
  cancelled: 'Đã hủy', voided: 'Đã hủy', pending: 'Chờ xác nhận', issued: 'Đã phát hành', draft: 'Bản nháp',
  bank_transfer: 'Chuyển khoản', cash: 'Tiền mặt', customer_balance: 'Sử dụng ví nội bộ', normal: 'Tiêu chuẩn', fast: 'Nhanh',
};
export const label = (value?: string | null) => value ? labels[value] ?? (/[_/]/.test(value) ? 'Khác' : value.replaceAll('Chưa phân loại', 'Chưa xác định')) : 'Chưa xác định';
export const serviceLabel = (value?: string | null) => !value || value === 'Chưa phân loại' ? 'Chưa xác định dịch vụ' : label(value);
export const serviceReason = 'Chứng từ gốc chưa lưu đủ thông tin để xác định dịch vụ vận chuyển.';
export const statusTone = (status?: string | null) => status === 'paid' || status === 'confirmed' ? 'green' : status === 'partial_paid' ? 'gold' : status === 'cancelled' ? 'default' : 'red';
export const voucherType = (row: FinancialRow) => row.voucherType === 'shipping_deposit' ? 'Cọc vận chuyển ký gửi' : row.voucherType === 'deposit' ? 'Phiếu cọc' : row.status === 'partial_paid' ? 'Thanh toán một phần' : 'Phiếu vận chuyển';

export function businessDate(value?: string | null, withTime = false) {
  if (!value) return 'Chưa xác định';
  const date = new Date(/[zZ]|[+-]\d\d:\d\d$/.test(value) ? value : `${value.replace(' ', 'T')}Z`);
  if (Number.isNaN(date.getTime())) return 'Chưa xác định';
  return new Intl.DateTimeFormat('vi-VN', { timeZone: 'Asia/Bangkok', day: '2-digit', month: '2-digit', year: 'numeric', ...(withTime ? { hour: '2-digit', minute: '2-digit' } as const : {}) }).format(date);
}

export function methodLabel(method?: string | null, provider?: string | null, category?: string | null) {
  const action = category === 'deposit_received' ? 'Đặt cọc' : category === 'wallet_topup' ? 'Nạp ví' : category === 'wallet_used' || method === 'customer_balance' ? 'Thanh toán nội bộ từ ví' : category === 'qa_cod' || method === 'ghn_cod_qa' ? 'Thu hộ thử nghiệm' : 'Thanh toán phiếu';
  const via = method === 'bank_transfer' ? 'qua chuyển khoản' : method === 'cash' ? 'bằng tiền mặt' : '';
  const source = provider === 'sepay' ? 'SePay xác nhận' : method === 'customer_balance' ? 'Không phát sinh tiền mới' : provider === 'ghn_cod_qa' ? 'Không tính vào tiền thực nhận' : 'Xác nhận thủ công';
  return `${action}${via ? ` ${via}` : ''} · ${source}`;
}
export function methodGroup(raw: string) {
  const [method, provider, category] = raw.split(' / ');
  return { method, provider, category, title: methodLabel(method, provider, category) };
}
export const metric = (report: FinancialReport, key: string) => report.metrics.find(m => m.key === key)?.value ?? null;
export const fee = (report: FinancialReport, ...types: string[]) => {
  const rows = report.groups.filter(g => g.dimension === 'fee' && types.includes(g.label));
  return rows.length ? rows.reduce((sum, row) => sum + row.amount, 0) : metric(report, 'services') == null ? null : 0;
};

export const initialFilters = (): RevenueReportInput => ({ dateFrom: dayjs().subtract(29, 'day').format('YYYY-MM-DD'), dateTo: dayjs().format('YYYY-MM-DD'), groupBy: 'WEEK', includeDemo: false });
export const filterKey = (input: RevenueReportInput) => JSON.stringify(Object.fromEntries(Object.entries(input).filter(([key, value]) => !key.startsWith('detail') && key !== 'freightMissingOnly' && value !== undefined).sort()));
export const reportInput = (input: RevenueReportInput): RevenueReportInput => ({ ...input, detailPage: 1, detailPageSize: 10, detailSearch: undefined, freightMissingOnly: undefined });

export function periodLabel(period: string, input?: RevenueReportInput) {
  if (/^\d{4}-W\d{2}$/.test(period)) {
    const [year, week] = period.split('-W').map(Number);
    const jan4 = dayjs(`${year}-01-04`);
    let start = jan4.subtract((jan4.day() + 6) % 7, 'day').add((week - 1) * 7, 'day');
    let end = start.add(6, 'day');
    if (input && start.isBefore(dayjs(input.dateFrom))) start = dayjs(input.dateFrom);
    if (input && end.isAfter(dayjs(input.dateTo))) end = dayjs(input.dateTo);
    return `${start.format('DD/MM')} – ${end.format('DD/MM')}`;
  }
  if (/^\d{4}-\d{2}-\d{2}$/.test(period)) return dayjs(period).format('DD/MM');
  if (/^\d{4}-\d{2}$/.test(period)) return dayjs(`${period}-01`).format('MM/YYYY');
  return period.replace('-Q', ' · Quý ');
}

export const helpSections = [
  { key: 'overview', title: 'Tổng quan', items: [
    ['Tổng tiền theo phiếu phát sinh', 'Tổng tiền khách cần thanh toán theo các phiếu được tạo trong kỳ, sau các khoản cấn trừ. Bao gồm cả phiếu chưa có hóa đơn.'],
    ['Tiền thực nhận trong kỳ', 'Tiền được xác nhận đã nhận trong khoảng ngày chọn, gồm tiền cọc, nạp ví và thanh toán phiếu. Ngày nhận tiền có thể khác ngày tạo phiếu.'],
    ['Số dư còn phải thu', 'Số dư hiện tại của các phiếu được tạo trong kỳ. Đây không phải ảnh chụp công nợ tại một ngày trong quá khứ.'],
    ['Cước vận chuyển Trung–Việt', 'Các dòng cước Trung Quốc – Việt Nam trên phiếu. Không gồm hàng hóa, phí giao nội địa, phụ phí và tiền đặt cọc.'],
  ] },
  { key: 'cash', title: 'Thu tiền & công nợ', items: [
    ['Nạp ví và sử dụng ví', 'Nạp ví tạo ra tiền mới nhận. Sử dụng số dư ví để trả phiếu là thanh toán nội bộ, không cộng thành tiền mới lần nữa.'],
    ['COD và trả sau', 'COD được duyệt vẫn là khoản cần thu, chưa phải tiền đã nhận. Chỉ hiển thị quá hạn khi chứng từ có hạn trả sau hợp lệ.'],
    ['Không trừ trực tiếp hai chỉ số', 'Tiền nhận được chọn theo ngày nhận; công nợ được chọn theo tập phiếu phát sinh. Hai tập dữ liệu có thể khác nhau.'],
  ] },
  { key: 'freight', title: 'Giá vốn & hiệu quả', items: [
    ['Giá vốn đã xác nhận', 'Chỉ cộng chi phí đã được xác nhận và phân bổ đúng cho từng kiện trong bộ lọc. Giá dự kiến được trình bày riêng.'],
    ['Tỷ lệ kiện đã có giá vốn xác nhận', 'Số kiện có giá vốn hợp lệ chia cho số kiện thuộc bộ lọc. Không có dữ liệu không đồng nghĩa chi phí bằng 0.'],
    ['Chênh lệch cước và giá vốn', 'Cước khách trừ giá vốn trên cùng các kiện đã có chi phí xác nhận. Đây không phải lợi nhuận ròng hay tiền lãi đã thực nhận.'],
  ] },
  { key: 'quality', title: 'Chi tiết & đối soát', items: [
    ['Cảnh báo đối soát', 'Hiển thị chứng từ lệch tổng tiền, thiếu hóa đơn hoặc cần kiểm tra khoản cấn trừ cũ. Không tự sửa chứng từ lịch sử.'],
    ['Chưa xác định dịch vụ', 'Chứng từ cũ có thể chưa lưu thông tin dịch vụ khi chốt cước. Báo cáo không đoán đó là Nhanh hay Tiêu chuẩn.'],
    ['Dữ liệu demo', 'Mặc định được loại khỏi báo cáo. Khi bật xem demo, toàn trang có cảnh báo riêng và số liệu đó không đại diện kết quả vận hành chính thức.'],
  ] },
];
