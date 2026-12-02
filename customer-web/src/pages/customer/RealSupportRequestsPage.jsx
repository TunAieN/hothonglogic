import { useCallback, useEffect, useRef, useState } from 'react';
import { Headphones, Plus, RefreshCw, X, Paperclip, MessageSquare } from 'lucide-react';
import { PageHeader, LoadingState } from '../../components/customer/PortalComponents.jsx';
import { createSupportCase, getSupportCase, getSupportCases, getSupportOptions, getCustomerOrder, getCancellationEligibility, replySupportCase, supportEvidenceUrl, uploadSupportEvidence } from '../../api/customerPortal.js';
import { formatDateTime, getOrderStatus } from '../../utils/customerFormatters.js';
import feature from '../../components/customer/CustomerPortalFeatures.module.css';
import './support-center.css';

const supportStatuses = { open: 'Mới tiếp nhận', assigned: 'Đã phân công', verifying: 'Đang xác minh', waiting_customer: 'Chờ bạn bổ sung', pending_approval: 'Chờ phê duyệt', in_progress: 'Đang thực hiện', resolved: 'Đã có kết quả', closed: 'Đã đóng', rejected: 'Từ chối' };
const types = { support: 'Hỗ trợ đơn hàng', cancel: 'Yêu cầu hủy đơn', refund: 'Hoàn tiền / bồi thường', cn_warehouse: 'Sự cố kho Trung Quốc', vn_warehouse: 'Sự cố kho Việt Nam' };
const actionLabels = { created: 'Yêu cầu được tiếp nhận', status_changed: 'Cập nhật trạng thái', message_added: 'Có trao đổi mới', evidence_added: 'Bổ sung bằng chứng', refund_proposed: 'Đề xuất hoàn tiền', refund_review: 'Đã kiểm tra tài chính', refund_approve: 'Đã phê duyệt', refund_execute: 'Đã ghi nhận hoàn tiền', refund_reconcile: 'Đã đối soát hoàn tiền', refund_reject: 'Từ chối đề xuất hoàn tiền', order_cancelled: 'Đã phê duyệt hủy đơn' };
const refundLabels = { proposed: 'Đề xuất', reviewed: 'Đã kiểm tra', approved: 'Đã phê duyệt', executed: 'Đã thực hiện', reconciled: 'Đã đối soát', rejected: 'Từ chối' };
const initial = () => { const params = new URLSearchParams(window.location.search); return { type: params.get('type') === 'cancel' ? 'cancel' : 'support', order_id: params.get('order') || '', category: 'order', title: '', description: '' }; };

export default function RealSupportRequestsPage() {
  const [workspace, setWorkspace] = useState(null);
  const [filter, setFilter] = useState('');
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [listError, setListError] = useState('');
  const listSequence = useRef(0);
  const [eligibility, setEligibility] = useState(null);
  const [detailError, setDetailError] = useState('');
  const [feedback, setFeedback] = useState('');
  const [form, setForm] = useState(initial);
  const [files, setFiles] = useState([]);
  const fileInput = useRef(null);
  const replyFileInput = useRef(null);
  const [orderSearch, setOrderSearch] = useState('');
  const [orderOptions, setOrderOptions] = useState([]);
  const orderSearchSequence = useRef(0);
  const initialOrder = useRef(initial().order_id);
  const [requestKey, setRequestKey] = useState(() => crypto.randomUUID());
  const [selectedId, setSelectedId] = useState(() => Number(new URLSearchParams(window.location.search).get('case')) || null);
  const [selected, setSelected] = useState(null);
  const [tab, setTab] = useState('messages');
  const [reply, setReply] = useState('');
  const [replyKey, setReplyKey] = useState(() => crypto.randomUUID());
  const [replyFiles, setReplyFiles] = useState([]);
  const [busy, setBusy] = useState(false);
  const lock = useRef(false);
  const dialogRef = useRef(null);
  const lastFocus = useRef(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const load = useCallback(async () => {
    const sequence = ++listSequence.current;
    setLoading(true); setListError('');
    try {
      const value = await getSupportCases({ status: filter, page });
      if (!Array.isArray(value?.data) || !value?.meta || !Array.isArray(value.orders)) throw new Error('Phản hồi danh sách yêu cầu không hợp lệ.');
      if (sequence !== listSequence.current) return;
      setWorkspace(value);
      setOrderOptions(value.orders);
      if (initialOrder.current && !value.orders.some(o => String(o.id) === initialOrder.current)) {
        getCustomerOrder(initialOrder.current).then(result => { if (sequence === listSequence.current) setOrderOptions(current => [result.order, ...current]); }).catch(() => {});
      }
    }
    catch (reason) { if (sequence === listSequence.current) { setWorkspace(null); setListError(reason.message); } }
    finally { if (sequence === listSequence.current) setLoading(false); }
  }, [filter, page]);
  useEffect(() => {
    void load();
    return () => { listSequence.current++; };
  }, [load]);
  useEffect(() => {
    let active = true; setEligibility(null);
    if (form.order_id) getCancellationEligibility(form.order_id).then(value => { if (active) setEligibility(value); }).catch(() => {});
    return () => { active = false; };
  }, [form.order_id]);
  useEffect(() => {
    if (!selectedId) return;
    setDetailLoading(true); setDetailError('');
    let active = true;
    getSupportCase(selectedId).then(result => { if (active) setSelected(result.case); }).catch(reason => { if (active) setDetailError(reason.message); }).finally(() => { if (active) setDetailLoading(false); });
    return () => { active = false; };
  }, [selectedId]);
  useEffect(() => {
    if (!selectedId) return undefined;
    const priorOverflow = document.body.style.overflow; document.body.style.overflow = 'hidden';
    const close = event => {
      if (event.key === 'Escape' && !lock.current) setSelectedId(null);
      if (event.key === 'Tab') { const focusable = Array.from(dialogRef.current?.querySelectorAll('button:not([disabled]),a[href],input:not([disabled]),textarea:not([disabled]),select:not([disabled])') || []).filter(el => el.getClientRects().length); const first = focusable[0], last = focusable.at(-1); if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); } else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); } }
    };
    document.addEventListener('keydown', close); return () => { document.removeEventListener('keydown', close); document.body.style.overflow = priorOverflow; lastFocus.current?.focus(); };
  }, [selectedId]);
  const run = async (work, detail = false) => {
    if (lock.current) return;
    lock.current = true; setBusy(true); detail ? setDetailError('') : setError(''); setFeedback('');
    try { await work(); await load(); }
    catch (reason) { (detail ? setDetailError : setError)(reason.message); }
    finally { lock.current = false; setBusy(false); }
  };
  const searchOrders = async event => { const q = event.target.value; setOrderSearch(q); setForm(v => ({ ...v, order_id: '' })); setRequestKey(crypto.randomUUID()); const sequence = ++orderSearchSequence.current; try { const result = await getSupportOptions(q); if (sequence === orderSearchSequence.current) setOrderOptions(result.data); } catch (reason) { setError(reason.message); } };
  const openCase = id => { lastFocus.current = document.activeElement; setSelected(null); setDetailError(''); setDetailLoading(true); setReply(''); setReplyFiles([]); setReplyKey(crypto.randomUUID()); setSelectedId(id); };
  const change = key => event => { setForm(v => ({ ...v, [key]: event.target.value })); setRequestKey(crypto.randomUUID()); };
  const submit = event => {
    event.preventDefault();
    void run(async () => {
      const result = await createSupportCase({ ...form, order_id: form.order_id ? Number(form.order_id) : null, idempotency_key: requestKey }, files);
      if (!result?.id) throw new Error('Máy chủ chưa xác nhận hồ sơ. Vui lòng thử lại.');
      openCase(result.id); setForm(initial()); setFiles([]); setRequestKey(crypto.randomUUID());
      if (fileInput.current) fileInput.current.value = '';
      setFeedback(`Đã gửi yêu cầu đến nhân viên hỗ trợ.${result.code ? ` Mã yêu cầu: ${result.code}.` : ''}`);
    });
  };
  const sendReply = event => {
    event.preventDefault();
    void run(async () => {
      if (reply.trim()) { await replySupportCase(selectedId, { body: reply, idempotency_key: replyKey }); setReply(''); setReplyKey(crypto.randomUUID()); }
      if (replyFiles.length) { await uploadSupportEvidence(selectedId, replyFiles); setReplyFiles([]); if (replyFileInput.current) replyFileInput.current.value = ''; }
      setSelected((await getSupportCase(selectedId)).case);
    }, true);
  };
  const terminal = selected && ['closed', 'rejected'].includes(selected.status);
  return <div className="customer-support">
    <PageHeader icon={Headphones} title="Trung tâm hỗ trợ" description="Theo dõi yêu cầu, đơn hàng và kết quả xử lý của bạn." />
    <section className="customer-support__hero"><h2>Chúng tôi có thể giúp gì cho bạn?</h2><p>Gửi yêu cầu về đơn hàng, hủy đơn, vận chuyển hoặc hoàn tiền — tất cả được theo dõi tại một nơi.</p></section>
    {error && <div className={feature.error} role="alert">{error} <button type="button" onClick={load}>Tải lại danh sách</button></div>}
    {feedback && <p className={feature.notice} role="status">{feedback}</p>}
    <div className="customer-support__grid"><section className="customer-support__panel"><header><div><h2>Yêu cầu hỗ trợ của tôi</h2><p>Theo dõi tiến độ xử lý và phản hồi của nhân viên.</p></div><button className={feature.secondary} type="button" aria-label="Làm mới yêu cầu" onClick={load}><RefreshCw size={16} /></button></header>
      <div className="customer-support__filters"><span>{loading ? 'Đang tải yêu cầu…' : listError ? 'Chưa tải được danh sách' : `${workspace?.meta.total ?? '—'} yêu cầu`}</span><select aria-label="Lọc trạng thái yêu cầu" value={filter} onChange={e => { setFilter(e.target.value); setPage(1); }}><option value="">Tất cả trạng thái</option>{Object.entries(supportStatuses).map(([key, label]) => <option key={key} value={key}>{label}</option>)}</select></div>
      {loading ? <LoadingState /> : listError ? <div className="customer-support__empty" role="alert"><h3>Chưa thể tải yêu cầu</h3><p>{listError}</p><button type="button" className={feature.secondary} onClick={load}>Thử lại</button></div> : workspace?.data.length ? workspace.data.map(item => <article className="customer-support__request" key={item.id}><span className="customer-support__icon"><MessageSquare size={20} /></span><div><div className="customer-support__request-head"><h3>{item.title}</h3><span className={`customer-support__badge ${item.status}`}>{supportStatuses[item.status]}</span></div><p>{item.code} · {types[item.type]}</p><div className="customer-support__meta"><span>{item.order?.order_code || 'Không liên kết đơn'}</span><span>{formatDateTime(item.updated_at)}</span><button type="button" onClick={() => { setTab('messages'); openCase(item.id); }}>Xem chi tiết ›</button></div></div></article>) : <div className="customer-support__empty"><Headphones /><h3>Chưa có yêu cầu phù hợp</h3><p>Gửi yêu cầu mới bằng biểu mẫu bên cạnh.</p></div>}
      {workspace && !loading && !listError && <footer><button type="button" className={feature.secondary} disabled={page <= 1} onClick={() => setPage(v => v - 1)}>Trước</button><span>Trang {page} / {workspace.meta.last_page || 1}</span><button type="button" className={feature.secondary} disabled={page >= (workspace.meta.last_page || 1)} onClick={() => setPage(v => v + 1)}>Sau</button></footer>}
    </section>
    <form className="customer-support__panel" onSubmit={submit}><header><div><h2>Gửi yêu cầu mới</h2><p>Chúng tôi sẽ chuyển đến đúng bộ phận để xử lý.</p></div></header><div className="customer-support__form">
      <fieldset disabled={busy}>
        <label>Loại yêu cầu *<select value={form.type} onChange={change('type')}><option value="support">Hỗ trợ đơn hàng</option><option value="cancel">Yêu cầu hủy đơn</option><option value="refund">Hoàn tiền / bồi thường</option></select></label>
        <label>Tìm đơn theo mã<input type="search" value={orderSearch} onChange={searchOrders} placeholder="Nhập mã để tìm cả đơn cũ" /></label>
        <label>Đơn hàng liên quan {form.type === 'cancel' && '*'}<select value={form.order_id} onChange={change('order_id')} required={form.type === 'cancel'}><option value="">Không liên kết đơn</option>{orderOptions.map(o => <option key={o.id} value={o.id}>{o.order_code}</option>)}</select></label>
        <label>Nhóm vấn đề *<select value={form.category} onChange={change('category')}>{[['order', 'Đơn hàng'], ['tracking', 'Vận đơn / vận chuyển'], ['missing', 'Thiếu hàng'], ['damaged', 'Hàng hỏng'], ['payment', 'Thanh toán'], ['account', 'Tài khoản'], ['other', 'Khác']].map(([v, label]) => <option key={v} value={v}>{label}</option>)}</select></label>
        <label>Tiêu đề vấn đề *<input value={form.title} onChange={change('title')} required minLength={5} maxLength={255} placeholder="Ví dụ: Tôi cần kiểm tra kiện thiếu sản phẩm" /></label>
        <label>Mô tả chi tiết *<textarea value={form.description} onChange={change('description')} required minLength={10} maxLength={10000} rows={5} placeholder="Mô tả tình huống, sản phẩm hoặc số lượng liên quan..." /></label>
      </fieldset>
      <label className="customer-support__upload"><span><Paperclip size={16} /> Ảnh / tài liệu minh chứng</span><input ref={fileInput} aria-label="Bằng chứng yêu cầu" type="file" multiple accept="image/jpeg,image/png,image/webp,application/pdf" disabled={busy} onChange={e => { setFiles(Array.from(e.target.files || [])); setRequestKey(crypto.randomUUID()); }} /><small>JPEG, PNG, WebP, PDF · tối đa 5 tệp/lần, 5 MB/tệp.</small></label>
      {form.type === 'cancel' && <p className="customer-support__hint" role="note">{eligibility?.international_shipping ? 'Đơn hàng đã vận chuyển quốc tế. Yêu cầu của bạn sẽ được nhân viên xem xét và phản hồi. Việc gửi yêu cầu không đồng nghĩa đơn được hủy ngay.' : 'Gửi yêu cầu chưa làm đơn bị hủy. Nhân viên sẽ kiểm tra mua hàng, khoản cọc và chi phí trước khi quyết định.'}</p>}
      <button className={feature.primary} type="submit" disabled={busy}><Plus size={17} />{busy ? 'Đang gửi...' : 'Gửi yêu cầu hỗ trợ'}</button>
    </div></form></div>
    {!!selectedId && <div className="customer-support__overlay" onClick={e => { if (e.target === e.currentTarget && !busy) setSelectedId(null); }}><section ref={dialogRef} className="customer-support__drawer" role="dialog" aria-modal="true" aria-labelledby="support-detail-title"><header><div><small>{selected?.code}</small><h2 id="support-detail-title">{selected?.title || 'Chi tiết yêu cầu'}</h2></div><button type="button" className={feature.secondary} aria-label="Đóng chi tiết" disabled={busy} onClick={() => setSelectedId(null)} autoFocus><X /></button></header>
      {detailError && <p className={feature.error} role="alert">{detailError}</p>}
      {detailLoading ? <LoadingState /> : selected && <><div className="customer-support__detail-info"><span className={`customer-support__badge ${selected.status}`}>{supportStatuses[selected.status]}</span><p>{selected.description}</p>{selected.order && <><p>Đơn liên quan: {selected.order.order_code}</p><p>Trạng thái khi gửi: {selected.order_snapshot ? getOrderStatus(selected.order_snapshot.status).label : 'Hồ sơ cũ chưa ghi nhận'}</p><p>Trạng thái hiện tại: {getOrderStatus(selected.order.status).label}</p></>}{selected.cancellation && <p className="customer-support__hint">{selected.cancellation.reason}</p>}<ol className="customer-support__progress">{['Tiếp nhận', 'Xác minh', 'Phê duyệt', 'Kết quả'].map((label, i) => <li key={label} className={(selected.status === 'open' ? 0 : ['assigned', 'verifying', 'waiting_customer'].includes(selected.status) ? 1 : ['pending_approval', 'in_progress'].includes(selected.status) ? 2 : 3) >= i ? 'active' : ''}>{label}</li>)}</ol>{selected.result && <div className="customer-support__hint"><h3>Kết quả xử lý</h3><p>{selected.result}</p></div>}</div>
        <nav className="customer-support__tabs" aria-label="Chi tiết yêu cầu">{[['messages', 'Trao đổi'], ['evidence', 'Bằng chứng'], ['history', 'Lịch sử'], ['refund', 'Hoàn tiền']].map(([key, label]) => <button key={key} type="button" aria-current={tab === key ? 'page' : undefined} onClick={() => setTab(key)}>{label}</button>)}</nav>
        <div className="customer-support__detail-content">{tab === 'messages' && <>{selected.messages.length ? selected.messages.map(m => <article className="customer-support__message" key={m.id}><strong>{m.author}</strong><small>{formatDateTime(m.created_at)}</small><p>{m.body}</p></article>) : <p>Chưa có trao đổi. Nhân viên sẽ phản hồi tại đây.</p>}{!terminal && <form onSubmit={sendReply}><label className={feature.field}><span>Trả lời nhân viên</span><textarea aria-label="Nội dung trả lời" rows={4} maxLength={10000} value={reply} onChange={e => { setReply(e.target.value); setReplyKey(crypto.randomUUID()); }} /></label><label className="customer-support__upload">Bổ sung bằng chứng<input ref={replyFileInput} aria-label="Bằng chứng phản hồi" type="file" multiple accept="image/jpeg,image/png,image/webp,application/pdf" onChange={e => setReplyFiles(Array.from(e.target.files || []))} /></label><button className={feature.primary} type="submit" disabled={busy || (!reply.trim() && !replyFiles.length)}>{busy ? 'Đang gửi...' : 'Gửi phản hồi'}</button></form>}</>}
        {tab === 'evidence' && (selected.attachments.length ? selected.attachments.map(a => <a className="customer-support__attachment" href={supportEvidenceUrl(selected.id, a.id)} key={a.id}><Paperclip size={17} />{a.name}<small>{Math.ceil(a.size / 1024)} KB</small></a>) : <p>Chưa có bằng chứng. Bạn có thể đính kèm tại phần trao đổi.</p>)}
        {tab === 'history' && <ol className="customer-support__history">{selected.actions.map(a => <li key={a.id}><strong>{actionLabels[a.action] || 'Cập nhật hồ sơ'}</strong><small>{a.author || 'Hệ thống'} · {formatDateTime(a.created_at)}</small>{a.data?.status && <p>{supportStatuses[a.data.status]}</p>}{a.data?.result && <p>{a.data.result}</p>}</li>)}</ol>}
        {tab === 'refund' && (selected.refunds.length ? selected.refunds.map(r => <article className="customer-support__message" key={r.id}><strong>{Number(r.amount_vnd).toLocaleString('vi-VN')} ₫</strong><p>{refundLabels[r.status]}</p><p>{r.reason}</p>{r.executed_at && <small>Thực hiện: {formatDateTime(r.executed_at)}</small>}</article>) : <p>Chưa có đề xuất hoàn tiền được ghi nhận.</p>)}
        </div></>}
    </section></div>}
  </div>;
}

export function OrderSupportActions({ order, routes }) {
  return <div className="customer-support__order-actions"><a className={feature.secondary} href={`${routes.support}?order=${order.id}`}>Yêu cầu hỗ trợ</a><a className={feature.secondary} href={`${routes.support}?order=${order.id}&type=cancel`}>Yêu cầu hủy đơn</a></div>;
}
