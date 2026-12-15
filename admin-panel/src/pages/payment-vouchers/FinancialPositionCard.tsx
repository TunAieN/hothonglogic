import { Alert, Card, Descriptions, Space, Tag } from 'antd';
import type { PaymentVoucher } from './types';
const money = (value: number) => `${value.toLocaleString('vi-VN')} đ`;

export function FinancialPositionCard({ voucher }: { voucher: { financial_position?: PaymentVoucher['financial_position']; financial_adjustments?: PaymentVoucher['financial_adjustments']; invoice?: {invoice_code:string}|null } }) {
  const p = voucher.financial_position;
  if (!p) return null;
  return <Card title="Nghĩa vụ và công nợ sau điều chỉnh" size="small">
    <Alert type="info" showIcon title="Số liệu gốc và lịch sử thu được giữ nguyên" description="Số cần thu dùng nghĩa vụ sau điều chỉnh và nguồn tiền còn áp dụng. Tiền thừa cần được xét hoàn theo quy trình riêng; chưa phải đã hoàn." />
    {!!p.transferred_vnd && <p>Đã chuyển {money(p.transferred_vnd)} sang phiếu quyết toán. Khoản này được đối chiếu và xét hoàn trên phiếu nhận tiền, không tính thêm tại phiếu cọc.</p>}
    <Descriptions column={{ xs: 1, sm: 2, lg: 3 }} style={{ marginTop: 12 }} items={[
      { key: 'original', label: 'Tổng nghĩa vụ gốc', children: money(p.original_gross_vnd) },
      { key: 'adjustments', label: 'Giảm nghĩa vụ (sau đảo)', children: money(p.adjustments_vnd) },
      { key: 'net', label: 'Nghĩa vụ còn hiệu lực', children: money(p.net_obligation_vnd) },
      { key: 'prepaid', label: 'Cọc / số dư còn áp dụng', children: money(p.prepaid_vnd) },
      { key: 'settled', label: 'Đã tất toán gồm cọc / số dư', children: money(p.settled_vnd) },
      { key: 'refunded', label: 'Đã hoàn từ nguồn này', children: money(p.refunded_vnd) },
      { key: 'debt', label: 'Còn phải thu', children: <strong>{money(p.remaining_vnd)}</strong> },
      { key: 'excess', label: 'Tiền thừa xét hoàn', children: money(p.excess_vnd) },
    ]} />
    <Space wrap>{voucher.financial_adjustments?.map(doc => <Tag key={doc.id}>{doc.adjustment_code} · {doc.adjustment_type === 'credit' ? 'Giảm' : 'Đảo giảm'} {money(doc.total_amount_vnd)}{doc.reversal_of_id ? ` · đảo #${doc.reversal_of_id}` : ''}</Tag>)}</Space>
    {!!voucher.invoice && <p>Hóa đơn gốc {voucher.invoice.invoice_code} được đối chiếu cùng các chứng từ điều chỉnh liên kết ở trên.</p>}
  </Card>;
}
