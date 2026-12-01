export type TrackingDraft = {
  local_id: string; id?: string; tracking_number: string; carrier?: string | null;
  dispatched_at?: string | null; note?: string | null;
  taobao_purchase_order_ids?: string[]; expected_taobao_purchase_order_ids?: string[];
  dirty?: boolean;
};

type PurchaseLimit = {
  id?: string; status?: string; domestic_receipt_remaining?: number | null;
  domestic_tracking_quota?: { sku_count: number; tracking_count: number; remaining: number; over_limit: boolean };
};

export function purchaseTrackingCount(id: string | undefined, drafts: TrackingDraft[], exceptKey?: string) {
  return drafts.filter((draft) => draft.local_id !== exceptKey && draft.taobao_purchase_order_ids?.includes(String(id))).length;
}

export function purchaseTrackingRemaining(purchase: PurchaseLimit, drafts: TrackingDraft[], exceptKey?: string) {
  if (purchase.status !== "confirmed" || !purchase.id || !purchase.domestic_tracking_quota) return 0;
  if (purchase.domestic_receipt_remaining === 0) return 0;
  return Math.max(0, purchase.domestic_tracking_quota.sku_count - purchaseTrackingCount(purchase.id, drafts, exceptKey));
}

export function canAddTracking(purchases: PurchaseLimit[], drafts: TrackingDraft[]) {
  // Complete the current blank card before adding another one.
  return !drafts.some((draft) => !draft.id && !draft.taobao_purchase_order_ids?.length)
    && purchases.some((purchase) => purchaseTrackingRemaining(purchase, drafts) > 0);
}
