type ReceiptPayload = {
  amount: number; payment_method: string; bank_name?: string;
  bank_transaction_code?: string; received_at?: string; note?: string; proof_image_path?: string;
};
export type ManualReceiptIntent = { idempotency_key: string } & ReceiptPayload;

// Persist before sending: a lost response or a page reload must never turn a
// retry into a second receipt. Removal is allowed only after confirmed success.
export function receiptIntent(voucherId: string, payload: ReceiptPayload): ManualReceiptIntent {
  const storageKey = `manual-receipt:${voucherId}`;
  const stored = sessionStorage.getItem(storageKey);
  if (stored) return JSON.parse(stored) as ManualReceiptIntent;
  const intent = { ...payload, idempotency_key: crypto.randomUUID() };
  sessionStorage.setItem(storageKey, JSON.stringify(intent));
  return intent;
}

export function pendingReceipt(voucherId: string): boolean {
  return sessionStorage.getItem(`manual-receipt:${voucherId}`) !== null;
}

export function readReceipt(voucherId: string): ManualReceiptIntent | null {
  const value = sessionStorage.getItem(`manual-receipt:${voucherId}`);
  return value ? JSON.parse(value) as ManualReceiptIntent : null;
}

export function completeReceipt(voucherId: string): void {
  sessionStorage.removeItem(`manual-receipt:${voucherId}`);
}
