import { useEffect, useState } from "react";
import { AlertCircle, ArrowRight, Boxes, Building2, CalendarDays, Check, ChevronLeft, ChevronRight, Clock3, Copy, Filter, MapPin, RefreshCw, Search, Ship, Truck, Warehouse, X } from "lucide-react";
import { getCustomerOrderShipments, getCustomerWarehousePackage, getCustomerWarehousePackages } from "../../api/customerPortal.js";
import ProductThumbnail from "../../components/customer/ProductThumbnail.jsx";
import { PageHeader } from "../../components/customer/PortalComponents.jsx";
import { formatDateTime } from "../../utils/customerFormatters.js";
import { ghnStatusLabel } from "./orderShippingPresentation.js";
import styles from "../../components/customer/CustomerLogistics.module.css";


const formatWeight = (value) => value == null ? "Chưa có cân nặng" : `${Number(value).toLocaleString("vi-VN", { maximumFractionDigits: 3 })} kg`;

function LogisticsBadge({ status }) {
  return <span className={`${styles.statusBadge} ${styles[`status_${status?.key || "recorded"}`]}`}>{status?.label || "Đã ghi nhận"}</span>;
}

function LoadingRows() { return <div className={styles.loadingRows} aria-label="Đang tải dữ liệu kiện hàng"><i /><i /><i /></div>; }
function ErrorState({ message, onRetry }) { return <div className={styles.stateBox} role="alert"><AlertCircle /><strong>Không thể tải dữ liệu</strong><p>{message}</p><button type="button" onClick={onRetry}><RefreshCw />Thử lại</button></div>; }

function StatCards({ statistics, loading, error }) {
  const cards = [
    ["Tổng kiện được ghi nhận", statistics?.total, Boxes, "primary"],
    ["Đã đến kho Trung Quốc", statistics?.cn_received, Warehouse, "blue"],
    ["Đang vận chuyển về Việt Nam", statistics?.in_transit, Ship, "violet"],
    ["Đã đến kho Việt Nam", statistics?.vn_received, Building2, "green"],
  ];
  return <section className={styles.stats} aria-label="Thống kê kiện hàng">{cards.map(([label, value, Icon, tone]) => <article className={`${styles.stat} ${styles[`stat_${tone}`]}`} key={label}><span><Icon /></span><div><small>{label}</small>{loading ? <i /> : <strong>{error ? "—" : value}</strong>}</div></article>)}</section>;
}

function PackageRow({ item, routes, onDetail }) {
  const tracking = item.tracking_number || "Chưa có mã vận đơn";
  return <tr><td><button className={styles.packageCode} type="button" onClick={() => onDetail(item.id)}>{item.display_code}</button></td><td><strong className={styles.trackingCode}>{tracking}</strong><small>{item.carrier || "Chưa rõ hãng vận chuyển"}</small></td><td>{item.order ? <a href={`${routes.orderDetail}?id=${item.order.id}`}>{item.order.code}</a> : "Chưa liên kết"}</td><td><span className={styles.warehouse}><MapPin />{item.warehouse.label}</span></td><td>{formatWeight(item.weight_kg)}</td><td><LogisticsBadge status={item.status} /></td><td>{item.latest_event_at ? formatDateTime(item.latest_event_at) : "Chưa có mốc vận chuyển"}</td><td><div className={styles.rowActions}><button type="button" onClick={() => onDetail(item.id)}>Chi tiết</button><a href={`${routes.tracking}?code=${encodeURIComponent(item.tracking_number || item.id)}`}>Hành trình <ArrowRight /></a></div></td></tr>;
}

function PackageCard({ item, routes, onDetail }) {
  return <article className={styles.mobilePackage}><header><button type="button" onClick={() => onDetail(item.id)}>{item.display_code}</button><LogisticsBadge status={item.status} /></header><strong>{item.tracking_number || "Chưa có mã vận đơn"}</strong><dl><div><dt>Đơn mua hộ</dt><dd>{item.order?.code || "Chưa liên kết"}</dd></div><div><dt>Kho hiện tại</dt><dd>{item.warehouse.label}</dd></div><div><dt>Trọng lượng</dt><dd>{formatWeight(item.weight_kg)}</dd></div><div><dt>Cập nhật</dt><dd>{item.latest_event_at ? formatDateTime(item.latest_event_at) : "Chưa có"}</dd></div></dl><div><button type="button" onClick={() => onDetail(item.id)}>Xem chi tiết</button><a href={`${routes.tracking}?code=${encodeURIComponent(item.tracking_number || item.id)}`}>Xem hành trình</a></div></article>;
}

function Timeline({ events = [] }) {
  if (!events.length) return <p className={styles.noTimeline}>Chưa có mốc vận chuyển thực tế ngoài thông tin đã ghi nhận.</p>;
  return <ol className={styles.timeline}>{events.map((event) => <li className={event.kind === "estimate" ? styles.estimate : ""} key={event.key}><span>{event.kind === "estimate" ? <Clock3 /> : <Check />}</span><div><strong>{event.label}</strong><small>{formatDateTime(event.occurred_at)}{event.location ? ` · ${event.location}` : ""}</small>{event.kind === "estimate" && <em>Dự kiến, chưa phải sự kiện đã hoàn thành</em>}</div></li>)}</ol>;
}

function PackageDetail({ packageId, onClose, routes }) {
  const [data, setData] = useState(null); const [error, setError] = useState(""); const [retry, setRetry] = useState(0); const [copied, setCopied] = useState(false);
  useEffect(() => { let active = true; Promise.resolve().then(() => { if (active) { setData(null); setError(""); } return getCustomerWarehousePackage(packageId); }).then((result) => { if (active) setData(result.package); }).catch((reason) => { if (active) setError(reason?.message || "Không thể tải chi tiết kiện."); }); return () => { active = false; }; }, [packageId, retry]);
  const copy = async () => { if (!data?.tracking_number) return; try { await navigator.clipboard.writeText(data.tracking_number); setCopied(true); } catch { setCopied(false); } };
  return <div className={styles.detailBackdrop} role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose(); }}><aside className={styles.detailPanel} role="dialog" aria-modal="true" aria-label="Chi tiết kiện hàng"><header><div><span>Chi tiết kiện hàng</span><h2>{data?.display_code || `ID kiện #${packageId}`}</h2></div><button type="button" onClick={onClose} aria-label="Đóng chi tiết"><X /></button></header>{error ? <ErrorState message={error} onRetry={() => setRetry((value) => value + 1)} /> : !data ? <LoadingRows /> : <div className={styles.detailBody}><div className={styles.detailTop}><div><small>Mã vận đơn</small><strong>{data.tracking_number || "Chưa có mã"}</strong>{data.tracking_number && <button type="button" onClick={copy}><Copy />{copied ? "Đã sao chép" : "Sao chép"}</button>}</div><LogisticsBadge status={data.status} /></div><dl className={styles.detailFacts}><div><dt>Đơn mua hộ</dt><dd>{data.order ? <a href={`${routes.orderDetail}?id=${data.order.id}`}>{data.order.code}</a> : "Chưa liên kết"}</dd></div><div><dt>Hãng vận chuyển</dt><dd>{data.carrier || "Chưa cập nhật"}</dd></div><div><dt>Kho hiện tại</dt><dd>{data.warehouse.label}</dd></div><div><dt>Trọng lượng</dt><dd>{formatWeight(data.weight_kg)}</dd></div>{data.batch && <><div><dt>Mã lô</dt><dd>{data.batch.code}</dd></div><div><dt>Tuyến</dt><dd>{data.batch.route_name || data.batch.destination || "Chưa cập nhật"}</dd></div></>}</dl>{data.products.length > 0 && <section><h3>Sản phẩm liên quan</h3><div className={styles.detailProducts}>{data.products.map((product) => <article key={product.id}><ProductThumbnail src={product.image} alt={product.name} size="small" /><div><strong>{product.name}</strong><small>Số lượng liên kết: {product.quantity}</small></div></article>)}</div></section>}<section><h3>Hành trình đã ghi nhận</h3><Timeline events={data.timeline} /></section>{data.domestic_delivery && <p className={styles.deliveryNote}><Truck /><span>Giao nội địa: <strong>{data.domestic_delivery.label}</strong>. Hệ thống chưa có timestamp chuyển trạng thái để tạo mốc timeline.</span></p>}</div>}</aside></div>;
}

export function RealConsignmentsPage({ routes }) {
  const [result, setResult] = useState(null); const [error, setError] = useState(""); const [loading, setLoading] = useState(true); const [page, setPage] = useState(1); const [retry, setRetry] = useState(0); const [detailId, setDetailId] = useState(null);
  const [draft, setDraft] = useState({ tracking_number: "", package_id: "", order_code: "", status: "", warehouse: "", recorded_from: "", recorded_to: "" });
  const [filters, setFilters] = useState(draft);
  useEffect(() => { let active = true; Promise.resolve().then(() => { if (active) { setLoading(true); setError(""); } return getCustomerWarehousePackages({ ...filters, page, per_page: 10 }); }).then((data) => { if (active) setResult(data); }).catch((reason) => { if (active) setError(reason?.message || "Không thể tải danh sách kiện."); }).finally(() => { if (active) setLoading(false); }); return () => { active = false; }; }, [filters, page, retry]);
  const submit = (event) => { event.preventDefault(); setPage(1); setResult(null); setFilters(draft); };
  const clear = () => { const empty = { tracking_number: "", package_id: "", order_code: "", status: "", warehouse: "", recorded_from: "", recorded_to: "" }; setDraft(empty); setFilters(empty); setPage(1); };
  const packages = result?.packages || []; const pagination = result?.pagination || {};
  return <><PageHeader title="Danh sách ký gửi" description="Theo dõi các kiện hàng và mã vận đơn được nhân viên VietTrung Order ghi nhận." /><StatCards statistics={result?.statistics} loading={loading && !result} error={error} /><form className={styles.filters} onSubmit={submit}><label><span>Mã vận đơn</span><div><Search /><input value={draft.tracking_number} onChange={(event) => setDraft((value) => ({ ...value, tracking_number: event.target.value }))} placeholder="VD: YT123..." /></div></label><label><span>ID kiện</span><input type="number" min="1" value={draft.package_id} onChange={(event) => setDraft((value) => ({ ...value, package_id: event.target.value }))} placeholder="ID hệ thống" /></label><label><span>Mã đơn mua hộ</span><input value={draft.order_code} onChange={(event) => setDraft((value) => ({ ...value, order_code: event.target.value }))} placeholder="REQ-..." /></label><label><span>Trạng thái</span><select value={draft.status} onChange={(event) => setDraft((value) => ({ ...value, status: event.target.value }))}><option value="">Tất cả</option><option value="recorded">Đã ghi nhận</option><option value="cn_received">Đến kho Trung Quốc</option><option value="in_transit">Đang về Việt Nam</option><option value="vn_received">Đến kho Việt Nam</option><option value="delivered">Đã giao</option></select></label><label><span>Kho hiện tại</span><select value={draft.warehouse} onChange={(event) => setDraft((value) => ({ ...value, warehouse: event.target.value }))}><option value="">Tất cả</option><option value="cn">Kho Trung Quốc</option><option value="transit">Đang vận chuyển</option><option value="vn">Kho Việt Nam</option></select></label><label className={styles.dateFilter}><span>Ngày ghi nhận</span><div><CalendarDays /><input aria-label="Từ ngày ghi nhận" type="date" value={draft.recorded_from} onChange={(event) => setDraft((value) => ({ ...value, recorded_from: event.target.value }))} /><i>–</i><input aria-label="Đến ngày ghi nhận" type="date" min={draft.recorded_from || undefined} value={draft.recorded_to} onChange={(event) => setDraft((value) => ({ ...value, recorded_to: event.target.value }))} /></div></label><div className={styles.filterActions}><button type="submit"><Filter />Lọc</button><button type="button" onClick={clear}><X />Xóa lọc</button></div></form><section className={styles.listPanel}>{error ? <ErrorState message={error} onRetry={() => setRetry((value) => value + 1)} /> : loading && !result ? <LoadingRows /> : packages.length ? <><div className={styles.tableWrap}><table><thead><tr><th>Mã kiện</th><th>Mã vận đơn</th><th>Đơn mua hộ</th><th>Kho hiện tại</th><th>Trọng lượng</th><th>Trạng thái</th><th>Cập nhật</th><th>Thao tác</th></tr></thead><tbody>{packages.map((item) => <PackageRow item={item} routes={routes} onDetail={setDetailId} key={item.id} />)}</tbody></table></div><div className={styles.mobileList}>{packages.map((item) => <PackageCard item={item} routes={routes} onDetail={setDetailId} key={item.id} />)}</div><footer><span>Hiển thị {packages.length} trên {pagination.total} kiện</span><div><button type="button" aria-label="Trang trước" disabled={page <= 1} onClick={() => setPage((value) => value - 1)}><ChevronLeft /></button><strong>Trang {page}/{pagination.last_page}</strong><button type="button" aria-label="Trang sau" disabled={page >= pagination.last_page} onClick={() => setPage((value) => value + 1)}><ChevronRight /></button></div></footer></> : <div className={styles.stateBox}><Boxes /><strong>Bạn chưa có kiện hàng nào được hệ thống ghi nhận</strong><p>Kiện hàng sẽ xuất hiện sau khi nhân viên xử lý đơn và có thông tin vận chuyển.</p><a href={routes.orders}>Xem đơn mua hộ</a></div>}</section>{detailId && <PackageDetail packageId={detailId} onClose={() => setDetailId(null)} routes={routes} />}</>;
}

export { default as RealTrackingPage } from './TrackingJourneyPage.jsx';

export function ConsignmentComingSoon({ routes }) {
  return <><PageHeader title="Khai báo ký gửi" description="Chức năng tự khai báo ký gửi chưa được kích hoạt." /><section className={styles.trackingIntro}><Clock3 /><h2>Tạm hoãn triển khai</h2><p>VietTrung Order hiện chỉ hiển thị kiện do nhân viên và hệ thống kho ghi nhận cho đơn mua hộ. Khách hàng không cần tự nhập mã vận đơn.</p><a href={routes.consignments}>Xem danh sách ký gửi</a></section></>;
}

export function OrderShipmentPanel({ orderId, routes }) {
  const [result, setResult] = useState(null); const [error, setError] = useState("");
  useEffect(() => { let active = true; getCustomerOrderShipments(orderId).then((data) => { if (active) setResult(data); }).catch((reason) => { if (active) setError(reason?.message || "Không thể tải vận đơn."); }); return () => { active = false; }; }, [orderId]);
  const groups = result?.results || [];
  const stagingLabels = result?.staging_labels || [];
  return <section className={styles.orderShipments}>
    <header><div><Truck /><h2>Vận đơn & kiện hàng</h2></div>{groups.length > 0 && <a href={`${routes.tracking}?code=${encodeURIComponent(groups[0].order.code)}`}>Theo dõi vận chuyển <ArrowRight /></a>}</header>
    {error ? <p role="alert">{error}</p> : !result ? <LoadingRows /> : groups.length ? <div>{groups.map((entry) =>
      <article key={entry.key}><div><strong>{entry.tracking?.number || entry.packages[0]?.display_code}</strong><small>{entry.tracking?.carrier || "Chưa cập nhật hãng"} · {entry.packages.length} kiện</small></div><a href={`${routes.tracking}?code=${encodeURIComponent(entry.tracking?.number || entry.packages[0]?.id)}`}>Xem hành trình</a></article>,
    )}</div> : !stagingLabels.length && <p>Nhân viên chưa cập nhật mã vận đơn.</p>}
    {stagingLabels.map((label) => <details key={label.order_code}>
      <summary><strong>{label.order_code}</strong> · GHN</summary>
      <p>GHN báo {ghnStatusLabel(label.carrier_status) || "chưa cập nhật"}. Trạng thái bàn giao được theo dõi riêng.</p>
      {label.expected_delivery_at && <p>Dự kiến giao {new Date(label.expected_delivery_at).toLocaleString("vi-VN")}</p>}
      {!!label.timeline.length && <ul>{label.timeline.map((event, index) => <li key={index}>{ghnStatusLabel(event.status)}{event.time && ` · ${new Date(event.time).toLocaleString("vi-VN")}`}</li>)}</ul>}
    </details>)}
  </section>;
}
