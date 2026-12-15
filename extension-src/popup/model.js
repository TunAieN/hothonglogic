export const numeric = v => v == null || String(v).trim() === '' || !Number.isFinite(Number(v)) || Number(v) < 0 ? null : Number(v);
export const safeUrl = v => { try {
    const u = new URL(v);
    return ['http:', 'https:'].includes(u.protocol) && !u.username && !u.password ? u.href : '';
}
catch {
    return '';
} };
export const money = v => numeric(v) == null ? 'Chưa xác định' : `${Number(v).toLocaleString('vi-VN', { maximumFractionDigits: 6 })} CNY`;
export const variantLabel = s => s?.attributes?.map(a => `${a.name}: ${a.value}`).join(' / ') || s?.label || '';
export function normalizeCartItem(raw) {
    return { ...raw, price_cny: numeric(raw.price_cny !== undefined ? raw.price_cny : raw.price), main_image: safeUrl(raw.main_image || raw.img), source_url: safeUrl(raw.source_url || raw.normalized_url || raw.url), seller_name: raw.seller_name || raw.seller || '', selected_color: raw.selected_color || raw.color || '', selected_size: raw.selected_size || raw.size || '', quantity: Number.isSafeInteger(Number(raw.quantity)) && Number(raw.quantity) > 0 ? Number(raw.quantity) : 1, needs_review: raw.needs_review || raw.price_cny === undefined || !raw.product_id };
}
export function quote(product, sku, quantity, offerQuantity = quantity) {
    const policy = product.quantity_price_policy || {};
    const own = sku?.quantity_price_tiers || [];
    const offerAllowed = !sku && !product.has_variants && product.sku_extraction_complete || policy.verification_status === 'verified' && policy.applies_to_all_skus === true;
    const tiers = own.length ? own : offerAllowed ? product.quantity_price_tiers || [] : [];
    const mixed = offerQuantity !== quantity;
    const basis = policy.verification_status === 'verified' && policy.quantity_basis === 'offer' && (!mixed || policy.mixed_sku_allowed === true) ? offerQuantity : quantity;
    const tier = [...tiers].filter(t => Number(t.minimum_quantity) <= basis && (t.maximum_quantity == null || basis <= Number(t.maximum_quantity)) && !['conditional_unverified', 'account', 'promotion'].includes(t.eligibility)).sort((a, b) => b.minimum_quantity - a.minimum_quantity)[0];
    const unresolved = product.has_variants || product.platform === '1688' && product.sku_extraction_complete !== true;
    const price = numeric(tier?.price_cny ?? (sku ? sku.price_cny : unresolved ? null : product.price_cny));
    let error = '';
    if (!Number.isSafeInteger(quantity) || quantity < 1 || quantity > 100000)
        error = 'Số lượng phải là số nguyên từ 1 đến 100.000.';
    else if (sku?.availability === false || sku?.stock != null && quantity > Number(sku.stock))
        error = 'Số lượng vượt tồn kho hoặc SKU ngừng bán.';
    else if (quantity < Number(sku?.minimum_quantity || 1))
        error = `SKU cần tối thiểu ${sku.minimum_quantity}.`;
    else if ((product.moq_scope === 'offer' ? offerQuantity : quantity) < Number(product.minimum_quantity || 1))
        error = `Số lượng đặt tối thiểu: ${product.minimum_quantity}.`;
    return { price, tier, error, quantity_basis: tier ? policy.quantity_basis || 'sku' : 'fixed_sku', source: sku?.price_source || product.field_sources?.price || null };
}
export function cartRow(product, sku, quantity, note = '', offerQuantity = quantity) {
    const q = quote(product, sku, quantity, offerQuantity);
    if (q.error)
        throw new Error(q.error);
    const url = new URL(product.normalized_url || product.source_url);
    for (const key of [...url.searchParams.keys()])
        if (!['id', 'offerId'].includes(key))
            url.searchParams.delete(key);
    if (sku?.sku_id)
        url.searchParams.set(product.platform === '1688' ? 'eSkuId' : 'skuId', sku.sku_id);
    return { ...product, id: crypto.randomUUID(), selected: true, source_url: url.href, selected_sku_id: sku?.sku_id || null, spec_id: sku?.spec_id || null, selected_attributes: sku?.attributes || [], variant: variantLabel(sku), selected_color: sku?.color || '', selected_size: sku?.size || '', main_image: sku?.image || product.main_image, price_cny: q.price, price_context: { source: q.source, tier: q.tier, quantity_basis: q.quantity_basis, observed_at: product.extracted_at }, quantity, note, addedAt: new Date().toISOString() };
}
export function summary(items) {
    const selected = items.filter(i => i.selected !== false);
    const complete = selected.every(i => numeric(i.price_cny) != null);
    return { count: selected.length, quantity: selected.reduce((n, i) => n + i.quantity, 0), total: complete ? selected.reduce((n, i) => n + Math.round(i.price_cny * 1e6) * i.quantity, 0) / 1e6 : null };
}
export function repriceCart(items) {
    for (const item of items) {
        if (!item.price_context || !item.product_id)
            continue;
        const total = item.selected === false ? item.quantity : items.filter(i => i.selected !== false && i.platform === item.platform && i.product_id === item.product_id).reduce((n, i) => n + i.quantity, 0);
        const result = quote(item, item.skus?.find(s => s.sku_id === item.selected_sku_id), item.quantity, total);
        item.price_cny = result.error ? null : result.price;
        item.price_context = { ...item.price_context, tier: result.tier, quantity_basis: result.quantity_basis };
        item.validation_error = result.error || null;
    }
    return items;
}
export function draftPayload(items, customerId) {
    const selected = items.filter(i => i.selected !== false);
    if (!customerId || !selected.length)
        throw new Error('Chọn khách hàng và ít nhất một sản phẩm.');
    if (selected.some(i => numeric(i.price_cny) == null))
        throw new Error('Có giá chưa xác định. Lấy lại dữ liệu trước khi chuyển sang form.');
    return { source: 'chrome-extension', draft_id: `ADMIN-${crypto.randomUUID()}`, customer_id: customerId, created_at: new Date().toISOString(), items: selected.map(i => ({ source_item_id: i.id, product_name: i.title, product_link: handoffUrl(i.source_url), product_image: i.main_image, price_cny: i.price_cny, quantity: i.quantity, note: i.note, variant: i.variant, seller: i.seller_name, shop_id: i.shop_source?.shop_id || null, shop_name: i.shop_source?.shop_name || i.seller_name, size: i.selected_size, color: i.selected_color, platform: i.platform, product_id: i.product_id, selected_sku_id: i.selected_sku_id, spec_id: i.spec_id, selected_attributes: i.selected_attributes, shop_source: handoffShop(i.shop_source), price_context: i.price_context ? { source: typeof i.price_context.source === 'string' ? i.price_context.source : i.price_context.source?.source || null, tier: i.price_context.tier, quantity_basis: i.price_context.quantity_basis, observed_at: i.price_context.observed_at } : null, extracted_at: i.extracted_at })) };
}

function handoffUrl(value) {
  if (!safeUrl(value)) return '';
  const url = new URL(value); url.hash = '';
  for (const key of [...url.searchParams.keys()]) if (!['id', 'offerId', 'skuId', 'eSkuId', 'hotSaleSkuId', 'sku_properties', 'shop_id'].includes(key)) url.searchParams.delete(key);
  return url.href;
}
function handoffShop(source) {
  if (!source) return null;
  return Object.fromEntries(['platform','product_id','product_url','source_url','shop_id','shop_url','shop_name','seller_id','collected_at','collection_source','verification_status'].map(key=>[key, ['product_url','source_url','shop_url'].includes(key) ? handoffUrl(source[key]) : source[key] ?? null]));
}
