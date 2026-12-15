import { productIdentity, refreshSourceReferences, sourcePrice, type EditLine, type SourceProduct } from './orderEditDraft';

export function canRefreshSku(line: EditLine): boolean {
    try { const url = new URL(line.product_link || ''); return ['http:', 'https:'].includes(url.protocol) && /(^|\.)(taobao|tmall)\.com$/.test(url.hostname) && /^\d+$/.test(line.editor.sku_id || '') && Boolean(line.editor.source); }
    catch { return false; }
}
export const skuPriceKey = (line: EditLine) => `${productIdentity(line.product_link)}:${line.editor.sku_id || ''}`;

// Merge only the requested SKU, retaining the rest of the source and the draft.
export function mergeSkuRefresh(line: EditLine, fresh: SourceProduct, lines: EditLine[]): EditLine {
    const id = line.editor.sku_id;
    if (!id || fresh.selected_sku_id !== id || productIdentity(fresh.normalized_url || fresh.source_url) !== productIdentity(line.product_link))
        throw new Error('Giá nguồn không khớp sản phẩm hoặc SKU đang chọn. Không áp dụng kết quả.');
    const sku = fresh.skus?.find(row => row.sku_id === id);
    if (!sku || !line.editor.source?.skus?.some(row => row.sku_id === id)) throw new Error('Nguồn chưa trả dữ liệu cho SKU đang chọn.');
    const freshPrice = sourcePrice(fresh, sku, line.quantity);
    if (freshPrice == null || !Number.isFinite(freshPrice) || freshPrice <= 0) throw new Error('Chưa lấy được giá của SKU đang chọn. Kiểm tra đăng nhập hoặc xác minh trên trang nguồn rồi thử lại.');
    const next: EditLine = { ...line, editor: { ...line.editor, source: { ...line.editor.source, skus: line.editor.source.skus.map(row => row.sku_id === id ? { ...row, ...sku, price_cny: sku.price_cny ?? null, quantity_price_tiers: sku.quantity_price_tiers || [] } : row) }, images: [...new Set([...(line.editor.images || []), ...(sku.image ? [sku.image] : [])])] } };
    const result = refreshSourceReferences([...lines.filter(row => row.key !== line.key), next]).find(row => row.key === line.key)!;
    if (result.editor.reference_price == null || !Number.isFinite(result.editor.reference_price) || result.editor.reference_price <= 0)
        throw new Error('Chưa lấy được giá của SKU đang chọn. Kiểm tra đăng nhập hoặc xác minh trên trang nguồn rồi thử lại.');
    return { ...result, product_image: sku.image || line.product_image };
}
