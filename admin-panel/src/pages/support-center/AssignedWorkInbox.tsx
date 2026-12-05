import { Alert, Button, Empty, Form, Input, Modal, Select, Spin, Table, Tag } from 'antd';
import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import { caseRequest, date, departments, type WorkItem } from './api';

type AssignedWork = WorkItem & { case: { id: number; code: string; title: string; status: string }; order_code?: string };
type Detail = { work: AssignedWork; case: AssignedWork['case']; instruction: string; source_url: string; source_action_url: string; items: { id: number; product_name: string; quantity: number }[]; trackings: { id: number; tracking_number: string }[] };
const labels: Record<string, string> = { pending: 'Chưa nhận việc', verifying: 'Đang xác minh', waiting_shop: 'Chờ shop', waiting_partner: 'Chờ đối tác', accepted: 'Đã có phản hồi', rejected: 'Từ chối có căn cứ', completed: 'Đã hoàn thành' };
export function AssignedWorkInbox() {
  const [rows, setRows] = useState<AssignedWork[]>(); const [detail, setDetail] = useState<Detail>(); const [selected, setSelected] = useState<number>();
  const [error, setError] = useState(''); const [busy, setBusy] = useState(false); const [proof, setProof] = useState<number>();
  const load = async () => { const result = await caseRequest<{ data: AssignedWork[] }>('/my-work'); setRows(result.data); };
  useEffect(() => { let active = true; void caseRequest<{ data: AssignedWork[] }>('/my-work').then(r => { if (active) setRows(r.data); }).catch(e => { if (active) setError(e.message); }); return () => { active = false; }; }, []);
  useEffect(() => { if (!selected) return; let active = true; void caseRequest<Detail>(`/my-work/${selected}`).then(r => { if (active) { setDetail(r); setProof(r.work.evidence_attachment_id); } }).catch(e => { if (active) setError(e.message); }); return () => { active = false; }; }, [selected]);
  const run = async (work: () => Promise<unknown>) => { if (busy) return; setBusy(true); setError(''); try { await work(); await load(); if (selected) { const r = await caseRequest<Detail>(`/my-work/${selected}`); setDetail(r); setProof(r.work.evidence_attachment_id); } } catch (e) { setError(e instanceof Error ? e.message : 'Không thực hiện được công việc.'); } finally { setBusy(false); } };
  return <section className="sc-work-inbox"><h2>Công việc của tôi và bộ phận</h2><p>Nhận công việc đúng bộ phận, cập nhật kết quả và chứng cứ. Việc đổi trạng thái không tự sửa dữ liệu nguồn.</p>{error && <Alert type="error" title={error} />}
    <Button onClick={() => void run(async () => {})} disabled={busy}>Làm mới công việc</Button>
    <Table<AssignedWork> rowKey="id" loading={!rows && !error} dataSource={rows} pagination={{ pageSize: 15 }} locale={{ emptyText: <Empty description="Không có công việc đang chờ bạn hoặc bộ phận" /> }} scroll={{ x: 680 }} columns={[
      { title: 'Công việc / yêu cầu', key: 'title', render: (_, w) => <><Button type="link" onClick={() => { setDetail(undefined); setSelected(w.id); }}>{w.title}</Button><small>{w.case.code} · {w.order_code}</small></> },
      { title: 'Bộ phận', dataIndex: 'department', render: d => departments[d] }, { title: 'Tiến độ', dataIndex: 'status', render: s => <Tag>{labels[s] || 'Đang xử lý'}</Tag> }, { title: 'Hạn', dataIndex: 'due_at', render: date },
    ]} />
    <Modal centered width={760} open={!!selected} onCancel={() => { if (!busy) { setSelected(undefined); setDetail(undefined); } }} footer={null} className="sc-create-modal" title={detail?.work.title || 'Công việc được giao'} destroyOnHidden>
      {!detail ? <Spin /> : <><p>{detail.case.code} · {detail.instruction}</p><p><Link to={detail.source_url}>Xem dữ liệu nguồn ↗</Link> · <Link to={detail.source_action_url}>Thực hiện tại module nghiệp vụ ↗</Link></p><details><summary>Sản phẩm và vận đơn liên quan</summary>{detail.items.map(i => <p key={i.id}>{i.product_name} · {i.quantity}</p>)}{detail.trackings.map(t => <p key={t.id}>{t.tracking_number}</p>)}</details>
        {!detail.work.assigned_to ? <Button type="primary" loading={busy} onClick={() => void run(() => caseRequest(`/my-work/${selected}/claim`, { version: detail.work.version }))}>Nhận công việc</Button> : <Form key={detail.work.version} layout="vertical" disabled={busy || ['completed', 'rejected'].includes(detail.work.status)} initialValues={detail.work} onFinish={data => void run(() => caseRequest(`/my-work/${selected}/update`, { version: detail.work.version, status: data.status, result: data.result, external_reference: data.external_reference, evidence_attachment_id: proof }))}>
          <Form.Item name="status" label="Tiến độ"><Select options={Object.entries(labels).filter(([key]) => key !== 'pending').map(([value, label]) => ({ value, label }))} /></Form.Item><Form.Item name="result" label="Kết quả xác minh"><Input.TextArea rows={4} /></Form.Item><Form.Item name="external_reference" label="Mã giao nhận / nghiệp vụ nguồn"><Input /></Form.Item>
          <label className="sc-inline-upload">Chứng cứ công việc (nội bộ)<input aria-label="Chứng cứ công việc được giao" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" disabled={busy || ['completed', 'rejected'].includes(detail.work.status)} onChange={e => { const file = e.target.files?.[0]; e.target.value = ''; if (!file) return; if (file.size > 5 * 1024 * 1024) { setError('Tệp tối đa 5 MB.'); return; } void run(async () => { const data = new FormData(); data.append('files[]', file); const r = await caseRequest<{ attachments: { id: number }[] }>(`/my-work/${selected}/attachments`, data); const id = r.attachments[0]?.id; if (id) { await caseRequest(`/my-work/${selected}/update`, { version: detail.work.version, status: detail.work.status, evidence_attachment_id: id }); setProof(id); } }); }} /></label>{proof && <p>Đã chọn chứng cứ cho công việc.</p>}<Button type="primary" htmlType="submit" loading={busy}>Lưu kết quả công việc</Button>
        </Form>}
      </>}
    </Modal>
  </section>;
}
