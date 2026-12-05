// Presentation only: keep every API event, estimates never verify a milestone.
export function journeyEvents(events = []) {
  return events.map((event, index) => ({ event, index })).sort((a, b) => {
    const first = Date.parse(a.event.occurred_at), second = Date.parse(b.event.occurred_at);
    const left = Number.isFinite(first) ? first : Infinity, right = Number.isFinite(second) ? second : Infinity;
    return left === right ? a.index - b.index : left - right;
  }).map(({ event }) => event);
}
export function latestRealEventKey(events = []) {
  const dated = journeyEvents(events).filter((event) => event.kind !== 'estimate' && Number.isFinite(Date.parse(event.occurred_at)));
  return dated.at(-1)?.key;
}
const match = (events, key) => events.findLast((event) => event.kind !== 'estimate' && (event.key === key || event.key?.startsWith(`${key}_`)));
export function journeySteps(events = [], packageItem) {
  const actual = journeyEvents(events);
  const delivery = packageItem?.domestic_delivery;
  const delivered = packageItem?.status?.key === 'delivered' || packageItem?.collection?.delivery_status === 'delivered';
  const steps = [
    { key: 'tracking_recorded', label: 'Ghi nhận vận đơn' },
    { key: 'cn_received', label: 'Nhận tại kho TQ' },
    { key: 'batch_joined', label: 'Ghép lô' },
    { key: 'batch_departed', label: 'Xuất kho TQ' },
    { key: 'vn_received', label: 'Đến kho Việt Nam' },
    { key: 'delivery', label: 'Giao hàng' },
  ].map((step) => {
    const event = step.key === 'vn_received' ? match(actual, 'vn_received') || match(actual, 'vn_scanned') : match(actual, step.key);
    const deliveryVerified = step.key === 'delivery' && (delivered || ['in_transit', 'completed'].includes(delivery?.status));
    return { ...step, event, verified: Boolean(event || deliveryVerified), terminal: step.key === 'delivery' && (delivered || delivery?.status === 'completed') };
  });
  // Stage position highlights the latest supported milestone; it cannot verify any missing predecessor.
  const last = steps.findLastIndex((step) => step.verified);
  return steps.map((step, index) => ({ ...step, state: step.terminal || (step.verified && index !== last) ? 'done' : step.verified ? 'current' : 'pending' }));
}
const descriptions = {
  seller_dispatched: 'Người bán đã bàn giao hàng cho đơn vị vận chuyển.',
  tracking_recorded: 'Hệ thống đã ghi nhận mã vận đơn.',
  cn_received: 'Kiện hàng đã được tiếp nhận tại kho Trung Quốc.',
  batch_joined: 'Kiện hàng đã được ghép vào lô vận chuyển.',
  batch_departed: 'Lô hàng đã xuất kho Trung Quốc, bắt đầu vận chuyển về Việt Nam.',
  batch_arrived: 'Lô vận chuyển đã đến Việt Nam.',
  batch_eta: 'Thời gian dự kiến đến Việt Nam, chưa phải mốc thực tế.',
};
export const eventDescription = (event) => descriptions[event.key] || (event.key?.startsWith('vn_scanned_') ? 'Kho Việt Nam đã quét nhận diện kiện hàng.' : event.key?.startsWith('vn_received_') ? 'Kiện hàng đã được nhập kho tại Việt Nam.' : 'Sự kiện kho vận đã được hệ thống ghi nhận.');
export const batchStatusLabel = (status) => ({ pending: 'Chờ xuất', exporting: 'Đang vận chuyển', arrived_vn: 'Đã đến Việt Nam', completed: 'Hoàn tất', cancelled: 'Đã hủy' })[status] || status || 'Chưa cập nhật';
