import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { resolve } from 'node:path';
import { cwd } from 'node:process';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { mapExtensionProduct, sameProduct, supplementProduct, extractionDiagnosticMessage } from './customerExtension.js';
import { priceForQuantity, skuMatchesSelection } from './skuSelection.js';
import { read1688PageState } from '../../../customer-extension-src/background/ali1688-main.js';

// Synthetic schema fixtures only. These are not captures of the reported offer.
const url = 'https://detail.1688.com/offer/123.html?offerId=123';
let context;
const state = (extra = {}) => ({ offerId: '123', subject: 'Test product', companyName: 'Test company', imageList: ['https://img.test/main.jpg'], ...extra });
const put = (value) => { document.body.innerHTML = `<script>window.__INIT_DATA=${JSON.stringify(value)};</script>`; };
const extract = () => context.HothonglogicProductScraper.extractProductInfo();
beforeEach(() => {
  document.body.innerHTML = '';
  context = vm.createContext({ document, window: { location: new URL(url) }, URL, setInterval, clearInterval, Date });
  for (const path of ['shared/1688-rendered-price.js', 'shared/sku-extractor.js', 'shared/product-contract.js', 'content/scraper.js']) {
    vm.runInContext(readFileSync(resolve(cwd(), '../extension-src', path), 'utf8'), context);
  }
});
afterEach(() => vi.useRealTimers());

it('keeps the observed 起 starting price separate from a fixed product/SKU unit price', () => {
  // Reconstruct the actual diagnostic element tree, including the price-after
  // sibling outside price-info (not an invented placement of 起).
  const evidence = JSON.parse(readFileSync(resolve(cwd(), '../scripts/fixtures/1688-price-image-evidence-20261212.json'), 'utf8'));
  const snapshot = evidence.records.find((record) => record.request_id === '4785ddaec76c470f989bd615200ec09d').price_region;
  const build = (row) => {
    const element = document.createElement(row.tag); element.className = (row.classes || []).join(' ');
    element.getClientRects = () => row.visible ? [{}] : [];
    if (row.children?.length) row.children.forEach((child) => element.append(build(child)));
    else element.textContent = row.rendered_text_shape || '';
    return element;
  };
  const module = document.createElement('div'); module.className = 'module-od-main-price'; module.append(build(snapshot)); document.body.append(module);
  const rendered = context.VietTrung1688RenderedPrice.read(context.VietTrungSkuExtractor.openProductDocument(document));
  expect(rendered.price_cny).toBeNull();
  expect(rendered.min_price_cny).toBe(101);
  expect(rendered.starting_from).toBe(true);
});

it('keeps separator-containing options filterable through extraction, normalization and bridge', () => {
  // Synthetic schema regression; it does not assert real prices for the reported offer.
  const labels = ['Network|Model【Black】', 'Network|Model【Red】'];
  const states = [state({ skuProps: [{ prop: 'Color', value: labels.map((name) => ({ name })) }] }),
    state({ skuInfoMap: labels.map((name, index) => ({ skuId: String(1111111 + index), specAttrs: name, stock: index ? 0 : 4 })) })];
  const raw = context.VietTrungSkuExtractor.extract1688(document, url, states);
  const normalized = context.VietTrungProductContract.normalizeProduct(raw);
  const mapped = mapExtensionProduct(normalized);
  const group = mapped.attribute_groups[0];
  for (const value of group.values) {
    expect(mapped.skus.filter((sku) => skuMatchesSelection(sku, { [group.group_id]: value.value_id }))).toHaveLength(1);
  }
  expect(mapped.skus.map((sku) => sku.price_cny)).toEqual([null, null]);
  expect(mapped.skus.map((sku) => sku.stock)).toEqual([4, 0]);
  expect(mapped.diagnostics.data_checkpoints.extracted.priced_skus).toBe(0);
  expect(mapped.diagnostics.data_checkpoints.normalized.sku_count).toBe(2);
  expect(mapped.diagnostics.data_checkpoints.bridge.sku_count).toBe(2);
});

it('preserves product asset queries from MAIN to gallery/detail/SKU data and the bridge', () => {
  const src = 'https://cbu01.alicdn.com/img/ibank/main.jpg?quality=90&format=webp';
  const result = vm.runInContext(`(${read1688PageState.toString()})('123')`, vm.createContext({
    window: { __INIT_DATA: state({ imageList: [src], detailImages: [src], skuProps: [{ prop: 'Color', value: [{ name: 'Black', imageUrl: src }] }], skuInfoMap: [{ skuId: '1111111', specAttrs: 'Black', stock: 4 }] }) },
    document, location: new URL(url), URL,
  }));
  const raw = context.VietTrungSkuExtractor.extract1688(document, url, result.states);
  const mapped = mapExtensionProduct(context.VietTrungProductContract.normalizeProduct(raw));
  expect(mapped.images).toEqual([src]);
  expect(mapped.detail_images).toEqual([src]);
  expect(mapped.skus[0].image).toBe(src);
});

it('does not let an empty image list hide later matched gallery and description evidence', () => {
  const gallery = 'https://cbu01.alicdn.com/img/ibank/gallery.jpg';
  const details = 'https://cbu01.alicdn.com/img/ibank/details.jpg';
  const result = context.VietTrungSkuExtractor.extract1688(document, url, [state({ imageList: [], detailImages: [] }),
    state({ imageList: [gallery], detailImages: [details] })]);
  expect(result.gallery_images).toEqual([gallery]);
  expect(result.detail_images).toEqual([details]);
});

it('keeps lazy product gallery, shadow detail images and SKU photos in separate collections', () => {
  document.body.innerHTML = '<div class="detail-gallery"><img src="https://example.test/placeholder.svg" data-src="https://cbu01.alicdn.com/img/ibank/gallery.jpg_80x80.jpg_.webp"></div><v-detail-8 class="html-description"></v-detail-8><div class="module-od-sku-selection"><img src="https://cbu01.alicdn.com/img/ibank/variant.jpg_sum.jpg"></div>';
  document.querySelector('v-detail-8').attachShadow({ mode: 'open' }).innerHTML = '<img data-original="https://cbu01.alicdn.com/img/ibank/detail.jpg"><img src="https://example.test/avatar.png">';
  const product = context.VietTrungSkuExtractor.extract1688(document, url);
  expect(product.gallery_images).toEqual(['https://cbu01.alicdn.com/img/ibank/gallery.jpg']);
  expect(product.detail_images).toEqual(['https://cbu01.alicdn.com/img/ibank/detail.jpg']);
  expect(product.images).not.toContain('https://cbu01.alicdn.com/img/ibank/variant.jpg');
});

it('joins groups and partial SKU bundles by their source property IDs without dropping other rows', () => {
  const states = [state({ skuProps: [{ pid: 'color', prop: '颜色', value: [{ vid: 'r', name: '红色', imageUrl: 'https://cbu01.alicdn.com/img/ibank/red.jpg_sum.jpg' }, { vid: 'b', name: '黑色', imageUrl: 'https://cbu01.alicdn.com/img/ibank/black.jpg_sum.jpg' }] }] }),
    state({ skuInfoMap: [{ skuId: '1111111', propPath: 'color:r', price: 185 }, { skuId: '2222222', propPath: 'color:b', price: 185 }] }),
    state({ skuInfoMap: [{ skuId: '1111111', propPath: 'color:r', name: '红色', price: 185 }] })];
  const product = context.VietTrungSkuExtractor.extract1688(document, url, states);
  expect(product.skus).toHaveLength(2);
  expect(product.skus.map((sku) => sku.label)).toEqual(['红色', '黑色']);
  expect(product.skus[1].image).toBe('https://cbu01.alicdn.com/img/ibank/black.jpg');
});

it('projects observed HTML description images without executing markup or returning HTML/private fields', () => {
  const run = (offerId) => vm.runInContext(`(${read1688PageState.toString()})('123')`, vm.createContext({
    window: { offer_details: { offerId, content: '<script>window.CANARY_SECRET=true</script><input value="PRIVATE_TEXT"><img onerror="CANARY_SECRET()" data-src="//cbu01.alicdn.com/img/ibank/detail.jpg?token=PRIVATE_TOKEN">' } },
    document, DOMParser: window.DOMParser, location: new URL(url), URL,
  }));
  const projected = run('123');
  expect(projected.states.some((entry) => entry.detailImages?.[0] === 'https://cbu01.alicdn.com/img/ibank/detail.jpg')).toBe(true);
  expect(JSON.stringify(projected)).not.toMatch(/CANARY_SECRET|PRIVATE_TEXT|PRIVATE_TOKEN|<script/);
  expect(run('999').states).toHaveLength(0);
});

it('replays actual split decimal spans for all three reported offers', () => {
  const capture = JSON.parse(readFileSync(resolve(cwd(), '../scripts/fixtures/1688-real-price-fractions-20261203.json'), 'utf8'));
  const build = (snapshot) => {
    const node = document.createElement(snapshot.tag); node.className = (snapshot.classes || []).join(' ');
    node.getClientRects = () => snapshot.visible ? [{}] : [];
    if (snapshot.children?.length) snapshot.children.forEach((child) => node.append(build(child)));
    else node.textContent = snapshot.rendered_text_shape || '';
    return node;
  };
  for (const record of capture.records) {
    document.body.innerHTML = '';
    const module = document.createElement('div'); module.className = 'module-od-main-price';
    record.price_regions.forEach((region) => module.append(build(region))); document.body.append(module);
    const parsed = context.VietTrung1688RenderedPrice.read(context.VietTrungSkuExtractor.openProductDocument(document));
    if (record.offer_id === '1047564809125') expect(parsed.observed_prices.map((row) => row.amount)).toEqual([30.99, 29.99, 28.99]);
    if (record.offer_id === '1098078728971') expect(parsed.observed_prices.map((row) => row.amount)).toEqual([185, 170, 155]);
    expect(parsed.observed_prices.every((row) => row.amount != null)).toBe(true);
  }
});

it('separates the 1688 gallery from SKU/frame images and preserves hotSaleSkuId matching', () => {
  document.body.innerHTML = '<div class="detail-gallery"><img src="https://cbu01.alicdn.com/img/ibank/gallery.jpg_sum.jpg"></div><div class="module-od-sku-selection"><div class="detail-gallery"><img src="https://cbu01.alicdn.com/img/ibank/color.jpg_sum.jpg"></div></div>';
  const base = 'https://detail.1688.com/offer/123.html?hotSaleSkuId=5917038854725';
  const states = [state({ imageList: [], skuModel: { skuProps: [{ prop: '尺码', values: [{ name: '31×11×16cm', imageUrl: 'https://cbu01.alicdn.com/img/ibank/color.jpg_sum.jpg' }] }], skuInfoMap: { '31×11×16cm': { skuId: '5917038854725', specAttrs: '31×11×16cm', stock: 5, price: 12.99 } } } })];
  const result = context.VietTrungSkuExtractor.extract1688(document, base, states);
  expect(result.images).toEqual(['https://cbu01.alicdn.com/img/ibank/gallery.jpg']);
  expect(result.selected_sku_id).toBe('5917038854725');
  expect(result.attribute_groups[0].name).toBe('尺码');
  expect(result.skus[0].image).toBe('https://cbu01.alicdn.com/img/ibank/color.jpg');
  const frame = context.VietTrungSkuExtractor.extract1688(document, base, states, { frameContext: true });
  expect(frame.images).toEqual([]);
  const unmatched = context.VietTrungSkuExtractor.extract1688(document, base.replace('5917038854725', '999'), states);
  expect(unmatched.selected_sku_id).toBeNull();
});

it('replays actual v1.0.4 image and tier results without quoting an unverified SKU', () => {
  const actual = JSON.parse(readFileSync(resolve(cwd(), '../scripts/fixtures/1688-chrome-product-observations-v104-20261203.json'), 'utf8'));
  for (const record of actual.records) {
    const product = record.product;
    expect(product.sku_count).toBe(0);
    expect(priceForQuantity({ product: { ...product, platform: '1688', sku_extraction_complete: false }, productTiers: product.quantity_price_tiers, quantity: 1 })).toBeNull();
    expect(priceForQuantity({ product: { ...product, platform: '1688', sku_extraction_complete: false }, productTiers: product.quantity_price_tiers, quantity: 500 })).toBeNull();
    put({ offerId: '123', subject: product.title, images: product.images });
    const parsed = extract();
    expect(parsed.images.every((src) => !/_(?:sum\.jpg|\.webp)$/.test(src))).toBe(true);
    expect(parsed.images.length).toBe(product.images.length - 1);
    expect(parsed.images[0]).toBe(product.images[0].replace(/_\.webp$/, ''));
    expect(parsed.sku_extraction_complete).toBe(false);
  }
});

it('reports a read but incomplete SKU frame without the obsolete unread warning', () => {
  const message = extractionDiagnosticMessage({ sku_extraction_complete: false, diagnostics: { iframe_count: 2, frame_contents_read: true } });
  expect(message).toContain('Đã đọc iframe SKU đúng offer');
  expect(message).not.toContain('chưa đọc được dữ liệu sản phẩm trong iframe');
});

it('does not turn fallback metadata into a verified 1688 gallery', () => {
  const primary = { normalized_url: url, image: 'https://img.test/primary.jpg', images: [], gallery_source: 'gallery_not_found' };
  const fallback = { normalized_url: url, image: 'https://img.test/weak.jpg', images: ['https://img.test/weak.jpg'] };
  expect(supplementProduct(primary, fallback, url)).toMatchObject({ images: [], image: primary.image });
});

it('replays the real renderer snapshot without inventing its masked currency or a CNY price', () => {
  const actual = JSON.parse(readFileSync(resolve(cwd(), '../scripts/fixtures/1688-chrome-renderer-observations-20261203.json'), 'utf8'));
  const observation = actual.records.find((record) => record.offer_id === '1098078728971');
  const create = (node) => {
    const element = document.createElement(node.tag);
    element.className = (node.classes || []).join(' ');
    element.getClientRects = () => node.visible ? [{}] : [];
    if (node.children?.length) node.children.forEach((child) => element.append(create(child)));
    else element.textContent = node.rendered_text_shape || '';
    return element;
  };
  for (const region of observation.price_regions) {
    const module = document.createElement('div'); module.className = 'module-od-main-price';
    module.append(create(region)); document.body.append(module);
  }
  const scoped = context.VietTrungSkuExtractor.openProductDocument(document);
  const result = context.VietTrung1688RenderedPrice.read(scoped);
  expect(result.observed_prices.map((row) => row.raw_numeric_text)).toEqual(['753.631', '692.525', '631.420']);
  expect(result.observed_prices.every((row) => row.currency === null)).toBe(true);
  expect(result.price_cny).toBeNull();
  expect(result.quantity_price_tiers).toHaveLength(0);
  expect(observation.frame_observations.find((frame) => frame.matches_offer)?.url).toBe('https://air.1688.com/app/upkg-solution/od-panel/sku-panel.html');
});

it('keeps explicitly labelled VND separate, supports bounded CNY tiers and rejects cross-offer frame merges', () => {
  const parser = context.VietTrung1688RenderedPrice;
  expect(parser.currencyFor('₫')).toBe('VND');
  expect(parser.amountFor('753.631', 'VND')).toBe(753631);
  expect(parser.amountFor('753.631', null)).toBeNull();
  expect(priceForQuantity({ quantity: 450, productTiers: [{ minimum_quantity: 300, maximum_quantity: 399, price_cny: 10 }] })).toBeNull();
  const incoming = context.VietTrungProductContract.normalizeProduct({ url: 'https://detail.1688.com/offer/999.html' });
  expect(() => context.VietTrungProductContract.mergeSameOffer(null, incoming, { url })).toThrow('FRAME_PRODUCT_ID_MISMATCH');
});

it('extracts an exact price, real title, seller, MOQ, unit and provenance independently', () => {
  put(state({ salePrice: '12.50', beginAmount: 3, unit: '件', hasSku: false }));
  const result = extract();
  expect(result).toMatchObject({ product_id: '123', title: 'Test product', seller_name: 'Test company', price_cny: 12.5, minimum_quantity: 3, sales_unit: '件', extraction_status: 'success', has_variants: false });
  expect(result.field_sources.state.verification_status).toBe('matched_offer_id');
});

it('keeps a range separate from a purchase price', () => {
  put(state({ offerPrice: '￥12.50～18.20', hasSku: false }));
  const result = extract();
  expect(result.price_cny).toBeNull();
  expect(result.min_price_cny).toBe(12.5);
  expect(result.max_price_cny).toBe(18.2);
  expect(mapExtensionProduct(result).price_cny).toBeNull();
});

it('never treats a foreign or unrecognized state/SKU currency as CNY', () => {
  for (const currency of ['VND', 'EUR']) {
    put(state({ salePrice: '753.631', currency, hasSku: false }));
    expect(extract().price_cny).toBeNull();
  }
  document.body.innerHTML = '<div class="sku-selection"><div data-sku-id="6073986641828" data-price="753631" data-currency="VND"></div></div>';
  expect(extract().skus[0].price_cny).toBeNull();
});

it('reads scoped DOM SKU IDs without inventing combinations or prices', () => {
  document.body.innerHTML = `<h1>DOM product</h1><div data-property-name="颜色"><button data-value-id="r" title="红">红</button></div>
    <div class="sku-selection"><div data-sku-id="dom-real" data-prop-path="颜色:r" data-price="23.5" data-stock="0"><img src="https://img.test/r.jpg"></div></div>`;
  const result = extract();
  expect(result.skus).toHaveLength(1);
  expect(result.skus[0]).toMatchObject({ sku_id: 'dom-real', price_cny: 23.5, availability: false });
  expect(result.skus[0].attributes[0].value).toBe('红');
});

it('walks open roots and records price structure without reading closed roots or accepting unknown prices', () => {
  // Mechanical DOM/privacy check only; this is not a capture of either real offer.
  const host = document.createElement('section'); document.body.append(host);
  const root = host.attachShadow({ mode: 'open' });
  root.innerHTML = '<div class="price-now"><span>￥</span><span>12 50</span><span>CANARY_PRIVATE_NAME 0987654321</span></div>';
  const closedHost = document.createElement('section'); document.body.append(closedHost);
  closedHost.attachShadow({ mode: 'closed' }).innerHTML = '<span>CLOSED_CANARY_SECRET</span>';
  const result = extract();
  expect(result.diagnostics.dom_evidence.shadow_roots).toHaveLength(1);
  expect(result.diagnostics.dom_evidence.price_regions[0].matched_region_selectors).toContain('.price-now');
  expect(result.price_cny).toBeNull();
  expect(JSON.stringify(result.diagnostics.dom_evidence)).not.toMatch(/CANARY_PRIVATE_NAME|0987654321|CLOSED_CANARY_SECRET/);
});

it('accepts JSON-LD prices only for the same offer and CNY', () => {
  put({ '@type': 'Product', url, name: 'Structured product', image: ['https://img.test/a.jpg'], offers: { price: '25', priceCurrency: 'CNY' } });
  expect(extract()).toMatchObject({ title: 'Structured product', price_cny: 25, sku_extraction_complete: false });
  put({ '@type': 'Product', url: url.replaceAll('123', '999'), offers: { price: '1', priceCurrency: 'CNY' } });
  expect(extract().price_cny).toBeNull();
});

it('uses wholesale tiers with their minimum quantity', () => {
  put(state({ hasSku: false, priceModel: { currentPrices: [{ beginAmount: 2, price: '15' }, { beginAmount: 10, price: '12' }] } }));
  const result = extract();
  expect(result.minimum_quantity).toBe(2);
  expect(priceForQuantity({ quantity: 1, productTiers: result.quantity_price_tiers })).toBeNull();
  expect(priceForQuantity({ quantity: 10, productTiers: result.quantity_price_tiers })).toBe(12);
});

it('preserves only verified multi-group combinations, images and sold out stock', () => {
  put(state({ skuModel: {
    skuProps: [{ prop: '颜色', values: [{ id: 'r', value: '红', imageUrl: '//img.test/red.jpg' }] }, { prop: '尺寸', values: [{ id: 'l', value: 'L' }] }],
    skuInfoMap: { '红>L': { skuId: 's1', price: 20, amountOnSale: 0 } },
  } }));
  const result = extract();
  expect(result.skus).toHaveLength(1);
  expect(result.skus[0]).toMatchObject({ sku_id: 's1', availability: false, stock: 0, image: 'https://img.test/red.jpg', price_cny: 20 });
  expect(result.skus[0].attributes).toHaveLength(2);
  expect(result.sku_extraction_complete).toBe(true);
});

it('keeps unknown variants partial and never uses company metadata as product title', () => {
  put({ offerId: '123', companyName: 'Only company' });
  const result = extract();
  expect(result.title).toBeNull();
  expect(result.sku_extraction_complete).toBe(false);
  expect(result.missing_fields).toContain('skus');
});

it('keeps known variant groups partial when no SKU ID is supplied', () => {
  put(state({ skuModel: { skuProps: [{ prop: '型号', values: [{ value: 'A' }] }] } }));
  // Group data alone never establishes a verified combination.
  const result = extract();
  expect(result.skus).toHaveLength(0);
  expect(result.sku_extraction_complete).toBe(false);
});

it('rejects other offer state, including nested recommendations', () => {
  put({ offerId: '999', subject: 'Wrong', salePrice: '1', skuModel: { skuInfoMap: { A: { skuId: 'wrong' } } } });
  expect(extract().price_cny).toBeNull();
  expect(extract().skus).toHaveLength(0);
  put(state({ related: { offerId: '999', salePrice: '1', subject: 'Wrong' } }));
  expect(extract().price_cny).toBeNull();
});

it('does not rebind another offer or SKU model to the verified iframe offer', () => {
  put({ offerId: '999', skuBase: { props: [], skus: [{ skuId: '6073986641828' }] } });
  const result = context.VietTrungSkuExtractor.extract1688(document, 'https://detail.1688.com/offer/123.html?eSkuId=6073986641828', [], { frameContext: true });
  expect(result.skus).toHaveLength(0);
  expect(result.selected_sku_id).toBeNull();
});

it('separates a stable DOM snapshot from normalized completeness and keeps absent data bounded', async () => {
  vi.useFakeTimers();
  context.setInterval = setInterval; context.clearInterval = clearInterval; context.Date = Date;
  put(state());
  let finished = false;
  const pending = context.HothonglogicProductScraper.extractProductInfoAsync().then((result) => { finished = true; return result; });
  await vi.advanceTimersByTimeAsync(2500);
  expect(finished).toBe(true);
  expect((await pending).diagnostics.wait).toMatchObject({ settled: true, scope: 'dom_observation', normalized_complete: false });
  put(state({ salePrice: 19, hasSku: false }));
  const fresh = context.HothonglogicProductScraper.extractProductInfoAsync();
  await vi.advanceTimersByTimeAsync(2500);
  expect((await fresh).price_cny).toBe(19);
  document.body.innerHTML = '';
  const incomplete = context.HothonglogicProductScraper.extractProductInfoAsync();
  await vi.advanceTimersByTimeAsync(16000);
  expect((await incomplete).diagnostics.wait).toMatchObject({ settled: false, reason: 'data_wait_timeout_not_proof_of_absence' });
});

it('supplements gaps without weakening verified data or mixing offers', () => {
  const primary = { normalized_url: url, title: 'Verified', price_cny: 20, skus: [{ sku_id: 's1' }], status: 'partial', missing_fields: ['images'] };
  const fallback = { normalized_url: url, title: 'Weak', price_cny: 1, images: ['https://img.test/a.jpg'], skus: [] };
  expect(supplementProduct(primary, fallback, url)).toMatchObject({ title: 'Verified', price_cny: 20, skus: [{ sku_id: 's1' }], images: fallback.images });
  expect(supplementProduct(primary, { ...fallback, normalized_url: url.replaceAll('123', '999') }, url)).toBe(primary);
  expect(sameProduct(url, 'https://detail.1688.com/offer/123.html')).toBe(true);
});

it('never applies product tiers or a previous price to a SKU with its own pricing', () => {
  const productTiers = [{ minimum_quantity: 1, price_cny: 1 }];
  expect(priceForQuantity({ sku: { price_cny: 20 }, productTiers, quantity: 10 })).toBe(20);
  expect(priceForQuantity({ sku: {}, productTiers, fallbackPrice: 99, quantity: 10 })).toBeNull();
  expect(priceForQuantity({ sku: { quantity_price_tiers: [{ minimum_quantity: 5, price_cny: 15 }] }, productTiers, quantity: 5 })).toBe(15);
});
