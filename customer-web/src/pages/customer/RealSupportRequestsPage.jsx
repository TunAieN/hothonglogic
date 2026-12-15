import SelfCancellationAction from './SelfCancellationAction.jsx';
import { useCallback, useEffect, useRef, useState } from 'react';
import { CheckCircle2, ChevronRight, Clock3, Files, Headphones, MessageCircle, MessageSquare, Package, Paperclip, Plus, RefreshCw, Search, X } from 'lucide-react';
import { PageHeader, LoadingState, Modal } from '../../components/customer/PortalComponents.jsx';
import { withdrawSupportCase, decideSupportPlan, getSupportCase, getSupportCases, replySupportCase, supportEvidenceUrl, uploadSupportEvidence } from '../../api/customerPortal.js';
import { formatDateTime, getOrderStatus } from '../../utils/customerFormatters.js';
import SupportRequestComposer from './SupportRequestComposer.jsx';
import ConsignmentPlanSummary from './ConsignmentPlanSummary.jsx';
import { chatRequest } from '../../api/aiChat.js';
import feature from '../../components/customer/CustomerPortalFeatures.module.css';
import './support-center.css';

const supportStatuses = { open: 'Mới tiếp nhận', assigned: 'Đã phân công', verifying: 'Đang xác minh', waiting_customer: 'Chờ bạn bổ sung', pending_approval: 'Chờ phê duyệt', in_progress: 'Đang thực hiện', resolved: 'Đã có kết quả', closed: 'Đã đóng', rejected: 'Từ chối' };
const types = { support: 'Hỗ trợ đơn hàng', cancel: 'Yêu cầu hủy đơn', refund: 'Hoàn tiền / bồi thường', cn_warehouse: 'Sự cố kho Trung Quốc', vn_warehouse: 'Sự cố kho Việt Nam' };
const statusLabel = value => value.withdrawal?.withdrawn ? 'Đã rút yêu cầu' : supportStatuses[value.status] || value.status;
const actionLabels = { customer_withdrawn: 'Khách rút yêu cầu hỗ trợ', created: 'Yêu cầu được tiếp nhận', status_changed: 'Cập nhật trạng thái', message_added: 'Có trao đổi mới', evidence_added: 'Bổ sung bằng chứng', refund_proposed: 'Đề xuất hoàn tiền', refund_review: 'Đã kiểm tra tài chính', refund_approve: 'Đã phê duyệt', refund_execute: 'Đã ghi nhận hoàn tiền', refund_reconcile: 'Đã đối soát hoàn tiền', refund_reject: 'Từ chối đề xuất hoàn tiền', order_cancelled: 'Đã phê duyệt hủy đơn' };
const refundLabels = { proposed: 'Đề xuất', reviewed: 'Đã kiểm tra', approved: 'Đã phê duyệt', executed: 'Đã thực hiện', reconciled: 'Đã đối soát', rejected: 'Từ chối' };
const filters = { '': { label: 'Tất cả trạng thái', statuses: [] }, open: { label: 'Mới tiếp nhận', statuses: ['open'] }, processing: { label: 'Đang xử lý', statuses: ['assigned', 'verifying', 'pending_approval', 'in_progress'] }, waiting_customer: { label: 'Chờ phản hồi', statuses: ['waiting_customer'] }, resolved: { label: 'Đã giải quyết', statuses: ['resolved', 'closed', 'rejected'] } };
const statCards = [{ key: 'total', label: 'Tổng yêu cầu', icon: Files, tone: 'blue', hint: 'Tất cả hồ sơ của bạn' }, { key: 'processing', label: 'Đang xử lý', icon: Clock3, tone: 'amber', hint: 'Đã phân công, xác minh, chờ phê duyệt hoặc đang thực hiện' }, { key: 'waiting_customer', label: 'Chờ phản hồi', icon: MessageCircle, tone: 'purple', hint: 'Nhân viên đang chờ bạn bổ sung thông tin' }, { key: 'resolved', label: 'Đã giải quyết', icon: CheckCircle2, tone: 'green', hint: 'Đã có kết quả, đã đóng hoặc từ chối có lý do' }];
const routeContext = () => { const params = new URLSearchParams(window.location.search); return { order: params.get('order') || '', type: params.get('type') === 'cancel' ? 'cancel' : 'support', create: params.get('create') === '1', chatHandoff: params.get('chat_handoff') || '' }; };

function RequestSkeleton() {
  return <div className="support-skeleton-list" role="status" aria-label="Đang tải yêu cầu">{[0, 1, 2].map(id => <div className="support-skeleton-row" key={id}><span /><div><i /><i /><i /></div><b /></div>)}</div>;
}

export default function RealSupportRequestsPage() {
  const [prefill, setPrefill] = useState(routeContext);
  const [handoffReady, setHandoffReady] = useState(() => !routeContext().chatHandoff);
  const [handoffError, setHandoffError] = useState('');
  useEffect(() => {
    if (!prefill.chatHandoff) return undefined;
    const controller = new AbortController();
    chatRequest(true, `handoffs/${encodeURIComponent(prefill.chatHandoff)}`, null, controller.signal).then(result => {
      setPrefill(current => ({ ...current, ...result.draft })); setHandoffReady(true);
    }).catch(() => { if (!controller.signal.aborted) { setHandoffError('Bản nháp từ chatbot đã hết hạn hoặc không thuộc tài khoản này. Bạn có thể nhập nội dung hỗ trợ mới.'); setHandoffReady(true); } });
    return () => controller.abort();
  }, [prefill.chatHandoff]);
  const [createOpen, setCreateOpen] = useState(() => !!prefill.order || prefill.create);
  const [workspace, setWorkspace] = useState(null);
  const [filter, setFilter] = useState('');
  const [searchInput, setSearchInput] = useState('');
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [refresh, setRefresh] = useState(0);
  const [loading, setLoading] = useState(true);
  const [listError, setListError] = useState('');
  const [detailError, setDetailError] = useState('');
  const [feedback, setFeedback] = useState(null);
  const listSequence = useRef(0);
  const replyFileInput = useRef(null);
  const [selectedId, setSelectedId] = useState(() => Number(new URLSearchParams(window.location.search).get('case')) || null);
  const [selected, setSelected] = useState(null);
  const [tab, setTab] = useState('messages');
  const [reply, setReply] = useState('');
  const [replyKey, setReplyKey] = useState(() => crypto.randomUUID());
  const [decisionKey, setDecisionKey] = useState(() => crypto.randomUUID());
  const [replyState, setReplyState] = useState('');
  const [replyFiles, setReplyFiles] = useState([]);
  const [withdrawOpen, setWithdrawOpen] = useState(false);
  const [withdrawReason, setWithdrawReason] = useState('');
  const [withdrawKey, setWithdrawKey] = useState(() => crypto.randomUUID());
  const [withdrawFeedback, setWithdrawFeedback] = useState('');
  const [busy, setBusy] = useState(false);
  const lock = useRef(false);
  const dialogRef = useRef(null);
  const lastFocus = useRef(null);
  const [detailLoading, setDetailLoading] = useState(false);
  useEffect(() => { const timer = setTimeout(() => { setQuery(searchInput.trim()); setPage(1); }, 300); return () => clearTimeout(timer); }, [searchInput]);
  const load = useCallback(async () => {
    const sequence = ++listSequence.current; setLoading(true); setListError('');
    try {
      const value = await getSupportCases({ statuses: filters[filter].statuses, q: query, page });
      if (!Array.isArray(value?.data) || !value?.meta || !Array.isArray(value.orders)) throw new Error('Phản hồi danh sách yêu cầu không hợp lệ.');
      if (sequence === listSequence.current) setWorkspace(value);
    } catch (reason) { if (sequence === listSequence.current) { setWorkspace(null); setListError(reason instanceof TypeError ? 'Không thể kết nối máy chủ. Vui lòng thử lại.' : reason.message); } }
    finally { if (sequence === listSequence.current) setLoading(false); }
  }, [filter, query, page]);
  const invalidateList = useCallback(() => { listSequence.current++; }, []);
  useEffect(() => { const timer = setTimeout(() => { void load(); }, 0); return () => { clearTimeout(timer); invalidateList(); }; }, [load, refresh, invalidateList]);
  useEffect(() => {
    if (!selectedId) return undefined;
    let active = true;
    const timer = setTimeout(() => {
      setDetailLoading(true); setDetailError('');
      getSupportCase(selectedId).then(result => { if (active) setSelected(result.case); }).catch(reason => { if (active) setDetailError(reason.message); }).finally(() => { if (active) setDetailLoading(false); });
    }, 0);
    return () => { active = false; clearTimeout(timer); };
  }, [selectedId]);
  useEffect(() => {
    if (!selectedId || reply.trim() || replyFiles.length) return undefined;
    let active = true;
    const timer = setInterval(async () => {
      if (lock.current || document.visibilityState === 'hidden') return;
      try {
        const response = await getSupportCase(selectedId);
        if (active && !lock.current) setSelected(response.case);
      } catch { /* Retain the last valid result and allow the user to reopen. */ }
    }, 30000);
    return () => { active = false; clearInterval(timer); };
  }, [selectedId, reply, replyFiles.length]);
  useEffect(() => {
    if (!selectedId) return undefined;
    const priorOverflow = document.body.style.overflow; document.body.style.overflow = 'hidden';
    const close = event => {
      if (withdrawOpen) return;
      if (event.key === 'Escape' && !lock.current) setSelectedId(null);
      if (event.key === 'Tab') { const focusable = Array.from(dialogRef.current?.querySelectorAll('button:not([disabled]),a[href],input:not([disabled]),textarea:not([disabled]),select:not([disabled])') || []).filter(el => el.getClientRects().length); const first = focusable[0], last = focusable.at(-1); if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); } else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); } }
    };
    document.addEventListener('keydown', close); return () => { document.removeEventListener('keydown', close); document.body.style.overflow = priorOverflow; lastFocus.current?.focus(); };
  }, [selectedId, withdrawOpen]);
  const closeComposer = useCallback(() => setCreateOpen(false), []);
  const openComposer = () => { setSelectedId(null); setCreateOpen(true); };
  const onCreated = useCallback(result => { setCreateOpen(false); setFeedback(result); setFilter(''); setSearchInput(''); setQuery(''); setPage(1); setRefresh(value => value + 1); }, []);
  const run = async work => {
    if (lock.current) return; lock.current = true; setBusy(true); setDetailError('');
    try { await work(); await load(); } catch (reason) { setDetailError(reason.message); } finally { lock.current = false; setBusy(false); }
  };
  const openCase = id => { lastFocus.current = document.activeElement; setSelected(null); setDetailError(''); setDetailLoading(true); setReply(''); setReplyFiles([]); setReplyState(''); setDecisionKey(crypto.randomUUID()); setReplyKey(crypto.randomUUID()); setWithdrawFeedback(''); setWithdrawOpen(false); setSelectedId(id); };
  const sendReply = event => {
    event.preventDefault(); setReplyState('sending'); void run(async () => {
      try {
        const uploaded = replyFiles.length ? await uploadSupportEvidence(selectedId, replyFiles) : null;
        await replySupportCase(selectedId, { body: reply.trim() || 'Bổ sung bằng chứng cho yêu cầu.', evidence_attachment_ids: uploaded?.attachments?.map(a => a.id) || [], idempotency_key: replyKey });
        setSelected((await getSupportCase(selectedId)).case);
        setReply(''); setReplyFiles([]); setReplyState(''); setDecisionKey(crypto.randomUUID()); setReplyKey(crypto.randomUUID()); if (replyFileInput.current) replyFileInput.current.value = ''; setReplyState('sent');
      } catch (error) { setReplyState('failed'); throw error; }
    });
  };
  const closeWithdrawal = useCallback(() => { if (!lock.current) setWithdrawOpen(false); }, []);
  const submitWithdrawal = event => { event.preventDefault(); if (!selected) return; void run(async () => { const response = await withdrawSupportCase(selected.id, {version: selected.version, reason: withdrawReason, idempotency_key: withdrawKey}); setSelected(response.case); setWithdrawOpen(false); setWithdrawFeedback('Đã rút yêu cầu hỗ trợ. Order và các chứng cứ đã lưu được giữ nguyên.'); setReply(''); setReplyFiles([]); }); };
  const terminal = selected && ['closed', 'rejected'].includes(selected.status);
  return <div className="customer-support">
    <PageHeader icon={Headphones} title="Trung tâm hỗ trợ" description="Theo dõi yêu cầu, trao đổi với nhân viên và nhận kết quả xử lý." action={<button className="support-primary support-create-trigger" onClick={openComposer} type="button"><Plus size={19} />Tạo yêu cầu hỗ trợ</button>} />
    <section className="customer-support__hero"><div><h2>Chúng tôi có thể giúp gì cho bạn?</h2><p>Gửi yêu cầu về đơn hàng, hủy đơn, vận chuyển, thanh toán hoặc hoàn tiền — mọi yêu cầu đều được theo dõi tại một nơi.</p></div><div className="support-hero-art" aria-hidden="true"><Package size={63} /><Headphones size={70} /></div></section>
    <div className="support-stat-grid" aria-label="Thống kê yêu cầu">{statCards.map(({ key, label, icon: Icon, tone, hint }) => <article className="support-stat" key={key} title={hint}><span className={`support-stat__icon ${tone}`}><Icon size={23} /></span><div><h2>{label}</h2>{loading ? <span className="support-stat-skeleton" aria-label="Đang tải thống kê" /> : <strong>{!listError && typeof workspace?.stats?.[key] === 'number' ? workspace.stats[key].toLocaleString('vi-VN') : '—'}</strong>}</div></article>)}</div>
    {feedback && <div className="support-success" role="status"><CheckCircle2 size={21} /><div><strong>Đã gửi yêu cầu thành công{feedback.code ? ` · ${feedback.code}` : ''}</strong><p>Nhân viên sẽ xem xét và phản hồi trong hồ sơ của bạn.</p></div><button type="button" onClick={() => openCase(feedback.id)}>Xem yêu cầu <ChevronRight size={16} /></button></div>}
    <section className="customer-support__panel support-request-list"><header><div><h2>Yêu cầu hỗ trợ của tôi</h2><p>Theo dõi tiến độ xử lý và phản hồi của nhân viên.</p></div><button className="support-icon-button" type="button" aria-label="Làm mới yêu cầu" disabled={loading} onClick={load}><RefreshCw size={18} className={loading ? 'support-spin' : ''} /></button></header>
      <div className="support-list-toolbar"><label className="support-list-search"><Search size={18} aria-hidden="true" /><input aria-label="Tìm yêu cầu hỗ trợ" type="search" value={searchInput} maxLength={100} onChange={event => setSearchInput(event.target.value)} placeholder="Tìm mã yêu cầu, tiêu đề hoặc mã đơn hàng..." /></label><select aria-label="Lọc trạng thái yêu cầu" value={filter} onChange={event => { setFilter(event.target.value); setPage(1); }}>{Object.entries(filters).map(([value, item]) => <option value={value} key={value}>{item.label}</option>)}</select><span className="support-list-count">{loading ? 'Đang tải…' : listError ? 'Chưa tải được danh sách' : `${workspace?.meta.total ?? '—'} yêu cầu`}</span></div>
      {loading ? <RequestSkeleton /> : listError ? <div className="customer-support__empty support-list-error" role="alert"><MessageSquare size={32} /><h3>Chưa thể tải yêu cầu</h3><p>{listError}</p><button type="button" className="support-secondary" onClick={load}>Thử lại</button></div> : workspace?.data.length ? workspace.data.map(item => <article className="customer-support__request" key={item.id}><span className="customer-support__icon"><MessageSquare size={21} /></span><div className="support-request-copy"><h3>{item.title}</h3><p><strong>{item.code}</strong><span className="support-meta-divider">·</span>{item.group_label || types[item.type]}</p><div className="customer-support__meta">{item.order && <span><Package size={13} />{item.order.order_code}</span>}<time dateTime={item.created_at}>Tạo: {formatDateTime(item.created_at)}</time>{item.updated_at && item.updated_at !== item.created_at && <time dateTime={item.updated_at}>Cập nhật: {formatDateTime(item.updated_at)}</time>}</div></div><div className="support-request-actions"><span className={`customer-support__badge ${item.status}`}>{statusLabel(item)}</span><button type="button" onClick={() => { setTab('messages'); openCase(item.id); }}>Xem chi tiết <ChevronRight size={16} /></button></div></article>) : <div className="customer-support__empty"><span className="support-empty-icon"><Headphones size={32} /></span><h3>{query || filter ? 'Không tìm thấy yêu cầu phù hợp' : 'Bạn chưa có yêu cầu hỗ trợ'}</h3><p>{query || filter ? 'Thử thay đổi từ khóa hoặc trạng thái để tìm hồ sơ của bạn.' : 'Gửi yêu cầu đầu tiên để chúng tôi có thể hỗ trợ bạn.'}</p>{query || filter ? <button className="support-secondary" type="button" onClick={() => { setFilter(''); setSearchInput(''); setQuery(''); setPage(1); }}>Xóa bộ lọc</button> : <button className="support-primary" type="button" onClick={openComposer}><Plus size={17} />Tạo yêu cầu đầu tiên</button>}</div>}
      {workspace && !loading && !listError && <footer className="support-list-pagination"><button type="button" className="support-secondary" disabled={page <= 1} onClick={() => setPage(value => value - 1)}>Trước</button><span>Trang {page} / {workspace.meta.last_page || 1}</span><button type="button" className="support-secondary" disabled={page >= (workspace.meta.last_page || 1)} onClick={() => setPage(value => value + 1)}>Sau</button></footer>}
    </section>
    {handoffError && <p className={feature.error} role="alert">{handoffError}</p>}
    {handoffReady && <SupportRequestComposer open={createOpen} onClose={closeComposer} onCreated={onCreated} orders={workspace?.orders} prefill={prefill} catalog={workspace?.catalog} />}
    {!!selectedId && <div className="customer-support__overlay" onClick={e => { if (e.target === e.currentTarget && !busy) setSelectedId(null); }}><section ref={dialogRef} className="customer-support__drawer" role="dialog" aria-modal="true" aria-labelledby="support-detail-title"><header><div><small>{selected?.code}</small><h2 id="support-detail-title">{selected?.title || 'Chi tiết yêu cầu'}</h2></div><button type="button" className={feature.secondary} aria-label="Đóng chi tiết" disabled={busy} onClick={() => setSelectedId(null)} autoFocus><X /></button></header>
      {detailError && <p className={feature.error} role="alert">{detailError}</p>}
      {detailLoading ? <LoadingState /> : selected && <><div className="customer-support__detail-info"><span className={`customer-support__badge ${selected.status}`}>{statusLabel(selected)}</span><p>{selected.description}</p>{selected.order && <><p>Đơn liên quan: {selected.order.order_code}</p><p>Trạng thái khi gửi: {selected.order_snapshot ? getOrderStatus(selected.order_snapshot.status).label : 'Hồ sơ cũ chưa ghi nhận'}</p><p>Trạng thái hiện tại: {getOrderStatus(selected.order.status).label}</p></>}{selected.cancellation && <p className="customer-support__hint">{selected.cancellation.reason}</p>}<ol className="customer-support__progress">{(selected.progress?.steps || ['Tiếp nhận', 'Xác minh', 'Phê duyệt', 'Kết quả']).map((label, i) => <li key={label} className={(selected.progress?.current_step ?? (selected.status === 'open' ? 0 : ['assigned', 'verifying', 'waiting_customer'].includes(selected.status) ? 1 : ['pending_approval', 'in_progress'].includes(selected.status) ? 2 : 3)) >= i ? 'active' : ''}>{label}</li>)}</ol>{selected.progress && <div className="customer-support__hint"><strong>{selected.progress.label}</strong>{selected.progress.approved_plan && <p>Phương án được duyệt: {selected.progress.approved_plan}</p>}</div>}{selected.result && <div className="customer-support__hint"><h3>Kết quả xử lý</h3><p>{selected.result}</p></div>}</div>
        {withdrawFeedback && <p role="status" className="customer-support__hint">{withdrawFeedback}</p>}
        {selected.withdrawal && !terminal && <section className="customer-support__hint">{selected.withdrawal.can_withdraw ? <button type="button" className="support-secondary" disabled={busy} onClick={() => { setWithdrawReason(''); setWithdrawKey(crypto.randomUUID()); setDetailError(''); setWithdrawOpen(true); }}>Rút yêu cầu hỗ trợ</button> : <p>{selected.withdrawal.reason}</p>}</section>}
        {selected.public_plan && <section className="support-customer-plan"><h3>Phương án xử lý</h3><p>{selected.public_plan.summary}</p><ConsignmentPlanSummary change={selected.public_plan.consignment_change} />{selected.public_plan.vas_change && <div><h4>Hủy dịch vụ {selected.public_plan.vas_change.service_name}</h4>{selected.public_plan.vas_change.input.task_ids && <ul>{selected.public_plan.vas_change.package_ids?.map(id => <li key={id}>Kiện #{id}</li>)}</ul>}<p>{selected.public_plan.vas_change.input.reason}</p><p>{selected.public_plan.vas_change.notice}</p></div>}<p>{({ waiting: 'Đang chờ bạn xác nhận', accept: 'Bạn đã đồng ý', reject: 'Bạn đã yêu cầu xem xét lại', published: 'Đã thông báo', outdated: 'Phương án đã thay đổi; chờ nhân viên cập nhật' })[selected.public_plan.state]}</p><p>Khoản hoàn đã duyệt khi thông báo: {Number(selected.public_plan.approved_refund_vnd).toLocaleString('vi-VN')}đ · Khấu trừ: {Number(selected.public_plan.deduction_vnd).toLocaleString('vi-VN')}đ</p>{!terminal && selected.public_plan.state === 'waiting' && <div><button type="button" className="support-primary" disabled={busy} onClick={() => void run(async () => { await decideSupportPlan(selected.id, { plan_id: selected.public_plan.id, decision: 'accept', idempotency_key: decisionKey }); setSelected((await getSupportCase(selected.id)).case); setDecisionKey(crypto.randomUUID()); })}>Tôi đồng ý phương án</button><button type="button" className="support-secondary" disabled={busy} onClick={() => void run(async () => { await decideSupportPlan(selected.id, { plan_id: selected.public_plan.id, decision: 'reject', idempotency_key: decisionKey }); setSelected((await getSupportCase(selected.id)).case); setDecisionKey(crypto.randomUUID()); })}>Đề nghị xem xét lại</button></div>}</section>}<nav className="customer-support__tabs" aria-label="Chi tiết yêu cầu">{[['messages', 'Trao đổi'], ['history', 'Lịch sử'], ['refund', 'Hoàn tiền']].map(([key, label]) => <button key={key} type="button" aria-current={tab === key ? 'page' : undefined} onClick={() => setTab(key)}>{label}</button>)}</nav>
        <div className="customer-support__detail-content">{tab === 'messages' && <>{selected.messages.length ? selected.messages.map(m => <article className="customer-support__message" key={m.id}><strong>{m.author}</strong><small>{formatDateTime(m.created_at)}</small><p>{m.body}</p>{m.evidence_attachment_ids?.map(id => { const file = selected.attachments.find(a => a.id === id); return file ? <a className="customer-support__attachment" href={supportEvidenceUrl(selected.id, id)} key={id}><Paperclip size={15} />{file.name}</a> : null; })}</article>) : <p>Chưa có trao đổi. Nhân viên sẽ phản hồi tại đây.</p>}<details className="support-saved-evidence"><summary>Tài liệu đã chia sẻ ({selected.attachments.length})</summary>{selected.attachments.map(a => <a className="customer-support__attachment" href={supportEvidenceUrl(selected.id, a.id)} key={a.id}><Paperclip size={16} />{a.name}</a>)}</details>{!terminal && <form onSubmit={sendReply}><label className={feature.field}><span>Trả lời nhân viên</span><textarea aria-label="Nội dung trả lời" rows={4} maxLength={10000} value={reply} onChange={e => { setReply(e.target.value); setReplyKey(crypto.randomUUID()); }} /></label><label className="customer-support__upload">Bổ sung bằng chứng<input ref={replyFileInput} aria-label="Bằng chứng phản hồi" type="file" multiple accept="image/jpeg,image/png,image/webp,application/pdf" onChange={e => setReplyFiles(Array.from(e.target.files || []))} /></label><button className={feature.primary} type="submit" disabled={busy || (!reply.trim() && !replyFiles.length)}>{busy ? 'Đang gửi...' : 'Gửi phản hồi'}</button>{replyState && <p role="status">{({ sending: 'Đang gửi phản hồi…', sent: 'Đã gửi phản hồi và bằng chứng.', failed: 'Chưa gửi được; nội dung được giữ để thử lại.' })[replyState]}</p>}</form>}</>}
        {tab === 'evidence' && (selected.attachments.length ? selected.attachments.map(a => <a className="customer-support__attachment" href={supportEvidenceUrl(selected.id, a.id)} key={a.id}><Paperclip size={17} />{a.name}<small>{Math.ceil(a.size / 1024)} KB</small></a>) : <p>Chưa có bằng chứng. Bạn có thể đính kèm tại phần trao đổi.</p>)}
        {tab === 'history' && <ol className="customer-support__history">{selected.actions.map(a => <li key={a.id}><strong>{actionLabels[a.action] || 'Cập nhật hồ sơ'}</strong><small>{a.author || 'Hệ thống'} · {formatDateTime(a.created_at)}</small>{a.data?.status && <p>{supportStatuses[a.data.status]}</p>}{a.data?.result && <p>{a.data.result}</p>}</li>)}</ol>}
        {tab === 'refund' && (selected.refunds.length ? selected.refunds.map(r => <article className="customer-support__message" key={r.id}><strong>{Number(r.amount_vnd).toLocaleString('vi-VN')} ₫</strong><p>{refundLabels[r.status]}</p><p>Khấu trừ: {Number(r.deduction_vnd || 0).toLocaleString('vi-VN')}đ · {r.source_type === 'compensation' ? 'Bồi thường được duyệt' : r.source_type === 'wallet' ? 'Hoàn nguyên khoản chi ví' : 'Hoàn khoản thu'}</p><p>{r.settlement_method === 'wallet' ? 'Hoàn vào số dư tài khoản' : 'Hoàn thủ công'}</p>{r.payment_reference && <p>Mã giao dịch: {r.payment_reference}</p>}{r.credited_ledger_id && <p>Sổ cái #{r.credited_ledger_id} · <a href="/tai-khoan/vi">Mở Ví & giao dịch</a></p>}{r.reversal_ledger_id && <p>Khoản ghi có đã được điều chỉnh.</p>}{r.executed_at && <small>Thực hiện: {formatDateTime(r.executed_at)}</small>}</article>) : <p>Chưa có đề xuất hoàn tiền được ghi nhận.</p>)}
        </div></>}
    </section></div>}
    <div className="support-withdraw-layer"><Modal open={withdrawOpen} title="Rút yêu cầu hỗ trợ" onClose={closeWithdrawal} className="support-withdraw-modal"><form onSubmit={submitWithdrawal} aria-busy={busy}><p>Chỉ rút yêu cầu hỗ trợ này. Công việc xác minh còn mở và đề xuất chưa duyệt sẽ được dừng có lịch sử. Order, chứng cứ đã lưu và nghiệp vụ nguồn không bị hủy hay hoàn nguyên.</p>{detailError && <p role="alert">{detailError}</p>}<label className={feature.field}><span>Lý do rút yêu cầu (không bắt buộc)</span><textarea aria-label="Lý do rút yêu cầu" value={withdrawReason} maxLength={1000} disabled={busy} onChange={e => setWithdrawReason(e.target.value)} rows={3} /></label><div className="support-withdraw-actions"><button type="button" className="support-secondary" disabled={busy} onClick={closeWithdrawal}>Tiếp tục xử lý yêu cầu</button><button type="submit" className="support-primary" disabled={busy}>{busy ? 'Đang rút yêu cầu…' : 'Xác nhận rút yêu cầu'}</button></div></form></Modal></div>
  </div>;
}

export function OrderSupportActions({ order, routes, onCancelled }) {
  return <div className="customer-support__order-actions"><a className={feature.secondary} href={`${routes.support}?order=${order.id}`}>Yêu cầu hỗ trợ</a><SelfCancellationAction order={order} routes={routes} onCancelled={onCancelled} /></div>;
}
