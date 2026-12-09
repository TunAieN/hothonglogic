import officialSupportLinks from '../../../../config/support-channels.json';
import { portalRoutes } from '../../config/customerPortal.js';

export const safeInternal = url => typeof url === 'string' && /^\/(?!\/)/.test(url) && !url.includes('\\') && !Array.from(url).some(char => char.charCodeAt(0) <= 32);
export const safeExternal = url => typeof url === 'string' && Object.values(officialSupportLinks).includes(url);
export const safeAction = url => safeInternal(url) || safeExternal(url);
const routeLabels = new Map([
  ['/dang-ky', 'Đăng ký'], ['/dang-nhap', 'Đăng nhập'], ['/quen-mat-khau', 'Quên mật khẩu'],
  ['/dich-vu', 'Xem dịch vụ'], ['/bang-gia', 'Xem bảng giá'], ['/huong-dan', 'Xem hướng dẫn'],
  [portalRoutes.overview, 'Tài khoản'], [portalRoutes.orders, 'Đơn hàng của tôi'], [portalRoutes.tracking, 'Tra cứu đơn / kiện'],
  [portalRoutes.createOrder, 'Tạo yêu cầu mua hộ'], [portalRoutes.cart, 'Giỏ hàng'], [portalRoutes.wallet, 'Ví và giao dịch'],
  [portalRoutes.orderPayments, 'Phiếu thanh toán'], [portalRoutes.addresses, 'Sổ địa chỉ'], [portalRoutes.support, 'Trung tâm hỗ trợ'],
  [officialSupportLinks.zalo, 'Zalo'], [officialSupportLinks.telegram, 'Telegram'],
]);
const normalize = url => url.replace(/\/$/, '') || '/';
export function routeLabel(url) { return routeLabels.get(normalize(url)) || ''; }
export function allowInlineLink(url, allowed = new Set()) {
  return safeExternal(url) || (safeInternal(url) && (allowed.has(url) || routeLabels.has(normalize(url))));
}
export function externalAttributes(url) { return safeExternal(url) ? { target: '_blank', rel: 'noopener noreferrer' } : {}; }

export function textLinks(text, allowed = new Set()) {
  const links = [];
  const pattern = /\[([^\]\n]+)\]\(([^\s)]+)\)|(?<![\w/])\/(?!\/)[^\s<>"`]+/gu;
  for (const match of String(text || '').matchAll(pattern)) {
    const url = (match[2] || match[0]).replace(/[.,;!?:)]+$/, '');
    if (allowInlineLink(url, allowed)) links.push({ url, label: routeLabel(url) || match[1] || 'Mở trang liên quan' });
  }
  return links;
}
