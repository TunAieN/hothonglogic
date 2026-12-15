import assert from 'node:assert/strict';
import test from 'node:test';
import '../extension-src/shared/sku-extractor.js';
import '../extension-src/shared/product-contract.js';

// Schema-level regression. Labels are illustrative, not a live ID/label capture.
const extract = globalThis.VietTrungSkuExtractor.normalize1688Container;
const url = 'https://detail.1688.com/offer/123456.html';
test('priceAmount is a quantity candidate and never a unit price, including with a CNY context', () => {
  const result = extract({ skuInfoMap: [
    { skuId: '1111111', name: 'Unknown numeric', priceAmount: 10100, promotionSku: true },
    { skuId: '2222222', name: 'Explicit CNY', priceAmount: 12.5, currency: 'CNY' },
    { skuId: '3333333', name: 'Explicit CNY string', priceAmount: '13.25', priceUnit: 'CNY' },
    { skuId: '4444444', name: 'Fen not inferred', priceAmount: 10100, priceUnit: 'fen' },
    { skuId: '5555555', name: 'Conditional', price: 15, discountPrice: 12, currency: 'CNY', isPromotionSku: true },
  ] }, url);
  assert.deepEqual(result.skus.map((sku) => sku.price_cny), [null, null, null, null, 15]);
  assert.equal(result.skus[4].price_source.eligibility, 'conditional_unverified');
});

test('matched SKU observations inherit CNY only with a verified mode and corroboration, retaining null/conflict boundaries', () => {
  const records = [
    { skuId: '1111111', specId: 'spec-a', name: 'A', currentPrice: 5.01, priceNum: 5.01, price: '5.01', priceAmount: 1 },
    { skuId: '1111111', specId: 'spec-a', name: 'A', currentPrice: null, priceNum: 5.01, price: '5.01' },
    { skuId: '2222222', name: 'B', currentPrice: 8, priceNum: 8, price: '8' },
  ];
  const raw = extract({ skuInfoMap: records }, url);
  const context = { offer_id: '123456', currency: 'CNY', currency_source: 'same_offer_product_dom_CNY', sku_price_mode: true, price_range_mode: false };
  const resolve = globalThis.VietTrungSkuExtractor.resolve1688SkuPrices;
  assert.deepEqual(resolve(raw.skus, context).map((sku) => sku.price_cny), [5.01, 8]);
  assert.equal(resolve(raw.skus, context)[0].spec_id, 'spec-a');
  assert.ok(resolve(raw.skus, { ...context, currency: null }).every((sku) => sku.price_cny == null));
  assert.ok(resolve(raw.skus, { ...context, price_range_mode: null }).every((sku) => sku.price_cny == null));
  const conflicting = extract({ skuInfoMap: [...records, { skuId: '1111111', specId: 'spec-a', currentPrice: 4, priceNum: 4 }] }, url);
  assert.equal(resolve(conflicting.skus, context)[0].price_cny, null);
  assert.equal(resolve(conflicting.skus, context)[0].price_source.reason, 'CONFLICTING_SKU_PRICE_OBSERVATIONS');
  const wrongSpec = extract({ skuInfoMap: [...records, { skuId: '1111111', specId: 'different', currentPrice: 5.01, priceNum: 5.01 }] }, url);
  assert.equal(resolve(wrongSpec.skus, context)[0].price_source.reason, 'CONFLICTING_SPEC_IDS');
  assert.ok(resolve(raw.skus, { ...context, offer_id: '999' }).every((sku) => sku.price_cny == null));
});

test('promotion uses corroborated current fields, never the lowest discount; explicit currency supports scalar observations', () => {
  const raw = extract({ skuInfoMap: [
    { skuId: '1111111', name: 'Conditional', currentPrice: 8, priceNum: 8, price: '12', discountPrice: '1', isPromotionSku: true },
    { skuId: '2222222', name: 'Explicit', currentPrice: '7.25', currency: 'CNY' },
    { skuId: '3333333', name: 'Foreign', currentPrice: 6, priceNum: 6, currency: 'USD' },
  ] }, url);
  const result = globalThis.VietTrungSkuExtractor.resolve1688SkuPrices(raw.skus, { offer_id: '123456', currency: 'CNY', sku_price_mode: true, price_range_mode: false });
  assert.deepEqual(result.map((sku) => sku.price_cny), [8, 7.25, null]);
  assert.equal(result[0].price_source.eligibility, 'conditional_unverified');
});
test('whole 1688 labels containing separators map to one real option without invented combinations', () => {
  // Schema regression, using separator shapes observed in the reported UI;
  // these IDs/prices are synthetic and are not a capture of offer 1063253764759.
  for (const label of ['Network|Model【Black】', 'Model: Black', 'Model > Black']) {
    const result = extract({ skuProps: [{ prop: 'Color', value: [{ name: label }] }],
      skuInfoMap: [{ skuId: '1111111', specAttrs: label, stock: 4 }] }, url);
    assert.equal(result.skus.length, 1);
    assert.equal(result.skus[0].attributes[0]?.value, label);
    assert.equal(result.sku_extraction_complete, true);
    assert.equal(result.skus[0].price_cny, null);
  }
});
test('nullable info fields do not erase observed descriptor prices, attributes or images', () => {
  const result = extract({ skuBase: { props: [{ pid: 'c', name: 'Color', values: [{ vid: 'b', name: 'Black' }] }],
    skus: [{ skuId: '1111111', propPath: 'c:b', price: '12.50', imageUrl: '//cbu01.alicdn.com/img/ibank/black.jpg?quality=90' }] },
    skuInfoMap: [{ skuId: '1111111', propPath: null, price: null, imageUrl: null, stock: 0 }] }, url);
  assert.equal(result.skus[0].price_cny, 12.5);
  assert.equal(result.skus[0].image, 'https://cbu01.alicdn.com/img/ibank/black.jpg?quality=90');
  assert.equal(result.skus[0].availability, false);
  assert.equal(result.skus[0].attributes[0].value_id, 'b');
});
test('1688 reads group.value and joins reversed array records by SKU ID, not index', () => {
  const result = extract({ skuBase: {
    props: [{ pid: 'color', prop: '颜色', value: [{ vid: 'r', name: '红色', imageUrl: 'https://cbu01.alicdn.com/img/ibank/red.jpg_sum.jpg' }, { vid: 'b', name: '黑色', imageUrl: 'https://cbu01.alicdn.com/img/ibank/black.jpg_sum.jpg' }] }],
    skus: [{ skuId: '1111111', propPath: 'color:r' }, { skuId: '2222222', propPath: 'color:b' }],
  }, skuCore: { sku2info: [{ skuId: '2222222', price: 185, stock: 94 }, { skuId: '1111111', price: 185, stock: 88 }] } }, url);
  assert.deepEqual(result.skus.map((sku) => [sku.sku_id, sku.label, sku.stock]), [['1111111', '红色', 88], ['2222222', '黑色', 94]]);
  assert.equal(result.skus[0].image, 'https://cbu01.alicdn.com/img/ibank/red.jpg');
  assert.equal(result.skus[1].image, 'https://cbu01.alicdn.com/img/ibank/black.jpg');
});
test('named specAttrs keep sizes and descriptive measurements separate', () => {
  const result = extract({ skuProps: [{ prop: '尺码', value: [{ name: 'S' }, { name: 'M' }] }], skuInfoMap: [
    { skuId: '1111111', specName: '7号', specAttrs: [{ attrName: '尺码', attrValue: 'S' }, { attrName: '厚度(mm)', attrValue: '1' }, { attrName: '长度(cm)', attrValue: '33' }], price: 4, stock: 996401 },
    { skuId: '2222222', specName: '8号', specAttrs: [{ attrName: '尺码', attrValue: 'M' }], price: 4 },
  ] }, url);
  assert.equal(result.skus[0].label, '7号 (S)');
  assert.equal(result.skus[1].label, '8号 (M)');
  assert.deepEqual(result.skus[0].specifications, [{ name: '厚度(mm)', value: '1' }, { name: '长度(cm)', value: '33' }]);
  assert.equal(result.attribute_groups.length, 1);
  assert.equal(result.skus[0].price_cny, 4);
});
test('an array index never becomes a product label or an invented SKU ID', () => {
  const result = extract({ skuInfoMap: [{ skuId: '1111111', price: 4 }, { price: 4 }] }, url);
  assert.equal(result.skus.length, 1);
  assert.equal(result.skus[0].label, null);
  assert.equal(result.skus[0].label_verified, false);
  const product = globalThis.VietTrungProductContract.normalizeProduct({ url, skus: [{ sku_id: '1111111', label: '0' }], sku_extraction_complete: false });
  assert.equal(product.skus[0].label, 'Chưa lấy được tên phân loại');
});

test('all verified map records survive a partial descriptor list and ambiguous range prices stay null', () => {
  const result = extract({ skuBase: { skus: [{ skuId: '1111111', name: 'Mẫu A' }] }, skuInfoMap: [
    { skuId: '1111111', name: 'Mẫu A', price: '30.99–40.99' },
    { skuId: '2222222', name: 'Mẫu B', price: '30.99', currency: 'USD' },
    { skuId: '3333333', name: 'Mẫu C', promotionPrice: '29.99' },
  ] }, url);
  assert.equal(result.skus.length, 3);
  assert.equal(result.skus[0].price_cny, null);
  assert.equal(result.skus[1].price_cny, null);
  assert.equal(result.skus[2].price_cny, 29.99);
  assert.equal(result.skus[2].price_source.eligibility, 'conditional_unverified');
});
