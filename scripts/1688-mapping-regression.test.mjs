import assert from 'node:assert/strict';
import test from 'node:test';
import '../extension-src/shared/sku-extractor.js';
import '../extension-src/shared/product-contract.js';

// Schema-level regression. Labels are illustrative, not a live ID/label capture.
const extract = globalThis.VietTrungSkuExtractor.normalize1688Container;
const url = 'https://detail.1688.com/offer/123456.html';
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
