import type { OrderItem } from "../../../shared/types";
import type { TaobaoPurchase } from "./TaobaoPurchaseConfirmationModal";
import { availableQuantity, allocationOutsidePurchase } from "./taobaoPurchaseDraft.ts";
import { itemPlatform, itemShopId, purchaseItemSelectionError, shopItemName } from "./taobaoPurchaseShop.ts";

export type PickerFilter = "all" | "available" | "exhausted";
export const pickerPageSize = 10;
export const clonePickerPurchase = (purchase: TaobaoPurchase): TaobaoPurchase => ({ ...purchase, items: purchase.items.map((line) => ({ ...line })) });
export const productVariant = (item: OrderItem) => {
  const dimensions = [item.size, item.color].filter(Boolean).join(" / ");
  if (dimensions) return dimensions;
  const note = item.note ?? "";
  const variant = /^(?:Phân loại|Thuộc tính):\s*([^\r\n]+)/mu.exec(note)?.[1]?.trim();
  if (variant) return variant;
  // Source provenance belongs to the source profile, not the SKU display label.
  return note.split(/\r?\n/).filter((line) => !/^(?:Shop URL nguồn:|SKU nguồn:|\[VT-SHOP-SOURCE:)/u.test(line.trim())).join(" · ").trim() || "Chưa có phân loại";
};
export function productSourceReference(item: OrderItem) {
  let productId: string | undefined; let sku: string | undefined;
  try {
    if (itemPlatform(item)) {
      const url = new URL(item.product_link!);
      productId = url.searchParams.get("id") ?? /\/offer\/(\d+)\.html/.exec(url.pathname)?.[1];
      sku = url.searchParams.get("skuId") ?? url.searchParams.get("sku_id") ?? undefined;
    }
  } catch { /* Display-only source reference; never a shop identity. */ }
  sku ??= /SKU nguồn:\s*([^\r\n]+)/.exec(item.note ?? "")?.[1]?.trim();
  return { productId, sku };
}
const searchable = (value: string) => value.normalize("NFKD").replace(/\p{M}/gu, "").replace(/đ/g, "d").replace(/Đ/g, "D").toLocaleLowerCase();

export function filterPickerProducts(items: OrderItem[], selection: TaobaoPurchase, cards: TaobaoPurchase[], cardIndex: number, query: string, filter: PickerFilter, platform = "all"): OrderItem[] {
  const needle = searchable(query.trim());
  return items.filter((item) => {
    if (platform !== "all" && itemPlatform(item) !== platform) return false;
    const max = availableQuantity(item, cards, cardIndex);
    if (filter === "exhausted" && max > 0) return false;
    if (filter === "available" && (max === 0 || purchaseItemSelectionError(selection, item, items))) return false;
    return !needle || searchable([item.id, item.product_name, item.product_link, productVariant(item), shopItemName(item), itemShopId(item), itemPlatform(item)].filter(Boolean).join(" ")).includes(needle);
  });
}

export function togglePickerProduct(selection: TaobaoPurchase, original: TaobaoPurchase, item: OrderItem, checked: boolean, items: OrderItem[], cards: TaobaoPurchase[], cardIndex: number): { selection: TaobaoPurchase; error?: string } {
  if (!checked) {
    const next = { ...selection, items: selection.items.filter((line) => String(line.order_item_id) !== String(item.id)) };
    if (!next.items.length && !selection.id && selection.status !== "confirmed" && selection.shop_exception_reason == null) {
      if (selection.shopSelectionSource === "product") { next.shop_id = null; next.shop_name = null; next.shopSelectionSource = undefined; }
      if (selection.platformSelectionSource === "product") { next.platform = undefined; next.platformSelectionSource = undefined; }
    }
    if (!next.items.length && original.shopSelectionSource !== "product" && original.shop_id) {
      next.shop_id = original.shop_id; next.shop_name = original.shop_name;
    }
    return { selection: next };
  }
  const reason = purchaseItemSelectionError(selection, item, items);
  if (reason) return { selection, error: reason };
  if (availableQuantity(item, cards, cardIndex) < 1) return { selection, error: "Sản phẩm không còn số lượng có thể phân bổ." };
  if (selection.items.some((line) => String(line.order_item_id) === String(item.id))) return { selection };
  const next = { ...selection, items: [...selection.items, { order_item_id: String(item.id), quantity: 1, order_item: item }] };
  if (!next.shop_id && itemShopId(item)) { next.shop_id = itemShopId(item); next.shop_name = shopItemName(item); next.shopSelectionSource = "product"; }
  if (!next.platform && itemPlatform(item)) { next.platform = itemPlatform(item); next.platformSelectionSource = "product"; }
  return { selection: next };
}

export function validatePickerSelection(selection: TaobaoPurchase, items: OrderItem[], cards: TaobaoPurchase[], cardIndex: number): Record<string, string> {
  const errors: Record<string, string> = {};
  const seen = new Set<string>();
  for (const line of selection.items) {
    const id = String(line.order_item_id);
    const source = items.find((item) => String(item.id) === id);
    if (!source) { errors[id] = "Sản phẩm không còn trong đơn. Hãy mở lại danh sách."; continue; }
    const max = Math.max(0, source.quantity - allocationOutsidePurchase(cards, cardIndex, id));
    if (seen.has(id)) errors[id] = "Sản phẩm được chọn trùng trong đơn mua.";
    else if (!Number.isInteger(line.quantity) || line.quantity < 1 || line.quantity > max) errors[id] = `Số lượng mua phải từ 1 đến ${max}.`;
    else {
      const reason = purchaseItemSelectionError(selection, source, items);
      if (reason) errors[id] = reason;
    }
    seen.add(id);
  }
  return errors;
}
