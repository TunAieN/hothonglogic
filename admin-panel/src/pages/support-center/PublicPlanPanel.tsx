import { Alert, Button, Checkbox, Form, Input, Modal, Space, Tag } from 'antd';
import { useState } from 'react';
import { caseRequest, money, type CaseDetail } from './api';

export function PublicPlanPanel({ value: c, busy, run, permissions, onDirtyChange }: { value: CaseDetail; busy: boolean; run: (work: () => Promise<unknown>) => Promise<void>; permissions: string[]; onDirtyChange?: (dirty: boolean) => void }) {
  const [key, setKey] = useState(() => crypto.randomUUID());
  const [open, setOpen] = useState(false);
  const plan = c.public_plan;
  const editable = permissions.includes('update') && c.investigation?.procedure?.can_manage && !['closed', 'rejected', 'resolved'].includes(c.status);
  return <section className="sc-public-plan"><h3>Phương án gửi khách</h3><p>Chỉ nội dung công khai được nhập tại đây được gửi khách; không tự sao chép kết luận điều tra nội bộ.</p>
    {plan && <Alert type={plan.state === 'reject' || plan.state === 'outdated' ? 'warning' : 'info'} title={plan.summary} description={<><Tag>{({ waiting: 'Chờ khách xác nhận', accept: 'Khách đã đồng ý', reject: 'Khách không đồng ý', published: 'Đã thông báo', outdated: 'Phương án cũ, cần công bố lại' } as Record<string, string>)[plan.state]}</Tag><p>Khoản hoàn đã duyệt khi công bố: {money(plan.approved_refund_vnd)} · Khấu trừ: {money(plan.deduction_vnd)}</p></>} />}
    {editable && <Button type="primary" onClick={() => setOpen(true)}>Soạn phương án gửi khách</Button>}
    {editable && <Modal className="sc-create-modal" open={open} title="Soạn phương án công khai cho khách" width={980} footer={null} onCancel={() => { if (!busy) setOpen(false); }}><Form name={`public-plan-${c.id}`} layout="vertical" disabled={busy} initialValues={{ requires_acceptance: false }} onValuesChange={() => onDirtyChange?.(true)} onFinish={data => run(async () => { await caseRequest(`/${c.id}/publish-plan`, { ...data, version: c.version, idempotency_key: key }); setKey(crypto.randomUUID()); onDirtyChange?.(false); setOpen(false); })}>
      <Form.Item name="summary" label="Nội dung phương án công khai" rules={[{ required: true, min: 10, message: 'Ghi phương án, điều kiện và thông tin khách được phép xem.' }]}><Input.TextArea rows={3} maxLength={5000} /></Form.Item>
      <Form.Item name="requires_acceptance" valuePropName="checked"><Checkbox>Cần khách xác nhận trước khi thực hiện</Checkbox></Form.Item>
      <Space wrap><Button htmlType="submit" type="primary" loading={busy}>Gửi phương án cho khách</Button><small>Thay đổi nguồn/đổi/trả luôn cần xác nhận theo điều kiện backend.</small></Space>
    </Form></Modal>}
  </section>;
}
