import { useCallback, useEffect, useState } from "react";
import { ChevronDown, Eye, Image, ImageOff, ShoppingCart, ZoomIn } from "lucide-react";
import { customerPurchaseEvidenceUrl } from "../../api/customerPortal.js";
import { Modal } from "../../components/customer/PortalComponents.jsx";
import { formatDateTime, formatVnd } from "../../utils/customerFormatters.js";
import styles from "./ChinaPurchaseGallery.module.css";

const evidenceLabels = {
  purchase_confirmation: ["Xác nhận đơn mua", "Đơn mua"],
  shipping_fee: ["Minh chứng phí vận chuyển", "Phí ship"],
  payment_confirmation: ["Xác nhận thanh toán", "Thanh toán"],
  tracking: ["Minh chứng vận đơn", "Vận đơn"],
};
const evidenceLabel = (row) => evidenceLabels[row.evidence_type] ?? ["Ảnh minh chứng", "Minh chứng"];
const demoLabel = "Ảnh minh họa phục vụ demo";
const rateFormat = new Intl.NumberFormat("vi-VN", { maximumFractionDigits: 6 });
const shippingStatuses = { pending: "Chờ xác nhận", free: "Shop miễn phí", confirmed: "Đã xác nhận" };
const cny = (value) => value == null ? "Chưa xác định" : `${value} CNY`;
function EvidenceImage({ src, label, thumbnail = false }) {
  const [failed, setFailed] = useState(false);
  const [message, setMessage] = useState("Không tải được ảnh minh chứng.");

  useEffect(() => {
    if (!failed) return;
    const controller = new AbortController();
    void fetch(src, { credentials: "include", headers: { Accept: "application/json" }, signal: controller.signal })
      .then((response) => {
        if (controller.signal.aborted) return;
        if (response.status === 401) setMessage("Phiên đăng nhập đã hết hạn. Hãy đăng nhập lại để xem ảnh.");
        if (response.status === 403) setMessage("Bạn không có quyền xem ảnh minh chứng này.");
        if (response.status === 404) setMessage("Ảnh minh chứng hiện không tải được hoặc đã được thu hồi.");
      })
      .catch(() => {});
    return () => controller.abort();
  }, [failed, src]);

  return failed
    ? <span className={styles.imageError} role="status"><ImageOff size={16} aria-hidden="true" />{message}</span>
    : <img loading={thumbnail ? "lazy" : undefined} src={src} alt={label} onError={() => setFailed(true)} />;
}

function PurchaseEvidence({ orderId, evidence }) {
  const [active, setActive] = useState(null);
  const close = useCallback(() => setActive(null), []);
  const selected = active === null ? null : evidence[active];

  return <section className={styles.evidence}>
    <header className={styles.evidenceHeader}>
      <span className={styles.evidenceIcon}><Image size={19} aria-hidden="true" /></span>
      <div><h4>Ảnh minh chứng mua hàng</h4><p>{evidence.length === 1 ? "1 ảnh" : "Ảnh xác nhận đơn mua, phí ship hoặc thông tin vận đơn."}</p></div>
      {evidence.length > 1 && <button type="button" onClick={() => setActive(0)}><Eye size={15} /> Xem tất cả ({evidence.length})</button>}
    </header>
    {!evidence.length && <p className={styles.empty}>Nhân viên chưa cập nhật ảnh.</p>}
    {!!evidence.length && <div className={styles.thumbnails}>{evidence.map((row, index) => {
      const [label, badge] = evidenceLabel(row);
      return <figure key={row.id} className={styles.evidenceTile}>
        <button type="button" onClick={() => setActive(index)} aria-label={`Xem ${label} ${index + 1}`}>
          <EvidenceImage src={customerPurchaseEvidenceUrl(orderId, row.id)} label={label} thumbnail />
          <span className={styles.evidenceBadge}>{badge}</span><ZoomIn className={styles.zoomIcon} size={22} aria-hidden="true" />
        </button>
        {row.is_demo && <figcaption>{demoLabel}</figcaption>}
      </figure>;
    })}</div>}
    {selected && <Modal open title={evidenceLabel(selected)[0]} description={selected.is_demo ? demoLabel : formatDateTime(selected.created_at)} onClose={close} className={styles.viewer}>
      <EvidenceImage key={selected.id} src={customerPurchaseEvidenceUrl(orderId, selected.id)} label={evidenceLabel(selected)[0]} />
      {evidence.length > 1 && <div className={styles.viewerNavigation}>
        <button type="button" disabled={active === 0} onClick={() => setActive(active - 1)}>Ảnh trước</button>
        <span>{active + 1} / {evidence.length}</span>
        <button type="button" disabled={active + 1 === evidence.length} onClick={() => setActive(active + 1)}>Ảnh tiếp</button>
      </div>}
    </Modal>}
  </section>;
}

function PurchaseCard({ purchase, orderId, collapsible }) {
  const [expanded, setExpanded] = useState(true);
  const shippingStatus = purchase.china_shipping_status;
  const pending = shippingStatus === "pending";
  const draft = purchase.status === "recorded";
  const title = `${purchase.platform === "1688" ? "1688" : "Taobao"} · ${draft ? "Đơn mua đang ghi nhận" : purchase.external_order_code}`;

  return <article className={styles.purchase}>
    <header className={styles.purchaseHeader}>
      <div>
        <h3>{title}</h3>
        {!draft && <p><span>{purchase.shop_name || "Chưa có tên shop"}</span><span>{formatDateTime(purchase.purchased_at)}</span><span className={styles.bought}>Đã mua</span></p>}
      </div>
      {collapsible && <button type="button" aria-expanded={expanded} aria-label={`${expanded ? "Thu gọn" : "Mở rộng"} ${title}`} onClick={() => setExpanded(!expanded)}><ChevronDown size={18} /></button>}
    </header>
    {expanded && <div className={styles.purchaseBody}>
      {!draft && <div className={styles.costs}>
        <dl>
          <div><dt>Tiền hàng</dt><dd>{cny(purchase.goods_cny)}</dd></div>
          <div><dt>Phí vận chuyển nội địa Trung Quốc</dt><dd>
            {cny(pending ? null : purchase.net_shipping_cny)}
            {!pending && purchase.net_shipping_vnd != null && <small className={styles.feeVnd}>{formatVnd(purchase.net_shipping_vnd)}</small>}
          </dd></div>
          {Number(purchase.china_shipping_refund_cny) > 0 && <div><dt>Shop hoàn phí</dt><dd>{cny(purchase.china_shipping_refund_cny)}</dd></div>}
          <div className={styles.total}><dt>Tổng chi phí mua</dt><dd>{cny(pending ? null : purchase.purchase_total_cny)}</dd></div>
        </dl>
        <dl>
          <div><dt>Tỷ giá chốt phí</dt><dd>{Number(purchase.china_shipping_rate) > 0 ? `${rateFormat.format(Number(purchase.china_shipping_rate))} đ/CNY` : "Chưa xác định"}</dd></div>
          <div><dt>Quy đổi VND (tham khảo)</dt><dd>{pending || purchase.purchase_total_vnd == null ? "Chưa xác định" : formatVnd(purchase.purchase_total_vnd)}</dd></div>
          <div><dt>Trạng thái phí ship</dt><dd><span className={`${styles.shippingBadge} ${pending || !shippingStatuses[shippingStatus] ? styles.pending : styles.bought}`}>{shippingStatuses[shippingStatus] || "Chưa xác định"}</span></dd></div>
        </dl>
      </div>}
      {!draft && purchase.items?.length > 0 && <details className={styles.purchaseItems}>
        <summary>Sản phẩm trong đơn mua ({purchase.items.length})</summary>
        <ul>{purchase.items.map((item) => <li key={item.id}>{item.name} × {item.quantity}</li>)}</ul>
      </details>}
      <PurchaseEvidence orderId={orderId} evidence={purchase.evidence ?? []} />
    </div>}
  </article>;
}

export function ChinaPurchaseGallery({ orderId, purchases }) {
  return <section className={styles.panel} aria-label="Thông tin mua hàng tại Trung Quốc">
    <header className={styles.panelHeader}><ShoppingCart size={19} aria-hidden="true" /><h2>Thông tin mua hàng tại Trung Quốc</h2></header>
    <div className={styles.grid}>{purchases?.length ? purchases.map((purchase) => <PurchaseCard
      key={purchase.id} purchase={purchase} orderId={orderId} collapsible={purchases.length > 1}
    />) : <p className={styles.empty}>Nhân viên chưa cập nhật ảnh.</p>}</div>
  </section>;
}
