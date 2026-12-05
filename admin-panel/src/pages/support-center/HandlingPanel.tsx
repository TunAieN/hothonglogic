import { Alert, Button, Card, Form, Input, InputNumber, Select, Space, Tag } from 'antd';
import { useEffect, useState } from 'react';
import { caseRequest, date, departments, money, type CaseDetail, type WorkItem } from './api';
import dayjs from 'dayjs';
import type { Guidance } from './InvestigationPanel';

const causes = { unknown: 'Chưa xác định', shop_shortage: 'Shop gửi thiếu / sai', cn_inspection: 'Kiểm hàng kho Trung Quốc', packing: 'Đóng gói', transport_loss: 'Thất lạc vận chuyển', wrong_receipt: 'Nhận hoặc kiểm nhầm', damage: 'Hư hỏng', customer_request: 'Yêu cầu khách hàng', shop_cancel_accepted: 'Shop đồng ý hủy', shop_cancel_rejected: 'Shop từ chối hủy' };
const parties = { unknown: 'Chưa xác định', shop: 'Shop', china_warehouse: 'Kho Trung Quốc', carrier: 'Đối tác vận chuyển', vietnam_warehouse: 'Kho Việt Nam', domestic_delivery: 'Giao nội địa', customer: 'Khách hàng', viettrung: 'VietTrung' };
const plans = { investigate: 'Tiếp tục tra soát', cancel: 'Hủy sau khi nguồn đủ điều kiện', reship: 'Gửi bù', exchange: 'Đổi hàng', return: 'Trả hàng', refund: 'Hoàn tiền phần đủ điều kiện', compensate: 'Bồi thường', reject_claim: 'Từ chối có căn cứ', continue_delivery: 'Tiếp tục giao phần được phép' };
const kinds = { customer_verification: 'Xác minh với khách', shop_verification: 'Làm việc với shop', warehouse_verification: 'Đối chiếu tại kho', partner_claim: 'Khiếu nại đối tác', reshipment: 'Theo dõi hàng gửi bù', return: 'Trả hàng', exchange: 'Đổi hàng', damage: 'Xác minh hư hỏng', missing_items: 'Kiểm thiếu / sai SKU', missing_package: 'Tra soát kiện thiếu' };
const states = { pending: 'Chờ thực hiện', verifying: 'Đang xác minh', waiting_shop: 'Chờ shop', waiting_partner: 'Chờ đối tác', accepted: 'Đã được chấp nhận', rejected: 'Từ chối có căn cứ', reshipping: 'Đang gửi bù', received: 'Hàng bổ sung đã nhận', returned: 'Đã trả hàng', completed: 'Hoàn tất' };
const options = (items: Record<string, string>) => Object.entries(items).map(([value, label]) => ({ value, label }));
type Props = { value: CaseDetail; permissions: string[]; actorId?: number; busy: boolean; run: (work: () => Promise<unknown>) => Promise<void>; onDirtyChange?: (value: boolean) => void; workSuggestion?: Guidance['suggested_work'][number]; onWorkCreated?: () => void };

function WorkCard({ work, ...props }: Props & { work: WorkItem }) {
  return <Card size="small" title={work.title} extra={<Tag>{states[work.status as keyof typeof states]}{work.required ? ' · Bắt buộc' : ''}</Tag>}>
    <p>{kinds[work.kind as keyof typeof kinds]} · {departments[work.department] || work.department} · {work.external_party} {work.external_reference}</p><p>Hạn phản hồi: {date(work.due_at)}</p>{work.completed_by && <p>Hoàn tất bởi #{work.completed_by} · {date(work.completed_at)}</p>}
    {props.permissions.includes('update') && !['resolved', 'closed', 'rejected'].includes(props.value.status) ? <Form name={`work-${work.id}`} key={`${work.id}-${work.version}`} layout="vertical" initialValues={{ ...work, due_at: work.due_at ? dayjs(work.due_at).format('YYYY-MM-DDTHH:mm') : undefined }} disabled={props.busy} onValuesChange={() => props.onDirtyChange?.(true)} onFinish={data => props.run(async () => { await caseRequest(`/${props.value.id}/work-items/${work.id}`, { ...data, due_at: data.due_at ? new Date(data.due_at).toISOString() : null, version: work.version }); props.onDirtyChange?.(false); })}>
      <Form.Item name="status" label="Tiến độ công việc"><Select options={options(states)} /></Form.Item>
      <Form.Item name="result" label="Kết quả xác minh (nội bộ)"><Input.TextArea rows={2} /></Form.Item>
      <Form.Item name="external_reference" label="Mã đối chiếu / vận đơn bổ sung"><Input /></Form.Item>
      {work.kind === 'partner_claim' && <div className="sc-form-grid"><Form.Item name={['details', 'claim_amount_vnd']} label="Số tiền yêu cầu đối tác"><InputNumber min={0} precision={0} /></Form.Item><Form.Item name={['details', 'accepted_amount_vnd']} label="Số tiền đối tác chấp nhận"><InputNumber min={0} precision={0} /></Form.Item></div>}
      {work.kind === 'reshipment' && <Form.Item name={['details', 'tracking_number']} label="Vận đơn gửi bù"><Input /></Form.Item>}
      {props.permissions.includes('assign') && <Form.Item name="assigned_to" label="Nhân viên phụ trách"><Select allowClear options={props.value.assignees.filter(u => u.department === work.department).map(u => ({ value: u.id, label: u.name }))} /></Form.Item>}
      <Form.Item name="due_at" label="Hạn phản hồi"><Input type="datetime-local" /></Form.Item>
      <Form.Item name="evidence_attachment_id" label="Bằng chứng kết quả"><Select allowClear options={props.value.attachments.map(a => ({ value: a.id, label: a.name }))} /></Form.Item>
      <Button htmlType="submit" loading={props.busy}>Lưu tiến độ</Button>
    </Form> : <p>{work.result}</p>}
  </Card>;
}

export function HandlingPanel(props: Props) {
  const { value: c, permissions, actorId, busy, run } = props;
  const [form] = Form.useForm();
  useEffect(() => { if (props.workSuggestion) form.setFieldsValue({ ...props.workSuggestion, assigned_to: undefined }); }, [form, props.workSuggestion]);
  const [resolutionForm] = Form.useForm();
  const [dirtyForms, setDirtyForms] = useState<Record<string, boolean>>({});
  const dirty = Object.values(dirtyForms).some(Boolean);
  const { onDirtyChange } = props;
  useEffect(() => { onDirtyChange?.(dirty); }, [dirty, onDirtyChange]);
  const track = (name: string, value: boolean) => setDirtyForms(previous => ({ ...previous, [name]: value }));
  const [key, setKey] = useState(() => crypto.randomUUID());
  const kind = Form.useWatch('kind', form);
  const department = Form.useWatch('department', form);
  const terminal = ['resolved', 'closed', 'rejected'].includes(c.status);
  const editable = permissions.includes('update') && !terminal;
  return <Space orientation="vertical" style={{ width: '100%' }}>
    <Alert type="info" showIcon title={c.type === 'cancel' ? 'Xác minh mua hàng, kết quả shop và nghĩa vụ tài chính trước khi hủy.' : c.type === 'cn_warehouse' ? 'Đối chiếu mã và chủ kiện tại kho Trung Quốc.' : c.category === 'missing_package' ? 'Tra soát kiện thiếu theo phiếu nhận; chỉ scan thực tế khi kiện về.' : 'Xác minh số lượng, SKU, hư hỏng và trách nhiệm từ chứng cứ nguồn.'} description="Công việc và kết luận điều tra chỉ hiển thị nội bộ. Gửi kết luận công khai cho khách ở phần kết quả xử lý và trao đổi." />
    <Card title="Nguyên nhân, trách nhiệm & phương án">
      {editable && c.investigation && !c.resolution?.approved_by && !c.refunds.some(r => r.status !== 'rejected') && <Button size="small" onClick={() => { resolutionForm.setFieldsValue({ plan: c.investigation!.guidance.plan, findings: `Bản nháp cần nhân viên xác minh · ${date(c.investigation!.observed_at)}. ${c.investigation!.guidance.reason}\nCần bổ sung: ${c.investigation!.guidance.missing.join('; ')}` }); track('resolution', true); }}>Dùng dữ liệu nguồn làm bản nháp xác minh</Button>}
      {c.resolution?.approved_by && <Tag color="green">Phương án đã duyệt · Ngân sách bồi thường {money(c.resolution.compensation_limit_vnd)}</Tag>}
      {editable ? <Form form={resolutionForm} name={`resolution-${c.id}`} key={c.resolution?.version || 0} layout="vertical" initialValues={c.resolution || { root_cause: 'unknown', responsible_party: 'unknown', plan: 'investigate', compensation_limit_vnd: 0 }} disabled={busy || !!c.refunds.some(r => r.status !== 'rejected')} onValuesChange={() => track('resolution', true)} onFinish={data => run(async () => { await caseRequest(`/${c.id}/resolution`, { ...data, action: 'propose', version: c.resolution?.version || 0 }); track('resolution', false); })}>
        <div className="sc-form-grid"><Form.Item name="root_cause" label="Nguyên nhân" rules={[{ required: true }]}><Select options={options(causes)} /></Form.Item><Form.Item name="responsible_party" label="Bên chịu trách nhiệm" rules={[{ required: true }]}><Select options={options(parties)} /></Form.Item><Form.Item name="plan" label="Phương án" rules={[{ required: true }]}><Select options={options(plans)} /></Form.Item><Form.Item name="compensation_limit_vnd" label="Ngân sách bồi thường đề nghị (VND)"><InputNumber min={0} max={999999999999} precision={0} style={{ width: '100%' }} /></Form.Item></div>
        <Form.Item name="findings" label="Kết quả xác minh và căn cứ" rules={[{ required: true, message: 'Vui lòng nhập kết quả xác minh và căn cứ.' }, { min: 10, message: 'Kết quả xác minh cần ít nhất 10 ký tự.' }]}><Input.TextArea rows={3} /></Form.Item><Form.Item name="evidence_attachment_id" label="Chứng cứ quyết định" rules={[{ required: true, message: 'Vui lòng chọn chứng cứ cho phương án xử lý.' }]}><Select options={c.attachments.map(a => ({ value: a.id, label: a.name }))} /></Form.Item>
        <Button htmlType="submit" loading={busy}>Đề xuất phương án</Button>
      </Form> : <p>{c.resolution?.findings || 'Chưa có phương án.'}</p>}
      {!terminal && c.resolution && !c.resolution.approved_by && permissions.includes('approve') && actorId && c.resolution.proposed_by !== actorId && <Button type="primary" loading={busy} onClick={() => run(() => caseRequest(`/${c.id}/resolution`, { action: 'approve', version: c.resolution!.version }))}>Phê duyệt phương án</Button>}
    </Card>
    {(c.work_items || []).map(work => <WorkCard key={work.id} work={work} {...props} onDirtyChange={value => track(`work-${work.id}`, value)} />)}
    {editable && <Card title="Giao công việc phối hợp"><Form name={`new-work-${c.id}`} form={form} layout="vertical" disabled={busy} initialValues={{ kind: c.type === 'cancel' ? 'shop_verification' : c.category === 'missing_package' ? 'missing_package' : 'warehouse_verification', department: c.department }} onValuesChange={() => track('new-work', true)} onFinish={data => run(async () => { await caseRequest(`/${c.id}/work-items`, { ...data, due_at: data.due_at ? new Date(data.due_at).toISOString() : null, required: true, idempotency_key: key }); form.resetFields(); setKey(crypto.randomUUID()); track('new-work', false); props.onWorkCreated?.(); })}>
      <div className="sc-form-grid"><Form.Item name="kind" label="Công việc" rules={[{ required: true }]}><Select options={options(kinds)} /></Form.Item><Form.Item name="department" label="Bộ phận" rules={[{ required: true }]}><Select options={options({ ...departments, operations: 'Vận hành' })} /></Form.Item></div>
      <Form.Item name="title" label="Nội dung cần thực hiện" rules={[{ required: true, min: 5 }]}><Input /></Form.Item>
      {permissions.includes('assign') && <Form.Item name="assigned_to" label="Nhân viên phụ trách"><Select allowClear options={c.assignees.filter(u => u.department === department).map(u => ({ value: u.id, label: u.name }))} /></Form.Item>}
      {['shop_verification', 'partner_claim', 'reshipment', 'return', 'exchange'].includes(kind) && <><Form.Item name="external_party" label="Shop / đối tác"><Input /></Form.Item><Form.Item name="external_reference" label="Mã khiếu nại / vận đơn"><Input /></Form.Item></>}
      {kind === 'partner_claim' && <div className="sc-form-grid"><Form.Item name={['details', 'claim_amount_vnd']} label="Số tiền yêu cầu đối tác"><InputNumber min={0} precision={0} /></Form.Item><Form.Item name={['details', 'accepted_amount_vnd']} label="Số tiền đối tác chấp nhận"><InputNumber min={0} precision={0} /></Form.Item></div>}
      {['missing_items', 'damage'].includes(kind) && <div className="sc-form-grid">{[['sku', 'SKU / màu / kích cỡ'], ['expected_quantity', 'Dự kiến'], ['received_quantity', 'Thực nhận'], ['missing_quantity', 'Thiếu'], ['damaged_quantity', 'Hư hỏng']].map(([name, label]) => <Form.Item key={name} name={['details', name]} label={label}>{name === 'sku' ? <Input /> : <InputNumber min={0} precision={0} />}</Form.Item>)}</div>}
      <Form.Item name="due_at" label="Hạn phản hồi"><Input type="datetime-local" /></Form.Item>
      <Button htmlType="submit" loading={busy}>Thêm công việc bắt buộc</Button>
    </Form></Card>}
  </Space>;
}
