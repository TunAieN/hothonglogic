import { Alert, Button, Empty, Modal, Select, Space, Tag } from 'antd';
import { useState } from 'react';
import { Link } from 'react-router';
import { caseRequest, date, departments, statuses, type CaseDetail, type CaseRow, type Workspace } from './api';
import { moduleRequest } from './moduleApi';
import { IncidentCreateForm } from './IncidentCreateForm';

export function RelatedCasesPanel({ value: c, permissions, busy, run }: { value: CaseDetail; permissions: string[]; busy: boolean; run: (work: () => Promise<unknown>) => Promise<void> }) {
  const incident = c.module === 'incidents';
  const [options, setOptions] = useState<CaseRow[]>([]);
  const [target, setTarget] = useState<number>();
  const [create, setCreate] = useState(false);
  const [error, setError] = useState('');
  const search = async (q: string) => { try { const result = await moduleRequest<Workspace>(incident ? 'customer' : 'incidents', `?q=${encodeURIComponent(q)}`); setOptions(result.data); setError(''); } catch (e) { setError(e instanceof Error ? e.message : 'Không thể tra cứu.'); } };
  return <section className="sc-related"><h3>{incident ? 'Yêu cầu khách hàng liên quan' : 'Sự cố liên quan'}</h3><p>{incident ? 'Kết quả điều tra được CSKH theo dõi; không tự đóng yêu cầu khách.' : 'Chỉ liên kết khi có sự cố đã ghi nhận. Công việc kiểm tra thông thường không bắt buộc tạo sự cố.'}</p>
    {c.related_cases?.length ? c.related_cases.map(r => <article key={r.id}><Link to={r.url}>{r.code} · {r.title} ↗</Link> <Tag>{statuses[r.status]}</Tag><p>{departments[r.department]} · {r.assignee?.name || 'Chưa phân công'} · {date(r.updated_at)}</p>{r.result && <p>Kết luận: {r.result}</p>}{r.work_items.map(w => <p key={w.id}>{w.title} · {({ completed: 'Đã hoàn tất', rejected: 'Từ chối có căn cứ', waiting_shop: 'Chờ shop', waiting_partner: 'Chờ đối tác', verifying: 'Đang xác minh', pending: 'Chưa thực hiện' } as Record<string, string>)[w.status] || 'Đang xử lý'}{w.result ? ` · ${w.result}` : ''}{w.evidence_attachment_id && permissions.includes('update') && <Button size="small" disabled={busy || ['closed', 'rejected'].includes(c.status)} onClick={() => run(() => caseRequest(`/${c.id}/linked-evidence`, { related_id: r.id, attachment_id: w.evidence_attachment_id }))}>Dùng chứng cứ này làm căn cứ nội bộ</Button>}</p>)}</article>) : <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={incident ? 'Sự cố có thể xử lý độc lập với yêu cầu khách.' : 'Chưa liên kết sự cố; CSKH vẫn xử lý yêu cầu bình thường.'} />}
    {error && <Alert type="error" title={error} />}
    {permissions.includes('update') && !['closed', 'rejected'].includes(c.status) && <Space wrap><Select style={{ width: 330, maxWidth: '100%' }} aria-label="Tìm hồ sơ liên kết" showSearch filterOption={false} allowClear placeholder="Tìm mã hồ sơ hoặc mã đơn cùng nguồn" onSearch={q => void search(q)} onOpenChange={open => { if (open) void search(c.order?.order_code || ''); }} options={options.map(r => ({ value: r.id, label: `${r.code} · ${r.title}` }))} onChange={setTarget} value={target} /><Button disabled={!target || busy} onClick={() => run(async () => { await caseRequest(`/${c.id}/links`, { related_id: target }); setTarget(undefined); })}>Liên kết hồ sơ đã có</Button>{!incident && <Button onClick={() => setCreate(true)}>Ghi nhận sự cố thực tế</Button>}</Space>}
    <Modal className="sc-create-modal" width={680} title="Ghi nhận sự cố và liên kết yêu cầu" open={create} onCancel={() => { if (!busy) setCreate(false); }} footer={null} centered destroyOnHidden><IncidentCreateForm support={c} busy={busy} run={run} onCreated={() => setCreate(false)} /></Modal>
  </section>;
}
