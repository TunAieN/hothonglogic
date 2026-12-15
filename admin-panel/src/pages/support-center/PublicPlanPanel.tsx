import { Alert, Button, Checkbox, Form, Input, Modal, Space, Tag } from 'antd';
import { useState } from 'react';
import { caseRequest, money, type CaseDetail } from './api';
import { ValueAddedChangeComposer } from './ValueAddedChangeComposer';
import { ConsignmentChangeComposer, type ConsignmentChangeInput } from './ConsignmentChangeComposer';
import { useGetIdentity } from '@refinedev/core';
import { hasPermission } from '../../shared/auth/permissions';
import type { User } from '../../shared/types';

const consignmentTitles = { amend: 'Điều chỉnh khai báo theo chấp thuận', split: 'Tách đơn ký gửi theo chấp thuận', exclude: 'Loại sản phẩm shop xác nhận không giao' };

export function PublicPlanPanel({ value: c, busy, run, permissions, onDirtyChange }: { value: CaseDetail; busy: boolean; run: (work: () => Promise<unknown>) => Promise<void>; permissions: string[]; onDirtyChange?: (dirty: boolean) => void }) {
  const [key, setKey] = useState(() => crypto.randomUUID());
  const [open, setOpen] = useState(false);
  const { data: identity } = useGetIdentity<User>();
  const plan = c.public_plan;
  const editable = permissions.includes('update') && c.investigation?.procedure?.can_manage && !['closed', 'rejected', 'resolved'].includes(c.status);
  return <section className="sc-public-plan"><h3>Phương án gửi khách</h3><p>Chỉ nội dung công khai được nhập tại đây được gửi khách; không tự sao chép kết luận điều tra nội bộ.</p>
    {plan && <Alert type={plan.state === 'reject' || plan.state === 'outdated' ? 'warning' : 'info'} title={plan.summary} description={<><Tag>{({ waiting: 'Chờ khách xác nhận', accept: 'Khách đã đồng ý', reject: 'Khách không đồng ý', published: 'Đã thông báo', outdated: 'Phương án cũ, cần công bố lại' } as Record<string, string>)[plan.state]}</Tag><p>Khoản hoàn đã duyệt khi công bố: {money(plan.approved_refund_vnd)} · Khấu trừ: {money(plan.deduction_vnd)}</p></>} />}
    {editable && <Button type="primary" onClick={() => setOpen(true)}>Soạn phương án gửi khách</Button>}
    {plan?.consignment_change && <Alert style={{ marginTop: 12 }} type="info" title={consignmentTitles[plan.consignment_change.input.operation]} description={<>
      {plan.consignment_change.items.map(item => <p key={item.id}>{item.product_name} · {item.quantity} sản phẩm
        {item.declared_value != null && ` · Giá trị khai báo ${item.declared_value} ${item.declared_currency || ''}`}
      </p>)}
      <p>{plan.consignment_change.notice}</p>
      {plan.state === 'accept' && hasPermission(identity, 'orders.update') && <Button loading={busy} onClick={() => run(async () => {
        await caseRequest(`/${c.id}/consignment-change`, { plan_id: plan.id });
      })}>Thực hiện đúng phương án đã chấp thuận</Button>}
    </>} />}
    {plan?.vas_change && <Alert style={{ marginTop: 12 }} type="info" title={`Hủy dịch vụ ${plan.vas_change.service_name}`} description={<>
      <p>{plan.vas_change.input.reason}</p>
      {plan.vas_change.input.task_ids && <ul>{plan.vas_change.package_ids?.map(id => <li key={id}>Kiện #{id}</li>)}</ul>}
      <p>{plan.vas_change.notice}</p>
      {plan.state === 'accept' && hasPermission(identity, 'orders.update') && <Button loading={busy} onClick={() => run(async () => {
        await caseRequest(`/${c.id}/value-added-change`, { plan_id: plan.id });
      })}>Thực hiện hủy dịch vụ đã chấp thuận</Button>}
    </>} />}
    {editable && <Modal className="sc-create-modal" open={open} title="Soạn phương án công khai cho khách" width={980} footer={null} onCancel={() => { if (!busy) setOpen(false); }}><Form name={`public-plan-${c.id}`} layout="vertical" disabled={busy} initialValues={{ requires_acceptance: false }} onValuesChange={() => onDirtyChange?.(true)} onFinish={data => run(async () => { await caseRequest(`/${c.id}/publish-plan`, { ...data, version: c.version, idempotency_key: key }); setKey(crypto.randomUUID()); onDirtyChange?.(false); setOpen(false); })}>
      <Form.Item name="summary" label="Nội dung phương án công khai" rules={[{ required: true, min: 10, message: 'Ghi phương án, điều kiện và thông tin khách được phép xem.' }]}><Input.TextArea rows={3} maxLength={5000} /></Form.Item>
      <Form.Item name="requires_acceptance" valuePropName="checked"><Checkbox>Cần khách xác nhận trước khi thực hiện</Checkbox></Form.Item>
      {c.resolution?.plan === 'source_update' && hasPermission(identity, 'orders.update') && <Form.Item name="consignment_change" rules={[{
        validator: (_, value?: ConsignmentChangeInput) => {
          const valid = value?.operation && value.expected_version
            && (value.operation !== 'split' || value.split_item_ids?.length)
            && (value.operation !== 'exclude' || (value.exclude_item_ids?.length && value.shop_confirmed_non_delivery));
          return !value || valid ? Promise.resolve() : Promise.reject(new Error('Tải khai báo và chọn đủ nội dung thay đổi.'));
        },
      }]}><ConsignmentChangeComposer orderId={c.order?.id} /></Form.Item>}
      {c.resolution?.plan === 'source_update' && hasPermission(identity, 'orders.update') && <Form.Item name="vas_change" rules={[{
        validator: (_, value) => !value || (value.request_id && value.task_ids?.length !== 0 && value.no_work_performed && value.reason?.trim().length >= 10)
          ? Promise.resolve() : Promise.reject(new Error('Chọn dịch vụ, phạm vi hủy, xác nhận chưa thực hiện và ghi đủ lý do gửi khách.')),
      }]}><ValueAddedChangeComposer orderId={c.order?.id} /></Form.Item>}
      <Space wrap><Button htmlType="submit" type="primary" loading={busy}>Gửi phương án cho khách</Button><small>Thay đổi nguồn/đổi/trả luôn cần xác nhận theo điều kiện backend.</small></Space>
    </Form></Modal>}
  </section>;
}
