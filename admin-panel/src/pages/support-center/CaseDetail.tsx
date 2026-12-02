import { useState } from 'react';
import { Alert, Button, Descriptions, Empty, Form, Input, Select, Space, Steps, Tabs, Tag, Timeline } from 'antd';
import { Link } from 'react-router';
import { caseRequest, colors, date, departments, downloadAttachment, statuses, types, type CaseDetail as Detail } from './api';
import { RefundPanel } from './RefundPanel';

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

export function CaseDetail({ value: c, permissions, busy, run }: { value: Detail; permissions: string[]; busy: boolean; run: (work: () => Promise<unknown>) => Promise<void> }) {
  const [body, setBody] = useState('');
  const [internal, setInternal] = useState(false);
  const [files, setFiles] = useState<File[]>([]);
  const [messageKey, setMessageKey] = useState(() => crypto.randomUUID());
  const canUpdate = permissions.includes('update') && !['closed', 'rejected'].includes(c.status);
  const send = () => run(async () => { await caseRequest(`/${c.id}/messages`, { body, internal, idempotency_key: messageKey }); setBody(''); setMessageKey(crypto.randomUUID()); });
  const upload = () => run(async () => { const data = new FormData(); files.forEach(f => data.append('files[]', f)); data.append('internal', internal ? '1' : '0'); await caseRequest(`/${c.id}/attachments`, data); setFiles([]); });
  const info = <>{['cn_warehouse', 'vn_warehouse'].includes(c.type) && <Button loading={busy} onClick={() => run(() => caseRequest(`/${c.id}/sync-source`, {}))}>Đồng bộ kết quả từ kho</Button>}<Descriptions column={1} size="small" items={[
    { key: 'type', label: 'Nhóm yêu cầu', children: types[c.type] },
    { key: 'customer', label: 'Khách hàng', children: c.customer?.name || 'Chưa xác định' },
    { key: 'order', label: 'Đơn liên quan', children: c.order ? <Link to={`/orders/show/${c.order.id}`}>{c.order.order_code}</Link> : 'Chưa liên kết' },
    { key: 'order-snapshot', label: 'Trạng thái đơn khi gửi', children: c.order_snapshot?.status || 'Hồ sơ cũ chưa ghi nhận' },
    { key: 'order-current', label: 'Trạng thái đơn hiện tại', children: c.order?.status || 'Chưa liên kết' },
    { key: 'assignee', label: 'Phụ trách', children: c.assignee?.name || 'Chưa phân công' },
    { key: 'department', label: 'Bộ phận', children: departments[c.department] || c.department },
    { key: 'due', label: 'Hạn xử lý', children: date(c.due_at) },
  ]} /><p className="case-center__body">{c.description}</p>
    <Steps size="small" current={c.status === 'open' ? 0 : ['assigned', 'verifying', 'waiting_customer'].includes(c.status) ? 1 : ['pending_approval', 'in_progress'].includes(c.status) ? 2 : 3} items={['Tiếp nhận', 'Xác minh', 'Phê duyệt', 'Kết quả'].map(title => ({ title }))} />
    {c.cancellation && <Alert title={c.cancellation.reason} type="info" showIcon style={{ marginTop: 20 }} />}
    {c.result && <section className="case-center__result"><h3>Kết quả xử lý</h3><p>{c.result}</p></section>}
    {c.vn_receipt && <section className="case-center__result"><h3>Phiếu nhận #{c.vn_receipt.id} · Lô #{c.vn_receipt.cn_batch_id}</h3><p>Dự kiến {c.vn_receipt.total_expected_packages} kiện · Thực nhận {c.vn_receipt.total_received_packages} kiện · Thiếu {c.vn_receipt.total_missing_packages} kiện</p><Link to="/vietnam-warehouse">Mở đối chiếu lô tại kho Việt Nam →</Link></section>}
    {c.cn_package && <section className="case-center__result"><h3>Kiện kho Trung Quốc #{c.cn_package.id}</h3><p>{c.cn_package.tracking_number} · {c.cn_package.status} · {c.cn_package.weight ?? '—'} kg</p><p>{c.cn_package.note}</p><Link to="/china-warehouse">Mở đối chiếu tại kho Trung Quốc →</Link></section>}
    {c.vn_package && <section className="case-center__result"><h3>Kiện kho Việt Nam #{c.vn_package.id}</h3><p>Lô #{c.vn_package.cn_batch_id} · {c.vn_package.tracking_number_snapshot}</p><p>Kiểm kiện: {c.vn_package.inspection_status} · Kiểm item: {c.vn_package.item_inspection_status} · Xử lý lỗi: {c.vn_package.error_resolution_status}</p><p>Trọng lượng: {c.vn_package.actual_weight ?? '—'} / {c.vn_package.cn_weight_snapshot ?? '—'} kg</p><p>{c.vn_package.exception_reason}</p><p>{c.vn_package.resolution_result}</p>{c.vn_package.inspectedItems?.map((item, i) => <p key={i}>Sản phẩm #{String(item.order_item_id ?? i + 1)} · Dự kiến {String(item.expected_quantity ?? '—')} / thực nhận {String(item.received_quantity ?? '—')} · {String(item.condition_status ?? '')}</p>)}<Link to="/vietnam-warehouse">Mở kiểm hàng và bằng chứng nguồn →</Link></section>}
  </>;
  const discussion = <><div className="case-center__messages">{c.messages.length ? c.messages.map(m => <article key={m.id} className={m.internal ? 'internal' : ''}><strong>{m.author}</strong> {m.internal && <Tag color="gold">Nội bộ</Tag>}<small>{date(m.created_at)}</small><p>{m.body}</p></article>) : <Empty description="Chưa có trao đổi" />}</div>{canUpdate && <><Select value={internal ? 'internal' : 'public'} onChange={value => setInternal(value === 'internal')} options={[{ value: 'public', label: 'Phản hồi cho khách' }, { value: 'internal', label: 'Ghi chú nội bộ' }]} /><Input.TextArea aria-label="Nội dung phản hồi" value={body} onChange={e => setBody(e.target.value)} rows={4} maxLength={10000} /><Button type="primary" loading={busy} disabled={!body.trim()} onClick={send}>Gửi phản hồi</Button></>}</>;
  const evidence = <><p>JPEG, PNG, WebP hoặc PDF · tối đa 5 MB/tệp, 5 tệp/lần, 30 tệp/hồ sơ.</p>{c.attachments.map(file => <div className="case-center__file" key={file.id}><Button type="link" onClick={() => run(() => downloadAttachment(c.id, file))}>{file.name}</Button><Tag>{file.internal ? 'Nội bộ' : 'Khách có thể xem'}</Tag></div>)}{canUpdate && <Space direction="vertical"><Select value={internal ? 'internal' : 'public'} onChange={value => setInternal(value === 'internal')} options={[{ value: 'public', label: 'Chia sẻ với khách' }, { value: 'internal', label: 'Nội bộ / chứng từ tài chính' }]} /><input aria-label="Chọn bằng chứng" type="file" multiple accept="image/jpeg,image/png,image/webp,application/pdf" onChange={e => setFiles(Array.from(e.target.files || []))} /><Button disabled={!files.length} loading={busy} onClick={upload}>Tải {files.length || ''} tệp bằng chứng</Button></Space>}</>;
  const dueInput = c.due_at ? new Date(Date.parse(c.due_at) - new Date(c.due_at).getTimezoneOffset() * 60000).toISOString().slice(0, 16) : '';
  const handling = <Form key={`${c.id}-${c.version}`} layout="vertical" initialValues={{ status: c.status, assigned_to: c.assignee?.id, department: c.department, priority: c.priority, result: c.result, due_at: dueInput }} onFinish={data => run(() => caseRequest(`/${c.id}/update`, { ...data, version: c.version, due_at: data.due_at ? new Date(data.due_at).toISOString() : null }))}>
    <Form.Item label="Trạng thái hồ sơ" name="status"><Select options={[c.status, ...c.transitions].map(v => ({ value: v, label: statuses[v] }))} /></Form.Item>
    {permissions.includes('assign') && <><Form.Item name="assigned_to" label="Người phụ trách"><Select allowClear options={c.assignees.map(u => ({ value: u.id, label: u.name }))} /></Form.Item><Form.Item name="department" label="Bộ phận phối hợp"><Select options={Object.entries(departments).map(([value, label]) => ({ value, label }))} /></Form.Item></>}
    <Form.Item name="priority" label="Ưu tiên"><Select options={[{ value: 'low', label: 'Thấp' }, { value: 'normal', label: 'Bình thường' }, { value: 'high', label: 'Cao' }, { value: 'urgent', label: 'Khẩn cấp' }]} /></Form.Item>
    <Form.Item name="due_at" label="Hạn xử lý"><Input type="datetime-local" /></Form.Item>
    <Form.Item name="result" label="Phương án / kết quả xử lý (khách hàng có thể xem)"><Input.TextArea rows={5} maxLength={10000} /></Form.Item>
    <Button htmlType="submit" type="primary" disabled={!canUpdate} loading={busy}>Lưu xử lý</Button>
    {c.type === 'cancel' && c.status === 'pending_approval' && c.cancellation?.can_cancel && permissions.includes('approve') && <Button danger style={{ marginLeft: 10 }} loading={busy} onClick={() => run(() => caseRequest(`/${c.id}/cancel-order`, { version: c.version, result: 'Đã xác minh đơn chưa mua; các khoản thu đã có kết quả hoàn hoặc khấu trừ được đối soát, chưa có vận đơn hoặc kiện. Phê duyệt hủy đơn.' }))}>Phê duyệt hủy đơn</Button>}
    <Alert style={{ marginTop: 18 }} type="info" title="Đóng hồ sơ không hoàn tất lỗi kho hoặc thay đổi chứng từ tài chính. Thực hiện xử lý nguồn tại module nghiệp vụ tương ứng." />
  </Form>;
  return <div className="case-center__detail"><Tag color={colors[c.status]}>{statuses[c.status]}</Tag><h2>{c.title}</h2><Tabs items={[
    { key: 'info', label: 'Thông tin & liên kết', children: info }, { key: 'messages', label: `Trao đổi (${c.messages.length})`, children: discussion },
    { key: 'evidence', label: `Bằng chứng (${c.attachments.length})`, children: evidence },
    { key: 'history', label: 'Lịch sử', children: <Timeline items={c.actions.map(a => ({ title: `${a.author || 'Hệ thống'} · ${date(a.created_at)}`, content: <><strong>{({ created: 'Tiếp nhận hồ sơ', updated: 'Cập nhật xử lý / phân công', status_changed: 'Chuyển trạng thái', message_added: 'Thêm trao đổi', evidence_added: 'Bổ sung bằng chứng', warehouse_updated: 'Đồng bộ thông tin kho', order_cancelled: 'Phê duyệt hủy đơn', refund_proposed: 'Đề xuất hoàn tiền', refund_review: 'Kiểm tra tài chính', refund_approve: 'Phê duyệt hoàn tiền', refund_execute: 'Ghi nhận thực hiện hoàn', refund_reconcile: 'Đối soát hoàn tiền', refund_reject: 'Từ chối hoàn tiền', refund_audit: 'Căn cứ xử lý tài chính (nội bộ)' } as Record<string, string>)[a.action] || a.action}</strong><ActionSummary data={a.data} /></> }))} /> },
    ...(canUpdate ? [{ key: 'handling', label: 'Phân công & xử lý', children: handling }] : []),
    { key: 'refunds', label: 'Phê duyệt & tài chính', children: <RefundPanel value={c} permissions={permissions} busy={busy} run={run} /> },
  ]} /></div>;
}
