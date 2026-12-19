import { useState } from 'react';
import { amendConsignmentDeclaration, getConsignment } from '../../api/customerPortal.js';
import { declarationAmount, groupVnd, vndTextInput, vndInput } from './consignmentDeclaredMoney.js';
import styles from './ConsignmentWorkspace.module.css';

export default function ConsignmentVndSupplement({ detail, onRefresh, support }) {
  const [values, setValues] = useState({});
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const rows = (detail.declared_items || []).filter(row => row.total_cny != null && row.total_vnd == null);
  if (!rows.length) return null;
  if (!detail.vnd_supplement_allowed) return <p>Giá trị VND chưa có. {support ? <a href={support}>Liên hệ hỗ trợ để điều chỉnh chứng từ</a> : 'Liên hệ hỗ trợ để điều chỉnh chứng từ.'}</p>;
  return <form className={styles.notice} onSubmit={async event => {
    event.preventDefault();
    if (saving) return;
    const input = rows.map(row => ({ order_item_id: row.order_item_id, unit_vnd: values[row.order_item_id] || '' }));
    if (input.some(row => !vndInput.test(row.unit_vnd))) { setError('Nhập đơn giá VND không âm cho từng sản phẩm.'); return; }
    setSaving(true);
    setError('');
    try {
      await amendConsignmentDeclaration(detail.order.id, { vnd_supplement: input });
      onRefresh(await getConsignment(detail.order.id));
    } catch (reason) { setError(reason.message); }
    finally { setSaving(false); }
  }}>
    <strong>Bổ sung giá trị thực trả (VND)</strong>
    <p>Giá trị CNY đã khai được giữ nguyên.</p>
    {rows.map(row => <p key={row.order_item_id}><label>
      {detail.order.items.find(item => item.id === row.order_item_id)?.product_name} · {declarationAmount(row.total_cny, 'CNY')}
      {' · Đơn giá VND '}<input aria-label={'Đơn giá VND cho sản phẩm ' + row.order_item_id} required inputMode="numeric"
        value={groupVnd(values[row.order_item_id] || '')}
        onChange={event => setValues({ ...values, [row.order_item_id]: vndTextInput(event, values[row.order_item_id]) })} />
    </label></p>)}
    {error && <p role="alert">{error}</p>}
    <button className={styles.primaryLink} type="submit" disabled={saving}>{saving ? 'Đang lưu…' : 'Lưu giá trị VND'}</button>
  </form>;
}
