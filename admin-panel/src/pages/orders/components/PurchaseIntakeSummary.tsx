import type { Order } from '../../../shared/types';

const receivedAt = (value?: string | null) => {
  if (!value) return 'Chưa tiếp nhận';
  // GraphQL DateTime uses the backend's UTC date-time format without an offset.
  const timestamp = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(\.\d+)?$/.test(value)
    ? `${value.replace(' ', 'T')}Z` : value;
  const date = new Date(timestamp);
  if (Number.isNaN(date.getTime())) return 'Không có mốc thời gian hợp lệ';
  return `${date.toLocaleDateString('vi-VN', {day: '2-digit', month: '2-digit', year: 'numeric'})} ${date.toLocaleTimeString('vi-VN', {hour: '2-digit', minute: '2-digit', hour12: false})}`;
};

export function PurchaseIntakeSummary({order, notice}: {order: Order; notice?: string}) {
  return <div className="order-workspace__receipt" aria-label="Thông tin tiếp nhận mua hàng">
    <span><strong>Nhân viên mua phụ trách:</strong> {order.purchaseAssignment?.owner?.name || 'Chưa có'}</span>
    <span><strong>Tiếp nhận lúc:</strong> {receivedAt(order.purchaseAssignment?.accepted_at)}</span>
    <span><strong>Người xác nhận:</strong> {order.approver?.name || 'Chưa xác nhận'}</span>
    {notice && <span className="order-workspace__receipt-notice" role="status">{notice}</span>}
  </div>;
}
