import { useEffect, useState } from 'react';
import { App, Alert, Button, Collapse, Form, Input, InputNumber, Modal, Tag } from 'antd';
import { AppstoreOutlined, CheckCircleOutlined, InboxOutlined, SafetyOutlined, ProfileOutlined } from '@ant-design/icons';
import { useGetIdentity } from '@refinedev/core';
import { Link } from 'react-router';
import dayjs from 'dayjs';
import type { User } from '../../../shared/types';
import { hasPermission } from '../../../shared/auth/permissions';
import { consignmentApi, consignmentEvidence, consignmentProductImage } from '../../consignments/api';
import type { ConsignmentItemDetails, Detail, Measurements } from '../../consignments/api';
import { ConsignmentThumbnail } from '../../consignments/ConsignmentThumbnail';
import { packageStatus } from './consignmentPackageStatus';
import './consignment-package.css';

const dimensions = [
  ['weight_kg', 'Khối lượng (kg)'], ['length_cm', 'Dài (cm)'], ['width_cm', 'Rộng (cm)'], ['height_cm', 'Cao (cm)'],
] as const;
const measurementFacts = [...dimensions, ['volume_m3', 'Thể tích (m³)'], ['volumetric_kg', 'Quy đổi (kg)'], ['chargeable_kg', 'Tính cước (kg)']] as const;
const taskStatus: Record<string, string> = { waiting: 'Chờ thực hiện', in_progress: 'Đang thực hiện', completed: 'Hoàn thành', cancelled: 'Đã hủy', incident: 'Có sự cố' };
const serviceOrder: Record<string, number> = { SHOCK_PROTECTION: 0, WOOD_PACKING: 1 };
const date = (value?: string) => value ? dayjs(value).format('DD/MM/YYYY HH:mm') : '—';
const display = (value?: number | string | null) => value == null || Number(value) <= 0 ? '—' : Number(value).toLocaleString('vi-VN', { maximumFractionDigits: 6 });
const Facts = ({ values }: { values: Measurements }) => <div className="consignment-facts">
  {measurementFacts.map(([key, label]) => <div key={key}><small>{label}</small><strong>{display(values[key])}</strong></div>)}
</div>;

export function ConsignmentPackageModal({ orderId, packageId, onClose, onChanged }: {
  orderId: string; packageId: string; onClose: () => void; onChanged: () => void;
}) {
  const { data: actor } = useGetIdentity<User>();
  const { message } = App.useApp();
  const [detail, setDetail] = useState<Detail & ConsignmentItemDetails>();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [photo, setPhoto] = useState<string>();
  const [taskId, setTaskId] = useState<number>();
  const [changedShape, setChangedShape] = useState(false);
  const [verifyForm] = Form.useForm();
  const [serviceForm] = Form.useForm();
  const [measureForm] = Form.useForm();
  const [measureKey, setMeasureKey] = useState(() => crypto.randomUUID());
  useEffect(() => () => { if (photo) URL.revokeObjectURL(photo); }, [photo]);
  useEffect(() => {
    let active = true;
    consignmentApi<Detail & ConsignmentItemDetails>(`/orders/${orderId}`)
      .then(value => { if (active) setDetail(value); }).catch(reason => { if (active) setError(reason.message); });
    return () => { active = false; };
  }, [orderId]);
  const assembly = detail?.readiness?.assembly;
  const parcel = assembly?.packages.find(row => String(row.id) === packageId);
  const tasks = detail?.services.flatMap(service => service.tasks.filter(task => String(task.cn_package_id) === packageId)
    .map(task => ({ ...task, code: service.price_snapshot.code, name: service.price_snapshot.name, basis: service.price_snapshot.rules?.measurement_basis })))
    .sort((left, right) => (serviceOrder[left.code] ?? 2) - (serviceOrder[right.code] ?? 2)) ?? [];
  const activeTask = tasks.find(task => task.id === taskId);
  const history = detail?.measurements.filter(row => String(row.cn_package_id) === packageId) ?? [];
  const canOperate = Boolean(detail && !['cancelled', 'completed'].includes(detail.order.status) && hasPermission(actor, 'cn_packages.update'));
  const ids = new Set([...(Object.keys(parcel?.expected ?? {})), ...(Object.keys(parcel?.actual ?? {}))].map(Number));
  const itemRows = detail?.order.items.filter(item => ids.has(item.id) || (!ids.size && !parcel?.tracking_id)) ?? [];
  const refresh = async () => {
    setDetail(await consignmentApi<Detail & ConsignmentItemDetails>(`/orders/${orderId}`));
    onChanged();
  };
  const run = async (work: () => Promise<unknown>, changed = true) => {
    if (busy) return;
    setBusy(true);
    setError('');
    try { await work(); if (changed) await refresh(); }
    catch (reason) { setError(reason instanceof Error ? reason.message : 'Chưa thể xử lý kiện.'); }
    finally { setBusy(false); }
  };
  const saveMeasurements = async (values: Measurements & { reason: string }, stage: 'final' | 'before_service') => run(async () => {
    await consignmentApi(`/packages/${packageId}/measure`, {
      ...values, stage, idempotency_key: measureKey, ...(stage === 'before_service' ? { service_task_id: taskId } : {}),
    });
    measureForm.resetFields();
    setMeasureKey(crypto.randomUUID());
  });
  const beforeService = activeTask?.basis === 'before_service' && !history.some(row => row.stage === 'before_service' && row.service_task_id === taskId);
  const validIntake = parcel && dimensions.every(([key]) => Number(parcel.intake[key]) > 0);
  const measureFields = (stage: 'final' | 'before_service') => <Form form={measureForm} layout="vertical" onFinish={values => void saveMeasurements(values, stage)}>
    <div className="consignment-facts">{dimensions.map(([key, label]) => <Form.Item key={key} name={key} label={label} rules={[{ required: true }]}>
      <InputNumber stringMode min="0.000001" style={{ width: '100%' }} disabled={busy} />
    </Form.Item>)}</div>
    <Form.Item name="reason" label="Ghi chú cân đo" rules={[{ required: true, min: 5 }]}><Input /></Form.Item>
    <Button htmlType="submit" loading={busy}>Ghi thông số {stage === 'final' ? 'cuối' : 'trước dịch vụ'}</Button>
  </Form>;
  return <Modal open centered width={1080} className="consignment-package-modal" title={
    <div className="consignment-package-heading"><InboxOutlined /><div>
      <strong>Xử lý kiện hàng #{packageId}</strong><small>Kho hàng Trung Quốc · Ký gửi</small>
    </div></div>
  } onCancel={() => { if (!busy) onClose(); }} footer={
    <div className="consignment-package-footer">
      <div><small>Trạng thái kiện</small><strong>{parcel ? packageStatus[parcel.status] : '—'}</strong>
        {parcel?.status === 'done' && !assembly?.processed && <small>Đã xử lý · Chờ tập kết</small>}
      </div>
      <div><Button disabled={busy} onClick={onClose}>Đóng</Button>
        <Button type="primary" loading={busy} disabled={!canOperate || parcel?.status !== 'finish' || (changedShape && !parcel.final)}
          onClick={() => void run(async () => {
            await consignmentApi(`/packages/${packageId}/measure`, { operation: 'finish' });
            message.success('Đã hoàn tất xử lý kiện.');
          })}>Hoàn tất xử lý kiện</Button></div>
    </div>
  }>
    {error && <Alert type="error" showIcon title={error} />}
    {!parcel || !detail ? !error && <p>{detail ? 'Kiện chưa được ghi nhận thực nhận.' : 'Đang tải dữ liệu kiện…'}</p> : <>
      <div className="consignment-facts consignment-main-facts">
        <div><small>Mã vận đơn</small><strong>{parcel.code}</strong></div>
        <div><small>Mã đơn hàng</small><Link to={`/orders/show/${orderId}`} onClick={onClose}>{detail.order.order_code}</Link></div>
        <div><small>Kho hàng</small><strong>{detail.shipping?.cn || '—'}</strong></div>
        <div><small>Tập kết đơn</small><strong>{assembly?.tracking_complete}/{assembly?.tracking_total} vận đơn</strong></div>
      </div>
      <section className="consignment-panel consignment-intake">
        <h3><InboxOutlined /> Thông số khi nhập kho {validIntake && <Tag color="green">Đã ghi nhận</Tag>}</h3>
        <Facts values={parcel.intake} />
        <p>Dữ liệu từ lần nhập kho</p>
        {!validIntake &&
          <Alert type="warning" title="Thiếu cân nặng hoặc kích thước hợp lệ. Bổ sung trong thao tác Sửa kiện tại kho theo quyền được cấp." />}
      </section>
      <section className="consignment-panel">
        <h3><SafetyOutlined /> Xác minh hàng hóa {parcel.verification && <Tag color="green">Đã xác minh</Tag>}</h3>
        <Form form={verifyForm} onFinish={values => void run(() => consignmentApi(`/packages/${packageId}/verify`, {
          evidence: values.evidence,
          items: itemRows.map(item => ({ order_item_id: item.id, quantity: Number(values.counts?.[item.id] ?? 0) })).filter(item => item.quantity > 0),
        }))}>
          {itemRows.map(item => {
            const metadata = detail.declared_items?.find(row => row.order_item_id === item.id);
            return <div className="consignment-package-item" key={item.id}>
              {metadata?.has_image && <Button type="text" onClick={() => void run(async () => setPhoto(await consignmentProductImage(detail.order.id, item.id)), false)}>
                <ConsignmentThumbnail className="tracking-product-cell__image" orderId={detail.order.id} itemId={item.id} />
              </Button>}
              <div><strong>{item.product_name}</strong><small>{[metadata?.sku, item.color, item.size, metadata?.category].filter(Boolean).join(' · ')}</small></div>
              <div><small>Dự kiến</small><strong>{parcel.expected[item.id] ?? '—'}</strong></div>
              <div><small>Thực nhận</small>{canOperate && !parcel.verification ?
                <Form.Item name={['counts', item.id]} initialValue={parcel.actual[item.id]} noStyle>
                  <InputNumber aria-label={`Số lượng thực nhận ${item.product_name}`} min={0} precision={0} />
                </Form.Item> : <strong>{parcel.verified[item.id] ?? parcel.actual[item.id] ?? '—'}</strong>}</div>
            </div>;
          })}
          {canOperate && !parcel.verification && parcel.status !== 'incident' && <>
            <Form.Item name="evidence" rules={[{ required: true, min: 10 }]}><Input.TextArea aria-label="Căn cứ xác minh" placeholder="Căn cứ đối chiếu và ghi chú sai lệch" /></Form.Item>
            <Button htmlType="submit" loading={busy}>Ghi nhận xác minh</Button>
          </>}
          {parcel.status === 'incident' && <Link to="/support-center">Mở Support Center để đối chiếu sai lệch và bằng chứng</Link>}
        </Form>
      </section>
      <section className="consignment-panel">
        <h3><AppstoreOutlined /> Dịch vụ gia tăng</h3>
        {!tasks.length && <p>{parcel.verification ? 'Kiện hàng không đăng ký dịch vụ gia tăng. Sử dụng thông số đã ghi nhận khi nhập kho.' : 'Dịch vụ theo phạm vi thực nhận sẽ được xác định sau khi xác minh.'}</p>}
        {tasks.map(task => <div className="consignment-task" key={task.id}>
          <div>{task.code === 'WOOD_PACKING' ? <InboxOutlined /> : task.code === 'SHOCK_PROTECTION' ? <SafetyOutlined /> : <ProfileOutlined />} <strong>{task.name}</strong> <Tag>{task.calculation_snapshot?.work_confirmed_at && task.status === 'in_progress' ? 'Đã thực hiện, chờ cân cuối' : taskStatus[task.status] || task.status}</Tag>
            {canOperate && parcel.verification && parcel.status !== 'incident' && !detail.finance_hold && ['waiting', 'in_progress'].includes(task.status)
              && !task.calculation_snapshot?.work_confirmed_at && <Button type="link" disabled={task.code === 'WOOD_PACKING' && parcel.wood_waits_for_shock} onClick={() => {
                serviceForm.resetFields(); measureForm.resetFields(); setMeasureKey(crypto.randomUUID()); setTaskId(task.id);
              }}>Ghi kết quả</Button>}
          </div>
          {task.code === 'WOOD_PACKING' && parcel.wood_waits_for_shock && task.status === 'waiting' && <p>Ghi nhận kết quả bọc chống sốc trước khi xác nhận đóng gỗ.</p>}
          {(task.note || task.performer) && <p>{[task.note, task.performer, task.completed_at ? date(task.completed_at) : null].filter(Boolean).join(' · ')}</p>}
          {task.evidence?.map((_, index) => <Button type="link" key={index} onClick={() => void run(async () => setPhoto(await consignmentEvidence(task.id, index)), false)}>Ảnh {index + 1}</Button>)}
          {taskId === task.id && (beforeService ? measureFields('before_service') : <Form form={serviceForm} layout="vertical"
            initialValues={{ evidence: task.pending_evidence || [], quantity: task.code === 'INSPECTION' ? undefined : 1 }}
            onFinish={values => void run(async () => {
              await consignmentApi(`/tasks/${task.id}/complete`, values); setTaskId(undefined);
            })}>
            <Form.Item name="quantity" label="Số lượng thực hiện" hidden={task.code !== 'INSPECTION'} rules={[{ required: true }]}><InputNumber min={1} precision={0} /></Form.Item>
            <Form.Item name="note" label="Ghi chú thực hiện" rules={[{ required: true }]}><Input.TextArea /></Form.Item>
            <Form.Item name="confirmed_cost_vnd" label="Giá vốn đã xác nhận (VNĐ)"><InputNumber min={0} precision={0} /></Form.Item>
            <Form.Item label="Ảnh kết quả"><input type="file" multiple accept="image/jpeg,image/png,image/webp" disabled={busy} onChange={event => {
              const body = new FormData();
              for (const file of event.target.files ?? []) body.append('images[]', file);
              event.target.value = '';
              void run(async () => {
                const response = await consignmentApi<{ paths: string[] }>(`/tasks/${task.id}/evidence`, body);
                serviceForm.setFieldValue('evidence', [...new Set([...(serviceForm.getFieldValue('evidence') || []), ...response.paths])]);
              }, false);
            }} /></Form.Item>
            <Form.Item name="evidence" hidden rules={[{ required: true }]}><Input /></Form.Item>
            <Form.Item noStyle shouldUpdate>{() => (serviceForm.getFieldValue('evidence') as string[] | undefined)?.map((path, index) =>
              <Button key={path} type="link" disabled={busy} onClick={() => void run(async () => {
                await consignmentApi(`/tasks/${task.id}/evidence/remove`, { path });
                serviceForm.setFieldValue('evidence', serviceForm.getFieldValue('evidence').filter((value: string) => value !== path));
              }, false)}>Bỏ ảnh {index + 1}</Button>)}</Form.Item>
            <Button onClick={() => setTaskId(undefined)}>Đóng nội dung</Button>{' '}
            <Button type="primary" htmlType="submit" loading={busy}>Xác nhận hoàn thành</Button>
          </Form>)}
        </div>)}
        {detail.finance_hold && tasks.length > 0 && <Alert type="info" title="Xác nhận dịch vụ có tính phí đang bị khóa theo phạm vi đơn." />}
      </section>
      {canOperate && parcel.status === 'finish' && !parcel.final && !parcel.needs_measurement && !changedShape &&
        <Button type="link" onClick={() => setChangedShape(true)}>Ghi cân đo mới nếu quy cách đã thay đổi</Button>}
      {(parcel.needs_measurement || parcel.final || changedShape) && <section className="consignment-panel">
        <h3><CheckCircleOutlined /> Thông số cuối</h3>
        {parcel.final ? <Facts values={parcel.final} /> : canOperate && (parcel.status === 'measure' || (changedShape && parcel.status === 'finish')) && !beforeService
          ? measureFields('final') : <p>{packageStatus[parcel.status]}. Cân cuối mở khi dịch vụ và xác minh đủ điều kiện.</p>}
      </section>}
      <Collapse ghost items={[{ key: 'history', label: 'Lịch sử xử lý kiện hàng', children: <>
        <p>{date(parcel.received_at)} · Tiếp nhận tại kho · {parcel.receiver || '—'}</p>
        {parcel.verification && <p>{date(parcel.verification.verified_at)} · {parcel.verification.evidence}</p>}
        {history.map(row => <p key={row.id}>{date(row.measured_at)} · {row.stage === 'initial' ? 'Cân đo nhập kho' : row.stage === 'final' ? 'Thông số cuối' : 'Cân đo theo công đoạn'} · {display(row.weight_kg)} kg</p>)}
        {parcel.completed_at && <p>{date(parcel.completed_at)} · Hoàn tất xử lý</p>}
      </> }]} />
    </>}
    {photo && <section className="consignment-panel"><Button onClick={() => setPhoto(undefined)}>Đóng ảnh</Button>
      <img className="consignment-package-photo" src={photo} alt="Hàng hóa hoặc bằng chứng xử lý" />
    </section>}
  </Modal>;
}
