import { useEffect, useState } from 'react';
import { getCustomerLedger } from '../../api/customerPortal.js';
import { formatDateTime, formatVnd } from '../../utils/customerFormatters.js';
import styles from '../../components/customer/CustomerPortal.module.css';
import ledgerStyles from './WalletLedger.module.css';

export default function WalletLedger({ balanceVersion, onRefresh }) {
  const [page, setPage] = useState(1);
  const [reload, setReload] = useState(0);
  const [result, setResult] = useState({ data: [], meta: { current_page: 1, last_page: 1 } });
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  useEffect(() => {
    let active = true;
    getCustomerLedger({ page, per_page: 20 }).then(value => { if (active) { setResult({ data: value.data || [], meta: value.meta || { current_page: 1, last_page: 1 } }); setError(''); setLoading(false); } }).catch(reason => { if (active) { setError(reason.message || 'Không thể tải lịch sử số dư.'); setLoading(false); } });
    return () => { active = false; };
  }, [page, balanceVersion, reload]);
  return <section className={`${styles.panel} ${ledgerStyles.ledger}`} aria-label="Lịch sử số dư tài khoản"><header className={styles.panelHeader}><div><h2>Lịch sử số dư tài khoản</h2><p>Khoản hoàn, nạp tiền và thanh toán đã được ghi nhận.</p></div><button type="button" disabled={loading} onClick={() => { setLoading(true); setReload(v => v + 1); void onRefresh?.(); }}>Làm mới số dư</button></header>
    {error && <p role="alert">{error}</p>}
    {loading ? <p>Đang tải lịch sử số dư…</p> : result.data.length ? <div className={styles.tableWrap}><table className={styles.table}><thead><tr><th>Thời gian</th><th>Mã giao dịch</th><th>Nội dung</th><th>Biến động</th><th>Số dư sau giao dịch</th><th>Hồ sơ</th></tr></thead><tbody>{result.data.map(row => <tr key={row.id}><td>{formatDateTime(row.created_at)}</td><td>{row.refund_reference || `GD-${row.id}`}</td><td>{row.description}</td><td className={row.type === 'debit' ? styles.danger : styles.success}>{row.type === 'debit' ? '−' : '+'}{formatVnd(row.amount_vnd)}</td><td>{formatVnd(row.balance_after_vnd)}</td><td>{row.support_case_id ? <a href={`/tai-khoan/ho-tro/?case=${row.support_case_id}`}>Xem yêu cầu hỗ trợ</a> : '—'}</td></tr>)}</tbody></table></div> : <p>Chưa có biến động số dư.</p>}
    <footer><button type="button" disabled={loading || page <= 1} onClick={() => { setLoading(true); setPage(v => v - 1); }}>Trang trước</button><span> Trang {result.meta.current_page} / {result.meta.last_page} </span><button type="button" disabled={loading || page >= result.meta.last_page} onClick={() => { setLoading(true); setPage(v => v + 1); }}>Trang sau</button></footer>
  </section>;
}
