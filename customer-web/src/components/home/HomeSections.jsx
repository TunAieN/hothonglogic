import {
  ArrowLeftRight, ArrowRight, BookOpen, Coins, Info,
  Link2, MapPin, MessageSquare, Package, PackageSearch, Settings, ShoppingBag, ShoppingCart, Truck,
} from "lucide-react";
import { services } from "../../data/services.js";
import { platforms } from "../../data/platforms.js";
import { guides } from "../../data/helpContent.js";
import Button from "../ui/Button.jsx";
import TrackingSection from "./TrackingSection.jsx";
import FAQSection from "./FAQSection.jsx";
import styles from "./HomeSections.module.css";

const needs = [
  [BookOpen, "Mới tìm hiểu nhập hàng", "Xem dịch vụ, quy trình và cách bắt đầu phù hợp.", "Xem dịch vụ và cách bắt đầu", "/huong-dan"],
  [Link2, "Đã có link sản phẩm", "Chuẩn bị mẫu, thuộc tính và số lượng để gửi yêu cầu mua hộ.", "Chuẩn bị yêu cầu", "/huong-dan/chuan-bi-yeu-cau-mua-ho"],
  [Package, "Đang theo dõi đơn", "Tìm mã đơn và các mốc xử lý của đơn hàng.", "Đến khu vực tra cứu", "/#tra-cuu"],
];
const fees = [
  [Package, "Tiền hàng", "Sản phẩm, thuộc tính và số lượng"],
  [Coins, "Chi phí tại nguồn", "Theo thông tin và báo giá tại nguồn"],
  [ShoppingCart, "Phí mua hộ", "Theo dịch vụ được xác nhận"],
  [Truck, "Vận chuyển Trung – Việt", "Thông tin kiện và điểm nhận"],
  [Settings, "Dịch vụ bổ sung", "Theo yêu cầu được xác nhận"],
];
const steps = [
  ["Gửi yêu cầu", "Cung cấp link sản phẩm và thông tin cần mua."],
  ["Nhận báo giá", "Đối chiếu báo giá theo sản phẩm, thuộc tính và số lượng."],
  ["Xác nhận & xử lý", "Xác nhận thông tin đơn trước khi yêu cầu được xử lý."],
  ["Theo dõi & nhận hàng", "Theo dõi các mốc xử lý và nhận hàng tại Việt Nam."],
];
const checks = [
  [Package, "Trước khi mua", "Kiểm tra link, mẫu, thuộc tính và số lượng."],
  [ArrowLeftRight, "Trong quá trình xử lý", "Đối chiếu mã đơn, thông tin kiện và ghi chú."],
  [Truck, "Khi giao nhận", "Kiểm tra thông tin nhận hàng và tình trạng kiện."],
];
const guideIds = ["purchase-request", "ordering-tool", "order-tracking"];
const prepGuide = "/huong-dan/chuan-bi-yeu-cau-mua-ho";
const preparation = [
  [Link2, "Link và nguồn sản phẩm", "Lưu đường dẫn sản phẩm hoặc thông tin nhà cung cấp."],
  [Settings, "Mẫu và thuộc tính", "Ghi màu, kích thước, phiên bản hoặc lựa chọn hiển thị tại nguồn."],
  [Package, "Số lượng", "Ghi số lượng theo từng mẫu hoặc thuộc tính đã chọn."],
  [MapPin, "Thông tin nhận hàng", "Chuẩn bị thông tin giao nhận cần thiết theo hướng dẫn."],
  [MessageSquare, "Ghi chú cần trao đổi", "Ghi lại những yêu cầu cần làm rõ trước khi xác nhận, nếu có."],
];
const supportTopics = [
  { icon: BookOpen, title: "Chuẩn bị sản phẩm", description: "Xem cách chuẩn bị link, thuộc tính và số lượng trước khi gửi yêu cầu.", links: [["Xem hướng dẫn", prepGuide]] },
  { icon: Coins, title: "Chi phí và dịch vụ", description: "Tìm hiểu các khoản phí và nội dung cần đối chiếu trước khi xác nhận.", links: [["Xem bảng giá", "/bang-gia"], ["Xem dịch vụ", "/dich-vu"]] },
  { icon: PackageSearch, title: "Tra cứu và hỗ trợ đơn", description: "Tìm thông tin trạng thái đơn hàng và các bước kiểm tra khi cần.", links: [["Tra cứu đơn hàng", "#tra-cuu"], ["Xem giải đáp", "/huong-dan#faq"]] },
];
const sourceIds = ["taobao", "tmall", "1688", "alibaba", "future-platforms"];

function Photo({ src, alt }) {
  return <img className={styles.photo} src={src} alt={alt} loading="lazy" decoding="async" />;
}

function Needs() {
  return <section className={styles.block}><div className="container">
    <h2 className="sectionTitle">Bạn muốn bắt đầu từ đâu?</h2>
    <div className={styles.needs}>{needs.map(([Icon, title, description, cta, href]) =>
      <article key={title}><Icon aria-hidden="true" /><div><h3>{title}</h3><p>{description}</p><a href={href}>{cta} <ArrowRight size={16} /></a></div></article>
    )}</div>
  </div></section>;
}

function ServiceOverview() {
  return <section className={styles.block} id="dich-vu"><div className="container">
    <span className="sectionEyebrow">Dịch vụ VietTrung Order</span>
    <h2 className="sectionTitle">Từ yêu cầu đến nhận hàng.</h2>
    <div className={styles.serviceSplit} id="giai-phap">
      <figure className={styles.sourcing}>
        <Photo src="/images/solutions/sourcing.jpg" alt="Các mẫu túi và phụ kiện trưng bày tại quầy hàng" />
        <figcaption>Mặt hàng đa dạng.<br />Quy trình rõ ràng.</figcaption>
      </figure>
      <div className={styles.services}>{services.map(({ id, catalogTitle, description, catalogIcon: Icon }) =>
        <article key={id}><Icon aria-hidden="true" /><div><h3>{catalogTitle}</h3><p>{description}</p><a href={`/dich-vu#service-${id}`} aria-label={`Xem chi tiết ${catalogTitle}`}>Xem chi tiết <ArrowRight size={16} /></a></div></article>
      )}</div>
    </div>
    <div className={styles.sources} id="nguon-hang"><ShoppingBag aria-hidden="true" /><ul>
      {sourceIds.map((id) => platforms.find((platform) => platform.id === id)).filter(Boolean).map((platform) =>
        <li key={platform.id}>{platform.actionHref ? <a href={platform.actionHref}>{platform.name}</a> : platform.name}</li>
      )}
    </ul><p>Khả năng hỗ trợ được xác nhận theo từng nguồn hàng.</p></div>
  </div></section>;
}

function CostOverview() {
  return <section className={`${styles.block} ${styles.tint}`}><div className="container">
    <h2 className="sectionTitle" id="home-cost-title">Hiểu rõ từng khoản trước khi xác nhận đơn</h2>
    <div className={styles.costSplit}>
      <Photo src="/images/solutions/order-tracking.jpg" alt="Minh họa công việc chuẩn bị và đối chiếu thông tin đơn hàng" />
      <div className={styles.costCard}>
        <table aria-labelledby="home-cost-title"><thead><tr><th scope="col">Khoản phí</th><th scope="col">Căn cứ đối chiếu</th></tr></thead>
          <tbody>{fees.map(([Icon, title, basis]) => <tr key={title}><th scope="row"><span><Icon aria-hidden="true" />{title}</span></th><td>{basis}</td></tr>)}</tbody>
        </table>
        <div className={styles.costFoot}><p><Info size={17} aria-hidden="true" /> Tùy đơn và dịch vụ sử dụng.</p><Button href="/bang-gia">Xem các khoản phí</Button></div>
      </div>
    </div>
  </div></section>;
}

function OrderProcess() {
  return <section className={styles.block} id="quy-trinh"><div className="container">
    <h2 className="sectionTitle">Bốn bước rõ ràng, dễ bắt đầu</h2>
    <ol className={styles.steps}>{steps.map(([title, description], index) =>
      <li key={title}><span aria-hidden="true">0{index + 1}</span><h3>{title}</h3><p>{description}</p></li>
    )}</ol>
  </div></section>;
}

function Preparation() {
  return <section className={`${styles.block} ${styles.tint}`} aria-labelledby="preparation-heading">
    <div className={`container ${styles.infoSplit}`}>
      <div>
        <h2 className="sectionTitle" id="preparation-heading">Chuẩn bị thông tin trước khi gửi yêu cầu</h2>
        <p className={styles.lead}>Ghi rõ lựa chọn cho từng sản phẩm để dễ đối chiếu khi nhận báo giá.</p>
        <Button href={prepGuide} variant="secondary">Xem hướng dẫn chuẩn bị</Button>
      </div>
      <dl className={styles.infoRows}>
        {preparation.map(([Icon, title, description]) => <div key={title}>
          <dt><Icon size={21} aria-hidden="true" />{title}</dt><dd>{description}</dd>
        </div>)}
      </dl>
    </div>
  </section>;
}

function SupportTopics() {
  return (
    <section className={styles.support} id="ho-tro" aria-labelledby="support-heading">
      <div className="container">
        <h2 id="support-heading">Tìm đúng thông tin khi cần hỗ trợ</h2>
        <p className={styles.supportIntro}>Chọn tình huống phù hợp để tìm hướng dẫn và thông tin cần đối chiếu.</p>
        <ul className={styles.supportCards}>
          {supportTopics.map(({ icon: Icon, title, description, links }) => (
            <li key={title}>
              <span className={styles.supportIcon}><Icon size={20} aria-hidden="true" /></span>
              <h3>{title}</h3>
              <p>{description}</p>
              <div className={styles.topicLinks}>
                {links.map(([label, href]) => <a key={href} href={href}>{label}</a>)}
              </div>
            </li>
          ))}
        </ul>
      </div>
    </section>
  );
}

function WarehouseGallery() {
  return <section className={styles.block}><div className="container">
    <h2 className="sectionTitle">Hiểu rõ từng chặng xử lý hàng</h2>
    <div className={styles.gallerySplit}>
      <figure><div className={styles.gallery}>
        <Photo src="/images/solutions/china-warehouse.jpg" alt="Lối đi giữa các dãy kệ hàng trong kho" />
        <Photo src="/images/solutions/order-tracking.jpg" alt="Người chuẩn bị thông tin cho kiện hàng" />
        <Photo src="/images/warehouse-aisle.jpg" alt="Các thùng hàng trên kệ lưu trữ" />
      </div><figcaption>Ảnh minh họa hoạt động kho vận</figcaption></figure>
      <div className={styles.checks}>{checks.map(([Icon, title, description]) =>
        <article key={title}><Icon aria-hidden="true" /><div><h3>{title}</h3><p>{description}</p></div></article>
      )}</div>
    </div>
  </div></section>;
}

function StarterGuides() {
  const available = guideIds.map((id) => guides.find((guide) => guide.id === id && guide.status === "published")).filter(Boolean);
  if (!available.length) return null;
  return <section className={`${styles.block} ${styles.tint}`}><div className="container">
    <h2 className="sectionTitle">Chuẩn bị tốt hơn cho đơn hàng đầu tiên</h2>
    <div className={styles.guides}>{available.map((guide) =>
      <article key={guide.id}>
        {guide.thumbnail && <Photo src={guide.thumbnail} alt="" />}
        <div><h3>{guide.title}</h3><p>{guide.description}</p><a href={`/huong-dan/${guide.slug}`} aria-label={`Đọc hướng dẫn: ${guide.title}`}>Đọc hướng dẫn <ArrowRight size={16} /></a></div>
      </article>
    )}</div>
  </div></section>;
}

export function HomeSections() {
  return <><Needs /><ServiceOverview /><CostOverview /><OrderProcess /><Preparation /><TrackingSection /><WarehouseGallery /><StarterGuides /><SupportTopics /><FAQSection />
    <section className={styles.ctaWrap}><div className={`container ${styles.cta}`}>
      <div><h2>Sẵn sàng cho đơn hàng đầu tiên?</h2><p>Tạo tài khoản để bắt đầu nhập hàng Trung – Việt.</p></div>
      <div><Button href="/dang-ky">Tạo tài khoản</Button><Button href="/huong-dan" variant="secondary">Xem hướng dẫn</Button></div>
    </div></section>
  </>;
}
