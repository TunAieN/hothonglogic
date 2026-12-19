import { useState } from 'react';
import { Image as ImageIcon, ReceiptText } from 'lucide-react';
import { decideConsignmentFee, valueAddedEvidenceUrl } from '../../api/customerPortal.js';
import styles from './ConsignmentFeeConfirmation.module.css';

const money = value => new Intl.NumberFormat('vi-VN').format(value) + ' ₫';
const labels = { pending: 'Chờ bạn xác nhận', accepted: 'Đã đồng ý chi phí', rejected: 'Cần xử lý' };

function Proposal({ proposal, onRefresh }) {
  const [busy, setBusy] = useState(false);
  const [reject, setReject] = useState(false);
  const [reason, setReason] = useState('');
  const [message, setMessage] = useState('');
  const data = proposal.measurement;

  async function decide(decision) {
    setBusy(true);
    setMessage('');
    try {
      await decideConsignmentFee(proposal.task_id, { token: proposal.token, decision,
        ...(decision === 'reject' ? { reason: reason.trim() } : {}) });
      await onRefresh();
    } catch (error) {
      setMessage(error.message || 'Chưa thể lưu phản hồi.');
    } finally {
      setBusy(false);
    }
  }

  return <article className={styles.proposal}>
    <div className={styles.top}><div><strong>{proposal.service}</strong><span>Kiện {proposal.tracking}</span></div>
      <span className={styles.badge}>{labels[proposal.status]}</span></div>
    <p>{proposal.reason}</p>
    <dl className={styles.facts}>
      <div><dt>Cơ sở trước</dt><dd>{proposal.old_basis}</dd></div>
      <div><dt>Cơ sở đề xuất</dt><dd>{proposal.new_basis}</dd></div>
      <div><dt>Thông số áp dụng</dt><dd>{Number(data.weight_kg).toLocaleString('vi-VN')} kg · {[data.length_cm,data.width_cm,data.height_cm].map(value => Number(value).toLocaleString('vi-VN')).join(' × ')} cm</dd></div>
      <div><dt>Chi phí dịch vụ</dt><dd>{money(proposal.amount_vnd)}</dd></div>
    </dl>
    <div className={styles.total}><span>Tổng phí dịch vụ sau khi xác nhận</span><strong>{money(proposal.total_vnd)}</strong></div>
    {proposal.photos.length > 0 && <div className={styles.photos}>{proposal.photos.map((path, index) => {
      const href = valueAddedEvidenceUrl(path);
      return href && <a key={path} href={href} target="_blank" rel="noreferrer"><ImageIcon size={16} /> Ảnh minh chứng {index + 1}</a>;
    })}</div>}
    {proposal.status === 'pending' && <div className={styles.controls}>
      {reject ? <form onSubmit={event => { event.preventDefault(); if (reason.trim().length >= 5) void decide('reject'); }}>
        <label>Lý do cần hỗ trợ<textarea value={reason} onChange={event => setReason(event.target.value)} required minLength={5} maxLength={1000} /></label>
        <div className={styles.actions}><button type="button" onClick={() => setReject(false)} disabled={busy}>Quay lại</button>
          <button type="submit" disabled={busy || reason.trim().length < 5}>Gửi yêu cầu hỗ trợ</button></div>
      </form> : <div className={styles.actions}>
        <button type="button" onClick={() => setReject(true)} disabled={busy}>Từ chối và yêu cầu hỗ trợ</button>
        <button type="button" className={styles.primary} onClick={() => void decide('accept')} disabled={busy}>Đồng ý chi phí</button>
      </div>}
    </div>}
    {proposal.response_reason && <p>Lý do cần hỗ trợ: {proposal.response_reason}</p>}
    {proposal.support_case_code && <p>Mã hồ sơ hỗ trợ <strong>{proposal.support_case_code}</strong></p>}
    {message && <p role="alert">{message}</p>}
  </article>;
}

export default function ConsignmentFeeConfirmation({ proposals, onRefresh }) {
  if (!proposals?.length) return null;
  return <section className={styles.card} aria-labelledby="consignment-fee-confirmation">
    <h2 id="consignment-fee-confirmation"><ReceiptText size={20} /> Yêu cầu xác nhận chi phí dịch vụ</h2>
    {proposals.map(proposal => <Proposal key={proposal.token} proposal={proposal} onRefresh={onRefresh} />)}
  </section>;
}
