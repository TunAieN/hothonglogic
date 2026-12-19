import { useCallback, useEffect, useState } from 'react';
import { AlertCircle, ArrowRight, Box, Check, Clock3, CreditCard, History, MapPin, Package, Route, Truck } from 'lucide-react';
import { getCustomerOrderShipments } from '../../api/customerPortal.js';
import { Modal, StatusBadge } from '../../components/customer/PortalComponents.jsx';
import { checkoutPaymentLabels, formatDateTime } from '../../utils/customerFormatters.js';
import { ghnStatusLabel, historyLabels, orderMilestones, serviceEta, sortedOrderHistory } from './orderShippingPresentation.js';
import styles from './OrderShippingWorkspace.module.css';

const fullDate = (value) => {
  const date = new Date(value);
  return value && !Number.isNaN(date.getTime()) ? new Intl.DateTimeFormat('vi-VN', { dateStyle: 'full', timeStyle: 'medium' }).format(date) : 'Chưa có thời gian';
};
function Panel({ title, icon: Icon, children, action, className = '' }) {
  return <section className={`${styles.card} ${className}`} aria-label={title}>
    <header className={styles.header}><Icon size={19} aria-hidden="true" /><h2>{title}</h2>{action}</header>{children}
  </section>;
}

function ServiceSummary({ shipping, busy, error, onAccept }) {
  const eta = serviceEta(shipping?.service);
  const status = { requested: 'Đã chọn', confirmed: 'Đã chọn', change_requested: 'Chờ bạn xác nhận thay đổi', cancelled: 'Đã hủy' }[shipping?.status] || 'Chưa có lựa chọn';
  return <section className={styles.service} aria-label="Dịch vụ Trung–Việt">
    <div className={styles.serviceName}><span className={styles.icon}><Truck size={21} aria-hidden="true" /></span><div><h2>Dịch vụ Trung–Việt</h2><strong>{shipping?.service?.name || 'Chưa có thông tin dịch vụ'}</strong></div></div>
    <div className={styles.serviceRoute}><span><Route size={15} aria-hidden="true" />{shipping?.route_name || 'Chưa có thông tin tuyến'}</span>{eta && <small title="Tính từ khi xuất lô Trung Quốc đến khi về kho Việt Nam">{eta} · Từ xuất lô TQ đến kho VN</small>}</div>
    <span className={shipping && ['requested', 'confirmed'].includes(shipping.status) ? styles.selected : styles.neutral}>{status}</span>
    {shipping?.reason && <details className={styles.serviceDetail}><summary>Chi tiết dịch vụ</summary><p>{shipping.reason}</p></details>}
    {shipping?.status === 'change_requested' && <div className={styles.proposal}>{shipping.proposal ? <><span>Phương án đề xuất: {shipping.proposal.name} · {shipping.proposal.route_name}</span><button className={styles.button} type="button" disabled={busy} onClick={onAccept}>Đồng ý phương án thay thế</button></> : <p>Phương án thay thế hiện chưa khả dụng. Vui lòng liên hệ hỗ trợ.</p>}</div>}
    {error && <p className={styles.error} role="alert">{error}</p>}
  </section>;
}

function ShipmentRows({ groups, routes }) {
  return <div className={styles.shipmentList}>{groups.map((entry) => {
    const packages = entry.packages || [];
    const code = entry.tracking?.number || packages[0]?.display_code || 'Chưa có mã';
    const query = entry.tracking?.number || packages[0]?.id;
    const statuses = [...new Set(packages.map((row) => row.status?.label).filter(Boolean))];
    return <article key={entry.key} className={styles.shipmentRow}>
      <span className={styles.packageIcon}><Package size={18} aria-hidden="true" /></span>
      <div className={styles.shipmentInfo}><strong>{code}</strong><small>{entry.tracking?.carrier || 'Chưa cập nhật hãng'}{packages.length ? ` · ${packages.length} kiện` : ''}</small>{statuses.length > 0 && <small className={styles.shipmentStatus}>{statuses.join(' · ')}</small>}</div>
      {query != null && routes.tracking && <a className={styles.journey} href={`${routes.tracking}?code=${encodeURIComponent(query)}`}>Xem hành trình<ArrowRight size={14} aria-hidden="true" /></a>}
    </article>;
  })}</div>;
}

function Shipments({ result, error, routes, onRetry }) {
  const [expanded, setExpanded] = useState(false);
  const [search, setSearch] = useState('');
  const closeExpanded = useCallback(() => setExpanded(false), []);
  const groups = result?.results || [];
  const visible = groups.filter((row) => `${row.tracking?.number || ''} ${(row.packages || []).map((p) => p.display_code).join(' ')}`.toLowerCase().includes(search.toLowerCase()));
  const labels = result?.staging_labels || [];
  const attempts = result?.dispatch_history || [];
  const dispatchStatuses = {
    export_task_created: 'Chờ bàn giao', export_preparing: 'Chờ bàn giao', handed_over: 'Đã bàn giao',
    in_delivery: 'Đang giao', delivered: 'Đã giao', delivery_failed: 'Giao thất bại',
    returning: 'Đang hoàn hàng', returned: 'Chờ kho xác nhận hàng hoàn',
    cancelled: 'Đã hủy trước xuất kho', return_received: 'Kho đã nhận hàng hoàn',
    export_cancelled: 'Đã hủy, chờ đối chiếu',
  };
  return <Panel icon={Box} title="Vận đơn & kiện hàng" action={groups.length > 0 && <span className={styles.count}>{groups.length} vận đơn / nhóm kiện</span>}>
    {error ? <div className={styles.body}><p className={styles.error} role="alert">{error}</p><button className={styles.button} type="button" onClick={onRetry}>Thử lại</button></div>
      : !result ? <p className={styles.empty} role="status">Đang tải vận đơn…</p>
      : groups.length ? <ShipmentRows groups={groups.slice(0, 3)} routes={routes} /> : <div className={styles.emptyShipment}><p>Chưa có mã vận đơn nội địa.</p><Package size={66} strokeWidth={1.2} aria-hidden="true" /></div>}
    {(groups.length > 3 || labels.length > 0 || attempts.length > 0) && <div className={styles.footer}><button className={styles.button} type="button" onClick={() => setExpanded(true)}>{groups.length > 3 ? `Xem tất cả (${groups.length})` : 'Chi tiết giao hàng'}</button></div>}
    {expanded && <Modal open title="Tất cả vận đơn & kiện hàng" icon={Package} onClose={closeExpanded} className={styles.modal}>
      <div className={styles.modalBody}>{groups.length > 5 && <label className={styles.search}>Tìm mã vận đơn<input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Nhập mã vận đơn" /></label>}
        <ShipmentRows groups={visible} routes={routes} />{!visible.length && <p className={styles.empty}>Không có vận đơn phù hợp.</p>}
        {labels.map((label) => <details className={styles.staging} key={label.order_code}><summary>{label.order_code} · GHN</summary><p>GHN báo {ghnStatusLabel(label.carrier_status) || 'chưa cập nhật'}. Trạng thái bàn giao được theo dõi riêng.</p>{label.expected_delivery_at && <p>Dự kiến giao {formatDateTime(label.expected_delivery_at)}</p>}<ul>{(label.timeline || []).map((event, index) => <li key={index}>{ghnStatusLabel(event.status)}{event.time && ` · ${fullDate(event.time)}`}</li>)}</ul></details>)}
        {attempts.length > 0 && <details open className={styles.staging}><summary>Lịch sử xuất và giao hàng</summary><ul>
          {attempts.map((attempt) => <li key={`${attempt.export_code}-${attempt.package_id}`}>
            {[attempt.tracking_number || `Kiện #${attempt.package_id}`, attempt.task_code || attempt.export_code,
              dispatchStatuses[attempt.status] || 'Đang cập nhật'].join(' · ')}
            {(attempt.released_at || attempt.reserved_at) && <small> · {formatDateTime(attempt.released_at || attempt.reserved_at)}</small>}
            {attempt.carrier_order_code && <div>Vận đơn GHN {attempt.carrier_order_code}</div>}
            {attempt.delivery_address
              ? <div>{[attempt.delivery_address.receiver_name, attempt.delivery_address.receiver_phone,
                attempt.delivery_address.full_address || [attempt.delivery_address.address_line, attempt.delivery_address.ward_name,
                  attempt.delivery_address.district_name, attempt.delivery_address.province_name].filter(Boolean).join(', ')].filter(Boolean).join(' · ')}</div>
              : attempt.delivery_method === 'door_delivery' && <small>Chưa lưu địa chỉ giao hàng cho lượt này.</small>}
            {attempt.events?.length > 0 && <ul>{attempt.events.map((event, index) => <li key={index}>
              {event.status === 'in_delivery' ? 'Giao lại' : dispatchStatuses[event.status]} · {formatDateTime(event.occurred_at)}
            </li>)}</ul>}
          </li>)}
        </ul></details>}
      </div>
    </Modal>}
  </Panel>;
}

function DeliveryPayment({ checkout, onEdit }) {
  const [detail, setDetail] = useState(false);
  const closeDetail = useCallback(() => setDetail(false), []);
  const pickup = checkout?.delivery_method ? checkout.delivery_method === 'pickup_at_warehouse' : Boolean(checkout?.warehouse);
  const address = pickup ? checkout?.warehouse?.address : checkout?.address?.full_address;
  const receiver = checkout?.address?.receiver_name;
  const cod = checkout?.collection_method === 'cod';
  const pendingCod = cod && checkout?.eligibility === 'verify_at_voucher';
  return <Panel icon={CreditCard} title="Giao nhận & thanh toán">
    {checkout ? <div className={styles.body}>
      <div className={styles.deliveryGroup}><MapPin size={17} aria-hidden="true" /><div><h3>{pickup ? 'Nhận tại kho Việt Nam' : 'Giao tận nơi'}</h3>
        {pickup ? <p>{checkout.warehouse?.name || 'Chưa có thông tin kho'}</p> : <p>Người nhận: <strong>{receiver || 'Chưa xác định'}</strong></p>}
        <p className={styles.address} title={address || undefined}>{address || 'Chưa có địa chỉ nhận'}</p>
      </div></div>
      <div className={styles.paymentGroup}><CreditCard size={17} aria-hidden="true" /><div><h3>{cod ? 'COD — Đã đăng ký' : checkoutPaymentLabels[checkout.collection_method] || 'Chưa xác định phương thức'}</h3>
        <p>{pendingCod ? 'Chờ xác định số tiền khi lập phiếu' : cod ? 'Điều kiện thu hộ đã được xác nhận' : 'Đã xác nhận lựa chọn'}</p>
      </div></div>
      <div className={styles.actions}><button className={styles.button} type="button" onClick={() => setDetail(true)}>Chi tiết giao nhận</button>{checkout.editable && <button className={styles.button} type="button" onClick={onEdit}>Đổi lựa chọn</button>}</div>
    </div> : <p className={styles.empty}>Chưa có thông tin giao nhận và thanh toán.</p>}
    {detail && <Modal open title="Chi tiết giao nhận và thanh toán" icon={MapPin} onClose={closeDetail} className={styles.modal}><dl className={styles.detailRows}>
      <div><dt>Hình thức nhận</dt><dd>{pickup ? 'Nhận tại kho Việt Nam' : 'Giao tận nơi'}</dd></div>
      {pickup && <div><dt>Kho nhận</dt><dd>{checkout.warehouse?.name || 'Chưa xác định'}</dd></div>}
      {receiver && <div><dt>Người nhận</dt><dd>{receiver}</dd></div>}
      {checkout.address?.receiver_phone && <div><dt>Số điện thoại</dt><dd>{checkout.address.receiver_phone}</dd></div>}
      <div><dt>Địa chỉ</dt><dd>{address || 'Chưa xác định'}</dd></div>
      <div><dt>Phương thức</dt><dd>{checkoutPaymentLabels[checkout.collection_method] || 'Chưa xác định'}</dd></div>
      <div><dt>Trạng thái lựa chọn</dt><dd>{pendingCod ? 'Đã đăng ký COD, chờ xác định số tiền và điều kiện khi lập phiếu' : 'Đã xác nhận lựa chọn'}</dd></div>
      <div><dt>Phiên bản</dt><dd>{checkout.version} · {formatDateTime(checkout.confirmed_at)}</dd></div>
    </dl></Modal>}
  </Panel>;
}

function ProgressSummary({ order, groups }) {
  const [historyOpen, setHistoryOpen] = useState(false);
  const closeHistory = useCallback(() => setHistoryOpen(false), []);
  const steps = orderMilestones(order, groups);
  const events = sortedOrderHistory(order.history);
  return <Panel title="Tiến trình xử lý" icon={Clock3} className={styles.progress} action={<button className={styles.historyButton} type="button" onClick={() => setHistoryOpen(true)}><History size={15} aria-hidden="true" />Xem toàn bộ lịch sử</button>}>
    <ol className={styles.stepper}>{steps.map((step, index) => <li key={step.label} className={styles[step.state]} aria-current={step.state === 'current' || step.state === 'issue' ? 'step' : undefined}>
      <span className={styles.stepIcon}>{step.state === 'done' ? <Check size={17} aria-label="Hoàn thành" /> : step.state === 'issue' ? <AlertCircle size={17} aria-label="Có vấn đề" /> : <span aria-hidden="true">{index + 1}</span>}</span><span>{step.label}</span>
    </li>)}</ol>
    {['complaint', 'cancelled'].includes(order.status) && <p className={styles.issueStatus}><StatusBadge status={order.status} /></p>}
    {historyOpen && <Modal open title="Toàn bộ lịch sử đơn hàng" icon={History} onClose={closeHistory} className={styles.modal}>
      <div className={styles.modalBody}>{events.length ? <ol className={styles.history}>{events.map((event, index) => <li key={`${event.type}-${event.occurred_at}-${index}`}>
        <span className={styles.historyDot} /><div><strong>{historyLabels[event.type] || event.label || event.type?.replaceAll('_', ' ') || 'Sự kiện'}</strong><time dateTime={event.occurred_at}>{fullDate(event.occurred_at)}</time>
          <small>Loại: {event.type}</small>{(event.object_label || event.tracking_number) && <p>{[event.object_label, event.tracking_number].filter(Boolean).join(' · ')}</p>}
          {event.description && <p>{event.description}</p>}{event.status && <StatusBadge status={event.status} />}
        </div></li>)}</ol> : <p className={styles.empty}>Chưa có lịch sử xử lý.</p>}</div>
    </Modal>}
  </Panel>;
}

export function OrderShippingWorkspace({ order, routes, onEditCheckout, onAcceptService, serviceBusy, serviceError, children }) {
  const [result, setResult] = useState(null);
  const [error, setError] = useState('');
  const [retry, setRetry] = useState(0);
  useEffect(() => {
    let active = true;
    getCustomerOrderShipments(order.id).then((data) => { if (active) { setResult(data); setError(''); } })
      .catch((reason) => { if (active) setError(reason?.message || 'Không thể tải vận đơn.'); });
    return () => { active = false; };
  }, [order.id, retry]);
  if (children) return children({
    shipping: <Panel icon={Truck} title="Vận chuyển & giao nhận" className={styles.shippingCard}>
      <div className={styles.shippingBody}>
        <ServiceSummary shipping={order.cross_border_shipping} onAccept={onAcceptService} busy={serviceBusy} error={serviceError} />
        <div className={styles.deliveryColumns}><DeliveryPayment checkout={order.checkout} onEdit={onEditCheckout} /><Shipments result={result} error={error} routes={routes} onRetry={() => setRetry((n) => n + 1)} /></div>
      </div>
    </Panel>,
    progress: <ProgressSummary order={order} groups={result?.results || []} />,
  });
  return <section className={styles.workspace} aria-label="Vận chuyển và giao nhận" data-order-shipping-workspace>
    <ServiceSummary shipping={order.cross_border_shipping} onAccept={onAcceptService} busy={serviceBusy} error={serviceError} />
    <div className={styles.twoColumns}><Shipments result={result} error={error} routes={routes} onRetry={() => setRetry((n) => n + 1)} /><DeliveryPayment checkout={order.checkout} onEdit={onEditCheckout} /></div>
    <ProgressSummary order={order} groups={result?.results || []} />
  </section>;
}
