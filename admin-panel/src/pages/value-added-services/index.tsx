import { useEffect, useState } from 'react';
import { Alert, Button, Card, Empty, Form, Input, InputNumber, Modal, Select, Space, Table, Tag, Typography } from 'antd';
import { PlusOutlined } from '@ant-design/icons';
import { BACKEND_API_URL, getGraphqlAuthHeaders } from '../../providers/graphqlClient';
import { supportQaHeaders } from '../support-center/qaContextState';
import { useGetIdentity } from '@refinedev/core';
import type { User } from '../../shared/types';
import { hasPermission } from '../../shared/auth/permissions';

type Band = { from: string; to: string | null; unit_price_vnd: string; base_fee_vnd?: string; base_quantity?: string; increment_step?: string };
type Component = { basis_unit: string; method: string; bands: Band[] };
type Rules = { combination: string; rounding_method: string; rounding_step: string; measurement_basis: string; volumetric_divisor: string; minimum_fee_vnd: string; fixed_fee_vnd: string; components: Component[] };
type Service = { id: number; code: string; name: string; description: string | null; is_active: boolean };
type Rate = { id: number; service_id: number; name: string; version: number; status: string; effective_from: string; effective_to: string | null; rules: Rules };
type Workspace = { services: Service[]; cards: Rate[] };
type Draft = { id?: number; service_id: number; name: string; effective_from: string; effective_to?: string | null; rules: Rules };
const basis = [{ value: 'item', label: 'Số sản phẩm' }, { value: 'actual_kg', label: 'Kg thực tế' }, { value: 'volumetric_kg', label: 'Kg quy đổi' }, { value: 'chargeable_kg', label: 'Kg tính cước' }, { value: 'm3', label: 'Thể tích m³' }, { value: 'package', label: 'Số kiện' }];

async function api<T>(path = '', data?: unknown): Promise<T> {
  const response = await fetch(`${BACKEND_API_URL}/api/value-added-rates${path}`, { method: data === undefined ? 'GET' : 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...getGraphqlAuthHeaders(), ...supportQaHeaders() },
    ...(data === undefined ? {} : { body: JSON.stringify(data) }) });
  const result = await response.json();
  if (!response.ok) throw new Error(result.message || 'Chưa thể xử lý bảng giá dịch vụ.');
  return result;
}

export function ValueAddedServicesPage() {
  const { data: identity } = useGetIdentity<User>();
  const canEdit = hasPermission(identity, 'purchase_fees.update');
  const canPublish = hasPermission(identity, 'purchase_fees.publish');
  const [history, setHistory] = useState(false);
  const [workspace, setWorkspace] = useState<Workspace>();
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [edit, setEdit] = useState(false);
  const [quote, setQuote] = useState<Rate>();
  const [amount, setAmount] = useState<number>();
  const [form] = Form.useForm<Draft>();
  const [quoteForm] = Form.useForm();
  const refresh = async () => { setWorkspace(await api<Workspace>(history ? '?history=1' : '')); };
  useEffect(() => { let active = true; setWorkspace(undefined); setError(''); api<Workspace>(history ? '?history=1' : '').then(result => { if (active) setWorkspace(result); }).catch(reason => { if (active) setError(reason.message); }); return () => { active = false; }; }, [history]);
  const run = async (work: () => Promise<void>) => { setBusy(true); setError(''); try { await work(); } catch (reason) { setError(reason instanceof Error ? reason.message : 'Yêu cầu thất bại.'); } finally { setBusy(false); } };
  const draft = (card?: Rate) => {
    form.resetFields();
    form.setFieldsValue(card ? { ...card, id: card.status === 'draft' ? card.id : undefined, name: card.status === 'draft' ? card.name : `${card.name} — phiên bản mới`,
      effective_from: card.effective_from.slice(0, 16), effective_to: card.effective_to?.slice(0, 16), rules: structuredClone(card.rules) }
      : { service_id: workspace?.services[0]?.id, name: '', effective_from: new Date().toISOString().slice(0, 16), rules: { combination: 'max', rounding_method: 'HALF_UP', rounding_step: '1', measurement_basis: 'initial', volumetric_divisor: '6000', minimum_fee_vnd: '0', fixed_fee_vnd: '0', components: [] } });
    setEdit(true);
  };
  return <Space orientation="vertical" size={20} style={{ width: '100%' }}>
    <div><Typography.Title level={3}>Dịch vụ gia tăng</Typography.Title><Typography.Paragraph type="secondary">Đóng gỗ và bọc chống sốc. Giá được khóa theo phiên bản khách chấp thuận, tính theo số lượng và cân đo thực tế.</Typography.Paragraph></div>
    {error && <Alert type="error" showIcon title={error} />}
    <Card title={history ? "Dịch vụ đã ngừng cung cấp" : "Danh mục dịch vụ"} loading={!workspace && !error}
      extra={<Button disabled={busy} onClick={() => setHistory(value => !value)}>{history ? "Về danh mục hiện hành" : "Xem dịch vụ đã ngừng"}</Button>}>
      {workspace && <Table rowKey="id" pagination={false} dataSource={workspace.services} columns={[
        { title: 'Dịch vụ', dataIndex: 'name' }, { title: 'Mô tả', dataIndex: 'description' },
        { title: 'Trạng thái', render: (_, service: Service) => <Tag color={service.is_active ? 'green' : 'default'}>{service.is_active ? 'Đang cung cấp' : 'Tạm ngừng'}</Tag> },
        ...(!history ? [{ title: 'Thao tác', render: (_: unknown, service: Service) => <Button disabled={busy || !canEdit} onClick={() => void run(async () => { await api(`/services/${service.id}`, { name: service.name, description: service.description, is_active: !service.is_active }); await refresh(); })}>{service.is_active ? 'Tạm ngừng dịch vụ' : 'Mở dịch vụ'}</Button> }] : []),
      ]} />}
    </Card>
    <Card title="Phiên bản bảng giá" extra={!history && <Button type="primary" icon={<PlusOutlined />} disabled={!workspace || busy || !canEdit} onClick={() => draft()}>Tạo bảng giá</Button>}>
      {workspace?.cards.length ? <Table<Rate> rowKey="id" scroll={{ x: 900 }} dataSource={workspace.cards} columns={[
        { title: 'Tên bảng giá', dataIndex: 'name' }, { title: 'Phiên bản', dataIndex: 'version', width: 90 },
        { title: 'Trạng thái', render: (_, card) => <Tag color={card.status === 'published' ? 'green' : 'default'}>{({ draft: 'Bản nháp', published: 'Đã công bố', retired: 'Đã ngừng' } as Record<string, string>)[card.status]}</Tag> },
        { title: 'Hiệu lực từ', render: (_, card) => new Date(card.effective_from).toLocaleString('vi-VN') },
        { title: 'Thao tác', render: (_, card) => <Space wrap>{!history && <Button disabled={!canEdit || busy} onClick={() => draft(card)}>{card.status === 'draft' ? 'Chỉnh sửa' : 'Tạo phiên bản mới'}</Button>}<Button onClick={() => { setQuote(card); setAmount(undefined); quoteForm.resetFields(); }}>Mô phỏng</Button>{!history && card.status !== 'retired' && <Button disabled={busy || !canPublish} onClick={() => Modal.confirm({ title: card.status === 'draft' ? 'Công bố bảng giá này?' : 'Ngừng bảng giá này?', content: 'Yêu cầu đã chấp thuận trước đó tiếp tục sử dụng phiên bản giá đã khóa.', onOk: () => run(async () => { await api(`/${card.id}/transition`, { action: card.status === 'draft' ? 'publish' : 'retire' }); await refresh(); }) })}>{card.status === 'draft' ? 'Công bố' : 'Ngừng áp dụng'}</Button>}</Space> },
      ]} /> : <Empty description="Chưa có phiên bản bảng giá" />}
    </Card>
    <Modal title="Cấu hình bảng giá dịch vụ" okButtonProps={{ disabled: !canEdit }} open={edit} width={920} destroyOnHidden onCancel={() => setEdit(false)} confirmLoading={busy} onOk={() => void run(async () => { const values = await form.validateFields(); await api('/save', { ...values, effective_from: new Date(values.effective_from).toISOString(), effective_to: values.effective_to ? new Date(values.effective_to).toISOString() : null }); setEdit(false); await refresh(); })} styles={{ body: { maxHeight: '70vh', overflowY: 'auto', padding: 4 } }}>
      <Form form={form} layout="vertical" disabled={!canEdit || busy}><Form.Item name="id" hidden><Input /></Form.Item><Form.Item label="Dịch vụ" name="service_id" rules={[{ required: true }]}><Select options={workspace?.services.map(service => ({ value: service.id, label: service.name }))} /></Form.Item><Form.Item label="Tên bảng giá" name="name" rules={[{ required: true }]}><Input /></Form.Item>
        <Space wrap><Form.Item name="effective_from" label="Hiệu lực từ" rules={[{ required: true }]}><Input type="datetime-local" /></Form.Item><Form.Item name="effective_to" label="Hiệu lực đến"><Input type="datetime-local" /></Form.Item></Space>
        <Space wrap><Form.Item name={['rules', 'combination']} label="Kết hợp các cách tính"><Select style={{ width: 230 }} options={[{ value: 'max', label: 'Lấy mức cao hơn' }, { value: 'sum', label: 'Cộng các thành phần' }]} /></Form.Item><Form.Item name={['rules', 'measurement_basis']} label="Thông số áp dụng"><Select style={{ width: 230 }} options={[{ value: 'initial', label: 'Cân đo ban đầu' }, { value: 'before_service', label: 'Trước dịch vụ cụ thể' }, { value: 'before_each_service', label: 'Chống sốc: ban đầu · Đóng gỗ: sau chống sốc hoặc ban đầu' }, { value: 'final', label: 'Cân đo cuối cùng' }]} /></Form.Item></Space>
        <Space wrap>{[['fixed_fee_vnd', 'Phí cố định (VNĐ)'], ['minimum_fee_vnd', 'Phí tối thiểu (VNĐ)'], ['volumetric_divisor', 'Hệ số quy đổi cm³/kg'], ['rounding_step', 'Bước làm tròn (VNĐ)']].map(([key, label]) => <Form.Item key={key} name={['rules', key]} label={label} rules={[{ required: true }]}><InputNumber stringMode min={key === 'volumetric_divisor' || key === 'rounding_step' ? '1' : '0'} /></Form.Item>)}</Space>
        <Form.Item name={['rules', 'rounding_method']} label="Phương pháp làm tròn"><Select options={[{ value: 'HALF_UP', label: 'Làm tròn gần nhất, 0,5 lên' }, { value: 'CEILING', label: 'Làm tròn lên' }]} /></Form.Item>
        <Form.List name={['rules', 'components']}>{(components, { add, remove }) => <>{components.map(field => <Card key={field.key} size="small" title={`Cách tính ${field.name + 1}`} extra={<Button danger onClick={() => remove(field.name)}>Xóa cách tính</Button>} style={{ marginBottom: 16 }}>
          <Space wrap><Form.Item name={[field.name, 'basis_unit']} label="Cơ sở tính" rules={[{ required: true }]}><Select style={{ width: 210 }} options={basis} /></Form.Item><Form.Item name={[field.name, 'method']} label="Áp dụng bậc giá" rules={[{ required: true }]}><Select style={{ width: 210 }} options={[{ value: 'flat_tier', label: 'Bậc đạt được' }, { value: 'progressive', label: 'Lũy tiến' }, { value: 'base_increment', label: 'Phí cơ sở + bước tăng thêm (làm tròn lên)' }]} /></Form.Item></Space>
          <Typography.Paragraph type="secondary">Các khoảng liên tiếp từ 0. Ngưỡng kết thúc thuộc bậc hiện tại; để trống ngưỡng cuối để không giới hạn. Phí cơ sở dùng một cơ sở kg hoặc m³, không cộng hai cách tính. Bước tăng thêm luôn làm tròn lên.</Typography.Paragraph>
          <Form.List name={[field.name, 'bands']}>{(bands, operations) => <>{bands.map(band => <Space key={band.key} align="baseline" wrap><Form.Item name={[band.name, 'from']} label="Trên" rules={[{ required: true }]}><InputNumber stringMode min="0" /></Form.Item><Form.Item name={[band.name, 'to']} label="Đến"><InputNumber stringMode min="0" /></Form.Item><Form.Item name={[band.name, 'unit_price_vnd']} label="Đơn giá VNĐ/đơn vị" rules={[{ required: true }]}><InputNumber stringMode min="0" /></Form.Item><Form.Item noStyle shouldUpdate>{() => form.getFieldValue(['rules', 'components', field.name, 'method']) === 'base_increment' && <>
            <Form.Item name={[band.name, 'base_fee_vnd']} label="Phí cơ sở VNĐ" rules={[{ required: true }]}><InputNumber stringMode min="0" /></Form.Item>
            <Form.Item name={[band.name, 'base_quantity']} label="Lượng bao gồm trong phí cơ sở" rules={[{ required: true }]}><InputNumber stringMode min="0" /></Form.Item>
            <Form.Item name={[band.name, 'increment_step']} label="Bước lượng tăng thêm" rules={[{ required: true }]}><InputNumber stringMode min="0.000000001" /></Form.Item>
          </>}</Form.Item><Button danger onClick={() => operations.remove(band.name)}>Xóa bậc</Button></Space>)}<Button onClick={() => operations.add({ from: '', to: null, unit_price_vnd: '' })}>Thêm bậc giá</Button></>}</Form.List>
        </Card>)}<Button onClick={() => add({ basis_unit: 'actual_kg', method: 'flat_tier', bands: [{ from: '0', to: null, unit_price_vnd: '' }] })}>Thêm cách tính</Button></>}</Form.List>
      </Form>
    </Modal>
    <Modal title={`Mô phỏng · ${quote?.name || ''}`} open={!!quote} onCancel={() => setQuote(undefined)} confirmLoading={busy} onOk={() => void run(async () => { const values = await quoteForm.validateFields(); const result = await api<{ amount_vnd: number }>('/preview', { card_id: quote?.id, quantities: values }); setAmount(result.amount_vnd); })}>
      <Typography.Paragraph>Phí dự kiến theo phiên bản đang xem; không phát sinh khoản phải thu.</Typography.Paragraph><Form form={quoteForm} layout="vertical">{quote?.rules.components.map(component => <Form.Item key={component.basis_unit} name={component.basis_unit} label={basis.find(entry => entry.value === component.basis_unit)?.label} rules={[{ required: true }]}><InputNumber stringMode min="0" /></Form.Item>)}</Form>{amount !== undefined && <Alert type="success" title={`Phí dự kiến: ${amount.toLocaleString('vi-VN')} ₫`} />}
    </Modal>
  </Space>;
}
