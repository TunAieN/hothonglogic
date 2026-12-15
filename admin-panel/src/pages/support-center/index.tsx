import { ContextMessageButton } from '../customer-notifications/context';
import { useMessageContext } from '../customer-notifications/useMessageContext';
import { isReadCancellation } from "../../shared/data/readRequests";
import { getQaContext, subscribeQaContext } from "./qaContextState";
import { useCallback, useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { Alert, Button, Card, Empty, Form, Input, Modal, Select, Space, Spin, Table, Tag, Tabs, message } from 'antd';
import { useGetIdentity } from '@refinedev/core';
import { ReloadOutlined, PlusOutlined, CustomerServiceOutlined, SearchOutlined } from '@ant-design/icons';
import { caseRequest, SupportApiError, colors, date, departments, statuses, types, type CaseDetail as Detail, type CaseRow, type Workspace } from './api';
import { CaseDetail } from './CaseDetail';
import './support-center.css';
import { incidentCategories, moduleRequest, type SupportModule } from './moduleApi';
import { IncidentCreateForm } from './IncidentCreateForm';
import './modules.css';
import { SupportRequestFields } from './SupportRequestFields';
import { SupportCaseHeader } from './SupportCaseHeader';
import { trapCustomerModalTab } from './customerModalFocus';
import { CustomerSupportList } from './CustomerSupportList';
import './customer-flexible.css';

export function CustomerSupportPage() { return <SupportCenterPage module="customer" />; }
export function IncidentManagementPage() { return <SupportCenterPage module="incidents" />; }
export function SupportCenterPage({ module }: { module?: SupportModule }) {
  useEffect(() => {
    if (module !== 'customer') return;
    window.addEventListener('keydown', trapCustomerModalTab, true);
    return () => window.removeEventListener('keydown', trapCustomerModalTab, true);
  }, [module]);
  const incident = module === 'incidents';
  const title = incident ? 'Xử lý sự cố' : module ? 'Hỗ trợ khách hàng' : 'Trung tâm xử lý yêu cầu & sự cố';
  const qaContext = useSyncExternalStore(subscribeQaContext, getQaContext);
  const read = useCallback(<T,>(path = '', signal?: AbortSignal) => {
    // A context change invalidates active list/detail reads even when the path is identical.
    void qaContext;
    return module
      ? signal ? moduleRequest<T>(module, path, undefined, { signal }) : moduleRequest<T>(module, path)
      : signal ? caseRequest<T>(path, undefined, { signal }) : caseRequest<T>(path);
  }, [module, qaContext]);
  const { data: identity } = useGetIdentity<{ id: string | number }>();
  const [confirmModal, confirmContext] = Modal.useModal();
  const dirty = useRef(false);
  const reportDirty = useCallback((value: boolean) => { dirty.current = value; }, []);
  const [workspace, setWorkspace] = useState<Workspace>();
  const [selected, setSelected] = useState<Detail>();
  const [selectedId, setSelectedId] = useState<number | null>(() => Number(new URLSearchParams(location.search).get('case')) || null);
  useMessageContext(selectedId ? {kind:'support',id:String(selectedId)} : null);
  const [filters, setFilters] = useState({ type: '', status: '', department: '', category: '', assigned_to: '', priority: '', q: '', page: 1 });
  const [dateRange, setDateRange] = useState({ from: '', to: '' });
  const [pendingWork] = useState<Record<number, { updated: string; text: string }>>({});
  const [loading, setLoading] = useState(false);
  const [detailLoading, setDetailLoading] = useState(false);
  const [detailReadBlocked, setDetailReadBlocked] = useState(false);
  const detailReadId = useRef<number | null>(null);
  const [busy, setBusy] = useState(false);
  const lock = useRef(false);
  const [error, setError] = useState('');
  const [detailError, setDetailError] = useState('');
  const [createOpen, setCreateOpen] = useState(false);
  const showWork = false;
  const [caseScope, setCaseScope] = useState(() => { const v = new URLSearchParams(location.search).get('view'); return ['all','mine','unassigned','resolved'].includes(v || '') ? v! : 'all'; });
  useEffect(() => { if (module !== 'customer') return; const p = new URLSearchParams(location.search); const old = p.get('tab') || p.get('scope'); if (['mine','queue','all'].includes(old || '') || (p.has('work') && !p.has('case'))) { if(old)p.set('scope', old); p.delete('tab'); location.replace('/assigned-work?' + p); } }, [module]);
  useEffect(() => { const p = new URLSearchParams(location.search); if (selectedId) p.set('case',String(selectedId)); else { p.delete('case'); p.delete('work'); } if (module === 'customer') p.set('view',caseScope); history.replaceState(null,'',location.pathname + (p.size ? '?' + p : '')); }, [selectedId,caseScope,module]);
  useEffect(() => { const back=()=>{ const p=new URLSearchParams(location.search); setSelectedId(Number(p.get('case'))||null); const view=p.get('view')||'all';setCaseScope(['all','mine','unassigned','resolved'].includes(view)?view:'all'); };window.addEventListener('popstate',back);return()=>window.removeEventListener('popstate',back); }, []);
  const [expanded, setExpanded] = useState(false);
  const [toast, toastContext] = message.useMessage();
  const [createKey, setCreateKey] = useState(() => crypto.randomUUID());
  const [form] = Form.useForm();
  const optionsSequence = useRef({ order: 0, customer: 0 });
  const searchOptions = async (kind: 'order' | 'customer', q: string) => { const sequence = ++optionsSequence.current[kind]; try { const result = await caseRequest<{ data: { id: number; order_code: string; code: string; name: string }[] }>(`/options?${new URLSearchParams({ kind, q })}`); if (sequence === optionsSequence.current[kind]) setWorkspace(v => v ? { ...v, [kind === 'order' ? 'orders' : 'customers']: result.data } : v); } catch (reason) { setDetailError(reason instanceof Error ? reason.message : 'Không thể tra cứu.'); } };
  const workspaceRead = useRef<AbortController | null>(null);
  const load = useCallback(async () => {
    workspaceRead.current?.abort();
    const controller = new AbortController(); workspaceRead.current = controller;
    setLoading(true); setError('');
    try { const params = new URLSearchParams(Object.entries({...filters, ...(module === 'customer' ? { case_scope: caseScope } : {})}).filter(([, v]) => v !== '').map(([k, v]) => [k, String(v)])); const result = await read<Workspace>(`?${params}`, controller.signal); if (!controller.signal.aborted) setWorkspace(result); }
    catch (e) { if (!controller.signal.aborted && !isReadCancellation(e)) setError(e instanceof Error ? e.message : 'Không thể tải hồ sơ.'); }
    finally { if (!controller.signal.aborted) setLoading(false); }
  }, [filters, read, module, caseScope]);
  useEffect(() => { void load(); return () => { workspaceRead.current?.abort(); }; }, [load]);
  useEffect(() => {
    if (!selectedId) { detailReadId.current = null; setSelected(undefined); return; }
    const controller = new AbortController(); let active = true;
    // Refresh the same case in place when QA context changes; retain its unsent draft.
    if (detailReadId.current !== selectedId) setSelected(undefined);
    detailReadId.current = selectedId; setDetailLoading(true); setDetailReadBlocked(false); setDetailError('');
    read<{ case: Detail }>(`/${selectedId}`, controller.signal).then(result => { if (active) { setSelected(result.case); setDetailReadBlocked(false); } }).catch(e => { if (active) { setDetailError(e.message); setDetailReadBlocked(true); } }).finally(() => { if (active) setDetailLoading(false); });
    return () => { active = false; controller.abort(); };
  }, [selectedId, read]);
  useEffect(() => {
    if (!selectedId) return;
    let active = true;
    const timer = setInterval(async () => {
      if (document.visibilityState === 'hidden' || dirty.current || lock.current) return;
      try {
        const result = await read<{ case: Detail }>(`/${selectedId}`);
        if (active && !dirty.current && !lock.current) setSelected(result.case);
      } catch { /* Preserve the last valid view; manual refresh remains available. */ }
    }, 30000);
    return () => { active = false; clearInterval(timer); };
  }, [selectedId, read]);
  const run = async (work: () => Promise<unknown>) => {
    if (lock.current) return;
    lock.current = true; setBusy(true); setDetailError('');
    try { await work(); if (selectedId) setSelected((await read<{ case: Detail }>(`/${selectedId}`)).case); await load(); if (module === 'customer') void toast.success('Thao tác thành công theo xác nhận từ hệ thống.'); }
    catch (e) { setDetailError(e instanceof SupportApiError && e.status === 409 ? `${e.message} Dữ liệu đã đổi. Giữ bản nháp, kiểm tra lịch sử rồi tải lại hồ sơ trước khi gửi lại.` : e instanceof Error ? e.message : 'Thao tác thất bại.'); }
    finally { lock.current = false; setBusy(false); }
  };
  const refreshDetail = async () => {
    if (!selectedId || lock.current) return;
    lock.current = true; setBusy(true);
    try {
      // Keep the same case component mounted so local form drafts survive a 409.
      setSelected((await read<{ case: Detail }>(`/${selectedId}`)).case);
      setDetailReadBlocked(false);
      setDetailError('');
    } catch (reason) { setDetailError(reason instanceof Error ? reason.message : 'Không thể tải lại hồ sơ.'); }
    finally { lock.current = false; setBusy(false); }
  };
  const filter = (key: string, value: string) => setFilters(v => ({ ...v, [key]: value, page: 1 }));
  const permissions = workspace?.permissions || [];
  const preview = selected || workspace?.data[0];
  const closeDetail = () => {
    if (lock.current) return;
    const close = () => { dirty.current = false; setSelectedId(null); setDetailError(''); };
    if (dirty.current) confirmModal.confirm({ title: 'Bỏ nội dung chưa lưu?', content: 'Phản hồi, tệp đã chọn hoặc thay đổi chưa gửi sẽ bị bỏ khi đóng hồ sơ.', okText: 'Bỏ thay đổi và đóng', cancelText: 'Tiếp tục chỉnh sửa', okButtonProps: { danger: true }, onOk: close });
    else close();
  };
  useEffect(() => {
    if (!selectedId) return;
    const warn = (event: BeforeUnloadEvent) => { if (dirty.current) { event.preventDefault(); event.returnValue = ''; } };
    window.addEventListener('beforeunload', warn); return () => window.removeEventListener('beforeunload', warn);
  }, [selectedId]);
  const kpis = incident ? [{ key: 'total', title: 'Tổng sự cố' }, { key: 'open', title: 'Chờ xác minh' }, { key: 'verifying', title: 'Đang điều tra' }, { key: 'waiting_partner', title: 'Chờ đối tác' }, { key: 'pending_approval', title: 'Chờ duyệt phương án' }, { key: 'resolved', title: 'Đã xử lý' }] : module ? [{ key: 'total', title: 'Tổng yêu cầu' }, { key: 'open', title: 'Yêu cầu mới' }, { key: 'processing', title: 'Đang xử lý' }, { key: 'waiting_customer', title: 'Chờ khách bổ sung' }, { key: 'waiting_other', title: 'Chờ bộ phận khác' }, { key: 'overdue', title: 'Quá hạn' }, { key: 'resolved', title: 'Đã giải quyết' }] : [{ key: 'open', title: 'Yêu cầu mới' }, { key: 'verifying', title: 'Đang xử lý' }, { key: 'pending_approval', title: 'Chờ phê duyệt' }, { key: 'overdue', title: 'Quá hạn xử lý' }];
  return <main className={`case-center sc-module-${module || 'legacy'}${module === 'customer' ? ' csr-page' : ''}`}>
    {confirmContext}{toastContext}
    {module === 'customer' && <CustomerSupportList workspace={workspace} loading={loading} error={error} filters={filters} filter={filter} onPage={page => setFilters(v => ({...v,page}))} onOpen={setSelectedId} onCreate={() => setCreateOpen(true)} onRefresh={load} onReadNotification={(id,caseId) => {setSelectedId(caseId);void caseRequest(`/notifications/${id}/read`,{}).then(load).catch(reason=>setError(reason.message));}} caseScope={caseScope} onScope={v=>{setCaseScope(v);setFilters(old=>({...old,page:1,status:'',assigned_to:''}));}} dateRange={dateRange} onDates={setDateRange} />}
    {Boolean(module !== 'customer') && <div hidden={showWork}>
    <header className="case-center__heading"><div><nav aria-label="Đường dẫn trang">Hỗ trợ & vận hành / {title}</nav><h1>{title}</h1><p>{incident ? 'Điều tra vấn đề thực tế, phân công đúng bộ phận và theo dõi nghĩa vụ xử lý.' : 'CSKH tiếp nhận, liên hệ khách và theo dõi kết quả từ các bộ phận.'}</p></div><Space wrap><Button icon={<ReloadOutlined aria-hidden />} onClick={load} loading={loading}>Làm mới</Button>{permissions.includes('update') && <Button type="primary" icon={<PlusOutlined aria-hidden />} onClick={() => setCreateOpen(true)}>{module ? incident ? 'Ghi nhận sự cố' : 'Tạo yêu cầu hỗ trợ' : 'Tạo hồ sơ'}</Button>}</Space></header>
    {error && <Alert type="error" showIcon title={error} action={<Button onClick={load}>Thử lại</Button>} />}
    {!!workspace?.notifications?.length && <Alert type="info" title={`${workspace.notifications.length} cập nhật hồ sơ chưa đọc`} description={<Space wrap>{workspace.notifications.slice(0, 5).map(n => <Button size="small" key={n.id} onClick={() => { setSelectedId(n.support_case_id); void caseRequest(`/notifications/${n.id}/read`, {}).then(load).catch(() => {}); }}>Hồ sơ #{n.support_case_id} · {date(n.created_at)}</Button>)}</Space>} />}
    <section className="case-center__kpis">{kpis.map(k => <article key={k.key} className={`case-center__kpi ${k.key}`}><span>{k.title}</span><strong>{workspace ? workspace.stats[k.key] ?? 0 : '—'}</strong></article>)}</section>
    <div className="case-center__grid"><Card className="case-center__list" title={<div><h2>{incident ? 'Sự cố cần điều tra và xử lý' : 'Yêu cầu khách hàng'}</h2><p>{incident ? 'Nguồn phát hiện, người phụ trách và nghĩa vụ còn lại.' : 'Người liên hệ khách, tiến độ và thời hạn phản hồi.'}</p></div>}>
      <Tabs activeKey={filters.type} onChange={v => filter('type', v)} items={[{ key: '', label: 'Tất cả' }, ...Object.entries(incident ? { cn_warehouse: 'Kho TQ', vn_warehouse: 'Kho VN', support: 'Mua hàng / vận chuyển' } : module ? { support: 'Hỗ trợ & phản ánh', cancel: 'Hủy đơn', refund: 'Hoàn tiền' } : { support: 'Hỗ trợ', cancel: 'Hủy đơn', warehouse: 'Sự cố kho', refund: 'Hoàn tiền' }).filter(([key]) => key === 'warehouse' ? permissions.includes('cn_warehouse.read') || permissions.includes('vn_warehouse.read') : permissions.includes(`${key}.read`)).map(([key, label]) => ({ key, label }))]} />
      <div className="case-center__filters"><Input.Search allowClear prefix={<SearchOutlined aria-hidden />} placeholder="Tìm mã hồ sơ, mã đơn, khách hàng..." aria-label="Tìm hồ sơ" onSearch={v => filter('q', v)} /><Select aria-label="Lọc trạng thái" value={filters.status} onChange={v => filter('status', v)} options={[{ value: '', label: 'Tất cả trạng thái' }, ...Object.entries(statuses).map(([value, label]) => ({ value, label }))]} /><Select aria-label="Lọc bộ phận" value={filters.department} onChange={v => filter('department', v)} options={[{ value: '', label: 'Tất cả bộ phận' }, ...Object.entries(departments).map(([value, label]) => ({ value, label }))]} /></div>
      <div className="case-center__filters sc-request-filters">{module === 'customer' && <><Select allowClear placeholder="Nhóm yêu cầu" aria-label="Lọc nhóm yêu cầu" value={filters.category || undefined} options={Object.entries(workspace?.catalog || {}).map(([value, g]) => ({ value, label: g.label }))} onChange={v => filter('category', v || '')} /><Select allowClear placeholder="CSKH phụ trách" aria-label="Lọc người phụ trách" value={filters.assigned_to || undefined} options={(workspace?.staff || []).map(u => ({ value: String(u.id), label: u.name }))} onChange={v => filter('assigned_to', v || '')} /><Select allowClear placeholder="Mức ưu tiên" aria-label="Lọc mức ưu tiên" value={filters.priority || undefined} options={Object.entries({ low: 'Thấp', normal: 'Bình thường', high: 'Cao', urgent: 'Khẩn cấp' }).map(([value, label]) => ({ value, label }))} onChange={v => filter('priority', v || '')} /><div className="csr-dates"><Input type="date" aria-label="Từ ngày tạo (trang đang xem)" value={dateRange.from} onChange={event => setDateRange(previous => ({ ...previous, from: event.target.value }))} /><span>–</span><Input type="date" aria-label="Đến ngày tạo (trang đang xem)" value={dateRange.to} onChange={event => setDateRange(previous => ({ ...previous, to: event.target.value }))} /></div></>}</div>{module === 'customer' && (dateRange.from || dateRange.to) && <p className="csr-time-note">Thời gian đang lọc các hồ sơ trong trang hiện tại. API hiện chưa hỗ trợ lọc thời gian trên toàn bộ danh sách.</p>}
      <Table<CaseRow> rowKey="id" loading={loading} dataSource={(workspace?.data || []).filter(row => module !== 'customer' || (!dateRange.from || row.created_at.slice(0, 10) >= dateRange.from) && (!dateRange.to || row.created_at.slice(0, 10) <= dateRange.to))} scroll={{ x: 740 }} locale={{ emptyText: <Empty description={error ? 'Chưa thể tải hồ sơ' : 'Không có hồ sơ phù hợp'} /> }} onRow={c => ({ onClick: () => setSelectedId(c.id), style: { cursor: 'pointer' } })} pagination={{ current: filters.page, total: workspace?.meta.total || 0, pageSize: 20, showSizeChanger: false, onChange: page => setFilters(v => ({ ...v, page })), showTotal: total => `${total} hồ sơ` }} columns={[
        { title: 'Hồ sơ / vấn đề', key: 'case', render: (_, c) => <><button className="case-center__code" onClick={() => setSelectedId(c.id)}>{c.code}</button><strong className="case-center__title" title={c.title}>{c.title}</strong><small>{incident ? incidentCategories[c.category] || types[c.type] : c.group_label || types[c.type]} {['high', 'urgent'].includes(c.priority) && <Tag color="red">Ưu tiên</Tag>}</small></> },
        { title: incident ? 'Kiện / vận đơn / nguồn' : 'Khách hàng / liên kết', key: 'customer', render: (_, c) => <><strong>{incident ? c.source_label || c.order?.order_code || 'Chưa xác định chủ kiện' : c.customer?.name || 'Chưa xác định'}</strong><small>{incident ? `${incidentCategories[c.category] || types[c.type]}${c.receipt_id ? ' · Phiếu nhận #' + c.receipt_id : ''}` : c.order?.order_code || 'Chưa liên kết đơn'}</small></> },
        { title: 'Trạng thái', dataIndex: 'status', render: v => <Tag color={colors[v]}>{statuses[v]}</Tag> },
        { title: 'Phụ trách', key: 'assignee', render: (_, c) => c.assignee?.name || (module === 'customer' ? 'Chưa phân công' : departments[c.department] || 'Chưa phân công') },
        ...(module ? [{ title: incident ? 'Ảnh hưởng / hạn' : 'Ưu tiên / hạn', key: 'due', render: (_: unknown, c: CaseRow) => <><Tag color={['high', 'urgent'].includes(c.priority) ? 'red' : undefined}>{({ low: 'Thấp', normal: 'Bình thường', high: 'Cao', urgent: 'Khẩn cấp' } as Record<string, string>)[c.priority]}</Tag><small>{date(c.due_at)}</small></> }] : []),
        ...(module === 'customer' ? [{ title: 'Công việc đang chờ', key: 'work', render: (_: unknown, c: CaseRow) => <span className="csr-pending-work">{pendingWork[c.id]?.updated === c.updated_at ? pendingWork[c.id].text : 'Mở hồ sơ để xem công việc'}</span> }, { title: '', key: 'open', render: (_: unknown, c: CaseRow) => <Button onClick={event => { event.stopPropagation(); setSelectedId(c.id); }}>Xử lý</Button> }] : [{ title: 'Cập nhật', dataIndex: 'updated_at', render: date }]),
      ]} />
    </Card><Card className="case-center__preview" title="Chi tiết hồ sơ">{preview ? <><span className="case-center__code">{preview.code}</span><ContextMessageButton kind="support" id={String(preview.id)} /><Tag color={colors[preview.status]}>{statuses[preview.status]}</Tag><h2>{preview.title}</h2><dl><dt>Khách hàng</dt><dd>{preview.customer?.name || 'Chưa xác định'}</dd><dt>Đơn liên quan</dt><dd>{preview.order?.order_code || 'Chưa liên kết'}</dd><dt>Người phụ trách</dt><dd>{preview.assignee?.name || departments[preview.department]}</dd></dl><p>Cập nhật: {date(preview.updated_at)}</p><Button block type="primary" onClick={() => setSelectedId(preview.id)}>Mở hồ sơ & xử lý</Button></> : <Empty description="Chọn hồ sơ để xem chi tiết" />}</Card></div>
    <h2 className="case-center__workflow-title">{incident ? 'Điều tra sự cố' : 'Quy trình hỗ trợ khách'}</h2><section className="case-center__workflow">{[['Tiếp nhận', 'Khách hoặc kho tạo hồ sơ'], ['Phân công & xác minh', 'Đúng bộ phận chịu trách nhiệm'], ['Đề xuất & phê duyệt', 'Theo căn cứ và quyền xử lý'], ['Giải quyết & thông báo', 'Lưu kết quả và chứng từ']].map(([title, text], i) => <article key={title}><i>{i + 1}</i><div><strong>{title}</strong><small>{text}</small></div></article>)}</section>
    </div>}<Modal open={!!selectedId} centered width={module === 'customer' ? expanded ? 'calc(100vw - 20px)' : 1540 : 1120} style={{ maxWidth: module === 'customer' ? 'calc(100vw - 24px)' : '92vw' }} className={`sc-detail-modal sc-detail-modal--${module || 'legacy'}${module === 'customer' ? ` csr-shell${expanded ? ' csr-expanded' : ''}` : ''}`}  closable={!busy} keyboard={!busy} mask={{ closable: !busy }} onCancel={closeDetail} footer={null} destroyOnHidden title={module === 'customer' ? <SupportCaseHeader value={selected} actorId={identity ? Number(identity.id) : undefined} expanded={expanded} onExpand={() => setExpanded(value => !value)} /> : <div className="sc-modal-heading"><span className="sc-modal-heading__icon"><CustomerServiceOutlined aria-hidden /></span><div><p>{incident ? 'Hồ sơ sự cố' : 'Chi tiết yêu cầu hỗ trợ'} <span>· {selected?.code || 'Đang tải hồ sơ…'}</span></p><h2>{selected?.title || 'Yêu cầu hỗ trợ'}</h2>{selected && <><Tag color={colors[selected.status]}>{statuses[selected.status]}</Tag><small className="sc-modal-context">{selected.customer?.name || 'Chưa xác định khách'} · {selected.order?.order_code || 'Chưa liên kết đơn'} · {selected.assignee?.name || 'Chưa phân công'}</small></>}</div></div>}>
      {detailError && <Alert className="sc-detail-error" type="error" showIcon title={detailError} action={selected && <Button disabled={busy} onClick={() => void refreshDetail()}>Tải lại hồ sơ, giữ bản nháp</Button>} />}
      {selected && !busy && !detailLoading && !detailReadBlocked && <div style={{ marginBottom: 12 }}><ContextMessageButton kind="support" id={String(selected.id)} /></div>}
      {selected ? <CaseDetail key={selected.id} value={selected} permissions={permissions} busy={busy || detailLoading || detailReadBlocked} run={run} onClose={closeDetail} onDirtyChange={reportDirty} actorId={identity ? Number(identity.id) : undefined} module={module} catalog={workspace?.catalog} /> : detailLoading ? <div className="sc-detail-loading"><Spin description="Đang tải hồ sơ…"><div /></Spin></div> : <Empty description="Không thể mở hồ sơ" />}
    </Modal>
    <Modal centered className="sc-create-modal" width={680} title={incident ? 'Ghi nhận sự cố thực tế' : 'Tạo yêu cầu hỗ trợ'} open={createOpen} onCancel={() => { if (!busy) setCreateOpen(false); }} footer={null} destroyOnHidden>{detailError && <Alert type="error" title={detailError} />}{incident ? <IncidentCreateForm busy={busy} run={run} onCreated={id => { setCreateOpen(false); setSelectedId(id); }} /> : <Form form={form} layout="vertical" initialValues={{ type: 'support', category: module ? 'consultation' : 'order' }} onFinish={data => run(async () => { const result = await caseRequest<{ id: number }>('', { ...data, idempotency_key: createKey }); setCreateKey(crypto.randomUUID()); form.resetFields(); setCreateOpen(false); setSelectedId(result.id); })}>
      {module === 'customer' ? <Form.Item name="type" hidden><Input /></Form.Item> : <Form.Item name="type" label="Loại hồ sơ" rules={[{ required: true }]}><Select options={Object.entries(types).filter(([key]) => ['support', 'cancel', 'refund'].includes(key) && permissions.includes(`${key}.read`)).map(([value, label]) => ({ value, label }))} /></Form.Item>}
      <Form.Item name="customer_id" label="Khách hàng (cần chọn nếu không liên kết đơn)"><Select showSearch onSearch={q => void searchOptions('customer', q)} optionFilterProp="label" allowClear options={(workspace?.customers || []).map(c => ({ value: c.id, label: `${c.code} · ${c.name}` }))} /></Form.Item>
      <Form.Item name="order_id" label="Đơn liên quan"><Select showSearch onSearch={q => void searchOptions('order', q)} optionFilterProp="label" allowClear options={(workspace?.orders || []).map(o => ({ value: o.id, label: o.order_code }))} /></Form.Item>
      {module === 'customer' ? <><Form.Item name="category" label="Nhóm yêu cầu" rules={[{ required: true }]}><Select options={Object.entries(workspace?.catalog || {}).filter(([, g]) => permissions.includes(`${g.type}.read`)).map(([value, g]) => ({ value, label: g.label }))} onChange={value => { form.setFieldsValue({ type: workspace?.catalog?.[value].type || 'support' }); form.setFieldValue('request_context', {}); }} /></Form.Item><SupportRequestFields form={form} /></> : <Form.Item name="category" label="Nhóm vấn đề" rules={[{ required: true }]}><Select options={[['order', 'Đơn hàng'], ['tracking', 'Vận chuyển'], ['missing', 'Thiếu hàng'], ['damaged', 'Hư hại'], ['payment', 'Thanh toán'], ['other', 'Khác']].map(([value, label]) => ({ value, label }))} /></Form.Item>}
      <Form.Item name="title" label="Tiêu đề" rules={[{ required: true, min: 5 }]}><Input maxLength={255} /></Form.Item><Form.Item name="description" label="Nội dung và căn cứ" rules={[{ required: true, min: 10 }]}><Input.TextArea rows={4} maxLength={10000} /></Form.Item><Button icon={<CustomerServiceOutlined aria-hidden />} htmlType="submit" type="primary" loading={busy}>Tạo hồ sơ</Button>
    </Form>}</Modal>
  </main>;
}
