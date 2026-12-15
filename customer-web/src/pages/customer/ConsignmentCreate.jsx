import { useEffect, useRef, useState } from 'react';
import { Box, ClipboardList, Copy, ImagePlus, Layers, MapPin, Package, Plus, Send, ShieldCheck, Trash2, X } from 'lucide-react';
import { createConsignment, getConsignmentOptions } from '../../api/customerPortal.js';
import { LoadingState } from '../../components/customer/PortalComponents.jsx';
import ServicePriceSummary from '../../components/customer/ServicePriceSummary.jsx';
import ConsignmentEstimator from './ConsignmentEstimator.jsx';
import ConsignmentDeliveryAddress from './ConsignmentDeliveryAddress.jsx';
import { useCustomerAddressBook } from '../../components/customer/useCustomerAddressBook.js';
import styles from './ConsignmentCreate.module.css';

const blank = () => ({
  id: crypto.randomUUID(), product_name: '', product_link: '', seller: '', category: '', color: '', size: '', sku: '',
  quantity: '1', declared_value: '', declared_currency: 'CNY', codes: [{ code: '', quantity: '' }],
  services: [], image: null, collapsed: false,
});
const fileTypes = ['image/jpeg', 'image/png', 'image/webp'];
const terms = [
  'Bạn tự mua và thanh toán tiền hàng với nhà cung cấp. Giá trị khai báo là tổng giá trị của dòng hàng để đối chiếu, không phải tiền hàng VietTrung Order thu.',
  'Bạn chịu trách nhiệm khai báo đúng hàng hóa, số lượng, mã vận đơn và phân bổ từng kiện theo thông tin nhà vận chuyển.',
  'Đơn vận chuyển chờ nhận đủ hàng, hoàn tất dịch vụ đã đăng ký và cân đo trước khi lập cọc. Phí dịch vụ được xác định theo biểu phí đã xác nhận và công việc thực tế.',
];
const icons = { WOOD_PACKING: Box, SHOCK_PROTECTION: ShieldCheck };
const asMessage = value => Array.isArray(value) ? value[0] : value;

function ProductPhoto({ item, onChange, error, onError }) {
  const input = useRef(null);
  const preview = useRef(null);
  useEffect(() => {
    if (!item.image || !preview.current) return;
    const url = URL.createObjectURL(item.image);
    preview.current.src = url;
    return () => URL.revokeObjectURL(url);
  }, [item.image]);

  return <div className={styles.photo}>
    <input ref={input} type="file" accept={fileTypes.join(',')} hidden aria-label="Ảnh chính" onChange={event => {
      const file = event.target.files?.[0];
      event.target.value = '';
      if (!file) return;
      if (!fileTypes.includes(file.type) || file.size > 2 * 1024 * 1024) {
        onError('Chọn ảnh JPG, PNG hoặc WebP tối đa 2 MB.');
        return;
      }
      onError('');
      onChange(file);
    }} />
    {item.image ? <div className={styles.photoPreview}>
      <img ref={preview} alt="Xem trước ảnh chính" />
      <button type="button" className={styles.clearPhoto} aria-label="Xóa ảnh" onClick={() => { onError(''); onChange(null); }}><X size={15} /></button>
      <button type="button" onClick={() => input.current?.click()}><ImagePlus size={16} /> Thay ảnh</button>
    </div> : <button type="button" className={styles.addPhoto} onClick={() => input.current?.click()}><ImagePlus size={22} /> Tải ảnh chính</button>}
    {error && <small className={styles.fieldError}>{error}</small>}
  </div>;
}

export default function ConsignmentCreate({ routes }) {
  const [options, setOptions] = useState(null);
  const addressBook = useCustomerAddressBook(Boolean(options));
  const [deliveryChoice, setDeliveryChoice] = useState(null);
  const delivery = deliveryChoice == null
    ? (addressBook.addresses.find(row => row.is_default) ?? addressBook.addresses[0])
    : addressBook.addresses.find(row => row.id === deliveryChoice);
  const [loadError, setLoadError] = useState('');
  const [reload, setReload] = useState(0);
  const [items, setItems] = useState(() => [blank()]);
  const [warehouseId, setWarehouseId] = useState('');
  const [routeId, setRouteId] = useState('');
  const [methodId, setMethodId] = useState('');
  const [note, setNote] = useState('');
  const [accepted, setAccepted] = useState(false);
  const [storageAccepted, setStorageAccepted] = useState(false);
  const [reuseArchivedTracking, setReuseArchivedTracking] = useState(false);
  const [sending, setSending] = useState(false);
  const [errors, setErrors] = useState({});
  const [photoErrors, setPhotoErrors] = useState({});
  const [notice, setNotice] = useState('');
  const [dialog, setDialog] = useState('');
  const form = useRef(null);
  const modal = useRef(null);
  const requestIdentity = useRef(null);
  const submitting = useRef(false);

  useEffect(() => {
    let active = true;
    getConsignmentOptions().then(result => { if (active) setOptions(result); })
      .catch(error => { if (active) setLoadError(error.message); });
    return () => { active = false; };
  }, [reload]);
  useEffect(() => {
    if (dialog && !modal.current.open) modal.current.showModal();
  }, [dialog]);

  const fieldError = name => errors[name] ? <small className={styles.fieldError} role="alert">{asMessage(errors[name])}</small> : null;
  const update = (position, change) => {
    setItems(current => current.map((item, index) => index === position ? { ...item, ...change } : item));
    setErrors(current => Object.fromEntries(Object.entries(current).filter(([key]) => !key.startsWith('items.' + position + '.'))));
  };
  const warehouse = options?.warehouses.find(row => String(row.id) === warehouseId);
  const warehouseRoutes = (options?.shipping_options || []).filter(row => String(row.cn_warehouse_id) === warehouseId);
  const routesById = [...new Map(warehouseRoutes.map(row => [row.route_id, row])).values()];
  const methods = warehouseRoutes.filter(row => String(row.route_id) === routeId);
  const selected = methods.find(row => String(row.id) === methodId);
  const address = warehouse?.address;
  const canCopy = Boolean(address?.recipient && address?.phone && address?.address_zh);

  function chooseWarehouse(id) {
    setWarehouseId(id);
    const offerings = options.shipping_options.filter(row => String(row.cn_warehouse_id) === id);
    const routeIds = new Set(offerings.map(row => row.route_id));
    setRouteId(routeIds.size === 1 ? String(offerings[0].route_id) : '');
    setMethodId(offerings.length === 1 ? String(offerings[0].id) : '');
  }

  function showErrors(next) {
    setErrors(next);
    const match = Object.keys(next).find(name => /^items\.\d+\.|^images\.\d+/.test(name));
    const row = match ? Number(match.split('.')[1]) : -1;
    if (row >= 0) setItems(current => current.map((item, index) => index === row ? { ...item, collapsed: false } : item));
    requestAnimationFrame(() => {
      const invalid = form.current?.querySelector('[aria-invalid="true"]');
      const target = invalid || (row >= 0 && form.current?.querySelector('[data-product="' + row + '"]'));
      target?.scrollIntoView?.({ block: 'center' });
      invalid?.focus({ preventScroll: true });
    });
  }

  async function submit(event) {
    event.preventDefault();
    if (submitting.current) return;
    const issues = {};
    if (!warehouse) issues.cn_warehouse_id = 'Chọn kho Trung Quốc.';
    if (!routeId) issues.cross_border_route_id = 'Chọn tuyến vận chuyển.';
    if (!selected) issues.cross_border_service_id = 'Chọn phương thức vận chuyển.';
    if (!delivery?.id) issues.customer_address_id = 'Chọn địa chỉ nhận hàng tại Việt Nam.';
    if (!accepted) issues.accept_terms = 'Bạn cần đồng ý với điều khoản ký gửi.';
    if (options.storage_fee_consent_hash && !storageAccepted) issues.storage_fee_consent_hash = 'Xác nhận chính sách phí lưu kho.';
    items.forEach((item, i) => {
      const path = 'items.' + i + '.';
      if (!item.product_name.trim()) issues[path + 'product_name'] = 'Nhập tên sản phẩm.';
      if (!Number.isInteger(Number(item.quantity)) || +item.quantity < 1 || +item.quantity > 100000) issues[path + 'quantity'] = 'Nhập số nguyên từ 1 đến 100.000.';
      if (item.product_link && !/^https?:\/\/\S+$/i.test(item.product_link)) issues[path + 'product_link'] = 'Nhập liên kết HTTP hoặc HTTPS hợp lệ.';
      if (item.declared_value && !/^\d{1,13}(?:\.\d{1,4})?$/.test(item.declared_value)) issues[path + 'declared_value'] = 'Nhập giá trị không âm, tối đa 4 chữ số thập phân.';
      const codes = item.codes.map(row => row.code.trim().toUpperCase());
      if (codes.some(code => !code || code.length > 100 || /\s/u.test(code))) issues[path + 'trackings'] = 'Nhập mã vận đơn hợp lệ cho tất cả các kiện.';
      else if (new Set(codes).size !== codes.length) issues[path + 'trackings'] = 'Mỗi mã chỉ xuất hiện một lần trong cùng sản phẩm.';
      else if (codes.length > 1 && (item.codes.some(row => !Number.isInteger(+row.quantity) || +row.quantity < 1)
        || item.codes.reduce((sum, row) => sum + Number(row.quantity), 0) !== Number(item.quantity))) issues[path + 'trackings'] = 'Tổng số lượng phân bổ phải bằng số lượng sản phẩm.';
    });
    const images = items.map(item => item.image);
    if (images.reduce((total, image) => total + (image?.size || 0), 0) > 6 * 1024 * 1024) issues.images = 'Tổng dung lượng ảnh tối đa 6 MB.';
    if (Object.keys(issues).length) {
      showErrors(issues);
      return;
    }
    const data = {
      cn_warehouse_id: Number(warehouseId), cross_border_route_id: selected.route_id, cross_border_service_id: selected.id,
      customer_address_id: Number(delivery.id),
      accept_terms: true, terms_version: 'consignment-v1',
      consent_evidence: 'Khách đã đọc và đồng ý với điều khoản ký gửi khi khai báo hàng hóa.',
      ...(options.finance_hold && reuseArchivedTracking ? { reuse_archived_tracking: true } : {}),
      note, ...(storageAccepted && options.storage_fee_consent_hash ? { storage_fee_consent_hash: options.storage_fee_consent_hash } : {}),
      items: items.map(item => ({
        product_name: item.product_name.trim(), product_link: item.product_link.trim(),
        seller: item.seller, category: item.category, size: item.size, sku: item.sku, color: item.color,
        quantity: Number(item.quantity), declared_value: item.declared_value || null, declared_currency: item.declared_currency,
        trackings: item.codes.map(row => ({
          code: row.code.trim(), quantity: Number(item.codes.length === 1 ? item.quantity : row.quantity),
        })),
      })),
      services: options.services.flatMap(service => {
        const positions = items.flatMap((item, i) => item.services.includes(service.service_id) ? [i] : []);
        return positions.length ? [{
          service_id: service.service_id, rate_card_id: service.rate_card_id, scope: 'items', item_ids: [], item_positions: positions,
          consent_evidence: 'Khách chọn ' + service.name + ' theo biểu phí phiên bản ' + service.version + '.',
        }] : [];
      }),
    };
    const fingerprint = JSON.stringify(data);
    if (requestIdentity.current?.fingerprint !== fingerprint || images.some((file, i) => requestIdentity.current.images[i] !== file)) {
      requestIdentity.current = { fingerprint, images, key: crypto.randomUUID() };
    }
    submitting.current = true;
    setSending(true);
    setErrors({});
    setNotice('');
    try {
      const result = await createConsignment({ ...data, idempotency_key: requestIdentity.current.key }, images);
      window.location.assign(routes.consignments + '?order=' + result.order.id);
    } catch (error) {
      showErrors(error.errors || {});
      setNotice(error.status === 413 ? 'Ảnh vượt giới hạn tải lên. Vui lòng giảm dung lượng ảnh.' : error.message);
    } finally {
      setSending(false);
      submitting.current = false;
    }
  }

  return <main className={styles.page}>
    <header className={styles.title}><span><Package size={27} /></span><div><h1>Tạo đơn ký gửi</h1><p>Khai báo hàng hóa và đăng ký vận chuyển từ Trung Quốc về Việt Nam.</p></div></header>
    {loadError ? <div role="alert" className={styles.alert}>{loadError} <button type="button" onClick={() => { setLoadError(''); setReload(count => count + 1); }}>Tải lại</button></div>
      : !options ? <LoadingState /> : <form ref={form} onSubmit={submit} noValidate>
      <fieldset className={styles.formFields} disabled={sending}>
        <section className={styles.card}>
          <h2><MapPin size={21} /> Thông tin kho & vận chuyển</h2>
          <div className={styles.transport}>
            <label>Kho Trung Quốc <b>*</b><select aria-required="true" aria-invalid={!!errors.cn_warehouse_id} value={warehouseId} onChange={event => chooseWarehouse(event.target.value)}><option value="">Chọn kho</option>{options.warehouses.map(row => <option key={row.id} value={row.id}>{row.name}</option>)}</select>{fieldError('cn_warehouse_id')}</label>
            <label>Tuyến vận chuyển <b>*</b><select aria-required="true" aria-invalid={!!errors.cross_border_route_id} value={routeId} disabled={!warehouseId || routesById.length === 1} onChange={event => {
              setRouteId(event.target.value);
              const available = warehouseRoutes.filter(row => String(row.route_id) === event.target.value);
              setMethodId(available.length === 1 ? String(available[0].id) : '');
            }}><option value="">Chọn tuyến</option>{routesById.map(row => <option key={row.route_id} value={row.route_id}>{row.route_name}</option>)}</select>{fieldError('cross_border_route_id')}</label>
            <label>Phương thức vận chuyển <b>*</b><select aria-required="true" aria-invalid={!!errors.cross_border_service_id} value={methodId} disabled={!routeId || methods.length === 1} onChange={event => setMethodId(event.target.value)}><option value="">Chọn phương thức</option>{methods.map(row => <option key={row.id} value={row.id}>{row.name}</option>)}</select>{fieldError('cross_border_service_id')}</label>
            <label>Kho Việt Nam<input readOnly value={methods[0]?.destination || ''} placeholder="Theo tuyến vận chuyển" /></label>
          </div>
          {!options.warehouses.length && <p role="status">Chưa có kho tiếp nhận ký gửi.</p>}
          {warehouseId && !warehouseRoutes.length && <p role="status">Kho này chưa có tuyến vận chuyển khả dụng.</p>}
          {warehouse && <div className={styles.address}><MapPin size={18} /><strong>Địa chỉ nhận hàng tại Trung Quốc</strong>
            {canCopy ? <><div><div>{address.recipient} · {address.phone}</div><div lang="zh">{address.address_zh}</div>{address.instructions && <small>{address.instructions}</small>}</div>
              <span>Mã khách hàng <strong>{warehouse.customer_code}</strong></span>
              <button type="button" onClick={async () => {
                try { await navigator.clipboard.writeText([address.recipient + ' ' + warehouse.customer_code, address.phone, address.address_zh, address.postal_code].filter(Boolean).join('\n')); setNotice('Đã sao chép địa chỉ nhận hàng.'); }
                catch { setNotice('Chưa sao chép được. Bạn có thể sao chép địa chỉ thủ công.'); }
              }}><Copy size={16} /> Sao chép địa chỉ</button></> : <span>Địa chỉ nhận hàng chưa được cung cấp cho phiên khai báo này.</span>}
          </div>}
        </section>
        <ConsignmentDeliveryAddress book={addressBook} selected={delivery} onSelect={value => {
          setDeliveryChoice(value.id);
          setErrors(current => ({ ...current, customer_address_id: undefined }));
        }} invalid={Boolean(errors.customer_address_id)} />
        {fieldError('customer_address_id')}
        <section className={styles.card}>
          <h2><Box size={21} /> Khai báo hàng hóa</h2>
          {items.map((item, i) => {
            const path = 'items.' + i + '.';
            const field = (name, label, className, props = {}) => <label className={className}>{label}{props.required && <b> *</b>}
              <input {...props} value={item[name]} aria-invalid={!!errors[path + name]} onChange={event => update(i, { [name]: event.target.value })} />{fieldError(path + name)}</label>;
            const cargoError = Object.keys(errors).find(key => key.startsWith(path + 'trackings'));
            return <article key={item.id} data-product={i} className={styles.product}>
              <header className={styles.productHead}><span>{i + 1}</span><h3>Sản phẩm {i + 1}</h3>
                <div>{items.length > 1 && <><button type="button" aria-expanded={!item.collapsed} onClick={() => update(i, { collapsed: !item.collapsed })}>{item.collapsed ? 'Mở rộng' : 'Thu gọn'}</button>
                  <button type="button" className={styles.remove} onClick={() => { setItems(current => current.filter(row => row.id !== item.id)); setErrors({}); }}><Trash2 size={15} /> Xóa sản phẩm</button></>}</div>
              </header>
              {!item.collapsed && <>
                <div className={styles.productBody}>
                  <ProductPhoto item={item} onChange={image => update(i, { image })} onError={message => setPhotoErrors(current => ({ ...current, [item.id]: message }))} error={photoErrors[item.id] || asMessage(errors['images.' + i])} />
                  <div className={styles.productFields}>
                    {field('product_name', 'Tên sản phẩm', styles.half, { required: true, maxLength: 255 })}
                    {field('product_link', 'Link sản phẩm', styles.half, { type: 'url', maxLength: 4000 })}
                    {field('seller', 'Nhà cung cấp', styles.quarter, { maxLength: 255 })}
                    {field('category', 'Loại hàng hóa', styles.quarter, { maxLength: 100 })}
                    {field('color', 'Màu sắc', styles.quarter, { maxLength: 255 })}
                    <div className={styles.sku}>{field('size', 'Kích thước / phân loại', '', { maxLength: 255 })}{field('sku', 'SKU', '', { maxLength: 100 })}</div>
                    {field('quantity', 'Số lượng', styles.quarter, { required: true, type: 'number', min: 1, max: 100000, step: 1 })}
                    <div className={styles.declared}><label>Giá trị khai báo của dòng hàng<div className={styles.money}><input type="number" min="0" step="0.0001" value={item.declared_value} aria-invalid={!!errors[path + 'declared_value']} onChange={event => update(i, { declared_value: event.target.value })} /><select aria-label="Tiền tệ khai báo" value={item.declared_currency} onChange={event => update(i, { declared_currency: event.target.value })}>{['CNY', 'VND', 'USD'].map(currency => <option key={currency}>{currency}</option>)}</select></div>{fieldError(path + 'declared_value')}</label></div>
                    <div className={styles.tracking}>
                      {item.codes.map((entry, position) => <div key={position} className={styles.trackingRow}>
                        <label>{position === 0 ? 'Mã vận đơn nội địa Trung Quốc' : 'Mã vận đơn ' + (position + 1)} <b>*</b>
                          <input required maxLength={100} value={entry.code} aria-invalid={!!cargoError} placeholder="Nhập mã vận đơn nội địa Trung Quốc" onChange={event => update(i, { codes: item.codes.map((row, j) => j === position ? { ...row, code: event.target.value } : row) })} /></label>
                        {item.codes.length > 1 && <><label>SL phân bổ<input type="number" min="1" step="1" value={entry.quantity} onChange={event => update(i, { codes: item.codes.map((row, j) => j === position ? { ...row, quantity: event.target.value } : row) })} /></label>
                          <button type="button" aria-label={'Xóa mã vận đơn ' + (position + 1)} onClick={() => update(i, { codes: item.codes.filter((_, j) => j !== position) })}><X size={15} /></button></>}
                      </div>)}
                      {cargoError && fieldError(cargoError)}
                      {item.codes.length < 100 && <button type="button" className={styles.linkButton} onClick={() => update(i, { codes: [...item.codes, { code: '', quantity: '' }] })}><Plus size={15} /> Thêm mã vận đơn</button>}
                    </div>
                  </div>
                </div>
                <div className={styles.serviceHeading}><strong><Layers size={17} /> Dịch vụ gia tăng cho sản phẩm này</strong>{options.services.length > 0 && <button type="button" className={styles.linkButton} onClick={() => setDialog('fees')}>Xem biểu phí</button>}</div>
                {options.services.length ? <div className={styles.services}>{options.services.map(service => {
                  const Icon = icons[service.code] || Package;
                  const checked = item.services.includes(service.service_id);
                  return <label key={service.service_id} className={checked ? styles.chosen : ''}><input type="checkbox" checked={checked} onChange={event => update(i, { services: event.target.checked ? [...item.services, service.service_id] : item.services.filter(id => id !== service.service_id) })} /><Icon size={20} /><span>{service.name}</span></label>;
                })}</div> : <p>Dịch vụ gia tăng hiện chưa khả dụng.</p>}
              </>}
            </article>;
          })}
          {fieldError('items')}{fieldError('images')}
          <button className={styles.addProduct} type="button" disabled={items.length >= 100} onClick={() => setItems(current => [...current, blank()])}><Plus size={20} /> Thêm sản phẩm</button>
        </section>
        <section className={styles.card}>
          <h2><ClipboardList size={20} /> Ghi chú đơn hàng</h2>
          <label className={styles.note}><textarea aria-label="Ghi chú đơn hàng" maxLength={2000} rows={2} value={note} onChange={event => setNote(event.target.value)} placeholder="Yêu cầu đóng gói, ghi chú đặc biệt (nếu có)..." /><small>{note.length} / 2.000</small></label>
        </section>
        <footer className={styles.footer}>
          <div><label className={styles.consent}><input type="checkbox" checked={accepted} onChange={event => setAccepted(event.target.checked)} aria-invalid={!!errors.accept_terms} /> Tôi đã đọc và đồng ý với</label>{' '}
            <button type="button" className={styles.linkButton} onClick={() => setDialog('terms')}>Điều khoản dịch vụ ký gửi</button> của VietTrung Order.{fieldError('accept_terms')}
            {options.storage_fee_consent_hash && <><label className={styles.storageConsent}><input type="checkbox" checked={storageAccepted} onChange={event => setStorageAccepted(event.target.checked)} /> Đồng ý chính sách phí lưu kho.</label>
              <details><summary>Xem chính sách phí lưu kho</summary>{Object.entries(options.storage_policies).map(([site, policy]) => <p key={site}>Kho {site === 'cn' ? 'Trung Quốc' : 'Việt Nam'} miễn phí {policy.free_days} ngày. {policy.fee_policy && 'Phí ' + Number(policy.fee_policy.daily_vnd).toLocaleString('vi-VN') + ' ₫/kiện/ngày, tối đa ' + policy.fee_policy.max_billable_days + ' ngày · phiên bản ' + policy.fee_policy.version + '.'}</p>)}</details>{fieldError('storage_fee_consent_hash')}</>}
          </div><button type="submit" className={styles.submit} disabled={sending || !options.warehouses.length}><Send size={17} /> {sending ? 'Đang tạo đơn…' : 'Tạo đơn ký gửi'}</button>
        </footer>
        {options.finance_hold && <div className={styles.businessNotice}>
          <p>Kho đối chiếu theo mã vận đơn. Hãy xác nhận địa chỉ với nhân viên trước khi gửi hàng. Hệ thống chưa mở thu phí cho đơn này.</p>
          <label><input type="checkbox" checked={reuseArchivedTracking} onChange={event => setReuseArchivedTracking(event.target.checked)} /> Cho phép dùng lại mã vận đơn từ bản khai thử đã đóng của tôi nếu mã chưa gắn với kiện hoặc nghĩa vụ tài chính.</label>
        </div>}
        {notice && <p role="status" className={styles.notice}>{notice}</p>}
      </fieldset>
    </form>}
    {options && <div className={styles.estimator}><ConsignmentEstimator key={warehouseId} warehouseId={warehouseId} shippingOptions={warehouseRoutes} services={options.services} /></div>}
    <dialog ref={modal} className={styles.dialog} onClose={() => setDialog('')}>
      <header><h2>{dialog === 'fees' ? 'Biểu phí dịch vụ gia tăng' : 'Điều khoản dịch vụ ký gửi'}</h2><button type="button" aria-label="Đóng" onClick={() => modal.current.close()}><X size={20} /></button></header>
      {dialog === 'fees' ? options?.services.map(service => <section key={service.service_id}><h3>{service.name} · Phiên bản {service.version}</h3><ServicePriceSummary service={service} /></section>)
        : (options?.finance_hold ? terms.slice(0, 2).concat('Đơn đi vào luồng tiếp nhận kho. Chưa áp dụng thu phí hoặc xuất lô cho đơn trong phạm vi này.') : terms).map(term => <p key={term}>{term}</p>)}
    </dialog>
  </main>;
}
