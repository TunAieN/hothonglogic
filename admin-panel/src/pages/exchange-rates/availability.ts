import dayjs from 'dayjs';

// Laravel DateTime fields without an offset represent UTC.
export const rateDate = (value: string) => dayjs(/^\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d$/.test(value) ? `${value.replace(' ', 'T')}Z` : value);

type Window = {effective_from?: string | null; effective_to?: string | null};
export function rateWindow(value: Window, now = dayjs()) {
  const start = value.effective_from ? rateDate(value.effective_from) : null;
  const end = value.effective_to ? rateDate(value.effective_to) : null;
  if ((start && !start.isValid()) || (end && !end.isValid()) || (start && end && !end.isAfter(start))) return 'invalid';
  if (end && end.isBefore(now)) return 'expired';
  if (start && start.isAfter(now)) return 'scheduled';
  return 'current';
}

export function policyWindowMessage(value: Window, now = dayjs()): string | null {
  switch (rateWindow(value, now)) {
    case 'expired': return `Chính sách đã hết hiệu lực lúc ${rateDate(value.effective_to!).format('DD/MM/YYYY HH:mm')}. Xóa ngày “Hiệu lực đến” để không giới hạn hoặc chọn ngày kết thúc mới; sau đó lưu và duyệt lại chính sách trước khi áp dụng.`;
    case 'scheduled': return `Chính sách chưa có hiệu lực, bắt đầu lúc ${rateDate(value.effective_from!).format('DD/MM/YYYY HH:mm')}. Chờ đến thời điểm này hoặc chỉnh ngày bắt đầu, lưu và duyệt lại.`;
    case 'invalid': return 'Khoảng hiệu lực không hợp lệ. Kiểm tra ngày bắt đầu/kết thúc, lưu và duyệt lại chính sách.';
    default: return null;
  }
}

export function appliedRateStatus(value: Window & {is_active: boolean}, now = dayjs()) {
  if (!value.is_active) return {label: 'Ngừng', color: 'default'};
  switch (rateWindow(value, now)) {
    case 'expired': return {label: 'Hết hiệu lực', color: 'orange'};
    case 'scheduled': return {label: 'Chờ hiệu lực', color: 'blue'};
    case 'invalid': return {label: 'Hiệu lực không hợp lệ', color: 'red'};
    default: return {label: 'Đang áp dụng', color: 'green'};
  }
}
