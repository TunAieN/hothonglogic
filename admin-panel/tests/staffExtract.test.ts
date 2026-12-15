import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { staffExtract, staffRefreshSku } from '../src/pages/product-lookups/staffExtract';
const id = 'eogpifmekhnhijkljbagjlhjddpgeopi';
const url = 'https://item.taobao.com/item.htm?id=123';
test('SKU refresh sends exact SKU and reports an older Staff worker explicitly', async () => {
    const sendMessage = vi.fn((_id, _message, callback) => callback({ ok: false, error: { code: 'INVALID_EXTERNAL_REQUEST' } }));
    vi.stubGlobal('chrome', { runtime: { sendMessage } });
    await expect(staffRefreshSku(url, '22')).rejects.toMatchObject({ code: 'UPDATE_REQUIRED' });
    expect(sendMessage).toHaveBeenCalledWith(id, { type: 'STAFF_SKU_REFRESH', protocol_version: '1.0', product_url: url, sku_id: '22' }, expect.any(Function));
});
beforeEach(() => { vi.stubEnv('VITE_STAFF_EXTENSION_ID', id); });
afterEach(() => { vi.unstubAllGlobals(); vi.unstubAllEnvs(); vi.useRealTimers(); });
test('missing config differs from an unavailable browser/installation', async () => {
    vi.stubEnv('VITE_STAFF_EXTENSION_ID', ''); await expect(staffExtract(url)).rejects.toMatchObject({ code: 'UNCONFIGURED' });
    vi.stubEnv('VITE_STAFF_EXTENSION_ID', id); vi.stubGlobal('chrome', undefined); await expect(staffExtract(url)).rejects.toMatchObject({ code: 'UNAVAILABLE' });
});
test('uses the existing Staff protocol and accepts actual partial source data', async () => {
    const product = { title: 'Actual source', product_id: '123', extraction_status: 'partial' };
    const sendMessage = vi.fn((_id, _message, callback) => callback({ ok: true, product }));
    vi.stubGlobal('chrome', { runtime: { sendMessage } });
    await expect(staffExtract(url)).resolves.toBe(product);
    expect(sendMessage).toHaveBeenCalledWith(id, { type: 'STAFF_PRODUCT_EXTRACT', protocol_version: '1.0', product_url: url }, expect.any(Function));
});
test('transport lastError cannot be reported as extraction success', async () => {
    vi.stubGlobal('chrome', { runtime: { lastError: { message: 'not installed' }, sendMessage: (_id, _message, callback) => callback({ ok: true, product: {} }) } });
    await expect(staffExtract(url)).rejects.toMatchObject({ code: 'UNAVAILABLE' });
});
test('source login error is distinct and incomplete product never reports success', async () => {
    vi.stubGlobal('chrome', { runtime: { sendMessage: (_id, _message, callback) => callback({ ok: false, error: { code: 'STAFF_LOGIN_REQUIRED' } }) } });
    await expect(staffExtract(url)).rejects.toMatchObject({ code: 'STAFF_LOGIN_REQUIRED', message: expect.stringContaining('chưa đăng nhập') });
    vi.stubGlobal('chrome', { runtime: { sendMessage: (_id, _message, callback) => callback({ ok: true, product: { extraction_status: 'blocked' } }) } });
    await expect(staffExtract(url)).rejects.toMatchObject({ code: 'SOURCE_INCOMPLETE' });
});
test('bounded timeout ignores a late callback', async () => {
    vi.useFakeTimers(); let callback;
    vi.stubGlobal('chrome', { runtime: { sendMessage: (_id, _message, cb) => { callback = cb; } } });
    const result = staffExtract(url); const failed = expect(result).rejects.toMatchObject({ code: 'TIMEOUT' });
    await vi.advanceTimersByTimeAsync(45000); await failed;
    callback({ ok: true, product: { title: 'Late', product_id: '123', extraction_status: 'success' } });
    expect(vi.getTimerCount()).toBe(0);
});
