import { useEffect, useState } from 'react';
import { useGetIdentity } from '@refinedev/core';
import { Alert, Button, Card, Drawer, Form, Input, InputNumber, Modal, Select, Space, Table, Typography } from 'antd';
import { Link } from 'react-router';
import type { User } from '../../../shared/types';
import { hasPermission } from '../../../shared/auth/permissions';
import { consignmentApi, consignmentEvidence } from '../../consignments/api';
import type { ConsignmentItemDetails, Detail, Package, Task } from '../../consignments/api';

const money = (value: number) => `${value.toLocaleString('vi-VN')} ₫`;
const stages: Record<string, string> = { initial: 'Ban đầu', before_service: 'Trước dịch vụ', after_shock: 'Sau chống sốc', after_wood: 'Sau đóng gỗ', final: 'Cuối cùng' };
const taskLabels: Record<string, string> = { waiting: 'Chờ thực hiện', in_progress: 'Đang thực hiện', completed: 'Đã hoàn thành', cancelled: 'Đã hủy', incident: 'Chờ xử lý sự cố' };

export function ConsignmentWarehouseWork({ orderId, packageId, onClose, onChanged }: {
  orderId: string;
  packageId: string;
  onClose: () => void;
  onChanged: () => void;
}) {
  const { data: identity } = useGetIdentity<User>();
  const canOperate = hasPermission(identity, 'cn_packages.update');
  const [detail, setDetail] = useState<Detail & ConsignmentItemDetails>();
  const [error, setError] = useState('');
  const [feedback, setFeedback] = useState('');
  const [busy, setBusy] = useState(false);
  const [operation, setOperation] = useState<{ kind: 'measure' | 'verify'; package: Package }>();
  const [task, setTask] = useState<Task>();
  const [proposalOrder, setProposalOrder] = useState<Detail>();
  const [photo, setPhoto] = useState<string>();
  const [operationForm] = Form.useForm();
  const [taskForm] = Form.useForm();
  const [proposalForm] = Form.useForm<{ rate_card_id: number; reason: string }>();
  const pendingEvidence: string[] = Form.useWatch('evidence', taskForm) || [];

  useEffect(() => () => { if (photo) URL.revokeObjectURL(photo); }, [photo]);
  useEffect(() => {
    let active = true;
    consignmentApi<Detail & ConsignmentItemDetails>(`/orders/${orderId}`)
      .then(result => { if (active) setDetail(result); })
      .catch(reason => { if (active) setError(reason.message); });
    return () => { active = false; };
  }, [orderId]);

  const refreshDetail = async (id: number) => {
    setDetail(await consignmentApi<Detail & ConsignmentItemDetails>(`/orders/${id}`));
    onChanged();
  };
  const run = async (work: () => Promise<void>) => {
    setBusy(true);
    setError('');
    try { await work(); } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Yêu cầu thất bại.');
    } finally { setBusy(false); }
  };
  const openOperation = (kind: 'measure' | 'verify', pack: Package) => {
    operationForm.resetFields();
    operationForm.setFieldsValue(kind === 'measure' ? { stage: 'initial', idempotency_key: crypto.randomUUID() } : { items: detail?.order.items.filter(item => item.quantity > 0).map(item => ({ order_item_id: item.id, quantity: pack.package_items.find(i => i.order_item_id === item.id)?.quantity || 0 })) });
    setOperation({ kind, package: pack });
  };
  const tasks = detail?.services.flatMap(service => service.tasks.filter(row => String(row.cn_package_id) === packageId).map(value => ({ ...value, service_name: service.price_snapshot.name }))) || [];
  return <>
    <Drawer title={`Nghiệp vụ kho · Kiện #${packageId}`} open onClose={onClose} width="min(1020px, 96vw)">
      <Space orientation="vertical" size={16} style={{ width: '100%' }}>
        {error && <Alert type="error" showIcon title={error} />}
        {feedback && <Alert type="success" showIcon title={feedback} />}
        {!detail && !error && <Typography.Text>Đang tải kiện hàng…</Typography.Text>}
        {detail && <>
          <Link to={`/orders/show/${detail.order.id}`}>Đơn {detail.order.order_code}</Link>
          <Typography.Text>{detail.order.customer.code} · {detail.order.customer.name}</Typography.Text>
          {detail.order.service_order_kind === 'consignment' && <Card title="Tiến độ xác minh sản phẩm của đơn">
            <Table rowKey="id" pagination={false} dataSource={detail.readiness?.items || []} columns={[
              { title: 'Sản phẩm', dataIndex: 'name' }, { title: 'Khai báo', dataIndex: 'expected' }, { title: 'Đã xác minh', dataIndex: 'verified' },
            ]} />
          </Card>}
        <Card title="Kiện hàng"><Table<Package> rowKey="id" pagination={false} dataSource={detail.order.cn_packages.filter(row => String(row.id) === packageId)} columns={[{ title: 'Kiện', dataIndex: 'id' }, { title: 'Vận đơn', dataIndex: 'tracking_number' }, { title: 'Thao tác', render: (_, pack) => <Space wrap><Button disabled={!canOperate || detail.order.service_order_kind !== 'consignment'} onClick={() => openOperation('verify', pack)}>Xác minh số lượng</Button><Button disabled={!canOperate} onClick={() => openOperation('measure', pack)}>Ghi nhận cân đo</Button></Space> }]} /></Card>
        <Card title="Dịch vụ đã được khách chấp thuận" extra={canOperate && !detail.finance_hold && !!detail.service_proposal_options?.length && <Button
          onClick={() => { proposalForm.resetFields(); setProposalOrder(detail); }}>Đề xuất dịch vụ</Button>}>
          <Table rowKey="id" pagination={false} dataSource={tasks} columns={[{ title: 'Dịch vụ', dataIndex: 'service_name' }, { title: 'Kiện', dataIndex: 'cn_package_id' }, { title: 'Trạng thái', render: (_, row) => row.status === 'in_progress' && row.calculation_snapshot?.work_confirmed_at ? 'Đã thực hiện, chờ cân cuối' : taskLabels[row.status] || row.status }, { title: 'Phí thực tế', render: (_, row) => row.amount_vnd == null ? 'Chưa xác định' : money(row.amount_vnd) }, { title: 'Thao tác', render: (_, row) => <Space wrap>{row.evidence?.map((_, index) => <Button key={index} onClick={() => void run(async () => setPhoto(await consignmentEvidence(row.id, index)))}>Ảnh {index + 1}</Button>)}<Button disabled={detail.finance_hold || !canOperate || ['completed', 'cancelled', 'incident'].includes(row.status) || !!row.calculation_snapshot?.work_confirmed_at} onClick={() => { setTask(row); taskForm.resetFields(); taskForm.setFieldValue('evidence', row.pending_evidence || []); }}>Ghi kết quả & hoàn thành</Button></Space> }]} />
        </Card>
        <Card title="Lịch sử cân đo"><Table rowKey="id" pagination={{ pageSize: 5 }} dataSource={detail.measurements.filter(row => String(row.cn_package_id) === packageId)} columns={[{ title: 'Kiện', dataIndex: 'cn_package_id' }, { title: 'Giai đoạn', render: (_, row) => stages[row.stage] }, { title: 'Kg thực tế', dataIndex: 'weight_kg' }, { title: 'Thể tích m³', dataIndex: 'volume_m3' }, { title: 'Kg tính cước', dataIndex: 'chargeable_kg' }]} /></Card>
        </>}
      </Space>
    </Drawer>
    <Modal title="Ảnh bằng chứng dịch vụ" open={!!photo} footer={null} onCancel={() => setPhoto(undefined)}>
      {photo && <img src={photo} alt="Bằng chứng dịch vụ" style={{ width: '100%' }} />}
    </Modal>
    <Modal title="Đề xuất dịch vụ cho toàn đơn" open={!!proposalOrder} confirmLoading={busy}
      onCancel={() => !busy && setProposalOrder(undefined)} okText="Gửi đề xuất trong ứng dụng"
      onOk={() => void run(async () => {
        if (!proposalOrder) return;
        const fields = await proposalForm.validateFields();
        const service = proposalOrder.service_proposal_options?.find(row => row.rate_card_id === fields.rate_card_id);
        if (!service) throw new Error('Chọn dịch vụ và bảng giá hiện hành.');
        const result = await consignmentApi<{ created: boolean }>(`/orders/${proposalOrder.order.id}/service-proposal`, {
          ...fields, service_id: service.service_id,
        });
        setProposalOrder(undefined);
        setFeedback(result.created ? 'Đã gửi đề xuất. Công việc chỉ được tạo sau khi khách đăng ký.' : 'Đề xuất theo bảng giá này đã được gửi trước đó.');
      })}>
      <Form form={proposalForm} layout="vertical">
        <Form.Item name="rate_card_id" label="Dịch vụ và phiên bản bảng giá" rules={[{ required: true }]}>
          <Select options={proposalOrder?.service_proposal_options?.map(row => ({ value: row.rate_card_id, label: `${row.name} · phiên bản ${row.version}` }))} />
        </Form.Item>
        <Form.Item name="reason" label="Lý do hiển thị cho khách hàng" rules={[{ required: true, min: 10, max: 500, whitespace: true }]}>
          <Input.TextArea rows={3} maxLength={500} />
        </Form.Item>
      </Form>
    </Modal>
    <Modal title={operation?.kind === 'verify' ? 'Xác minh số lượng thực nhận' : 'Ghi nhận cân đo kiện'} open={!!operation} onCancel={() => setOperation(undefined)} confirmLoading={busy} onOk={() => void run(async () => { const values = await operationForm.validateFields(); const body = operation?.kind === 'verify' ? { ...values, items: values.items.filter((item: { quantity: number }) => item.quantity > 0) } : values; await consignmentApi(`/packages/${operation?.package.id}/${operation?.kind}`, body); setOperation(undefined); if (detail) await refreshDetail(detail.order.id); })}>
      {error && <Alert type="error" showIcon title={error} />}
      <Form form={operationForm} layout="vertical">{operation?.kind === 'verify' ? <><Alert type="info" title="Chỉ ghi số lượng thực nhận đã có căn cứ. Không xác minh kiện còn niêm phong nếu chưa được phép mở hoặc không có bằng chứng phù hợp." /><Form.List name="items">{fields => fields.map(field => <Space key={field.key}><Form.Item name={[field.name, 'order_item_id']} hidden><InputNumber /></Form.Item><Form.Item name={[field.name, 'quantity']} label={detail?.order.items.find(item => item.id === operationForm.getFieldValue(['items', field.name, 'order_item_id']))?.product_name} rules={[{ required: true }]}><InputNumber min={0} precision={0} /></Form.Item></Space>)}</Form.List><Form.Item name="evidence" label="Căn cứ xác minh" rules={[{ required: true, min: 10 }]}><Input.TextArea /></Form.Item></> : <><Form.Item name="idempotency_key" hidden><Input /></Form.Item><Form.Item name="stage" label="Giai đoạn" rules={[{ required: true }]}><Select options={Object.entries(stages).map(([value, label]) => ({ value, label }))} /></Form.Item>{[['weight_kg', 'Cân nặng (kg)'], ['length_cm', 'Dài (cm)'], ['width_cm', 'Rộng (cm)'], ['height_cm', 'Cao (cm)']].map(([name, label]) => <Form.Item key={name} name={name} label={label} rules={[{ required: true }]}><InputNumber stringMode min="0.000001" /></Form.Item>)}<Form.Item name="service_task_id" label="Nhiệm vụ liên quan (khi cân trước dịch vụ)"><Select allowClear options={tasks.filter(t => t.cn_package_id === operation?.package.id).map(t => ({ value: t.id, label: `${t.service_name} #${t.id}` }))} /></Form.Item><Form.Item name="reason" label="Lý do/ghi chú" rules={[{ required: true, min: 5 }]}><Input.TextArea /></Form.Item></>}</Form>
    </Modal>
    <Modal title="Kết quả thực hiện dịch vụ" open={!!task} onCancel={() => setTask(undefined)} confirmLoading={busy} onOk={() => void run(async () => { const values = await taskForm.validateFields(); const result = await consignmentApi<Task>(`/tasks/${task?.id}/complete`, values); setFeedback(result.status === 'in_progress' ? 'Đã ghi nhận công việc và khóa bằng chứng. Cân đo cuối để hệ thống chốt phí.' : 'Đã hoàn thành dịch vụ và chốt phí theo bảng giá đã khóa.'); setTask(undefined); if (detail) await refreshDetail(detail.order.id); })}>
      {error && <Alert type="error" showIcon title={error} />}
      <Form form={taskForm} layout="vertical"><Form.Item label="Số lượng thực tế thực hiện" name="quantity" rules={[{ required: true }]}><InputNumber min={1} precision={0} /></Form.Item><Form.Item label="Giá vốn đã xác nhận (VNĐ, để trống nếu chưa xác nhận)" name="confirmed_cost_vnd"><InputNumber min={0} precision={0} /></Form.Item><Form.Item label="Kết quả và ghi chú" name="note" rules={[{ required: true }]}><Input.TextArea /></Form.Item><Form.Item label="Ảnh bằng chứng trước/sau"><input type="file" accept="image/jpeg,image/png,image/webp" multiple onChange={event => { const files = event.target.files; if (!files) return; const body = new FormData(); Array.from(files).forEach(file => body.append('images[]', file)); event.currentTarget.value = ''; void run(async () => { const result = await consignmentApi<{ paths: string[] }>(`/tasks/${task?.id}/evidence`, body); taskForm.setFieldValue('evidence', [...new Set([...(taskForm.getFieldValue('evidence') || []), ...result.paths])]); setFeedback(`Đã tải ${result.paths.length} ảnh bằng chứng.`); if (detail) await refreshDetail(detail.order.id); }); }} /></Form.Item><Typography.Paragraph>Đã chọn {pendingEvidence.length}/20 ảnh.</Typography.Paragraph>{pendingEvidence.map((path, index) => <Button key={path} disabled={busy} onClick={() => void run(async () => { await consignmentApi(`/tasks/${task?.id}/evidence/remove`, { path }); taskForm.setFieldValue('evidence', pendingEvidence.filter(item => item !== path)); if (detail) await refreshDetail(detail.order.id); })}>Bỏ ảnh {index + 1}</Button>)}<Form.Item name="evidence" hidden rules={[{ required: true }]}><Input /></Form.Item><Typography.Paragraph type="secondary">Phí được máy chủ tính theo bảng giá đã khóa. Nếu giá dùng cân đo cuối, hệ thống ghi nhận công việc trước, khóa bằng chứng và chốt phí khi lưu số đo cuối. Nhân viên không nhập tiền thu khách.</Typography.Paragraph></Form>
    </Modal>
  </>;
}
