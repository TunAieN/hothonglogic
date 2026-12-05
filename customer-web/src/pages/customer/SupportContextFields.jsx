import { useEffect, useState } from 'react';
import { getSupportRequestOptions } from '../../api/customerPortal.js';

export default function SupportContextFields({ group, orderId, value, onChange }) {
  const [packet, setPacket] = useState(null); const [error, setError] = useState('');
  useEffect(() => {
    if (!['order_change', 'delivery_change', 'payment_issue', 'refund', 'fee_dispute', 'delivery_delay', 'not_received', 'item_claim', 'return_exchange'].includes(group) || (!orderId && !['refund', 'payment_issue'].includes(group))) return undefined;
    let active = true;
    getSupportRequestOptions(orderId || null).then(options => { if (active) { setPacket({ orderId, options }); setError(''); } }).catch(reason => { if (active) setError(reason.message || 'Chưa tải được dữ liệu đơn.'); });
    return () => { active = false; };
  }, [orderId, group]);
  const source = packet?.orderId === orderId ? packet.options : null;
  const set = (key, event, number = false) => onChange({ ...value, [key]: event.target.value === '' ? undefined : number ? Number(event.target.value) : event.target.value });
  const select = (key, label, choices, required = false) => <label className="support-create-field">{label}{required && ' *'}<select aria-label={label} value={value[key] || ''} onChange={event => set(key, event, true)}><option value="">Chọn từ dữ liệu của bạn</option>{choices.map(([id, text]) => <option key={id} value={id}>{text}</option>)}</select></label>;
  const input = (key, label, number = false, min = 0) => <label className="support-create-field">{label}<input aria-label={label} type={number ? 'number' : 'text'} min={number ? min : undefined} step={number ? 1 : undefined} maxLength={number ? undefined : 255} value={value[key] ?? ''} onChange={event => set(key, event, number)} /></label>;
  const itemGroup = ['order_change', 'item_claim', 'return_exchange'].includes(group);
  return <div className="support-context-fields">{error && <p role="alert">{error}</p>}
    {itemGroup && select('order_item_id', 'Sản phẩm / SKU liên quan', (source?.items || []).map(i => [i.id, `${i.product_name} · ${i.color || ''} ${i.size || ''} · Đặt ${i.quantity}`]), group !== 'return_exchange')}
    {group === 'order_change' && <><p className="support-context-note">Thay đổi cần bộ phận mua hàng xác minh. Giá bậc/MOQ theo từng SKU chỉ được chốt tại nghiệp vụ nguồn.</p><div className="support-context-grid">{input('requested_color', 'Màu đề nghị')}{input('requested_size', 'Kích cỡ đề nghị')}{input('requested_sku', 'SKU / biến thể đề nghị')}{input('requested_quantity', 'Số lượng đề nghị', true, 1)}</div>{input('purchase_note', 'Ghi chú mua hàng đề nghị')}</>}
    {group === 'item_claim' && <><label className="support-create-field">Vấn đề sản phẩm *<select aria-label="Vấn đề sản phẩm" value={value.issue_type || ''} onChange={e => set('issue_type', e)}><option value="">Chọn vấn đề</option><option value="missing">Thiếu sản phẩm</option><option value="wrong_sku">Sai SKU/màu/kích cỡ</option><option value="damaged">Hư hỏng</option><option value="not_as_described">Không đúng mô tả</option></select></label><div className="support-context-grid">{input('affected_quantity', 'Số lượng bị ảnh hưởng', true, 1)}{input('received_quantity', 'Số lượng thực nhận', true)}</div></>}
    {['payment_issue', 'refund', 'fee_dispute'].includes(group) && select('payment_voucher_id', 'Phiếu thanh toán liên quan', (source?.vouchers || []).map(v => [v.id, v.voucher_code]))}
    {['delivery_delay', 'not_received'].includes(group) && select('tracking_id', 'Vận đơn liên quan', (source?.trackings || []).map(t => [t.id, t.tracking_number]))}
    {group === 'delivery_change' && <>{select('requested_address_id', 'Địa chỉ nhận đề nghị', (source?.addresses || []).map(a => [a.id, a.full_address]))}{input('requested_phone', 'Điện thoại nhận đề nghị')}<label className="support-create-field">Phương thức nhận đề nghị<select aria-label="Phương thức nhận đề nghị" value={value.delivery_method || ''} onChange={e => set('delivery_method', e)}><option value="">Giữ phương thức hiện tại</option><option value="pickup_at_warehouse">Nhận tại kho</option><option value="delivery">Giao tận nơi</option></select></label><p className="support-context-note">Thông tin mới chỉ có hiệu lực sau khi bộ phận giao nhận xác nhận điều kiện và cập nhật tại nguồn.</p></>}
    {group === 'fee_dispute' && <label className="support-create-field">Khoản phí cần kiểm tra<select aria-label="Khoản phí cần kiểm tra" value={value.fee_component || ''} onChange={e => set('fee_component', e)}><option value="">Chọn khoản phí</option>{[['product', 'Tiền hàng'], ['service', 'Dịch vụ'], ['exchange', 'Tỷ giá chốt'], ['international', 'Cước Trung – Việt'], ['weight', 'Trọng lượng'], ['domestic', 'Cước nội địa VN'], ['surcharge', 'Phụ phí']].map(([key, label]) => <option key={key} value={key}>{label}</option>)}</select></label>}
  </div>;
}
