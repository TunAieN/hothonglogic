import { Alert, Button, DatePicker, Form, Input, Modal, Radio, Select } from 'antd';
import { useState } from 'react';
import { caseRequest, departments, type CooperationContext, type SupportGroup } from './api';
import type { ProcedureStep } from './InvestigationPanel';
import { ActionEvidencePicker } from './ActionEvidencePicker';

type Props = { value: CooperationContext; catalog?: Record<string, SupportGroup>; parentWorkId?: number; busy: boolean; run: (work: () => Promise<unknown>) => Promise<void>; step?: ProcedureStep; disabled?: boolean; canAssign?: boolean; onDirtyChange?: (dirty: boolean) => void; open?: boolean; onOpenChange?: (open: boolean) => void; hideTrigger?: boolean };
export function CooperationWorkForm({ value: c, catalog, busy, run, step, disabled, canAssign = true, onDirtyChange, parentWorkId, open: controlledOpen, onOpenChange, hideTrigger }: Props) {
  const initialDepartment = step?.department || ((c.module === 'customer' || parentWorkId) ? catalog?.[c.group || '']?.departments?.[0] || (c.order ? 'sales' : 'customer_service') : 'customer_service');
  const [key, setKey] = useState(() => crypto.randomUUID());
  const [department, setDepartment] = useState(initialDepartment);
  const [localOpen, setLocalOpen] = useState(false);
  const open = controlledOpen ?? localOpen;
  const setOpen = (value: boolean) => { setLocalOpen(value); onOpenChange?.(value); };
  const [mode, setMode] = useState(initialDepartment === 'sales' ? 'owner' : 'queue');
  const [dirty, setDirty] = useState(false);
  const [confirmation, context] = Modal.useModal();
  const [form] = Form.useForm();
  const options = step?.department ? [step.department] : c.module === 'customer' || parentWorkId ? Object.keys(departments) : [...new Set(['customer_service', ...(catalog?.[c.group || '']?.departments || ['sales', 'china_warehouse', 'vietnam_warehouse', 'operations', 'accounting'])])];
  const close = () => { if (busy) return; if (dirty) confirmation.confirm({ title: 'Bỏ bản nháp giao việc?', content: 'Nội dung chưa giao sẽ bị bỏ. Tài liệu đã tải vẫn được lưu trong hồ sơ.', okText: 'Bỏ bản nháp', cancelText: 'Tiếp tục soạn', onOk: () => { form.resetFields(); setDirty(false); onDirtyChange?.(false); setOpen(false); } }); else setOpen(false); };
  return <>{context}{!hideTrigger && <Button type="primary" disabled={busy || disabled} onClick={() => setOpen(true)}>{step ? `Giao việc: ${step.title}` : 'Tạo công việc phối hợp'}</Button>}<Modal className="csr-secondary" open={open} centered width={980} title="Tạo công việc phối hợp" footer={null} onCancel={close} mask={{ closable: !busy }} keyboard={!busy} closable={!busy} forceRender={c.module !== 'customer'}>
    <div className="csr-dialog-context"><strong>{c.code}</strong><span>{c.order?.order_code || 'Không liên kết đơn'} · CSKH: {c.assignee?.name || 'Chưa phân công'}</span></div>
    <Alert type="info" showIcon title="Giao công việc, giữ nguyên CSKH quản lý hồ sơ" description="Kết quả và chứng cứ được trả về CSKH hiện tại. Giao việc không đóng hồ sơ và không đổi người mua chính của Order." />
    <Form form={form} name={`cooperate-${c.id}-${parentWorkId ? 'work-'+parentWorkId : step?.key || 'case'}`} layout="vertical" disabled={busy || disabled || ['resolved', 'closed', 'rejected'].includes(c.status)} initialValues={{ department: initialDepartment, kind: step?.kind || kinds[initialDepartment]?.[0].value, assignment_mode: mode, title: step?.title, details: { reason: step?.instruction } }} onValuesChange={() => { setDirty(true); onDirtyChange?.(true); }} onFinish={data => run(async () => {
      const kind = step?.kind || data.kind || kinds[data.department][0].value;
      const { assigned_to, ...fields } = data;
      await caseRequest(parentWorkId ? `/my-work/${parentWorkId}/cooperate` : `/${c.id}/work-items`, { ...fields, ...(mode === 'person' ? { assigned_to } : {}), due_at: data.due_at?.toISOString() || null, kind, ...(!parentWorkId ? { required: true } : {}), details: { ...data.details, ...(step ? { procedure_step: step.key } : {}) }, idempotency_key: key });
      setKey(crypto.randomUUID()); form.resetFields(); setDirty(false); onDirtyChange?.(false); setOpen(false);
    })}>
      <div className="csr-two-fields"><Form.Item name="department" label="Bộ phận phối hợp" rules={[{ required: true }]}><Select disabled={!!step || busy} options={options.map(value => ({ value, label: departments[value] }))} onChange={value => { setDepartment(value); setMode(value === 'sales' ? 'owner' : 'queue'); form.setFieldValue('assignment_mode', value === 'sales' ? 'owner' : 'queue'); form.setFieldValue('assigned_to', undefined); form.setFieldValue('kind', kinds[value]?.[0].value); }} /></Form.Item><Form.Item name="due_at" label="Hạn xử lý"><DatePicker showTime classNames={{ popup: { root: 'csf-date-popup' } }} placeholder="Để trống áp dụng SLA theo loại việc" /></Form.Item></div>
      {!step && <Form.Item name="kind" label="Loại công việc"><Select placeholder="Xác minh theo bộ phận" options={kinds[department]} /></Form.Item>}
      {!step && <Form.Item name="priority" label="Độ ưu tiên" initialValue="normal"><Select options={[{value:'low',label:'Thấp'},{value:'normal',label:'Bình thường'},{value:'high',label:'Cao'},{value:'urgent',label:'Khẩn cấp'}]} /></Form.Item>}
      {department === 'sales' && <div className="csr-owner-suggestion"><span>Người mua phụ trách toàn Order</span><strong>{c.purchase_assignment?.owner?.name || 'Chưa được phân công'}</strong>{!c.purchase_assignment?.available && <small>Không có người đủ điều kiện: hệ thống chuyển đúng hàng đợi Mua hàng.</small>}</div>}
      <Form.Item name="assignment_mode" label="Cách giao việc"><Radio.Group className="csr-assignment-options" onChange={e => { setMode(e.target.value); form.setFieldValue('assigned_to', undefined); }} options={[...(department === 'sales' ? [{ value: 'owner', label: 'Ưu tiên người mua phụ trách Order' }] : []), { value: 'queue', label: 'Gửi hàng đợi bộ phận' }, ...(canAssign ? [{ value: 'person', label: 'Chọn nhân viên đủ quyền' }] : [])]} /></Form.Item>
      <Form.Item hidden={mode !== 'person'} name="assigned_to" label="Nhân viên nhận trực tiếp" rules={mode === 'person' ? [{ required: true, message: 'Chọn người nhận hoặc chuyển sang hàng đợi.' }] : []}><Select allowClear options={c.assignees.filter(u => u.department === department).map(u => ({ value: u.id, label: u.name }))} /></Form.Item>
      <Form.Item name="title" label="Tên công việc" rules={[{ required: true, min: 5 }]}><Input maxLength={255} /></Form.Item>
      <Form.Item name={['details', 'reason']} label="Mục tiêu và nội dung cần xác minh"><Input.TextArea rows={4} maxLength={10000} /></Form.Item>
      <Form.Item name="evidence_attachment_id" label="Tài liệu nguồn cho công việc (nếu có)"><ActionEvidencePicker caseValue={c} busy={busy} run={run} sharing="internal" uploadPath={parentWorkId ? `/my-work/${parentWorkId}/attachments` : undefined} /></Form.Item>
      <div className="csr-dialog-footer"><Button disabled={busy} onClick={close}>Hủy</Button><Button htmlType="submit" type="primary" loading={busy}>Giao công việc</Button></div>
    </Form></Modal></>;
}

const kinds: Record<string, {value: string; label: string}[]> = {
  customer_service: [{value:'customer_verification',label:'Xác minh thông tin với khách'}], sales: [{value:'shop_verification',label:'Xác minh SKU / điều kiện với shop'}], operations: [{value:'partner_claim',label:'Xác minh vận chuyển / đối tác'}], accounting: [{value:'financial_verification',label:'Đối chiếu thanh toán / chứng từ'}],
  china_warehouse: [{value:'warehouse_verification',label:'Xác minh kiện kho TQ'},{value:'missing_items',label:'Đối chiếu SKU và số lượng'},{value:'damage',label:'Xác minh hư hỏng'}], vietnam_warehouse: [{value:'warehouse_verification',label:'Xác minh kiện kho VN'},{value:'missing_items',label:'Đối chiếu SKU và số lượng'},{value:'missing_package',label:'Đối chiếu kiện chưa nhận'},{value:'damage',label:'Xác minh hư hỏng'}],
};
