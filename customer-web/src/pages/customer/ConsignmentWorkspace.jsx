import ConsignmentVndSupplement from './ConsignmentVndSupplement.jsx';
import { declarationAmount } from './consignmentDeclaredMoney.js';
import ConsignmentFeeConfirmation from './ConsignmentFeeConfirmation.jsx';
import { Registration, ServiceCard } from './OrderValueAddedResults.jsx';
import {usePickupPasses} from "./PickupPasses";
import { OrderImportTax, TransportParcels, TransportSummary } from "./CustomerCustoms.jsx";
import { useEffect, useState } from 'react';
import { Boxes, CheckCircle2, ClipboardList, Clock, Copy, Eye, Inbox, List, MapPin, Package, PackagePlus, Scale, Search, Settings, Truck, Warehouse } from 'lucide-react';
import { consignmentProductImageUrl, getConsignment, getConsignmentOptions, getConsignments } from '../../api/customerPortal.js';
import { LoadingState } from '../../components/customer/PortalComponents.jsx';
import styles from './ConsignmentWorkspace.module.css';
import ConsignmentManagement from './ConsignmentManagement.jsx';
import ConsignmentEstimator from './ConsignmentEstimator.jsx';
import ConsignmentCreate from './ConsignmentCreate.jsx';
import ConsignmentWarehouseCard from './ConsignmentWarehouseCard.jsx';

const labels = { waiting_cn_warehouse: 'Chờ kho Trung Quốc tiếp nhận', receiving: 'Đang tiếp nhận', shipped: 'Đang vận chuyển', arrived_vn: 'Đã về kho Việt Nam', delivering: 'Đang giao nhận', completed: 'Đã hoàn tất', delivered: 'Đã giao', cancelled: 'Đã hủy', refunded: 'Đã hoàn tiền', returned: 'Đã trả hàng' };
const progressLabels = { waiting: 'Đang chờ hàng về kho', assembling: 'Đang tập kết', received: 'Đã xác minh nhận đủ hàng · chờ xử lý kiện', done: 'Đã hoàn tất xử lý tại kho', incident: 'Hàng hóa đang được đối chiếu' };
const date = value => value ? new Intl.DateTimeFormat('vi-VN', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Asia/Ho_Chi_Minh' }).format(new Date(value)) : '—';
const number = value => Number(value).toLocaleString('vi-VN', { maximumFractionDigits: 6 });
const money = value => value == null ? 'Chưa xác định' : number(value) + ' ₫';
const valueOf = (value, unit) => value == null ? '—' : number(value) + ' ' + unit;

function statusLabel(order, progress) {
  if (order.status === 'cancelled') return labels.cancelled;
  if (['waiting_cn_warehouse', 'receiving'].includes(order.status)) {
    if (progress?.status === 'assembling') return 'Đang tập kết';
    if (progress?.status === 'received') return 'Đang xử lý tại kho';
    if (progress?.status === 'done') return 'Đã xử lý tại kho';
    if (progress?.status === 'incident') return progressLabels.incident;
  }
  return labels[order.status] || 'Đang cập nhật';
}

function Status({ order, progress, label }) {
  const tone = ['completed', 'delivered'].includes(order.status) ? 'green' : order.status === 'cancelled' ? 'red' : progress?.status === 'received' ? 'amber' : 'blue';
  return <span className={styles.badge} data-tone={tone} aria-label={label}>{statusLabel(order, progress)}</span>;
}

function Stats({ rows }) {
  return <div className={styles.stats}>{rows.map(([Icon, title, count, tone]) => <div className={styles.stat} data-tone={tone} key={title}>
    <span className={styles.statIcon}><Icon size={22} /></span><div><p>{title}</p><strong>{count ?? '—'}</strong></div>
  </div>)}</div>;
}

function Progress({ value }) {
  const percent = value?.declared_quantity > 0 ? Math.min(100, Math.round(value.verified_quantity * 100 / value.declared_quantity)) : 0;
  if (!value) return <span>Chưa có dữ liệu tiến độ</span>;
  return <div className={styles.progress}>
    <span>Xác minh sản phẩm {value.verified_quantity}/{value.declared_quantity}</span>
    <div><progress max="100" value={percent} aria-label="Tiến độ xác minh sản phẩm" /><strong>{percent}%</strong></div>
  </div>;
}

export default function ConsignmentWorkspace({ routes, create = false }) {
  return create ? <ConsignmentCreate routes={routes} /> : <ConsignmentHistory routes={routes} />;
}

function ConsignmentHistory({ routes }) {
  const orderId = new URLSearchParams(window.location.search).get('order');
  const [options, setOptions] = useState(null);
  const [optionsError, setOptionsError] = useState('');
  const [list, setList] = useState(null);
  const [detail, setDetail] = useState(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const [attempt, setAttempt] = useState(0);
  const [copied, setCopied] = useState('');
  const [search, setSearch] = useState('');
  const [query, setQuery] = useState({ search: '', status: '', page: 1 });
  const [warehouseId, setWarehouseId] = useState('');

  useEffect(() => {
    if (orderId) return;
    let active = true;
    getConsignmentOptions().then(response => { if (active) { setOptions(response); setOptionsError(''); } })
      .catch(reason => { if (active) setOptionsError(reason.message); });
    return () => { active = false; };
  }, [orderId, attempt]);

  useEffect(() => {
    let active = true;
    const request = orderId ? getConsignment(orderId) : (query.search || query.status || query.page !== 1 ? getConsignments(query) : getConsignments());
    request.then(response => { if (active) { if (orderId) setDetail(response); else setList(response); } })
      .catch(reason => { if (active) setError(reason.message); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [orderId, query, attempt]);

  const changeQuery = values => { setError(''); setLoading(true); setQuery(current => ({ ...current, page: 1, ...values })); };
  const retry = () => { setError(''); setLoading(true); setAttempt(current => current + 1); };
  const copy = async (label, content) => {
    try { await navigator.clipboard.writeText(content); setCopied('Đã sao chép ' + label); }
    catch { setCopied('Chưa thể sao chép. Hãy chọn và sao chép nội dung thủ công.'); }
  };
  const order = detail?.order;
  const pickup = usePickupPasses(order?.id);
  const directory = options?.warehouse_directory ?? options?.warehouses ?? [];
  const warehouse = directory.find(entry => String(entry.id) === warehouseId) ?? options?.warehouses?.[0] ?? directory[0];

  return <div className={styles.workspace}>
    <header className={styles.hero}>
      <div className={styles.heroTitle}><span><Package size={25} /></span><div>
        <div className={styles.titleLine}><h1>{order?.order_code ?? 'Đơn ký gửi'}</h1>{order && <><button type="button" aria-label="Sao chép mã đơn" onClick={() => copy('mã đơn', order.order_code)}><Copy size={16} /></button>{pickup.status || <Status order={order} progress={detail.progress} label="Trạng thái đơn ký gửi" />}</>}</div>
        <p>{order ? 'Ngày tạo ' + date(order.created_at) : 'Bạn tự mua và thanh toán với nhà cung cấp. VietTrung Order tiếp nhận và vận chuyển hàng về Việt Nam.'}</p>
      </div></div>
      <nav className={styles.actions} aria-label="Đơn ký gửi"><a href={routes.consignments}><List size={17} /> Danh sách đơn</a><a className={styles.primaryLink} href={routes.consignmentCreate}><PackagePlus size={17} /> Tạo đơn ký gửi</a></nav>
    </header>
    {copied && <p className={styles.notice} role="status">{copied}</p>}
    {error && <div className={styles.error} role="alert">{error} <button type="button" onClick={retry}>Thử lại</button></div>}
    {orderId ? (detail ? <Detail pickup={pickup} detail={detail} onRefresh={setDetail} copy={copy} onError={setError} routes={routes} /> : loading && <LoadingState />) : <>
      <Stats rows={[[Boxes, 'Tổng đơn ký gửi', list?.stats?.total, 'blue'], [Inbox, 'Đang tiếp nhận', list?.stats?.receiving, 'amber'], [Settings, 'Đang xử lý', list?.stats?.processing, 'purple'], [CheckCircle2, 'Hoàn tất', list?.stats?.completed, 'green']]} />
      <section className={styles.section}>
        <h2><Warehouse size={20} /> Thông tin kho Trung Quốc</h2>
        {optionsError ? <div role="alert">{optionsError} <button type="button" onClick={retry}>Thử lại</button></div> : !options ? <LoadingState /> :
          <div className={styles.warehouse}>
            <label>Chọn kho<select value={warehouse?.id ?? ''} onChange={event => setWarehouseId(event.target.value)}>
              {!warehouse && <option value="">Chưa có kho tiếp nhận</option>}
              {directory.map(entry => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
            </select></label>
            <ConsignmentWarehouseCard key={warehouse?.id} warehouse={warehouse} />
          </div>}
      </section>
      {options && <ConsignmentEstimator key={warehouse?.id} warehouseId={warehouse ? String(warehouse.id) : ''} shippingOptions={(warehouse?.can_declare === false ? [] : options.shipping_options).filter(entry => String(entry.cn_warehouse_id) === String(warehouse?.id))} services={options.services}>
        {!!Object.keys(options.storage_policies || {}).length && <details><summary>Chính sách lưu kho</summary>
          {Object.entries(options.storage_policies).map(([site, policy]) => <p key={site}>Kho {site === 'cn' ? 'Trung Quốc' : 'Việt Nam'} miễn phí {policy.free_days} ngày từ khi nhập từng kiện. {policy.fee_policy && 'Sau thời hạn miễn phí, ' + money(policy.fee_policy.daily_vnd) + '/kiện/ngày, tối đa ' + policy.fee_policy.max_billable_days + ' ngày.'}</p>)}
        </details>}
      </ConsignmentEstimator>}
      <section className={styles.section} aria-busy={loading}>
        <div className={styles.listHeader}><h2><Package size={19} /> Danh sách đơn ký gửi</h2>
          <form className={styles.filters} onSubmit={event => { event.preventDefault(); changeQuery({ search: search.trim() }); }}>
            <label className={styles.search}><Search size={16} /><input aria-label="Tìm mã đơn" placeholder="Tìm mã đơn, vận đơn, sản phẩm…" value={search} onChange={event => setSearch(event.target.value)} /></label>
            <select aria-label="Trạng thái đơn" value={query.status} onChange={event => changeQuery({ status: event.target.value, search: search.trim() })}><option value="">Tất cả trạng thái</option>{Object.entries(labels).map(([key, label]) => <option value={key} key={key}>{label}</option>)}</select>
            <button type="submit">Tìm kiếm</button>
          </form>
        </div>
        {loading ? <LoadingState /> : !error && (list?.data?.length ? <>
          <div className={styles.tableWrap}><table className={styles.orderTable}><thead><tr><th>Mã đơn</th><th>Ngày tạo</th><th>Trạng thái</th><th>Tiến độ tập kết</th><th>Chi tiết</th></tr></thead><tbody>
            {list.data.map(row => <tr key={row.id}><td data-label="Mã đơn"><strong>{row.order_code}</strong></td><td data-label="Ngày tạo">{date(row.created_at)}</td><td data-label="Trạng thái"><Status order={row} progress={row.progress} /></td><td data-label="Tiến độ tập kết">
              {row.progress?.tracking_total != null && <small>Vận đơn nhận đủ {row.progress.tracking_complete}/{row.progress.tracking_total} · {row.progress.package_total} kiện</small>}
              <Progress value={row.progress} /><TransportSummary transport={row.transport} /></td><td><a className={styles.view} href={routes.consignments + '?order=' + row.id}><Eye size={16} /> Xem đơn</a></td></tr>)}
          </tbody></table></div>
          <footer className={styles.split}><p>Hiển thị {list.from ?? 1}–{list.to ?? list.data.length} trên {list.total ?? list.data.length} đơn</p>
            {list.last_page > 1 && <nav className={styles.actions} aria-label="Phân trang đơn ký gửi"><button type="button" disabled={list.current_page <= 1} onClick={() => changeQuery({ page: list.current_page - 1 })}>Trước</button><span>Trang {list.current_page}/{list.last_page}</span><button type="button" disabled={list.current_page >= list.last_page} onClick={() => changeQuery({ page: list.current_page + 1 })}>Sau</button></nav>}
          </footer>
        </> : <p>Chưa có đơn ký gửi phù hợp.</p>)}
      </section>
    </>}
  </div>;
}

function Detail({ pickup, detail, onRefresh, copy, onError, routes }) {
  const { order, readiness, progress, delivery_address: delivery } = detail;
  const assembly = progress || {};
  const trial = detail.declaration?.warehouse_snapshot?.pilot === true;
  const support = routes.support || routes.help;
  const showNote = !trial && readiness.reasons?.length > 0;
  const declarations = detail.declared_items || [];
  const services = (detail.services || []).filter(service => service.status !== 'cancelled');
  const fees = services.flatMap(service => service.tasks || []).filter(task => task.status === 'completed' && task.amount_vnd != null);
  const freight = detail.shipping_deposit?.shipping_policy_snapshot?.shipping_total_vnd;
  const estimate = detail.freight_preview?.status === 'estimated' ? detail.freight_preview.quote.shipping_total_vnd : null;

  return <>
    <section className={styles.section}><h2><Boxes size={19} /> Tổng quan đơn ký gửi</h2>
      <Stats rows={[[Boxes, 'Vận đơn đã nhận đủ', progress ? assembly.tracking_complete + '/' + assembly.tracking_total : null, 'blue'], [Inbox, 'Kiện thực nhận', assembly.package_total, 'amber'], [Package, 'Sản phẩm xác minh', progress ? assembly.verified_quantity + '/' + assembly.declared_quantity : null, 'purple'], [CheckCircle2, 'Kiện đã xử lý xong', progress ? assembly.package_complete + '/' + assembly.package_total : null, 'green']]} />
      <div className={styles.overview}><Progress value={progress} /><span className={styles.badge} data-tone={assembly.processed ? 'green' : 'blue'}>{progressLabels[assembly.status] || 'Đang cập nhật'}</span></div>
      <dl className={styles.facts}>
        {['CNY', 'VND'].map(currency => <div key={currency}><dt>Tổng giá trị khai báo {currency}</dt>
          <dd>{declarationAmount(detail.declared_totals?.find(row => row.currency === currency)?.amount, currency)}
            {declarations.some(row => row['total_' + currency.toLowerCase()] == null)
              && declarations.some(row => row['total_' + currency.toLowerCase()] != null) && ' · Khai một phần'}</dd></div>)}
        <div><dt>Tiền hàng phải thu</dt><dd>0 đ</dd></div>
        <div><dt>Phí dịch vụ gia tăng</dt><dd>{fees.length ? money(fees.reduce((total, task) => total + Number(task.amount_vnd), 0))
          : services.length ? 'Chưa chốt' : 'Không đăng ký'}</dd></div>
        <div><dt>Cước vận chuyển</dt><dd>{freight != null ? money(freight) : estimate != null ? money(estimate) + ' (dự kiến)' : 'Chưa chốt'}</dd></div>
      </dl>
      {pickup.payment}
      {detail.deposit_required === false && !detail.finance_hold && <p className={styles.notice}>
        Quý khách thanh toán phí vận chuyển và dịch vụ khi hàng về kho Việt Nam.
      </p>}
      {trial && <p className={styles.notice}>Đã lưu đơn thử · không gửi hàng. Đơn trong phạm vi này chưa mở thu phí.</p>}
    </section>
    {pickup.cards}
    <ConsignmentFeeConfirmation proposals={detail.fee_consents}
      onRefresh={async () => onRefresh(await getConsignment(order.id))} />
    <ServiceCard key={order.id} services={detail.services} packages={detail.transport?.packages} assembly={assembly} measurements={detail.measurements}
      onAccepted={(id, updated) => onRefresh(current => ({ ...current, services: current.services.map(row =>
        row.id === id ? { ...row, tasks: row.tasks.map(item => item.id === updated.id ? updated : item) } : row) }))} />

    <div className={styles.pair}>
      <section className={styles.section}><h2><Truck size={19} /> Kho và vận chuyển</h2><dl className={styles.facts}>
        {[['Kho Trung Quốc', detail.shipping?.cn], ['Tuyến vận chuyển', detail.shipping?.route], ['Phương thức', detail.shipping?.service], ['Kho Việt Nam', detail.shipping?.vn]].map(([key, value]) => <div key={key}><dt>{key}</dt><dd>{value || '—'}</dd></div>)}
      </dl></section>
      <section className={styles.section}><h2><MapPin size={19} /> Địa chỉ nhận hàng tại Việt Nam</h2>
        {delivery ? <><strong>{delivery.receiver_name} · {delivery.receiver_phone}</strong><p>{delivery.full_address}</p></> : <p>Chưa có địa chỉ nhận hàng.</p>}
        {support && <a href={support}>Liên hệ hỗ trợ để cập nhật</a>}
      </section>
    </div>
    <div className={styles.pair}>
      <TransportParcels transport={detail.transport} trackingUrl={routes.tracking} />
      <OrderImportTax tax={detail.import_tax} paymentUrl={routes.payments || routes.orderPayments} />
    </div>
    <section className={styles.section}><h2><ClipboardList size={19} /> Tiến độ tiếp nhận</h2>
      <div className={styles.tableWrap}><table><thead><tr><th>Sản phẩm</th><th>Khai báo</th><th>Đã xác minh</th><th>Trạng thái</th></tr></thead><tbody>
        {readiness.items.map(item => <tr key={item.id}><td>{item.name}</td><td>{item.expected}</td><td>{item.verified}</td><td>{item.verified > item.expected ? 'Đang đối chiếu hàng thừa' : item.verified === item.expected ? 'Nhận đủ' : item.verified ? 'Nhận thiếu' : 'Chờ xác minh'}</td></tr>)}
      </tbody></table></div>
      {showNote && <ul className={styles.notice}>{readiness.reasons.map(reason => <li key={reason}>{reason}</li>)}</ul>}
    </section>
    <div className={styles.pair}>
      <section className={styles.section}><h2><Package size={19} /> Thông tin khai báo</h2>
        {order.items?.map(item => {
          const declared = detail.declared_items?.find(row => row.order_item_id === item.id);
          const trackings = declared?.declared_trackings?.length ? declared.declared_trackings : (detail.trackings || []).flatMap(row =>
            (row.tracking_items || []).filter(link => link.order_item_id === item.id).map(link => ({ code: row.tracking_number, quantity: link.quantity })));
          const photo = declared?.has_image && consignmentProductImageUrl(order.id, item.id);
          return <article key={item.id} className={styles.product}>
            {photo ? <img width="76" height="76" src={photo} alt={'Ảnh chính của ' + item.product_name} /> : <span className={styles.statIcon}><Package size={24} /></span>}
            <div><strong>{item.product_name}</strong>
              {item.product_link && /^https?:\/\//i.test(item.product_link) && <p><a href={item.product_link} target="_blank" rel="noreferrer">Mở liên kết sản phẩm</a></p>}
              <p>{[item.seller, declared?.category, declared?.sku && 'SKU ' + declared.sku, item.color, item.size, 'SL ' + item.quantity].filter(Boolean).join(' · ')}</p>
              {declared && <>
                <p>Đơn giá: {declarationAmount(declared.unit_cny, 'CNY')} / {declarationAmount(declared.unit_vnd, 'VND')}</p>
                <p>Thành tiền: {declarationAmount(declared.total_cny, 'CNY')} / {declarationAmount(declared.total_vnd, 'VND')}</p>
                {declared.declared_currency === 'USD' && <p>Giá trị lịch sử: {declarationAmount(declared.declared_value, 'USD')}</p>}
              </>}
              {trackings.map(row => <p key={row.code}>Mã vận đơn {row.code} · {row.quantity} sản phẩm</p>)}
            </div>
          </article>;
        })}
      </section>
      <ConsignmentManagement section="tracking" detail={detail} onRefresh={onRefresh} onCopy={copy} supportUrl={support} readOnly={trial} />
    </div>
    <ConsignmentVndSupplement key={order.id} detail={detail} onRefresh={onRefresh} support={support} />
    <Registration key={"register-"+order.id} orderId={order.id} options={detail.value_added_options}
      onRegistered={() => void getConsignment(order.id).then(onRefresh).catch(reason => onError(reason.message))} />
    <ConsignmentManagement section="storage" detail={detail} onRefresh={onRefresh} />
    <section className={styles.section}><h2><Scale size={19} /> Lịch sử cân đo</h2>
      {(() => {
        const stored = detail.measurements || [];
        const intake = (assembly.packages || []).filter(parcel => parcel.intake?.weight_kg && !stored.some(row => row.cn_package_id === parcel.id && row.stage === 'initial'))
          .map(parcel => ({ ...parcel.intake, id: 'intake-' + parcel.id, stage: 'initial', cn_package_id: parcel.id, measured_at: parcel.received_at }));
        const rows = [...intake, ...stored];
        return rows.length ? <div className={styles.tableWrap}><table><thead><tr><th>Kiện / Giai đoạn</th><th>Khối lượng</th><th>Dài × rộng × cao</th><th>Thể tích</th><th>Tính cước</th><th>Thời điểm</th></tr></thead><tbody>{rows.map(row => <tr key={row.id}>
          <td>#{row.cn_package_id} · {({ initial: 'Nhập kho', before_service: 'Trước gia cố', after_shock: 'Sau bọc chống sốc', after_wood: 'Sau đóng gỗ', final: 'Thông số cuối' })[row.stage]}</td>
          <td>{valueOf(row.weight_kg, 'kg')}</td><td>{[row.length_cm, row.width_cm, row.height_cm].every(value => value != null) ? [row.length_cm, row.width_cm, row.height_cm].map(number).join(' × ') + ' cm' : '—'}</td>
          <td>{valueOf(row.volume_m3, 'm³')}</td><td>{valueOf(row.chargeable_kg, 'kg')}</td><td>{date(row.measured_at)}</td>
        </tr>)}</tbody></table></div> : <p>Chưa có kết quả cân đo.</p>;
      })()}
    </section>
    <ConsignmentManagement section="finance" detail={detail} onRefresh={onRefresh} />
    {!detail.shipping_deposit?.shipping_policy_snapshot && <section className={styles.section}><h2>Cước vận chuyển</h2>
      {detail.freight_preview?.status === 'estimated' ? <><p>{money(detail.freight_preview.quote.shipping_total_vnd)}</p>
        {detail.freight_preview.quote.packages.map(row => <p key={row.cn_package_id}>Kiện #{row.cn_package_id} · {row.measurement_stage} · {number(row.chargeable_kg)} kg · {money(row.shipping_fee_vnd)}</p>)}
        <p>{detail.freight_preview.notice}</p></> : <p>{detail.freight_preview?.reason || 'Chưa xác định.'}</p>}
    </section>}
    {!!detail.settlement_vouchers?.length && <section className={styles.section}><h2>Thanh toán đơn hàng</h2>{detail.settlement_vouchers.map(voucher => <p key={voucher.id}><a href={'/tai-khoan/thanh-toan-don?voucher=' + voucher.id}>{voucher.voucher_code}</a> · Tổng {money(voucher.total_amount)} · Đã thanh toán {money(voucher.paid_amount)} · Còn phải thanh toán {money(voucher.remaining_amount)}</p>)}</section>}
  </>;
}
