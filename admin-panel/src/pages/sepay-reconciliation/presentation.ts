import type { SepayEvent } from './api';

export const statuses: Record<string, { label: string; color: string }> = {
  processed: { label: 'Đã xử lý', color: 'success' },
  received: { label: 'Đã tiếp nhận', color: 'blue' },
  processing: { label: 'Đang xử lý', color: 'processing' },
  retryable_failed: { label: 'Lỗi kỹ thuật', color: 'error' },
  reconciliation_needed: { label: 'Cần kiểm tra', color: 'warning' },
};
export const types: Record<string, string> = { voucher_payment: 'Thanh toán phiếu', wallet_topup: 'Nạp ví', deposit: 'Đặt cọc', unknown: 'Chưa xác định' };
export const intentStatuses: Record<string, string> = { pending: 'Chờ thanh toán', completed: 'Đã hoàn tất', expired: 'Đã hết hạn', cancelled: 'Đã hủy' };
export const money = (value: number | string | null | undefined) => value == null ? '—' : `${Number(value).toLocaleString('vi-VN')} ₫`;
export function date(value?: string | null) {
  if (!value) return '—';
  const parsed = new Date(/[zZ]$|[+-]\d\d:\d\d$/.test(value) ? value : `${value.replace(' ', 'T')}Z`);
  if (Number.isNaN(parsed.getTime())) return '—';
  const parts = Object.fromEntries(new Intl.DateTimeFormat('vi-VN', { timeZone: 'Asia/Bangkok', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(parsed).map(part => [part.type, part.value]));
  return `${parts.day}/${parts.month}/${parts.year} ${parts.hour}:${parts.minute}`;
}
export function today() {
  return new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Bangkok' }).format(new Date());
}
export function dateBoundary(value: string, end = false) {
  return new Date(`${value}T${end ? '23:59:59' : '00:00:00'}+07:00`).toISOString().slice(0, 19).replace('T', ' ');
}
export const canRetry = (row: Pick<SepayEvent, 'status'>) => ['received', 'retryable_failed'].includes(row.status);
const reasons: Record<string, string> = {
  not_incoming: 'Đây không phải giao dịch tiền chuyển vào.', invalid_amount: 'Số tiền thông báo không hợp lệ.',
  reference_not_found: 'Không tìm thấy mã tham chiếu trong giao dịch.', intent_not_found: 'Chưa tìm thấy yêu cầu thanh toán phù hợp.',
  intent_already_completed: 'Yêu cầu này đã hoàn tất trước đó; cần kiểm tra giao dịch trùng.', intent_cancelled: 'Yêu cầu thanh toán đã bị hủy.',
  intent_expired: 'Yêu cầu thanh toán đã hết hạn.', expired_intent_payment_before_expiry: 'Thông báo đến sau khi yêu cầu hết hạn, dù thời gian giao dịch nằm trước hạn. Cần đối chiếu.',
  intent_not_active: 'Yêu cầu không còn ở trạng thái chờ thanh toán.', receiving_account_not_verified: 'Tài khoản nhận chưa khớp tài khoản đã xác minh.',
  amount_mismatch: 'Số tiền chuyển khoản không khớp số tiền yêu cầu.', voucher_customer_mismatch: 'Phiếu thanh toán không khớp khách hàng của yêu cầu.',
  ghn_staging_cod_held: 'Phiếu đang được giữ cho luồng COD; cần kiểm tra nghiệp vụ.', deposit_auto_confirmation_disabled: 'Tự động xác nhận tiền cọc chưa được bật.',
  direct_voucher_payment_disabled: 'Thanh toán phiếu trực tiếp chưa được bật.', vip_cod_prepayment_changed: 'Số tiền trả trước COD đã thay đổi.',
  unsupported_intent_type: 'Loại yêu cầu chưa được hỗ trợ.', provider_payload_conflict: 'Cùng mã giao dịch nhưng thông tin thông báo khác nhau; cần đối chiếu.',
  voucher_processing_rejected: 'Nghiệp vụ phiếu không còn phù hợp để tự động thanh toán.', database_temporarily_unavailable: 'Kết nối dữ liệu tạm thời gặp lỗi. Có thể thử xử lý lại.',
  processing_exception: 'Xử lý gặp lỗi kỹ thuật. Có thể thử xử lý lại.', manual_retry: 'Quản trị viên thử xử lý lại', automatic: 'Hệ thống tự động xử lý',
};
export const reason = (code?: string | null) => code ? reasons[code] || `Cần kiểm tra thông tin đối soát (${code}).` : '';
export function history(value: string): { at?: string; status?: string; reason?: string }[] {
  try { const result: unknown = JSON.parse(value); return Array.isArray(result) ? result.filter(item => item && typeof item === 'object') : []; } catch { return []; }
}
