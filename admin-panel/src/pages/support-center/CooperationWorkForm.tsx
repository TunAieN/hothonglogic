import { Button, DatePicker, Form, Input, Select } from 'antd';
import { useState } from 'react';
import { caseRequest, departments, type CaseDetail, type SupportGroup } from './api';

export function CooperationWorkForm({ value: c, catalog, busy, run }: { value: CaseDetail; catalog?: Record<string, SupportGroup>; busy: boolean; run: (work: () => Promise<unknown>) => Promise<void> }) {
  const [key, setKey] = useState(() => crypto.randomUUID());
  const [department, setDepartment] = useState('customer_service');
  const [form] = Form.useForm();
  const options = [...new Set(['customer_service', ...(catalog?.[c.group || '']?.departments || ['sales', 'china_warehouse', 'vietnam_warehouse', 'operations', 'accounting'])])];
  return <Form form={form} name={`cooperate-${c.id}`} layout="vertical" disabled={busy || ['resolved', 'closed', 'rejected'].includes(c.status)} initialValues={{ department: 'customer_service' }} onFinish={data => run(async () => {
    const kind = ({ sales: 'shop_verification', china_warehouse: 'warehouse_verification', vietnam_warehouse: 'warehouse_verification', operations: 'partner_claim', accounting: 'financial_verification', customer_service: 'customer_verification' } as Record<string, string>)[data.department];
    await caseRequest(`/${c.id}/work-items`, { ...data, due_at: data.due_at?.toISOString() || null, kind, required: true, idempotency_key: key }); setKey(crypto.randomUUID()); form.resetFields(); setDepartment('customer_service');
  })}>
    <p>Công việc có người nhận, tiến độ và chứng cứ riêng. Người nhận thao tác tại Công việc của tôi; không chỉ gửi ghi chú đề nghị kiểm tra.</p>
    <Form.Item name="department" label="Bộ phận phối hợp" rules={[{ required: true }]}><Select options={options.map(value => ({ value, label: departments[value] }))} onChange={value => { setDepartment(value); form.setFieldValue('assigned_to', undefined); }} /></Form.Item>
    <Form.Item name="assigned_to" label="Nhân viên được giao"><Select allowClear options={c.assignees.filter(u => u.department === department).map(u => ({ value: u.id, label: u.name }))} placeholder="Hoặc để bộ phận nhận và phân công" /></Form.Item>
    <Form.Item name="title" label="Công việc và kết quả cần bàn giao" rules={[{ required: true, min: 5 }]}><Input maxLength={255} /></Form.Item><Form.Item name="due_at" label="Hạn phản hồi"><DatePicker showTime placeholder="Chọn hạn phản hồi" /></Form.Item><Button htmlType="submit" type="primary" loading={busy}>Giao công việc phối hợp</Button>
  </Form>;
}
