import { extractAdminProduct, productIdentity, supportedProductUrl } from './extraction.js';

// Always own the temporary tab: a source tab can still show an older selected SKU.
export async function refreshAdminSku(sourceTabId, skuId, requestId, extract = extractAdminProduct) {
    const source = await chrome.tabs.get(sourceTabId);
    const expectedSource = productIdentity(source.url);
    return refreshAdminSkuFromUrl(source.url, skuId, requestId, extract, async () => {
        if (productIdentity((await chrome.tabs.get(sourceTabId)).url) !== expectedSource)
            throw new Error('CURRENT_TAB_PRODUCT_CHANGED');
    });
}

// The authenticated Admin Web bridge uses the same fresh-tab reader as the popup.
export async function refreshAdminSkuFromUrl(sourceUrl, skuId, requestId, extract = extractAdminProduct, checkSource = async () => {}) {
    if (!supportedProductUrl(sourceUrl) || typeof skuId !== 'string' || !/^[0-9]{1,40}$/.test(skuId))
        throw new Error('INVALID_SKU_REQUEST');
    const url = new URL(sourceUrl);
    if (!/(^|\.)(taobao|tmall)\.com$/.test(url.hostname))
        throw new Error('UNSUPPORTED_SKU_REFRESH');
    const productId = url.searchParams.get('id');
    if (!productId || !/^[0-9]+$/.test(productId)) throw new Error('INVALID_SKU_REQUEST');
    url.searchParams.delete('eSkuId');
    url.searchParams.delete('hotSaleSkuId');
    url.searchParams.set('skuId', skuId);
    let tab;
    try {
        tab = await chrome.tabs.create({ url: url.href, active: false });
        await new Promise((resolve, reject) => {
            let done = false;
            const finish = error => { if (done) return; done = true; clearTimeout(timer); chrome.tabs.onUpdated.removeListener(listener); error ? reject(error) : resolve(); };
            const listener = (id, info) => { if (id === tab.id && info.status === 'complete') finish(); };
            const timer = setTimeout(() => finish(new Error('PAGE_LOAD_TIMEOUT')), 30000);
            chrome.tabs.onUpdated.addListener(listener);
            chrome.tabs.get(tab.id).then(t => { if (t.status === 'complete') finish(); }).catch(() => finish(new Error('TAB_CLOSED')));
        });
        const product = await extract(tab.id, requestId);
        await checkSource();
        if (String(product.product_id) !== productId || String(product.selected_sku_id) !== skuId || !product.skus?.some(s => String(s.sku_id) === skuId))
            throw new Error('SKU_REFRESH_MISMATCH');
        return product;
    } finally {
        if (tab?.id != null) await chrome.tabs.remove(tab.id).catch(() => {});
    }
}
