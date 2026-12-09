import { useEffect, useRef, useState } from 'react';
import { Bot, LoaderCircle, Package, Search, Send, ShieldCheck, ThumbsDown, ThumbsUp, Trash2, Wallet } from 'lucide-react';
import { chatRequest } from '../../api/aiChat.js';
import { formatDateTime, getOrderStatus } from '../../utils/customerFormatters.js';
import styles from './SupportChat.module.css';
import AssistantMessageCard from './AssistantMessageCard.jsx';
import { displayText } from './chatbotContentFormatter.js';
import { safeInternal, safeExternal, externalAttributes } from './chatbotPresentationLinks.js';

const suggestions = [
  [Search, 'Tra cứu đơn hàng', 'Tôi muốn tra cứu các đơn hàng gần đây của tôi.'],
  [Package, 'Theo dõi kiện hàng', 'Tôi muốn theo dõi kiện hàng, cần cung cấp thông tin gì?'],
  [Wallet, 'Kiểm tra thanh toán', 'Cho tôi xem số dư ví và số tiền còn phải thanh toán.'],
  [ShieldCheck, 'Hỗ trợ khiếu nại', 'Tôi muốn gửi yêu cầu hỗ trợ vì hàng bị hư hỏng.'],
];
// Preserve the existing inline formatting of historical customer messages.
function UserMessageText({ text, sources }) {
  const allowed = new Set((Array.isArray(sources) ? sources : []).filter(Boolean).map(source => source.url));
  return displayText(text).split(/(\*\*[^*\n]+\*\*|\[[^\]\n]+\]\([^\s)]+\))/g).map((part,index) => {
    if (part.startsWith('**') && part.endsWith('**')) return <strong key={index}>{part.slice(2,-2)}</strong>;
    const link=part.match(/^\[([^\]]+)\]\(([^)]+)\)$/);
    if (link) return allowed.has(link[2]) && (safeInternal(link[2]) || safeExternal(link[2])) ? <a key={index} href={link[2]} {...externalAttributes(link[2])}>{link[1]}</a> : link[1];
    return part;
  });
}
function fieldValue(label, value) {
  if (value == null) return 'Chưa có thông tin';
  if (typeof value === 'object') return displayText(value);
  if (label === 'Cập nhật' && /^\d{4}-\d{2}-\d{2}T/.test(String(value))) return formatDateTime(value);
  if (label === 'Trạng thái') return ({ paid: 'Đã thanh toán', partial_paid: 'Đã thanh toán một phần', waiting_payment: 'Chờ thanh toán', draft: 'Bản nháp', open: 'Mới tiếp nhận', assigned: 'Đã phân công', verifying: 'Đang xác minh', waiting_customer: 'Chờ bạn bổ sung', pending_approval: 'Chờ phê duyệt', in_progress: 'Đang thực hiện', resolved: 'Đã có kết quả', closed: 'Đã đóng', rejected: 'Đã từ chối' })[value] || getOrderStatus(value).label;
  return String(value);
}

export default function SupportChat({ authenticated, active, sessionReady = true, onContact }) {
  const [messages, setMessages] = useState([]);
  const [draft, setDraft] = useState('');
  const [busy, setBusy] = useState(false);
  const [enabled, setEnabled] = useState(null);
  const [error, setError] = useState('');
  const [failed, setFailed] = useState(null);
  const [reload, setReload] = useState(0);
  const [feedback, setFeedback] = useState({});
  const [feedbackBusy, setFeedbackBusy] = useState(false);
  const [feedbackError, setFeedbackError] = useState('');
  const pending = useRef(null);
  const lock = useRef(false);
  const end = useRef(null);
  const body = useRef(null);
  const follow = useRef(true);
  const input = useRef(null);
  useEffect(() => {
    if (!sessionReady) return undefined;
    const controller = new AbortController();
    chatRequest(authenticated, 'state', null, controller.signal).then(result => { setEnabled(result.enabled); setMessages(Array.isArray(result.messages) ? result.messages : []); setError(''); }).catch(reason => { if (!controller.signal.aborted) { setEnabled(false); setError(reason.message); } });
    return () => { controller.abort(); pending.current?.abort(); };
  }, [authenticated, reload, sessionReady]);
  useEffect(() => { if (active) input.current?.focus(); }, [active]);
  useEffect(() => {
    const element = input.current;
    if (element) { element.style.height = 'auto'; element.style.height = `${Math.min(110, Math.max(24, element.scrollHeight))}px`; }
  }, [draft]);
  useEffect(() => {
    const log = body.current;
    if (!active || !log || !follow.current) return;
    const last = log.querySelector('article:last-of-type');
    const top = !busy && last?.getAttribute('aria-label') === 'Trợ lý AI' ? log.scrollTop + last.getBoundingClientRect().top - log.getBoundingClientRect().top - 12 : log.scrollHeight;
    log.scrollTo?.({ top, behavior: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
  }, [active, messages, busy]);
  const send = async (text, retry = null) => {
    text = text.trim();
    if (!text || lock.current || text.length > 2000 || !enabled) return;
    follow.current = true;
    lock.current = true; setBusy(true); setError(''); setFailed(null);
    const request = retry || { message: text, request_id: crypto.randomUUID() };
    if (!retry) setMessages(current => [...current, { id: `${request.request_id}-user`, role: 'user', text, cards: [] }]);
    setDraft('');
    const controller = new AbortController(); pending.current = controller;
    const timer = setTimeout(() => controller.abort(), 150000);
    try {
      const result = await chatRequest(authenticated, 'messages', request, controller.signal);
      if (!controller.signal.aborted) setMessages(current => [...current.filter(item => item.id !== request.request_id), result.message]);
    } catch (reason) {
      if (pending.current === controller) { setFailed(request); setDraft(text); setError(reason.name === 'AbortError' ? 'Phản hồi đang mất nhiều thời gian. Bạn có thể thử lại cùng câu hỏi.' : reason.message); }
    } finally { clearTimeout(timer); if (pending.current === controller) { pending.current = null; lock.current = false; setBusy(false); input.current?.focus(); } }
  };
  const rate = async (id, rating) => {
    if (feedbackBusy) return;
    setFeedbackBusy(true); setFeedbackError('');
    try { await chatRequest(authenticated, `messages/${encodeURIComponent(id)}/feedback`, { rating }); setFeedback(current => ({ ...current, [id]: rating })); }
    catch { setFeedbackError('Chưa lưu được đánh giá. Bạn có thể thử lại sau.'); }
    finally { setFeedbackBusy(false); }
  };
  const clear = async () => {
    if (lock.current) return;
    lock.current = true; setBusy(true);
    try { await chatRequest(authenticated, 'history'); setMessages([]); setFailed(null); setError(''); } catch (reason) { setError(reason.message); }
    finally { lock.current = false; setBusy(false); }
  };
  return <div className={styles.chat}>
    <div ref={body} className={styles.body} role="log" aria-label="Hội thoại với trợ lý AI" aria-live="polite" aria-busy={busy} onScroll={event => { const el = event.currentTarget; follow.current = el.scrollHeight - el.scrollTop - el.clientHeight < 80; }}>
      <div className={styles.welcome}>
        <span className={styles.avatar}><Bot aria-hidden="true" /></span>
        <h3>Xin chào, tôi là trợ lý VietTrung AI</h3>
        <p>Tôi có thể tư vấn dịch vụ, hướng dẫn đặt hàng, tra cứu đơn, kiện hàng, thanh toán và hỗ trợ bạn khi cần.</p>
        <div className={styles.suggestions}>{suggestions.map(([Icon, label, text]) => <button type="button" disabled={busy || !enabled} key={label} onClick={() => send(text)}><Icon size={16} aria-hidden="true" />{label}</button>)}</div>
      </div>
      {messages.filter(message => message && typeof message === 'object').map((message, index) => <article className={`${styles.message} ${message.role === 'user' ? styles.user : styles.assistant}`} key={message.id || index} aria-label={message.role === 'user' ? 'Bạn' : 'Trợ lý AI'}>
        {message.role === 'user' ? <p><UserMessageText text={message.text} sources={message.sources} /></p> : <AssistantMessageCard message={message} formatValue={fieldValue} onContact={onContact} />}
        {message.role === 'assistant' && <div className={styles.feedback}><button type="button" aria-label="Câu trả lời hữu ích" aria-pressed={feedback[message.id] === 'useful'} disabled={feedbackBusy || !message.id} onClick={() => rate(message.id, 'useful')}><ThumbsUp size={15} /></button><button type="button" aria-label="Câu trả lời chưa hữu ích" aria-pressed={feedback[message.id] === 'unhelpful'} disabled={feedbackBusy || !message.id} onClick={() => rate(message.id, 'unhelpful')}><ThumbsDown size={15} /></button>{feedback[message.id] && <small role="status">Cảm ơn phản hồi của bạn.</small>}</div>}
      </article>)}
      {busy && <div className={styles.loading} role="status"><LoaderCircle size={17} aria-hidden="true" />Đang kiểm tra thông tin…</div>}
      {error && <div className={styles.error} role="alert"><p>{error}</p>{failed ? <button type="button" disabled={busy} onClick={() => send(failed.message, failed)}>Thử gửi lại</button> : <button type="button" disabled={busy} onClick={() => setReload(value => value + 1)}>Kết nối lại</button>}</div>}
      {feedbackError && <p role="status" className={styles.error}>{feedbackError}</p>}
      {enabled === false && !error && <p className={styles.error}>Trợ lý AI đang tạm nghỉ. Bạn có thể quay lại menu để liên hệ Zalo hoặc Telegram.</p>}
      <div ref={end} />
    </div>
    <form className={styles.composer} onSubmit={event => { event.preventDefault(); send(draft); }}>
      <button className={styles.clear} type="button" onClick={clear} disabled={busy || !messages.length} aria-label="Xóa lịch sử hội thoại" title="Bắt đầu hội thoại mới"><Trash2 size={17} /></button>
      <label className={styles.input}><span className={styles.srOnly}>Nhập câu hỏi cho trợ lý AI</span><textarea ref={input} value={draft} maxLength={2000} rows={1} placeholder="Nhập câu hỏi của bạn…" disabled={busy || !enabled} onChange={event => setDraft(event.target.value)} onKeyDown={event => { if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) { event.preventDefault(); send(draft); } }} /></label>
      <button className={styles.send} type="submit" disabled={busy || !enabled || !draft.trim()} aria-label="Gửi câu hỏi"><Send size={19} /></button>
      {onContact && <button className={styles.contact} type="button" onClick={onContact}>Liên hệ nhân viên</button>}
      <small>Thông tin riêng chỉ được tra cứu khi đăng nhập. AI có thể cần bạn xác minh lại.</small>
    </form>
  </div>;
}
