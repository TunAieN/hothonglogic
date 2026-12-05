import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Box, Check, Copy, CreditCard, ExternalLink, History, Info, Package, ShoppingCart, Truck, X } from 'lucide-react';
import { getCustomerOrder, getCustomerOrderShipments } from '../../api/customerPortal.js';
import { LoadingState, StatusBadge } from '../../components/customer/PortalComponents.jsx';
import { checkoutPaymentLabels, formatDateTime, formatVnd } from '../../utils/customerFormatters.js';
import { historyLabels, orderMilestones, sortedOrderHistory } from './orderShippingPresentation.js';
import { cny, orderCny, orderDisplayCounts, orderPlatform, orderPlatforms, orderVnd, platformLabels } from './orderMultiplatformPresentation.js';
import OrderQuickViewProducts, { SourceBadge } from './OrderQuickViewProducts.jsx';
import s from './OrderQuickView.module.css';

const errorText = (error) => error?.message || 'Không thể tải đơn hàng. Vui lòng thử lại.';

function ShippingPreview({ order, routes }) {
  const [result, setResult] = useState(null);
  const [error, setError] = useState('');
  const [retry, setRetry] = useState(0);
  useEffect(() => {
    let active = true;
    getCustomerOrderShipments(order.id).then((value) => { if (active) { setResult(value); setError(''); } }).catch((reason) => { if (active) setError(errorText(reason)); });
    return () => { active = false; };
  }, [order.id, retry]);
  const checkout = order.checkout;
  return <div className={s.groups}><section className={s.card}><h3>Vận đơn & kiện hàng</h3>{error ? <><p role="alert">{error}</p><button className={s.outline} onClick={() => setRetry((v) => v + 1)}>Thử tải vận đơn</button></> : !result ? <LoadingState /> : result.results?.length ? result.results.map((group) => <div className={s.shipment} key={group.key}><Package size={20} /><div><strong>{group.tracking?.number || 'Chưa có mã vận đơn'}</strong><p>{group.tracking?.carrier || ''}</p>{(group.packages || []).map((p) => <p key={p.id}>{p.display_code || `Kiện ${p.id}`} · {p.status?.label || 'Chưa có trạng thái'}{p.warehouse?.name && ` · ${p.warehouse.name}`}</p>)}</div>{group.tracking?.number && routes.tracking && <a href={`${routes.tracking}?code=${encodeURIComponent(group.tracking.number)}`}>Xem hành trình</a>}</div>) : <p className={s.muted}>Chưa có dữ liệu vận đơn và kiện hàng.</p>}</section>
    <section className={s.card}><h3>Giao nhận</h3><dl className={s.facts}><div><dt>Dịch vụ Trung–Việt</dt><dd>{order.cross_border_shipping?.service?.name || 'Chưa có dữ liệu'}</dd></div><div><dt>Tuyến</dt><dd>{order.cross_border_shipping?.route_name || 'Chưa có dữ liệu'}</dd></div><div><dt>Kho Việt Nam</dt><dd>{checkout?.warehouse?.name || 'Chưa ghi nhận kho nhận'}</dd></div><div><dt>Phương thức nhận</dt><dd>{checkout?.delivery_method === 'pickup_at_warehouse' ? 'Nhận tại kho' : checkout?.delivery_method === 'delivery' ? 'Giao tận nơi' : checkout?.delivery_method || 'Chưa có dữ liệu'}</dd></div><div><dt>Địa chỉ nhận</dt><dd>{checkout?.address?.full_address || checkout?.warehouse?.address || order.shipping_address?.full_address || 'Chưa có dữ liệu'}</dd></div></dl></section>
  </div>;
}



function PaymentPreview({ order }) {
  const payment = order.payment;
  const states = { paid: 'Đã thanh toán cọc', partial_paid: 'Đã trả một phần cọc', unpaid: 'Chưa thanh toán cọc', waiting_payment: 'Chờ thanh toán cọc', draft: 'Phiếu cọc nháp' };
  const purchases = (order.purchases || []).filter((row) => row.status === 'confirmed');
  return <div className={s.groups}>
    <section className={s.card}><h3>Tiền hàng & quy đổi ghi nhận</h3><dl className={s.facts}><div><dt>Tiền hàng CNY</dt><dd>{orderCny(order)}</dd></div><div><dt>Tiền hàng VND</dt><dd>{orderVnd(order)}</dd></div><div><dt>Tỷ giá trên đơn (VND/CNY)</dt><dd>{Number(order.exchange_rate) > 0 ? new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 4 }).format(order.exchange_rate) : 'Chưa chốt'}</dd></div></dl><p className={s.notice}><Info size={14} />Giá và tỷ giá theo dữ liệu đơn đã lưu. Không tính lại theo bảng giá hiện tại.</p></section>
    <section className={s.card}><h3>Thanh toán ghi nhận</h3>{payment ? <dl className={s.facts}><div><dt>Trạng thái cọc</dt><dd>{states[payment.status] || payment.status}</dd></div><div><dt>Yêu cầu cọc</dt><dd>{payment.requested_amount_vnd == null ? 'Chưa có dữ liệu' : formatVnd(payment.requested_amount_vnd)}</dd></div><div><dt>Đã thanh toán cọc</dt><dd>{payment.paid_amount_vnd == null ? 'Chưa có dữ liệu' : formatVnd(payment.paid_amount_vnd)}</dd></div>{payment.paid_at && <div><dt>Thời điểm thanh toán</dt><dd>{formatDateTime(payment.paid_at)}</dd></div>}</dl> : <p className={s.muted}>Chưa có yêu cầu thanh toán.</p>}{order.checkout?.collection_method && <p>Phương thức: {checkoutPaymentLabels[order.checkout.collection_method] || order.checkout.collection_method}</p>}
      {order.invoice_count != null && <p>Chứng từ đã ghi nhận: {order.invoice_count}. Xem trang đầy đủ để theo dõi trạng thái chứng từ và công nợ.</p>}
    </section>
    <section className={s.card}><h3>Chi phí mua hàng đã ghi nhận</h3>{purchases.length ? purchases.map((purchase) => <div className={s.purchase} key={purchase.id}><h4><ShoppingCart size={15} />{purchase.external_order_code || `Đơn mua #${purchase.id}`}</h4><dl className={s.facts}><div><dt>Tiền hàng</dt><dd>{cny(purchase.goods_cny)}</dd></div><div><dt>Ship nội địa TQ sau hoàn phí</dt><dd>{purchase.net_shipping_cny == null ? 'Chờ xác nhận' : cny(purchase.net_shipping_cny)}</dd></div><div><dt>Tổng chi phí mua</dt><dd>{cny(purchase.purchase_total_cny)}</dd></div><div><dt>Chi phí mua VND</dt><dd>{purchase.purchase_total_vnd == null ? 'Chưa xác định' : formatVnd(purchase.purchase_total_vnd)}</dd></div></dl>{purchase.purchased_at && <small>{formatDateTime(purchase.purchased_at)}</small>}</div>) : <p className={s.muted}>Chưa có chi phí mua hàng được xác nhận trong dữ liệu đơn.</p>}</section>
  </div>;
}
function HistoryPreview({ order }) {
  const history = sortedOrderHistory(order.history || []);
  return <section className={s.card}><h3>Lịch sử xử lý</h3>{history.length ? <ol className={s.history}>{history.map((event, index) => <li key={index}><span /><div><strong>{historyLabels[event.type] || 'Cập nhật đơn hàng'}</strong>{event.status && <StatusBadge status={event.status} />}<small>{formatDateTime(event.occurred_at)}</small>{(event.object_label || event.tracking_number) && <p>{[event.object_label, event.tracking_number].filter(Boolean).join(" · ")}</p>}{event.description && <p>{event.description}</p>}</div></li>)}</ol> : <p className={s.muted}>Chưa có lịch sử xử lý.</p>}</section>;
}
function OrderOverview({ order }) {
  const counts = orderDisplayCounts(order);
  const phases = orderMilestones(order);
  const platforms = orderPlatforms(order).map((p) => p === '1688' ? '1688' : platformLabels[p]).join(', ');
  return <aside className={s.overview}>
    <section className={s.overviewCard}><h3>Tổng quan đơn hàng</h3>
      <dl className={`${s.facts} ${s.overviewFacts}`}><div><dt>Nguồn hàng</dt><dd>{orderPlatform(order) === 'mixed' && <b>Đa sàn · </b>}{platforms || 'Chưa rõ nguồn'}</dd></div><div><dt>Số sản phẩm</dt><dd>{counts.products}</dd></div><div><dt>Dòng phân loại / SKU</dt><dd>{counts.rows}</dd></div><div><dt>Tổng số lượng</dt><dd>{counts.quantity}</dd></div></dl>
      <div className={s.total}><span>{order.creation_source === 'customer_portal' ? 'Tổng tiền hàng tham khảo' : 'Tổng tiền hàng ghi nhận'} <Info size={13} title="Số tiền backend ghi nhận cho đơn, không cộng lại theo cách nhóm hiển thị." /></span><strong>{orderCny(order)}</strong><small>Tổng VND: {orderVnd(order)}</small></div>
      <details className={s.overviewMore}><summary>Tiến trình & thông tin shop</summary>
        <p>Shop / Nhà cung cấp: {counts.shopsComplete ? `${counts.shops} shop` : counts.shops ? `${counts.shops} đã xác định` : 'Chưa xác định'}</p>
        {(order.created_at || order.history?.length || order.status) && <ol className={s.progress} aria-label="Tiến trình ghi nhận">{phases.map((phase) => <li key={phase.label} data-state={phase.state}><span>{phase.state === 'done' ? <Check size={10} /> : null}</span><small>{phase.label}</small></li>)}</ol>}
      </details>
    </section>
  </aside>;
}

export default function OrderQuickView(props) {
  return <QuickViewSession key={props.id} {...props} />;
}
function QuickViewSession({ id, routes, onClose }) {
  const [order, setOrder] = useState(null);
  const [error, setError] = useState('');
  const [retry, setRetry] = useState(0);
  const [tab, setTab] = useState('products');
  const [copied, setCopied] = useState('');
  const dialog = useRef(null);
  const closeButton = useRef(null);
  const body = useRef(null);
  const tabs = [['products', 'Sản phẩm & phân loại', Box], ['shipping', 'Vận chuyển', Truck], ['payment', 'Thanh toán & chi phí', CreditCard], ['history', 'Lịch sử xử lý', History]];
  useEffect(() => {
    let active = true;
    getCustomerOrder(id).then(({ order: value }) => {
      if (active) { if (!value || String(value.id) !== String(id)) throw new Error('Dữ liệu trả về không khớp đơn đang xem.'); setOrder(value); setError(''); }
    }).catch((reason) => { if (active) { setOrder(null); setError(errorText(reason)); } });
    return () => { active = false; };
  }, [id, retry]);
  useEffect(() => {
    const focus = document.activeElement;
    const overflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden'; closeButton.current?.focus();
    return () => { document.body.style.overflow = overflow; focus?.focus?.(); };
  }, []);
  const switchTab = (key) => { setTab(key); if (body.current) body.current.scrollTop = 0; };
  const copyCode = async () => { try { await navigator.clipboard.writeText(order.order_code); setCopied('Đã sao chép mã đơn'); } catch { setCopied('Không thể sao chép mã đơn'); } };
  return createPortal(<div className={s.backdrop} onMouseDown={(e) => { if (e.target === e.currentTarget) onClose(); }}><section ref={dialog} className={s.modal} role="dialog" aria-modal="true" aria-labelledby="order-quickview-title" onKeyDown={(e) => {
    if (e.key === 'Escape') onClose();
    if (e.key === 'Tab') {
      const nodes = [...dialog.current.querySelectorAll('button:not(:disabled), a[href], summary, [tabindex="0"]')].filter((node) => node.tabIndex >= 0 && !node.closest('details:not([open]) > :not(summary)'));
      nodes.sort((a, b) => a === b ? 0 : a.compareDocumentPosition(b) & 4 ? -1 : 1);
      const first = nodes[0], last = nodes[nodes.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last?.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first?.focus(); }
    }
  }}>
    <header className={s.modalHeader}><div><h2 className={s.srOnly} id="order-quickview-title">Chi tiết đơn hàng mua hộ</h2><div className={s.code}><strong>{order?.order_code || 'Đang mở đơn hàng'}</strong>{order && <button onClick={copyCode} aria-label="Sao chép mã đơn"><Copy size={16} /></button>}</div>{copied && <small role="status">{copied}</small>}{order && <div className={s.headerBadges}><SourceBadge platform={orderPlatform(order)} /><StatusBadge status={order.status} />{order.created_at && <span className={s.timestamp}>Tạo: {formatDateTime(order.created_at)}</span>}{order.updated_at && <span className={s.timestamp}>Cập nhật: {formatDateTime(order.updated_at)}</span>}</div>}</div><button ref={closeButton} className={s.close} onClick={onClose} aria-label="Đóng chi tiết đơn hàng"><X size={21} /></button></header>
    {order && <div className={s.tabs} role="tablist" aria-label="Thông tin đơn hàng">{tabs.map(([key, label, Icon], index) => <button role="tab" key={key} id={`order-tab-${key}`} aria-selected={tab === key} aria-controls="order-quickview-panel" tabIndex={tab === key ? 0 : -1} onClick={() => switchTab(key)} onKeyDown={(e) => { if (['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) { e.preventDefault(); const next = e.key === 'Home' ? 0 : e.key === 'End' ? tabs.length - 1 : (index + (e.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length; switchTab(tabs[next][0]); document.getElementById(`order-tab-${tabs[next][0]}`)?.focus(); } }}><Icon size={18} />{label}</button>)}</div>}
    <div ref={body} className={s.modalBody}>{error ? <div className={s.error} role="alert"><p>{error}</p><button className={s.outline} onClick={() => { setError(''); setRetry((v) => v + 1); }}>Thử lại</button></div> : !order ? <LoadingState /> : <div className={`${s.detailGrid} ${tab !== 'products' ? s.fullWidth : ''}`}><div id="order-quickview-panel" role="tabpanel" aria-labelledby={`order-tab-${tab}`} tabIndex={0}>{tab === 'products' ? <OrderQuickViewProducts order={order} /> : tab === 'shipping' ? <ShippingPreview order={order} routes={routes} /> : tab === 'payment' ? <PaymentPreview order={order} /> : <HistoryPreview order={order} />}</div>{tab === 'products' && <OrderOverview order={order} />}</div>}</div>
    <footer className={s.modalFooter}><a href={`${routes.orderDetail}?id=${encodeURIComponent(id)}`}>Xem trang chi tiết đầy đủ <ExternalLink size={14} /></a><button className={s.outline} onClick={onClose}>Đóng</button></footer>
  </section></div>, document.body);
}
