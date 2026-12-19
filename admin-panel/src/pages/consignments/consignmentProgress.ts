import type { ConsignmentItemDetails, Detail } from './api';

const stages = {
  waiting: 'Chờ kho Trung Quốc tiếp nhận',
  receiving: 'Đang tiếp nhận',
  received: 'Đã nhận đủ hàng',
  services: 'Xử lý dịch vụ gia tăng',
  deposit: 'Chờ cọc vận chuyển',
  batching: 'Chờ xuất lô',
  transit: 'Đang vận chuyển',
  arrived: 'Đã về kho Việt Nam',
  delivery: 'Quyết toán và giao nhận',
  completed: 'Hoàn thành',
};

type Stage = keyof typeof stages;
const entries = Object.entries(stages).map(([key, title]) => ({ key, title }));

export const consignmentJourney = (hasServices: boolean, depositRequired = true) =>
  entries.filter(item => (hasServices || item.key !== 'services') && (depositRequired || item.key !== 'deposit'));

export function consignmentStep(detail: Detail & ConsignmentItemDetails): { key: Stage; title: string } {
  const { order, shipping, financial, readiness } = detail;
  const key: Stage = (() => {
    if (order.status === 'completed') return 'completed';
    if (['delivered', 'delivering'].includes(order.status) || financial?.vouchers.some(row => row.voucher_type === 'shipping' && !row.cancelled_at)) return 'delivery';
    if (shipping?.arrived_vn) return 'arrived';
    if (shipping?.departed || order.status === 'shipped') return 'transit';
    if (detail.deposit_required === false && readiness?.ready_for_dispatch) return 'batching';
    if (detail.has_paid_shipping_advance || financial?.zero_deposit) return 'batching';
    if (detail.deposit_required !== false && (readiness?.ready_for_deposit || financial?.vouchers.some(row => row.voucher_type === 'shipping_deposit' && !row.cancelled_at))) return 'deposit';
    if (readiness?.received_all && detail.services.some(service => service.status !== 'cancelled'
      && service.tasks.some(task => !['completed', 'cancelled'].includes(task.status)))) return 'services';
    if (readiness?.received_all) return 'received';
    return order.status === 'receiving' || order.cn_packages.length ? 'receiving' : 'waiting';
  })();
  return { key, title: stages[key] };
}

export const historyLabels: Record<string, string> = {
  consignment_created: 'Tạo đơn ký gửi',
  consignment_trackings_replaced: 'Cập nhật phân bổ vận đơn',
  consignment_archived_tracking_released: 'Chuyển mã vận đơn sang bản khai mới',
  customer_self_cancel: 'Khách hàng hủy đơn',
  vas_requested: 'Đăng ký dịch vụ gia tăng',
  vas_completed: 'Hoàn thành dịch vụ gia tăng',
  consignment_delivery_completed: 'Hoàn thành giao nhận',
};
