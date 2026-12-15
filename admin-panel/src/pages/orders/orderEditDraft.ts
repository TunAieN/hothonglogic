import type { OrderItem, OrderItemInput } from '../../shared/types';
import { productSourceReference } from './components/purchaseProductSelection';
export type Attribute = {
    name: string;
    value: string;
    group_id?: string;
    value_id?: string;
};
export type SourceSku = {
    sku_id: string | null;
    label: string;
    attributes: Attribute[];
    price_cny: number | null;
    image?: string;
    stock?: number;
    availability?: boolean;
    minimum_quantity?: number;
    quantity_price_tiers?: Array<{
        minimum_quantity: number;
        maximum_quantity?: number;
        price_cny: number;
        eligibility?: string;
    }>;
};
export type SourceProduct = {
    extraction_status?: string;
    selected_sku_id?: string | null;
    field_sources?: { price?: { verification_status?: string; source?: string } };
    attribute_groups?: Array<{ group_id: string; name: string; values: Array<{ value_id: string | null; label: string; image?: string; availability?: boolean }> }>;
    quantity_price_tiers?: SourceSku['quantity_price_tiers'];
    platform?: string;
    product_id?: string;
    normalized_url?: string;
    source_url?: string;
    title?: string;
    main_image?: string;
    images?: string[];
    price_cny?: number | null;
    has_variants?: boolean;
    sku_extraction_complete?: boolean;
    skus?: SourceSku[];
    minimum_quantity?: number;
    moq_scope?: 'offer' | 'sku' | 'unknown';
    shop_source?: Record<string, unknown>;
    quantity_price_policy?: {
        verification_status?: string;
        quantity_basis?: string;
    };
};
export type EditorMeta = {
    source?: SourceProduct;
    sku_id?: string | null;
    attributes?: Attribute[];
    reference_price?: number | null;
    images?: string[];
    price_confirmed?: boolean;
};
export type EditLine = OrderItemInput & {
    key: string;
    editor: EditorMeta;
    linked?: boolean;
};
export type EditContext = {
    shipping?: {service?:{name:string;eta_min_days?:number;eta_max_days?:number};route_name?:string;status:string}|null;
    revision: string;
    core: boolean;
    products: boolean;
    tracking: boolean;
    receiver_locked: boolean;
    rate: string | null;
    rate_locked: boolean;
    total_cny: string;
    total_vnd: number | null;
    fee: {
        status: string;
        message?: string;
        final_amount_vnd?: number;
    };
    history: Array<{
        id: string;
        action: string;
        name?: string;
        at: string;
    }>;
    items: Array<{
        id: string;
        linked: boolean;
        editor?: EditorMeta | null;
    }>;
};
export const cny = (value: number | string | null | undefined) => value == null || !Number.isFinite(Number(value)) ? 'Chưa xác định' : `${Number(value).toLocaleString('vi-VN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} CNY`;
export const vnd = (value: number | string | null | undefined) => value == null ? 'Chưa xác định' : `${Number(value).toLocaleString('vi-VN')} đ`;
export function productIdentity(url?: string | null) { try {
    const u = new URL(url || '');
    const host = u.hostname;
    const platform = /(^|\.)1688\.com$/.test(host) ? '1688' : /(^|\.)(taobao|tmall)\.com$/.test(host) ? 'taobao' : host;
    return `${platform}:${u.searchParams.get('id') || /\/offer\/(\d+)\.html/.exec(u.pathname)?.[1] || u.pathname}`;
}
catch {
    return '';
} }
export function variantIdentity(url?:string|null){try{const parsed=new URL(url || '');return parsed.searchParams.get('skuId') || parsed.searchParams.get('sku_id') || '';}catch{return '';}}
export function lineIdentity(line: EditLine) { return JSON.stringify([productIdentity(line.product_link), line.shop_id || line.seller || '', line.editor.sku_id || '', (line.editor.attributes || []).map(a => `${a.name}:${a.value}`).sort(), line.size || '', line.color || '']); }
export function fromOrderItem(item: OrderItem, context: EditContext): EditLine { const extra = context.items.find(row => row.id === String(item.id)); const unknown = /Giá tham khảo: Chưa xác định/u.test(item.note || '') && !extra?.editor?.price_confirmed; const attributes = (/^(?:Thuộc tính|Phân loại):\s*([^\r\n]+)/mu.exec(item.note || '')?.[1] || '').split(' / ').flatMap(pair => { const match = /^([^:]+):\s*(.+)$/.exec(pair); return match ? [{ name: match[1].trim(), value: match[2].trim() }] : []; }); return { id: String(item.id), key: String(item.id), product_name: item.product_name, product_link: item.product_link, product_image: item.product_image, quantity: item.quantity, price_cny: unknown ? Number.NaN : item.price_cny, note: item.note, seller: item.seller, shop_id: item.shop_id, shop_name: item.shop_name, size: item.size, color: item.color, editor: extra?.editor || { sku_id: productSourceReference(item).sku, attributes, reference_price: /Giá từ trình duyệt chưa được nhân viên xác nhận/u.test(item.note || '') && !unknown ? item.price_cny : null, images: item.product_image ? [item.product_image] : [] }, linked: extra?.linked }; }
export function splitSystemNote(note: string) { const prefix = /^\[VT-CUSTOMER-REQUEST:[0-9a-f-]{36}:[0-9a-f]{64}\](?:\r?\n|$)/i.exec(note)?.[0] || ''; return { prefix, plain: note.slice(prefix.length).trim() }; }
// Legacy source metadata remains in the payload; only the staff note is edited.
const technicalNoteLine = (line: string) => /^(?:Phân loại:|SKU nguồn:|Thuộc tính:|Shop URL nguồn:|Giá tham khảo(?: - nguồn khai báo)?:|Giá từ trình duyệt chưa được nhân viên xác nhận\.|\[VT-SHOP-SOURCE:)/u.test(line.trim());
export function splitProductNote(note = '') {
    const rows = note.split(/\r?\n/);
    return { plain: rows.filter(row => !technicalNoteLine(row)).join('\n'), metadata: rows.filter(technicalNoteLine).join('\n') };
}
export function withBusinessNote(note: string | null | undefined, plain: string) {
    const original = note || ''; const split = splitProductNote(original);
    return plain === split.plain ? original : [split.metadata, plain].filter(Boolean).join('\n');
}
export function withQuantity(line: EditLine, quantity: number): EditLine { return { ...line, quantity, editor: line.editor.source ? { ...line.editor, reference_price: sourcePrice(line.editor.source, selectedSku(line), quantity) } : line.editor }; }
export function payload(line: EditLine): OrderItemInput { const { key, editor, linked, ...row } = line; void key; return { ...row, ...(!linked ? { editor_json: JSON.stringify(editor) } : {}) }; }
export function selectedSku(line: EditLine) { return line.editor.source?.skus?.find(s => s.sku_id === line.editor.sku_id); }
export function sourcePrice(source: SourceProduct, sku: SourceSku | undefined, quantity: number): number | null { const base = sku ? sku.price_cny : source.price_cny; const tiers = source.quantity_price_policy?.quantity_basis === 'offer' ? source.quantity_price_tiers : sku?.quantity_price_tiers; if (source.quantity_price_policy?.verification_status === 'verified' && ['sku','offer'].includes(source.quantity_price_policy.quantity_basis || '') && tiers) {
    const tier = tiers.filter(t => t.eligibility === 'public' && quantity >= t.minimum_quantity && (!t.maximum_quantity || quantity <= t.maximum_quantity)).sort((a, b) => b.minimum_quantity - a.minimum_quantity)[0];
    if (tier)
        return tier.price_cny;
} return typeof base === 'number' && Number.isFinite(base) ? base : null; }
export function refreshSourceReferences(lines:EditLine[]):EditLine[]{return lines.map(line=>{const source=line.editor.source;if(!source)return line;const quantity=source.quantity_price_policy?.quantity_basis==='offer'?lines.filter(other=>productIdentity(other.product_link)===productIdentity(line.product_link)&&(other.shop_id || other.seller)===(line.shop_id || line.seller)).reduce((sum,other)=>sum+other.quantity,0):line.quantity;return {...line,editor:{...line.editor,reference_price:sourcePrice(source,selectedSku(line),quantity)}};});}
export function lineError(line: EditLine): string | null { if (!line.product_name.trim())
    return 'Vui lòng nhập tên sản phẩm.'; if (!Number.isInteger(line.quantity) || line.quantity < 1)
    return 'Số lượng phải là số nguyên dương.'; if (!Number.isFinite(line.price_cny) || line.price_cny <= 0)
    return 'Vui lòng xác nhận đơn giá lớn hơn 0.'; const source = line.editor.source; const sku = selectedSku(line); if (source?.has_variants && (!source.sku_extraction_complete || !sku))
    return 'Cần lấy đủ dữ liệu nguồn và chọn SKU hợp lệ.'; if (sku?.availability === false || sku?.stock === 0)
    return 'SKU đã hết hàng.'; if (sku?.stock != null && line.quantity > sku.stock)
    return 'Số lượng vượt tồn kho nguồn.'; if (line.quantity < (sku?.minimum_quantity || (source?.moq_scope !== 'offer' ? source?.minimum_quantity : 1) || 1))
    return 'Số lượng chưa đạt mức đặt tối thiểu.'; for (const url of [line.product_link, line.product_image])
    if (url) {
        try {
            if (!['https:', 'http:'].includes(new URL(url).protocol))
                return 'URL chỉ hỗ trợ HTTP/HTTPS.';
        }
        catch {
            return 'URL không hợp lệ.';
        }
    } return null; }
export function chooseSku(line: EditLine, sku: SourceSku): EditLine {
    const reference = sourcePrice(line.editor.source!, sku, line.quantity);
    let link=line.product_link;
    try { const url=new URL(link || ''); if(sku.sku_id && (/(^|\.)(taobao|tmall)\.com$/.test(url.hostname)||variantIdentity(link))){url.searchParams.delete('sku_id');url.searchParams.set('skuId',sku.sku_id);link=url.toString();} } catch { /* URL validation is performed before applying the draft. */ }
    const note=(line.note || '').split(/\r?\n/).filter(part=>! /^(?:SKU nguồn:|Thuộc tính:|Phân loại:)/u.test(part));
    if(sku.sku_id)note.push(`SKU nguồn: ${sku.sku_id}`);
    if(sku.attributes?.length)note.push(`Thuộc tính: ${sku.attributes.map(attribute=>`${attribute.name}: ${attribute.value}`).join(' / ')}`);
    return {...line,product_link:link,note:note.filter(Boolean).join('\n'),price_cny:reference ?? Number.NaN,
      product_image:sku.image || line.editor.source?.main_image || null,
      color:sku.attributes?.find(attribute=>/color|màu|颜色/i.test(attribute.name))?.value || null,
      size:sku.attributes?.find(attribute=>/size|cỡ|尺码/i.test(attribute.name))?.value || null,
      editor:{...line.editor,sku_id:sku.sku_id,attributes:sku.attributes || [],reference_price:reference}};
}
