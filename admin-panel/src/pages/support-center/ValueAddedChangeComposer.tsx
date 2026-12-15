import { useState } from 'react';
import { Alert, Button, Card, Checkbox, Input, Select, Space } from 'antd';
import { consignmentApi } from '../consignments/api';

type Change = { request_id?: number; no_work_performed?: boolean; reason?: string; task_ids?: number[] };
type Task = { id: number; cn_package_id: number; status: string };
type Source = { services: { id: number; status: string; price_snapshot: { name: string }; tasks: Task[] }[] };

const canCancel = (task: Task) => task.status === 'waiting' || task.status === 'incident';

export function ValueAddedChangeComposer({ orderId, value, onChange }: { orderId?: number; value?: Change; onChange?: (value?: Change) => void }) {
  const [source, setSource] = useState<Source>();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const eligibleServices = source?.services.filter(service =>
    service.status === 'requested' && (service.tasks.length === 0 || service.tasks.some(canCancel))) ?? [];
  const selected = eligibleServices.find(service => service.id === value?.request_id);
  const cancelByPackage = value?.task_ids !== undefined;
  const load = async () => {
    if (!orderId) return;
    setBusy(true); setError(''); onChange?.({});
    try { setSource(await consignmentApi<Source>(`/orders/${orderId}`)); }
    catch (reason) { setError(reason instanceof Error ? reason.message : 'Chưa tải được đăng ký dịch vụ.'); }
    finally { setBusy(false); }
  };
  return <Card size="small" title="Hủy dịch vụ chưa thực hiện theo phương án">
    <Checkbox disabled={!orderId || busy} checked={value !== undefined} onChange={event => { if (event.target.checked) void load(); else onChange?.(undefined); }}>Gắn phương án hủy dịch vụ để khách chấp thuận</Checkbox>
    {error && <Alert type="error" title={error} action={<Button onClick={() => void load()}>Tải lại</Button>} />}
    {value && source && <Space orientation="vertical" style={{ width: '100%', marginTop: 12 }}>
      <Select aria-label="Đăng ký dịch vụ cần hủy" style={{ width: '100%' }} value={value.request_id}
        options={eligibleServices.map(service => ({ value: service.id, label: `${service.price_snapshot.name} · đăng ký #${service.id}` }))}
        onChange={request_id => {
          const service = eligibleServices.find(row => row.id === request_id);
          onChange?.({ ...value, request_id, task_ids: service?.tasks.some(task => !canCancel(task)) ? [] : undefined, no_work_performed: false });
        }} />
      {!!selected?.tasks.length && <>
        <Checkbox checked={cancelByPackage} disabled={selected.tasks.some(task => !canCancel(task))}
          onChange={event => onChange?.({ ...value, task_ids: event.target.checked ? [] : undefined, no_work_performed: false })}>
          Chỉ hủy dịch vụ ở các kiện đã chọn
        </Checkbox>
        {cancelByPackage && <Select mode="multiple" aria-label="Kiện cần hủy dịch vụ" style={{ width: '100%' }} value={value.task_ids}
          options={selected.tasks.filter(canCancel).map(task => ({ value: task.id, label: `Kiện #${task.cn_package_id}` }))}
          onChange={task_ids => onChange?.({ ...value, task_ids, no_work_performed: false })} />}
      </>}
      <Checkbox checked={value.no_work_performed} onChange={event => onChange?.({ ...value, no_work_performed: event.target.checked })}>Đã xác minh với kho: chưa thực hiện, chưa phát sinh chi phí dịch vụ</Checkbox>
      <Input.TextArea aria-label="Lý do hủy dịch vụ gửi khách" placeholder="Lý do và nội dung thống nhất gửi khách (ít nhất 10 ký tự)" value={value.reason} maxLength={2000} onChange={event => onChange?.({ ...value, reason: event.target.value })} />
      <Alert type="info" title="Giữ nguyên lịch sử dịch vụ" description="Chọn các kiện chưa có công việc hoặc chi phí. Nếu đơn đã khóa cọc, cần xử lý cọc trước khi công bố phương án." />
    </Space>}
  </Card>;
}
