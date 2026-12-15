import { BookOpen, Boxes, Layers3, MapPinned } from "lucide-react";
import styles from "./BenefitsBar.module.css";
const items = [
    [
        Layers3,
        "Mua hàng đa nguồn",
        "Bắt đầu từ link sản phẩm hoặc yêu cầu của bạn.",
        "Khám phá nguồn hàng",
        "#nguon-hang",
    ],
    [
        Boxes,
        "Kho vận Trung Quốc",
        "Tiếp nhận, gom kiện và quản lý hàng tại kho.",
        "Xem dịch vụ kho",
        "/dich-vu#service-china-warehouse",
    ],
    [
        MapPinned,
        "Tra cứu hành trình",
        "Theo dõi các mốc xử lý và vận chuyển đơn.",
        "Tra cứu đơn hàng",
        "#tra-cuu",
    ],
    [
        BookOpen,
        "Hướng dẫn bắt đầu",
        "Chuẩn bị thông tin và làm quen quy trình.",
        "Xem hướng dẫn",
        "/huong-dan",
    ],
];
export default function BenefitsBar() {
    return (
        <section className={styles.wrap} aria-label="Thông tin nổi bật">
            <div className={`container ${styles.bar}`}>
                {items.map(([Icon, title, text, label, href]) => (
                    <article key={title}>
                        <span>
                            <Icon />
                        </span>
                        <div>
                            <strong>{title}</strong>
                            <p>{text}</p>
                            <a href={href}>{label}</a>
                        </div>
                    </article>
                ))}
            </div>
        </section>
    );
}
