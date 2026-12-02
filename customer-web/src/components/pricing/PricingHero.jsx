import styles from "./PricingWorkspace.module.css";
export default function PricingHero() {
  return <section className={styles.hero}><div className={`container ${styles.heroInner}`}><div><span className={styles.eyebrow}>Bảng giá dịch vụ</span><h1>Bảng giá dịch vụ</h1><p>Thông tin tỷ giá, phí mua hộ và cước vận chuyển Trung Quốc – Việt Nam.<br className={styles.desktopBreak} />{" "}Dễ dàng dự trù chi phí và lựa chọn phương án phù hợp.</p></div><img src="/images/pricing/pricing-hero.jpg" alt="Nhân viên kiểm tra kiện hàng trong kho logistics" /></div></section>;
}
