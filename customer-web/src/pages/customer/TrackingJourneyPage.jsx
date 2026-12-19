import { useEffect, useRef, useState } from 'react';
import { AlertCircle, ArrowRight, Building2, CalendarDays, Check, CheckCircle2, ChevronDown, ClipboardList, Clock3, Copy, ExternalLink, Layers3, MapPin, Package, PackageCheck, Plane, RefreshCw, Route, Search, Truck, Warehouse, Weight, X } from 'lucide-react';
import { searchCustomerTracking } from '../../api/customerPortal.js';
import ProductThumbnail from '../../components/customer/ProductThumbnail.jsx';
import { formatDateTime } from '../../utils/customerFormatters.js';
import { StagingDeliverySummary } from './CustomerPaymentCollection';
import { journeyEvents, journeySteps, latestRealEventKey, eventDescription, batchStatusLabel } from './trackingJourneyPresentation.js';
import s from './TrackingJourneyPage.module.css';

const queryCode = () => new URLSearchParams(window.location.search).get('code') || '';
const normalizeTrackingQuery = (value) => String(value || '').normalize('NFKC').trim();
const validTrackingQuery = (value) => value.length > 0 && value.length <= 150 && ![...value].some((character) => { const code = character.charCodeAt(0); return code < 32 || code === 127; });
const weight = (value) => value == null ? 'Chưa có cân nặng' : `${Number(value).toLocaleString('vi-VN', { maximumFractionDigits: 3 })} kg`;
const date = (value) => value && Number.isFinite(Date.parse(value)) ? new Intl.DateTimeFormat('vi-VN', { day: '2-digit', month: '2-digit', year: '2-digit' }).format(new Date(value)) : 'Chưa có ngày';
const time = (value) => value && Number.isFinite(Date.parse(value)) ? new Intl.DateTimeFormat('vi-VN', { hour: '2-digit', minute: '2-digit' }).format(new Date(value)) : '—';
const eventIcons = { tracking_recorded: ClipboardList, seller_dispatched: Truck, cn_received: Warehouse, batch_joined: Layers3, batch_departed: Truck, batch_arrived: Plane, batch_eta: Clock3 };
const stepIcons = [Package, Warehouse, Layers3, Truck, Building2, PackageCheck];
function Badge({ status }) { return <span className={s.badge} data-status={status?.key || 'recorded'}>{['vn_received', 'delivered'].includes(status?.key) && <CheckCircle2 size={14} />}{status?.label || 'Đã ghi nhận vận đơn'}</span>; }

function LogisticsArt() {
  return <svg className={s.art} viewBox="0 0 600 180" aria-hidden="true" focusable="false">
    <defs><linearGradient id="tracking-globe" x2="0" y2="1"><stop stopColor="#eaf3ff"/><stop offset="1" stopColor="#fff"/></linearGradient><linearGradient id="tracking-roof"><stop stopColor="#0b3a71"/><stop offset="1" stopColor="#4f97d9"/></linearGradient></defs>
    <circle cx="325" cy="143" r="123" fill="url(#tracking-globe)"/><g fill="none" stroke="#d8e9fb"><ellipse cx="325" cy="143" rx="70" ry="123"/><ellipse cx="325" cy="143" rx="25" ry="123"/><path d="M219 80h213M206 122h240M205 160h240"/></g>
    <path d="M140 141Q256-29 462 95" fill="none" stroke="#76a9e1" strokeDasharray="5 6"/>
    <g fill="#15539a"><path d="M181 86c-17-21-24-31-24-41a24 24 0 1 1 48 0c0 10-7 20-24 41Z" transform="translate(0 38) scale(.55)"/><path d="M181 86c-17-21-24-31-24-41a24 24 0 1 1 48 0c0 10-7 20-24 41Z" transform="translate(292 12) scale(.55)"/></g>
    <g transform="translate(66 112)"><path d="M-20 28h169l-23 26H0Z" fill="#0b3a71"/><path d="M22-11h103v38H22Z" fill="#337fbe"/><path d="M34-35h53v24H34Z" fill="#6da4d3"/><g stroke="#a8ccee" strokeWidth="2"><path d="M42-32v19m12-19v19m12-19v19m12-19v19M36-8v31m15-31v31m15-31v31m15-31v31m15-31v31m15-31v31"/></g><path d="M0 26V-16h16v42" fill="#c4daef"/></g>
    <g transform="translate(223 33) rotate(-9)"><path d="m0 5 115 11-6 10L59 23 27 41l-13-3 20-18L0 15Z" fill="#2470b1"/><path d="m58 15-22-27 16 2 33 29" fill="#a8cce9"/><path d="m4 6-5-14 7 1 14 15" fill="#0b3a71"/></g>
    <g transform="translate(407 47)"><path d="M0 38h143v83H0Z" fill="#d9eafa"/><path d="m-9 38 77-35 88 35Z" fill="url(#tracking-roof)"/><path d="M143 38h23v83h-23Z" fill="#15539a"/><path d="M52 67h43v54H52Z" fill="#153e69"/><path d="M15 54h21v15H15Z" fill="#fff"/><g fill="#ddb16e" stroke="#c28f4a"><path d="M57 101h25v20H57Zm25-20h23v40H82ZM40 110h17v11H40Z"/></g><path d="m64 30 9 11 10-11" fill="none" stroke="#15539a" strokeWidth="5"/></g>
    <g transform="translate(325 122)"><path d="M0-14h78v40H0Z" fill="#15539a"/><path d="M-29 0h29v26h-37v-12Z" fill="#f4f8ff" stroke="#95badd"/><path d="M-24 3h18v12h-25Z" fill="#79acd6"/><path d="M-37 27h120" stroke="#123f71" strokeWidth="5"/><g fill="#123f71" stroke="#dbe8f5" strokeWidth="3"><circle cx="-20" cy="29" r="9"/><circle cx="60" cy="29" r="9"/></g></g>
    <path d="M16 173h568" stroke="#dceafa" strokeWidth="3"/>
  </svg>;
}
function Progress({ events, packageItem }) {
  const steps = journeySteps(events, packageItem);
  return <ol className={s.progress} aria-label="Tiến trình vận chuyển">{steps.map((step, index) => {
    const Icon = stepIcons[index];
    return <li key={step.key} data-state={step.state} data-linked={index > 0 && step.verified && steps[index - 1].verified} aria-current={step.state === 'current' ? 'step' : undefined}><span>{step.state === 'done' ? <Check /> : <Icon />}</span><strong>{step.label}</strong><small>{step.event?.occurred_at ? date(step.event.occurred_at) : step.verified ? step.terminal ? 'Đã hoàn thành' : 'Đang xử lý' : 'Chưa xác minh'}</small></li>;
  })}</ol>;
}
function DetailedJourney({ events, domesticDelivery }) {
  const latestKey = latestRealEventKey(events);
  return <section className={s.journey}><header><Route /><h2>Hành trình chi tiết</h2></header>{!events.length ? <div className={s.emptyInline}><Clock3 /><p>Chưa có mốc vận chuyển được ghi nhận.</p></div> : <ol className={s.timeline}>{events.map((event, index) => {
    const estimate = event.kind === 'estimate'; const current = !estimate && event.key === latestKey;
    const Icon = eventIcons[event.key] || (event.key?.startsWith('vn_') ? Warehouse : Package);
    return <li key={`${event.key}-${index}`} data-current={current} data-estimate={estimate}>
      <time dateTime={event.occurred_at || undefined}><b>{time(event.occurred_at)}</b><span>{date(event.occurred_at)}</span></time>
      <span className={s.timelinePoint}>{estimate ? <Clock3 /> : current ? <span /> : <Check />}</span>
      <div className={s.event}><span className={s.eventIcon}><Icon /></span><div><h3>{event.label}</h3><p>{eventDescription(event)}</p>{estimate && <em>Dự kiến · chưa hoàn thành</em>}</div>{event.location && <small><MapPin />{event.location}</small>}</div>
    </li>;
  })}</ol>}{domesticDelivery && <div className={s.domestic}><Truck /><div><strong>{domesticDelivery.label}</strong>{domesticDelivery.carrier && <span>{domesticDelivery.carrier}</span>}<small>Trạng thái giao nội địa · chưa có thời điểm cập nhật</small></div></div>}</section>;
}
function BatchInformation({ batch }) {
  const rows = batch && [['Mã lô hàng', batch.code, Package], ['Tuyến vận chuyển', batch.route_name, Route], ['Kho xuất phát', batch.origin, Warehouse], ['Kho đích', batch.destination, Building2], ['Ngày xuất kho TQ', batch.departed_at && formatDateTime(batch.departed_at), CalendarDays], ['Ngày dự kiến đến', batch.expected_arrival_at && formatDateTime(batch.expected_arrival_at), Clock3], ['Ngày đến thực tế', batch.arrived_at && formatDateTime(batch.arrived_at), CalendarDays]];
  return <section className={s.sideCard}><header><Layers3 /><h2>Thông tin lô hàng</h2></header>{batch ? <dl className={s.batch}>{rows.map(([label, value, Icon]) => <div key={label}><dt><Icon />{label}</dt><dd>{value || <span className={s.missing}>Chưa cập nhật</span>}</dd></div>)}<div><dt><PackageCheck />Trạng thái lô</dt><dd><span className={s.badge} data-status={['arrived_vn','completed'].includes(batch.status) ? 'vn_received' : batch.status}>{batchStatusLabel(batch.status)}</span></dd></div></dl> : <div className={s.emptyInline}><Layers3 /><p>Kiện hàng chưa được ghép lô vận chuyển.</p></div>}</section>;
}
function orderUrl(order, routes) {
  return order?.kind === 'consignment' && routes.consignments
    ? `${routes.consignments}?order=${encodeURIComponent(order.id)}`
    : `${routes.orderDetail}?id=${encodeURIComponent(order.id)}`;
}

function PackageProducts({ products = [], order, routes }) {
  const [expanded, setExpanded] = useState(false);
  const visible = expanded ? products : products.slice(0, 3);
  return <section className={s.sideCard}><header><Package /><h2>Sản phẩm trong kiện ({products.length})</h2></header>{products.length ? <><div className={s.products}>{visible.map((product, index) => <article key={`${product.id}-${index}`}><ProductThumbnail src={product.image} alt={product.name} size="medium" /><div><strong title={product.name}>{product.name}</strong><small>{product.variant || 'Chưa có phân loại'}</small>{order && <a href={orderUrl(order, routes)}>Xem trong đơn <ExternalLink /></a>}</div><b>×{product.quantity}</b></article>)}</div>{products.length > 3 && <button type="button" className={s.expand} onClick={() => setExpanded(!expanded)} aria-expanded={expanded}>{expanded ? 'Thu gọn' : `Xem thêm ${products.length - 3} sản phẩm`}<ChevronDown /></button>}</> : <div className={s.emptyInline}><Package /><p>Chưa có thông tin đối chiếu sản phẩm trong kiện.</p></div>}</section>;
}
function SearchState({ kind, error, retry, routes }) {
  const Icon = kind === 'error' ? AlertCircle : kind === 'loading' ? RefreshCw : kind === 'empty' ? Search : Route;
  return <section className={s.state} role={kind === 'error' ? 'alert' : kind === 'loading' ? 'status' : undefined}><span><Icon className={kind === 'loading' ? s.spin : undefined} /></span><h2>{kind === 'error' ? 'Không thể tải dữ liệu' : kind === 'loading' ? 'Đang tra cứu hành trình…' : kind === 'empty' ? 'Không tìm thấy hành trình phù hợp trong tài khoản của bạn' : 'Theo dõi từ dữ liệu kho vận thực tế'}</h2><p>{error || (kind === 'loading' ? 'Đang lấy các mốc vận chuyển đã ghi nhận.' : kind === 'empty' ? 'Kiểm tra lại mã hoặc chọn một kiện từ danh sách ký gửi.' : 'Nhập mã vận đơn, mã kiện hoặc mã đơn mua hộ để bắt đầu.')}</p>{kind === 'error' ? <button onClick={retry} type="button"><RefreshCw />Thử lại</button> : kind !== 'loading' && <a href={routes.consignments}>Mở danh sách ký gửi <ArrowRight /></a>}</section>;
}
export default function TrackingJourneyPage({ routes }) {
  const initial = normalizeTrackingQuery(queryCode()); const [code, setCode] = useState(initial); const [submitted, setSubmitted] = useState(initial); const [result, setResult] = useState(null); const [loading, setLoading] = useState(Boolean(initial)); const [error, setError] = useState(""); const [validationError, setValidationError] = useState(""); const [retry, setRetry] = useState(0); const [selected, setSelected] = useState({ group: 0, package: 0 }); const [copied, setCopied] = useState(false); const [composing, setComposing] = useState(false); const requestId = useRef(0); const activeController = useRef(null);
  useEffect(() => {
    if (composing) return undefined;
    const value = normalizeTrackingQuery(code);
    if (!value) {
      activeController.current?.abort(); requestId.current += 1;
      Promise.resolve().then(() => { setSubmitted(""); setResult(null); setError(""); setValidationError(""); setLoading(false); setSelected({ group: 0, package: 0 }); });
      return undefined;
    }
    if (value !== submitted) {
      activeController.current?.abort(); requestId.current += 1;
      Promise.resolve().then(() => setLoading(false));
    }
    if (!validTrackingQuery(value)) { Promise.resolve().then(() => setValidationError("Mã tra cứu không hợp lệ hoặc vượt quá 150 ký tự.")); return undefined; }
    Promise.resolve().then(() => setValidationError(""));
    if (value === submitted) return undefined;
    const timer = window.setTimeout(() => { setCopied(false); setSubmitted(value); }, 600);
    return () => window.clearTimeout(timer);
  }, [code, composing, submitted]);
  useEffect(() => {
    if (!submitted) return undefined;
    activeController.current?.abort();
    const controller = new AbortController(); const currentRequest = requestId.current + 1;
    activeController.current = controller; requestId.current = currentRequest;
    Promise.resolve().then(() => { if (requestId.current === currentRequest) { setLoading(true); setError(""); setResult(null); } return searchCustomerTracking(submitted, { signal: controller.signal }); }).then((data) => { if (!controller.signal.aborted && requestId.current === currentRequest) { setResult(data); setSelected({ group: 0, package: 0 }); } }).catch((reason) => { if (!controller.signal.aborted && requestId.current === currentRequest && reason?.name !== "AbortError") setError(reason?.message || "Không thể tra cứu hành trình."); }).finally(() => { if (!controller.signal.aborted && requestId.current === currentRequest) setLoading(false); });
    return () => controller.abort();
  }, [submitted, retry]);
  const search = (event) => { event.preventDefault(); if (composing) return; const value = normalizeTrackingQuery(code); if (!value || !validTrackingQuery(value)) return; setValidationError(""); setCopied(false); if (value === submitted) setRetry((current) => current + 1); else setSubmitted(value); };
  const clearSearch = () => { activeController.current?.abort(); requestId.current += 1; setCode(""); setSubmitted(""); setResult(null); setError(""); setValidationError(""); setLoading(false); setCopied(false); setSelected({ group: 0, package: 0 }); };

  const groups = result?.results || []; const group = groups[selected.group]; const packageItem = group?.packages?.[selected.package];
  const events = journeyEvents(packageItem?.timeline || group?.timeline || []);
  const trackingCode = group?.tracking?.number || packageItem?.tracking_number;
  const latestAt = packageItem?.latest_event_at || group?.tracking?.dispatched_at || group?.tracking?.recorded_at;
  const copyTracking = async () => { if (!trackingCode) return; try { await navigator.clipboard.writeText(trackingCode); setCopied(true); } catch { setCopied(false); } };
  return <div className={s.page}>
    <section className={s.hero}><div className={s.heroContent}><h1>Tra cứu hành trình <span>đơn hàng</span></h1><p>Nhập mã vận đơn, mã kiện hoặc mã đơn mua hộ để theo dõi quá trình vận chuyển.</p>
      <form className={s.search} onSubmit={search}><label><Search /><input aria-label="Mã cần tra cứu" value={code} onChange={(event) => { setCode(event.target.value); if (validationError) setValidationError(''); }} onCompositionStart={() => { activeController.current?.abort(); requestId.current += 1; setLoading(false); setComposing(true); }} onCompositionEnd={(event) => { setComposing(false); setCode(event.currentTarget.value); }} placeholder="Nhập mã vận đơn, mã kiện hoặc mã đơn..." />{code && <button type="button" onClick={clearSearch} aria-label="Xóa mã tra cứu"><X /></button>}</label><button className={s.submit} type="submit" disabled={loading || !normalizeTrackingQuery(code) || composing}>{loading ? <RefreshCw className={s.spin} /> : <Search />}Tra cứu</button></form>{validationError && <p className={s.validation} role="alert">{validationError}</p>}</div><LogisticsArt /></section>
    {error || loading || !submitted || !groups.length ? <SearchState kind={error ? 'error' : loading ? 'loading' : !submitted ? 'intro' : 'empty'} error={error} retry={() => setRetry((value) => value + 1)} routes={routes} /> : <>
      {groups.length > 1 && <nav className={s.resultPicker} aria-label="Chọn vận đơn"><span>{groups.length} kết quả</span><div>{groups.map((entry, index) => <button type="button" key={entry.key} aria-pressed={selected.group === index} onClick={() => { setSelected({ group: index, package: 0 }); setCopied(false); }}><Package /><strong>{entry.tracking?.number || entry.packages?.[0]?.display_code || 'Vận đơn đã ghi nhận'}</strong><small>{entry.packages?.length || 0} kiện</small></button>)}</div></nav>}
      <section className={s.overview} aria-label="Tổng quan vận đơn">
        <div className={s.summary}><div className={s.identity}><span><Package /></span><div><h2>{trackingCode || 'Chưa có mã vận đơn'}{trackingCode && <button type="button" onClick={copyTracking} aria-label="Sao chép mã vận đơn"><Copy /></button>}</h2><p>{group?.tracking?.carrier || packageItem?.carrier || 'Chưa cập nhật hãng vận chuyển'}</p>{copied && <small role="status">Đã sao chép</small>}</div></div><Badge status={packageItem?.status} />
          <dl className={s.facts}>{[[ClipboardList,group.order?.kind === 'consignment' ? 'Đơn ký gửi' : 'Đơn mua hộ',group.order ? <a href={orderUrl(group.order, routes)}>{group.order.code}</a> : 'Chưa liên kết'],[Layers3,'Kiện hàng',packageItem?.display_code || 'Chưa hình thành kiện'],[Weight,'Trọng lượng',weight(packageItem?.weight_kg)],[MapPin,'Vị trí hiện tại',packageItem?.warehouse?.label || 'Chưa cập nhật'],[Route,'Mốc theo kiện',packageItem?.transport?.label || 'Chưa ghi nhận'],[CalendarDays,'Cập nhật',latestAt ? formatDateTime(latestAt) : 'Chưa có mốc thời gian']].map(([Icon,label,value]) => <div key={label}><Icon /><dt>{label}</dt><dd>{value}</dd></div>)}</dl>
        </div>
        {(group.packages?.length || 0) > 1 && <div className={s.packagePicker}><span>Chọn kiện:</span>{group.packages.map((entry, index) => <button type="button" aria-pressed={selected.package === index} onClick={() => setSelected((value) => ({ ...value, package: index }))} key={entry.id}>{entry.display_code}</button>)}</div>}
        <Progress events={events} packageItem={packageItem} />
      </section>
      <div className={s.columns}><DetailedJourney events={events} domesticDelivery={packageItem?.domestic_delivery} /><aside className={s.related}><BatchInformation batch={packageItem?.batch} /><PackageProducts key={`${group.key}-${packageItem?.id}`} products={packageItem?.products} order={group.order} routes={routes} /></aside></div>
      {(packageItem?.collection?.ghn_staging || packageItem?.collection) && <div className={s.collection}>
        <StagingDeliverySummary data={packageItem?.collection?.ghn_staging} />
        {packageItem?.collection && <p><Truck /><span><strong>Giao nhận:</strong> {({in_delivery:'Đang giao',delivered:'Đã giao',delivery_failed:'Giao thất bại',returned:'Đã hoàn về kho',export_task_created:'Đã có nhiệm vụ xuất'})[packageItem.collection.delivery_status] || 'Đang xử lý tại kho'}. <strong>Thanh toán:</strong> {packageItem.collection.payment_status === 'paid' ? 'Đã thanh toán' : packageItem.collection.method === 'postpaid' && packageItem.collection.delivery_status === 'delivered' ? 'Còn công nợ cần thanh toán' : ({requested:'Chờ duyệt phương án thu tiền',approved:'Đã duyệt phương án thu tiền',rejected:'Yêu cầu bị từ chối',revoked:'Đã thu hồi phê duyệt'})[packageItem.collection.approval_status] || 'Chờ thanh toán'}.</span></p>}
      </div>}
    </>}
  </div>;
}
