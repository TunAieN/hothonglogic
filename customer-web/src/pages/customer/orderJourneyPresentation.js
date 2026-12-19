import { orderStatusMap } from '../../utils/customerFormatters.js';

export const journeyCategories = { order: 'Đơn hàng', purchase: 'Mua hàng', payment: 'Thanh toán', cn: 'Kho Trung Quốc', international: 'Vận chuyển quốc tế', vn: 'Kho Việt Nam', delivery: 'Giao hàng' };
const dateParts = (value) => {
  if (!value || !Number.isFinite(Date.parse(value))) return null;
  return Object.fromEntries(new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Ho_Chi_Minh', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(new Date(value)).map(p => [p.type,p.value]));
};
export function journeyTime(value) { const p = dateParts(value); return p ? `${p.day}/${p.month}/${p.year} · ${p.hour}:${p.minute}` : 'Chưa có thời điểm xác định'; }
export function journeyDay(value) { const p = dateParts(value); return p ? `${p.day}/${p.month}/${p.year}` : 'Chưa rõ ngày'; }
export const journeyFlags = { missing_time: 'Thiếu thời điểm nguồn', future_time: 'Thời điểm nguồn ở tương lai, cần kiểm tra', before_order: 'Mốc có trước ngày tạo đơn, cần đối chiếu liên kết' };
const customsStages = ['export_customs_processing', 'export_customs_cleared', 'international_in_transit',
  'import_customs_processing', 'import_customs_cleared', 'vn_warehouse_in_transit'];
const timestamp = e => Number.isFinite(Date.parse(e.occurred_at)) ? Date.parse(e.occurred_at) : null;
export function sortJourney(events, newest = false) {
  return [...events].sort((a,b) => {
    const x = timestamp(a), y = timestamp(b);
    if (x == null || y == null) return x === y ? a.id.localeCompare(b.id) : x == null ? 1 : -1;
    return (x-y) * (newest ? -1 : 1) || a.id.localeCompare(b.id);
  });
}
export function prepareJourney(order, journey, now = Date.now()) {
  const seen = new Set();
  const events = (journey?.events || []).filter(e => {
    if (!e.id || seen.has(e.id)) return false;
    seen.add(e.id); return true;
  }).map(e => {
    const time = timestamp(e), flags = new Set(e.flags || []);
    if (time == null) flags.add('missing_time');
    if (time != null && time > now) flags.add('future_time');
    if (time != null && order.created_at && time < Date.parse(order.created_at)) flags.add('before_order');
    return { ...e, flags: [...flags], stage: e.type.split(':')[0], verified: e.verified === true && !flags.size && !e.snapshot && !e.duplicate_of };
  });
  const verified = sortJourney(events.filter(e => e.verified));
  const parcels = (journey?.packages || []).map(parcel => {
    const own = events.filter(e => e.package_ids?.includes(parcel.id));
    const last = sortJourney(own.filter(e => e.verified && ['cn_received','batch_departed','batch_arrived','vn_scanned','vn_received', ...customsStages].includes(e.stage))).at(-1);
    return { ...parcel, events: own, latest: last,
      locationLabel: last && ['vn_scanned','vn_received'].includes(last.stage) ? 'tại kho VN' : last?.stage === 'batch_arrived' ? 'lô đã tới VN' : last?.stage === 'batch_departed' ? 'đã xuất kho TQ' : last?.stage === 'cn_received' ? 'đã nhận tại kho TQ' : 'chờ xác nhận vị trí',
      statusLabel: own.some(e => e.stage === 'delivery_snapshot' && !e.flags.length) ? 'Có hồ sơ kiện VN đã ghi nhận đã giao; chưa rõ thời điểm giao'
        : customsStages.includes(last?.stage) ? last.title
        : last && ['vn_scanned','vn_received'].includes(last.stage) ? 'Đã ghi nhận tại kho Việt Nam'
        : last?.stage === 'batch_arrived' ? 'Lô đã đến Việt Nam; chờ xác nhận nhận kho'
          : last?.stage === 'batch_departed' ? 'Lô đã xuất kho Trung Quốc'
            : last?.stage === 'cn_received' ? 'Đã ghi nhận nhận kho Trung Quốc'
              : parcel.source_status_label || 'Chưa có mốc vị trí được xác minh' };
  });
  const purchases = events.filter(e => e.stage === 'purchase_confirmed');
  const latest = verified.filter(e => e.important).at(-1);
  const locations = new Map();
  parcels.forEach(p => locations.set(p.locationLabel,(locations.get(p.locationLabel)||0)+1));
  const lastRecordedAt = events.flatMap(e => [e.recorded_at,e.updated_at]).filter(t => t && Number.isFinite(Date.parse(t)) && Date.parse(t) <= now).sort((a,b) => Date.parse(b)-Date.parse(a))[0];
  return { events, parcels, latest, lastRecordedAt,
    staffLabel: journey?.staff_status || 'Chưa có mốc xác nhận nhân viên đã tiếp nhận yêu cầu.',
    locationSummary: [...locations].map(([label,count]) => `${count} ${label}`).join(' · '),
    orderStatus: orderStatusMap[journey?.order_status || order.status]?.label || 'Trạng thái đơn đang chờ diễn giải',
    purchaseLabel: purchases.length ? `Đã ghi nhận ${purchases.length} lần xác nhận mua${purchases.some(e => e.flags.length) ? ' · cần đối chiếu thời gian' : ''}` : 'Chưa có xác nhận mua hàng trong nguồn lịch sử',
    attention: events.some(e => e.flags.length) ? 'Có mốc thời gian cần kiểm tra. Xem cảnh báo trong lịch sử.' : null,
  };
}
export function mainJourneyGroups(events) {
  const rows = [];
  const keys = new Map();
  for (const event of sortJourney(events.filter(e => e.important && !e.duplicate_of))) {
    // Only package records with the same meaning, day and time certainty can share a row.
    const key = event.package_ids?.length && ['cn_matched','cn_received','batch_departed','batch_arrived','vn_scanned','vn_received', ...customsStages].includes(event.stage) ? JSON.stringify([journeyDay(event.occurred_at),event.stage,event.batch_code || '',event.snapshot, [...event.flags].sort()]) : null;
    const existing = key && keys.get(key);
    if (existing && !existing.events.some(e => e.package_ids.some(id => event.package_ids.includes(id)))) existing.events.push(event);
    else { const row = { id:event.id, events:[event] }; rows.push(row); if (key) keys.set(key,row); }
  }
  return rows;
}
