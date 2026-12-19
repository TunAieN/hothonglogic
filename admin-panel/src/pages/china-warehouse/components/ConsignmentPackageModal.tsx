import { useEffect, useState } from 'react';
import { App, Alert, Button, Checkbox, Collapse, Form, Input, InputNumber, Modal, Tag } from 'antd';
import { AppstoreOutlined, CheckCircleOutlined, InboxOutlined, SafetyOutlined, ProfileOutlined } from '@ant-design/icons';
import { useGetIdentity } from '@refinedev/core';
import { Link } from 'react-router';
import dayjs from 'dayjs';
import type { User } from '../../../shared/types';
import { hasPermission } from '../../../shared/auth/permissions';
import { consignmentApi, consignmentEvidence, consignmentProductImage } from '../../consignments/api';
import type { ConsignmentItemDetails, Detail, Measurements, Task } from '../../consignments/api';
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
const money = (amount: number | string) => Number(amount).toLocaleString('vi-VN') + ' ₫';
const basisLabels: Record<string, string> = {
  initial: 'Thông số nhập kho ban đầu', after_shock: 'Thông số sau bọc chống sốc',
  before_service: 'Thông số trước gia cố', final: 'Thông số tính cước cuối',
  after_wood: 'Thông số sau đóng gỗ',
};
const historyLabels = { sent: 'Kho gửi yêu cầu', accepted: 'Khách đã đồng ý', rejected: 'Khách yêu cầu hỗ trợ' };

function ServiceEvidence({ taskId, index, open }: { taskId: number; index: number; open: (url: string) => void }) {
  const [url, setUrl] = useState<string>();
  useEffect(() => {
    let active = true;
    let loaded: string | undefined;
    void consignmentEvidence(taskId, index).then(result => {
      if (active) { loaded = result; setUrl(result); }
      else URL.revokeObjectURL(result);
    }).catch(() => undefined);
    return () => {
      active = false;
      if (loaded) URL.revokeObjectURL(loaded);
    };
  }, [taskId, index]);

  return <button type="button" className="consignment-service-thumb" onClick={() => url && open(url)}
    aria-label={'Xem ảnh minh chứng ' + (index + 1)} disabled={!url}>
    {url ? <img src={url} alt="" /> : <span>Ảnh {index + 1}</span>}
  </button>;
}

function ServiceCalculation({ task }: { task: Task }) {
  const result = task.calculation_snapshot;
  const input = result?.measurement_input;
  return <details className="consignment-service-details">
    <summary>Chi tiết cách tính phí</summary>
    {input?.weight_kg != null && <p>{display(input.weight_kg)} kg · {display(input.length_cm)} × {display(input.width_cm)} × {display(input.height_cm)} cm</p>}
    {result?.rules?.combination === 'max' && (result.components?.length ?? 0) > 1
      && <p>Áp dụng mức phí cao hơn giữa khối lượng và thể tích.</p>}
    {result?.components?.map(row => <p key={row.basis_unit}>Theo {row.basis_unit === 'm3' ? 'thể tích' : row.basis_unit === 'actual_kg' ? 'khối lượng' : 'số lượng'}: {money(row.amount_vnd)}</p>)}
  </details>;
}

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
  const [evidencePhoto, setEvidencePhoto] = useState<string>();
  const [taskId, setTaskId] = useState<number>();
  const [afterTask, setAfterTask] = useState<number>();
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
  const pricedTasks = tasks.filter(task => task.status === 'completed' && task.amount_vnd != null);
  const totalFees = pricedTasks.reduce((sum, task) => sum + Number(task.amount_vnd), 0);
  const outstandingFees = tasks.some(task => task.status !== 'cancelled' && task.amount_vnd == null);
  const activeTask = tasks.find(task => task.id === taskId);
  const history = detail?.measurements.filter(row => String(row.cn_package_id) === packageId) ?? [];
  const freight = detail?.freight_preview?.quote?.packages.find(row => String(row.cn_package_id) === packageId);
  const canOperate = Boolean(detail && !['cancelled', 'completed'].includes(detail.order.status) && hasPermission(actor, 'cn_packages.update'));
  const canPilotWork = detail?.pilot_warehouse_work_packages?.includes(Number(packageId)) ?? false;
  const canFinishWork = canOperate && (!detail?.finance_hold || canPilotWork
    || !tasks.some(task => task.status === 'in_progress' && task.calculation_snapshot?.warehouse_only_finance_pending));
  const phaseReason = !canOperate ? 'Cần quyền cập nhật kiện tại kho để hoàn tất.'
    : !canFinishWork ? 'Bạn chưa được phân công ghi nhận công việc tại kho này.'
    : parcel?.status === 'incident' ? 'Cần xử lý sự cố của kiện.'
    : parcel?.status === 'verify' ? 'Cần xác minh hàng hóa thực nhận.'
    : parcel?.status === 'intake_missing' ? 'Cần bổ sung cân nặng và kích thước nhập kho.'
    : parcel?.status === 'measure' ? 'Cần ghi thông số cân đo theo công đoạn.'
    : parcel?.status === 'service' ? 'Cần xác nhận toàn bộ dịch vụ áp dụng cho kiện.'
    : undefined;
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
  const saveMeasurements = async (values: Measurements & { reason: string; observed_at?: string }, stage: 'final' | 'before_service' | 'after_wood') => run(async () => {
    await consignmentApi(`/packages/${packageId}/measure`, {
      ...values, ...(values.observed_at ? { observed_at: new Date(values.observed_at).toISOString() } : {}),
      ...(parcel?.final && stage === 'after_wood' ? { supplemental: true } : {}),
      stage, idempotency_key: measureKey, ...(stage === 'before_service' ? { service_task_id: taskId } : afterTask ? { service_task_id: afterTask } : {}),
    });
    setAfterTask(undefined);
    measureForm.resetFields();
    setMeasureKey(crypto.randomUUID());
  });
  const beforeService = !detail?.finance_hold && activeTask?.basis === 'before_service'
    && !history.some(row => row.stage === 'before_service' && row.service_task_id === taskId);
  const validIntake = parcel && dimensions.every(([key]) => Number(parcel.intake[key]) > 0);
  const measureFields = (stage: 'final' | 'before_service' | 'after_wood') => <Form form={measureForm} layout="vertical" onFinish={values => void saveMeasurements(values, stage)}>
    <div className="consignment-facts">{dimensions.map(([key, label]) => <Form.Item key={key} name={key} label={label} rules={[{ required: true }]}>
      <InputNumber stringMode min="0.000001" style={{ width: '100%' }} disabled={busy} />
    </Form.Item>)}</div>
    <Form.Item name="reason" label="Ghi chú cân đo" rules={[{ required: true, min: 5 }]}><Input /></Form.Item>
    {parcel?.final && stage === 'after_wood' && <>
      <Alert type="warning" title="Bổ sung số đo thực tế đã đo trước đây. Không dùng cân hiện tại hoặc thông số cuối thay cho số đo trước đóng gỗ." />
      <Form.Item name="observed_at" label="Thời điểm thực tế đã đo" rules={[{ required: true }]}><Input type="datetime-local" step={1} /></Form.Item>
      <Form.Item name="measurement_evidence" label="Bằng chứng số đo (mã biên bản, đường dẫn ảnh/hồ sơ và nội dung đối chiếu)" rules={[{ required: true, min: 10 }]}><Input.TextArea /></Form.Item>
      <Form.Item name="confirmed_actual" valuePropName="checked" rules={[{ validator: (_, value) => value ? Promise.resolve() : Promise.reject(new Error('Cần xác nhận số đo có bằng chứng thực tế.')) }]}><Checkbox>Tôi xác nhận số đo và thời điểm trên đúng bằng chứng thực tế.</Checkbox></Form.Item>
    </>}
    <Button htmlType="submit" loading={busy}>Ghi thông số {stage === 'final' ? 'cuối' : stage === 'after_wood' ? 'sau đóng gỗ' : 'trước dịch vụ'}</Button>
  </Form>;
  return <Modal open centered width={1080} className="consignment-package-modal" title={
    <div className="consignment-package-heading"><InboxOutlined /><div>
      <strong>Xử lý kiện hàng #{packageId}</strong><small>Kho hàng Trung Quốc · Ký gửi</small>
    </div></div>
  } onCancel={() => { if (!busy) onClose(); }} footer={
    <div className="consignment-package-footer">
      <div><small>Trạng thái kiện</small><strong>{parcel ? packageStatus[parcel.status] : '—'}</strong>
        {parcel?.status === 'done' && !assembly?.processed && <small>Đã xử lý · Chờ tập kết</small>}
        {phaseReason && parcel?.status !== 'done' && <small>{phaseReason}</small>}
      </div>
      <div><Button disabled={busy} onClick={onClose}>Đóng</Button>
        <Button type="primary" loading={busy} disabled={!canFinishWork || parcel?.status !== 'finish'}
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
              {metadata?.has_image && <Button type="text" className="consignment-package-thumbnail" aria-label={`Xem ảnh sản phẩm ${item.product_name}`}
                onClick={() => void run(async () => setPhoto(await consignmentProductImage(detail.order.id, item.id)), false)}>
                <ConsignmentThumbnail className="consignment-package-thumbnail-image" orderId={detail.order.id} itemId={item.id} />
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
        {detail.readiness.ready_for_dispatch ? <Alert type="success" title="Đủ điều kiện nghiệp vụ để gom lô" />
          : <Alert type="warning" title="Chưa đủ điều kiện gom lô"
              description={<ul>{detail.readiness.reasons.map(reason => <li key={reason}>{reason}</li>)}</ul>} />}
        <div className="consignment-services-heading">
          <h3><AppstoreOutlined /> Dịch vụ gia tăng</h3>
          {pricedTasks.length > 0 && <div className="consignment-fee-total">
            <small>{outstandingFees ? 'Tổng phí đã xác định' : 'Tổng phí dịch vụ'}</small>
            <strong>{money(totalFees)}</strong>
          </div>}
        </div>
        {!tasks.length && <p>{parcel.verification ? 'Kiện hàng không đăng ký dịch vụ gia tăng. Sử dụng thông số đã ghi nhận khi nhập kho.' : 'Dịch vụ theo phạm vi thực nhận sẽ được xác định sau khi xác minh.'}</p>}
        {tasks.map(task => {
            const consent = task.fee_consent;
            const priced = task.status === 'completed' && task.amount_vnd != null;
            const stage = task.calculation_snapshot?.measurement_stage ?? task.calculation_snapshot?.price?.rules?.measurement_basis ?? task.basis;
            const basis = stage === 'before_each_service'
              ? task.code === 'WOOD_PACKING' && tasks.some(row => row.code === 'SHOCK_PROTECTION' && row.status !== 'cancelled')
                ? basisLabels.after_shock : basisLabels.initial
              : (stage && basisLabels[stage]) || 'Theo biểu phí đã chấp thuận';
            return <div className="consignment-task" key={task.id}>
          <div className="consignment-task-heading">{task.code === 'WOOD_PACKING' ? <InboxOutlined /> : task.code === 'SHOCK_PROTECTION' ? <SafetyOutlined /> : <ProfileOutlined />} <strong>{task.name}</strong>
            {' '}<Tag>{task.calculation_snapshot?.warehouse_only_finance_pending && task.status === 'in_progress'
              ? 'Đã thực hiện · Chờ xác nhận chi phí'
              : task.calculation_snapshot?.work_confirmed_at && task.status === 'in_progress' ? 'Đã thực hiện' : taskStatus[task.status] || task.status}</Tag>
            {canOperate && parcel.verification && parcel.status !== 'incident'
              && (!detail.finance_hold || (canPilotWork && ['WOOD_PACKING', 'SHOCK_PROTECTION'].includes(task.code))) && ['waiting', 'in_progress'].includes(task.status)
              && !task.calculation_snapshot?.work_confirmed_at && <Button type="link" disabled={task.code === 'WOOD_PACKING' && parcel.wood_waits_for_shock} onClick={() => {
                serviceForm.resetFields(); measureForm.resetFields(); setMeasureKey(crypto.randomUUID()); setTaskId(task.id);
              }}>Ghi nhận kết quả</Button>}
          </div>
          {task.code === 'WOOD_PACKING' && parcel.wood_waits_for_shock && task.status === 'waiting' && <p>Xác nhận hoàn thành bọc chống sốc trước khi thực hiện đóng gỗ.</p>}
            <div className="consignment-service-meta">
              <strong>{task.amount_vnd != null ? money(task.amount_vnd) : 'Chưa xác định phí'}</strong>
              {(task.performer || task.completed_at || task.calculation_snapshot?.work_confirmed_at) && <small>
                {[task.performer, date(task.calculation_snapshot?.work_confirmed_at || task.completed_at)].filter(Boolean).join(' · ')}
              </small>}
            </div>
            {priced && <small>Cơ sở tính phí: {basis}</small>}
            {task.note && <p>{task.note}</p>}
            {!!task.evidence?.length && <div className="consignment-service-photos">
              {task.evidence.map((path, index) => <ServiceEvidence key={path + ':' + index}
                taskId={task.id} index={index} open={setEvidencePhoto} />)}
            </div>}
            {priced && <ServiceCalculation task={task} />}
            {!priced && task.amount_vnd == null && task.pricing?.status === 'blocked' && !consent
              && <small>Cần đối chiếu biểu phí đã chấp thuận và số đo của kiện.</small>}
          {task.code === 'WOOD_PACKING' && (task.status === 'completed' || task.calculation_snapshot?.work_confirmed_at)
            && !history.some(row => row.service_task_id === task.id && row.stage === 'after_wood') && canFinishWork && <Button onClick={() => {
              measureForm.resetFields(); setMeasureKey(crypto.randomUUID()); setAfterTask(task.id);
            }}>Ghi thông số sau đóng gỗ</Button>}
          {afterTask === task.id && measureFields('after_wood')}
            {!priced && consent && consent.status !== 'accepted' && <div className="consignment-fee-consent">
              <Tag color="orange">{{ draft: 'Có thể gửi xác nhận', pending: 'Chờ khách hàng xác nhận', rejected: 'Cần xử lý' }[consent.status]}</Tag>
              <p>{consent.reason}</p>
              <p>Phí đề xuất <strong>{money(consent.amount_vnd)}</strong> · Tổng dự kiến <strong>{money(consent.total_vnd)}</strong></p>
              {consent.response_reason && <p>Lý do cần hỗ trợ: {consent.response_reason}</p>}
              {consent.support_case_id && <Link to={'/customer-support?case=' + consent.support_case_id}>
                Tiếp nhận hồ sơ {consent.support_case_code}
              </Link>}
              {canOperate && consent.status === 'draft' && <Button loading={busy} onClick={() => void run(async () => {
                await consignmentApi('/tasks/' + task.id + '/fee-consent', { fingerprint: consent.fingerprint });
                message.success('Đã gửi yêu cầu xác nhận chi phí.');
              })}>Gửi yêu cầu xác nhận chi phí</Button>}
            </div>}
            {!!task.fee_consent_history?.length && <details className="consignment-service-details">
              <summary>Lịch sử xác nhận</summary>
              {task.fee_consent_history.map(event => <div key={event.id}>
                <p>{historyLabels[event.status]} · {date(event.at)}{event.status === 'sent' && event.staff ? ' · ' + event.staff : ''}</p>
                {event.status === 'accepted' && event.basis && <small>{event.basis}{event.amount_vnd != null ? ' · ' + money(event.amount_vnd) : ''}</small>}
                {event.response_reason && <small>{event.response_reason}</small>}
              </div>)}
            </details>}
          {taskId === task.id && (beforeService ? measureFields('before_service') : <Form form={serviceForm} layout="vertical"
            initialValues={{ evidence: task.pending_evidence || [], quantity: task.code === 'INSPECTION' ? undefined : 1 }}
            onFinish={values => void run(async () => {
              await consignmentApi(`/tasks/${task.id}/complete`, values); setTaskId(undefined);
            })}>
            <Form.Item name="quantity" label="Số lượng thực hiện" hidden={task.code !== 'INSPECTION'} rules={[{ required: true }]}><InputNumber min={1} precision={0} /></Form.Item>
            <Form.Item name="note" label="Ghi chú thực hiện"><Input.TextArea /></Form.Item>
            {detail.can_confirm_service_cost && <Form.Item name="confirmed_cost_vnd" preserve={false} label="Giá vốn đã xác nhận (VNĐ)"><InputNumber min={0} precision={0} /></Form.Item>}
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
            <Button onClick={() => setTaskId(undefined)}>Hủy</Button>{' '}
            <Button type="primary" htmlType="submit" loading={busy}>{detail.finance_hold ? 'Xác nhận thực hiện' : 'Xác nhận hoàn thành'}</Button>
          </Form>)}
          </div>;
          })}
          {detail.finance_hold && tasks.length > 0 && <Alert type="info" title={canPilotWork
          ? 'Được ghi nhận công việc tại kho. Đơn chưa được lập nghĩa vụ thanh toán.'
          : 'Quyền ghi nhận công việc thuộc nhân viên kho được phân công. Đơn chưa được lập nghĩa vụ thanh toán.'} />}
      </section>
      <section className="consignment-panel">
        <h3><CheckCircleOutlined /> Thông số cuối tính cước vận chuyển</h3>
        {parcel.uses_receiving_measurements ? parcel.wood_task_id ? <>
          {parcel.after_wood || parcel.final ? <Facts values={(parcel.after_wood || parcel.final)!} />
            : <p>Ghi thông số sau đóng gỗ trong mục dịch vụ để tính cước.</p>}
          <p>Sử dụng thông số đã ghi nhận sau đóng gỗ.</p>
        </> : <><Facts values={parcel.intake} /><p>Sử dụng thông số nhập kho ban đầu để tính cước.</p></>
          : parcel.final ? <Facts values={parcel.final} />
            : parcel.status === 'measure' && canFinishWork && parcel.freight_stage !== 'after_wood' ? measureFields('final')
              : <><Facts values={parcel.intake} /><p>Dùng thông số nhập kho nếu kiện không thay đổi quy cách.</p></>}
      </section>
      <section className="consignment-panel"><h3>Cước vận chuyển dự tính</h3>
        {freight ? <p>{Number(freight.shipping_fee_vnd).toLocaleString('vi-VN')} ₫ · {freight.measurement_stage === 'initial' ? 'Thông số nhập kho' : freight.measurement_stage === 'after_wood' ? 'Sau đóng gỗ' : 'Thông số cuối'} · {Number(freight.chargeable_kg).toLocaleString('vi-VN')} kg tính cước. Chưa phải khoản phải thu.</p>
          : <p>{detail.freight_preview?.reason || 'Chưa đủ thông tin tính cước.'}</p>}
      </section>
      <Collapse ghost items={[{ key: 'history', label: 'Lịch sử xử lý kiện hàng', children: <>
        <p>{date(parcel.received_at)} · Tiếp nhận tại kho · {parcel.receiver || '—'}</p>
        {parcel.verification && <p>{date(parcel.verification.verified_at)} · {parcel.verification.evidence}</p>}
        {history.map(row => <p key={row.id}>{date(row.measured_at)} · {row.stage === 'initial' ? 'Cân đo nhập kho' : row.stage === 'final' ? 'Thông số cuối' : row.stage === 'after_shock' ? 'Sau bọc chống sốc' : row.stage === 'after_wood' ? 'Sau đóng gỗ' : 'Cân đo theo công đoạn'} · {display(row.weight_kg)} kg</p>)}
        {parcel.completed_at && <p>{date(parcel.completed_at)} · Hoàn tất xử lý</p>}
      </> }]} />
    </>}
      <Modal open={!!evidencePhoto} title="Ảnh minh chứng" centered footer={null} onCancel={() => setEvidencePhoto(undefined)}>
        {evidencePhoto && <img className="consignment-package-photo" src={evidencePhoto} alt="Ảnh minh chứng thực hiện dịch vụ" />}
      </Modal>
      {photo && <section className="consignment-panel"><Button onClick={() => setPhoto(undefined)}>Đóng ảnh</Button>
      <img className="consignment-package-photo" src={photo} alt="Hàng hóa hoặc bằng chứng xử lý" />
    </section>}
  </Modal>;
}
