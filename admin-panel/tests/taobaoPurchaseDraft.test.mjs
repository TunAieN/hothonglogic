import test from "node:test";
import assert from "node:assert/strict";
import {
  allocationOutsidePurchase,
  availableQuantity,
  purchaseDraftCost,
  purchaseDraftTotals,
  purchaseMultipart,
  purchaseShippingChange,
  selectableItems,
  validateDraftEvidence,
} from "../src/pages/orders/components/taobaoPurchaseDraft.ts";

const items = [
  { id: "A", product_name: "Sản phẩm A", quantity: 10 },
  { id: "B", product_name: "Sản phẩm B", quantity: 1 },
];

test("dropdown starts with every unallocated product and hides selected items in the same card", () => {
  const drafts = [{ items: [] }];
  assert.deepEqual(selectableItems(items, drafts, 0).map((item) => item.id), ["A", "B"]);
  drafts[0].items.push({ order_item_id: "A", quantity: 6 });
  assert.deepEqual(selectableItems(items, drafts, 0).map((item) => item.id), ["B"]);
});

test("draft costs distinguish pending, free and a valid paid fee without floating-point drift", () => {
  const price = new Map([["A", { price_cny: 0.29 }]]);
  const base = { items: [{ order_item_id: "A", quantity: 3 }] };
  assert.deepEqual(purchaseDraftCost(base, price), { goods: 87, net: null });
  assert.deepEqual(purchaseDraftCost({ ...base, draftShipping: { status: "free", amount: "" } }, price), { goods: 87, net: 0 });
  assert.deepEqual(purchaseDraftCost({ ...base, draftShipping: { status: "confirmed", amount: "8.00" } }, price), { goods: 87, net: 800 });
  assert.deepEqual(purchaseDraftCost({ ...base, draftShipping: { status: "confirmed", amount: "8.001" } }, price), { goods: 87, net: null });
});

test("a batch of evidence follows the existing format, size, and upload limits", () => {
  const jpeg = new File(["jpeg"], "proof.jpeg", { type: "image/jpeg" });
  const webp = new File(["webp"], "proof.WEBP");
  assert.equal(validateDraftEvidence([jpeg, webp], 10, 2), null);
  assert.match(validateDraftEvidence([jpeg, webp], 11, 2), /tối đa 12 ảnh/);
  assert.match(validateDraftEvidence([jpeg, webp], 10, 1), /chỉ còn chỗ cho 1 ảnh/);
  assert.match(validateDraftEvidence([new File(["svg"], "renamed.png", { type: "image/svg+xml" })], 0, 2), /định dạng không hỗ trợ/);
  assert.match(validateDraftEvidence([new File([""], "empty.png", { type: "image/png" })], 0, 2), /tệp rỗng/);
  assert.match(validateDraftEvidence([new File([new Uint8Array(10 * 1024 * 1024 + 1)], "big.png", { type: "image/png" })], 0, 2), /vượt quá 10 MB/);
});

test("one multipart request maps staged images to each purchase without changing a saved fee", () => {
  const first = { external_order_code: " A ", draftShipping: { status: "confirmed", amount: "8", reason: "" }, items: [],
    draftImages: [{ key: "file-1", file: new File(["first"], "first.png"), type: "purchase_confirmation" }] };
  const second = { id: "42", external_order_code: "B", china_shipping_status: "confirmed", china_shipping_cny: "12.00", items: [],
    draftImages: [{ key: "file-2", file: new File(["second"], "second.png"), type: "shipping_fee" }] };
  const form = purchaseMultipart([first, second], true, "request-key");
  const rows = JSON.parse(form.get("purchases_json"));
  assert.equal(form.get("request_id"), "request-key");
  assert.equal(form.get("confirm"), "1");
  assert.equal(rows[0].external_order_code, "A");
  assert.equal(rows[0].shipping.amount_cny, "8");
  assert.equal(rows[1].id, "42");
  assert.equal(rows[1].shipping, undefined);
  assert.deepEqual(rows[1].evidence_types, ["shipping_fee"]);
  assert.equal(form.get("images[0][0]").name, "first.png");
  assert.equal(form.get("images[1][0]").name, "second.png");
  assert.equal(purchaseShippingChange({ ...second, draftShipping: { status: "confirmed", amount: "12", reason: "" } }), undefined);
  const refund = { ...second, china_shipping_version: "fee-version", draftShipping: { status: "confirmed", amount: "12", refund: "2.50", reason: "Hoàn phí" } };
  assert.equal(purchaseShippingChange(refund).refund_cny, "2.50");
  assert.equal(purchaseShippingChange(refund).version, "fee-version");
  assert.equal(purchaseDraftCost(refund, new Map()).net, 950);
});

test("a partial allocation remains selectable in another purchase with the exact remainder", () => {
  const drafts = [{ items: [{ order_item_id: "A", quantity: 6 }] }, { items: [] }];
  assert.equal(availableQuantity(items[0], drafts), 4);
  assert.deepEqual(selectableItems(items, drafts, 1).map((item) => item.id), ["A", "B"]);
});

test("a fully allocated product disappears from later purchase dropdowns", () => {
  const drafts = [{ items: [{ order_item_id: "A", quantity: 6 }] }, { items: [{ order_item_id: "A", quantity: 4 }] }, { items: [] }];
  assert.equal(availableQuantity(items[0], drafts), 0);
  assert.deepEqual(selectableItems(items, drafts, 2).map((item) => item.id), ["B"]);
});

test("editing a card excludes its own quantity when calculating its maximum", () => {
  const drafts = [{ items: [{ order_item_id: "A", quantity: 6 }] }, { items: [{ order_item_id: "A", quantity: 3 }] }];
  assert.equal(allocationOutsidePurchase(drafts, 1, "A"), 6);
  assert.equal(availableQuantity(items[0], drafts, 1), 4);
});

test("removing or reducing a line immediately restores remaining quantities and progress", () => {
  const drafts = [{ items: [{ order_item_id: "A", quantity: 10 }, { order_item_id: "B", quantity: 1 }] }];
  assert.deepEqual(purchaseDraftTotals(items, drafts), {
    ordered: 11,
    bought: 11,
    remaining: 0,
    purchasedByItem: new Map([["A", 10], ["B", 1]]),
  });
  drafts[0].items = [{ order_item_id: "A", quantity: 5 }];
  const totals = purchaseDraftTotals(items, drafts);
  assert.equal(totals.bought, 5);
  assert.equal(totals.remaining, 6);
  assert.equal(availableQuantity(items[1], drafts), 1);
});
