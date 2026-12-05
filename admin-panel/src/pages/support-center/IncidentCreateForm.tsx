import { Alert, Button, Checkbox, Form, Input, Select } from 'antd';
import { useState } from 'react';
import { departments, type CaseDetail } from './api';
import { incidentCategories, moduleRequest } from './moduleApi';


export function IncidentCreateForm({ support, busy, run, onCreated }: { support?: CaseDetail; busy: boolean; run: (work: () => Promise<unknown>) => Promise<void>; onCreated: (id: number) => void }) {
  const [form] = Form.useForm();
  const [key] = useState(() => crypto.randomUUID());
  const [department, setDepartment] = useState('vietnam_warehouse');
  const [category, setCategory] = useState('missing');
  const [sources, setSources] = useState<{ id: number; label: string }[]>([]);
  const [orders, setOrders] = useState<{ id: number; order_code: string }[]>([]);
  const [error, setError] = useState('');
  const warehouse = ['china_warehouse', 'vietnam_warehouse'].includes(department);
  const search = async (q: string, kind = department === 'vietnam_warehouse' && category === 'missing_package' ? 'vn_receipt' : department === 'china_warehouse' ? 'cn_package' : 'vn_package') => {
    try {
      if (kind === 'order') { const result = await moduleRequest<{ data: typeof orders }>('incidents', `/options?kind=order&q=${encodeURIComponent(q)}`); setOrders(result.data); }
      else { const result = await moduleRequest<{ data: typeof sources }>('incidents', `/options?kind=${kind}&q=${encodeURIComponent(q)}`); setSources(result.data); }
      setError('');
    } catch (e) { setError(e instanceof Error ? e.message : 'Không thể tìm nguồn.'); }
  };
  return <Form form={form} layout="vertical" disabled={busy} initialValues={{ department: 'vietnam_warehouse', category: 'missing', order_id: support?.order?.id }} onFinish={data => run(async () => {
    const result = await moduleRequest<{ id: number }>('incidents', '', { ...data, detected_at: new Date(data.detected_at).toISOString(), type: department === 'china_warehouse' ? 'cn_warehouse' : department === 'vietnam_warehouse' ? 'vn_warehouse' : 'support', support_id: support?.id, idempotency_key: key }); onCreated(result.id);
  })}>
    <Alert type="info" title="Chỉ ghi nhận sự cố thực tế" description="Nếu chỉ cần kiểm tra thông thường, giao công việc xác minh trong yêu cầu; không tạo sự cố. Hệ thống dùng lại hồ sơ cùng nguồn và loại vấn đề." />
    {error && <Alert type="error" title={error} />}
    <Form.Item name="department" label="Bộ phận phát hiện" rules={[{ required: true }]}><Select onChange={value => { setDepartment(value); form.setFieldValue('package_id', undefined); }} options={['china_warehouse', 'vietnam_warehouse', 'sales', 'operations'].map(value => ({ value, label: departments[value] }))} /></Form.Item>
    <Form.Item name="category" label="Loại sự cố" rules={[{ required: true }]}><Select onChange={setCategory} options={Object.entries(incidentCategories).map(([value, label]) => ({ value, label }))} /></Form.Item>
    {warehouse && <Form.Item name={department === 'vietnam_warehouse' && category === 'missing_package' ? 'receipt_id' : 'package_id'} label={department === 'vietnam_warehouse' && category === 'missing_package' ? 'Phiếu nhận có thiếu kiện đã xác nhận' : department === 'china_warehouse' ? 'Kiện nguồn tại kho TQ' : 'Kiện nguồn tại kho VN'} rules={[{ required: true }]}><Select showSearch filterOption={false} onSearch={q => void search(q)} onOpenChange={open => { if (open) void search(''); }} options={sources.map(s => ({ value: s.id, label: s.label }))} placeholder={category === 'missing_package' && department === 'vietnam_warehouse' ? 'Tìm mã lô / phiếu nhận có thiếu kiện' : 'Tìm theo mã vận đơn'} /></Form.Item>}
    <Form.Item name="order_id" label="Đơn liên quan" rules={warehouse ? [] : [{ required: true }]} extra={warehouse ? 'Hệ thống tự lấy đơn từ kiện; chỉ chọn khi cần đối chiếu.' : undefined}><Select showSearch filterOption={false} allowClear onSearch={q => void search(q, 'order')} onOpenChange={open => { if (open) void search('', 'order'); }} options={support?.order ? [{ value: support.order.id, label: support.order.order_code }] : orders.map(o => ({ value: o.id, label: o.order_code }))} disabled={!!support?.order || busy} placeholder="Tìm mã đơn" /></Form.Item>
    <Form.Item name="detected_at" label="Thời điểm phát hiện" rules={[{ required: true }]}><Input type="datetime-local" /></Form.Item>
    <Form.Item name="title" label="Vấn đề đã phát hiện" rules={[{ required: true, min: 5 }]}><Input maxLength={255} /></Form.Item>
    <Form.Item name="description" label="Dấu hiệu thực tế và căn cứ nguồn" rules={[{ required: true, min: 20 }]}><Input.TextArea rows={4} maxLength={10000} /></Form.Item>
    <Form.Item name="observed_problem" valuePropName="checked" rules={[{ validator: (_, value) => value ? Promise.resolve() : Promise.reject(new Error('Cần xác nhận đã ghi nhận vấn đề thực tế.')) }]}><Checkbox>Đã ghi nhận sự cố thực tế; đây không chỉ là yêu cầu kiểm tra.</Checkbox></Form.Item>
    <Button type="primary" htmlType="submit" loading={busy}>Ghi nhận hoặc mở sự cố đã có</Button>
  </Form>;
}
