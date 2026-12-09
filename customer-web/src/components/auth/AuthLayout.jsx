import { ArrowLeft, Bell, ClipboardList, Layers3, PackageCheck, ShieldCheck, Truck } from "lucide-react";
import styles from "./LoginPage.module.css";

const warehousePhoto = {
  src: "/images/solutions/china-warehouse.jpg",
  alt: "Ảnh minh họa lối đi giữa các kệ hàng trong kho",
};

const login = {
  badge: "Chào mừng trở lại",
  title: "Tiếp nối hành trình nhập hàng của bạn",
  description: "Truy cập tài khoản để quản lý đơn hàng, theo dõi vận chuyển và sử dụng các tiện ích hiện có.",
  benefits: [
    [PackageCheck, "Quản lý thông tin đơn hàng tập trung"],
    [Truck, "Theo dõi hành trình vận chuyển"],
    [Bell, "Tiếp nhận thông báo trạng thái đơn hàng"],
  ],
  photo: warehousePhoto,
};

const panels = {
  login,
  register: {
    badge: "Bắt đầu cùng VietTrung Order",
    title: "Từ nguồn hàng đến cơ hội kinh doanh",
    description: "Tạo tài khoản và chuẩn bị những thông tin cần thiết cho yêu cầu nhập hàng đầu tiên.",
    benefits: [
      [ClipboardList, "Bắt đầu tạo yêu cầu mua hàng"],
      [Layers3, "Quản lý thông tin trên cùng hệ thống"],
      [PackageCheck, "Theo dõi và đối chiếu quá trình xử lý"],
    ],
    photo: { src: "/images/cargo-port.jpg", alt: "Ảnh minh họa cảng hàng hóa với cần cẩu và container" },
  },
  recovery: {
    ...login,
    badge: "Hỗ trợ tài khoản",
    title: "Lấy lại quyền truy cập, tiếp tục hành trình",
    description: "Sử dụng email đã đăng ký để nhận hướng dẫn khôi phục tài khoản của bạn.",
    benefits: [],
  },
  reset: {
    ...login,
    badge: "Bảo vệ tài khoản",
    title: "Một mật khẩu mới cho khởi đầu an tâm",
    description: "Chọn mật khẩu riêng cho tài khoản và lưu ở nơi an toàn để sử dụng trong lần đăng nhập tiếp theo.",
    benefits: [],
  },
};

function AuthHeader() {
  return (
    <header className={styles.brandHeader}>
      <a className={styles.brand} href="/" aria-label="VietTrung Order – Trang chủ">
        <span className={styles.mark} aria-hidden="true">V</span>
        <span><strong>VietTrung Order</strong><small>ĐẶT HÀNG &amp; VẬN CHUYỂN</small></span>
      </a>
      <a className={styles.homeLink} href="/"><ArrowLeft size={18} aria-hidden="true" /> Quay lại trang chủ</a>
    </header>
  );
}

export default function AuthLayout({ children, mode = "login" }) {
  const { badge, title, description, benefits, photo } = panels[mode];
  const pageClassName = [styles.page, mode === "register" && styles.registerPage,
    (mode === "login" || mode === "register") && styles.compactPage].filter(Boolean).join(" ");
  return (
    <div className={pageClassName}>
      <div className={styles.shell}>
        <AuthHeader />
        <main className={styles.authCard} aria-labelledby="auth-title">
          <div className={styles.formArea}>{children}</div>
          <aside className={styles.intro} aria-labelledby="auth-brand-title">
            <div className={styles.introCopy}>
              <span className={styles.eyebrow}>{badge}</span>
              <h2 id="auth-brand-title">{title}</h2>
              <p>{description}</p>
              {benefits.length > 0 && <ul className={styles.benefits}>
                {benefits.map(([Icon, label]) => <li key={label}><Icon size={21} aria-hidden="true" />{label}</li>)}
              </ul>}
              <small className={styles.security}><ShieldCheck size={17} aria-hidden="true" /> Giữ thông tin đăng nhập cho riêng bạn. Không chia sẻ mật khẩu hoặc mã đặt lại với người khác.</small>
            </div>
            <img className={styles.visual} src={photo.src} alt={photo.alt} decoding="async" />
          </aside>
        </main>
      </div>
    </div>
  );
}
