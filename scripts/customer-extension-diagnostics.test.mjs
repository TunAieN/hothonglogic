import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';
import { read1688PageState } from '../customer-extension-src/background/ali1688-main.js';
import { captureIsolatedExtraction, decodeIsolatedResult } from '../customer-extension-src/background/isolated-extraction.js';
import { safeProductUrl, runStatus, exportSummary } from '../customer-extension-src/background/diagnostics.js';
import { inspect1688Images } from '../customer-extension-src/background/ali1688-image-diagnostics.js';

test('observed component dataList is projected by SKU ID, with raw price evidence and linked photos', () => {
  // Synthetic values in the exact observed schema; not new marketplace prices.
  let getters = 0;
  const row = { skuId: '6108071585241', specId: 'spec-a', specAttrs: 'Black', canBookCount: 960,
    priceAmount: 12345, price: '123.45', discountPrice: '110', currentPrice: 110, priceNum: 110, isPromotionSku: true,
    currentLabelProps: { label: 'Black', imageUrl: '//cbu01.alicdn.com/img/ibank/sku.jpg?quality=90' }, token: 'PRIVATE_TOKEN' };
  Object.defineProperty(row, 'promotionSku', { enumerable: true, get() { getters++; return 'PRIVATE_GETTER'; } });
  const node = { __reactFiber$observed: { memoizedProps: { dataList: [row], account: { name: 'PRIVATE_ACCOUNT' } } },
    closest() { return null; }, querySelectorAll() { return []; }, getClientRects() { return [{}]; } };
  const document = { readyState: 'complete', querySelectorAll(selector) { return selector === '.module-od-sku-selection' ? [node] : []; } };
  const context = vm.createContext({ window: {}, document, location: new URL('https://detail.1688.com/offer/1063253764759.html'), URL });
  const result = vm.runInContext(`(${read1688PageState.toString()})('1063253764759')`, context);
  const evidence = result.sku_evidence.find((entry) => entry.sku_id === row.skuId);
  assert.equal(evidence.fields.priceAmount.value, 12345);
  assert.equal(evidence.fields.priceAmount.after_projection, 12345);
  assert.equal(evidence.fields.promotionSku.type, 'accessor_skipped');
  const projected = result.states.find((state) => state.skuInfoMap)?.skuInfoMap[0];
  assert.equal(projected.price, '123.45'); // Preserve it for the offer-context adapter.
  assert.equal(projected.__1688_component, true);
  assert.equal(projected.currentLabelProps.imageUrl, 'https://cbu01.alicdn.com/img/ibank/sku.jpg?quality=90');
  assert.equal(getters, 0);
  assert.doesNotMatch(JSON.stringify(result), /PRIVATE_TOKEN|PRIVATE_GETTER|PRIVATE_ACCOUNT/);
  row.priceUnit = 'CNY';
  const explicitUnit = vm.runInContext(`(${read1688PageState.toString()})('1063253764759')`, context);
  assert.equal(explicitUnit.states.find((state) => state.skuInfoMap)?.skuInfoMap[0].price, '123.45');
});

test('one-click image diagnostics probe only public product assets without a Referer', async () => {
  const requested = [];
  class MockImage {
    naturalWidth = 800; naturalHeight = 800;
    set src(value) { requested.push({ url: value, referrerPolicy: this.referrerPolicy }); this.onload(); }
  }
  const context = vm.createContext({ Image: MockImage, setTimeout, clearTimeout, URL,
    location: new URL('https://detail.1688.com/offer/123456.html'), document: { querySelectorAll() { return []; } } });
  const product = { product_id: '123456', gallery_images: ['https://cbu01.alicdn.com/img/ibank/public.jpg', 'https://cbu01.alicdn.com.evil.test/img/ibank/private.jpg', 'https://cbu01.alicdn.com/img/ibank/private.jpg?token=PRIVATE_TOKEN'] };
  const result = await vm.runInContext(`(${inspect1688Images.toString()})('123456', ${JSON.stringify(product)})`, context);
  assert.equal(result.probe_count, 1);
  assert.equal(result.images[0].probe.status, 'loaded');
  assert.equal(requested[0].referrerPolicy, 'no-referrer');
  assert.doesNotMatch(JSON.stringify(result), /PRIVATE_TOKEN|evil\.test/);
});

test('MAIN preserves non-private asset queries and exposes unknown price field types without their values', () => {
  const product = { offerId: '123456', imageList: ['//cbu01.alicdn.com/img/ibank/asset.jpg?quality=90&format=webp&token=PRIVATE_TOKEN'],
    skuInfoMap: [{ skuId: '1111111', salePrice: { amount: 'PRIVATE_PRICE_CANARY' }, stock: 0, sessionToken: 'PRIVATE_TOKEN' }] };
  const context = vm.createContext({ window: { __INIT_DATA: product }, location: new URL('https://detail.1688.com/offer/123456.html'), document: { readyState: 'complete' }, URL });
  const result = vm.runInContext(`(${read1688PageState.toString()})('123456')`, context);
  assert.equal(result.states[0].imageList[0], 'https://cbu01.alicdn.com/img/ibank/asset.jpg?quality=90&format=webp');
  assert.deepEqual(JSON.parse(JSON.stringify(result.sku_schemas[0].entries[0].price_field_types.salePrice)), { type: 'object', field_names: ['amount'] });
  assert.doesNotMatch(JSON.stringify(result), /PRIVATE_TOKEN|PRIVATE_PRICE_CANARY/);
});

test('new real exports show visible checks with absent content result, rather than proof of an old build', () => {
  const actual = JSON.parse(readFileSync(new URL('./fixtures/1688-chrome-build-failure-observations-20261203.json', import.meta.url), 'utf8'));
  const failed = actual.records.filter((record) => record.error_code === 'CONTENT_BUILD_MISMATCH');
  assert.equal(failed.length, 2);
  assert.ok(failed.every((record) => record.previous_content.visibility_state === 'visible' && record.content_build === null));
  const selectedOffer = failed.find((record) => record.offer_id === '1047564809125');
  assert.equal(selectedOffer.previous_content.previous_build_id, selectedOffer.build.build_id);
});

test('missing native results are classified as a transport failure and not a build mismatch', () => {
  const decoded = decodeIsolatedResult([{ frameId: 0, result: null }], 'current-build');
  assert.equal(decoded.error.code, 'ISOLATED_RESULT_MISSING');
  const stale = decodeIsolatedResult([{ frameId: 0, result: JSON.stringify({ protocol: 'isolated-extraction-v1', build: { build_id: 'old-build' }, ok: true }) }], 'current-build');
  assert.equal(stale.error.code, 'CONTENT_BUILD_MISMATCH');
});

test('injected extraction retains its verified build and original technical exception when scraping rejects', async () => {
  const context = vm.createContext({
    VietTrungContentBuild: { build_id: 'current-build', version: '1.0.3' },
    HothonglogicProductScraper: {
      async extractProductInfoAsync() { throw new TypeError('documentRef.querySelectorAllObserved is not a function'); },
      extractProductInfo() { throw new TypeError('documentRef.querySelectorAllObserved is not a function'); },
    },
  });
  const encoded = await vm.runInContext(`(${captureIsolatedExtraction.toString()})({expectedBuildId:'current-build'})`, context);
  assert.equal(typeof encoded, 'string');
  const decoded = decodeIsolatedResult([{ frameId: 0, result: encoded }], 'current-build');
  assert.equal(decoded.ok, false);
  assert.equal(decoded.build.build_id, 'current-build');
  assert.equal(decoded.error.code, 'ISOLATED_EXTRACTION_EXCEPTION');
  assert.equal(decoded.error.name, 'TypeError');
  assert.match(decoded.error.message, /querySelectorAllObserved/);
});

test('actual Chrome export contains one completed run and two unfinished runs, not three product failures', () => {
  const actual = JSON.parse(readFileSync(new URL('./fixtures/1688-chrome-diagnostic-observations-20261203.json', import.meta.url), 'utf8'));
  assert.deepEqual(actual.records.map(runStatus), ['completed', 'running', 'running']);
  const summary = exportSummary(actual.records);
  assert.equal(summary.complete, false);
  assert.equal(summary.incomplete_runs.length, 2);
  assert.equal(summary.warning, 'INCOMPLETE_RUNS_NOT_PRODUCT_FAILURES');
  assert.equal(actual.records[0].extraction.open_shadow_root_count, 29);
  assert.equal(actual.records[0].extraction.price_value_type, 'undefined');
  assert.deepEqual(actual.records[0].runtime_candidate_names, ['offer_details']);
});

// These checks cover diagnostic privacy and isolation, not live marketplace acceptance.
test('MAIN probe returns only whitelisted product data, never auth data or getters', () => {
  let getterCalls = 0;
  const product = { offerId: '1047564809125', subject: 'Product', salePrice: '12', token: 'CANARY_SECRET',
    user: { name: 'PRIVATE_NAME' }, skuModel: { skuInfoMap: { A: { skuId: '6073986641828', price: '12', cookie: 'PRIVATE_COOKIE' } } },
    recommendations: [{ offerId: '1098078728971', subject: 'Wrong offer' }] };
  Object.defineProperty(product, 'offerPrice', { enumerable: true, get() { getterCalls++; return 'GETTER_SECRET'; } });
  const context = vm.createContext({ window: { __INIT_DATA: product }, location: new URL('https://detail.1688.com/offer/1047564809125.html?eSkuId=6073986641828'), document: { readyState: 'complete' }, URL });
  const result = vm.runInContext(`(${read1688PageState.toString()})('1047564809125')`, context);
  const serialized = JSON.stringify(result);
  assert.ok(result.states.some((entry) => entry.subject === 'Product'));
  assert.ok(serialized.includes('6073986641828'));
  assert.doesNotMatch(serialized, /CANARY_SECRET|PRIVATE_NAME|PRIVATE_COOKIE|GETTER_SECRET|Wrong offer/);
  assert.equal(getterCalls, 0);
});

test('MAIN probe rejects the wrong offer before reading runtime state', () => {
  const context = vm.createContext({ window: {}, location: new URL('https://detail.1688.com/offer/1098078728971.html'), document: {}, URL });
  const result = vm.runInContext(`(${read1688PageState.toString()})('1047564809125')`, context);
  assert.equal(result.error, 'MAIN_OFFER_ID_MISMATCH');
  assert.equal(result.states.length, 0);
});

test('SKU component projection stays in its subtree, skips getters and rejects foreign offers', () => {
  let getters = 0;
  const props = { offerId: '1047564809125', skuProps: [{ prop: 'color', values: [{ id: 'red', name: 'Red' }] }],
    skuList: [{ skuId: '6073986641828', specAttrs: 'color:red', price: 30 }], token: 'CANARY_SECRET',
    recommendations: { offerId: '1098078728971', subject: 'WRONG_PRODUCT' } };
  Object.defineProperty(props, 'offerPrice', { enumerable: true, get() { getters++; return 'GETTER_SECRET'; } });
  const node = { __reactFiber$observed: { memoizedProps: props, return: { memoizedProps: { subject: 'PARENT_SECRET' } } },
    closest() { return null; }, querySelectorAll() { return []; }, getClientRects() { return [{}]; } };
  const document = { readyState: 'complete', querySelectorAll(selector) { return selector === '.module-od-sku-selection' ? [node] : []; } };
  const context = vm.createContext({ window: {}, document, location: new URL('https://detail.1688.com/offer/1047564809125.html'), URL });
  const result = vm.runInContext(`(${read1688PageState.toString()})('1047564809125')`, context);
  assert.equal(result.component_readers[0].matched_product_nodes, 1);
  assert.ok(result.states.some((entry) => entry.skuList?.[0]?.skuId === '6073986641828'));
  assert.doesNotMatch(JSON.stringify(result), /CANARY_SECRET|PARENT_SECRET|GETTER_SECRET|WRONG_PRODUCT/);
  assert.equal(getters, 0);
});

test('observed offer_details.content is decoded as JSON only and projected without private fields', () => {
  // Verifies the decoder/privacy boundary, not the unknown contents of the user's page.
  const context = vm.createContext({ window: { offer_details: { content: JSON.stringify({ offerId: '1047564809125', subject: 'Product', cookie: 'CANARY_SECRET', receiver: { title: 'PRIVATE_RECIPIENT' } }) } },
    location: new URL('https://detail.1688.com/offer/1047564809125.html'), document: { readyState: 'complete' }, URL });
  const result = vm.runInContext(`(${read1688PageState.toString()})('1047564809125')`, context);
  assert.ok(result.runtime_roots.find((root) => root.name === 'offer_details').content_decode.json_decoded);
  assert.ok(result.states.some((state) => state.subject === 'Product'));
  assert.doesNotMatch(JSON.stringify(result.states), /CANARY_SECRET|PRIVATE_RECIPIENT/);
});

test('a bounded product owner preserves value/specAttrs fields without transferring account state', () => {
  const props = { offerId: '1047564809125', skuProps: [{ prop: '尺码', value: [{ name: 'S' }] }], skuInfoMap: [{ skuId: '1234567', specAttrs: [{ attrName: '尺码', attrValue: 'S' }], price: 4 }], token: 'PRIVATE_TOKEN', account: { name: 'PRIVATE_NAME' } };
  const scope = { __reactFiber$observed: { memoizedProps: {}, return: { memoizedProps: props } }, closest() { return null; }, querySelectorAll() { return []; }, getClientRects() { return [{}]; } };
  const document = { readyState: 'complete', querySelectorAll(selector) { return selector === '.module-od-sku-selection' ? [scope] : []; } };
  const context = vm.createContext({ window: {}, document, location: new URL('https://detail.1688.com/offer/1047564809125.html'), URL });
  const result = vm.runInContext(`(${read1688PageState.toString()})('1047564809125')`, context);
  assert.ok(result.states.some((entry) => entry.skuProps?.[0]?.value?.[0]?.name === 'S'));
  assert.ok(result.states.some((entry) => entry.skuInfoMap?.[0]?.specAttrs?.[0]?.attrValue === 'S'));
  assert.doesNotMatch(JSON.stringify(result), /PRIVATE_TOKEN|PRIVATE_NAME/);
  props.offerId = '1098078728971';
  const foreign = vm.runInContext(`(${read1688PageState.toString()})('1047564809125')`, context);
  assert.equal(foreign.states.length, 0);
});

test('exported URLs retain offer and selected SKU but strip tracking, secrets and fragments', () => {
  const result = safeProductUrl('https://detail.1688.com/offer/1047564809125.html?offerId=1047564809125&eSkuId=6073986641828&token=CANARY_SECRET#secret');
  assert.equal(result, 'https://detail.1688.com/offer/1047564809125.html?offerId=1047564809125&eSkuId=6073986641828');
  assert.equal(safeProductUrl('https://detail.1688.com/offer/897027558956.html?hotSaleSkuId=5917038854725&token=CANARY_SECRET'), 'https://detail.1688.com/offer/897027558956.html?hotSaleSkuId=5917038854725');
});
