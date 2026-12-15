import { useEffect, useRef, useState } from 'react';
import { useGetIdentity } from '@refinedev/core';
import { useLocation } from 'react-router';
import { Alert, Avatar, Button, Card, FloatButton, Form, Input, Modal, Select, Space, Tag, Typography, message } from 'antd';
import { SendOutlined } from '@ant-design/icons';
import { hasPermission } from '../../shared/auth/permissions';
import type { User } from '../../shared/types';
import { api, errorMessage, pageContext, priorityLabels } from './api';
import type { Catalog, Context, Draft, Preview, Recipient } from './api';
import './notifications.css';
import { fetchLookup } from '../lookups/lookupApi';
import { messageTextError } from './messageText';

export function NotificationComposer() {
  const { data: user } = useGetIdentity<User>();
  const location = useLocation();
  const [open, setOpen] = useState(false);
  const [bulk, setBulk] = useState(false);
  const [catalog, setCatalog] = useState<Catalog>({ types: [], templates: [] });
  const [context, setContext] = useState<Context>();
  const [recipients, setRecipients] = useState<Recipient[]>([]);
  const [preview, setPreview] = useState<Preview>();
  const [busy, setBusy] = useState(false);
  const [failure, setFailure] = useState('');
  const [dirty, setDirty] = useState(false);
  const [audience, setAudience] = useState<'selected' | 'group' | 'all'>('selected');
  const [audienceStatus, setAudienceStatus] = useState<string>();
  const [vipTier, setVipTier] = useState('');
  const [recoverable, setRecoverable] = useState(false);
  const [attachmentKind, setAttachmentKind] = useState<string>();
  const [attachments, setAttachments] = useState<{value:string;label:string}[]>([]);
  const attachmentSequence = useRef(0);
  const attachmentTimer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
  const [form] = Form.useForm<Draft>();
  const key = useRef('');
  const opening = useRef(false);
  const sending = useRef(false);
  const searchSequence = useRef(0);
  const searchTimer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
  const type = Form.useWatch('type', form);
  const selectedIds = Form.useWatch('customer_ids', form) as number[] | undefined;
  const selectedRecipient = selectedIds?.length === 1 ? recipients.find(c => Number(c.id) === selectedIds[0]) : undefined;
  const [toast, toastContext] = message.useMessage();
  const canSend = hasPermission(user, 'customer_notifications.send');
  const pendingKey = `customer-notification:pending:${user?.id ?? 'anonymous'}`;

  useEffect(() => {
    const begin = async (event: Event) => {
      if (!canSend || opening.current || sending.current) return;
      opening.current = true;
      const detail = (event as CustomEvent<{ bulk?: boolean; context?: { kind: string; id: string } }>).detail;
      const allowBulk = !!detail?.bulk && hasPermission(user, 'customer_notifications.send_bulk');
      // Snapshot the page when opening; navigation cannot replace an open draft.
      const selection = new CustomEvent<{ context?: { kind: string; id: string } }>('customer-notification:context', { detail: {} });
      window.dispatchEvent(selection);
      const hint = detail?.context ?? selection.detail.context ?? pageContext(window.location.pathname, window.location.search);
      setOpen(true); setBulk(allowBulk); setPreview(undefined); setFailure(''); setDirty(false); setContext(undefined); setRecipients([]); setBusy(true); setAudience('selected'); setAudienceStatus(undefined); setVipTier('');
      key.current = crypto.randomUUID(); form.resetFields(); form.setFieldsValue({ customer_ids: [], priority: 'normal' });
      setRecoverable(!!sessionStorage.getItem(pendingKey));
      setAttachmentKind(undefined); setAttachments([]); attachmentSequence.current++;
      try {
        setCatalog(await api.catalog());
        if (hint && !allowBulk) {
          const resolved = await api.context(hint.kind, hint.id); setContext(resolved); setRecipients(resolved.customers);
          if (resolved.customers.length === 1) form.setFieldValue('customer_ids', [Number(resolved.customers[0].id)]);
        }
      } catch (error) { setFailure(errorMessage(error)); }
      finally { setBusy(false); opening.current = false; }
    };
    window.addEventListener('customer-notification:compose', begin);
    return () => { window.removeEventListener('customer-notification:compose', begin); };
  }, [canSend, user, form, location.pathname, location.search, pendingKey]);
  useEffect(() => () => { clearTimeout(searchTimer.current); clearTimeout(attachmentTimer.current); searchSequence.current++; attachmentSequence.current++; }, []);

  const close = () => {
    if (busy) return;
    const finish = () => { setOpen(false); setPreview(undefined); searchSequence.current++; };
    if (dirty) Modal.confirm({ zIndex: 2100, title: 'Hủy nội dung chưa gửi?', content: 'Nội dung đang soạn sẽ không được lưu.', okText: 'Hủy nội dung', cancelText: 'Tiếp tục soạn', onOk: finish });
    else finish();
  };
  const search = (term: string) => {
    clearTimeout(searchTimer.current); const sequence = ++searchSequence.current;
    if (term.trim().length < 2) return;
    searchTimer.current = setTimeout(async () => {
      try { const rows = await api.customers(term); if (sequence === searchSequence.current) setRecipients(current => Array.from(new Map([...current, ...rows].map(c => [c.id, c])).values())); }
      catch (error) { if (sequence === searchSequence.current) setFailure(errorMessage(error)); }
    }, 300);
  };
  const showPreview = async () => {
    try {
      const values = await form.validateFields(); setBusy(true); setFailure('');
      const prepared = await api.preview({ ...values, ...(context ? { context_kind: context.kind, context_id: Number(context.id) } : {}) });
      // Persist the same request key before sending, including across a reload/timeout.
      sessionStorage.setItem(pendingKey, JSON.stringify({ preview: prepared, values, context, key: key.current }));
      setPreview(prepared); setRecoverable(false);
    } catch (error) { if (!(error as { errorFields?: unknown }).errorFields) setFailure(errorMessage(error)); }
    finally { setBusy(false); }
  };
  const send = async () => {
    if (!preview || sending.current) return;
    sending.current = true; setBusy(true); setFailure('');
    try {
      const result: Awaited<ReturnType<typeof api.send>> = [];
      for (let offset = 0; offset < preview.recipients.length; offset += 50) {
        result.push(...await api.send(preview.token, key.current, offset));
      }
      const failed = result.filter(row => row.status !== 'sent');
      window.dispatchEvent(new Event('customer-notification:sent'));
      if (failed.length) setFailure(`${result.length - failed.length}/${result.length} người nhận đã được gửi. Chưa gửi được cho: ${failed.map(r => preview.recipients.find(c => c.id === r.customer_id)?.code ?? r.customer_id).join(', ')}. Thử lại sẽ giữ nguyên mã gửi và bỏ qua bản đã thành công.`);
      else { sessionStorage.removeItem(pendingKey); void toast.success(`Đã gửi thông báo cho ${result.length} khách hàng.`); setDirty(false); setOpen(false); }
    } catch (error) { setFailure(errorMessage(error)); }
    finally { sending.current = false; setBusy(false); }
  };

  if (!canSend) return null;
  return <>{toastContext}<FloatButton className="customer-message-fab" icon={<SendOutlined />} tooltip="Gửi thông báo cho khách hàng" aria-label="Gửi thông báo cho khách hàng" onClick={() => { if (!open) window.dispatchEvent(new CustomEvent('customer-notification:compose')); }} />
    <Modal open={open} zIndex={2000} width={700} centered destroyOnHidden={false} maskClosable={false} keyboard={!busy} onCancel={close} className="customer-message-modal"
      title={<Space><Avatar style={{ background: '#123e66' }} icon={<SendOutlined />} /><div>{preview ? 'Xem trước thông báo' : 'Gửi thông báo'}<Typography.Paragraph type="secondary" style={{ margin: 0, fontSize: 13 }}>Gửi thông tin trực tiếp đến khách hàng</Typography.Paragraph></div></Space>}
      footer={preview ? <Space><Button disabled={busy} onClick={() => setPreview(undefined)}>Quay lại chỉnh sửa</Button><Button type="primary" loading={busy} onClick={() => void send()}>Xác nhận gửi {bulk ? `(${preview.recipients.length} khách hàng)` : ''}</Button></Space> : <Space><Button disabled={busy} onClick={close}>Hủy</Button><Button type="primary" loading={busy} onClick={() => void showPreview()}>Xem trước thông báo</Button></Space>}>
      {failure && <Alert role="alert" type="error" showIcon title={failure} style={{ marginBottom: 16 }} />}
      {recoverable && !preview && <Alert type="warning" showIcon title="Có bản xem trước chưa xác nhận kết quả trong phiên này" description="Nếu lần gửi trước mất kết nối, khôi phục để thử lại với cùng mã gửi. Máy chủ sẽ trả lại kết quả đã lưu." action={<Button onClick={() => {
        try { const saved = JSON.parse(sessionStorage.getItem(pendingKey) || 'null') as { preview: Preview; values: Draft; context?: Context; key: string } | null;
          if (saved?.key && saved.preview?.token) { key.current = saved.key; form.setFieldsValue(saved.values); setContext(saved.context); setRecipients(saved.preview.recipients); setBulk(saved.preview.recipients.length > 1); setPreview(saved.preview); setDirty(true); setRecoverable(false); }
        } catch { setFailure('Không thể khôi phục. Vui lòng kiểm tra lịch sử gửi.'); }
      }}>Khôi phục lần gửi trước</Button>} style={{ marginBottom: 16 }} />}
      {preview ? <div className="customer-message-preview"><Tag color="blue">Customer Web · Thông báo nội bộ</Tag><Tag>{priorityLabels[preview.priority]}</Tag><Typography.Paragraph>Người nhận ({preview.recipients.length}): {preview.recipients.map(c => `${c.code} — ${c.name}`).join('; ')}</Typography.Paragraph><Tag>{catalog.types.find(t => t.key === preview.type)?.label}</Tag><Card><Typography.Title level={4}>{preview.title}</Typography.Title><p style={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>{preview.body}</p><Tag>Nhân viên hỗ trợ</Tag>{preview.context && <p>Đính kèm: {preview.context.code}{preview.action_url ? ' · Có liên kết trên Customer Web' : ' · Tham chiếu nghiệp vụ'}</p>}</Card><Alert type="info" title="Chỉ ghi nhận thông báo; không thay đổi trạng thái nghiệp vụ." /></div> : <Form form={form} layout="vertical" onValuesChange={() => { setDirty(true); key.current = crypto.randomUUID(); }} disabled={busy}>
        {context && <Alert type="info" title={`Ngữ cảnh: ${context.code}`} description={context.customers.length > 1 ? 'Đối tượng có nhiều khách hàng. Hãy chọn chính xác một người nhận.' : 'Người nhận được xác minh từ quan hệ dữ liệu trên máy chủ.'} action={<Button size="small" onClick={() => { setContext(undefined); form.setFieldValue('customer_ids', []); setDirty(true); }}>Bỏ đính kèm</Button>} style={{ marginBottom: 16 }} />}
        {bulk && <Space wrap style={{ marginBottom: 16 }}><Select aria-label="Phạm vi gửi" value={audience} style={{ width: 210 }} onChange={value => { setAudience(value); form.setFieldValue('customer_ids', []); setDirty(true); key.current = crypto.randomUUID(); }} options={[{ value: 'selected', label: 'Chọn khách hàng' }, { value: 'group', label: 'Nhóm khách hàng' }, ...(hasPermission(user, 'customer_notifications.send_all') ? [{ value: 'all', label: 'Toàn bộ khách hàng trong quyền' }] : [])]} />{audience === 'group' && <><Select allowClear placeholder="Trạng thái tài khoản" style={{ width: 190 }} value={audienceStatus} onChange={setAudienceStatus} options={[{ value: 'active', label: 'Đang hoạt động' }, { value: 'inactive', label: 'Ngừng hoạt động' }]} /><Input type="number" min={1} placeholder="ID hạng VIP (nếu lọc)" value={vipTier} onChange={e => setVipTier(e.target.value)} style={{ width: 190 }} /></>}{audience !== 'selected' && <Button onClick={async () => { setBusy(true); try { const rows = await api.audience(audience === 'all' ? { all: true } : { status: audienceStatus, vip_tier_id: Number(vipTier) || undefined }); setRecipients(rows); form.setFieldValue('customer_ids', rows.map(c => Number(c.id))); setDirty(true); key.current = crypto.randomUUID(); setFailure(''); } catch (error) { setFailure(errorMessage(error)); } finally { setBusy(false); } }}>Kiểm tra danh sách người nhận</Button>}</Space>}
        <Form.Item label={bulk ? 'Người nhận · tối đa 500 khách hàng, 50 người mỗi đợt' : 'Người nhận'} name="customer_ids" rules={[{ required: true, type: 'array', min: 1, max: bulk ? 500 : 1, message: 'Vui lòng chọn người nhận chính xác.' }]}>
          <Select mode="multiple" maxCount={bulk ? 500 : 1} showSearch filterOption={false} onSearch={context || audience !== 'selected' ? undefined : search} placeholder="Tìm mã, tên, số điện thoại hoặc email…" options={(context?.customers ?? recipients).map(c => ({ value: Number(c.id), label: `${c.code} — ${c.name}` }))} />
        </Form.Item>
        {selectedRecipient && <Card size="small" style={{ marginBottom: 16 }}><Space><Avatar style={{ background: '#123e66' }}>{selectedRecipient.name.charAt(0)}</Avatar><div><Typography.Text strong>{selectedRecipient.name}</Typography.Text><br /><Typography.Text type="secondary">{selectedRecipient.code}</Typography.Text></div></Space></Card>}
        {!bulk && !context && <Form.Item label="Đính kèm đối tượng nghiệp vụ (tùy chọn)"><Space wrap style={{ width: '100%' }}><Select allowClear placeholder="Loại đối tượng" style={{ width: 200 }} value={attachmentKind} onChange={value => { setAttachmentKind(value); setAttachments([]); attachmentSequence.current++; }} options={[
          ['orders','Đơn hàng','orders.read'],['vouchers','Phiếu thanh toán','payment_vouchers.read'],['cn_tracking','Vận đơn Trung Quốc','orders.read'],['vn_tracking','Vận đơn Việt Nam','shipping_tasks.read'],['cn_packages','Kiện kho Trung Quốc','cn_packages.read'],['vn_packages','Kiện kho Việt Nam','vn_warehouse.read'],['support','Yêu cầu hỗ trợ','support_cases.read'],
        ].filter(([, ,permission]) => hasPermission(user,permission)).map(([value,label]) => ({value,label}))} /><Select<string> showSearch disabled={!attachmentKind} filterOption={false} value={undefined} placeholder="Tìm mã đối tượng đã lưu…" style={{ width: 300, maxWidth: '100%' }} options={attachments} onSearch={term => {
          clearTimeout(attachmentTimer.current); const current = ++attachmentSequence.current;
          if (!attachmentKind || term.trim().length < 2) return;
          attachmentTimer.current = setTimeout(async () => { try { const result = await fetchLookup(term,attachmentKind,1,10); if (current === attachmentSequence.current) setAttachments(result.groups.flatMap(g => g.items.map(item => ({value:item.key.split(':')[1],label:item.code+' — '+item.title})))); } catch (reason) { if (current === attachmentSequence.current) setFailure(errorMessage(reason)); } },300);
        }} onChange={async id => {
          if (!attachmentKind) return; setBusy(true);
          try { const resolved = await api.context(attachmentKind,id); const currentIds = form.getFieldValue('customer_ids') as number[] | undefined;
            if (currentIds?.length && !resolved.customers.some(c => Number(c.id) === currentIds[0])) { setFailure('Đối tượng không thuộc khách hàng đã chọn. Hãy chọn đúng đối tượng.'); return; }
            setContext(resolved); setRecipients(resolved.customers); if (!currentIds?.length && resolved.customers.length === 1) form.setFieldValue('customer_ids',[Number(resolved.customers[0].id)]);
            setDirty(true); key.current = crypto.randomUUID(); setFailure('');
          } catch (reason) { setFailure(errorMessage(reason)); } finally { setBusy(false); }
        }} /></Space></Form.Item>}
        <Form.Item label="Loại thông báo" name="type" rules={[{ required: true, message: 'Chọn loại thông báo.' }]}><Select options={catalog.types.map(t => ({ value: t.key, label: t.label }))} /></Form.Item>
        <Form.Item label="Mẫu nội dung"><Select allowClear placeholder="Tự soạn hoặc chọn mẫu" value={undefined} options={catalog.templates.filter(t => !type || t.type === type).map(t => ({ value: t.id, label: t.title }))} onChange={id => { const t = catalog.templates.find(t => t.id === id); if (t) { form.setFieldsValue({ title: t.title, body: t.body.replaceAll('\\n', '\n'), type: t.type }); setDirty(true); key.current = crypto.randomUUID(); } }} /></Form.Item>
        <Form.Item label="Tiêu đề" name="title" rules={[{ required: true, whitespace: true, message: 'Nhập tiêu đề.' }, { max: 180 }, { validator: (_, value) => { const error = messageTextError(value, 'tiêu đề'); return error ? Promise.reject(new Error(error)) : Promise.resolve(); } }]}><Input maxLength={180} showCount /></Form.Item>
        <Form.Item label="Nội dung" name="body" rules={[{ required: true, whitespace: true, message: 'Nhập nội dung.' }, { max: 5000 }, { validator: (_, value) => { const error = messageTextError(value, 'nội dung'); return error ? Promise.reject(new Error(error)) : Promise.resolve(); } }]}><Input.TextArea rows={7} maxLength={5000} showCount placeholder="Nhập nội dung văn bản. Điền đầy đủ {{chi_tiet}} trước khi xem trước." /></Form.Item>
        <Form.Item label="Mức độ ưu tiên" name="priority"><Select options={Object.entries(priorityLabels).map(([value, label]) => ({ value, label }))} /></Form.Item>
        <Typography.Text type="secondary">Kênh gửi: Thông báo nội bộ Customer Web</Typography.Text>
      </Form>}
    </Modal></>;
}
