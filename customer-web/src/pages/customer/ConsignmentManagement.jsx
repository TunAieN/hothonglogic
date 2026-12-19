import { groupVnd, vndTextInput } from './consignmentDeclaredMoney.js';
import { useRef, useState } from 'react';
import { Copy, Truck } from 'lucide-react';
import { amendConsignmentDeclaration, getConsignment, updateConsignmentTrackings } from '../../api/customerPortal.js';
import styles from './ConsignmentWorkspace.module.css';

export default function ConsignmentManagement({ detail, onRefresh, section, onCopy, supportUrl, readOnly = false }) {
  const [editing, setEditing] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [reason, setReason] = useState('');
  const [accepted, setAccepted] = useState(false);
  const [items, setItems] = useState([]);
  const [trackings, setTrackings] = useState([]);
  const key = useRef(crypto.randomUUID());
  const activeItems = detail.order.items.filter(item => Number(item.quantity) > 0);
  const excludedItems = detail.order.items.filter(item => Number(item.quantity) === 0);
  const money = value => `${Number(value || 0).toLocaleString('vi-VN')} ₫`;
  const change = work => { key.current = crypto.randomUUID(); work(); };
  const start = mode => {
    setEditing(mode); setReason(''); setAccepted(false); setError(''); key.current = crypto.randomUUID();
    setItems(activeItems.map(item => {
      const values = detail.declared_items?.find(row => row.order_item_id === item.id);
      return { id: item.id, product_name: item.product_name, quantity: item.quantity,
        declared_value: values?.declared_value ?? '', declared_currency: values?.declared_currency || 'CNY',
        dual: values?.unit_cny != null && values?.unit_vnd != null, unit_cny: values?.unit_cny ?? '', unit_vnd: values?.unit_vnd ?? '' };
    }));
    setTrackings((detail.trackings || []).map(row => ({ id: row.id, tracking_number: row.tracking_number, carrier: row.carrier || '',
      items: (row.tracking_items || []).map(item => ({ order_item_id: item.order_item_id, quantity: item.quantity })) })));
  };
  const save = async event => {
    event.preventDefault(); setBusy(true); setError('');
    try {
      if (editing === 'declaration') await amendConsignmentDeclaration(detail.order.id, { idempotency_key: key.current,
        expected_version: detail.declaration.declaration_version, reason, accept_change: accepted,
        items: items.map(item => ({ id: item.id, product_name: item.product_name, quantity: Number(item.quantity),
          ...(item.dual ? { unit_cny: item.unit_cny, unit_vnd: item.unit_vnd }
            : { declared_value: item.declared_value === '' ? null : String(item.declared_value), declared_currency: item.declared_currency }) })) });
      else await updateConsignmentTrackings(detail.order.id, { reason, trackings: trackings.map(row => ({ ...row,
        items: row.items.filter(item => Number(item.quantity) > 0).map(item => ({ order_item_id: Number(item.order_item_id), quantity: Number(item.quantity) })) })) });
      onRefresh(await getConsignment(detail.order.id)); setEditing('');
    } catch (failure) { setError(failure.message); } finally { setBusy(false); }
  };
  const deposit = detail.shipping_deposit?.voucher;
  const locked = Boolean(detail.shipping_deposit?.shipping_deposit_voucher_id || detail.shipping_deposit?.shipping_policy_snapshot?.zero_deposit_confirmed) && !(deposit?.status === 'cancelled' && Number(deposit?.paid_amount) === 0);
  const snapshot = detail.shipping_deposit?.shipping_policy_snapshot;
  return <>
    {(!section || section === 'tracking') && <section className={styles.section}><h2><Truck size={18} />Khai báo và vận đơn gửi hàng</h2>
      {!!excludedItems.length && <><h3>Sản phẩm shop xác nhận không giao</h3><ul>{excludedItems.map(item => <li key={item.id}>{item.product_name}</li>)}</ul></>}
      <p>Ghi mã vận đơn thực tế và số lượng từng sản phẩm trong mỗi vận đơn. Một vận đơn có thể chứa nhiều sản phẩm.</p>
      {!detail.trackings?.length ? <p>Chưa khai báo vận đơn gửi hàng.</p> : detail.trackings.map(row => {
        const received = detail.progress?.trackings?.find(tracking => tracking.id === row.id);
        return <div key={row.id} className={styles.service}><div className={styles.split}><strong>{row.tracking_number}</strong>
          {onCopy && <button type="button" aria-label={'Sao chép mã ' + row.tracking_number} onClick={() => onCopy('mã vận đơn', row.tracking_number)}><Copy size={15} /></button>}</div>
          <p>{row.carrier || 'Chưa có tên đơn vị vận chuyển'}{row.created_at && ` · ${new Date(row.created_at).toLocaleDateString('vi-VN')}`}</p>
          {section && <p>{row.status === 'cancelled' ? 'Đã hủy' : received?.complete ? 'Đã nhận đủ' : received?.package_ids.length ? 'Đang đối chiếu' : 'Chờ hàng về kho'}
            {received?.package_ids.length ? ` · Kiện ${received.package_ids.map(id => '#' + id).join(', ')}` : ''}</p>}
          {row.tracking_items?.map(item => <p key={item.id}>{detail.order.items.find(product => product.id === item.order_item_id)?.product_name || `Sản phẩm #${item.order_item_id}`}: {item.quantity}</p>)}</div>;
      })}
      {readOnly || locked || detail.can_edit_trackings === false
        ? <p>Phạm vi đã khóa theo tiến độ tiếp nhận hoặc chính sách vận chuyển. {supportUrl ? <a href={supportUrl}>Liên hệ hỗ trợ</a> : 'Gửi hồ sơ hỗ trợ để xử lý thay đổi.'}</p>
        : <div className={styles.actions}>
          <button onClick={() => start('trackings')}>Cập nhật vận đơn</button>
          {!detail.finance_hold && <button onClick={() => start('declaration')}>Điều chỉnh khai báo</button>}
        </div>}
      {editing && <form onSubmit={save}>
        <h3>{editing === 'declaration' ? 'Điều chỉnh khai báo hàng hóa' : 'Vận đơn và phân bổ sản phẩm'}</h3>
        {error && <div className={styles.error} role="alert">{error}</div>}
        {editing === 'declaration' ? items.map((item, index) => <fieldset key={item.id} className={styles.item}><legend>Sản phẩm #{item.id}</legend><div className={styles.grid}>
          <label>Tên sản phẩm<input required maxLength={255} value={item.product_name} onChange={event => change(() => setItems(rows => rows.map((row, i) => i === index ? { ...row, product_name: event.target.value } : row)))} /></label>
          <label>Số lượng<input required type="number" min="1" max="100000" step="1" value={item.quantity} onChange={event => change(() => setItems(rows => rows.map((row, i) => i === index ? { ...row, quantity: event.target.value } : row)))} /></label>
          {item.dual ? <>
            <label>Đơn giá (CNY)<input required inputMode="decimal" value={item.unit_cny} onChange={event => change(() => setItems(rows =>
              rows.map((row, i) => i === index ? { ...row, unit_cny: event.target.value.replace(',', '.') } : row)))} /></label>
            <label>Đơn giá thực trả (VND)<input required inputMode="numeric" value={groupVnd(item.unit_vnd)} onChange={event => change(() => setItems(rows =>
              rows.map((row, i) => i === index ? { ...row, unit_vnd: vndTextInput(event, row.unit_vnd) } : row)))} /></label>
          </> : <>
          <label>Giá trị khai báo<input type="number" min="0" step="0.0001" value={item.declared_value} onChange={event => change(() => setItems(rows => rows.map((row, i) => i === index ? { ...row, declared_value: event.target.value } : row)))} /></label>
          <label>Tiền tệ<select value={item.declared_currency} onChange={event => change(() => setItems(rows => rows.map((row, i) => i === index ? { ...row, declared_currency: event.target.value } : row)))}>{['CNY', 'VND', 'USD'].map(currency => <option key={currency}>{currency}</option>)}</select></label>
          </>}
        </div></fieldset>) : <>
          {trackings.map((tracking, index) => <fieldset key={tracking.id || `new-${index}`} className={styles.item}><legend>Vận đơn {index + 1}</legend><div className={styles.grid}>
            <label>Mã vận đơn<input required maxLength={100} value={tracking.tracking_number} onChange={event => setTrackings(rows => rows.map((row, i) => i === index ? { ...row, tracking_number: event.target.value } : row))} /></label>
            <label>Đơn vị vận chuyển<input maxLength={100} value={tracking.carrier} onChange={event => setTrackings(rows => rows.map((row, i) => i === index ? { ...row, carrier: event.target.value } : row))} /></label>
            {activeItems.map(product => <label key={product.id}>{product.product_name} (tối đa {product.quantity})<input type="number" min="0" max={product.quantity} step="1" value={tracking.items.find(item => item.order_item_id === product.id)?.quantity || 0} onChange={event => setTrackings(rows => rows.map((row, i) => i === index ? { ...row, items: [...row.items.filter(item => item.order_item_id !== product.id), { order_item_id: product.id, quantity: event.target.value }] } : row))} /></label>)}
          </div><button type="button" onClick={() => setTrackings(rows => rows.filter((_, i) => i !== index))}>Bỏ vận đơn chưa tiếp nhận</button></fieldset>)}
          <button type="button" onClick={() => setTrackings(rows => [...rows, { tracking_number: '', carrier: '', items: [] }])}>Thêm vận đơn thực tế</button>
        </>}
        <label>Lý do thay đổi<textarea required minLength={10} maxLength={2000} value={reason} onChange={event => change(() => setReason(event.target.value))} /></label>
        {editing === 'declaration' && <label className={styles.check}><input type="checkbox" required checked={accepted} onChange={event => change(() => setAccepted(event.target.checked))} />Tôi xác nhận nội dung khai báo mới và đề nghị cập nhật lịch sử đơn.</label>}
        <div className={styles.actions}><button className={styles.primary} disabled={busy}>{busy ? 'Đang lưu…' : 'Lưu thay đổi'}</button><button type="button" disabled={busy} onClick={() => setEditing('')}>Đóng</button></div>
      </form>}
    </section>}
    {(!section || section === 'finance') && snapshot && detail.deposit_required !== false && <section className={styles.section}>
      <h2>Cọc vận chuyển</h2>
      {snapshot.shipping_total_vnd != null && <p>Cước quốc tế dự kiến {money(snapshot.shipping_total_vnd)}
        {snapshot.policy?.percent != null && <> · Tỷ lệ cọc {snapshot.policy.percent}%</>}</p>}
      {snapshot.zero_deposit_confirmed ? <p>Không yêu cầu cọc theo chính sách đã khóa.</p>
        : deposit?.status === 'cancelled' ? <p>Phiếu cọc này đã hủy.</p>
        : snapshot.deposit_amount_vnd != null && <p>Yêu cầu đặt cọc <strong>{money(snapshot.deposit_amount_vnd)}</strong></p>}
      {snapshot.remaining_shipping_vnd != null && <p>Cước còn lại dự kiến {money(snapshot.remaining_shipping_vnd)}</p>}
      {deposit && <p>Đã thanh toán {money(deposit.paid_amount)} · Còn phải thanh toán {money(deposit.remaining_amount)}</p>}
      {detail.shipping_deposit.shipping_deposit_voucher_id && <a href={`/tai-khoan/thanh-toan-don?voucher=${detail.shipping_deposit.shipping_deposit_voucher_id}`}>Xem phiếu và thanh toán</a>}
    </section>}
    {(!section || section === 'storage') && <section className={styles.section}><h2>Theo dõi lưu kho</h2>{!detail.storage?.length && <p>Chưa có kiện lưu kho.</p>}{detail.storage?.map(row => <div key={`${row.site}:${row.vn_package_id ?? row.cn_package_id}`} className={styles.service}><strong>Kiện #{row.cn_package_id} · Kho {row.site === 'cn' ? 'Trung Quốc' : 'Việt Nam'}</strong><p>{new Date(row.received_at).toLocaleDateString('vi-VN')} · {row.storage_days} ngày lưu kho · {({ free: 'Trong thời gian miễn phí', due_soon: 'Sắp hết miễn phí', overdue: 'Quá thời gian miễn phí', departed: 'Đã rời kho', unconfigured: 'Chưa có chính sách thời gian miễn phí' })[row.state]}</p>{row.free_until && <p>Miễn phí đến {row.free_until}</p>}{row.fee_vnd != null && <p>{row.billable_days} ngày tính phí đến {row.fee_calculated_through} · <strong>{money(row.fee_vnd)}</strong></p>}<p>{row.fee_notice}</p></div>)}</section>}
  </>;
}
