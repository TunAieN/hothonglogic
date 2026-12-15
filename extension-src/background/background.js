import { initializeExtensionStorage, loadExtensionSettings } from '../storage/settings.js';
import { addCartItem, clearCart, getCart, removeCartItem } from '../storage/cart.js';
import { extractAdminProduct, supportedProductUrl, productIdentity } from './extraction.js';
import { graphqlRequest } from '../api/graphqlClient.js';
import { refreshAdminSku, refreshAdminSkuFromUrl } from './sku-refresh.js';
import { authenticatedStaff, registerHandoff, syncHandoff, syncPendingHandoffs } from './staff-order-sync.js';
chrome.runtime.onInstalled.addListener(() => {
    void chrome.sidePanel.setPanelBehavior({ openPanelOnActionClick: true }).catch(() => { });
    void initializeExtensionStorage();
});
const ownPage = sender => sender.id === chrome.runtime.id && !sender.tab && sender.url?.startsWith(chrome.runtime.getURL(''));
let cartWrites = Promise.resolve();
const cartChange = fn => { const task = cartWrites.then(fn); cartWrites = task.catch(() => { }); return task; };
chrome.runtime.onStartup.addListener(() => { void cartChange(syncPendingHandoffs).catch(() => {}); });
chrome.runtime.onMessage.addListener((request, sender, sendResponse) => {
    if (!ownPage(sender))
        return false;
    const handlers = {
        STAFF_REGISTER_HANDOFF: () => cartChange(() => registerHandoff(request.payload)),
        STAFF_SYNC_PENDING: () => cartChange(syncPendingHandoffs),
        STAFF_CART_SAVE: () => cartChange(async () => {
            const current = await getCart();
            if (!Array.isArray(request.cart) || JSON.stringify(current) !== JSON.stringify(request.expected)) throw new Error('CART_CHANGED');
            await chrome.storage.local.set({ cart: request.cart }); return request.cart;
        }),
        ADMIN_REFRESH_SKU: () => {
            if (!Number.isInteger(request.tab_id) || typeof request.sku_id !== 'string' || typeof request.request_id !== 'string' || request.request_id.length > 80)
                throw new Error('INVALID_REQUEST');
            return refreshAdminSku(request.tab_id, request.sku_id, request.request_id);
        },
        addToCart: () => cartChange(() => addCartItem(request.data)), getCart, clearCart: () => cartChange(clearCart), removeFromCart: () => cartChange(() => removeCartItem(request.index)),
        ADMIN_EXTRACT_PRODUCT: () => {
            if (!Number.isInteger(request.tab_id) || typeof request.request_id !== 'string' || request.request_id.length > 80)
                throw new Error('INVALID_REQUEST');
            return extractAdminProduct(request.tab_id, request.request_id);
        },
    };
    if (!handlers[request.action])
        return false;
    Promise.resolve().then(handlers[request.action]).then(data => sendResponse({ success: true, data })).catch(error => sendResponse({ success: false, error: /^[A-Z_]+$/.test(error.message) ? error.message : 'ADMIN_OPERATION_FAILED' }));
    return true;
});
chrome.storage.onChanged.addListener((changes, area) => { if (area === 'local' && changes.cart) {
    void chrome.action.setBadgeText({ text: changes.cart.newValue?.length ? String(changes.cart.newValue.length) : '' });
    void chrome.action.setBadgeBackgroundColor({ color: '#0064f5' });
} });
export const staffOriginAllowed = origin => ['http://localhost:5174', 'http://127.0.0.1:5174'].includes(origin);
const waitForProductTab = tabId => new Promise((resolve, reject) => {
    let finished = false;
    const finish = error => { if (finished)
        return; finished = true; clearTimeout(timer); chrome.tabs.onUpdated.removeListener(listener); error ? reject(error) : resolve(); };
    const listener = (id, info) => { if (id === tabId && info.status === 'complete')
        finish(); };
    const timer = setTimeout(() => finish(new Error('PAGE_LOAD_TIMEOUT')), 30000);
    chrome.tabs.onUpdated.addListener(listener);
    chrome.tabs.get(tabId).then(tab => { if (tab.status === 'complete')
        finish(); }).catch(() => finish(new Error('TAB_CLOSED')));
});
let externalBusy = false;
chrome.runtime.onMessageExternal.addListener((request, sender, sendResponse) => {
    let origin = '';
    try {
        origin = new URL(sender.url || sender.origin).origin;
    }
    catch { }
    if (staffOriginAllowed(origin) && request?.protocol_version === '1.0' && ['STAFF_CART_SYNC','STAFF_OPEN_CART'].includes(request.type)) {
        (async () => {
            const { actor } = await authenticatedStaff();
            if (String(request.actor_id || '') !== String(actor.id)) throw new Error('STAFF_IDENTITY_MISMATCH');
            if (request.type === 'STAFF_CART_SYNC') {
                if (typeof request.draft_id !== 'string' || !/^[a-zA-Z0-9-]{10,100}$/.test(request.draft_id)) throw new Error('INVALID_REQUEST');
                return cartChange(() => syncHandoff(request.draft_id));
            }
            const tab = await chrome.tabs.create({ url: chrome.runtime.getURL('popup/popup.html?view=cart') });
            return { status: 'opened', actor_id: String(actor.id), tab_id: tab.id };
        })().then(data => sendResponse({ok:true,data})).catch(error => sendResponse({ok:false,error:{code:/^[A-Z_]+$/.test(error.message)?error.message:'CART_SYNC_FAILED'}}));
        return true;
    }
    const skuRefresh = request?.type === 'STAFF_SKU_REFRESH';
    if (!staffOriginAllowed(origin) || !['STAFF_PRODUCT_EXTRACT', 'STAFF_SKU_REFRESH'].includes(request?.type) || request.protocol_version !== '1.0' || !supportedProductUrl(request.product_url)
        || (skuRefresh && (typeof request.sku_id !== 'string' || !/^[0-9]{1,40}$/.test(request.sku_id)))) {
        sendResponse({ ok: false, error: { code: 'INVALID_EXTERNAL_REQUEST' } });
        return false;
    }
    if (externalBusy) {
        sendResponse({ ok: false, error: { code: 'ADMIN_EXTRACTION_BUSY' } });
        return false;
    }
    externalBusy = true;
    (async () => {
        let tab;
        let createdTab = false;
        try {
            const settings = await loadExtensionSettings();
            if (!settings.token)
                throw new Error('STAFF_LOGIN_REQUIRED');
            const auth = await graphqlRequest({ endpoint: settings.apiEndpoint, token: settings.token, query: 'query { me { id } }' });
            if (!auth.me)
                throw new Error('STAFF_LOGIN_REQUIRED');
            if (skuRefresh) {
                const product = await refreshAdminSkuFromUrl(request.product_url, request.sku_id, crypto.randomUUID());
                sendResponse({ ok: true, product });
                return;
            }
            const candidates = await chrome.tabs.query({});
            tab = candidates.find(candidate => supportedProductUrl(candidate.url) && productIdentity(candidate.url) === productIdentity(request.product_url));
            if (!tab) {
                tab = await chrome.tabs.create({ url: request.product_url, active: false });
                createdTab = true;
            }
            await waitForProductTab(tab.id);
            const product = await extractAdminProduct(tab.id, crypto.randomUUID());
            sendResponse({ ok: true, product, tab_id: product.extraction_status === 'success' ? null : tab.id });
            if (createdTab && product.extraction_status === 'success')
                await chrome.tabs.remove(tab.id).catch(() => { });
        }
        catch (error) {
            sendResponse({ ok: false, error: { code: /^[A-Z_]+$/.test(error.message) ? error.message : 'EXTRACTION_FAILED' }, tab_id: tab?.id });
        }
        finally {
            externalBusy = false;
        }
    })();
    return true;
});
