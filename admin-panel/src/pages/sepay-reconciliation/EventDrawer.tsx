import { useState } from 'react';
import { Alert, Button, Collapse, Descriptions, Drawer, Switch, Tag, Timeline, Typography } from 'antd';
import { BankOutlined, CodeOutlined, ReloadOutlined } from '@ant-design/icons';
import { Link } from 'react-router';
import { Can } from '../../shared/auth/Can';
import type { SepayEvent } from './api';
import { canRetry, date, history, intentStatuses, money, reason, statuses, types } from './presentation';

const Copy = ({ value }: { value?: string | null }) => value ? <Typography.Text copyable={{ text: value }}>{value}</Typography.Text> : <>—</>;
export function EventDrawer({ event, close, retry, retrying }: { event: SepayEvent | null; close: () => void; retry: (event: SepayEvent) => void; retrying: boolean }) {
  const [raw, setRaw] = useState(false);
  const status = event ? statuses[event.status] : null;
  return <Drawer title="Chi tiết giao dịch" open={!!event} onClose={close} size="min(520px, 100vw)" className="sepay-drawer" destroyOnHidden afterOpenChange={open => { if (!open) setRaw(false); }}>
    {event && <>
      <Tag className="sepay-large-status" color={status?.color}>{status?.label || event.status}</Tag>
      <div className="sepay-amount"><BankOutlined /><div><strong>{money(event.amount_vnd)}</strong><span>{types[event.context.transaction_type] || types.unknown}</span></div></div>
      <Descriptions column={1} colon={false} className="sepay-details" items={[
        { key: 'time', label: 'Thời gian giao dịch', children: date(event.occurred_at) },
        { key: 'received', label: 'Hệ thống tiếp nhận', children: date(event.created_at) },
        { key: 'customer', label: 'Khách hàng', children: event.context.customer_id && event.context.customer_name ? <CanLink permission="customers.read" to={`/customers/show/${event.context.customer_id}`} label={event.context.customer_name} /> : 'Chưa xác định' },
        { key: 'type', label: 'Loại giao dịch', children: types[event.context.transaction_type] || types.unknown },
        { key: 'voucher', label: 'Phiếu liên quan', children: event.context.voucher_id && event.context.voucher_code ? <CanLink permission="payment_vouchers.read" to={`/payment-vouchers/${event.context.voucher_id}`} label={event.context.voucher_code} /> : 'Chưa có phiếu liên kết' },
        { key: 'account', label: 'Tài khoản nhận', children: `${event.bank_code || '—'} · ${event.context.masked_account || '—'}` },
        { key: 'processed', label: 'Thời điểm xử lý', children: date(event.processed_at) },
      ]} />
      <section className="sepay-drawer-section"><h3>Kết quả đối soát</h3>
        <Alert showIcon type={event.status === 'processed' ? 'success' : event.status === 'retryable_failed' ? 'error' : 'info'} title={status?.label || event.status}
          description={reason(event.reconciliation_reason || event.last_error_code) || (event.status === 'processed' ? 'Sự kiện đã được hệ thống xử lý. Thông tin yêu cầu liên kết được hiển thị bên dưới.' : 'Sự kiện đã được tiếp nhận; chưa xác nhận hoàn tất xử lý.')} />
        <Descriptions column={1} size="small" items={[
          { key: 'intent', label: 'Yêu cầu liên kết', children: <Copy value={event.intent?.reference} /> },
          { key: 'state', label: 'Trạng thái yêu cầu', children: event.intent ? intentStatuses[event.intent.status] || event.intent.status : 'Chưa xác định' },
          { key: 'expected', label: 'Số tiền yêu cầu', children: money(event.intent?.amount_vnd) },
          { key: 'actual', label: 'Số tiền thông báo', children: money(event.amount_vnd) },
        ]} />
        {canRetry(event) && <Can permission="payments.confirm"><Button icon={<ReloadOutlined />} loading={retrying} onClick={() => retry(event)}>Thử xử lý lại</Button></Can>}
      </section>
      <Collapse ghost items={[{ key: 'technical', label: <><CodeOutlined /> Thông tin kỹ thuật (SePay)</>, children: <>
        <Descriptions size="small" column={1} items={[
          { key: 'provider', label: 'Mã giao dịch SePay', children: <Copy value={event.provider_transaction_id} /> },
          { key: 'reference', label: 'Mã tham chiếu', children: <Copy value={event.reference} /> },
          { key: 'id', label: 'Mã sự kiện', children: <Copy value={event.id} /> },
          { key: 'status', label: 'Trạng thái kỹ thuật', children: event.status },
          { key: 'attempt', label: 'Số lần xử lý', children: event.attempt_count },
          { key: 'code', label: 'Mã lỗi', children: event.last_error_code || '—' },
          { key: 'error', label: 'Thông báo lỗi', children: event.last_error_message || '—' },
          { key: 'last', label: 'Xử lý gần nhất', children: date(event.last_attempt_at) },
          { key: 'next', label: 'Lần tự động thử tiếp', children: date(event.next_retry_at) },
        ]} />
        <h4>Lịch sử xử lý</h4><Timeline items={history(event.processing_history_json).map((item, index) => ({ key: index, children: <><strong>{statuses[item.status || '']?.label || item.status || 'Cập nhật'}</strong><div>{date(item.at)}</div>{item.reason && <small>{reason(item.reason)}</small>}</> }))} />
        <label className="sepay-raw-switch"><Switch size="small" checked={raw} onChange={setRaw} /> Xem lịch sử dạng JSON</label>
        {raw && <pre className="sepay-json">{JSON.stringify(history(event.processing_history_json), null, 2)}</pre>}
      </> }]} />
    </>}
  </Drawer>;
}

// The text remains useful when the operator cannot open the related resource.
function CanLink({ permission, to, label }: { permission: string; to: string; label: string }) {
  return <><span>{label}</span><Can permission={permission}> <Link to={to} aria-label={`Mở ${label}`}>↗</Link></Can></>;
}
