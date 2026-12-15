import test from 'node:test';
import assert from 'node:assert/strict';
import { refreshAdminSku, refreshAdminSkuFromUrl } from '../extension-src/background/sku-refresh.js';

test('Admin URL refresh rejects mismatched product and never reuses an existing tab', async () => {
    const original = globalThis.chrome, removed = [], created = [];
    globalThis.chrome = { tabs: {
        get: async id => { assert.equal(id, 99); return { status: 'complete' }; },
        create: async options => { created.push(options); return { id: 99 }; },
        remove: async id => removed.push(id), onUpdated: { addListener() {}, removeListener() {} },
    } };
    try {
        const p = { product_id: '123', selected_sku_id: '2', skus: [{ sku_id: '2', price_cny: 6.17 }] };
        assert.equal(await refreshAdminSkuFromUrl('https://item.taobao.com/item.htm?id=123&skuId=1', '2', 'r', async () => p), p);
        await assert.rejects(refreshAdminSkuFromUrl('https://item.taobao.com/item.htm?id=123', '2', 'r', async () => ({ ...p, product_id: '999' })), /SKU_REFRESH_MISMATCH/);
        await assert.rejects(refreshAdminSkuFromUrl('https://item.taobao.com/item.htm?id=123', 'bad', 'r'), /INVALID_SKU_REQUEST/);
        assert.equal(created.length, 2); assert.deepEqual(removed, [99, 99]);
        assert.equal(new URL(created[0].url).searchParams.get('skuId'), '2'); assert.equal(created[0].active, false);
    } finally { globalThis.chrome = original; }
});

test('fresh SKU reads use an owned inactive tab, reject wrong SKU, and always close only that tab', async () => {
    const original = globalThis.chrome, removed = [], created = [];
    globalThis.chrome = { tabs: {
        get: async id => ({ id, status: 'complete', url: 'https://item.taobao.com/item.htm?id=123&skuId=1' }),
        create: async options => { created.push(options); return { id: 99 }; },
        remove: async id => removed.push(id),
        onUpdated: { addListener() {}, removeListener() {} },
    } };
    try {
        const p = { product_id: '123', selected_sku_id: '2', skus: [{ sku_id: '2', price_cny: 7.5 }] };
        assert.equal((await refreshAdminSku(1, '2', 'r', async id => { assert.equal(id, 99); return p; })).skus[0].price_cny, 7.5);
        assert.equal(new URL(created[0].url).searchParams.get('skuId'), '2');
        assert.equal(created[0].active, false);
        await assert.rejects(refreshAdminSku(1, '2', 'r', async () => ({ ...p, selected_sku_id: '1' })), /SKU_REFRESH_MISMATCH/);
        await assert.rejects(refreshAdminSku(1, '2', 'r', async () => { throw new Error('FAILED'); }), /FAILED/);
        assert.deepEqual(removed, [99, 99, 99]);
    } finally { globalThis.chrome = original; }
});
