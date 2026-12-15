import { beforeEach, expect, test } from "vitest";
import { completeReceipt, pendingReceipt, receiptIntent } from "../src/pages/payment-vouchers/manualReceiptIntent";

beforeEach(() => sessionStorage.clear());
const payload = { amount: 200000, payment_method: "cash", note: "QA TEST cash receipt" };
test("a timeout retry retains the original key and frozen payload", () => {
  const first = receiptIntent("qa", payload);
  expect(receiptIntent("qa", { ...payload, amount: 344000 })).toEqual(first);
  expect(pendingReceipt("qa")).toBe(true);
});
test("a completed receipt permits a new independent payment with the same amount", () => {
  const first = receiptIntent("qa", payload);
  completeReceipt("qa");
  expect(pendingReceipt("qa")).toBe(false);
  const second = receiptIntent("qa", payload);
  expect(second.amount).toBe(first.amount);
  expect(second.idempotency_key).not.toBe(first.idempotency_key);
});
test("pending receipts survive module recreation and remain isolated by voucher", () => {
  const first = receiptIntent("qa", payload);
  expect(JSON.parse(sessionStorage.getItem("manual-receipt:qa")!)).toEqual(first);
  expect(receiptIntent("other", payload).idempotency_key).not.toBe(first.idempotency_key);
});
