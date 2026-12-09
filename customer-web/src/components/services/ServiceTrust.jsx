import { Boxes, PackageCheck, ShieldCheck, Warehouse } from "lucide-react";
import { warehousePlaceholders } from "../../data/servicePage.js";
import ImageSlot from "../ui/ImageSlot.jsx";
import styles from "./ServiceTrust.module.css";

const stages = [
  { label: "Tiếp nhận & gom kiện", icon: Warehouse },
  { label: "Nhập kho & giao nhận", icon: Boxes },
  { label: "Kiểm tra & đóng gói", icon: PackageCheck },
];

export default function ServiceTrust() {
  return (
    <section className={`section ${styles.trust}`} aria-labelledby="service-trust-title">
      <div className="container">
        <div className={styles.heading}>
          <span className="sectionEyebrow">Khách hàng &amp; hệ thống kho</span>
          <h2 id="service-trust-title" className="sectionTitle">Niềm tin được xây dựng từ sự minh bạch</h2>
          <p className="sectionDescription">Ảnh minh họa hoạt động lưu kho, đóng gói và giao nhận.</p>
        </div>
        <div className={styles.operations}>
          {warehousePlaceholders.map(({ id, title, description, image }, index) => {
            const { label, icon: Icon } = stages[index];
            return (
              <article className={styles.card} key={id}>
                <div className={styles.media}>
                  <ImageSlot src={image} alt={id === "packing" ? "Tay đóng gói kiện hàng" : "Kệ lưu trữ hàng trong kho"} />
                  <span className={styles.photoLabel}>Ảnh minh họa</span>
                </div>
                <div className={styles.content}>
                  <div className={styles.stage}>
                    <span className={styles.number}>0{index + 1}</span>
                    <span>{label}</span>
                    <Icon aria-hidden="true" />
                  </div>
                  <h3>{title}</h3>
                  <p>{description}</p>
                </div>
              </article>
            );
          })}
        </div>
        <div className={styles.feedback} role="note" aria-label="Thông tin đánh giá khách hàng">
          <span className={styles.feedbackIcon}><ShieldCheck aria-hidden="true" /></span>
          <div>
            <h3>Chưa có đánh giá đã xác minh</h3>
            <p>Đánh giá khách hàng sẽ được hiển thị khi có phản hồi đã được xác minh.</p>
          </div>
          <span className={styles.feedbackLabel}>Phản hồi khách hàng</span>
        </div>
      </div>
    </section>
  );
}
