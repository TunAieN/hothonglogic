import { useRef } from 'react';
import {usePickupPasses} from "./PickupPasses";
import { OrderImportTax, TransportParcels } from "./CustomerCustoms.jsx";
import { AlertCircle, ArrowLeft, Box, CalendarDays, CheckCircle2, Coins, Copy, CreditCard, FileText, Headphones, Layers3, ExternalLink, Mail, MapPin, Phone, ShoppingBag, UserRound, Zap } from "lucide-react";
import { EmptyState, StatusBadge } from "../../components/customer/PortalComponents.jsx";
import ProductThumbnail from "../../components/customer/ProductThumbnail.jsx";
import { formatDateTime, formatVnd } from "../../utils/customerFormatters.js";
import { PurchaseFeeDisplay } from "../../components/customer/PurchaseFeeSummary.jsx";
import { ChinaPurchaseGallery } from "./ChinaPurchaseGallery.jsx";
import OrderValueAddedResults from './OrderValueAddedResults.jsx';
import { OrderShippingWorkspace } from "./OrderShippingWorkspace.jsx";
import styles from "./OrderPurchaseDetail.module.css";
import { knownShopCount, productPresentation } from "./orderProductPresentation.js";

const money = new Intl.NumberFormat("vi-VN", { maximumFractionDigits: 2 });
const cny = (value) => value == null || value === "" ? "Chưa xác định" : `${money.format(value)} CNY`;
const creationSources = { customer_portal: "Khách hàng tự gửi", admin_portal: "Nhân viên tạo hộ", legacy: "Đơn cũ / chưa phân loại" };
const depositStatuses = {
  paid: "Đã thanh toán cọc", partial_paid: "Đã thanh toán một phần cọc",
  waiting_payment: "Chờ thanh toán cọc", unpaid: "Chưa thanh toán cọc", draft: "Chưa phát hành phiếu cọc",
};

function Card({ icon: Icon, title, children, id, subtitle }) {
  return <section className={styles.card} aria-label={title}>
    <header className={styles.cardHeader}><Icon size={19} aria-hidden="true" /><h2 id={id}>{title}</h2>{subtitle && <span className={styles.cardSubtitle}>{subtitle}</span>}</header>
    {children}
  </section>;
}

function Rows({ entries }) {
  return <dl className={styles.rows}>
    {entries.map(([label, value, Icon, emphasis]) => <div key={label} className={emphasis ? styles.emphasis : undefined}>
      <dt>{Icon && <Icon size={15} aria-hidden="true" />}{label}</dt><dd>{value}</dd>
    </div>)}
  </dl>;
}

// Sum amounts returned for each confirmed purchase at their existing precision.
function sumPurchaseAmounts(purchases, field, scale) {
  const amounts = purchases.map((purchase) => purchase[field]);
  if (amounts.some((amount) => amount == null || amount === "" || !Number.isFinite(Number(amount)))) return null;
  return amounts.reduce((sum, amount) => sum + Math.round(Number(amount) * scale), 0) / scale;
}

function OrderOverview({ order, productCount, quantity, payment }) {
  const purchases = (order.purchases ?? []).filter((purchase) => purchase.status !== "recorded");
  const purchasedQuantity = purchases.reduce((sum, purchase) =>
    sum + (purchase.items ?? []).reduce((count, item) => count + Number(item.quantity), 0), 0);
  const hasCompletePurchases = purchases.length > 0 && purchasedQuantity === Number(quantity) && Number(quantity) > 0;
  const hasPendingFee = purchases.some(({ china_shipping_status, net_shipping_cny }) =>
    china_shipping_status === "pending" || net_shipping_cny == null);
  const canShowPurchaseTotals = hasCompletePurchases && !hasPendingFee;
  const shipping = canShowPurchaseTotals ? sumPurchaseAmounts(purchases, "net_shipping_cny", 100) : null;
  const total = canShowPurchaseTotals ? sumPurchaseAmounts(purchases, "purchase_total_cny", 100) : null;
  const totalVnd = canShowPurchaseTotals ? sumPurchaseAmounts(purchases, "purchase_total_vnd", 1) : null;
  const goodsVnd = Number(order.exchange_rate) > 0 && order.product_total_vnd != null ? formatVnd(order.product_total_vnd) : "Chưa xác định";
  return <Card icon={Layers3} title="Tổng quan đơn hàng">
    <div className={styles.cardBody}>
      {order.purchase_fee && <PurchaseFeeDisplay fee={order.purchase_fee} variant="order-detail" />}
      <Rows entries={[
        ["Tổng số sản phẩm", `${productCount} sản phẩm`],
        ["Tổng số lượng", quantity],
        ["Tiền hàng", cny(order.product_total_cny)],
        ["Phí ship nội địa TQ", shipping === null && hasPendingFee ? "Chờ xác nhận" : cny(shipping)],
        ["Tổng chi phí mua", cny(total), null, true],
        ...(purchases.length
          ? [["Quy đổi chi phí mua (tham khảo)", totalVnd === null ? "Chưa xác định" : formatVnd(totalVnd)]]
          : [["Quy đổi tiền hàng (tham khảo)", goodsVnd]]),
        ["Trạng thái thanh toán", payment],
        ...(Number(order.payment?.requested_amount_vnd) > 0 ? [["Số tiền cọc theo yêu cầu", formatVnd(order.payment.requested_amount_vnd)]] : []),
        ...(Number(order.payment?.paid_amount_vnd) > 0 ? [["Tiền cọc đã trả", formatVnd(order.payment.paid_amount_vnd)]] : []),
      ]} />
      {hasPendingFee && <p className={styles.notice}><AlertCircle size={15} />Tổng chi phí mua chưa hoàn chỉnh vì còn phí ship nội địa TQ chưa xác định.</p>}
      {!hasPendingFee && !!purchases.length && !hasCompletePurchases && <p className={styles.notice}><AlertCircle size={15} />Đơn mua đã ghi nhận chưa đủ số lượng để hiển thị tổng chi phí cả đơn.</p>}
      {!purchases.length && order.creation_source === "customer_portal" && <p className={styles.notice}><AlertCircle size={15} />Giá và quy đổi chỉ mang tính tham khảo cho đến khi nhân viên xác nhận.</p>}
    </div>
  </Card>;
}

export function ProductTable({ items, status, reference }) {
  const priceLabel = reference ? "Đơn giá tham khảo" : "Đơn giá";
  const shopCount = knownShopCount(items);
  return <Card icon={Box} title={`Sản phẩm (${items.length})`} subtitle={shopCount ? `${shopCount} cửa hàng` : null} id="order-purchase-products">
    {items.length ? <div className={styles.tableFrame}>
      <table className={styles.products} aria-labelledby="order-purchase-products">
        <thead><tr><th scope="col">Sản phẩm</th><th scope="col">Cửa hàng</th><th scope="col">SL</th><th scope="col">{priceLabel} (CNY)</th><th scope="col">Thành tiền (CNY)</th><th scope="col">Trạng thái</th></tr></thead>
        <tbody>{items.map((item) => {
          const display = productPresentation(item);
          const name = item.product_name || "Chưa có tên sản phẩm";
          const priceSubtotal = item.reference_subtotal_cny ?? (Number(item.subtotal_cny) > 0 ? item.subtotal_cny : null);
          return <tr key={item.id}>
            <td><div className={styles.product}>
              <ProductThumbnail src={item.product_image} alt={name} size="medium" />
              <div className={styles.productInfo}><strong title={name}>{name}</strong>
                {display.variant && <span className={styles.variant} title={display.variant}>{display.variant}</span>}
                {item.source_sku_id && <span className={styles.sku} title={`SKU: ${item.source_sku_id}`}>SKU: {item.source_sku_id}</span>}
                <div className={styles.productLinks}>
                  {display.productUrl && <a href={display.productUrl} target="_blank" rel="noopener noreferrer"><ExternalLink size={12} aria-hidden="true" />Xem sản phẩm</a>}
                  {display.note && <details className={styles.productNote}><summary><FileText size={12} aria-hidden="true" />Xem ghi chú</summary><p>{display.note}</p></details>}
                </div>
              </div>
            </div></td>
            <td><span className={styles.mobileLabel}>Cửa hàng</span><div className={styles.shop}>
              <strong title={display.shopName}>{display.shopName}</strong>
              <small>{display.platform}</small>
              {display.shopUrl && <a href={display.shopUrl} target="_blank" rel="noopener noreferrer"><ExternalLink size={12} aria-hidden="true" />Xem shop</a>}
            </div></td>
            <td><span className={styles.mobileLabel}>Số lượng</span><strong>{item.quantity}</strong></td>
            <td><span className={styles.mobileLabel}>{priceLabel}</span>{cny(item.price_cny)}</td>
            <td><span className={styles.mobileLabel}>Thành tiền</span><strong>{cny(priceSubtotal)}</strong></td>
            <td><span className={styles.mobileLabel}>Trạng thái</span><StatusBadge status={status} /></td>
          </tr>;
        })}</tbody>
      </table>
    </div> : <EmptyState title="Đơn hàng chưa có sản phẩm" />}
  </Card>;
}

function OrderRequest({ order }) {
  return <Card icon={FileText} title="Yêu cầu & ghi chú"><div className={styles.cardBody}><h3>Ghi chú chung</h3><p className={styles.note}>{order.note || "Không có ghi chú."}</p></div></Card>;
}

function OrderContact({ order }) {
  const contact = order.customer_contact;
  const submitter = order.submitted_by;
  return <Card icon={FileText} title="Thông tin liên hệ">
    <div className={styles.cardBody}>
      {contact || submitter ? <Rows entries={[
        ["Người liên hệ", contact?.name || "Chưa cung cấp", UserRound],
        ["Số điện thoại", contact?.phone || submitter?.phone || "Chưa cung cấp", Phone],
        ["Email", contact?.email || submitter?.email || "Chưa cung cấp", Mail],
      ]} /> : <p className={styles.muted}>Chưa có thông tin liên hệ trong dữ liệu đơn.</p>}
      <Rows entries={[["Nguồn tạo đơn", <span className={styles.source}>{creationSources[order.creation_source] || "Chưa có thông tin"}</span>, ShoppingBag]]} />
    </div>
  </Card>;
}

export function OrderPurchaseDetail({ order, routes, copyOrderCode, copyState, onEditCheckout, onAcceptService, serviceBusy, serviceError }) {
  const items = order.items ?? [];
  const productCount = order.item_count ?? items.length;
  const quantity = order.quantity ?? items.reduce((sum, item) => sum + Number(item.quantity || 0), 0);
  const reference = order.creation_source === "customer_portal";
  const serviceActions = useRef(null);
  const pickup = usePickupPasses(order.id);
  const paymentLabel = order.payment?.status
    ? depositStatuses[order.payment.status] || `Cọc: ${order.payment.status.replaceAll("_", " ")}`
    : "Chưa có yêu cầu thanh toán";
  const payment = order.refund_cancellation?.state === "completed" ? <span className={styles.paid}>Đã hoàn vào ví</span> : pickup.payment || <span className={order.payment?.status === "paid" ? styles.paid : undefined}>{paymentLabel}</span>;
  const stats = [
    ["Trạng thái đơn", pickup.status || <StatusBadge status={order.status} />, CheckCircle2, styles.green],
    ["Ngày tạo", formatDateTime(order.created_at), CalendarDays, styles.violet],
    ["Tổng sản phẩm", `${productCount} sản phẩm`, Box, styles.blue],
    [reference ? "Tiền hàng tham khảo" : "Tổng tiền hàng", cny(order.product_total_cny), Coins, styles.amber],
    ["Thanh toán", payment, CreditCard, styles.blue],
    ["Nhân viên phụ trách", order.account_manager?.name || "Chưa tiếp nhận", UserRound, styles.violet],
  ];

  return <div className={styles.page}>
    {order.refund_cancellation && <section className={styles.card} aria-label="Thông tin hoàn tiền"><div className={styles.cardBody}><h2>{order.refund_cancellation.active ? 'Đang xử lý hoàn tiền và hủy đơn' : order.refund_cancellation.state === 'completed' ? 'Đã hoàn tiền và hủy đơn' : 'Thông tin yêu cầu hoàn tiền'}</h2><p>Hồ sơ {order.refund_cancellation.case_code}</p>{order.refund_cancellation.refunded_vnd > 0 && <p>Đã hoàn vào ví <strong>{formatVnd(order.refund_cancellation.refunded_vnd)}</strong> · {order.refund_cancellation.reference}{order.refund_cancellation.executed_at && <> · {formatDateTime(order.refund_cancellation.executed_at)}</>}</p>}</div></section>}

    <header className={styles.hero}>
      <div className={styles.heroTitle}><span><ShoppingBag size={26} aria-hidden="true" /></span><div>
        <h1>Chi tiết đơn mua hộ</h1><p>Theo dõi thông tin mua hàng, vận chuyển và thanh toán.</p>
      </div></div>
      <div className={styles.code}>
        <div><span>Mã đơn </span><strong>{order.order_code}</strong><button type="button" onClick={copyOrderCode} aria-label="Sao chép mã đơn"><Copy size={16} /></button></div>
        {copyState && <small role="status">{copyState}</small>}
      </div>
      <div className={styles.heroArtwork} aria-hidden="true"><Box strokeWidth={1.2} /><MapPin strokeWidth={1.5} /></div>
    </header>
    <section className={styles.stats} aria-label="Tổng quan nhanh">
      {stats.map(([label, value, Icon, tone]) => <div className={`${styles.stat} ${tone}`} key={label}>
        <span className={styles.statIcon}><Icon size={20} aria-hidden="true" /></span>
        <div><small>{label}</small><strong>{value}</strong></div>
      </div>)}
    </section>
    {pickup.cards}
    <OrderValueAddedResults actions={serviceActions} packages={order.transport?.packages} key={`vas-${order.id}`} orderId={order.id} />
    <OrderShippingWorkspace key={order.id} order={order} routes={routes} onEditCheckout={onEditCheckout} onAcceptService={onAcceptService} serviceBusy={serviceBusy} serviceError={serviceError}>{({ shipping, progress }) => <>
    <div className={styles.columns}>
      <div className={styles.stack}>
        <ChinaPurchaseGallery orderId={order.id} purchases={order.purchases} />
        <ProductTable items={items} status={order.status} reference={reference} />
        <OrderRequest order={order} />
        {shipping}
        <TransportParcels transport={order.transport} trackingUrl={routes.tracking} />
      </div>
      <aside className={styles.stack}>
        <OrderOverview order={order} productCount={productCount} quantity={quantity} payment={payment} />
        <OrderImportTax tax={order.import_tax} paymentUrl={routes.payments || routes.orderPayments} />
        <OrderContact order={order} />
        <Card icon={Zap} title="Thao tác"><div ref={serviceActions} className={styles.actions}>
          {routes.support && <a className={styles.primaryAction} href={`${routes.support}?order=${encodeURIComponent(order.id)}&create=1`}><Headphones size={17} />Liên hệ hỗ trợ</a>}
          <a className={styles.secondaryAction} href={routes.orders}><ArrowLeft size={17} />Quay lại danh sách</a>
        </div></Card>
      </aside>
    </div>
    {progress}
    </>}</OrderShippingWorkspace>
  </div>;
}
