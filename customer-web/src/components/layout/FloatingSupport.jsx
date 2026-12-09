import { useEffect, useRef, useState } from "react";
import { ArrowLeft, Bot, ChevronRight, CircleHelp, ExternalLink, Headset, MessageCircle, MessagesSquare, Send, X } from "lucide-react";
import { isValidSupportChannelUrl, supportChannels } from "../../config/supportChannels.js";
import { useCustomerSession } from "../auth/customerSessionContext.js";
import SupportChat from "./SupportChat.jsx";
import styles from "./FloatingSupport.module.css";

const channelIcons = {
  message: MessageCircle,
  send: Send,
  messages: MessagesSquare,
  headset: Headset,
  help: CircleHelp,
};

export default function FloatingSupport() {
  const [open, setOpen] = useState(false);
  const widgetRef = useRef(null);
  const [mode, setMode] = useState('menu');
  const session = useCustomerSession();
  const identity = session?.status === 'authenticated' ? String(session.account.id ?? session.account.customer_id) : session?.status || 'guest';
  const panelRef = useRef(null);
  const triggerRef = useRef(null);
  const closeRef = useRef(null);

  useEffect(() => {
    const viewport = window.visualViewport;
    if (!viewport) return undefined;
    const sync = () => {
      widgetRef.current?.style.setProperty('--support-viewport-height', `${viewport.height}px`);
      widgetRef.current?.style.setProperty('--support-keyboard-inset', `${Math.max(0, window.innerHeight - viewport.height - viewport.offsetTop)}px`);
    };
    sync(); viewport.addEventListener('resize', sync); window.addEventListener('resize', sync);
    return () => { viewport.removeEventListener('resize', sync); window.removeEventListener('resize', sync); };
  }, []);

  const closePanel = (restoreFocus = true) => {
    setOpen(false);
    if (restoreFocus) requestAnimationFrame(() => triggerRef.current?.focus());
  };

  useEffect(() => {
    if (!open) return undefined;
    closeRef.current?.focus();

    const onPointerDown = (event) => {
      if (panelRef.current?.contains(event.target) || triggerRef.current?.contains(event.target)) return;
      closePanel();
    };
    const onKeyDown = (event) => {
      if (event.key === "Escape") closePanel();
    };

    document.addEventListener("pointerdown", onPointerDown);
    document.addEventListener("keydown", onKeyDown);
    return () => {
      document.removeEventListener("pointerdown", onPointerDown);
      document.removeEventListener("keydown", onKeyDown);
    };
  }, [open]);

  return <div ref={widgetRef} className={styles.widget} data-portal={window.location.pathname.startsWith('/tai-khoan')}>
    <section
      ref={panelRef}
      id="floating-support-panel"
      className={`${styles.panel} ${open ? styles.panelOpen : ""} ${mode === 'chat' ? styles.chatPanel : ''}`}
      role="dialog"
      aria-label={mode === 'chat' ? 'Trợ lý VietTrung AI' : 'Các kênh hỗ trợ VietTrung Order'}
      aria-hidden={!open}
      inert={!open}
    >
      <header className={styles.panelHeader}>
        {mode === 'chat' && <button type="button" aria-label="Quay lại menu hỗ trợ" onClick={() => setMode('menu')}><ArrowLeft /></button>}
        <span className={styles.headerIcon}>{mode === 'chat' ? <Bot aria-hidden="true" /> : <Headset aria-hidden="true" />}</span>
        <div><h2>{mode === 'chat' ? 'Trợ lý VietTrung AI' : 'VietTrung Support'}</h2><p>{mode === 'chat' ? 'Hỗ trợ đơn hàng, vận chuyển và thanh toán' : 'Chúng tôi có thể giúp gì cho bạn?'}</p></div>
        <button ref={closeRef} type="button" aria-label="Đóng bảng hỗ trợ" onClick={() => closePanel()}><X /></button>
      </header>
      <div hidden={mode !== 'menu'} className={styles.channelList}>
        <button type="button" className={`${styles.channel} ${styles.aiChannel}`} onClick={() => setMode('chat')}><span className={styles.channelIcon}><Bot aria-hidden="true" /></span><span className={styles.channelCopy}><strong>Trò chuyện với trợ lý AI</strong><small>Tư vấn, tra cứu đơn hàng và thanh toán</small></span><ChevronRight className={styles.chevron} aria-hidden="true" /></button>
        {supportChannels.map((channel) => {
          if (channel.id === 'consulting') return null;
          const Icon = channelIcons[channel.icon] || MessageCircle;
          const validUrl = isValidSupportChannelUrl(channel);
          const available = channel.enabled && validUrl;
          const EndIcon = channel.external ? ExternalLink : ChevronRight;
          const content = <><span className={`${styles.channelIcon} ${styles[channel.id] || ""}`}><Icon aria-hidden="true" /></span><span className={styles.channelCopy}><strong>{channel.label}</strong><small>{available ? channel.description : channel.unavailableLabel}</small></span>{available && <EndIcon className={styles.chevron} aria-hidden="true" />}</>;

          if (!available) return <div className={`${styles.channel} ${styles.disabled}`} aria-disabled="true" key={channel.id}>{content}</div>;
          return <a className={styles.channel} href={channel.url} target={channel.external ? "_blank" : undefined} rel={channel.external ? "noopener noreferrer" : undefined} key={channel.id} onClick={() => setOpen(false)}>{content}</a>;
        })}
      </div>
      <div className={styles.chatSlot} hidden={mode !== 'chat'}><SupportChat key={identity} authenticated={session?.status === 'authenticated'} sessionReady={session?.status !== 'checking'} active={open && mode === 'chat'} onContact={() => setMode('menu')} /></div>
      {mode === 'menu' && <p className={styles.panelNote}>Liên hệ trực tiếp qua Zalo hoặc Telegram khi bạn cần nhân viên hỗ trợ.</p>}
    </section>
    <button
      ref={triggerRef}
      type="button"
      className={styles.trigger}
      aria-label={open ? "Đóng bảng hỗ trợ" : "Mở bảng hỗ trợ"}
      aria-expanded={open}
      aria-controls="floating-support-panel"
      onClick={() => setOpen((value) => !value)}
    >
      {open ? <X aria-hidden="true" /> : <Headset aria-hidden="true" />}
    </button>
  </div>;
}
