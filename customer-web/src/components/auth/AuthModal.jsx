import { useLayoutEffect, useRef, useState } from "react";
import { X } from "lucide-react";
import LoginPage from "../../pages/LoginPage.jsx";
import RegisterPage from "../../pages/RegisterPage.jsx";
import logisticsPattern from "./auth-logistics.svg";
import styles from "./AuthModal.module.css";

const tabs = [
  { mode: "login", label: "Đăng nhập", Form: LoginPage },
  { mode: "register", label: "Đăng ký", Form: RegisterPage },
];

export default function AuthModal({ mode, trigger, onSelect, onClose, onBusyChange }) {
  const dialogRef = useRef(null);
  const closeRef = useRef(null);
  const scrollRef = useRef(null);
  const tabRefs = useRef({});
  const previousMode = useRef(mode);
  const [busy, setBusy] = useState(false);

  useLayoutEffect(() => {
    const dialog = dialogRef.current;
    const opener = trigger.current;
    const viewport = window.visualViewport;
    const root = document.documentElement;
    const scrollbarWidth = window.innerWidth - root.clientWidth;
    const { scrollX, scrollY } = window;
    const restoreScroll = () => window.scrollTo({ left: scrollX, top: scrollY, behavior: "instant" });

    function resize() {
      if (!viewport) return;
      dialog.style.setProperty("--auth-height", `${viewport.height}px`);
      dialog.style.setProperty("--auth-top", `${viewport.offsetTop + viewport.height / 2}px`);
    }

    root.style.setProperty("--auth-scrollbar", `${scrollbarWidth}px`);
    root.classList.add(styles.scrollLocked);
    resize();
    viewport?.addEventListener("resize", resize);
    viewport?.addEventListener("scroll", resize);
    dialog.showModal();
    closeRef.current.focus({ preventScroll: true });
    restoreScroll();

    return () => {
      dialog.close();
      root.classList.remove(styles.scrollLocked);
      root.style.removeProperty("--auth-scrollbar");
      viewport?.removeEventListener("resize", resize);
      viewport?.removeEventListener("scroll", resize);
      if (opener?.getClientRects().length) opener.focus({ preventScroll: true });
      else opener?.closest("header")?.querySelector('button[aria-controls="main-nav"]')?.focus({ preventScroll: true });
      restoreScroll();
    };
  }, [trigger]);

  useLayoutEffect(() => {
    if (previousMode.current === mode) return;
    previousMode.current = mode;
    scrollRef.current.scrollTop = 0;
    tabRefs.current[mode].focus({ preventScroll: true });
  }, [mode]);

  function handleBusyChange(value) {
    setBusy(value);
    onBusyChange(value);
  }

  function handleTabKey(event) {
    if (busy) return;
    const key = event.key;
    if (!["ArrowLeft", "ArrowRight", "Home", "End"].includes(key)) return;
    event.preventDefault();
    onSelect(key === "Home" || (key !== "End" && mode === "register") ? "login" : "register");
  }

  function keepFocusInDialog(event) {
    if (event.key !== "Tab") return;
    const focusable = Array.from(event.currentTarget.querySelectorAll("a[href], button, input"))
      .filter((element) => element.tabIndex >= 0 && !element.disabled && element.getClientRects().length);
    const first = focusable[0];
    const last = focusable.at(-1);
    if (document.activeElement !== (event.shiftKey ? first : last)) return;
    event.preventDefault();
    (event.shiftKey ? last : first).focus();
  }

  return (
    <dialog className={styles.dialog} ref={dialogRef} aria-labelledby={`auth-tab-${mode}`}
      onCancel={(event) => { event.preventDefault(); onClose(); }}
      onKeyDown={keepFocusInDialog}
      onClickCapture={(event) => {
        if (busy && event.target.closest("a[href]")) event.preventDefault();
      }}>
      <header className={styles.brandHeader}>
        <img className={styles.pattern} src={logisticsPattern} alt="" />
        <div className={styles.brand}>
          <span className={styles.mark} aria-hidden="true">V</span>
          <span><strong>VietTrung Order</strong><small>ĐẶT HÀNG &amp; VẬN CHUYỂN</small></span>
        </div>
        <button ref={closeRef} className={styles.close} type="button" aria-label="Đóng"
          aria-disabled={busy} onClick={onClose}><X size={21} aria-hidden="true" /></button>
      </header>
      <div className={styles.body} ref={scrollRef}>
        <div className={styles.tabs} role="tablist" aria-label="Tài khoản khách hàng" onKeyDown={handleTabKey}>
          {tabs.map(({ mode: value, label }) => (
            <button key={value} type="button" role="tab" id={`auth-tab-${value}`}
              ref={(node) => { tabRefs.current[value] = node; }} aria-controls={`auth-panel-${value}`}
              aria-selected={mode === value} tabIndex={mode === value ? 0 : -1}
              aria-disabled={busy && mode !== value} onClick={() => onSelect(value)}>{label}</button>
          ))}
        </div>
        {tabs.map(({ mode: value, Form }) => (
          <div key={value} className={styles.panel} role="tabpanel" id={`auth-panel-${value}`}
            aria-labelledby={`auth-tab-${value}`} hidden={mode !== value}>
            <Form onBusyChange={handleBusyChange} onSwitch={() => onSelect(value === "login" ? "register" : "login")} />
          </div>
        ))}
      </div>
    </dialog>
  );
}
