import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { BellRing, Boxes, Megaphone, ShoppingBag } from "lucide-react";
import { formatDateTime } from "../../utils/customerFormatters.js";
import { IntegrationNotice, PageHeader } from "../../components/customer/PortalComponents.jsx";
import { useDemoPortal } from "../../components/customer/DemoPortalContext.jsx";
import styles from "../../components/customer/CustomerPortal.module.css";
import { getCustomerNotifications, markAllCustomerNotificationsRead, markCustomerNotificationRead } from "../../api/customerPortal.js";
import { EmptyState, LoadingState } from "../../components/customer/PortalComponents.jsx";

const icons = { order: ShoppingBag, package: Boxes, system: Megaphone };
export default function NotificationsPage({ data }) {
  const [filter, setFilter] = useState("all"); const { markNotificationRead } = useDemoPortal();
  const notifications = useMemo(() => data.notifications.filter((item) => filter === "all" || (filter === "unread" ? item.unread : item.type === filter)), [data.notifications, filter]);
  return <><PageHeader title="Thông báo" description="Theo dõi cập nhật đơn hàng, kiện hàng và thông báo hệ thống." action={<button type="button" className={styles.secondaryAction} onClick={() => data.notifications.filter((item) => item.unread).forEach((item) => markNotificationRead(item.id))}>Đánh dấu tất cả đã đọc</button>} /><IntegrationNotice>Trạng thái đã đọc chỉ được lưu trong Development Demo Mode; chưa đồng bộ backend.</IntegrationNotice><div className={styles.tabs}>{[["all","Tất cả"],["unread","Chưa đọc"],["order","Đơn hàng"],["package","Vận chuyển"],["system","Hệ thống"]].map(([value,label]) => <button key={value} type="button" className={filter === value ? styles.active : ""} onClick={() => setFilter(value)}>{label}</button>)}</div><section className={styles.panel}><div className={styles.notificationList}>{notifications.map((item) => { const Icon = icons[item.type] || BellRing; return <article className={styles.notificationItem} key={item.id}><span><Icon /></span><div><strong>{item.title}{item.unread && " • Chưa đọc"}</strong><p>{item.body}</p>{item.unread && <button type="button" className={styles.linkButton} onClick={() => markNotificationRead(item.id)}>Đánh dấu đã đọc</button>}</div><time>{formatDateTime(item.createdAt)}</time></article>; })}</div>{!notifications.length && <p>Không có thông báo phù hợp.</p>}</section></>;
}

export function RealNotificationsPage({ onUnreadChange }) {
  const [rows, setRows] = useState([]);
  const [meta, setMeta] = useState({ unread: 0, total: 0, current_page: 1, last_page: 1 });
  const [filter, setFilter] = useState("all");
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const sequence = useRef(0);
  const invalidateRequests = useCallback(() => { sequence.current++; }, []);
  const dialog = useRef(null);
  const load = useCallback(() => {
    const current = ++sequence.current;
    return getCustomerNotifications({ per_page: 20, page, ...(filter === "unread" ? { unread: 1 } : { category: filter }) })
      .then(result => {
        if (current !== sequence.current) return;
        setRows(result.data || []); setMeta(result.meta || { unread: 0, total: 0 });
        onUnreadChange?.(Number(result.meta?.unread || 0)); setError("");
      }).catch(reason => { if (current === sequence.current) setError(reason.message || "Không thể tải thông báo."); })
      .finally(() => { if (current === sequence.current) setLoading(false); });
  }, [onUnreadChange, page, filter]);
  useEffect(() => {
    void load();
    const refresh = () => { if (document.visibilityState === "visible") void load({ silent: true }); };
    const timer = window.setInterval(refresh, 30000);
    window.addEventListener("focus", refresh); document.addEventListener("visibilitychange", refresh);
    return () => { invalidateRequests(); window.clearInterval(timer); window.removeEventListener("focus", refresh); document.removeEventListener("visibilitychange", refresh); };
  }, [load, invalidateRequests]);
  useEffect(() => { if (selected && dialog.current && !dialog.current.open) dialog.current.showModal(); }, [selected]);
  const mark = async id => {
    if (busy) return;
    setBusy(true); setError("");
    try { if (id) await markCustomerNotificationRead(id); else await markAllCustomerNotificationsRead(); await load({ silent: true }); }
    catch (reason) { setError(reason.message || "Không thể cập nhật trạng thái đọc."); }
    finally { setBusy(false); }
  };
  const safeLink = value => typeof value === "string" && /^\/tai-khoan(?:\/|\?)/.test(value) ? value : null;
  const priority = value => ({ normal: "Thông thường", important: "Quan trọng", urgent: "Khẩn cấp" }[value] || "Thông thường");
  const iconFor = type => /warehouse/.test(type) ? Boxes : /order|purchase|deposit/.test(type) ? ShoppingBag : type === "general" ? Megaphone : BellRing;
  return <><PageHeader title="Thông báo" description="Cập nhật đơn hàng, thanh toán, kho hàng và hỗ trợ khách hàng." action={<button type="button" className={styles.secondaryAction} disabled={!meta.unread || busy} onClick={() => void mark()}>Đánh dấu tất cả đã đọc</button>} />
    <div className={styles.tabs}>{[["all","Tất cả"],["unread","Chưa đọc"],["order","Đơn hàng"],["payment","Thanh toán"],["warehouse","Kho hàng"],["delivery","Giao nhận"],["support","Hỗ trợ"],["general","Thông báo chung"]].map(([value,label]) => <button key={value} type="button" className={filter === value ? styles.active : ""} onClick={() => { setFilter(value); setPage(1); }}>{label}</button>)}</div>
    <section className={styles.panel}>{error && <p role="alert">{error} <button type="button" onClick={() => void load()}>Thử lại</button></p>}{loading ? <LoadingState /> : rows.length ? <div className={styles.notificationList}>{rows.map(item => { const Icon = iconFor(item.type); return <article className={styles.notificationItem} key={item.id}><span><Icon /></span><div><strong>{item.title}{!item.read_at && " • Chưa đọc"}</strong><p style={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>{item.body?.slice(0, 180)}{item.body?.length > 180 ? "…" : ""}</p><small>{item.source === "staff" ? "Nhân viên hỗ trợ" : "Thông báo hệ thống"}{item.priority && item.priority !== "normal" ? ` · ${priority(item.priority)}` : ""}</small><div><button type="button" className={styles.linkButton} onClick={() => setSelected(item)}>Xem thông báo</button>{safeLink(item.action_url) && <a className={styles.linkButton} href={safeLink(item.action_url)}>Mở đối tượng liên quan</a>}{!item.read_at && <button type="button" disabled={busy} className={styles.linkButton} onClick={() => void mark(item.id)}>Đánh dấu đã đọc</button>}</div></div><time>{formatDateTime(item.sent_at || item.created_at)}</time></article>; })}</div> : <EmptyState title="Không có thông báo phù hợp" description="Thông báo mới sẽ xuất hiện tại đây." />}
    <div style={{ display: "flex", gap: 16, alignItems: "center", marginTop: 16 }}><button type="button" className={styles.secondaryAction} disabled={page <= 1 || loading} onClick={() => setPage(value => value - 1)}>Trang trước</button><span>Trang {page}/{meta.last_page || 1} · {meta.total} thông báo</span><button type="button" className={styles.secondaryAction} disabled={page >= (meta.last_page || 1) || loading} onClick={() => setPage(value => value + 1)}>Trang sau</button></div></section>
    <dialog ref={dialog} className={styles.notificationDialog} onCancel={() => setSelected(null)} onClose={() => setSelected(null)} aria-labelledby="notification-detail-title">{selected && <><h2 id="notification-detail-title">{selected.title}</h2><small>{selected.source === "staff" ? "Nhân viên hỗ trợ" : "Thông báo hệ thống"} · {priority(selected.priority)}</small><p style={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>{selected.body}</p><p>{formatDateTime(selected.sent_at || selected.created_at)}</p><div style={{ display: "flex", gap: 12, flexWrap: "wrap" }}>{safeLink(selected.action_url) && <a className={styles.primaryAction} href={safeLink(selected.action_url)}>Mở đối tượng liên quan</a>}{!rows.find(row => row.id === selected.id)?.read_at && <button type="button" disabled={busy} className={styles.secondaryAction} onClick={() => void mark(selected.id)}>Đánh dấu đã đọc</button>}<button type="button" className={styles.secondaryAction} onClick={() => { dialog.current?.close(); setSelected(null); }}>Đóng</button></div></>}</dialog>
  </>;
}
