import type { OrderItem } from "../../../shared/types";
import type { TaobaoPurchase } from "./TaobaoPurchaseConfirmationModal";

export type PurchaseDraftLine = { order_item_id: string; quantity: number };
export type PurchaseDraft = { items: PurchaseDraftLine[] };

export type ShippingStatus = "pending" | "free" | "confirmed";
export type DraftShipping = { status: ShippingStatus; amount: string; refund?: string; reason: string };
export type DraftEvidence = { key: string; file: File; type: string };
export const evidenceTypes = [
  { value: "purchase_confirmation", label: "Xác nhận đơn mua" },
  { value: "shipping_fee", label: "Minh chứng phí ship" },
  { value: "payment_confirmation", label: "Xác nhận thanh toán" },
  { value: "tracking", label: "Minh chứng vận đơn" },
];
export const imageTypes = "image/jpeg,image/png,image/webp";

export function validateDraftEvidence(files: File[], existingCount: number, remainingUploadSlots: number): string | null {
  for (const file of files) {
    if (!imageTypes.split(",").includes(file.type) && (file.type || !/\.(jpe?g|png|webp)$/i.test(file.name))) {
      return `${file.name} có định dạng không hỗ trợ. Hãy chọn ảnh JPG, JPEG, PNG hoặc WEBP.`;
    }
    if (file.size === 0) return `${file.name} là tệp rỗng. Hãy chọn lại ảnh.`;
    if (file.size > 10 * 1024 * 1024) return `${file.name} vượt quá 10 MB/ảnh.`;
  }
  if (existingCount + files.length > 12) return "Mỗi đơn mua lưu tối đa 12 ảnh, tính cả ảnh đã lưu.";
  if (files.length > remainingUploadSlots) {
    return `Lần gửi này chỉ còn chỗ cho ${remainingUploadSlots} ảnh. Hãy giảm số ảnh trước khi gửi.`;
  }
  return null;
}

export const cnyCents = (value: string | number) => Math.round(Number(value || 0) * 100);

export const feeInput = (purchase: TaobaoPurchase): DraftShipping => purchase.draftShipping ?? {
  status: purchase.china_shipping_status ?? "pending", amount: purchase.china_shipping_cny ?? "",
  refund: purchase.china_shipping_refund_cny ?? "", reason: "",
};

export function purchaseShippingChange(purchase: TaobaoPurchase) {
  const fee = feeInput(purchase);
  const refund = fee.refund ?? purchase.china_shipping_refund_cny ?? "";
  const originalStatus = purchase.china_shipping_status ?? "pending";
  if (fee.status === originalStatus && (fee.status !== "confirmed" || (cnyCents(fee.amount) === cnyCents(purchase.china_shipping_cny ?? "")
    && cnyCents(refund) === cnyCents(purchase.china_shipping_refund_cny ?? "")))) {
    return undefined;
  }
  return {
    status: fee.status,
    amount_cny: fee.status === "confirmed" ? fee.amount.trim() : null,
    refund_cny: fee.status === "confirmed" ? refund.trim() || "0" : "0",
    reason: purchase.id ? fee.reason.trim() : "Ghi nhận phí khi lưu đơn mua.",
    version: purchase.china_shipping_version ?? null,
  };
}

export function purchaseMutationRows(purchases: TaobaoPurchase[]) {
  return purchases.map((purchase) => ({
    id: purchase.id,
    platform: purchase.platform,
    external_order_code: purchase.external_order_code.trim(),
    shop_id: purchase.shop_id || null,
    shop_name: purchase.shop_name || null,
    purchased_at: purchase.purchased_at || null,
    note: purchase.note?.trim() || null,
    shop_exception_reason: purchase.shop_exception_reason?.trim() || null,
    items: purchase.items.filter((line) => line.quantity > 0).map((line) => ({ order_item_id: line.order_item_id, quantity: line.quantity })),
  }));
}

export function purchaseMultipart(purchases: TaobaoPurchase[], confirm: boolean, requestId: string, confirmPurchaseCode?: string): FormData {
  const form = new FormData();
  form.set("request_id", requestId);
  form.set("confirm", confirm ? "1" : "0");
  if (confirmPurchaseCode) form.set("confirm_purchase_code", confirmPurchaseCode);
  form.set("purchases_json", JSON.stringify(purchaseMutationRows(purchases).map((row, index) => ({
    ...row,
    shipping: purchaseShippingChange(purchases[index]),
    evidence_types: (purchases[index].draftImages ?? []).map(({ type }) => type),
  }))));
  purchases.forEach((purchase, index) => purchase.draftImages?.forEach(({ file }, fileIndex) => {
    form.append(`images[${index}][${fileIndex}]`, file);
  }));
  return form;
}

export function purchaseDraftCost(purchase: TaobaoPurchase, orderItems: ReadonlyMap<string, OrderItem>) {
  const goods = purchase.items.reduce((total, line) => total + cnyCents(orderItems.get(String(line.order_item_id))?.price_cny ?? 0) * line.quantity, 0);
  const fee = feeInput(purchase);
  const refund = fee.refund ?? purchase.china_shipping_refund_cny ?? "";
  const refundCents = cnyCents(refund);
  const feeCents = cnyCents(fee.amount);
  const net = fee.status === "free" ? 0 : fee.status === "confirmed" && /^\d{1,10}(?:\.\d{1,2})?$/.test(fee.amount.trim())
    && (!refund.trim() || /^\d{1,10}(?:\.\d{1,2})?$/.test(refund.trim()))
    && feeCents > 0 && feeCents >= refundCents ? feeCents - refundCents : null;
  return { goods, net };
}

export function allocationByItem(purchases: PurchaseDraft[]) {
  const totals = new Map<string, number>();
  purchases.forEach((purchase) => purchase.items.forEach((line) => {
    const itemId = String(line.order_item_id);
    totals.set(itemId, (totals.get(itemId) ?? 0) + Math.max(0, Number(line.quantity) || 0));
  }));
  return totals;
}

export function allocationOutsidePurchase(purchases: PurchaseDraft[], purchaseIndex: number, itemId: string) {
  return purchases.reduce((total, purchase, index) => index === purchaseIndex
    ? total
    : total + (purchase.items.find((line) => String(line.order_item_id) === String(itemId))?.quantity ?? 0), 0);
}

export function availableQuantity(item: OrderItem, purchases: PurchaseDraft[], purchaseIndex?: number) {
  const allocated = purchaseIndex === undefined
    ? allocationByItem(purchases).get(String(item.id)) ?? 0
    : allocationOutsidePurchase(purchases, purchaseIndex, item.id);
  return Math.max(0, Number(item.quantity) - allocated);
}

export function selectableItems(items: OrderItem[], purchases: PurchaseDraft[], purchaseIndex: number) {
  const selected = new Set(purchases[purchaseIndex]?.items.map((line) => String(line.order_item_id)) ?? []);
  return items.filter((item) => !selected.has(String(item.id)) && availableQuantity(item, purchases) > 0);
}

export function purchaseDraftTotals(items: OrderItem[], purchases: PurchaseDraft[]) {
  const purchasedByItem = allocationByItem(purchases);
  const ordered = items.reduce((sum, item) => sum + Number(item.quantity), 0);
  const bought = [...purchasedByItem.values()].reduce((sum, value) => sum + value, 0);
  return { ordered, bought, remaining: Math.max(0, ordered - bought), purchasedByItem };
}
