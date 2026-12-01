import type { OrderItem } from "../../../shared/types";
import type { TaobaoPurchase } from "./TaobaoPurchaseConfirmationModal";

export const differentShopMessage = 'Sản phẩm thuộc shop khác. Vui lòng tạo đơn mua riêng.';

export function itemPlatform(item: OrderItem): string | undefined {
  try {
    const host = new URL(item.product_link || "").hostname.toLowerCase();
    if (host === "1688.com" || host.endsWith(".1688.com")) return "1688";
    if (["taobao.com", "tmall.com"].some((domain) => host === domain || host.endsWith(`.${domain}`))) return "taobao";
  } catch { /* Unknown links require verification, never infer from the display name. */ }
}

export function itemShopId(item: OrderItem): string | undefined {
  if (item.shop_source?.verification_status === "conflict") return undefined;
  if (item.shop_source?.shop_id) {
    if (item.shop_id?.trim() && item.shop_id.trim() !== item.shop_source.shop_id) return undefined;
    const fromUrl = itemShopId({ ...item, shop_source: null, shop_id: null, shop_name: null });
    if (fromUrl && fromUrl !== item.shop_source.shop_id) return undefined;
    return item.shop_source.shop_id;
  }
  if (item.shop_id?.trim()) return item.shop_id.trim();
  for (const value of [item.seller, item.shop_name]) {
    try {
      const host = new URL(value || "").hostname.toLowerCase();
      const numericShop = /^shop(\d+)\.(?:taobao\.com|world\.taobao\.com|tmall\.com)$/.exec(host);
      if (numericShop) return numericShop[1];
      if (/^[a-z0-9-]+\.1688\.com$/.test(host) && !["detail", "www", "m", "s", "login", "passport", "work", "trade", "member", "offer", "open", "buyer", "seller"].includes(host.split(".")[0])) return `url:${host}`;
    } catch { /* A shop name alone is not an identity. */ }
  }
}

export const cleanShopName = (value: string) => value.trim().replace(/\s*(?:\d+(?:\.\d+)?\s*(?:好评率|综合评分|评分)|好评率|平均\s*\d+\s*(?:小时|天)).*$/u, "").trim() || value.trim();
export const shopItemName = (item: OrderItem) => cleanShopName(String(item.shop_name || item.seller || item.shop_id || "Chưa có tên shop"));
export const shopGroupKey = (item: OrderItem) => itemPlatform(item) && itemShopId(item)
  ? `${itemPlatform(item)}:${itemShopId(item)}` : `unverified:${item.id}`;

export function purchaseMatchesItem(purchase: TaobaoPurchase, item: OrderItem): boolean {
  return Boolean(itemShopId(item) && itemPlatform(item) && purchase.shop_id === itemShopId(item) && purchase.platform === itemPlatform(item));
}

export function purchaseSourceMatchesItem(purchase: TaobaoPurchase, item: OrderItem, items: OrderItem[]): boolean {
  const first = items.find((source) => String(source.id) === String(purchase.items[0]?.order_item_id));
  return first ? Boolean(itemShopId(item) && itemPlatform(item) && shopGroupKey(first) === shopGroupKey(item)) : purchaseMatchesItem(purchase, item);
}

// Visibility/selection is separate from the stricter identity check at submission.
// Missing identities remain selectable, but can never pass purchaseShopError.
export function purchaseItemSelectionError(purchase: TaobaoPurchase, candidate: OrderItem, items: OrderItem[]): string | null {
  const platform = itemPlatform(candidate);
  if (platform && purchase.platform && platform !== purchase.platform) return 'Sản phẩm khác nền tảng. Vui lòng tạo đơn mua riêng.';
  const sources = [...purchase.items.map((line) => items.find((item) => String(item.id) === String(line.order_item_id))), candidate].filter((item): item is OrderItem => Boolean(item));
  const knownShops = new Set(sources.filter((item) => itemShopId(item) && itemPlatform(item)).map(shopGroupKey));
  if (knownShops.size > 1) return differentShopMessage;
  if (itemShopId(candidate) && purchase.shop_id && itemShopId(candidate) !== purchase.shop_id && purchase.shop_exception_reason == null) return differentShopMessage;
  return null;
}

export type PurchaseFieldErrors = Partial<Record<'code' | 'platform' | 'shop' | 'purchasedAt' | 'items' | 'shipping' | 'evidence' | 'server', string>>;

export function validatePurchaseFields(purchase: TaobaoPurchase, cards: TaobaoPurchase[], items: OrderItem[]): PurchaseFieldErrors {
  const errors: PurchaseFieldErrors = {};
  const code = purchase.external_order_code.trim();
  if (!code) errors.code = 'Nhập mã đơn Taobao/1688.';
  else if (cards.some((other) => other !== purchase && other.external_order_code.trim().toLowerCase() === code.toLowerCase())) errors.code = 'Mã đơn mua đã được dùng ở đơn mua khác.';
  if (!purchase.platform) errors.platform = 'Chọn nền tảng mua.';
  if (!purchase.shop_id?.trim()) errors.shop = 'Cần định danh shop đáng tin cậy. Kiểm tra nguồn sản phẩm và shop thực tế trước khi xác nhận.';
  if (!purchase.purchased_at) errors.purchasedAt = 'Chọn thời điểm đặt mua.';
  if (!purchase.items.length) errors.items = 'Chọn ít nhất một sản phẩm đã mua.';
  else if (!errors.shop && !errors.platform) {
    const reason = purchaseShopError(purchase, items);
    if (reason) errors.shop = reason;
  }
  for (const line of purchase.items) {
    const source = items.find((item) => String(item.id) === String(line.order_item_id));
    const outside = cards.filter((other) => other !== purchase).reduce((sum, other) => sum + other.items.filter((entry) => String(entry.order_item_id) === String(line.order_item_id)).reduce((n, entry) => n + entry.quantity, 0), 0);
    if (!source || !Number.isInteger(line.quantity) || line.quantity < 1 || outside + line.quantity > source.quantity) errors.items = 'Số lượng mua phải là số nguyên dương và không vượt phần còn được phân bổ.';
  }
  return errors;
}

export function purchaseShopError(purchase: TaobaoPurchase, items: OrderItem[]): string | null {
  const sources = purchase.items.map((line) => items.find((item) => String(item.id) === String(line.order_item_id)));
  if (sources.some((source) => !source || !itemShopId(source) || !itemPlatform(source)) || !purchase.shop_id?.trim()) return 'Chưa xác minh được định danh shop hoặc nền tảng. Vui lòng kiểm tra thông tin sản phẩm trước khi lưu/xác nhận.';
  const groups = new Set(sources.map((source) => shopGroupKey(source!)));
  if (groups.size > 1) return differentShopMessage;
  if (sources.some((source) => itemPlatform(source!) !== purchase.platform)) return 'Sản phẩm khác nền tảng. Vui lòng tạo đơn mua riêng.';
  if (sources.some((source) => !purchaseMatchesItem(purchase, source!)) && !purchase.shop_exception_reason?.trim()) return 'Shop thay thế cần mã shop thực tế và lý do có audit. Không được gộp nhiều shop nguồn.';
  return null;
}

export type PendingPurchaseCards = { cards: TaobaoPurchase[]; removedIds: string[] };

export function initializePurchaseCards(saved: TaobaoPurchase[], createEmpty: () => TaobaoPurchase, pending?: PendingPurchaseCards): TaobaoPurchase[] {
  const cards = restorePurchaseCards(saved, pending);
  return !saved.length && !pending ? [createEmpty()] : cards;
}

export function restorePurchaseCards(saved: TaobaoPurchase[], pending?: PendingPurchaseCards): TaobaoPurchase[] {
  const result = saved.filter((purchase) => !pending?.removedIds.includes(String(purchase.id)))
    .map((purchase) => ({ ...purchase, items: purchase.items.map((line) => ({ ...line })) }));
  for (const local of pending?.cards ?? []) {
    const copy = { ...local, items: local.items.map((line) => ({ ...line })) };
    const index = result.findIndex((purchase) => local.id && purchase.id === local.id);
    if (index >= 0) result[index] = copy;
    else result.push(copy);
  }
  return result;
}

// Display suggestions never participate in the stable-identity comparison.
export function purchaseSourceSummary(purchase: TaobaoPurchase, items: OrderItem[]) {
  const sources = purchase.items.flatMap((line) => {
    const item = items.find((source) => String(source.id) === String(line.order_item_id)) ?? line.order_item;
    return item ? [item] : [];
  });
  const unverified = sources.filter((item) => !itemShopId(item) || !itemPlatform(item));
  return { sources, unverified, suggestion: sources.length ? shopItemName(sources[0]) : undefined };
}

export function syncPurchaseSourceShop(purchase: TaobaoPurchase, items: OrderItem[]): TaobaoPurchase {
  if (!purchase.items.length || purchase.status === "confirmed" || purchase.shop_exception_reason != null) return purchase;
  const { sources } = purchaseSourceSummary(purchase, items);
  if (sources.length !== purchase.items.length || sources.some((item) => !itemShopId(item) || !itemPlatform(item))) return purchase;
  if (new Set(sources.map(shopGroupKey)).size !== 1) return purchase;
  const first=sources[0];
  if ((purchase.shop_id && purchase.shop_id !== itemShopId(first)) || (purchase.platform && purchase.platform !== itemPlatform(first))) return purchase;
  return { ...purchase, shop_id: purchase.shop_id || itemShopId(first), shop_name: purchase.shop_name || shopItemName(first), platform: purchase.platform || itemPlatform(first),
    shopSelectionSource: purchase.shop_id ? purchase.shopSelectionSource : "product", platformSelectionSource: purchase.platform ? purchase.platformSelectionSource : "product" };
}
