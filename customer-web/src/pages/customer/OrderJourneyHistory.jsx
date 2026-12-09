import { useEffect, useMemo, useRef, useState } from 'react';
import { AlertCircle, ArrowRight, Check, Clock3, FileText, Package, ShoppingBag, Truck } from 'lucide-react';
import { getCustomerOrderHistory } from '../../api/customerPortal.js';
import { journeyCategories, journeyDay, journeyFlags, journeyTime, mainJourneyGroups, prepareJourney, sortJourney } from './orderJourneyPresentation.js';
import s from './OrderJourneyHistory.module.css';

const modeLabels = [['main','Tiến độ chính'],['parcel','Theo từng kiện'],['all','Toàn bộ lịch sử']];
const icons = { order: FileText, purchase: ShoppingBag, payment: FileText, cn: Package, international: Truck, vn: Package, delivery: Truck };
function EventDetails({ event }) {
  return <dl className={s.eventDetails}>
    <div><dt>Loại sự kiện</dt><dd>{journeyCategories[event.category] || 'Cập nhật công khai'}</dd></div>
    {event.reference && <div><dt>Mã liên quan</dt><dd>{event.reference}</dd></div>}
    {event.tracking_number && <div><dt>Mã vận đơn</dt><dd>{event.tracking_number}</dd></div>}
    {event.tracking_numbers?.length > 0 && <div><dt>Các vận đơn liên kết</dt><dd>{event.tracking_numbers.join(', ')}</dd></div>}
    {event.actor_label && <div><dt>Nguồn thực hiện</dt><dd>{event.actor_label}</dd></div>}
    {event.reason && <div><dt>Lý do hủy</dt><dd>{event.reason}</dd></div>}
    {event.shop && <div><dt>Shop</dt><dd>{event.shop}</dd></div>}
    {event.batch_code && <div><dt>Lô vận chuyển</dt><dd>{event.batch_code}</dd></div>}
    {event.vn_reference && <div><dt>Kiện kho Việt Nam</dt><dd>{event.vn_reference}</dd></div>}
    <div><dt>Thời điểm {event.time_kind === 'recorded' ? 'ghi nhận/cập nhật' : 'nghiệp vụ'}</dt><dd>{journeyTime(event.occurred_at)}</dd></div>
    <div><dt>Bản ghi được tạo</dt><dd>{journeyTime(event.recorded_at)}</dd></div>
    {event.reported_received_at && <div><dt>Thời điểm nhận trên hồ sơ</dt><dd>{journeyTime(event.reported_received_at)} · Chưa dùng để xác nhận nhận kho vì hồ sơ chỉ ghi nhận đối khớp.</dd></div>}
    {event.updated_at && <div><dt>Bản ghi cập nhật</dt><dd>{journeyTime(event.updated_at)}</dd></div>}
    {event.snapshot && <div><dt>Cách hiểu trạng thái</dt><dd>Trạng thái hiện tại của bản ghi, không xác định thời điểm chuyển sang trạng thái này.</dd></div>}
    {event.duplicate_of && <div><dt>Bản ghi gửi lại</dt><dd>Đã có cùng mã sự kiện nguồn; giữ để đối chiếu.</dd></div>}
  </dl>;
}
function Timeline({ rows, latestId, routes, onParcel }) {
  if (!rows.length) return <div className={s.empty}><Clock3 size={26} /><strong>Chưa có mốc phù hợp</strong><p>Hệ thống chưa ghi nhận lịch sử công khai cho chế độ xem hoặc bộ lọc này.</p></div>;
  return <div className={s.timeline}>{rows.map((row,index) => {
    const event = row.events[0], day = journeyDay(event.occurred_at), showDay = index === 0 || day !== journeyDay(rows[index-1].events[0].occurred_at);
    const Icon = icons[event.category] || Clock3;
    const ids = [...new Set(row.events.flatMap(e => e.package_ids || []))];
    const end = row.events.at(-1);
    return <div key={row.id}>{showDay && <h4 className={s.day}>{day}</h4>}<article className={s.event} data-current={row.events.some(e => e.id === latestId) || undefined}>
      <span className={s.marker}><Icon size={16} /></span><div className={s.eventBody}>
        <header><h5>{event.flags.length > 0 && 'Mốc cần đối chiếu: '}{event.title}{ids.length > 1 && ` · ${ids.length} kiện`}</h5>{event.verified && <span className={s.verified}><Check size={12} />Có mốc xác nhận</span>}</header>
        <time dateTime={event.occurred_at || undefined}>{journeyTime(event.occurred_at)}{end !== event && end.occurred_at !== event.occurred_at && ` — ${journeyTime(end.occurred_at)}`}</time>
        {event.description && <p>{event.description}</p>}
        {event.snapshot && <p>Trạng thái ghi nhận hiện tại · chưa xác định thời điểm chuyển trạng thái.</p>}
        {ids.length > 0 && <div className={s.references}>{ids.map(id => <button type="button" key={id} onClick={() => onParcel(id)}>Kiện #{id}<ArrowRight size={12} /></button>)}</div>}
        {!ids.length && event.reference && <p>{event.reference}</p>}
        {event.category === 'payment' && <p>{event.type === 'payment_received' ? 'Khoản thanh toán đã được xác nhận; không đồng nghĩa mọi khoản phí của đơn đã tất toán.' : event.type === 'refund_executed' ? 'Mốc thực hiện hoàn tiền đã được công khai trong yêu cầu hỗ trợ liên quan.' : 'Chứng từ và trạng thái thanh toán được ghi nhận riêng; tạo/phát hành chứng từ không xác nhận đã thu tiền.'}</p>}
        {event.flags.map(flag => <p className={s.warning} key={flag}><AlertCircle size={13} />{journeyFlags[flag] || 'Thời điểm cần kiểm tra'}</p>)}
        <details><summary>{row.events.length > 1 ? `Xem ${row.events.length} bản ghi theo từng kiện` : 'Xem chi tiết mốc'}</summary>{row.events.map(e => <div className={s.sourceEvent} key={e.id}>{row.events.length > 1 && <strong>{e.reference} · {journeyTime(e.occurred_at)}</strong>}<EventDetails event={e} />{e.tracking_number && routes.tracking && <a href={`${routes.tracking}?code=${encodeURIComponent(e.tracking_number)}`}>Xem vận đơn liên quan <ArrowRight size={12} /></a>}</div>)}</details>
      </div>
    </article></div>;
  })}</div>;
}
export default function OrderJourneyHistory({ order, routes, active = true }) {
  const [data,setData] = useState(null), [error,setError] = useState(''), [retry,setRetry] = useState(0);
  const [mode,setMode] = useState('main'), [parcelId,setParcelId] = useState(''), [category,setCategory] = useState(''), [newest,setNewest] = useState(true);
  const pending = useRef(null);
  useEffect(() => {
    if (!active || data) return;
    let live = true;
    pending.current ??= getCustomerOrderHistory(order.id);
    pending.current.then(result => {
      if (!result.journey || Number(result.order_id) !== Number(order.id) || Number(result.journey.order_id) !== Number(order.id)) throw new Error('Nguồn lịch sử chưa sẵn sàng cho đơn này.');
      if (live) { setData(result.journey); setError(''); }
    }).catch(reason => { if (live) setError([403,404].includes(reason.status) ? 'Không có quyền xem hoặc không tìm thấy lịch sử đơn này.' : 'Không thể tải lịch sử xử lý. Vui lòng thử lại.'); });
    return () => { live = false; };
  }, [active, data, order.id, retry]);
  const view = useMemo(() => prepareJourney(order,data),[order,data]);
  const parcel = view.parcels.find(p => String(p.id) === parcelId) || view.parcels[0];
  const rows = mode === 'main' ? mainJourneyGroups(view.events) : sortJourney(mode === 'parcel' ? parcel?.events || [] : view.events.filter(e => !category || e.category === category), mode === 'all' && newest).map(e => ({id:e.id,events:[e]}));
  const chooseParcel = id => { setParcelId(String(id)); setMode('parcel'); };
  if (error) return <section className={s.root}><div className={s.empty} role="alert"><AlertCircle /><strong>{error}</strong><button type="button" onClick={() => {pending.current=null;setError('');setRetry(n => n+1);}}>Thử tải lại lịch sử</button></div></section>;
  if (!data) return <section className={s.root} aria-busy="true"><div className={s.loading} role="status"><Clock3 /><strong>Đang tải hành trình đơn hàng…</strong><p>Đang đối chiếu các mốc mua hàng, thanh toán và kiện liên quan.</p></div></section>;
  return <section className={s.root} aria-label="Hành trình và lịch sử đơn hàng">
    <header className={s.overview}><div className={s.heading}><span><Truck size={20} /></span><div><h3>Hành trình đơn hàng</h3></div><b>{view.orderStatus}</b></div>
      <div className={s.facts}><div><span>Mua hàng</span><strong>{view.purchaseLabel}</strong></div><div><span>Kiện liên quan</span><strong>{view.parcels.length} kiện đã liên kết</strong><small>{view.locationSummary}</small></div><div><span>Mốc xác minh gần nhất</span><strong>{view.latest?.title || 'Chưa có mốc xác nhận phù hợp'}</strong><small>{view.latest ? journeyTime(view.latest.occurred_at) : 'Không suy ra vị trí từ trạng thái đơn'}</small></div><div><span>Ghi nhận gần nhất</span><strong>{view.lastRecordedAt ? journeyTime(view.lastRecordedAt) : 'Chưa có thời điểm xác định'}</strong><small>Giờ Việt Nam (UTC+7)</small></div></div>
      <p className={s.note}>{view.staffLabel}</p>
      {view.attention && <p className={s.warning}><AlertCircle size={15} />{view.attention}</p>}
    </header>
    <div className={s.modes} role="group" aria-label="Chế độ xem lịch sử">{modeLabels.map(([key,label]) => <button type="button" aria-pressed={mode === key} key={key} onClick={() => setMode(key)}>{label}</button>)}</div>
    <div className={s.modeIntro}><h3>{modeLabels.find(([key]) => key === mode)[1]}</h3><p>{mode === 'main' ? 'Các mốc quan trọng, từ sớm đến muộn. Mở từng mốc để xem nguồn ghi nhận.' : mode === 'parcel' ? 'Mỗi kiện có hành trình riêng; không coi một mã vận đơn là một kiện vật lý.' : 'Toàn bộ mốc công khai và cập nhật bản ghi; không bao gồm ghi chú nội bộ.'}</p></div>
    {mode === 'all' && <div className={s.filters}><label>Loại sự kiện<select value={category} onChange={e => setCategory(e.target.value)}><option value="">Tất cả</option>{Object.entries(journeyCategories).map(([key,label]) => <option key={key} value={key}>{label}</option>)}</select></label><label>Thứ tự<select value={newest ? 'desc' : 'asc'} onChange={e => setNewest(e.target.value === 'desc')}><option value="desc">Mới nhất trước</option><option value="asc">Cũ nhất trước</option></select></label><span>{rows.length} bản ghi</span></div>}
    {mode === 'parcel' && (parcel ? <><label className={s.parcelSelect}>Chọn kiện<select value={parcel.id} onChange={e => setParcelId(e.target.value)}>{view.parcels.map(p => <option key={p.id} value={p.id}>{p.label}{p.tracking_number ? ` · ${p.tracking_number}` : ''}</option>)}</select></label><div className={s.parcel}><div><h4>{parcel.label}</h4><strong>{parcel.statusLabel}</strong></div><dl><div><dt>Vận đơn nguồn</dt><dd>{parcel.tracking_number || 'Chưa ghi nhận'}</dd></div><div><dt>Mã kiện kho TQ</dt><dd>{parcel.label}</dd></div><div><dt>Mã kiện kho VN</dt><dd>{parcel.vn_codes?.join(', ') || 'Chưa phát sinh hồ sơ'}</dd></div><div><dt>Lô vận chuyển</dt><dd>{parcel.batch_codes?.join(', ') || 'Chưa ghi nhận'}</dd></div><div><dt>Mốc xác minh gần nhất</dt><dd>{journeyTime(parcel.latest?.occurred_at)}</dd></div></dl>{parcel.tracking_number && routes.tracking && <a href={`${routes.tracking}?code=${encodeURIComponent(parcel.tracking_number)}`}>Xem hành trình vận đơn <ArrowRight size={14}/></a>}</div></> : <div className={s.empty}><Package /><strong>Chưa có kiện được liên kết và được quyền xem</strong><p>Các sự kiện cấp đơn và vận đơn vẫn nằm trong Toàn bộ lịch sử.</p></div>)}
    {(mode !== 'parcel' || parcel) && <Timeline rows={rows} latestId={mode === 'parcel' ? parcel?.latest?.id : view.latest?.id} routes={routes} onParcel={chooseParcel} />}
    <details className={s.limitations}><summary>Phạm vi dữ liệu & cách hiểu thời gian</summary><p>Thời điểm nghiệp vụ được giữ nguyên từ nguồn. Mốc ghi nhận/cập nhật không đồng nghĩa thời điểm hàng di chuyển. Thời gian hiển thị theo Việt Nam (UTC+7).</p>{data.limitations?.map((text,i) => <p key={i}>{text}</p>)}</details>
  </section>;
}
