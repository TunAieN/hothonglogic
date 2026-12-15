import { useEffect, useState } from 'react';
import { useGetIdentity } from '@refinedev/core';
import { Alert, Button, Form, Input, List, Modal, Select, Tag } from 'antd';
import { api, errorMessage } from './api';
import type { Catalog } from './api';
import { hasPermission } from '../../shared/auth/permissions';
import type { User } from '../../shared/types';

export function NotificationCatalogView() {
  const { data: user } = useGetIdentity<User>();
  const [catalog, setCatalog] = useState<Catalog>();
  const [error, setError] = useState('');
  const [editing, setEditing] = useState(false);
  const [id, setId] = useState<number>();
  const [busy, setBusy] = useState(false);
  const [form] = Form.useForm<{ type: string; title: string; body: string }>();
  const canManage = hasPermission(user, 'customer_notifications.templates_manage');
  useEffect(() => { let active = true; api.catalog().then(data => { if (active) setCatalog(data); }).catch(reason => { if (active) setError(errorMessage(reason)); }); return () => { active = false; }; }, []);
  return <>{error && <Alert type="error" title={error} />}{canManage && <Button type="primary" onClick={() => { setId(undefined); form.resetFields(); setEditing(true); }}>Tạo mẫu thông báo</Button>}<List loading={!catalog && !error} dataSource={catalog?.templates ?? []} renderItem={item => <List.Item actions={canManage ? [<Button key="edit" onClick={() => { setId(item.id.startsWith('custom-') ? Number(item.id.slice(7)) : undefined); form.setFieldsValue(item); setEditing(true); }}>{item.id.startsWith('custom-') ? 'Chỉnh sửa' : 'Tạo bản tùy chỉnh'}</Button>] : []}><List.Item.Meta title={<>{item.title} <Tag>{catalog?.types.find(t => t.key === item.type)?.label}</Tag></>} description={<span style={{ whiteSpace: 'pre-wrap' }}>{item.body.replaceAll('\\n','\n')}</span>} /></List.Item>} /><Modal title={id ? 'Chỉnh sửa mẫu' : 'Tạo mẫu thông báo'} open={editing} onCancel={() => { if (!busy) setEditing(false); }} confirmLoading={busy} okText="Lưu mẫu" onOk={async () => { try { const values = await form.validateFields(); setBusy(true); await api.saveTemplate({ ...values, id }); setCatalog(await api.catalog()); setEditing(false); setError(''); } catch (reason) { if (!(reason as { errorFields?: unknown }).errorFields) setError(errorMessage(reason)); } finally { setBusy(false); } }}><Form form={form} layout="vertical"><Form.Item name="type" label="Loại thông báo" rules={[{ required: true }]}><Select options={catalog?.types.map(t => ({ value: t.key, label: t.label }))} /></Form.Item><Form.Item name="title" label="Tiêu đề" rules={[{ required: true, whitespace: true }]}><Input maxLength={180} showCount /></Form.Item><Form.Item name="body" label="Nội dung" rules={[{ required: true, whitespace: true }]}><Input.TextArea rows={8} maxLength={5000} showCount /></Form.Item></Form></Modal></>;
}
