import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { __testing, addItem, deleteDraft, getCart, getDrafts, getOrCreateSubmission, getTotals, removeSubmittedSnapshot, restoreDraftToCart, saveDraft, updateItem } from "./customerLocalCart.js";

const item = (patch = {}) => ({ product_url: "https://item.taobao.com/item.htm?id=1", platform: "Taobao", title: "Áo", sku_id: "red-m", selected_attributes: { color: "Đỏ", size: "M" }, quantity: 1, reference_price_cny: 12.5, product_note: "Kiểm hàng", ...patch });

describe("customer local cart", () => {
  beforeEach(() => localStorage.clear());
  afterEach(() => vi.useRealTimers());

  it('allows quantity/note edits but locks source fields in extension cart rows', () => {
    const saved = addItem(11, item({ reference_price_source: 'extension' })).item;
    updateItem(11, saved.local_item_id, { reference_price_cny: 0.01, title: 'Forged', sku_id: 'forged',
      reference_price_source: 'customer', selected_attributes: {}, quantity: 3, product_note: 'Customer note' });
    expect(getCart(11).items[0]).toMatchObject({ reference_price_cny: 12.5, reference_price_source: 'extension', title: 'Áo', sku_id: 'red-m', quantity: 3, product_note: 'Customer note' });
  });

  it('does not turn localStorage claims into official financial authority', () => {
    addItem(11, item({ reference_price_source: 'extension' }));
    const key = 'viettrung:customer-cart:v1:11';
    const forged = JSON.parse(localStorage.getItem(key));
    Object.assign(forged.items[0], { reference_price_cny: 0.01, price_authority: 'staff_confirmed', price_verified: true });
    localStorage.setItem(key, JSON.stringify(forged));
    const row = getCart(11).items[0];
    expect(row.reference_price_cny).toBe(0.01); // Still only a client claim; the API tests enforce the trust boundary.
    expect(row).not.toHaveProperty('price_authority');
    expect(row).not.toHaveProperty('price_verified');
  });

  it("isolates carts by customer and survives a new read", () => {
    addItem(11, item());
    addItem(12, item({ title: "Khác", product_url: "https://detail.1688.com/offer/2.html" }));
    expect(getCart(11).items.map((entry) => entry.title)).toEqual(["Áo"]);
    expect(getCart(12).items.map((entry) => entry.title)).toEqual(["Khác"]);
  });

  it("keeps different SKUs separate and merges an identical SKU and note", () => {
    addItem(11, item());
    addItem(11, item({ quantity: 2 }));
    addItem(11, item({ sku_id: "blue-m", selected_attributes: { color: "Xanh", size: "M" }, quantity: 3 }));
    expect(getCart(11).items).toHaveLength(2);
    expect(getCart(11).items.map((entry) => entry.quantity)).toEqual([3, 3]);
  });

  it("preserves a null price and calculates only known totals", () => {
    addItem(11, item());
    addItem(11, item({ product_url: "https://item.taobao.com/item.htm?id=2", sku_id: null, selected_attributes: {}, reference_price_cny: null }));
    expect(getCart(11).items[1].reference_price_cny).toBeNull();
    expect(getTotals(getCart(11).items)).toMatchObject({ itemCount: 2, totalQuantity: 2, knownTotalCny: 12.5, unknownPriceCount: 1 });
  });

  it("updates quantity and note and safely handles broken storage", () => {
    const added = addItem(11, item()).item;
    updateItem(11, added.local_item_id, { quantity: 4, product_note: "Ghi chú mới" });
    expect(getCart(11).items[0]).toMatchObject({ quantity: 4, product_note: "Ghi chú mới" });
    localStorage.setItem(`${__testing.CART_PREFIX}11`, "{broken");
    expect(getCart(11).items).toEqual([]);
  });

  it("keeps the attempt key when only the cross-border option changes", () => {
    addItem(11, item());
    const snapshot = getCart(11).items;
    const checkout = { delivery_method: "delivery", collection_method: "prepaid", cross_border_service_id: 2, cross_border_route_id: 5 };
    const first = getOrCreateSubmission(11, snapshot, "", checkout);
    const revised = getOrCreateSubmission(11, snapshot, "", { ...checkout, cross_border_service_id: 3 });
    expect(revised.signature).not.toBe(first.signature);
    expect(revised.idempotency_key).toBe(first.idempotency_key);
  });

  it("keeps items changed or added while a submitted snapshot is in flight", () => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date("2026-11-30T12:00:00Z"));
    const first = addItem(11, item()).item;
    const unchanged = addItem(11, item({ product_url: "https://item.taobao.com/item.htm?id=2" })).item;
    const snapshot = getCart(11).items.map((entry) => ({ ...entry }));
    const submission = getOrCreateSubmission(11, snapshot, "note");
    expect(getOrCreateSubmission(11, snapshot, "note").idempotency_key).toBe(submission.idempotency_key);
    updateItem(11, first.local_item_id, { product_note: "Ghi chú mới" });
    const updatedSubmission = getOrCreateSubmission(11, getCart(11).items, "note");
    expect(updatedSubmission.idempotency_key).not.toBe(submission.idempotency_key);
    addItem(11, item({ product_url: "https://item.taobao.com/item.htm?id=9", sku_id: "new" }));
    removeSubmittedSnapshot(11, snapshot, submission.idempotency_key);
    expect(getCart(11).items).toMatchObject([
      { local_item_id: first.local_item_id, product_note: "Ghi chú mới", updated_at: first.updated_at },
      { sku_id: "new" },
    ]);
    expect(getCart(11).items.some((entry) => entry.local_item_id === unchanged.local_item_id)).toBe(false);
    expect(JSON.parse(localStorage.getItem(`${__testing.SUBMISSION_PREFIX}11`)).idempotency_key).toBe(updatedSubmission.idempotency_key);
  });

  it("reuses legacy submission keys and keeps an edited legacy row", () => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date("2026-11-30T12:00:00Z"));
    const stored = addItem(11, item()).document;
    const { revision, ...legacyRow } = stored.items[0];
    expect(revision).toBeDefined();
    const legacyDocument = { ...stored, items: [legacyRow] };
    localStorage.setItem(`${__testing.CART_PREFIX}11`, JSON.stringify(legacyDocument));
    const oldSignature = JSON.stringify([
      JSON.stringify({ note: "", items: [[legacyRow.local_item_id, legacyRow.updated_at, legacyRow.quantity]] }),
      null,
    ]);
    localStorage.setItem(`${__testing.SUBMISSION_PREFIX}11`, JSON.stringify({ signature: oldSignature, idempotency_key: "previous-submission" }));

    const snapshot = getCart(11).items;
    expect(getOrCreateSubmission(11, snapshot, "").idempotency_key).toBe("previous-submission");
    updateItem(11, legacyRow.local_item_id, { quantity: 5 });
    removeSubmittedSnapshot(11, snapshot, "previous-submission");
    expect(getCart(11).items).toMatchObject([{ quantity: 5 }]);

    localStorage.setItem(`${__testing.CART_PREFIX}11`, JSON.stringify(legacyDocument));
    removeSubmittedSnapshot(11, snapshot, "previous-submission");
    expect(getCart(11).items).toEqual([]);
  });

  it("reuses pending metadata across reads/tabs but starts a new submission after confirmed cleanup", () => {
    addItem(11, item());
    const snapshotA = getCart(11).items.map((entry) => ({ ...entry }));
    const submissionA = getOrCreateSubmission(11, snapshotA, "note A");

    expect(getOrCreateSubmission(11, getCart(11).items, "note A").idempotency_key).toBe(submissionA.idempotency_key);
    removeSubmittedSnapshot(11, snapshotA, submissionA.idempotency_key);
    expect(localStorage.getItem(`${__testing.SUBMISSION_PREFIX}11`)).toBeNull();

    addItem(11, item({ product_url: "https://item.taobao.com/item.htm?id=next", sku_id: "next-sku" }));
    const submissionB = getOrCreateSubmission(11, getCart(11).items, "note B");
    expect(submissionB.idempotency_key).not.toBe(submissionA.idempotency_key);
    expect(getOrCreateSubmission(11, getCart(11).items, "note B").idempotency_key).toBe(submissionB.idempotency_key);
  });

  it("removes only submitted selected items and preserves unselected cart rows", () => {
    addItem(11, item());
    addItem(11, item({ product_url: "https://item.taobao.com/item.htm?id=2", sku_id: "blue-l" }));
    const snapshot = [getCart(11).items[0]];
    const submission = getOrCreateSubmission(11, snapshot, "");
    removeSubmittedSnapshot(11, snapshot, submission.idempotency_key);
    expect(getCart(11).items).toHaveLength(1);
    expect(getCart(11).items[0].sku_id).toBe("blue-l");
  });

  it("saves isolated draft snapshots, restores by merging and deletes without changing the cart", () => {
    addItem(11, item());
    const draft = saveDraft(11, getCart(11).items, "Gom đơn", "Nháp áo");
    expect(getDrafts(11)[0]).toMatchObject({ draft_id: draft.draft_id, title: "Nháp áo", request_note: "Gom đơn" });
    addItem(11, item({ product_url: "https://item.taobao.com/item.htm?id=2", sku_id: "other" }));
    restoreDraftToCart(11, draft.draft_id);
    expect(getCart(11).items).toHaveLength(2);
    expect(getCart(11).items[0].quantity).toBe(2);
    deleteDraft(11, draft.draft_id);
    expect(getDrafts(11)).toEqual([]);
    expect(getCart(11).items).toHaveLength(2);
  });

  it("reports blocked storage writes", () => {
    vi.spyOn(Storage.prototype, "setItem").mockImplementationOnce(() => { throw new DOMException("full", "QuotaExceededError"); });
    expect(() => addItem(11, item())).toThrow("Không thể lưu giỏ hàng");
  });
});

it("preserves the extension shop URL through local snapshots, edits and reloads", () => {
 localStorage.clear(); const added=addItem(11,item({seller_url:"https://shop123.taobao.com/",shop_name:"Shop A"})).item;
 expect(getCart(11).items[0].seller_url).toBe("https://shop123.taobao.com/");
 updateItem(11,added.local_item_id,{quantity:2});expect(getCart(11).items[0].seller_url).toBe("https://shop123.taobao.com/");
});

it("retains structured product-bound shop metadata in the cart without inventing identity",()=>{
 localStorage.clear();const profile={platform:'taobao',product_id:'1',product_url:'https://item.taobao.com/item.htm?id=1',shop_id:'229132718',shop_url:'https://shop229132718.world.taobao.com/',seller_id:'other',collected_at:'2026-12-01T00:00:00Z',collection_source:'customer_extension',verification_status:'identified'};
 const added=addItem(11,item({shop_source:profile})).item;updateItem(11,added.local_item_id,{quantity:2});expect(getCart(11).items[0].shop_source).toEqual(profile);
});
