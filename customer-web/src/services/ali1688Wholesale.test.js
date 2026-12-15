import { beforeEach, expect, it, vi } from 'vitest';
import { cnyUnits, formatCny, quote1688, wholesaleCartPayloads } from './ali1688Wholesale.js';
import { addManyItems, getCart, saveDraft, restoreDraftToCart, clearCart } from './customerLocalCart.js';

const product = { product_link: 'https://detail.1688.com/offer/123.html', product_name: 'Synthetic wholesale test', minimum_quantity: 1, has_variants: true, sku_extraction_complete: true,
  quantity_price_tiers: [{ minimum_quantity: 1, price_cny: 30.99 }, { minimum_quantity: 50, price_cny: 29.99 }, { minimum_quantity: 100, price_cny: 28.99 }] };
const sku = (id, patch = {}) => ({ sku_id: id, label: id, attributes: [{ group_id: 'color', value_id: id, name: '颜色', value: id }], price_cny: null, ...patch });
const rows = [{ key: 'red', sku: sku('red'), quantity: 25 }, { key: 'black', sku: sku('black'), quantity: 25 }];
const policy = { verification_status: 'verified', quantity_basis: 'offer', mixed_sku_allowed: true, applies_to_all_skus: true, source: 'Synthetic explicit supplier policy' };
it('does not apply an offer starting table to SKUs when source SKU scope excludes it', () => {
  const unknown = quote1688({ ...product, quantity_price_policy: { verification_status: 'unverified', quantity_basis: 'unknown', applies_to_all_skus: false } }, rows);
  expect(unknown.total).toBeNull();
  const fixed = quote1688({ ...product, quantity_price_policy: { verification_status: 'verified', quantity_basis: 'sku', applies_to_all_skus: false } }, [{ sku: sku('specific', { price_cny: 8 }), quantity: 2 }]);
  expect(fixed.total).toBe(cnyUnits('16'));
});
beforeEach(() => localStorage.clear());
it('ignores injected manual prices for extension SKUs but keeps truly manual rows separate', () => {
  const automatic = quote1688({ ...product, metadataSource: 'extension' }, [{ key: 'auto', sku: sku('auto', { price_cny: 30.99 }), quantity: 2, manualPrice: '0.01' }]);
  expect(automatic.total).toBe(cnyUnits('61.98'));
  expect(automatic.rows[0].priceStatus).not.toBe('manual');
  const manual = quote1688({ ...product, metadataSource: 'extension' }, [{ key: 'manual', label: 'Customer row', manual: true, quantity: 2, manualPrice: '12.5' }]);
  expect(manual.rows[0].priceStatus).toBe('manual');
  expect(wholesaleCartPayloads({ ...product, metadataSource: 'extension' }, manual)[0].reference_price_source).toBe('customer');
});
it('uses exact decimal arithmetic without truncating cents before summation', () => {
  expect(cnyUnits('30.99') * 3n).toBe(92970000n);
  expect(formatCny(cnyUnits('30.99') * 3n)).toBe('92,97 CNY');
  expect(cnyUnits('30.9999999')).toBeNull();
});
it('estimates per row without treating mixed quantities or conditional discounts as verified', () => {
  const estimated = quote1688(product, rows);
  expect(estimated.total).toBe(cnyUnits('1549.50'));
  expect(estimated.rows.every((row) => row.priceStatus === 'estimated' && row.priceContext.quantity_basis === 'sku_estimate')).toBe(true);
  expect(quote1688({ ...product, quantity_price_policy: { ...policy, mixed_sku_allowed: false } }, rows).total).toBe(cnyUnits('1549.50'));
  const conditional = { ...product, quantity_price_policy: policy, quantity_price_tiers: product.quantity_price_tiers.map((tier) => ({ ...tier, eligibility: 'conditional_unverified' })) };
  expect(quote1688(conditional, rows).rows.every((row) => row.priceStatus === 'estimated')).toBe(true);
});

it('calculates source tier boundaries and fixed per-pair prices with explicit provenance', () => {
  const bag = { ...product, extracted_at: '2026-12-03T13:00:00Z', quantity_price_tiers: [{ minimum_quantity: 1, price_cny: 185 }, { minimum_quantity: 300, maximum_quantity: 499, price_cny: 170 }, { minimum_quantity: 500, price_cny: 155 }] };
  for (const [quantity, price] of [[1,185],[299,185],[300,170],[499,170],[500,155]]) {
    const quote = quote1688(bag, [{ sku: sku('test'), quantity }]);
    expect(quote.total).toBe(cnyUnits(String(price)) * BigInt(quantity));
    expect(quote.rows[0].priceStatus).toBe('estimated');
    expect(quote.rows[0].priceContext.observed_at).toBe(bag.extracted_at);
  }
  const gloves = { ...product, sales_unit: '双', quantity_price_tiers: [] };
  const quote = quote1688(gloves, [{ sku: sku('test-glove', { price_cny: 4 }), quantity: 8 }]);
  expect(quote.total).toBe(cnyUnits('32'));
  expect(quote.rows[0].priceStatus).toBe('verified');
  expect(wholesaleCartPayloads(gloves, quote)[0]).toMatchObject({ sales_unit: '双', reference_price_cny: 4, quantity: 8, price_status: 'verified' });
});
it('applies a verified aggregate rule, SKU thresholds and distinct SKU prices', () => {
  const quote = quote1688({ ...product, quantity_price_policy: policy }, rows);
  expect(quote.totalQuantity).toBe(50);
  expect(quote.total).toBe(cnyUnits('1499.50'));
  const perSku = quote1688({ ...product, quantity_price_policy: { ...policy, quantity_basis: 'sku' } }, rows);
  expect(perSku.total).toBe(cnyUnits('1549.50'));
  expect(quote1688(product, [{ sku: sku('red', { price_cny: 10.25 }), quantity: 3 }]).total).toBe(cnyUnits('30.75'));
  const own = quote1688({ ...product, quantity_price_policy: { ...policy, quantity_basis: 'sku' } }, [{ sku: sku('red', { quantity_price_tiers: [{ minimum_quantity: 2, price_cny: 8.99 }] }), quantity: 3 }]);
  expect(own.total).toBe(cnyUnits('26.97'));
});
it('checks stock/MOQ, retains manual price provenance and never fabricates SKU IDs', () => {
  expect(quote1688(product, [{ sku: sku('red', { stock: 2 }), quantity: 3 }]).error).toContain('tồn kho');
  expect(quote1688({ ...product, minimum_quantity: 10 }, rows.map((row) => ({ ...row, quantity: 5 }))).error).toContain('MOQ');
  const quote = quote1688(product, [{ label: 'Khách nhập quy cách', manual: true, manualPrice: '1.25', quantity: 3 }]);
  expect(quote.total).toBe(cnyUnits('3.75'));
  expect(wholesaleCartPayloads(product, quote)[0]).toMatchObject({ sku_id: null, price_status: 'manual', reference_price_cny: 1.25 });
});
it('writes multiple SKU lines atomically into the existing cart and rejects duplicate or invalid batches', () => {
  const quote = quote1688({ ...product, quantity_price_policy: policy }, rows);
  const payloads = wholesaleCartPayloads({ ...product, quantity_price_policy: policy }, quote);
  addManyItems(12, payloads);
  expect(getCart(12).items).toHaveLength(2);
  expect(getCart(12).items.map((item) => item.quantity)).toEqual([25, 25]);
  const saved = localStorage.getItem('viettrung:customer-cart:v1:12');
  expect(() => addManyItems(12, [...payloads, payloads[0]])).toThrow(/trùng/);
  expect(() => addManyItems(12, [payloads[0], { ...payloads[1], title: '' }])).toThrow();
  expect(localStorage.getItem('viettrung:customer-cart:v1:12')).toBe(saved);
  addManyItems(12, payloads);
  expect(getCart(12).items).toHaveLength(2);
  expect(getCart(12).items[0]).toMatchObject({ quantity: 50, reference_price_cny: null, price_status: 'unverified' });
});
it('keeps separate manual variant lines with no invented SKU identifier', () => {
  const quote = quote1688(product, [{ label: 'Mẫu A', quantity: 1 }, { label: 'Mẫu B', quantity: 2 }]);
  addManyItems(12, wholesaleCartPayloads(product, quote));
  expect(getCart(12).items.map((item) => item.sku_id)).toEqual([null, null]);
  expect(getCart(12).items.map((item) => item.variant_label)).toEqual(['Mẫu A', 'Mẫu B']);
  const draft = saveDraft(12, getCart(12).items);
  clearCart(12);
  restoreDraftToCart(12, draft.draft_id);
  expect(getCart(12).items.map((item) => item.variant_label)).toEqual(['Mẫu A', 'Mẫu B']);
});

it('keeps storage unchanged when the single batch write is rejected', () => {
  const payloads = wholesaleCartPayloads(product, quote1688(product, rows));
  const write = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('QuotaExceeded'); });
  expect(() => addManyItems(12, payloads)).toThrow(/lưu giỏ hàng/);
  expect(write).toHaveBeenCalledTimes(1);
  write.mockRestore();
  expect(getCart(12).items).toHaveLength(0);
});
