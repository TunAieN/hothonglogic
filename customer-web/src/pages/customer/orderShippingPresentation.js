export { ghnStatusLabel } from "../../../../admin-panel/src/shared/ghn.ts";

export const historyLabels = {
  created: 'Đã gửi yêu cầu', order_updated: 'Đơn hàng được cập nhật',
  purchase_checkout_updated: 'Đã xác nhận lại giao nhận hoặc thanh toán',
  request_pickup_warehouse_confirmation: 'Kho yêu cầu xác nhận lại địa điểm nhận',
  tracking: 'Cập nhật vận chuyển', cn_warehouse_received: 'Đã tới kho Trung Quốc', invoice: 'Đã phát hành thanh toán',
};
export const sortedOrderHistory = (history = []) => [...history].sort((a, b) => {
  const first = Date.parse(a.occurred_at), second = Date.parse(b.occurred_at);
  return (Number.isNaN(first) ? Infinity : first) - (Number.isNaN(second) ? Infinity : second);
});

export function serviceEta(service) {
  const min = Number(service?.eta_min_days), max = Number(service?.eta_max_days);
  return min > 0 && max >= min ? `${min === max ? min : `${min}–${max}`} ngày` : null;
}

// Each check needs its own evidence. A late-stage status does not fabricate
// completion of earlier milestones; tracking existence alone proves no arrival.
export function orderMilestones(order, groups = []) {
  const history = order.history || [];
  const packages = groups.flatMap((entry) => entry.packages || []);
  const allPackagesKnown = groups.length > 0 && groups.every((entry) => entry.packages?.length);
  const ordered = Number(order.quantity ?? (order.items || []).reduce((sum, item) => sum + Number(item.quantity || 0), 0));
  const bought = (order.purchases || []).filter((row) => row.status === 'confirmed')
    .reduce((sum, row) => sum + (row.items || []).reduce((n, item) => n + Number(item.quantity || 0), 0), 0);
  const purchaseComplete = ordered > 0 && bought >= ordered;
  const vn = (row) => row.transport ? row.transport.received_vn === true : row.has_vn_record === true || row.warehouse?.stage === 'vn' || ['vn_received', 'delivered'].includes(row.status?.key);
  const allReceived = allPackagesKnown && packages.length > 0 && packages.every(vn);
  const departed = (row) => Boolean(row.batch?.departed_at) || row.status?.key === 'in_transit';
  const cn = (row) => Boolean(row.received_cn_at);
  const completed = ['completed', 'delivered'].includes(order.status);
  const processing = order.status === 'purchasing' || history.some((event) => event.type === 'order_updated' && event.status === 'purchasing');
  const cnEvidence = packages.some(cn) || history.some((event) => event.type === 'cn_warehouse_received');
  let current = completed ? 6 : allReceived ? 5 : packages.some(vn) || packages.some(departed) ? 4 : cnEvidence ? 3 : purchaseComplete ? 2 : processing ? 1 : order.created_at || history.some((e) => e.type === 'created') ? 0 : -1;
  const explicitStage = { purchasing: 1, awaiting_tracking: 2, waiting_cn_warehouse: 3, receiving: 3, shipped: 4 }[order.status];
  if (explicitStage !== undefined) current = Math.max(current, explicitStage);
  const done = [Boolean(order.created_at || history.some((e) => e.type === 'created')), purchaseComplete,
    purchaseComplete, Boolean(allPackagesKnown && packages.every(cn)), Boolean(allReceived),
    Boolean(allReceived && current > 5), completed];
  const labels = ['Đã gửi yêu cầu', 'Xử lý mua hàng', 'Đã mua hàng', 'Kho Trung Quốc', 'Vận chuyển Trung–Việt', 'Kho Việt Nam', 'Hoàn thành'];
  const issue = ['complaint', 'cancelled'].includes(order.status);
  return labels.map((label, index) => ({ label, state: index === current && !completed ? issue ? 'issue' : 'current' : done[index] ? 'done' : 'pending' }));
}
