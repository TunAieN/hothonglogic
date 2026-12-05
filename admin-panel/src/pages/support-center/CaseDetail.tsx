import { useCallback, useEffect, useRef, useState } from 'react';
import { Alert, Avatar, Button, Collapse, DatePicker, Empty, Form, Input, Select, Space, Steps, Tabs, Tag, Timeline } from 'antd';
import { ApartmentOutlined, CheckCircleOutlined, CheckOutlined, CloseOutlined, CloudUploadOutlined, CommentOutlined, DownloadOutlined, EditOutlined, ExportOutlined, EyeOutlined, FileImageOutlined, FilePdfOutlined, FileTextOutlined, HistoryOutlined, InfoCircleOutlined, LinkOutlined, LockOutlined, PaperClipOutlined, SafetyCertificateOutlined, SendOutlined, SyncOutlined, TeamOutlined, UploadOutlined, UserOutlined } from '@ant-design/icons';
import dayjs from 'dayjs';
import { Link } from 'react-router';
import { caseRequest, colors, date, departments, downloadAttachment, sourceStatus, statuses, types, type SupportGroup, type Attachment, type CaseDetail as Detail } from './api';
import { RefundPanel } from './RefundPanel';
import { HandlingPanel } from './HandlingPanel';
import { GuidancePanel, InvestigationPanel, type Guidance } from './InvestigationPanel';
import { ProcedurePanel, ProcedureSummary } from './ProcedurePanel';
import './procedure.css';
import type { SupportModule } from './moduleApi';
import { RelatedCasesPanel } from './RelatedCasesPanel';
import { ActionEvidencePicker } from './ActionEvidencePicker';
import { CooperationWorkForm } from './CooperationWorkForm';
import { PublicPlanPanel } from './PublicPlanPanel';
import { ContextLinkPanel } from './ContextLinkPanel';

function ActionSummary({ data }: { data: Record<string, unknown> }) {
  const labels: Record<string, string> = { status: 'Trạng thái', assigned_to: 'Người phụ trách', department: 'Bộ phận', priority: 'Ưu tiên', result: 'Kết quả', due_at: 'Hạn xử lý' };
  const display = (key: string, value: unknown) => {
    if (value == null || value === '') return 'Chưa ghi nhận';
    const text = String(value);
    if (key === 'status') return statuses[text] || text;
    if (key === 'department') return departments[text] || text;
    if (key === 'priority') return ({ low: 'Thấp', normal: 'Bình thường', high: 'Cao', urgent: 'Khẩn cấp' } as Record<string, string>)[text] || text;
    if (key === 'due_at') return date(text);
    return text;
  };
  const after = data.after && typeof data.after === 'object' ? data.after as Record<string, unknown> : null;
  const before = data.before && typeof data.before === 'object' ? data.before as Record<string, unknown> : {};
  return <div className="case-center__audit">
    {after && Object.entries(after).filter(([key, value]) => JSON.stringify(value) !== JSON.stringify(before[key])).map(([key, value]) => <p key={key}>{labels[key] || key}: {display(key, before[key])} → {display(key, value)}</p>)}
    {typeof data.status === 'string' && <p>{statuses[data.status] || data.status}</p>}
    {typeof data.result === 'string' && <p>{data.result}</p>}
    {typeof data.note === 'string' && <p>{data.note}</p>}
    {typeof data.amount_vnd === 'number' && <p>Số tiền: {data.amount_vnd.toLocaleString('vi-VN')} ₫</p>}
    {typeof data.count === 'number' && <p>Đã bổ sung {data.count} tệp.</p>}
    {typeof data.still_missing === 'boolean' && <p>{data.still_missing ? 'Kiện vẫn chưa được nhận tại kho Việt Nam.' : 'Kiện đã được ghi nhận tại kho Việt Nam; kiểm tra kết quả xử lý tại kho.'}</p>}
    {typeof data.tracking_number === 'string' && <p>Vận đơn: {data.tracking_number}</p>}
    {typeof data.inspection_status === 'string' && <p>Kiểm hàng: {({ pending: 'Chờ kiểm', inspected: 'Đã kiểm đạt', missing: 'Thiếu kiện', extra: 'Thừa kiện', mismatched: 'Sai lệch', damaged: 'Hư hại' } as Record<string, string>)[data.inspection_status] || data.inspection_status}</p>}
  </div>;
}

const priorityOptions = [{ value: 'low', label: 'Thấp' }, { value: 'normal', label: 'Bình thường' }, { value: 'high', label: 'Cao' }, { value: 'urgent', label: 'Khẩn cấp' }];
const actionLabels: Record<string, string> = { work_created: 'Giao công việc xác minh', work_updated: 'Cập nhật kết quả công việc', resolution_propose: 'Trình phương án', resolution_approve: 'Duyệt phương án', refund_proposal_evidence: 'Căn cứ đề xuất khoản hoàn', case_linked: 'Liên kết hỗ trợ và sự cố', incident_observed: 'Ghi nhận sự cố thực tế', case_evidence_linked: 'Dùng lại chứng cứ hồ sơ liên quan', created: 'Tiếp nhận hồ sơ', updated: 'Cập nhật xử lý / phân công', status_changed: 'Chuyển trạng thái', message_added: 'Thêm trao đổi', evidence_added: 'Bổ sung bằng chứng', warehouse_updated: 'Đồng bộ thông tin kho', order_cancelled: 'Phê duyệt hủy đơn', refund_proposed: 'Đề xuất hoàn tiền', refund_review: 'Kiểm tra tài chính', refund_approve: 'Phê duyệt hoàn tiền', refund_execute: 'Ghi nhận thực hiện hoàn', refund_reconcile: 'Đối soát hoàn tiền', refund_reject: 'Từ chối hoàn tiền', refund_audit: 'Căn cứ xử lý tài chính (nội bộ)' };

function CaseProgress({ value: c }: { value: Detail }) {
  const stages = [
    { title: 'Tiếp nhận', states: ['open'] }, { title: 'Phân công', states: ['assigned'] },
    { title: 'Xác minh', states: ['verifying', 'waiting_customer'] },
    ...(c.type !== 'support' ? [{ title: 'Phê duyệt', states: ['pending_approval'] }] : []),
    { title: 'Thực hiện', states: ['in_progress'] }, { title: 'Kết quả', states: ['resolved', 'rejected'] }, { title: 'Đóng', states: ['closed'] },
  ];
  const seen = new Set(['open', ...c.actions.flatMap(a => a.action === 'status_changed' && typeof a.data.status === 'string' ? [a.data.status] : [])]);
  return <div className="sc-progress"><Steps size="small" responsive={false} items={stages.map(stage => ({ title: stage.states.includes(c.status) ? statuses[c.status] : stage.title, status: stage.states.includes(c.status) ? c.status === 'rejected' ? 'error' : 'process' : stage.states.some(state => seen.has(state)) ? 'finish' : 'wait' }))} /><p>Các mốc đã ghi nhận theo lịch sử hồ sơ · Hiện tại: <strong>{statuses[c.status]}</strong></p></div>;
}

function evidenceIssue(value: File[], existingCount: number) {
  return value.length > 5 ? 'Tối đa 5 tệp mỗi lần tải.' : value.some(f => f.size > 5 * 1024 * 1024) ? 'Mỗi tệp tối đa 5 MB.' : value.some(f => !['image/jpeg', 'image/png', 'image/webp', 'application/pdf'].includes(f.type)) ? 'Chỉ nhận JPEG, PNG, WebP hoặc PDF.' : existingCount + value.length > 30 ? 'Mỗi hồ sơ tối đa 30 tệp.' : '';
}

type Props = { value: Detail; permissions: string[]; busy: boolean; run: (work: () => Promise<unknown>) => Promise<void>; onClose?: () => void; onDirtyChange?: (dirty: boolean) => void; actorId?: number; module?: SupportModule; catalog?: Record<string, SupportGroup> };
export function CaseDetail({ value: c, permissions, busy, run, onClose, onDirtyChange, actorId, module, catalog }: Props) {
  const incident = module === 'incidents';
  const [tab, setTab] = useState('info');
  const [reopen, setReopen] = useState(false);
  const [reopenKey, setReopenKey] = useState(() => crypto.randomUUID());
  const showFinance = ['refund', 'compensate'].includes(c.resolution?.plan || '') || !module || incident || ['cancel', 'refund'].includes(c.type) || ['payment_issue', 'fee_dispute', 'item_claim', 'return_exchange', 'not_received', 'order_change', 'delivery_change'].includes(c.group || '') || c.refunds.length > 0;
  const [workSuggestion, setWorkSuggestion] = useState<Guidance['suggested_work'][number]>();
  const [body, setBody] = useState('');
  const [internal, setInternal] = useState(incident);
  const [replyEvidence, setReplyEvidence] = useState<number>();
  const [evidenceInternal, setEvidenceInternal] = useState(false);
  const [evidenceCategory, setEvidenceCategory] = useState('other');
  const [files, setFiles] = useState<File[]>([]);
  const [fileError, setFileError] = useState('');
  const [preview, setPreview] = useState<{ file: Attachment; url: string }>();
  useEffect(() => () => { if (preview) URL.revokeObjectURL(preview.url); }, [preview]);
  const showPreview = (file: Attachment) => run(async () => { const url = await downloadAttachment(c.id, file, true); if (url) setPreview({ file, url }); });
  const [messageKey, setMessageKey] = useState(() => crypto.randomUUID());
  const [handlingDirty, setHandlingDirty] = useState(false);
  const [workDirty, setWorkDirty] = useState(false);
  const reportWorkDirty = useCallback((value: boolean) => setWorkDirty(value), []);
  const [planDirty, setPlanDirty] = useState(false);
  const [financeDirty, setFinanceDirty] = useState(false);
  const [handlingForm] = Form.useForm();
  const dirty = !!body || !!replyEvidence || !!files.length || handlingDirty || financeDirty || planDirty || workDirty || !!workSuggestion;
  useEffect(() => { onDirtyChange?.(dirty); }, [dirty, onDirtyChange]);
  const reportFinanceDirty = useCallback((value: boolean) => setFinanceDirty(value), []);
  const canUpdate = permissions.includes('update') && !['closed', 'rejected'].includes(c.status);
  const canPropose = (c.investigation?.procedure ? (c.type === 'refund' ? c.investigation.procedure.steps.find(s => s.key === 'intake')?.done : c.investigation.procedure.steps.find(s => s.key === 'finance')?.unlocked) : true) && permissions.includes('refund.propose') && !['resolved', 'closed', 'rejected'].includes(c.status);
  const handlingId = `sc-handling-${c.id}`, refundId = `sc-refund-${c.id}`;
  const inputRef = useRef<HTMLInputElement>(null);
  const send = () => { if (!busy && body.trim()) void run(async () => { await caseRequest(`/${c.id}/messages`, { body, internal, evidence_attachment_ids: replyEvidence ? [replyEvidence] : [], idempotency_key: messageKey }); setBody(''); setReplyEvidence(undefined); setMessageKey(crypto.randomUUID()); }); };
  const requestInfo = () => { if (!busy && body.trim()) void run(async () => { await caseRequest(`/${c.id}/request-info`, { version: c.version, body, evidence_attachment_ids: replyEvidence ? [replyEvidence] : [], idempotency_key: messageKey }); setBody(''); setReplyEvidence(undefined); setMessageKey(crypto.randomUUID()); }); };
  const addFiles = (next: File[]) => {
    const chosen = [...files, ...next]; setFiles(chosen);
    setFileError(evidenceIssue(chosen, c.attachments.length));
    if (inputRef.current) inputRef.current.value = '';
  };
  const upload = () => { if (!busy && files.length && !fileError) void run(async () => { const data = new FormData(); files.forEach(f => data.append('files[]', f)); data.append('internal', evidenceInternal ? '1' : '0'); data.append('evidence_category', evidenceCategory); await caseRequest(`/${c.id}/attachments`, data); setFiles([]); setFileError(''); }); };
  const dueInput = c.due_at ? dayjs(c.due_at) : null;
  useEffect(() => {
    if (!handlingDirty) handlingForm.setFieldsValue({ status: c.status, assigned_to: c.assignee?.id, department: c.department, priority: c.priority, result: c.result, due_at: c.due_at ? dayjs(c.due_at) : null });
  }, [c, handlingDirty, handlingForm]);
  const transitions = [c.status, ...c.transitions.filter(status => !(c.status === 'pending_approval' && status === 'in_progress' && !permissions.includes('approve')))];
  const infoCards = [
    { label: 'Loại yêu cầu', icon: <FileTextOutlined aria-hidden />, value: types[c.type] },
    { label: 'Khách hàng', icon: <UserOutlined aria-hidden />, value: c.customer?.name || 'Chưa xác định' },
    { label: 'Đơn liên quan', icon: <LinkOutlined aria-hidden />, value: c.order ? <Link to={`/orders/show/${c.order.id}`}>{c.order.order_code} <ExportOutlined aria-hidden /></Link> : 'Chưa liên kết' },
    { label: 'Trạng thái', icon: <CheckCircleOutlined aria-hidden />, value: <Tag color={colors[c.status]}>{statuses[c.status]}</Tag> },
    { label: 'Nhân viên phụ trách', icon: <TeamOutlined aria-hidden />, value: c.assignee?.name || 'Chưa phân công' },
    { label: 'Bộ phận xử lý', icon: <ApartmentOutlined aria-hidden />, value: departments[c.department] || c.department },
  ];
  const info = <div className="sc-info">
    {!c.investigation?.procedure && <div className="sc-info-grid">{infoCards.map(card => <article className="sc-info-card" key={card.label}><span>{card.icon}</span><div><small>{card.label}</small><strong>{card.value}</strong></div></article>)}</div>}
    <div className="sc-order-snapshot"><span>Trạng thái đơn khi gửi: <strong>{c.order_snapshot?.status ? sourceStatus(c.order_snapshot.status) : 'Hồ sơ cũ chưa ghi nhận'}</strong></span><span>Hiện tại: <strong>{sourceStatus(c.order?.status)}</strong></span><span>Hạn xử lý: <strong>{date(c.due_at)}</strong></span></div>
    <section className="sc-section"><h3>Nội dung yêu cầu</h3><p className="case-center__body">{c.description}</p></section>
    {module === 'customer' && Object.keys(c.request_context || {}).length > 0 && <section className="sc-section"><h3>Thông tin khách đề nghị</h3><dl>{Object.entries(c.request_context || {}).map(([key, value]) => <div key={key}><dt>{({ order_item_id: 'Sản phẩm nguồn', requested_color: 'Màu đề nghị', requested_size: 'Cỡ đề nghị', requested_sku: 'SKU đề nghị', requested_quantity: 'Số lượng đề nghị', purchase_note: 'Ghi chú mua hàng', requested_address_id: 'Địa chỉ khách đề nghị', requested_phone: 'Điện thoại nhận', delivery_method: 'Phương thức nhận', payment_voucher_id: 'Phiếu thanh toán nguồn', fee_component: 'Khoản phí phản ánh', tracking_id: 'Vận đơn nguồn', affected_quantity: 'Số lượng ảnh hưởng', received_quantity: 'Khách khai thực nhận', issue_type: 'Vấn đề sản phẩm', previous_case_id: 'Hồ sơ trước' } as Record<string, string>)[key] || 'Thông tin bổ sung'}</dt><dd>{({ delivery: 'Giao tận nơi', pickup_at_warehouse: 'Nhận tại kho', missing: 'Thiếu hàng', wrong_sku: 'Sai SKU/màu/cỡ', damaged: 'Hư hỏng', not_as_described: 'Không đúng mô tả' } as Record<string, string>)[String(value)] || String(value)}</dd></div>)}</dl></section>}
    {module === 'customer' && c.investigation?.procedure?.can_manage && canUpdate && !c.resolution && !c.refunds.length && <Collapse items={[{ key: 'source-context', label: 'Bổ sung liên kết dữ liệu nguồn', children: <ContextLinkPanel value={c} busy={busy} run={run} /> }]} />}
    <InvestigationPanel value={showFinance ? c : { ...c, investigation: c.investigation ? { ...c.investigation, finance: null } : undefined }} />
    {!c.investigation?.procedure && <section className="sc-section"><h3>Tiến trình xử lý</h3><CaseProgress value={c} /></section>}
    {c.cancellation && <Alert title="Thông tin xử lý đơn hàng" description={c.investigation?.procedure ? c.investigation.guidance.reason : c.cancellation.reason} type="info" showIcon />}
    {c.result && <section className="case-center__result"><h3>Kết quả xử lý</h3><p>{c.result}</p></section>}
    {!c.investigation?.procedure && c.vn_receipt && <section className="case-center__result"><h3>Phiếu nhận #{c.vn_receipt.id} · Lô #{c.vn_receipt.cn_batch_id}</h3><p>Dự kiến {c.vn_receipt.total_expected_packages} kiện · Thực nhận {c.vn_receipt.total_received_packages} kiện · Thiếu {c.vn_receipt.total_missing_packages} kiện</p><Link to="/vietnam-warehouse">Mở đối chiếu lô tại kho Việt Nam →</Link></section>}
    {!c.investigation?.procedure && c.cn_package && <section className="case-center__result"><h3>Kiện kho Trung Quốc #{c.cn_package.id}</h3><p>{c.cn_package.tracking_number} · {c.cn_package.status} · {c.cn_package.weight ?? '—'} kg</p><p>{c.cn_package.note}</p><Link to="/china-warehouse">Mở đối chiếu tại kho Trung Quốc →</Link></section>}
    {!c.investigation?.procedure && c.vn_package && <section className="case-center__result"><h3>Kiện kho Việt Nam #{c.vn_package.id}</h3><p>Lô #{c.vn_package.cn_batch_id} · {c.vn_package.tracking_number_snapshot}</p><p>Kiểm kiện: {c.vn_package.inspection_status} · Kiểm item: {c.vn_package.item_inspection_status} · Xử lý lỗi: {c.vn_package.error_resolution_status}</p><p>Trọng lượng: {c.vn_package.actual_weight ?? '—'} / {c.vn_package.cn_weight_snapshot ?? '—'} kg</p><p>{c.vn_package.exception_reason}</p><p>{c.vn_package.resolution_result}</p>{c.vn_package.inspectedItems?.map((item, i) => <p key={i}>Sản phẩm #{String(item.order_item_id ?? i + 1)} · Dự kiến {String(item.expected_quantity ?? '—')} / thực nhận {String(item.received_quantity ?? '—')} · Thiếu {String(item.missing_quantity ?? '—')} · Hỏng {String(item.damaged_quantity ?? 'Chưa xác minh')} · Nguyên vẹn {String(item.good_quantity ?? 'Chưa xác minh')} · {({ wrong_color: 'Sai màu', wrong_size: 'Sai cỡ', wrong_sku: 'Sai SKU', missing: 'Thiếu', excess: 'Thừa', damaged: 'Hỏng', none: 'Khớp' } as Record<string, string>)[String(item.discrepancy_type || '')] || String(item.condition_status ?? '')} · Thực nhận {String(item.received_sku || item.received_variant || '')}</p>)}<Link to="/vietnam-warehouse">Mở kiểm hàng và bằng chứng nguồn →</Link></section>}

    {canUpdate && ['cn_warehouse', 'vn_warehouse'].includes(c.type) && <Button loading={busy} icon={<SyncOutlined aria-hidden />} onClick={() => run(() => caseRequest(`/${c.id}/sync-source`, {}))}>Đồng bộ kết quả từ kho</Button>}
  </div>;
  const discussion = <div className="sc-discussion">
    <div className="sc-messages">{c.messages.length ? c.messages.map(m => <article key={m.id} className={`sc-message${m.internal ? ' sc-message--internal' : ''}`}><Avatar icon={m.internal ? <LockOutlined aria-hidden /> : undefined}>{!m.internal && (m.author || '?').slice(0, 1)}</Avatar><div><header><strong>{m.author || 'Người gửi'}</strong><Tag color={m.internal ? 'gold' : 'blue'}>{m.internal ? 'Nội bộ' : 'Chia sẻ với khách'}</Tag><time>{date(m.created_at)}</time></header><p>{m.body}</p>{m.evidence_attachment_ids?.map(id => { const file = c.attachments.find(a => a.id === id); return file && <Button key={id} type="link" onClick={() => showPreview(file)}>{file.name}</Button>; })}</div></article>) : <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có trao đổi. Gửi phản hồi để bắt đầu hỗ trợ." />}</div>
    {canUpdate ? <section className={`sc-reply${internal ? ' sc-reply--internal' : ''}`}><div className="sc-reply-heading"><Select aria-label="Phạm vi phản hồi" disabled={busy} value={internal ? 'internal' : 'public'} onChange={value => { setInternal(value === 'internal'); setReplyEvidence(undefined); }} options={[{ value: 'public', label: 'Phản hồi cho khách' }, { value: 'internal', label: 'Ghi chú nội bộ' }]} /><span>{internal ? <><LockOutlined aria-hidden /> Chỉ nhân viên có quyền xem</> : <><EyeOutlined aria-hidden /> Khách hàng có thể xem phản hồi này</>}</span></div>{catalog?.[c.group || '']?.reply_template && <Button type="link" onClick={() => setBody(catalog[c.group || ''].reply_template)}>Dùng mẫu trả lời (có thể sửa)</Button>}<Input.TextArea aria-label="Nội dung phản hồi" placeholder="Nhập nội dung phản hồi..." value={body} disabled={busy} onChange={e => setBody(e.target.value)} rows={4} maxLength={10000} showCount />{module ? <ActionEvidencePicker value={replyEvidence} onChange={setReplyEvidence} label="Tài liệu đính kèm phản hồi" sharing={internal ? 'internal' : 'public'} caseValue={{ ...c, attachments: internal ? c.attachments : c.attachments.filter(a => !a.internal) }} busy={busy} run={run} /> : <Button type="text" icon={<PaperClipOutlined aria-hidden />} onClick={() => setTab('evidence')}>Đính kèm tại tab Bằng chứng</Button>}</section> : <Alert type="info" showIcon title={['closed', 'rejected'].includes(c.status) ? 'Hồ sơ đã kết thúc. Trao đổi được giữ để tra cứu.' : 'Bạn có quyền xem, chưa có quyền gửi phản hồi.'} />}
  </div>;
  const evidence = <div className="sc-evidence">
    {!!c.investigation?.source_evidence.length && <section className="sc-investigation"><h3>Chứng cứ từ kho liên quan</h3>{c.investigation.source_evidence.map(e => <p key={e.id}>{e.name} · {e.category} · Kiện #{e.package_id} <Link to={e.source.url}>Mở nguồn ↗</Link>{canUpdate && <Button size="small" disabled={busy} onClick={() => run(() => caseRequest(`/${c.id}/warehouse-evidence`, { source_id: e.id }))}>Dùng làm chứng cứ nội bộ</Button>}</p>)}</section>}
    {canUpdate && <Select aria-label="Phân loại chứng cứ" value={evidenceCategory} disabled={busy} onChange={setEvidenceCategory} options={Object.entries({ inspection: 'Kiểm hàng', reconciliation: 'Đối chiếu giao nhận', shop: 'Xác nhận shop', transport: 'Vận chuyển', payment: 'Tài chính', resolution: 'Kết quả xử lý', document: 'Biên bản', other: 'Khác' }).map(([value, label]) => ({ value, label }))} />}
    <Alert showIcon type="info" title="Hình ảnh và tài liệu làm căn cứ xử lý" description="JPEG, PNG, WebP, PDF · tối đa 5 MB/tệp, 5 tệp/lần, 30 tệp/hồ sơ. Phạm vi chia sẻ được lưu theo từng lần tải." />
    {preview && <section className="sc-file-preview"><header><h3>{preview.file.name}</h3><Button aria-label="Đóng xem trước" icon={<CloseOutlined aria-hidden />} onClick={() => setPreview(undefined)} /></header>{preview.file.mime === 'application/pdf' ? <iframe title={`Xem trước ${preview.file.name}`} src={preview.url} /> : <img alt={preview.file.name} src={preview.url} />}</section>}
    {canUpdate && <><div className="sc-upload-scope"><span>Phạm vi tệp mới</span><Select aria-label="Phạm vi bằng chứng" disabled={busy} value={evidenceInternal ? 'internal' : 'public'} onChange={value => setEvidenceInternal(value === 'internal')} options={[{ value: 'public', label: 'Chia sẻ với khách hàng' }, { value: 'internal', label: 'Nội bộ / chứng từ tài chính' }]} /></div><div className="sc-dropzone" onDragOver={e => e.preventDefault()} onDrop={e => { e.preventDefault(); if (!busy) addFiles(Array.from(e.dataTransfer.files)); }}><CloudUploadOutlined aria-hidden /><h3>Kéo và thả tệp vào đây</h3><p>hoặc <button type="button" disabled={busy} onClick={() => inputRef.current?.click()}>Chọn tệp</button></p><small>Tệp chỉ được lưu khi nhấn Tải thêm bằng chứng.</small><input ref={inputRef} aria-label="Chọn bằng chứng" type="file" multiple hidden disabled={busy} accept="image/jpeg,image/png,image/webp,application/pdf" onChange={e => addFiles(Array.from(e.target.files || []))} /></div>
      {fileError && <Alert type="error" showIcon title={fileError} />}
      {!!files.length && <ul className="sc-pending-files">{files.map((file, i) => <li key={`${file.name}-${i}`}><PaperClipOutlined aria-hidden /><span>{file.name} <small>{Math.ceil(file.size / 1024)} KB · chưa tải</small></span><Button size="small" disabled={busy} aria-label={`Bỏ tệp ${file.name}`} onClick={() => { const next = files.filter((_, index) => i !== index); setFiles(next); setFileError(evidenceIssue(next, c.attachments.length)); }} icon={<CloseOutlined aria-hidden />} /></li>)}</ul>}
    </>}
    <h3 className="sc-section-title">Tệp đã tải lên ({c.attachments.length})</h3>
    {c.attachments.length ? <div className="sc-files">{c.attachments.map(file => <article className="sc-file" key={file.id}><span className={`sc-file-icon${file.mime === 'application/pdf' ? ' pdf' : ''}`}>{file.mime === 'application/pdf' ? <FilePdfOutlined aria-hidden /> : <FileImageOutlined aria-hidden />}</span><div><strong>{file.name}</strong><small>{file.mime === 'application/pdf' ? 'PDF' : 'Ảnh'} · {Math.ceil(file.size / 1024)} KB{file.created_at ? ` · ${date(file.created_at)}` : ''}</small></div><Tag icon={file.internal ? <LockOutlined aria-hidden /> : <EyeOutlined aria-hidden />} color={file.internal ? 'gold' : 'green'}>{file.internal ? 'Nội bộ' : 'Chia sẻ với khách'}</Tag><Space><Button aria-label={`Xem trước ${file.name}`} icon={<EyeOutlined aria-hidden />} disabled={busy} onClick={() => showPreview(file)} /><Button aria-label={`Tải xuống ${file.name}`} icon={<DownloadOutlined aria-hidden />} disabled={busy} onClick={() => run(() => downloadAttachment(c.id, file))} /></Space></article>)}</div> : <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có bằng chứng. Tải tài liệu liên quan để hỗ trợ xác minh." />}
  </div>;
  const history = c.actions.length ? <Timeline className="sc-history" items={c.actions.map(a => ({ icon: <span className={`sc-history-icon${a.action === 'created' ? ' blue' : ''}`}>{a.action === 'message_added' ? <CommentOutlined aria-hidden /> : a.action === 'evidence_added' ? <PaperClipOutlined aria-hidden /> : a.action.startsWith('refund') ? <SafetyCertificateOutlined aria-hidden /> : <FileTextOutlined aria-hidden />}</span>, content: <article><header><strong>{a.author || 'Hệ thống'}</strong><time>{date(a.created_at)}</time></header><h3>{actionLabels[a.action] || a.action}</h3><ActionSummary data={a.data} /></article> }))} /> : <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa ghi nhận sự kiện lịch sử" />;
  const legacyHandling = <div className="sc-handling"><GuidancePanel value={c} onAction={setTab} onWork={work => setWorkSuggestion({ ...work })} /><HandlingPanel value={c} permissions={permissions} actorId={actorId} busy={busy} run={run} onDirtyChange={reportWorkDirty} workSuggestion={workSuggestion} onWorkCreated={() => setWorkSuggestion(undefined)} /><Alert type="info" showIcon title={`Trạng thái hiện tại: ${statuses[c.status]}`} description={canUpdate ? 'Chỉ các bước chuyển hợp lệ và nhân viên có quyền xử lý nhóm hồ sơ này được hiển thị.' : 'Bạn đang xem thông tin xử lý. Hồ sơ đã kết thúc hoặc bạn không có quyền cập nhật.'} /><Form form={handlingForm} id={handlingId} layout="vertical" disabled={busy || !canUpdate} initialValues={{ status: c.status, assigned_to: c.assignee?.id, department: c.department, priority: c.priority, result: c.result, due_at: dueInput }} onValuesChange={() => setHandlingDirty(true)} onFinish={data => run(async () => { const { assigned_to, department, ...fields } = data; await caseRequest(`/${c.id}/update`, { ...fields, ...(permissions.includes('assign') ? { assigned_to: assigned_to ?? null, department } : {}), version: c.version, due_at: data.due_at ? data.due_at.toISOString() : null }); setHandlingDirty(false); })}>
    <div className="sc-form-grid"><Form.Item label="Trạng thái hồ sơ" name="status" rules={[{ required: true }]}><Select showSearch optionFilterProp="label" options={transitions.map(value => ({ value, label: statuses[value] }))} /></Form.Item>
    <Form.Item name="assigned_to" label="Người phụ trách"><Select showSearch optionFilterProp="label" allowClear disabled={busy || !canUpdate || !permissions.includes('assign')} placeholder="Chưa phân công" options={[...(c.assignee && !c.assignees.some(u => u.id === c.assignee?.id) ? [{ value: c.assignee.id, label: c.assignee.name, disabled: true }] : []), ...c.assignees.map(u => ({ value: u.id, label: u.name }))]} /></Form.Item>
    <Form.Item name="department" label="Bộ phận phối hợp"><Select showSearch optionFilterProp="label" disabled={busy || !canUpdate || !permissions.includes('assign')} options={Object.entries(departments).map(([value, label]) => ({ value, label }))} /></Form.Item>
    <Form.Item name="priority" label="Mức độ ưu tiên"><Select options={priorityOptions} /></Form.Item>
    <Form.Item name="due_at" label="Hạn xử lý"><DatePicker showTime format="DD/MM/YYYY HH:mm" placeholder="Chọn ngày và giờ" /></Form.Item>
    <Form.Item className="sc-form-full" name="result" label="Phương án / kết quả xử lý (khách hàng có thể xem)" rules={[({ getFieldValue }) => ({ validator(_, value) { return ['resolved', 'closed', 'rejected'].includes(getFieldValue('status')) && !String(value || '').trim() ? Promise.reject(new Error('Cần ghi kết quả hoặc lý do trước khi kết thúc hồ sơ.')) : Promise.resolve(); } })]} dependencies={['status']}><Input.TextArea rows={4} maxLength={10000} showCount placeholder="Nhập phương án hoặc kết quả xử lý..." /></Form.Item></div>
  </Form><Alert type="info" showIcon title="Đóng hồ sơ không hoàn tất lỗi kho hoặc thay đổi chứng từ tài chính." description="Thực hiện xử lý nguồn tại module nghiệp vụ tương ứng." /></div>;
  const p = c.investigation?.procedure;
  const intake = <Form name={`intake-${c.id}`} layout="vertical" initialValues={{ assigned_to: c.assignee?.id, priority: c.priority, due_at: c.due_at ? dayjs(c.due_at) : null }} disabled={busy || !canUpdate || !p?.can_manage} onValuesChange={() => setHandlingDirty(true)} onFinish={data => run(async () => { await caseRequest(`/${c.id}/update`, { version: c.version, ...(module ? { priority: data.priority, due_at: data.due_at ? data.due_at.toISOString() : null } : {}), ...(permissions.includes('assign') ? { assigned_to: data.assigned_to, department: incident ? c.department : 'customer_service' } : {}), status: c.status === 'open' ? 'verifying' : c.status }); setHandlingDirty(false); })}>
    {module && <div className="sc-form-grid"><Form.Item name="priority" label={incident ? 'Mức độ ảnh hưởng' : 'Mức độ ưu tiên'}><Select options={priorityOptions} /></Form.Item><Form.Item name="due_at" label="Hạn xử lý"><DatePicker showTime format="DD/MM/YYYY HH:mm" /></Form.Item></div>}
    <Form.Item name="assigned_to" label={incident ? 'Người phụ trách điều tra' : 'CSKH quản lý hồ sơ'} rules={[{ required: true, message: 'Chọn CSKH tiếp nhận và liên hệ khách.' }]}><Select disabled={busy || !permissions.includes('assign')} options={c.assignees.filter(u => u.can_manage_case || u.department === (incident ? c.department : 'customer_service') || u.id === c.assignee?.id).map(u => ({ value: u.id, label: u.name }))} /></Form.Item><p>{incident ? 'Bộ phận phát hiện quản lý điều tra; CSKH theo dõi qua yêu cầu liên quan. Không cần có khiếu nại khách mới được xử lý sự cố.' : 'CSKH tiếp nhận, giao việc chuyên môn và theo dõi; không ghi kết quả thay kho hoặc kế toán.'}</p><Button type="primary" htmlType="submit" loading={busy}>Lưu tiếp nhận & phân công</Button>
  </Form>;
  const conclusionStep = p?.steps.find(s => s.key === 'conclusion');
  const conclusion = <Form name={`conclusion-${c.id}`} layout="vertical" initialValues={{ result: c.result, status: transitions.includes('resolved') ? 'resolved' : transitions.includes('closed') ? 'closed' : transitions.includes('rejected') ? 'rejected' : undefined }} disabled={busy || !canUpdate || !conclusionStep?.can_act} onValuesChange={() => setHandlingDirty(true)} onFinish={data => run(async () => { await caseRequest(`/${c.id}/update`, { ...data, version: c.version }); setHandlingDirty(false); })}>
    <Form.Item name="result" label={incident ? 'Kết luận nguyên nhân, trách nhiệm, hàng hóa và nghĩa vụ còn lại' : 'Kết luận cho khách'} rules={[{ required: true, min: 10, message: 'Ghi kết quả, căn cứ và nghĩa vụ đã hoàn tất.' }]}><Input.TextArea rows={4} /></Form.Item><Form.Item name="status" label="Kết quả hồ sơ" rules={[{ required: true, message: 'Chọn kết quả hợp lệ để kết thúc.' }]}><Select options={transitions.filter(s => ['resolved', 'closed', 'rejected'].includes(s)).map(value => ({ value, label: statuses[value] }))} /></Form.Item><Button type="primary" htmlType="submit" loading={busy}>Lưu kết luận và kết thúc theo điều kiện</Button>
  </Form>;
  const handling = p ? <ProcedurePanel value={c} permissions={permissions} actorId={actorId} busy={busy} run={run} onDirtyChange={reportWorkDirty} intake={intake} conclusion={conclusion} publicPlan={<PublicPlanPanel value={c} busy={busy} run={run} permissions={permissions} onDirtyChange={setPlanDirty} />} onFinance={() => setTab('refunds')} onMessages={() => setTab('messages')} /> : legacyHandling;
  const financial = <RefundPanel value={c} permissions={permissions} busy={busy} run={run} formId={refundId} actorId={actorId} onDirtyChange={reportFinanceDirty} />;
  const detected = c.actions.find(a => a.action === 'incident_observed');
  const incidentFacts = incident && <section className="sc-incident-facts"><h3>Ghi nhận tại {departments[c.department] || 'Bộ phận phụ trách'}</h3><p>{detected ? 'Phát hiện' : 'Ghi nhận hồ sơ'}: {date(typeof detected?.data.detected_at === 'string' ? detected.data.detected_at : c.created_at)} · {c.source_label || c.cn_package?.tracking_number || c.vn_package?.tracking_number_snapshot || c.order?.order_code || 'Chưa xác định chủ kiện'}</p>{c.vn_receipt && <p>Đối chiếu kiện: dự kiến {c.vn_receipt.total_expected_packages} · thực nhận {c.vn_receipt.total_received_packages} · chưa nhận {c.vn_receipt.total_missing_packages}</p>}{c.investigation?.vn_packages.map(p => <p key={p.id}>Kiện VN #{p.id} · {sourceStatus(p.physical_condition)} · {p.items.length && p.items.every(i => i.expected_quantity != null && i.received_quantity != null) ? `Sản phẩm dự kiến ${p.items.reduce((sum, i) => sum + (i.expected_quantity || 0), 0)} / thực nhận ${p.items.reduce((sum, i) => sum + (i.received_quantity || 0), 0)} (theo kiểm hàng nguồn)` : 'Chưa đủ số lượng kiểm hàng theo SKU'}</p>)}</section>;
  const moduleInfo = <>{incidentFacts}{info}<RelatedCasesPanel value={c} permissions={permissions} busy={busy} run={run} /><Collapse items={[{ key: 'files', label: `Tài liệu và bằng chứng đã lưu (${c.attachments.length})`, children: <>{evidence}{canUpdate && <Button onClick={upload} disabled={!files.length || !!fileError || busy}>Lưu tài liệu bổ sung</Button>}</> }]} /></>;
  return <div className="sc-detail">
    <ProcedureSummary value={c} onOpen={() => setTab('handling')} />
    <Tabs activeKey={tab} onChange={setTab} destroyOnHidden={false} items={module ? [
      { key: 'info', label: incident ? 'Sự cố & nguồn' : 'Tổng quan', children: moduleInfo },
      { key: 'messages', label: incident ? 'Phối hợp bộ phận' : `Trao đổi (${c.messages.length})`, children: discussion },
      { key: 'handling', forceRender: true, label: incident ? 'Điều tra & phân công' : 'Xử lý yêu cầu', children: <>{handling}{module === 'customer' && <Collapse items={[...(permissions.includes('assign') ? [{ key: 'cooperate', label: 'Giao việc phối hợp bổ sung', children: <CooperationWorkForm value={c} catalog={catalog} busy={busy} run={run} /> }] : []), { key: 'public-plan', label: 'Thông báo phương án và xác nhận của khách', children: <PublicPlanPanel value={c} busy={busy} run={run} permissions={permissions} onDirtyChange={setPlanDirty} /> }]} />}</> },
      ...(showFinance ? [{ key: 'refunds', label: 'Phê duyệt & tài chính', children: financial }] : []),
      { key: 'history', label: 'Lịch sử', children: history },
    ] : [
      { key: 'info', icon: <InfoCircleOutlined aria-hidden />, label: 'Thông tin & liên kết', children: info },
      { key: 'messages', icon: <CommentOutlined aria-hidden />, label: `Trao đổi (${c.messages.length})`, children: discussion },
      { key: 'evidence', icon: <PaperClipOutlined aria-hidden />, label: `Bằng chứng (${c.attachments.length})`, children: evidence },
      { key: 'history', icon: <HistoryOutlined aria-hidden />, label: 'Lịch sử', children: history },
      { key: 'handling', forceRender: true, icon: <TeamOutlined aria-hidden />, label: 'Phân công & xử lý', children: <>{handling}{module === 'customer' && <Collapse items={[...(permissions.includes('assign') ? [{ key: 'cooperate', label: 'Giao việc phối hợp bổ sung', children: <CooperationWorkForm value={c} catalog={catalog} busy={busy} run={run} /> }] : []), { key: 'public-plan', label: 'Thông báo phương án và xác nhận của khách', children: <PublicPlanPanel value={c} busy={busy} run={run} permissions={permissions} onDirtyChange={setPlanDirty} /> }]} />}</> },
      { key: 'refunds', icon: <SafetyCertificateOutlined aria-hidden />, label: 'Phê duyệt & tài chính', children: <RefundPanel value={c} permissions={permissions} busy={busy} run={run} formId={refundId} actorId={actorId} onDirtyChange={reportFinanceDirty} /> },
    ]} />
    {reopen && <Form layout="vertical" disabled={busy} onFinish={data => run(async () => { await caseRequest(`/${c.id}/reopen`, { ...data, version: c.version, idempotency_key: reopenKey }); setReopen(false); setReopenKey(crypto.randomUUID()); })}><Form.Item name="reason" label="Lý do mở lại" rules={[{ required: true, min: 10 }]}><Input.TextArea rows={2} /></Form.Item><Button htmlType="submit" loading={busy}>Xác nhận mở lại có lịch sử</Button></Form>}<footer className="sc-detail-footer"><span>{dirty ? 'Có nội dung chưa lưu' : 'Thông tin được lưu theo quyền và lịch sử hồ sơ'}</span><Space wrap><Button onClick={onClose} disabled={busy}>Đóng</Button>
      {permissions.includes('approve') && ['closed', 'resolved', 'rejected'].includes(c.status) && <Button onClick={() => setReopen(v => !v)} disabled={busy}>Mở lại yêu cầu</Button>}{tab === 'info' && canUpdate && <Button type="primary" icon={<EditOutlined aria-hidden />} onClick={() => setTab('handling')}>Cập nhật thông tin</Button>}
      {tab === 'messages' && canUpdate && !internal && c.transitions.includes('waiting_customer') && <Button onClick={requestInfo} disabled={busy || body.trim().length < 10}>Yêu cầu khách bổ sung</Button>}{tab === 'messages' && canUpdate && <Button type="primary" icon={<SendOutlined aria-hidden />} loading={busy} disabled={!body.trim()} onClick={send}>Gửi phản hồi</Button>}
      {tab === 'evidence' && canUpdate && <Button type="primary" icon={<UploadOutlined aria-hidden />} loading={busy} disabled={!files.length || !!fileError} onClick={upload}>Tải thêm bằng chứng</Button>}
      {tab === 'handling' && canUpdate && !c.investigation?.procedure && <><Button type="primary" htmlType="submit" form={handlingId} icon={<CheckOutlined aria-hidden />} loading={busy}>Cập nhật xử lý</Button>{c.type === 'cancel' && c.status === 'pending_approval' && c.cancellation?.can_cancel && permissions.includes('approve') && <Button danger loading={busy} onClick={() => run(() => caseRequest(`/${c.id}/cancel-order`, { version: c.version, result: c.result || 'Đã xác minh đơn chưa mua; các khoản thu đã có kết quả hoàn hoặc khấu trừ được đối soát, chưa có vận đơn hoặc kiện. Phê duyệt hủy đơn.' }))}>Phê duyệt hủy đơn</Button>}</>}
      {tab === 'refunds' && canPropose && <Button type="primary" htmlType="submit" form={refundId} icon={<SendOutlined aria-hidden />} loading={busy}>Gửi đề xuất</Button>}
    </Space></footer>
  </div>;
}
