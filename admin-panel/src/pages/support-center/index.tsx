import { useCallback, useEffect, useRef, useState } from 'react';
import { Alert, Button, Card, Drawer, Empty, Form, Input, Modal, Select, Space, Spin, Table, Tag, Tabs } from 'antd';
import { ReloadOutlined, PlusOutlined, CustomerServiceOutlined, SearchOutlined } from '@ant-design/icons';
import { caseRequest, colors, date, departments, statuses, types, type CaseDetail as Detail, type CaseRow, type Workspace } from './api';
import { CaseDetail } from './CaseDetail';
import './support-center.css';

export function SupportCenterPage() {
  const [workspace, setWorkspace] = useState<Workspace>();
  const [selected, setSelected] = useState<Detail>();
  const [selectedId, setSelectedId] = useState<number | null>(() => Number(new URLSearchParams(location.search).get('case')) || null);
  const [filters, setFilters] = useState({ type: '', status: '', department: '', q: '', page: 1 });
  const [loading, setLoading] = useState(false);
  const [detailLoading, setDetailLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const lock = useRef(false);
  const [error, setError] = useState('');
  const [detailError, setDetailError] = useState('');
  const [createOpen, setCreateOpen] = useState(false);
  const [createKey, setCreateKey] = useState(() => crypto.randomUUID());
  const [form] = Form.useForm();
  const optionsSequence = useRef({ order: 0, customer: 0 });
  const searchOptions = async (kind: 'order' | 'customer', q: string) => { const sequence = ++optionsSequence.current[kind]; try { const result = await caseRequest<{ data: { id: number; order_code: string; code: string; name: string }[] }>(`/options?${new URLSearchParams({ kind, q })}`); if (sequence === optionsSequence.current[kind]) setWorkspace(v => v ? { ...v, [kind === 'order' ? 'orders' : 'customers']: result.data } : v); } catch (reason) { setDetailError(reason instanceof Error ? reason.message : 'Không thể tra cứu.'); } };
  const load = useCallback(async () => {
    setLoading(true); setError('');
    try { const params = new URLSearchParams(Object.entries(filters).filter(([, v]) => v !== '').map(([k, v]) => [k, String(v)])); setWorkspace(await caseRequest<Workspace>(`?${params}`)); }
    catch (e) { setError(e instanceof Error ? e.message : 'Không thể tải hồ sơ.'); }
    finally { setLoading(false); }
  }, [filters]);
  useEffect(() => { void load(); }, [load]);
  useEffect(() => {
    if (!selectedId) { setSelected(undefined); return; }
    let active = true; setSelected(undefined); setDetailLoading(true); setDetailError('');
    caseRequest<{ case: Detail }>(`/${selectedId}`).then(result => { if (active) setSelected(result.case); }).catch(e => { if (active) setDetailError(e.message); }).finally(() => { if (active) setDetailLoading(false); });
    return () => { active = false; };
  }, [selectedId]);
  const run = async (work: () => Promise<unknown>) => {
    if (lock.current) return;
    lock.current = true; setBusy(true); setDetailError('');
    try { await work(); if (selectedId) setSelected((await caseRequest<{ case: Detail }>(`/${selectedId}`)).case); await load(); }
    catch (e) { setDetailError(e instanceof Error ? e.message : 'Thao tác thất bại.'); }
    finally { lock.current = false; setBusy(false); }
  };
  const filter = (key: string, value: string) => setFilters(v => ({ ...v, [key]: value, page: 1 }));
  const permissions = workspace?.permissions || [];
  const preview = selected || workspace?.data[0];
  return <main className="case-center">
    <header className="case-center__heading"><div><h1>Trung tâm xử lý yêu cầu & sự cố</h1><p>Tiếp nhận, phân công, xác minh và giải quyết vấn đề trong toàn bộ hành trình đơn hàng.</p></div><Space wrap><Button icon={<ReloadOutlined />} onClick={load} loading={loading}>Làm mới</Button>{permissions.includes('update') && <Button type="primary" icon={<PlusOutlined />} onClick={() => setCreateOpen(true)}>Tạo hồ sơ</Button>}</Space></header>
    {error && <Alert type="error" showIcon title={error} action={<Button onClick={load}>Thử lại</Button>} />}
    {!!workspace?.notifications?.length && <Alert type="info" title={`${workspace.notifications.length} cập nhật hồ sơ chưa đọc`} description={<Space wrap>{workspace.notifications.slice(0, 5).map(n => <Button size="small" key={n.id} onClick={() => { setSelectedId(n.support_case_id); void caseRequest(`/notifications/${n.id}/read`, {}).then(load).catch(() => {}); }}>Hồ sơ #{n.support_case_id} · {date(n.created_at)}</Button>)}</Space>} />}
    <section className="case-center__kpis">{[{ key: 'open', title: 'Yêu cầu mới', hint: 'Cần CSKH tiếp nhận', icon: '✉' }, { key: 'verifying', title: 'Đang xử lý', hint: 'Kho và CSKH đang phối hợp', icon: '◉' }, { key: 'pending_approval', title: 'Chờ phê duyệt', hint: 'Hủy đơn / hoàn tiền', icon: '◇' }, { key: 'overdue', title: 'Quá hạn xử lý', hint: 'Theo hạn xử lý đã phân công', icon: '!' }].map(k => <article key={k.key} className={`case-center__kpi ${k.key}`}><span>{k.title}</span><i>{k.icon}</i><strong>{workspace ? workspace.stats[k.key] : '—'}</strong><small>{k.hint}</small></article>)}</section>
    <div className="case-center__grid"><Card className="case-center__list" title={<div><h2>Danh sách hồ sơ cần xử lý</h2><p>Theo dõi tập trung từ khách hàng và từ nhân viên kho.</p></div>}>
      <Tabs activeKey={filters.type} onChange={v => filter('type', v)} items={[{ key: '', label: 'Tất cả' }, ...Object.entries({ support: 'Hỗ trợ', cancel: 'Hủy đơn', warehouse: 'Sự cố kho', refund: 'Hoàn tiền' }).filter(([key]) => key === 'warehouse' ? permissions.includes('cn_warehouse.read') || permissions.includes('vn_warehouse.read') : permissions.includes(`${key}.read`)).map(([key, label]) => ({ key, label }))]} />
      <div className="case-center__filters"><Input.Search allowClear prefix={<SearchOutlined />} placeholder="Tìm mã hồ sơ, mã đơn, khách hàng..." aria-label="Tìm hồ sơ" onSearch={v => filter('q', v)} /><Select aria-label="Lọc trạng thái" value={filters.status} onChange={v => filter('status', v)} options={[{ value: '', label: 'Tất cả trạng thái' }, ...Object.entries(statuses).map(([value, label]) => ({ value, label }))]} /><Select aria-label="Lọc bộ phận" value={filters.department} onChange={v => filter('department', v)} options={[{ value: '', label: 'Tất cả bộ phận' }, ...Object.entries(departments).map(([value, label]) => ({ value, label }))]} /></div>
      <Table<CaseRow> rowKey="id" loading={loading} dataSource={workspace?.data || []} scroll={{ x: 740 }} locale={{ emptyText: <Empty description={error ? 'Chưa thể tải hồ sơ' : 'Không có hồ sơ phù hợp'} /> }} onRow={c => ({ onClick: () => setSelectedId(c.id), style: { cursor: 'pointer' } })} pagination={{ current: filters.page, total: workspace?.meta.total || 0, pageSize: 20, showSizeChanger: false, onChange: page => setFilters(v => ({ ...v, page })), showTotal: total => `${total} hồ sơ` }} columns={[
        { title: 'Hồ sơ / vấn đề', key: 'case', render: (_, c) => <><button className="case-center__code" onClick={() => setSelectedId(c.id)}>{c.code}</button><strong className="case-center__title">{c.title}</strong><small>{types[c.type]} {['high', 'urgent'].includes(c.priority) && <Tag color="red">Ưu tiên</Tag>}</small></> },
        { title: 'Khách hàng / liên kết', key: 'customer', render: (_, c) => <><strong>{c.customer?.name || 'Chưa xác định'}</strong><small>{c.order?.order_code || 'Chưa liên kết đơn'}</small></> },
        { title: 'Trạng thái', dataIndex: 'status', render: v => <Tag color={colors[v]}>{statuses[v]}</Tag> },
        { title: 'Phụ trách', key: 'assignee', render: (_, c) => c.assignee?.name || departments[c.department] || 'Chưa phân công' },
        { title: 'Cập nhật', dataIndex: 'updated_at', render: date },
      ]} />
    </Card><Card className="case-center__preview" title="Chi tiết hồ sơ">{preview ? <><span className="case-center__code">{preview.code}</span><Tag color={colors[preview.status]}>{statuses[preview.status]}</Tag><h2>{preview.title}</h2><dl><dt>Khách hàng</dt><dd>{preview.customer?.name || 'Chưa xác định'}</dd><dt>Đơn liên quan</dt><dd>{preview.order?.order_code || 'Chưa liên kết'}</dd><dt>Người phụ trách</dt><dd>{preview.assignee?.name || departments[preview.department]}</dd></dl><p>Cập nhật: {date(preview.updated_at)}</p><Button block type="primary" onClick={() => setSelectedId(preview.id)}>Mở hồ sơ & xử lý</Button></> : <Empty description="Chọn hồ sơ để xem chi tiết" />}</Card></div>
    <h2 className="case-center__workflow-title">Quy trình xử lý thống nhất</h2><section className="case-center__workflow">{[['Tiếp nhận', 'Khách hoặc kho tạo hồ sơ'], ['Phân công & xác minh', 'Đúng bộ phận chịu trách nhiệm'], ['Đề xuất & phê duyệt', 'Theo căn cứ và quyền xử lý'], ['Giải quyết & thông báo', 'Lưu kết quả và chứng từ']].map(([title, text], i) => <article key={title}><i>{i + 1}</i><div><strong>{title}</strong><small>{text}</small></div></article>)}</section>
    <Drawer open={!!selectedId} closable={!busy} keyboard={!busy} maskClosable={!busy} onClose={() => { if (busy) return; setSelectedId(null); setDetailError(''); }} size="large" title={selected?.code || 'Chi tiết hồ sơ'} destroyOnHidden>{detailError && <Alert type="error" showIcon title={detailError} style={{ marginBottom: 16 }} />}{detailLoading ? <Spin /> : selected ? <CaseDetail key={selected.id} value={selected} permissions={permissions} busy={busy} run={run} /> : <Empty description="Không thể mở hồ sơ" />}</Drawer>
    <Modal title="Tạo hồ sơ xử lý" open={createOpen} onCancel={() => { if (!busy) setCreateOpen(false); }} footer={null} destroyOnHidden>{detailError && <Alert type="error" title={detailError} />}<Form form={form} layout="vertical" initialValues={{ type: 'support', category: 'order' }} onFinish={data => run(async () => { const result = await caseRequest<{ id: number }>('', { ...data, idempotency_key: createKey }); setCreateKey(crypto.randomUUID()); form.resetFields(); setCreateOpen(false); setSelectedId(result.id); })}>
      <Form.Item name="type" label="Loại hồ sơ" rules={[{ required: true }]}><Select options={Object.entries(types).filter(([key]) => ['support', 'cancel', 'refund'].includes(key) && permissions.includes(`${key}.read`)).map(([value, label]) => ({ value, label }))} /></Form.Item>
      <Form.Item name="customer_id" label="Khách hàng (cần chọn nếu không liên kết đơn)"><Select showSearch onSearch={q => void searchOptions('customer', q)} optionFilterProp="label" allowClear options={(workspace?.customers || []).map(c => ({ value: c.id, label: `${c.code} · ${c.name}` }))} /></Form.Item>
      <Form.Item name="order_id" label="Đơn liên quan"><Select showSearch onSearch={q => void searchOptions('order', q)} optionFilterProp="label" allowClear options={(workspace?.orders || []).map(o => ({ value: o.id, label: o.order_code }))} /></Form.Item>
      <Form.Item name="category" label="Nhóm vấn đề" rules={[{ required: true }]}><Select options={[['order', 'Đơn hàng'], ['tracking', 'Vận chuyển'], ['missing', 'Thiếu hàng'], ['damaged', 'Hư hại'], ['payment', 'Thanh toán'], ['other', 'Khác']].map(([value, label]) => ({ value, label }))} /></Form.Item>
      <Form.Item name="title" label="Tiêu đề" rules={[{ required: true, min: 5 }]}><Input maxLength={255} /></Form.Item><Form.Item name="description" label="Nội dung và căn cứ" rules={[{ required: true, min: 10 }]}><Input.TextArea rows={4} maxLength={10000} /></Form.Item><Button icon={<CustomerServiceOutlined />} htmlType="submit" type="primary" loading={busy}>Tạo hồ sơ</Button>
    </Form></Modal>
  </main>;
}
