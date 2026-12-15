import { captureIsolatedExtraction, decodeIsolatedResult } from '../admin-core/isolated-extraction.js';
import { read1688PageState } from '../admin-core/ali1688-main.js';
import { inspect1688Frame } from '../admin-core/ali1688-frame-probe.js';
import { BUILD_INFO } from '../config/build-info.js';
export const productIdentity = value => {
    try {
        const u = new URL(value);
        return `${u.hostname}:${u.pathname.match(/offer\/(\d+)/)?.[1] || u.searchParams.get('offerId') || u.searchParams.get('id') || ''}:${u.searchParams.get('skuId') || u.searchParams.get('eSkuId') || u.searchParams.get('hotSaleSkuId') || ''}`;
    }
    catch {
        return '';
    }
};
export const supportedProductUrl = value => {
    try {
        const u = new URL(value);
        return !u.username && !u.password && ['http:', 'https:'].includes(u.protocol) && ['taobao.com', 'tmall.com', '1688.com'].some(h => u.hostname === h || u.hostname.endsWith('.' + h));
    }
    catch {
        return false;
    }
};
const files = ['shared/1688-rendered-price.js', 'shared/sku-extractor.js', 'shared/product-contract.js', 'content/scraper.js'];
const busy = new Map();
export function extractAdminProduct(tabId, requestId) {
    if (busy.has(tabId))
        return busy.get(tabId);
    const task = run(tabId, requestId).finally(() => busy.delete(tabId));
    busy.set(tabId, task);
    return task;
}
async function run(tabId, requestId) {
    const tab = await chrome.tabs.get(tabId);
    if (!supportedProductUrl(tab.url))
        throw new Error('UNSUPPORTED_PRODUCT_URL');
    const expected = productIdentity(tab.url);
    const offerId = expected.split(':')[1];
    const started = Date.now();
    const guard = async () => { if (Date.now() - started > 55000)
        throw new Error('EXTRACTION_TIMEOUT'); if (productIdentity((await chrome.tabs.get(tabId)).url) !== expected)
        throw new Error('CURRENT_TAB_PRODUCT_CHANGED'); };
    const target = { tabId };
    const inject = async (target) => {
        await chrome.scripting.executeScript({ target, world: 'ISOLATED', files });
        await chrome.scripting.executeScript({ target, world: 'ISOLATED', func: info => { globalThis.VietTrungContentBuild = info; }, args: [BUILD_INFO] });
    };
    const capture = async (target, options = {}) => {
        await guard();
        const results = await chrome.scripting.executeScript({ target, world: 'ISOLATED', func: captureIsolatedExtraction, args: [{ expectedBuildId: BUILD_INFO.build_id, expectedUrl: tab.url, ...options }] });
        const result = decodeIsolatedResult(results, BUILD_INFO.build_id);
        if (/BUILD|CURRENT_TAB/.test(result.error?.code || ''))
            throw new Error(result.error.code);
        return result.data || result.recovery_data;
    };
    await inject(target);
    await chrome.scripting.executeScript({ target, world: 'ISOLATED', files: ['admin-content/observer.js'] });
    let product = await capture(target, { skipWait: true });
    if (!product || product.extraction_status !== 'success')
        product = await capture(target) || product;
    const diagnostic = { request_id: requestId, tab_id: tabId, main_samples: 0, frame_probes: [], frame_merges: [] };
    if (new URL(tab.url).hostname.endsWith('.1688.com')) {
        for (let attempt = 0; attempt < 3; attempt++) {
            await guard();
            const [snapshot] = await chrome.scripting.executeScript({ target, world: 'MAIN', func: read1688PageState, args: [offerId] });
            diagnostic.main_samples++;
            if (snapshot?.result?.states?.length) {
                const next = await capture(target, { skipWait: true, pageStates: snapshot.result.states });
                if (next) {
                    if (product) {
                        const [merged] = await chrome.scripting.executeScript({ target, world: 'ISOLATED', func: (fresh, prior, context) => globalThis.VietTrungProductContract.mergeSameOffer(fresh, prior, context), args: [next, product, { url: tab.url }] });
                        product = merged?.result || next;
                    }
                    else
                        product = next;
                }
            }
            if (attempt < 2)
                await new Promise(r => setTimeout(r, 350));
        }
        try {
            const frames = await chrome.scripting.executeScript({ target: { tabId, allFrames: true }, world: 'ISOLATED', func: inspect1688Frame, args: [offerId] });
            diagnostic.frame_probes = frames.map(f => ({ frame_id: f.frameId, ...f.result }));
            for (const frame of frames) {
                if (!frame.result?.matches_offer || frame.result.url !== 'https://air.1688.com/app/upkg-solution/od-panel/sku-panel.html')
                    continue;
                await guard();
                const frameTarget = { tabId, frameIds: [frame.frameId] };
                const [snapshot] = await chrome.scripting.executeScript({ target: frameTarget, world: 'MAIN', func: read1688PageState, args: [offerId, { allowSkuPanel: true }] });
                await inject(frameTarget);
                const incoming = await capture(frameTarget, { skipWait: true, frameContext: true, productUrl: tab.url, pageStates: snapshot?.result?.states || [], parentObservedCurrencies: [...new Set((product?.observed_prices || []).map(r => r.currency).filter(Boolean))], parentCurrencyUnverified: (product?.observed_prices || []).some(r => !r.currency_verified) });
                if (incoming?.product_id !== offerId)
                    continue;
                const [merged] = await chrome.scripting.executeScript({ target, world: 'ISOLATED', func: (a, b, c) => globalThis.VietTrungProductContract.mergeSameOffer(a, b, c), args: [product || null, incoming, { url: tab.url, frameUrl: frame.result.url, frameId: frame.frameId }] });
                if (merged?.result) {
                    product = merged.result;
                    diagnostic.frame_merges.push(frame.frameId);
                }
            }
        }
        catch {
            diagnostic.frame_probe_error = 'PERMITTED_FRAME_PROBE_UNAVAILABLE';
        }
    }
    await guard();
    if (!product || product.product_id !== offerId)
        throw new Error('PRODUCT_ID_MISMATCH');
    const verifiedOfferPricing = product.quantity_price_policy?.verification_status === 'verified' && product.quantity_price_policy.applies_to_all_skus === true && product.quantity_price_tiers?.length;
    const unpriced = (product.skus || []).filter(s => s.price_cny == null && !s.quantity_price_tiers?.length && !verifiedOfferPricing).length;
    if (unpriced && product.extraction_status === 'success') {
        product.extraction_status = 'partial';
        product.missing_fields = [...new Set([...(product.missing_fields || []), 'sku_prices'])];
    }
    // Keep raw source text for provenance; trim the observed Taobao rating suffix
    // only in the Admin consumer, without changing Customer normalization.
    product.seller_name_original = product.seller_name_original || product.seller_name;
    product.seller_name = product.seller_name?.replace(/\s*\d+(?:\.\d+)?\s*88VIP.*$/u, '').trim() || product.seller_name;
    if (product.shop_source)
        product.shop_source = { ...product.shop_source, shop_name: product.seller_name || product.shop_source.shop_name };
    product.request_id = requestId;
    product.admin_diagnostic = { ...diagnostic, elapsed_ms: Date.now() - started, content_build: BUILD_INFO.build_id };
    return product;
}
