import { Alert, Button, Form, Select } from 'antd';
import { useState } from 'react';
import { caseRequest, type CaseDetail } from './api';

type SourceOptions = { items: { id: number; product_name: string; color?: string; size?: string }[]; vouchers: { id: number; voucher_code: string }[]; trackings: { id: number; tracking_number: string }[] };
export function ContextLinkPanel({ value: c, busy, run }: { value: CaseDetail; busy: boolean; run: (work: () => Promise<unknown>) => Promise<void> }) {
  const [form] = Form.useForm();
  const [orders, setOrders] = useState<{ id: number; order_code: string }[]>(c.order ? [c.order] : []);
  const [options, setOptions] = useState<SourceOptions>();
  const [error, setError] = useState('');
  const [key, setKey] = useState(() => crypto.randomUUID());
  const search = async (q: string) => { try { const r = await caseRequest<{ data: { id: number; order_code: string }[] }>(`/options?${new URLSearchParams({ kind: 'order', q })}`); setOrders(r.data); } catch (e) { setError(e instanceof Error ? e.message : 'Không tra cứu được đơn.'); } };
  const source = async (order?: number) => { try { const query = order ? `order_id=${order}` : `customer_id=${c.customer?.id || ''}`; setOptions(await caseRequest<SourceOptions>(`/request-options?${query}`)); setError(''); } catch (e) { setError(e instanceof Error ? e.message : 'Không tải được chứng từ nguồn.'); } };
  return <Form form={form} layout="vertical" disabled={busy} initialValues={{ order_id: c.order?.id }} onFinish={data => run(async () => { await caseRequest(`/${c.id}/link-context`, { ...data, request_context: data.request_context || {}, version: c.version, idempotency_key: key }); setKey(crypto.randomUUID()); })}>
    <p>Chọn nguồn có thật của đúng khách hàng trước khi trình phương án. Nguồn đã gắn với phương án hoặc khoản hoàn được bảo toàn.</p>{error && <Alert type="error" title={error} />}
    <Form.Item name="order_id" label="Đơn nguồn"><Select showSearch allowClear={!c.order} disabled={!!c.order || busy} onSearch={q => void search(q)} onChange={id => { form.setFieldValue('request_context', {}); void source(id); }} options={orders.map(o => ({ value: o.id, label: o.order_code }))} /></Form.Item>
    <Button onClick={() => void source(form.getFieldValue('order_id'))} disabled={busy}>Tải chứng từ của khách / đơn đã chọn</Button>
    {['order_change', 'item_claim', 'return_exchange'].includes(c.group || '') && <Form.Item name={['request_context', 'order_item_id']} label="Sản phẩm / biến thể nguồn"><Select allowClear options={(options?.items || []).map(i => ({ value: i.id, label: `${i.product_name} · ${i.color || ''} ${i.size || ''}` }))} /></Form.Item>}
    {['payment_issue', 'refund', 'fee_dispute'].includes(c.group || '') && <Form.Item name={['request_context', 'payment_voucher_id']} label="Phiếu thanh toán nguồn"><Select allowClear options={(options?.vouchers || []).map(v => ({ value: v.id, label: v.voucher_code }))} /></Form.Item>}
    {['delivery_delay', 'not_received'].includes(c.group || '') && <Form.Item name={['request_context', 'tracking_id']} label="Vận đơn nguồn"><Select allowClear options={(options?.trackings || []).map(t => ({ value: t.id, label: t.tracking_number }))} /></Form.Item>}
    <Button htmlType="submit" type="primary" loading={busy}>Lưu liên kết đã xác minh</Button>
  </Form>;
}
