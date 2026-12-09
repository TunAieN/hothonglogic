import { Alert, Button, Form, Input, Modal, Space, Tag } from 'antd';
import { EvidenceGallery } from './EvidenceGallery';
import { useState } from 'react';
import { caseRequest, departments, type CaseDetail } from './api';

type Props = { value: CaseDetail; busy: boolean; run: (work: () => Promise<unknown>) => Promise<void>; canReview?: boolean; onDirtyChange?: (dirty: boolean) => void; initialResultId?: number; onResultClose?: () => void };
export function WorkResultPanel({ value: c, busy, run, canReview = true, onDirtyChange, initialResultId, onResultClose }: Props) {
  const [form] = Form.useForm();
  const [selected, setSelected] = useState<number | undefined>(initialResultId);
  const [key, setKey] = useState(() => crypto.randomUUID());
  const [dirty, setDirty] = useState(false);
  const [guard, context] = Modal.useModal();
  const close = () => {
    if (busy) return;
    const discard = () => { setSelected(undefined); setDirty(false); form.resetFields(); onDirtyChange?.(false); onResultClose?.(); };
    if (dirty) guard.confirm({ title: 'Bỏ nhận xét chưa lưu?', okText: 'Bỏ bản nháp', cancelText: 'Tiếp tục soạn', onOk: discard }); else discard();
  };
  const events = c.work_results || [];
  return <>{context}{events.length > 0 && <Alert type="info" showIcon title="Đã nhận kết quả xác minh — CSKH cần xem xét phương án" description="Công việc chuyên môn đã trả kết quả; hồ sơ vẫn do CSKH quản lý và chưa tự đóng." />}{events.map(event => {
    const work = c.work_items?.find(work => work.id === event.work_id);
    const proof = c.attachments.find(file => file.id === work?.evidence_attachment_id);
    return <article className="sc-returned-result" key={event.id}><Space><Tag>{departments[event.department]}</Tag><strong>{work?.title || 'Kết quả công việc'}</strong></Space><p>{work?.result || 'Xem kết quả theo quyền được cấp.'}</p><Space wrap>{proof && <EvidenceGallery caseId={c.id} files={[proof]}/>}{canReview && c.investigation?.procedure?.can_manage && <Button type="primary" disabled={busy} onClick={() => setSelected(event.id)}>Xem xét / yêu cầu bổ sung</Button>}</Space></article>;
  })}<Modal className={c.module === 'customer' ? 'csr-secondary' : 'sc-create-modal'} centered open={!!selected} title="CSKH tiếp nhận kết quả chuyên môn" width={900} footer={null} onCancel={close} keyboard={!busy} mask={{ closable: !busy }} forceRender={c.module !== 'customer'}><Form form={form} layout="vertical" disabled={busy} onValuesChange={() => { setDirty(true); onDirtyChange?.(true); }} onFinish={data => run(async () => {
    await caseRequest(`/${c.id}/work-results`, { ...data, result_action_id: selected, version: c.version, idempotency_key: key });
    setSelected(undefined); setKey(crypto.randomUUID()); setDirty(false); form.resetFields(); onDirtyChange?.(false); onResultClose?.();
  })}><Form.Item name="note" label="Nhận xét, căn cứ hoặc thông tin cần làm rõ" rules={[{ required: true, min: 5 }]}><Input.TextArea rows={4} maxLength={3000} /></Form.Item><Space wrap><Button type="primary" onClick={() => { form.setFieldValue('decision', 'review'); form.submit(); }}>Đã xem, tiếp tục phương án</Button><Button onClick={() => { form.setFieldValue('decision', 'clarify'); form.submit(); }}>Yêu cầu xác minh bổ sung</Button><Button disabled={busy} onClick={close}>Quay lại hồ sơ</Button></Space><Form.Item name="decision" initialValue="review" hidden><Input /></Form.Item></Form></Modal></>;
}
