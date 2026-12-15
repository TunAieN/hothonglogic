import { useState } from 'react';
import { Scale } from 'lucide-react';
import { estimateConsignment } from '../../api/customerPortal.js';
import styles from './ConsignmentWorkspace.module.css';

const blank = () => ({ weight_kg: '', length_cm: '', width_cm: '', height_cm: '', item_quantity: 1 });
const money = value => `${Number(value || 0).toLocaleString('vi-VN')} ₫`;

export default function ConsignmentEstimator({ warehouseId, shippingOptions, services, children }) {
  const [shippingKey, setShippingKey] = useState('');
  const [packages, setPackages] = useState([blank()]);
  const [selected, setSelected] = useState([]);
  const [result, setResult] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const quote = async event => {
    event.preventDefault(); setBusy(true); setError(''); setResult(null);
    const shipping = shippingOptions.find(row => `${row.id}:${row.route_id}` === shippingKey);
    if (!shipping) { setError('Chọn tuyến và phương thức khả dụng.'); setBusy(false); return; }
    try { setResult(await estimateConsignment({ cn_warehouse_id: Number(warehouseId), route_id: shipping.route_id, transport_service_id: shipping.id,
      service_ids: selected, packages: packages.map(row => ({ ...row, item_quantity: Number(row.item_quantity) })) })); }
    catch (failure) { setError(failure.message); } finally { setBusy(false); }
  };
  return <section className={styles.section}><details><summary><Scale size={18} /> Dự toán cước và dịch vụ ký gửi</summary><p>Chọn kho ở trên, sau đó nhập cân nặng và kích thước dự kiến cho từng kiện.</p><form onSubmit={quote} onChange={() => setResult(null)}>
    <label>Tuyến / phương thức<select required value={shippingKey} onChange={event => setShippingKey(event.target.value)}><option value="">Chọn tuyến vận chuyển</option>{shippingOptions.map(row => <option key={`${row.id}:${row.route_id}`} value={`${row.id}:${row.route_id}`}>{row.name} · {row.route_name}</option>)}</select></label>
    {packages.map((row, index) => <fieldset className={styles.item} key={index}><legend>Kiện {index + 1}</legend><div className={styles.grid}>{[['weight_kg', 'Cân nặng (kg)'], ['length_cm', 'Dài (cm)'], ['width_cm', 'Rộng (cm)'], ['height_cm', 'Cao (cm)'], ['item_quantity', 'Số sản phẩm']].map(([field, label]) => <label key={field}>{label}<input required type="number" min={field === 'item_quantity' ? 1 : 0.001} max={field === 'item_quantity' || field === 'weight_kg' ? 100000 : 10000} step={field === 'item_quantity' ? 1 : 0.001} value={row[field]} onChange={event => setPackages(current => current.map((entry, i) => i === index ? { ...entry, [field]: event.target.value } : entry))} /></label>)}</div>{packages.length > 1 && <button type="button" onClick={() => { setPackages(current => current.filter((_, i) => i !== index)); setResult(null); }}>Bỏ kiện dự toán</button>}</fieldset>)}
    <button type="button" disabled={packages.length >= 100} onClick={() => { setPackages(rows => [...rows, blank()]); setResult(null); }}>Thêm kiện dự toán</button>
    {services.map(service => <label className={styles.check} key={service.service_id}><input type="checkbox" checked={selected.includes(service.service_id)} onChange={event => setSelected(rows => event.target.checked ? [...rows, service.service_id] : rows.filter(id => id !== service.service_id))} />Dự toán {service.name}</label>)}
    <p>Lựa chọn này chỉ tính dự toán. Đăng ký dịch vụ cần xác nhận riêng trong đơn hàng.</p><button className={styles.primary} disabled={busy || !warehouseId}>{busy ? 'Đang tính…' : 'Tính dự toán'}</button>
    {error && <div className={styles.error} role="alert">{error}</div>}
    {result && <div className={styles.priceSummary} role="status"><h3>Tổng dự kiến {money(result.estimated_total_vnd)}</h3><p>Cước vận chuyển {money(result.shipping_total_vnd)} · Dịch vụ {money(result.services_total_vnd)}</p>{result.packages.map(row => <div key={row.index}><strong>Kiện {row.index} · {row.chargeable_kg} kg tính cước</strong><span>Cước {money(row.shipping_fee_vnd)}</span>{row.services.map(service => <span key={service.service_id}>{service.name}: {money(service.amount_vnd)}</span>)}</div>)}<p>{result.notice}</p></div>}
  </form>{children}</details></section>;
}
