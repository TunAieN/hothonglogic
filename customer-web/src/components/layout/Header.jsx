import { useCallback, useEffect, useId, useRef, useState } from "react";
import { Bell, BookOpen, ChevronDown, CircleHelp, ClipboardList, LogOut, Menu, PackageCheck, PackagePlus, Search, ShoppingCart, Truck, UserRound, UserRoundPlus, WalletCards, Warehouse, X } from "lucide-react";
import { useCustomerSession } from "../auth/customerSessionContext.js";
import { getAuthLocation } from "../auth/authModalLocation.js";
import { portalRoutes } from "../../config/customerPortal.js";
import styles from "./Header.module.css";

const serviceItems = [
  [PackageCheck, "Mua hộ & đặt hàng", "Tiếp nhận và quản lý yêu cầu mua hàng", "/dich-vu#service-ordering"],
  [Warehouse, "Kho Trung Quốc", "Tiếp nhận, gom kiện và quản lý tại kho", "/dich-vu#service-china-warehouse"],
  [WalletCards, "Thanh toán & công nợ", "Theo dõi đặt cọc và đối soát giao dịch", "/dich-vu#service-payments"],
  [Truck, "Vận chuyển Trung – Việt", "Tìm hiểu hành trình vận chuyển hàng", "/dich-vu#service-shipping"],
];
const guideItems = [
  [BookOpen, "Công cụ đặt hàng", "Làm quen với tiện ích và giỏ hàng", "/huong-dan/cong-cu-dat-hang"],
  [ClipboardList, "Yêu cầu mua hộ", "Chuẩn bị thông tin sản phẩm cần mua", "/huong-dan/chuan-bi-yeu-cau-mua-ho"],
  [Warehouse, "Theo dõi trạng thái đơn", "Tìm hiểu các mốc xử lý và vận chuyển", "/huong-dan/theo-doi-trang-thai-don"],
  [CircleHelp, "Câu hỏi thường gặp", "Giải đáp trước khi sử dụng dịch vụ", "/huong-dan#faq"],
];

function MegaPanel({ type, onNavigate }) {
  const service = type === "services";
  const items = service ? serviceItems : guideItems;
  return <div className={styles.megaPanel} id={`${type}-mega`}><div className={styles.megaIntro}>{service ? <Warehouse /> : <BookOpen />}<h2>{service ? "Một hành trình. Đủ giải pháp." : "Bắt đầu dễ dàng hơn."}</h2><p>{service ? "Đồng hành cùng từng chặng nhập hàng của bạn." : "Những hướng dẫn hữu ích cho hành trình nhập hàng."}</p><a href={service ? "/dich-vu" : "/huong-dan"} onClick={onNavigate}>{service ? "Khám phá tất cả dịch vụ" : "Đến trung tâm hướng dẫn"}</a></div><div className={styles.megaBody}><strong>{service ? "Dịch vụ VietTrung Order" : "Bắt đầu cùng VietTrung Order"}</strong><div className={styles.megaGrid}>{items.map(([Icon, title, description, href]) => <a href={href} key={title} onClick={onNavigate}><span><Icon /></span><div><b>{title}</b><small>{description}</small></div></a>)}</div><div className={styles.megaFoot}><span>Tìm hiểu trước khi bắt đầu</span><a href={service ? "/bang-gia" : "/huong-dan#faq"} onClick={onNavigate}>{service ? "Xem bảng giá" : "Câu hỏi thường gặp"}</a></div></div></div>;
}

const accountLinks = [
  [UserRound, "Tài khoản của tôi", portalRoutes.overview],
  [PackagePlus, "Tạo yêu cầu mua hộ", portalRoutes.createOrder],
  [ShoppingCart, "Giỏ hàng", portalRoutes.cart],
  [ClipboardList, "Đơn hàng của tôi", portalRoutes.orders],
  [WalletCards, "Ví và giao dịch", portalRoutes.wallet],
];

function AccountActions({ account, signOut, closeNavigation }) {
  const [open, setOpen] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const accountRef = useRef(null);
  const triggerRef = useRef(null);
  const panelId = useId();
  const initials = account.name.trim().split(/\s+/).slice(-2).map((part) => part[0]).join("").toLocaleUpperCase("vi");

  useEffect(() => {
    if (!open) return;
    function onPointer(event) {
      if (!accountRef.current?.contains(event.target)) setOpen(false);
    }
    document.addEventListener("pointerdown", onPointer);
    return () => document.removeEventListener("pointerdown", onPointer);
  }, [open]);

  const logout = async () => {
    setBusy(true);
    setError("");
    try { await signOut(); }
    catch {
      setError("Không thể đăng xuất. Vui lòng thử lại.");
      setBusy(false);
    }
  };

  return <div className={styles.account} ref={accountRef} onBlur={(event) => {
    if (!event.currentTarget.contains(event.relatedTarget)) setOpen(false);
  }} onKeyDown={(event) => {
    if (event.key === "Escape" && open) {
      event.stopPropagation();
      setOpen(false);
      triggerRef.current?.focus();
    }
  }}>
    <button className={styles.accountTrigger} type="button" ref={triggerRef} aria-expanded={open} aria-controls={panelId}
      aria-label={`Tài khoản của ${account.name}`} onClick={() => {
        if (!open) closeNavigation();
        setOpen(!open);
      }}>
      <span className={styles.accountAvatar} aria-hidden="true">{initials}</span>
      <span className={styles.accountIdentity}>
        <span className={styles.accountName}>{account.name}</span>
        <span className={styles.accountRole}>Khách hàng</span>
      </span>
      <ChevronDown className={styles.accountChevron} size={18} aria-hidden="true" />
    </button>
    <div className={styles.accountPanel} id={panelId} hidden={!open}>
      <div className={styles.accountPanelIdentity}><strong>{account.name}</strong><span className={styles.accountRole}>Khách hàng</span></div>
      {accountLinks.map(([Icon, label, href]) => <a href={href} key={href}><Icon size={16} aria-hidden="true" />{label}</a>)}
      <button type="button" onClick={logout} disabled={busy}><LogOut size={16} aria-hidden="true" />{busy ? "Đang đăng xuất..." : "Đăng xuất"}</button>
      {error && <p role="alert">{error}</p>}
    </div>
  </div>;
}

function AuthActions({ className, onNavigate, status, recheck }) {
  return <div className={className}>
    {status === "checking" && <span className={styles.accountPlaceholder} role="status"><span className="srOnly">Đang kiểm tra phiên đăng nhập</span></span>}
    {status === "unavailable" && <button className={styles.login} type="button" onClick={recheck}><UserRound size={18} aria-hidden="true" /> Kiểm tra lại phiên</button>}
    {status === "guest" && <>
      <a className={styles.login} href="/dang-nhap" onClick={onNavigate}><UserRound size={18} aria-hidden="true" /> Đăng nhập</a>
      <a className={styles.register} href="/dang-ky" onClick={onNavigate}><UserRoundPlus size={18} aria-hidden="true" /> Đăng ký</a>
    </>}
  </div>;
}

const desktopNav = "(min-width: 1280px)";

export default function Header() {
  const { status, account, recheck, signOut } = useCustomerSession();
  const [mobileOpen, setMobileOpen] = useState(false);
  const [mega, setMega] = useState(null);
  const [hash, setHash] = useState(() => window.location.hash);
  const headerRef = useRef(null);
  const triggerRefs = useRef({});
  const mobileTrigger = useRef(null);
  const closeTimer = useRef(null);
  const openedByHover = useRef(null);
  const { pathname } = getAuthLocation();
  const faqActive = hash === "#faq" && (pathname === "/" || pathname === "/huong-dan");
  const isActive = (href) => href === "/#faq" ? faqActive : !faqActive && (href === pathname || (href !== "/" && pathname.startsWith(`${href}/`)));
  const cancelClose = () => window.clearTimeout(closeTimer.current);
  const scheduleClose = () => { cancelClose(); closeTimer.current = window.setTimeout(() => setMega(null), 160); };

  const closeAll = useCallback(() => {
    window.clearTimeout(closeTimer.current);
    openedByHover.current = null;
    setMega(null);
    setMobileOpen(false);
  }, []);

  useEffect(() => {
    function onPointer(event) { if (!headerRef.current?.contains(event.target)) closeAll(); }
    function onKey(event) {
      if (event.key !== "Escape" || (!mega && !mobileOpen)) return;
      const focusTarget = mobileOpen ? mobileTrigger.current : triggerRefs.current[mega];
      closeAll();
      focusTarget?.focus();
    }
    const onHash = () => setHash(window.location.hash);
    document.addEventListener("pointerdown", onPointer);
    document.addEventListener("keydown", onKey);
    window.addEventListener("hashchange", onHash);
    return () => {
      document.removeEventListener("pointerdown", onPointer);
      document.removeEventListener("keydown", onKey);
      window.removeEventListener("hashchange", onHash);
      window.clearTimeout(closeTimer.current);
    };
  }, [closeAll, mega, mobileOpen]);

  const renderLink = (label, href) => (
    <a href={href} className={styles.navLink} aria-current={isActive(href) ? (href === pathname ? "page" : "location") : undefined} onClick={closeAll}>
      <span>{label}</span>
    </a>
  );
  const renderParent = (type, label, href) => (
    <div className={styles.parentItem} data-open={mega === type}
      onPointerEnter={(event) => {
        if (event.pointerType !== "mouse" || !window.matchMedia(desktopNav).matches) return;
        cancelClose();
        if (mega !== type) { openedByHover.current = type; setMega(type); }
      }}
      onPointerLeave={(event) => {
        if (event.pointerType === "mouse" && window.matchMedia(desktopNav).matches && !event.currentTarget.contains(document.activeElement)) scheduleClose();
      }}>
      {renderLink(label, href)}
      <button ref={(node) => { triggerRefs.current[type] = node; }} type="button" aria-label={`Mở danh mục ${label}`} aria-expanded={mega === type} aria-controls={`${type}-mega`} onClick={() => {
        const hoverOpen = openedByHover.current === type;
        openedByHover.current = null;
        cancelClose();
        setMega((current) => current === type && !hoverOpen ? null : type);
      }}><ChevronDown aria-hidden="true" /></button>
      {mega === type && <MegaPanel type={type} onNavigate={closeAll} />}
    </div>
  );

  return (
    <header ref={headerRef} className={styles.header}>
      <div className={styles.utility}>
        <div className="container">
          <span className={styles.utilityCopy}><b>NHẬP HÀNG TRUNG – VIỆT</b><span>Kết nối nguồn hàng. Chủ động kinh doanh.</span></span>
          <nav aria-label="Liên kết nhanh">
            <a href="/#tra-cuu"><Search size={16} aria-hidden="true" /> Tra cứu đơn hàng</a>
            <a href="/huong-dan"><BookOpen size={17} aria-hidden="true" /> Hướng dẫn cho người mới</a>
          </nav>
        </div>
      </div>
      <div className={`container ${styles.inner}`}>
        <a href="/#top" className={styles.logo} aria-label="VietTrung Order - Trang chủ"><span className={styles.mark}>V</span><strong>VietTrung Order</strong></a>
        <nav id="main-nav" className={`${styles.nav} ${mobileOpen ? styles.open : ""}`} aria-label="Điều hướng chính">
          {renderLink("Trang chủ", "/")}
          {renderParent("services", "Dịch vụ", "/dich-vu")}
          {renderLink("Bảng giá", "/bang-gia")}
          {renderLink("Giới thiệu", "/gioi-thieu")}
          {renderParent("guides", "Hướng dẫn", "/huong-dan")}
          {renderLink("Câu hỏi thường gặp", "/#faq")}
          {status !== "authenticated" && <AuthActions className={styles.mobileActions} status={status} recheck={recheck} onNavigate={closeAll} />}
        </nav>
        {status === "authenticated"
          ? <div className={`${styles.actions} ${styles.signedInActions}`}>
            <a className={styles.notificationLink} href={portalRoutes.notifications} aria-label="Xem thông báo"><Bell size={20} aria-hidden="true" /></a>
            <AccountActions key={account.customer_id} account={account} signOut={signOut} closeNavigation={closeAll} />
          </div>
          : <AuthActions className={styles.actions} status={status} recheck={recheck} />}
        <button ref={mobileTrigger} className={styles.menu} type="button" aria-expanded={mobileOpen} aria-controls="main-nav" aria-label={mobileOpen ? "Đóng menu" : "Mở menu"} onClick={() => {
          if (mobileOpen) closeAll();
          else setMobileOpen(true);
        }}>{mobileOpen ? <X aria-hidden="true" /> : <Menu aria-hidden="true" />}</button>
      </div>
    </header>
  );
}
