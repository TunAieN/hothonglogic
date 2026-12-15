import { useId, useState } from 'react';
import { AlertTriangle, Bot, Check, ChevronDown, ChevronRight, Copy, Info, MessageCircle } from 'lucide-react';
import { displayText, formatMessageBlocks, messageCopyText } from './chatbotContentFormatter.js';
import { allowInlineLink, externalAttributes, routeLabel, safeAction, safeExternal, textLinks } from './chatbotPresentationLinks.js';
import styles from './AssistantMessageCard.module.css';

function InlineText({ text, allowed }) {
  const parts = displayText(text).split(/(\*\*[^*\n]+\*\*|`[^`\n]+`|\[[^\]\n]+\]\([^\s)]+\)|(?<![\w/])\/(?!\/)[^\s<>"`]+)/gu);
  return parts.map((part, index) => {
    if (part.startsWith('**') && part.endsWith('**')) return <strong key={index}>{part.slice(2, -2)}</strong>;
    if (part.startsWith('`') && part.endsWith('`')) return <code key={index}>{part.slice(1, -1)}</code>;
    const markdown = part.match(/^\[([^\]]+)\]\(([^)]+)\)$/);
    const url = markdown?.[2] || (part.startsWith('/') ? part.replace(/[.,;!?:)]+$/, '') : null);
    if (url && allowInlineLink(url, allowed)) return <span key={index}><a href={url} {...externalAttributes(url)}>{markdown?.[1] || url}</a>{!markdown && part.slice(url.length)}</span>;
    return markdown ? markdown[1] : part;
  });
}

export function ChatbotAnswerRenderer({ text, allowed = new Set() }) {
  const [expanded, setExpanded] = useState(false);
  const id = useId();
  const blocks = formatMessageBlocks(text);
  const longList = blocks.findIndex(b => b.items?.length > 10);
  const canFold = !blocks.some(b => b.type === 'note' || b.type === 'warning') && (displayText(text).length > 2500 || longList >= 0);
  let preview = blocks, rest = [];
  if (canFold) {
    if (longList >= 0) {
      const list = blocks[longList];
      preview = [...blocks.slice(0, longList), { ...list, items: list.items.slice(0, 5) }];
      rest = [{ ...list, ...(list.type === 'ordered' ? { start: list.start + 5 } : {}), items: list.items.slice(5) }, ...blocks.slice(longList + 1)];
    } else { preview = blocks.slice(0, 3); rest = blocks.slice(3); }
  }
  const render = (block, index) => {
    if (block.type === 'table') return <div key={index} className={styles.tableWrap}><table><thead><tr>{block.headers.map((cell, i) => <th key={i} scope="col"><InlineText text={cell} allowed={allowed} /></th>)}</tr></thead><tbody>{block.rows.map((row, i) => <tr key={i}>{block.headers.map((_, j) => <td key={j}><InlineText text={row[j] || ''} allowed={allowed} /></td>)}</tr>)}</tbody></table></div>;
    if (block.type === 'heading') return <h5 key={index} className={styles.sectionHeading}><InlineText text={block.text} allowed={allowed} /></h5>;
    if (block.items) {
      const List = block.type === 'ordered' ? 'ol' : 'ul';
      return <List key={index} {...(block.type === 'ordered' ? { start: block.start } : {})}>{block.items.map((item, i) => <li key={i}><InlineText text={item} allowed={allowed} /></li>)}</List>;
    }
    if (block.type === 'note' || block.type === 'warning') {
      const Icon = block.type === 'warning' ? AlertTriangle : Info;
      return <aside key={index} className={block.type === 'warning' ? styles.warning : styles.note}><Icon size={17} aria-hidden="true" /><div><strong>{block.title}</strong><p><InlineText text={block.text} allowed={allowed} /></p></div></aside>;
    }
    return <p key={index}><InlineText text={block.text} allowed={allowed} /></p>;
  };
  return <div className={styles.prose}>
    {preview.map(render)}
    {!!rest.length && <><div id={id} hidden={!expanded}>{rest.map(render)}</div><button type="button" className={styles.expand} aria-expanded={expanded} aria-controls={id} onClick={() => setExpanded(value => !value)}>{expanded ? 'Thu gọn' : 'Xem đầy đủ'}<ChevronDown size={16} aria-hidden="true" /></button></>}
  </div>;
}

const narrativeLabel = /^(hướng dẫn|instructions|lưu ý|ghi chú|cảnh báo|note|warning|giới hạn|kết quả|thông tin|notice)$/iu;
function AnswerCard({ card, allowed, formatValue }) {
  if (!card || typeof card !== 'object') return null;
  const fields = card.fields && typeof card.fields === 'object' && !Array.isArray(card.fields) ? Object.entries(card.fields) : (card.fields == null ? [] : [['Thông tin', card.fields]]);
  const narrative = fields.filter(([label, value]) => narrativeLabel.test(label) || displayText(value).length > 72 || (!/^[\d\s.,%₫đVND/CNYkg–−:+()=-]+$/u.test(displayText(value)) && displayText(value).length > 40));
  const data = fields.filter(entry => !narrative.includes(entry));
  const title = displayText(card.title) || 'Thông tin từ hệ thống';
  const guidance = narrative.length && !data.length;
  const content = <>
    <h4>{title}</h4>
    {!!data.length && <dl className={styles.dataFields}>{data.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{formatValue(label, value)}</dd></div>)}</dl>}
    {narrative.map(([label, value]) => <div className={styles.narrative} key={label}>
      {!/^(hướng dẫn|instructions|thông tin|lưu ý|ghi chú|cảnh báo|note|warning)$/iu.test(label) && <span className={styles.fieldLabel}>{label}</span>}
      <ChatbotAnswerRenderer text={/^(lưu ý|ghi chú|cảnh báo|note|warning)$/iu.test(label) ? `${label}: ${value == null ? 'Chưa có thông tin' : displayText(value)}` : value == null ? 'Chưa có thông tin' : value} allowed={allowed} />
    </div>)}
    {safeAction(card.url) && <a className={styles.cardAction} href={card.url} {...externalAttributes(card.url)}>{card.type === 'login' ? 'Đăng nhập' : safeExternal(card.url) ? 'Liên hệ trực tiếp' : guidance ? routeLabel(card.url) || 'Xem hướng dẫn đầy đủ' : 'Xem chi tiết'}<ChevronRight size={17} aria-hidden="true" /></a>}
  </>;
  return card.collapsed ? <details className={styles.answerCard}><summary>Xem thêm: {title}</summary>{content}</details> : <section className={styles.answerCard} aria-label={title}>{content}</section>;
}

export default function AssistantMessageCard({ message = {}, formatValue = (_, v) => displayText(v), onContact }) {
  const [copyState, setCopyState] = useState('');
  const cards = Array.isArray(message.cards) ? message.cards.filter(c => c && typeof c === 'object') : [];
  const sources = Array.isArray(message.sources) ? message.sources.filter(s => s && safeAction(s.url)) : [];
  const allowed = new Set([...cards.map(c => c.url), ...sources.map(s => s.url)].filter(safeAction));
  const actionText = [displayText(message.text), ...cards.flatMap(c => c.fields && typeof c.fields === 'object' ? Object.values(c.fields).map(displayText) : [displayText(c.fields)])].join('\n');
  const quick = [...new Map(textLinks(actionText, allowed).map(a => [a.url, a])).values()].filter(a => !cards.some(c => c.url === a.url)).slice(0, 4);
  const hasNarrative = cards.some(c => Object.entries(c.fields || {}).some(([k,v]) => narrativeLabel.test(k) || displayText(v).length > 160));
  const titleText = cards.map(c => displayText(c.title)).join(' ');
  const badge = message.degraded ? 'Chế độ tài liệu' : /chính sách/iu.test(titleText) ? 'Chính sách' : /thanh toán|công nợ|ví và/iu.test(titleText) ? 'Thanh toán' : hasNarrative || !cards.length ? 'Hướng dẫn' : 'Tra cứu';
  const copy = async () => {
    try { if (!navigator.clipboard?.writeText) throw new Error('Clipboard unavailable'); await navigator.clipboard.writeText(messageCopyText(message)); setCopyState('copied'); }
    catch { setCopyState('failed'); }
  };
  return <div className={styles.answer}>
    <header className={styles.answerHeader}><span className={styles.avatar}><Bot size={19} aria-hidden="true" /></span><div><strong>Trợ lý VietTrung AI</strong><span className={styles.badge}>{badge}</span></div><button className={styles.copy} type="button" aria-label="Sao chép câu trả lời" onClick={copy}>{copyState === 'copied' ? <Check size={17} /> : <Copy size={17} />}</button></header>
    {copyState && <span className={styles.copyStatus} role="status">{copyState === 'copied' ? 'Đã sao chép đầy đủ nội dung.' : 'Chưa sao chép được. Bạn có thể chọn và sao chép văn bản.'}</span>}
    {displayText(message.text) && <div className={styles.intro}><ChatbotAnswerRenderer text={message.text} allowed={allowed} /></div>}
    {!displayText(message.text) && !cards.length && <p>Chưa có nội dung trả lời.</p>}
    {cards.map((card,index) => <AnswerCard key={index} card={card} allowed={allowed} formatValue={formatValue} />)}
    {(quick.length > 0 || onContact) && <nav className={styles.actions} aria-label="Thao tác liên quan đến câu trả lời"><span className={styles.actionsHeading}>Thao tác nhanh</span>{quick.map(a => <a key={a.url} href={a.url} {...externalAttributes(a.url)}>{a.label}<ChevronRight size={14} aria-hidden="true" /></a>)}{onContact && <button type="button" onClick={onContact}><MessageCircle size={15} aria-hidden="true" />Liên hệ nhân viên</button>}</nav>}
    {!!sources.length && <details className={styles.sources}><summary>Nguồn tham khảo ({sources.length})</summary>{sources.map((source,index) => <a key={index} href={source.url} {...externalAttributes(source.url)}>{displayText(source.title) || 'Xem nguồn'}</a>)}</details>}
  </div>;
}
