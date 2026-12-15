import { formatVnd } from '../../utils/customerFormatters.js';
import styles from './CustomerPortalFeatures.module.css';

export default function FinancialPositionSummary({ voucher }) {
  const p = voucher?.financial_position;
  if (!p) return null;
  return <section aria-label="Nghĩa vụ sau điều chỉnh" className={styles.confirmPayment}>
    <h3>Nghĩa vụ sau điều chỉnh</h3>
    <p>Giá trị chứng từ gốc được giữ nguyên. Khoản giảm đã ghi sổ chưa phải tiền đã hoàn.</p>
    {!!p.transferred_vnd && <p>Đã chuyển {formatVnd(p.transferred_vnd)} sang phiếu quyết toán; công nợ và khoản hoàn được đối chiếu trên phiếu đó.</p>}
    <dl>{[
      ['Tổng nghĩa vụ gốc', p.original_gross_vnd], ['Giảm nghĩa vụ (sau đảo)', p.adjustments_vnd],
      ['Nghĩa vụ còn hiệu lực', p.net_obligation_vnd], ['Cọc / số dư còn áp dụng', p.prepaid_vnd],
      ['Đã tất toán gồm cọc / số dư', p.settled_vnd], ['Đã hoàn từ nguồn này', p.refunded_vnd],
      ['Còn phải thanh toán', p.remaining_vnd], ['Tiền thừa chờ xét hoàn', p.excess_vnd],
    ].map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{formatVnd(value)}</dd></div>)}</dl>
    {(voucher.financial_adjustments || []).map(doc => <p key={doc.id}>{doc.adjustment_code}: {doc.adjustment_type === 'credit' ? 'Giảm nghĩa vụ' : 'Đảo khoản giảm'} {formatVnd(doc.total_amount_vnd)}{doc.reversal_of_id ? ` · chứng từ gốc #${doc.reversal_of_id}` : ''}</p>)}
  </section>;
}
