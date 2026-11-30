import { AlertCircle, ArrowLeft, Box, CalendarDays, Check, CheckCircle2, Clock3, Coins, Copy, CreditCard, FileText, Headphones, Layers3, Link2, Mail, Phone, ShoppingBag, Truck, UserRound, Zap } from "lucide-react";
import { EmptyState, StatusBadge } from "../../components/customer/PortalComponents.jsx";
import ProductThumbnail from "../../components/customer/ProductThumbnail.jsx";
import { checkoutPaymentLabels, formatDateTime, formatVnd } from "../../utils/customerFormatters.js";
import { ChinaPurchaseGallery } from "./ChinaPurchaseGallery.jsx";
import { OrderShipmentPanel } from "./RealCustomerLogisticsPages.jsx";
import styles from "./OrderPurchaseDetail.module.css";

const money = new Intl.NumberFormat("vi-VN", { maximumFractionDigits: 2 });
const cny = (value) => value == null || value === "" ? "Chưa xác định" : `${money.format(value)} CNY`;
const creationSources = { customer_portal: "Khách hàng tự gửi", admin_portal: "Nhân viên tạo hộ", legacy: "Đơn cũ / chưa phân loại" };
const depositStatuses = {
  paid: "Đã thanh toán cọc", partial_paid: "Đã thanh toán một phần cọc",
  waiting_payment: "Chờ thanh toán cọc", unpaid: "Chưa thanh toán cọc", draft: "Chưa phát hành phiếu cọc",
};
const historyLabels = {
  created: "Đã gửi yêu cầu", order_updated: "Đơn hàng được cập nhật",
  purchase_checkout_updated: "Đã xác nhận lại giao nhận hoặc thanh toán",
  request_pickup_warehouse_confirmation: "Kho yêu cầu xác nhận lại địa điểm nhận",
  tracking: "Cập nhật vận chuyển", cn_warehouse_received: "Đã tới kho Trung Quốc", invoice: "Đã phát hành thanh toán",
};

function Card({ icon: Icon, title, children, id }) {
  return <section className={styles.card} aria-label={title}>
    <header className={styles.cardHeader}><Icon size={19} aria-hidden="true" /><h2 id={id}>{title}</h2></header>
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
        ...(Number(order.payment?.paid_amount_vnd) > 0 ? [["Tiền cọc đã trả", formatVnd(order.payment.paid_amount_vnd)]] : []),
      ]} />
      {hasPendingFee && <p className={styles.notice}><AlertCircle size={15} />Tổng chi phí mua chưa hoàn chỉnh vì còn phí ship nội địa TQ chưa xác định.</p>}
      {!hasPendingFee && !!purchases.length && !hasCompletePurchases && <p className={styles.notice}><AlertCircle size={15} />Đơn mua đã ghi nhận chưa đủ số lượng để hiển thị tổng chi phí cả đơn.</p>}
      {!purchases.length && order.creation_source === "customer_portal" && <p className={styles.notice}><AlertCircle size={15} />Giá và quy đổi chỉ mang tính tham khảo cho đến khi nhân viên xác nhận.</p>}
    </div>
  </Card>;
}

function ProductTable({ items, status, reference, productSource }) {
  const priceLabel = reference ? "Đơn giá tham khảo" : "Đơn giá";
  return <Card icon={Box} title={`Sản phẩm (${items.length})`} id="order-purchase-products">
    {items.length ? <div className={styles.tableFrame}>
      <table className={styles.products} aria-labelledby="order-purchase-products">
        <thead><tr><th scope="col">Sản phẩm</th><th scope="col">Phân loại / SKU</th><th scope="col">SL</th><th scope="col">{priceLabel} (CNY)</th><th scope="col">Thành tiền (CNY)</th><th scope="col">Trạng thái đơn</th></tr></thead>
        <tbody>{items.map((item) => {
          const attributes = Object.entries(item.selected_attributes || {});
          const variant = item.variant_label || [item.color, item.size].filter(Boolean).join(" / ");
          const name = item.product_name || "Chưa có tên sản phẩm";
          const priceSubtotal = item.reference_subtotal_cny ?? (Number(item.subtotal_cny) > 0 ? item.subtotal_cny : null);
          return <tr key={item.id}>
            <td><div className={styles.product}>
              <ProductThumbnail src={item.product_image} alt={name} size="medium" />
              <div><strong title={name}>{name}</strong>
                <div className={styles.productLinks}>
                  <span>{productSource(item) || "Nguồn chưa xác định"}</span>
                  {/^https?:\/\//i.test(item.product_link || "") && <a href={item.product_link} target="_blank" rel="noreferrer"><Link2 size={14} />Mở link</a>}
                </div>
                {item.note && <small className={styles.productNote}>Ghi chú: {item.note}</small>}
              </div>
            </div></td>
            <td><span className={styles.mobileLabel}>Phân loại / SKU</span>
              <div className={styles.variant}>
                {variant && <strong>{variant}</strong>}
                {attributes.map(([name, value]) => <small key={name}>{name}: {value}</small>)}
                {item.source_sku_id && <small>SKU: {item.source_sku_id}</small>}
                {!variant && !attributes.length && !item.source_sku_id && "—"}
              </div>
            </td>
            <td><span className={styles.mobileLabel}>Số lượng</span>{item.quantity}</td>
            <td><span className={styles.mobileLabel}>{priceLabel}</span>{cny(item.price_cny)}</td>
            <td><span className={styles.mobileLabel}>Thành tiền</span>{cny(priceSubtotal)}</td>
            <td><span className={styles.mobileLabel}>Trạng thái đơn</span><StatusBadge status={status} /></td>
          </tr>;
        })}</tbody>
      </table>
    </div> : <EmptyState title="Đơn hàng chưa có sản phẩm" />}
  </Card>;
}

function CheckoutDetails({ checkout, onEdit }) {
  if (!checkout) return null;
  const pickup = checkout.delivery_method
    ? checkout.delivery_method === "pickup_at_warehouse"
    : Boolean(checkout.warehouse);
  const address = pickup ? checkout.warehouse?.address : checkout.address?.full_address;
  return <Card icon={Truck} title="Giao nhận và thanh toán">
    <div className={styles.checkout}>
      <div><h3>Thông tin giao nhận</h3><Rows entries={[
        ["Hình thức nhận", pickup ? "Nhận tại kho Việt Nam" : "Giao tận nơi"],
        pickup ? ["Kho nhận", checkout.warehouse?.name || "Chưa xác định"] : ["Người nhận", checkout.address?.receiver_name || "Chưa xác định"],
        ["Địa chỉ", address || "Chưa xác định"],
      ]} /></div>
      <div><h3>Thông tin thanh toán</h3><Rows entries={[
        ["Phương thức", checkoutPaymentLabels[checkout.collection_method] || "Chưa xác định"],
        ["Trạng thái lựa chọn", checkout.eligibility === "verify_at_voucher" ? "Đã đăng ký COD, chờ xác định số tiền và điều kiện khi lập phiếu" : "Đã xác nhận"],
        ["Phiên bản", `${checkout.version} · ${formatDateTime(checkout.confirmed_at)}`],
      ]} /></div>
      {checkout.editable && <button type="button" className={styles.secondaryAction} onClick={onEdit}>Đổi lựa chọn</button>}
    </div>
  </Card>;
}

function OrderTimeline({ history = [], status }) {
  const current = history.findLastIndex((event) => event.status === status);
  return <Card icon={Clock3} title="Tiến trình xử lý">
    {history.length ? <div className={styles.cardBody}>
      <p className={styles.muted}>Các mốc đã được hệ thống ghi nhận.</p>
      <ol className={styles.timeline}>{history.map((event, index) =>
        <li key={`${event.type}-${event.occurred_at}-${index}`} aria-current={index === current ? "step" : undefined}>
          <span className={styles.marker} aria-hidden="true">{index === current ? <Clock3 size={13} /> : <Check size={13} />}</span>
          <div><strong>{historyLabels[event.type] || event.type.replaceAll("_", " ")}</strong>
            <time dateTime={event.occurred_at}>{formatDateTime(event.occurred_at)}</time></div>
          {event.status && <StatusBadge status={event.status} />}
        </li>
      )}</ol>
    </div> : <EmptyState title="Chưa có lịch sử xử lý" description="Các mốc sẽ xuất hiện khi hệ thống ghi nhận thay đổi." />}
  </Card>;
}

function OrderRequest({ order }) {
  const contact = order.customer_contact;
  const submitter = order.submitted_by;
  return <Card icon={FileText} title="Thông tin yêu cầu">
    <div className={styles.cardBody}>
      <h3>Ghi chú chung</h3><p className={styles.note}>{order.note || "Không có ghi chú."}</p>
      <h3>Thông tin liên hệ</h3>
      {contact || submitter ? <Rows entries={[
        ["Người liên hệ", contact?.name || "Chưa cung cấp", UserRound],
        ["Số điện thoại", contact?.phone || submitter?.phone || "Chưa cung cấp", Phone],
        ["Email", contact?.email || submitter?.email || "Chưa cung cấp", Mail],
      ]} /> : <p className={styles.muted}>Chưa có thông tin liên hệ trong dữ liệu đơn.</p>}
      <Rows entries={[["Nguồn tạo đơn", <span className={styles.source}>{creationSources[order.creation_source] || "Chưa có thông tin"}</span>, ShoppingBag]]} />
    </div>
  </Card>;
}

export function OrderPurchaseDetail({ order, routes, copyOrderCode, copyState, productSource, onEditCheckout }) {
  const items = order.items ?? [];
  const productCount = order.item_count ?? items.length;
  const quantity = order.quantity ?? items.reduce((sum, item) => sum + Number(item.quantity || 0), 0);
  const reference = order.creation_source === "customer_portal";
  const paymentLabel = order.payment?.status
    ? depositStatuses[order.payment.status] || `Cọc: ${order.payment.status.replaceAll("_", " ")}`
    : "Chưa có yêu cầu thanh toán";
  const payment = <span className={order.payment?.status === "paid" ? styles.paid : undefined}>{paymentLabel}</span>;
  const stats = [
    ["Trạng thái đơn", <StatusBadge status={order.status} />, CheckCircle2, styles.green],
    ["Ngày tạo", formatDateTime(order.created_at), CalendarDays, styles.violet],
    ["Tổng sản phẩm", `${productCount} sản phẩm`, Box, styles.blue],
    [reference ? "Tiền hàng tham khảo" : "Tổng tiền hàng", cny(order.product_total_cny), Coins, styles.amber],
    ["Thanh toán", payment, CreditCard, styles.blue],
    ["Nhân viên phụ trách", order.account_manager?.name || "Chưa tiếp nhận", UserRound, styles.violet],
  ];

  return <div className={styles.page}>
    <header className={styles.hero}>
      <div className={styles.heroTitle}><span><ShoppingBag size={26} aria-hidden="true" /></span><div>
        <h1>Chi tiết đơn mua hộ</h1><p>Theo dõi thông tin mua hàng, vận chuyển và thanh toán.</p>
      </div></div>
      <div className={styles.code}>
        <div><span>Mã đơn </span><strong>{order.order_code}</strong><button type="button" onClick={copyOrderCode} aria-label="Sao chép mã đơn"><Copy size={16} /></button></div>
        {copyState && <small role="status">{copyState}</small>}
      </div>
    </header>
    <section className={styles.stats} aria-label="Tổng quan nhanh">
      {stats.map(([label, value, Icon, tone]) => <div className={`${styles.stat} ${tone}`} key={label}>
        <span className={styles.statIcon}><Icon size={20} aria-hidden="true" /></span>
        <div><small>{label}</small><strong>{value}</strong></div>
      </div>)}
    </section>
    <div className={styles.columns}>
      <div className={styles.stack}>
        <ChinaPurchaseGallery orderId={order.id} purchases={order.purchases} />
        <ProductTable items={items} status={order.status} reference={reference} productSource={productSource} />
        <div className={styles.shipments}><OrderShipmentPanel orderId={order.id} routes={routes} /></div>
        <CheckoutDetails checkout={order.checkout} onEdit={onEditCheckout} />
        <OrderTimeline history={order.history ?? []} status={order.status} />
      </div>
      <aside className={styles.stack}>
        <OrderOverview order={order} productCount={productCount} quantity={quantity} payment={payment} />
        <OrderRequest order={order} />
        <Card icon={Zap} title="Thao tác"><div className={styles.actions}>
          {routes.support && <a className={styles.primaryAction} href={routes.support}><Headphones size={17} />Liên hệ hỗ trợ</a>}
          <a className={styles.secondaryAction} href={routes.orders}><ArrowLeft size={17} />Quay lại danh sách</a>
        </div></Card>
      </aside>
    </div>
  </div>;
}
