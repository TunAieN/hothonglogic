import { useCallback, useEffect, useRef, useState } from 'react';
import { useGetIdentity } from '@refinedev/core';
import { Alert, Button, Card, Input, Modal, Select, Space, Statistic, Table, Tabs, Tag, Typography } from 'antd';
import { BellOutlined, CheckCircleOutlined, EyeOutlined, MailOutlined, PlusOutlined, SendOutlined } from '@ant-design/icons';
import { hasPermission } from '../../shared/auth/permissions';
import type { User } from '../../shared/types';
import { api, errorMessage, priorityLabels, typeLabels } from './api';
import type { Filters, History, HistoryRow } from './api';
import { NotificationCatalogView } from './templates';
import './notifications.css';

export function CustomerNotificationsPage() {
  const { data: user } = useGetIdentity<User>();
  const [filters, setFilters] = useState<Filters>({ page: 1 });
  const [data, setData] = useState<History>();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [selected, setSelected] = useState<HistoryRow>();
  const [tab, setTab] = useState('all');
  const sequence = useRef(0);
  const invalidateRequests = useCallback(() => { sequence.current++; }, []);
  const load = useCallback(async () => {
    const current = ++sequence.current; setBusy(true);
    try { const result = await api.history(filters); if (current === sequence.current) { setData(result); setError(''); } }
    catch (reason) { if (current === sequence.current) { setError(errorMessage(reason)); setData(undefined); } }
    finally { if (current === sequence.current) setBusy(false); }
  }, [filters]);
  useEffect(() => { void load(); const handler = () => { void load(); }; window.addEventListener('customer-notification:sent', handler); return () => { invalidateRequests(); window.removeEventListener('customer-notification:sent', handler); }; }, [load, invalidateRequests]);
  const filter = (changes: Partial<Filters>) => setFilters(current => ({ ...current, ...changes, page: 1 }));
  const stats = data?.stats;
  const canSend = hasPermission(user, 'customer_notifications.send');
  return <section className="notification-center"><div className="notification-center-header"><Space size={12}><BellOutlined style={{ fontSize: 24, color: '#123e66' }} /><div><Typography.Title level={3} style={{ margin: 0, color: '#163e63' }}>Quản lý thông báo</Typography.Title><Typography.Text type="secondary">Quản lý thông báo gửi đến khách hàng</Typography.Text></div></Space><Space>{canSend && <Button type="primary" icon={<PlusOutlined />} onClick={() => window.dispatchEvent(new CustomEvent('customer-notification:compose'))}>Tạo thông báo</Button>}{hasPermission(user, 'customer_notifications.send_bulk') && <Button onClick={() => window.dispatchEvent(new CustomEvent('customer-notification:compose', { detail: { bulk: true } }))}>Gửi nhiều khách hàng</Button>}</Space></div>
    <div className="notification-center-stats">{[['total','Tổng thông báo',<BellOutlined />], ['sent','Đã gửi',<SendOutlined />], ['read','Đã đọc',<CheckCircleOutlined />], ['unread','Chưa đọc',<MailOutlined />]].map(([key, title, icon]) => <Card key={String(key)}><Statistic title={title} value={stats ? stats[key as 'total'] : '—'} prefix={icon} /></Card>)}</div>
    {error && <Alert type="error" showIcon title={error} action={<Button onClick={() => void load()}>Thử lại</Button>} />}
    <Card><Tabs activeKey={tab} onChange={value => { setTab(value); filter({ source: value === 'staff' || value === 'system' ? value : undefined }); }} items={[{ key: 'all', label: 'Tất cả thông báo' }, { key: 'staff', label: 'Nhân viên gửi' }, { key: 'system', label: 'Tự động' }, ...(canSend ? [{ key: 'templates', label: 'Mẫu thông báo' }] : [])]} />
      {tab === 'templates' ? <NotificationCatalogView /> : <><Space wrap style={{ marginBottom: 16, width: '100%' }}>
        <Input.Search placeholder="Tìm tiêu đề, mã hoặc tên khách hàng…" allowClear style={{ width: 320, maxWidth: '100%' }} onSearch={search => filter({ search: search || undefined })} />
        <Select allowClear placeholder="Loại thông báo" style={{ width: 190 }} onChange={type => filter({ type })} options={Object.entries(typeLabels).map(([value, label]) => ({ value, label }))} />
        <Select allowClear placeholder="Trạng thái đọc" style={{ width: 150 }} onChange={read => filter({ read })} options={[{ value: 'read', label: 'Đã đọc' }, { value: 'unread', label: 'Chưa đọc' }]} />
        <Select allowClear placeholder="Mức ưu tiên" style={{ width: 150 }} onChange={priority => filter({ priority })} options={Object.entries(priorityLabels).map(([value, label]) => ({ value, label }))} />
        <Input type="number" min={1} placeholder="ID người gửi" style={{ width: 140 }} onBlur={e => filter({ sender_id: Number(e.target.value) || undefined })} />
        <Input type="date" aria-label="Từ ngày" style={{ width: 155 }} onChange={e => filter({ from: e.target.value || undefined })} />
        <Input type="date" aria-label="Đến ngày" style={{ width: 155 }} onChange={e => filter({ to: e.target.value || undefined })} />
      </Space><Table<HistoryRow> rowKey="id" loading={busy} dataSource={data?.rows ?? []} scroll={{ x: 950 }} pagination={{ current: filters.page, pageSize: 20, total: data?.total ?? 0, showSizeChanger: false, onChange: page => setFilters(current => ({ ...current, page })) }} columns={[
        { title: 'Thông báo', key: 'title', width: 280, render: (_, row) => <><Typography.Text strong>{row.title}</Typography.Text><br /><Typography.Text type="secondary">#{row.id} · {typeLabels[row.type] ?? 'Thông báo hệ thống'}</Typography.Text></> },
        { title: 'Người nhận', key: 'recipient', render: (_, row) => <>{row.customer?.code}<br /><Typography.Text type="secondary">{row.customer?.name}</Typography.Text></> },
        { title: 'Nguồn gửi', dataIndex: 'sender' },
        { title: 'Mức ưu tiên', dataIndex: 'priority', render: value => <Tag color={value === 'urgent' ? 'red' : value === 'important' ? 'orange' : 'default'}>{priorityLabels[value] ?? value}</Tag> },
        { title: 'Thời gian gửi', dataIndex: 'sent_at', render: value => value ? new Date(value).toLocaleString('vi-VN') : 'Chưa gửi' },
        { title: 'Trạng thái', key: 'read', render: (_, row) => row.status === 'failed' ? <Tag color="red">Gửi thất bại</Tag> : <Tag color={row.read_at ? 'green' : 'blue'}>{row.read_at ? 'Đã đọc' : 'Chưa đọc'}</Tag> },
        { title: 'Thao tác', key: 'actions', render: (_, row) => <Button type="text" aria-label="Xem thông báo" icon={<EyeOutlined />} onClick={() => setSelected(row)} /> },
      ]} /></>}
    </Card><Modal title="Chi tiết thông báo" open={!!selected} onCancel={() => setSelected(undefined)} footer={<Button onClick={() => setSelected(undefined)}>Đóng</Button>}>
      {selected && <><Typography.Title level={4}>{selected.title}</Typography.Title><p style={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>{selected.body}</p><p>Người nhận: {selected.customer?.code} — {selected.customer?.name}</p><p>Người gửi: {selected.sender} · {selected.source === 'system' ? 'Tự động' : 'Nhân viên'}</p><p>Gửi: {selected.sent_at ? new Date(selected.sent_at).toLocaleString('vi-VN') : 'Chưa gửi'}</p><p>Đọc: {selected.read_at ? new Date(selected.read_at).toLocaleString('vi-VN') : 'Chưa đọc'}</p><p>Ưu tiên: {priorityLabels[selected.priority]} · Kết quả: {selected.status}</p>{selected.context_kind && <p>Đối tượng: {selected.context_kind} #{selected.context_id}</p>}<Typography.Text type="secondary">Nội dung đã gửi được giữ nguyên trong lịch sử.</Typography.Text></>}
    </Modal></section>;
}
