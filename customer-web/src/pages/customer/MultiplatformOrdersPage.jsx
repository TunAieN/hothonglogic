import { TransportSummary } from "./CustomerCustoms.jsx";
import { useCallback, useEffect, useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { CalendarDays, ChevronLeft, ChevronRight, Clock3, Eye, Filter, LoaderCircle, Plus, Search, ShoppingBag, ShoppingCart, Truck } from 'lucide-react';
import { getCustomerOrders, getSelfCancellation } from '../../api/customerPortal.js';
import { EmptyState, LoadingState, StatusBadge } from '../../components/customer/PortalComponents.jsx';
import ProductThumbnail from '../../components/customer/ProductThumbnail.jsx';
import { formatDateTime, orderStatusMap } from '../../utils/customerFormatters.js';
import { itemVariant, orderCny, orderPlatform, orderPlatforms, orderVnd, platformLabels } from './orderMultiplatformPresentation.js';
import OrderQuickView from './OrderQuickView.jsx';
import OrderListCancellation from './OrderListCancellation.jsx';
import s from './MultiplatformOrdersPage.module.css';
export { OrderQuickView };

const errorText = (error) => error?.message || 'Không thể tải đơn hàng. Vui lòng thử lại.';
function SourceBadge({ platform }) { return <span className={s.badge} data-platform={platform}>{platformLabels[platform] || platformLabels.unknown}</span>; }
function ProductName({ name, metadata }) {
  const id = useId();
  const trigger = useRef(null);
  const tooltip = useRef(null);
  const closeTimer = useRef(null);
  const [position, setPosition] = useState(null);
  const cancelClose = () => clearTimeout(closeTimer.current);
  const show = () => {
    cancelClose();
    const rect = trigger.current.getBoundingClientRect();
    const width = Math.min(360, window.innerWidth - 24);
    const below = window.innerHeight - rect.bottom >= Math.min(280, window.innerHeight / 2) + 16;
    setPosition({ left: Math.max(12, Math.min(rect.left, window.innerWidth - width - 12)),
      ...(below ? { top: rect.bottom + 8 } : { bottom: window.innerHeight - rect.top + 8 }) });
  };
  const hideSoon = () => {
    cancelClose();
    closeTimer.current = setTimeout(() => setPosition(null), 120);
  };
  useEffect(() => () => clearTimeout(closeTimer.current), []);
  useEffect(() => {
    if (!position) return;
    const dismiss = (event) => {
      if (!trigger.current?.contains(event.target) && !tooltip.current?.contains(event.target)) setPosition(null);
    };
    const onKey = (event) => { if (event.key === 'Escape') setPosition(null); };
    const onResize = () => setPosition(null);
    const onScroll = (event) => { if (!tooltip.current?.contains(event.target)) setPosition(null); };
    document.addEventListener('pointerdown', dismiss);
    document.addEventListener('keydown', onKey);
    document.addEventListener('scroll', onScroll, true);
    window.addEventListener('resize', onResize);
    return () => {
      document.removeEventListener('pointerdown', dismiss);
      document.removeEventListener('keydown', onKey);
      document.removeEventListener('scroll', onScroll, true);
      window.removeEventListener('resize', onResize);
    };
  }, [position]);
  return <><button ref={trigger} type="button" className={s.productName} aria-label={`Xem đầy đủ tên sản phẩm: ${name}`}
    aria-describedby={position ? id : undefined} aria-expanded={Boolean(position)}
    onMouseEnter={show} onMouseLeave={hideSoon} onFocus={show} onBlur={() => setPosition(null)}
    onClick={show}>{name}</button>{position && createPortal(<div ref={tooltip} id={id} role="tooltip" className={s.productTooltip}
      style={position} onMouseEnter={cancelClose} onMouseLeave={hideSoon}><strong>{name}</strong>{metadata && <small>{metadata}</small>}</div>, document.body)}</>;
}
function ProductPreview({ order }) {
  const first = order.items?.[0];
  const platform = orderPlatform(order);
  const metadata = platform === '1688' ? `${order.item_count ?? order.items.length} dòng sản phẩm/SKU` : platform === 'mixed' ? orderPlatforms(order).filter((p) => p !== 'unknown').map((p) => platformLabels[p]).join(' · ') : first && itemVariant(first);
  return <div className={s.product}><ProductThumbnail src={first?.product_image} alt={first?.product_name || 'Sản phẩm'} size="small" /><div><ProductName name={first?.product_name || 'Chưa có tên sản phẩm'} metadata={metadata} /><div className={s.productMeta}><SourceBadge platform={platform} /><small title={metadata}>{metadata}</small></div>{orderPlatforms(order).includes('unknown') && platform !== 'unknown' && <small>Có dòng chưa rõ nguồn</small>}</div></div>;
}

function RequestCode({ code }) {
  return String(code ?? '').split(/(?<=-)/).flatMap((part) => part.match(/.{1,8}/g) || []).map((part, index) => <span key={index}>{index > 0 && <wbr />}{part}</span>);
}

function Amount({ value }) {
  return <strong className={/^-?\d/.test(value) ? s.amount : undefined}>{value}</strong>;
}

const emptyFilters = { search: '', status: '', created_from: '', created_to: '' };
const knownCancellation = value => value && typeof value.can_self_cancel === 'boolean' && typeof value.can_request === 'boolean';
export default function MultiplatformOrdersPage({ routes }) {
  const [result, setResult] = useState(null);
  const [draft, setDraft] = useState(emptyFilters);
  const [filters, setFilters] = useState(emptyFilters);
  const [platform, setPlatform] = useState('');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(10);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [retry, setRetry] = useState(0);
  const [selected, setSelected] = useState(null);
  const [cancellation, setCancellation] = useState(null);
  const [eligibilityState, setEligibilityState] = useState(null);
  const eligibilities = eligibilityState?.source === result ? eligibilityState.values : {};
  const setEligibilities = update => setEligibilityState(current => ({ source: result, values: update(current?.source === result ? current.values : {}) }));
  const [notice, setNotice] = useState('');
  const [checkingOrder, setCheckingOrder] = useState(null);
  const checking = useRef(false);
  const close = useCallback(() => setSelected(null), []);
  const closeCancellation = useCallback(() => setCancellation(null), []);
  useEffect(() => {
    let active = true;
    const timer = setTimeout(() => {
      setLoading(true); setError('');
      getCustomerOrders({ ...filters, platform, page, per_page: perPage }).then((value) => { if (active) setResult(value); }).catch((reason) => { if (active) setError(errorText(reason)); }).finally(() => { if (active) setLoading(false); });
    }, 180);
    return () => { active = false; clearTimeout(timer); };
  }, [filters, platform, page, perPage, retry]);
  const orders = result?.orders || [];
  const statistics = result?.statistics;
  const total = result?.pagination?.total ?? 0;
  const lastPage = result?.pagination?.last_page || 1;
  const statusCount = (keys) => statistics?.by_status ? keys.reduce((n, key) => n + Number(statistics.by_status[key] || 0), 0) : '—';
  const stats = [['Tổng đơn hàng', statistics?.total ?? '—', ShoppingBag, 'all', 'Tất cả yêu cầu'], ['Đang xử lý', statusCount(['pending', 'processing', 'awaiting_deposit', 'deposited', 'awaiting_tracking']), Clock3, 'processing', 'Tiếp nhận và xử lý'], ['Đang mua hàng', statusCount(['purchasing']), ShoppingCart, 'purchase', 'Đặt mua tại Trung Quốc'], ['Đang vận chuyển', statusCount(['shipping', 'in_transit', 'shipped', 'receiving', 'waiting_cn_warehouse']), Truck, 'shipping', 'Theo dõi kiện hàng']];
  const chips = ['', '1688', 'taobao', 'tmall', ...(result?.platform_counts?.mixed > 0 || platform === 'mixed' ? ['mixed'] : [])];
  const detail = (order) => <button className={s.detailButton} type="button" onClick={() => setSelected(order.id)} aria-label={`Chi tiết ${order.order_code}`}><Eye size={14} />Chi tiết</button>;
  const openCancellation = async order => {
    if (checking.current) return;
    checking.current = true; setCheckingOrder(order.id);
    try {
      const value = await getSelfCancellation(order.id);
      if (!knownCancellation(value)) throw new Error('Chưa có kết quả kiểm tra hợp lệ.');
      setEligibilities(current => ({ ...current, [order.id]: value }));
      if (value.existing_case) setNotice(<>Hồ sơ hỗ trợ đang mở: <a href={`${routes.support}?case=${value.existing_case.id}`}>{value.existing_case.code}</a></>);
      else setCancellation({ order, eligibility: value, supportRequested: !value.can_self_cancel && !(eligibilities[order.id] || order.self_cancellation)?.can_self_cancel });
    } catch { setNotice('Chưa kiểm tra được điều kiện hủy. Vui lòng thử lại.'); }
    finally { checking.current = false; setCheckingOrder(null); }
  };
  const actions = order => {
    const snapshot = eligibilities[order.id] || order.self_cancellation;
    const eligibility = knownCancellation(snapshot) ? snapshot : null;
    const label = eligibility?.can_self_cancel ? 'Hủy đơn' : eligibility?.can_request ? 'Yêu cầu hủy' : 'Kiểm tra điều kiện';
    return <div className={s.rowActions}>{detail(order)}{!['cancelled', 'completed', 'delivered'].includes(order.status) &&
      (!eligibility || eligibility.can_self_cancel || eligibility.can_request) && <button type="button" className={s.cancelButton}
        disabled={checkingOrder !== null} aria-label={`${label} ${order.order_code}`} onClick={() => openCancellation(order)}>
        {checkingOrder === order.id ? <><LoaderCircle size={12} />Đang kiểm tra…</> : label}</button>}</div>;
  };
  const cancelled = record => {
    setResult(current => {
      const previous = current.orders.find(order => order.id === record.id);
      const counts = current.statistics?.by_status;
      return { ...current, orders: current.orders.map(order => order.id === record.id ? { ...order, ...record } : order),
        statistics: counts && previous && previous.status !== 'cancelled' ? { ...current.statistics, by_status: { ...counts, [previous.status]: Math.max(0, Number(counts[previous.status] || 0) - 1), cancelled: Number(counts.cancelled || 0) + 1 } } : current.statistics };
    });
    setCancellation(null); setNotice(`Đã hủy đơn hàng thành công · ${record.order_code || orders.find(order => order.id === record.id)?.order_code || ''}`); setRetry(value => value + 1);
  };
  return <div className={s.page}><header className={s.heading}><div><span className={s.headingIcon}><ShoppingBag /></span><div><h1>Đơn hàng mua hộ</h1><p>Theo dõi đơn từ 1688, Taobao và Tmall trên cùng một trang.</p></div></div>{routes.createOrder && <a className={s.primary} href={routes.createOrder}><Plus size={16} />Tạo yêu cầu mua hộ</a>}</header>
    <div className={s.stats}>{stats.map(([label, value, Icon, tone, hint]) => <article key={label} data-tone={tone}><div><small>{label}</small><strong>{value}</strong><span>{hint}</span></div><Icon /></article>)}</div>
    {notice && <p role="status" className={s.actionNotice}>{notice}</p>}
    <section className={s.listCard} aria-label="Danh sách đơn hàng"><div className={s.listHeading}><h2>Danh sách đơn hàng</h2><small>Theo dõi tất cả các sàn</small></div><div className={s.platforms} aria-label="Lọc sàn">{chips.map((key) => <button type="button" key={key} aria-pressed={platform === key} onClick={() => { setPlatform(key); setPage(1); }}><span data-platform={key} />{key ? key === 'mixed' ? 'Đa sàn' : key === '1688' ? '1688' : platformLabels[key] : 'Tất cả'}{' '}{(key ? result?.platform_counts?.[key] : statistics?.total) != null && <small title="Tổng số yêu cầu của tài khoản có nguồn này; đơn đa sàn được tính ở từng sàn">{key ? result.platform_counts[key] : statistics.total}</small>}</button>)}</div>
      <form className={s.filters} onSubmit={(e) => { e.preventDefault(); setFilters({ ...draft, search: draft.search.trim() }); setPage(1); }}><label className={s.search}><Search size={17} /><input aria-label="Tìm kiếm đơn hàng" placeholder="Tìm mã yêu cầu, tên hoặc link sản phẩm..." value={draft.search} onChange={(e) => setDraft({ ...draft, search: e.target.value })} /></label><label><span className={s.srOnly}>Trạng thái</span><select aria-label="Lọc trạng thái" value={draft.status} onChange={(e) => setDraft({ ...draft, status: e.target.value })}><option value="">Tất cả trạng thái</option>{Object.entries(orderStatusMap).map(([key, value]) => <option key={key} value={key}>{value.label}</option>)}</select></label><div className={s.dates}><CalendarDays size={15} /><input aria-label="Từ ngày" type="date" value={draft.created_from} onChange={(e) => { const value = e.target.value; setDraft({ ...draft, created_from: value, created_to: draft.created_to && value > draft.created_to ? '' : draft.created_to }); }} /><span>–</span><input aria-label="Đến ngày" type="date" min={draft.created_from || undefined} value={draft.created_to} onChange={(e) => setDraft({ ...draft, created_to: e.target.value })} /></div><button className={s.outline} type="submit"><Filter size={14} />Lọc</button><button className={s.reset} type="button" onClick={() => { setDraft(emptyFilters); setFilters(emptyFilters); setPlatform(''); setPage(1); }}>Xóa bộ lọc</button></form>
      {loading && result && <div className={s.refresh} role="status"><LoaderCircle size={14} />Đang cập nhật danh sách…</div>}
      {error && <div className={s.error}><p role="alert">{error}</p><button className={s.outline} onClick={() => setRetry((v) => v + 1)}>Thử lại</button></div>}{loading && !result ? <LoadingState /> : <div aria-busy={loading}>{orders.length ? <><div className={s.tableWrap}><table className={s.table}><colgroup>{Array.from({ length: 7 }, (_, index) => <col key={index} />)}</colgroup><thead><tr><th>Mã yêu cầu</th><th>Sản phẩm / Nguồn hàng</th><th>Số lượng</th><th>Tổng CNY</th><th>Tổng VND</th><th>Trạng thái</th><th>Thao tác</th></tr></thead><tbody>{orders.map((order) => <tr key={order.id}><td><a className={s.orderCode} title={order.order_code} aria-label={order.order_code} href={`${routes.orderDetail}?id=${encodeURIComponent(order.id)}`}><RequestCode code={order.order_code} /></a><small>Tạo: {formatDateTime(order.created_at)}</small></td><td><ProductPreview order={order} /></td><td><strong>{order.quantity}</strong><small>{order.item_count} dòng</small></td><td><Amount value={orderCny(order)} /><small>{order.creation_source === 'customer_portal' ? 'Tham khảo' : 'Ghi nhận'}</small></td><td><Amount value={orderVnd(order)} /></td><td><StatusBadge status={order.status} /><TransportSummary transport={order.transport} /><small title="Cập nhật gần nhất">{formatDateTime(order.updated_at)}</small></td><td>{actions(order)}</td></tr>)}</tbody></table></div>
      <div className={s.mobileList}>{orders.map((order) => <article className={s.mobileCard} key={order.id}><header><a className={s.orderCode} title={order.order_code} aria-label={order.order_code} href={`${routes.orderDetail}?id=${encodeURIComponent(order.id)}`}><RequestCode code={order.order_code} /></a><StatusBadge status={order.status} /></header><TransportSummary transport={order.transport} /><ProductPreview order={order} /><dl><div><dt>Số lượng</dt><dd>{order.quantity} · {order.item_count} dòng</dd></div><div><dt>Tổng CNY</dt><dd>{orderCny(order)}</dd></div><div><dt>Tổng VND</dt><dd>{orderVnd(order)}</dd></div></dl><footer><small>Cập nhật {formatDateTime(order.updated_at)}</small>{actions(order)}</footer></article>)}</div></> : <EmptyState title={Object.values(filters).some(Boolean) || platform ? 'Không có đơn phù hợp bộ lọc' : 'Bạn chưa có đơn hàng mua hộ'} description="Đơn mua hộ của tài khoản sẽ xuất hiện tại đây." />}</div>}
      {!error && total > 0 && <footer className={s.pagination}><span>Hiển thị {Math.min((page - 1) * perPage + 1, total)}–{Math.min(page * perPage, total)} trên {total} yêu cầu</span><div><button disabled={loading || page <= 1} aria-label="Trang trước" onClick={() => setPage((v) => v - 1)}><ChevronLeft size={15} /></button>{Array.from({ length: Math.min(5, lastPage) }, (_, i) => Math.max(1, Math.min(page - 2, lastPage - 4)) + i).map((p) => <button key={p} aria-label={`Trang ${p}`} aria-current={page === p ? 'page' : undefined} disabled={loading} onClick={() => setPage(p)}>{p}</button>)}<button disabled={loading || page >= lastPage} aria-label="Trang sau" onClick={() => setPage((v) => v + 1)}><ChevronRight size={15} /></button><select aria-label="Số đơn mỗi trang" value={perPage} onChange={(e) => { setPerPage(Number(e.target.value)); setPage(1); }}><option value="10">10 / trang</option><option value="20">20 / trang</option><option value="50">50 / trang</option></select></div></footer>}
    </section>{selected != null && <OrderQuickView key={selected} id={selected} routes={routes} onClose={close} />}
    {cancellation && <OrderListCancellation key={cancellation.order.id} {...cancellation} routes={routes} onClose={closeCancellation} onCancelled={cancelled}
      onEligibility={(id, value) => setEligibilities(current => ({ ...current, [id]: value }))}
      onCaseCreated={record => { setCancellation(null); setNotice(<>Hồ sơ hỗ trợ: <a href={`${routes.support}?case=${record.id}`}>{record.code || record.id}</a></>); }} />}
  </div>;
}
