import { ArrowRight, CirclePlay, Truck } from "lucide-react";
import Button from "../ui/Button.jsx";
import HeroSlider from "./HeroSlider.jsx";
import styles from "./HeroSection.module.css";

export default function HeroSection() {
  return (
    <section className={styles.hero} id="top" aria-labelledby="hero-title">
      <HeroSlider>
        <div className={styles.copy}>
          <span className={styles.badge}>Giải pháp nhập hàng Trung – Việt</span>
          <h1 id="hero-title">
            <span>Đặt hàng Trung Quốc,</span>{" "}
            <span>dễ dàng và minh bạch.</span>{" "}
            <em>Chủ động từng chặng.</em>
          </h1>
          <p>Tìm nguồn, đặt mua, lưu kho và theo dõi đơn hàng trên cùng một hệ thống.</p>
          <div className={styles.ctas}>
            <Button href="#dich-vu" variant="secondary">Khám phá dịch vụ</Button>
            <Button href="#quy-trinh" variant="secondary" className={styles.secondaryCta}><CirclePlay size={17} aria-hidden="true" /> Xem quy trình</Button>
          </div>
        </div>
        <aside className={styles.journey}>
          <Truck size={17} aria-hidden="true" /> Kho Trung Quốc <ArrowRight size={15} aria-hidden="true" /> Kho Việt Nam
        </aside>
      </HeroSlider>
    </section>
  );
}
