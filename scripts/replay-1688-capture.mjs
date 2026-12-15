// Offline reconstruction from user diagnostic fields, not a marketplace fetch.
// Used by regression tests and the isolated Customer component acceptance page.
import { readFileSync, mkdirSync, writeFileSync, existsSync } from 'node:fs';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';
import vm from 'node:vm';
import { read1688PageState } from '../customer-extension-src/background/ali1688-main.js';

const root = existsSync(resolve(process.cwd(), 'extension-src/shared/sku-extractor.js')) ? process.cwd() : resolve(process.cwd(), '..');
export function mount1688Capture(document, capture) {
  document.body.replaceChildren();
  document.title = capture.product.title;
  const heading = document.createElement('h1'); heading.className = 'd-title'; heading.textContent = capture.product.title; document.body.append(heading);
  const build = (row) => {
    const node = document.createElement(row.tag); node.className = (row.classes || []).join(' ');
    node.getClientRects = () => row.visible ? [{}] : [];
    if (row.children?.length) row.children.forEach((child) => node.append(build(child)));
    else node.textContent = row.rendered_text_shape || '';
    return node;
  };
  const priceRoot = document.createElement('div'); priceRoot.className = 'module-od-main-price'; priceRoot.append(build(capture.price_region)); document.body.append(priceRoot);
  for (const [className, urls] of [['detail-gallery', capture.product.gallery_images], ['html-description', capture.product.detail_images]]) {
    const region = document.createElement('div'); region.className = className;
    for (const url of urls || []) { const img = document.createElement('img'); img.src = url; region.append(img); }
    document.body.append(region);
  }
  const groups = capture.product.attribute_groups.map((group) => ({ prop: group.name, pid: group.group_id,
    value: group.values.map((value) => ({ name: value.label, vid: value.value_id, imageUrl: value.image })) }));
  const rows = capture.sku_evidence.map((entry) => ({ skuId: entry.sku_id, specId: entry.spec_id,
    specAttrs: capture.product.skus.find((sku) => sku.sku_id === entry.sku_id)?.attributes.map((attr) => attr.value).join(';'),
    canBookCount: entry.stock,
    ...Object.fromEntries(Object.entries(entry.fields).filter(([, field]) => Object.hasOwn(field, 'value')).map(([key, field]) => [key, field.value])),
    ...(entry.image_fields?.['currentLabelProps.imageUrl'] ? { currentLabelProps: { imageUrl: entry.image_fields['currentLabelProps.imageUrl'] } } : {}) }));
  const atSource = (pattern) => rows.filter((_, index) => pattern.test(capture.sku_evidence[index].source));
  const options = capture.pricing_evidence.find((entry) => /\.props\.options$/.test(entry.source))?.context || {};
  const model = capture.pricing_evidence.find((entry) => /\.tradeModel\.offerPriceModel$/.test(entry.source))?.tables || {};
  const scope = document.createElement('div'); scope.className = 'module-od-sku-selection';
  scope.getClientRects = () => [{}];
  Object.defineProperty(scope, '__reactFiber$capture', { value: { memoizedProps: {
    skuProps: groups, dataList: atSource(/\.dataList\./), options,
    dataManager: { params: { skuItems: atSource(/\.skuItems\./) } },
    model: { tradeModel: { skuMap: atSource(/\.skuMap\./), offerPriceModel: model } },
  } } });
  document.body.append(scope);
}

export function replay1688Capture(capture, document) {
  mount1688Capture(document, capture);
  const url = `https://detail.1688.com/offer/${capture.offer_id}.html?hotSaleSkuId=${capture.product.selected_sku_id}`;
  const context = vm.createContext({ document, window: { location: new URL(url) }, location: new URL(url), URL, Date, setInterval, clearInterval });
  const snapshot = vm.runInContext(`(${read1688PageState.toString()})(${JSON.stringify(capture.offer_id)})`, context);
  for (const path of ['shared/1688-rendered-price.js', 'shared/sku-extractor.js', 'shared/product-contract.js']) {
    vm.runInContext(readFileSync(resolve(root, 'extension-src', path), 'utf8'), context);
  }
  const raw = context.VietTrungSkuExtractor.extract1688(document, url, snapshot.states);
  const product = context.VietTrungProductContract.normalizeProduct(raw);
  return { snapshot, raw, product };
}

if (process.argv[1] && resolve(process.argv[1]) === resolve(root, 'scripts/replay-1688-capture.mjs')) {
  const require = createRequire(resolve(root, 'customer-web/package.json'));
  const { JSDOM } = require('jsdom');
  const fixture = JSON.parse(readFileSync(resolve(root, 'scripts/fixtures/1688-sku-current-price-20261212.json'), 'utf8'));
  const output = resolve(root, 'artifacts/1688-product-integration-20261212'); mkdirSync(output, { recursive: true });
  for (const capture of fixture.records) {
    const document = new JSDOM().window.document;
    const replay = replay1688Capture(capture, document);
    writeFileSync(resolve(output, `${capture.diagnostic_mode}-replay.json`), JSON.stringify({ scope: 'offline replay of captured product fields through current MAIN/parser/contract', request_id: capture.request_id, ...replay }, null, 2));
    process.stdout.write(JSON.stringify({ request: capture.request_id, sku_prices: replay.product.skus.map((sku) => [sku.sku_id, sku.price_cny]), tiers: replay.product.quantity_price_tiers, policy: replay.product.quantity_price_policy }) + '\n');
  }
}
