type StaffExtensionResponse = { ok?: boolean; product?: Record<string, unknown>; error?: { code?: string } };
type ChromeRuntimeBridge = { lastError?: { message?: string }; sendMessage: (extensionId: string, message: object, callback: (response?: StaffExtensionResponse) => void) => void };
export class StaffExtensionError extends Error {
    readonly code: string;
    constructor(code: string, message: string) { super(message); this.name = 'StaffExtensionError'; this.code = code; }
}
const sourceErrors: Record<string, string> = {
    STAFF_LOGIN_REQUIRED: 'Staff Extension chưa đăng nhập. Mở tiện ích và đăng nhập tài khoản nhân viên.',
    ADMIN_EXTRACTION_BUSY: 'Staff Extension đang xử lý một sản phẩm khác. Vui lòng thử lại sau.',
    PAGE_LOAD_TIMEOUT: 'Trang nguồn tải quá lâu. Kiểm tra tab sản phẩm rồi thử lại.',
    TAB_CLOSED: 'Tab nguồn đã đóng trước khi lấy xong dữ liệu.',
    INVALID_EXTERNAL_REQUEST: 'Yêu cầu không hợp lệ hoặc origin Admin chưa được Staff Extension cho phép.',
};
export function staffExtract(url: string): Promise<Record<string, unknown>> {
    return staffRequest(url);
}
export function staffRefreshSku(url: string, skuId: string): Promise<Record<string, unknown>> {
    return staffRequest(url, skuId);
}
function staffRequest(url: string, skuId?: string): Promise<Record<string, unknown>> {
    const extensionId = String(import.meta.env.VITE_STAFF_EXTENSION_ID || '').trim();
    const runtime = (globalThis as unknown as { chrome?: { runtime?: ChromeRuntimeBridge } }).chrome?.runtime;
    return new Promise((resolve, reject) => {
        if (!/^[a-p]{32}$/.test(extensionId)) return reject(new StaffExtensionError('UNCONFIGURED', 'Chưa cấu hình Staff Extension ID hợp lệ cho Admin Panel.'));
        if (!runtime?.sendMessage) return reject(new StaffExtensionError('UNAVAILABLE', 'Không tìm thấy Staff Extension. Hãy dùng Chrome đã cài tiện ích nhân viên.'));
        let settled = false;
        const timer = window.setTimeout(() => finish(new StaffExtensionError('TIMEOUT', 'Staff Extension chưa phản hồi. Kiểm tra tab nguồn, đăng nhập hoặc CAPTCHA rồi thử lại.')), 45000);
        const finish = (error?: Error, product?: Record<string, unknown>) => {
            if (settled) return; settled = true; window.clearTimeout(timer);
            if (error) reject(error); else resolve(product!);
        };
        try {
            runtime.sendMessage(extensionId, { type: skuId ? 'STAFF_SKU_REFRESH' : 'STAFF_PRODUCT_EXTRACT', protocol_version: '1.0', product_url: url, ...(skuId ? { sku_id: skuId } : {}) }, response => {
                const transportError = runtime.lastError;
                if (transportError) return finish(new StaffExtensionError('UNAVAILABLE', 'Staff Extension chưa được cài, đang tắt hoặc không phản hồi. Kiểm tra tiện ích nhân viên rồi thử lại.'));
                if (!response?.ok || !response.product) {
                    const code = response?.error?.code || 'EXTRACTION_FAILED';
                    if (skuId && code === 'INVALID_EXTERNAL_REQUEST') return finish(new StaffExtensionError('UPDATE_REQUIRED', 'Staff Extension cần được tải lại để cập nhật chức năng lấy giá theo SKU.'));
                    return finish(new StaffExtensionError(code, sourceErrors[code] || 'Không lấy được dữ liệu nguồn. Mở tab sản phẩm để kiểm tra đăng nhập, CAPTCHA hoặc tình trạng trang nguồn.'));
                }
                const product = response.product;
                if (!product.title || !product.product_id || !['success', 'partial'].includes(String(product.extraction_status)))
                    return finish(new StaffExtensionError('SOURCE_INCOMPLETE', 'Nguồn chưa trả dữ liệu sản phẩm hợp lệ. Kiểm tra đăng nhập hoặc CAPTCHA trên tab nguồn.'));
                finish(undefined, product);
            });
        } catch { finish(new StaffExtensionError('UNAVAILABLE', 'Không kết nối được Staff Extension. Kiểm tra tiện ích nhân viên rồi thử lại.')); }
    });
}
