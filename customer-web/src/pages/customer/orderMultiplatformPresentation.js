import { formatVnd } from '../../utils/customerFormatters.js';
import { productPresentation, safeExternalUrl } from './orderProductPresentation.js';
import { cnyUnits, formatCny } from '../../services/ali1688Wholesale.js';

export const platformLabels = { '1688': '1688 · Mua sỉ', taobao: 'Taobao', tmall: 'Tmall', mixed: 'Đa sàn', unknown: 'Chưa rõ nguồn' };
export function itemPlatform(item) {
  const link = safeExternalUrl(item.product_link);
  const host = link ? new URL(link).hostname.toLowerCase() : '';
  return ['1688', 'taobao', 'tmall'].find((p) => host === `${p}.com` || host.endsWith(`.${p}.com`)) || 'unknown';
}
export function orderPlatforms(order) {
  return [...new Set((order.items || []).map(itemPlatform))];
}
export function orderPlatform(order) {
  const known = orderPlatforms(order).filter((p) => p !== 'unknown');
  return known.length > 1 ? 'mixed' : known[0] || 'unknown';
}
export const cny = (value) => value == null || value === '' || !Number.isFinite(Number(value)) ? 'Chưa xác định' : `${new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 6 }).format(value)} CNY`;
export function orderCny(order) {
  return (order.items || []).some((item) => item.reference_price_known === false) ? 'Chưa đủ dữ liệu giá' : cny(order.product_total_cny);
}
export function orderVnd(order) {
  const value = order.product_total_vnd;
  if (value == null || value === '' || !Number.isFinite(Number(value))) return 'Chưa chốt';
  // Portal submissions can persist a zero placeholder before conversion. A
  // recorded zero with an actual rate (or a legacy zero) remains a real zero.
  const zeroGoods = order.product_total_cny != null && Number(order.product_total_cny) === 0 && order.items?.length > 0
    && order.items.every((item) => item.reference_price_known !== false && item.price_cny != null && Number(item.price_cny) === 0);
  if (Number(value) === 0 && order.creation_source === 'customer_portal' && !(Number(order.exchange_rate) > 0) && !zeroGoods) return 'Chưa chốt';
  return formatVnd(value);
}
export function itemVariant(item) {
  const label = String(item.variant_label ?? '').trim();
  if (label && !/^\d+$/.test(label)) return label;
  const values = [item.color, item.size].filter(Boolean);
  const attributes = Object.entries(item.selected_attributes || {}).filter(([, value]) => !values.includes(value)).map(([key, value]) => `${key}: ${value}`);
  return [...values, ...attributes].join(' / ') || 'Chưa ghi nhận phân loại';
}
export function itemPriceState(order, item) {
  if (item.reference_price_known === false || item.price_cny == null) return 'Cần xác nhận';
  // The current API does not expose item price approval. Never derive approval
  // from an order's shipping/payment status or an unrelated confirmed purchase.
  return order.creation_source === 'customer_portal' ? 'Giá tham khảo' : 'Giá ghi nhận';
}
export function itemSubtotal(item) {
  if (item.reference_price_known === false) return null;
  return item.reference_subtotal_cny ?? item.subtotal_cny ?? null;
}
export function offerId(item) {
  const link = safeExternalUrl(item.product_link);
  return itemPlatform(item) === '1688' && link ? new URL(link).pathname.match(/^\/offer\/(\d+)\.html/)?.[1] : null;
}
export function groupsByProduct(order) {
  const groups = new Map();
  for (const item of order.items || []) {
    const platform = itemPlatform(item);
    const url = safeExternalUrl(item.product_link);
    // Different offers or unknown URLs never get grouped by a matching title.
    const parsed = url ? new URL(url) : null;
    const productId = platform === '1688' ? offerId(item) : ['taobao', 'tmall'].includes(platform) ? parsed?.searchParams.get('id') : null;
    const key = `${platform}:${productId || `item:${item.id}`}`;
    if (!groups.has(key)) groups.set(key, { key, platform, first: item, items: [] });
    groups.get(key).items.push(item);
  }
  return [...groups.values()];
}

export function groupsByShop(items) {
  const groups = new Map();
  for (const item of items) {
    const shop = productPresentation(item);
    const platform = itemPlatform(item);
    // Names and unverified legacy shop URLs cannot establish a shared identity.
    const key = shop.shopKey ? `${platform}:${shop.shopKey}` : `unidentified:${item.id}`;
    if (!groups.has(key)) groups.set(key, { key, platform, shop, identified: Boolean(shop.shopKey), items: [] });
    groups.get(key).items.push(item);
  }
  return [...groups.values()];
}

export function orderDisplayCounts(order) {
  const items = order.items || [];
  const shops = new Set(items.map((item) => productPresentation(item).shopKey).filter(Boolean));
  return { products: groupsByProduct(order).length, rows: items.length, quantity: order.quantity ?? items.reduce((sum, item) => sum + Number(item.quantity || 0), 0), shops: shops.size,
    shopsComplete: items.length > 0 && items.every((item) => productPresentation(item).shopKey) };
}

export function groupRecordedTotals(items, order) {
  const amounts = items.map((item) => cnyUnits(itemSubtotal(item)));
  const total = amounts.every((amount) => amount != null) ? amounts.reduce((sum, amount) => sum + amount, 0n) : null;
  // Sum saved VND subtotals only. Do not reprice at today's rate or derive them
  // from a portion of the order total. Missing rows keep the total unknown.
  const vndKnown = Number(order.exchange_rate) > 0 && items.every((item) => itemSubtotal(item) != null && item.subtotal_vnd != null && Number.isSafeInteger(Number(item.subtotal_vnd)));
  const vnd = vndKnown ? items.reduce((sum, item) => sum + BigInt(Number(item.subtotal_vnd)), 0n) : null;
  return { cny: total == null ? 'Chưa đủ dữ liệu giá' : formatCny(total), vnd: vnd == null ? null : `${new Intl.NumberFormat('vi-VN').format(vnd)} VND`, quantity: items.reduce((sum, item) => sum + Number(item.quantity || 0), 0) };
}
