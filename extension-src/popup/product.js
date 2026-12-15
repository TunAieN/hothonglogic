import { safeUrl, money, quote, cartRow, variantLabel } from './model.js';
import { escapeHtml as esc } from './ui.js';
const $ = id => document.getElementById(id);
let currentProduct = null, selectedSku = null, selection = {}, wholesale = {}, generation = 0, activeTabId = null, loading = false;
let exchangeRate = null;
let skuGeneration = 0, skuLoading = false;
export function setExchangeRate(rate) { exchangeRate = rate; renderPrice(); }
export const getCurrentProduct = () => currentProduct;
export const getActiveTabId = () => activeTabId;
const imageMarkup = url => safeUrl(url) ? `<img src="${esc(safeUrl(url))}" referrerpolicy="no-referrer" alt="">` : '';
export function getProductRows() {
    if (loading || skuLoading || !currentProduct?.title)
        throw new Error('Chưa có dữ liệu sản phẩm sẵn sàng.');
    const note = $('note').value.trim();
    if (currentProduct.platform === '1688' && currentProduct.skus?.length) {
        const entries = currentProduct.skus.map(s => ({ sku: s, quantity: Number(wholesale[s.sku_id] || 0) })).filter(r => r.quantity > 0);
        const total = entries.reduce((n, r) => n + r.quantity, 0);
        if (!entries.length)
            throw new Error('Chọn số lượng cho ít nhất một SKU.');
        return entries.map(r => cartRow(currentProduct, r.sku, r.quantity, note, total));
    }
    if (currentProduct.has_variants && !selectedSku)
        throw new Error('Chọn đầy đủ phân loại đã xác minh.');
    return [cartRow(currentProduct, selectedSku, Number($('quantity').value), note)];
}
function setImage(url) {
    const value = safeUrl(url);
    $('productImage').hidden = !value;
    $('imageError').hidden = !!value;
    if (value)
        $('productImage').src = value;
    else
        $('productImage').removeAttribute('src');
}
function renderPrice() {
    if (!currentProduct)
        return;
    const p = currentProduct;
    const q = quote(p, selectedSku, Number($('quantity').value));
    $('productPrice').textContent = money(q.price);
    $('convertedPrice').textContent = exchangeRate && q.price != null ? `≈ ${Math.round(q.price * exchangeRate).toLocaleString('vi-VN')} VNĐ (tỷ giá ${exchangeRate.toLocaleString('vi-VN')})` : '';
    $('stock').textContent = selectedSku?.stock != null ? `Tồn kho: ${selectedSku.stock.toLocaleString('vi-VN')}` : 'Chưa xác định tồn kho';
    $('skuStatus').textContent = q.error || (selectedSku ? `SKU: ${selectedSku.sku_id || 'Chưa xác định'} · ${variantLabel(selectedSku)}` : p.has_variants ? 'Chọn đầy đủ phân loại để xác định SKU.' : 'Giá từ nguồn cần được xác nhận tại form Admin.');
    if (skuLoading) $('skuStatus').textContent = 'Đang lấy giá cho phân loại đã chọn…';
    try {
        const rows = getProductRows();
        const complete = rows.every(r => r.price_cny != null);
        $('productSubtotal').textContent = complete ? money(rows.reduce((n, r) => n + Math.round(r.price_cny * 1e6) * r.quantity, 0) / 1e6) : 'Chưa xác định';
        $('addToCartBtn').disabled = false;
    }
    catch {
        $('productSubtotal').textContent = 'Chưa xác định';
        $('addToCartBtn').disabled = true;
    }
}
function renderVariants() {
    const p = currentProduct, skus = p.skus || [], groups = p.attribute_groups || [];
    const wholesaleMode = p.platform === '1688' && skus.length > 0;
    $('quantityArea').hidden = wholesaleMode;
    $('variantGroups').hidden = wholesaleMode;
    $('wholesaleSkus').hidden = !wholesaleMode;
    if (wholesaleMode) {
        const total = Object.values(wholesale).reduce((n, q) => n + Number(q || 0), 0);
        $('wholesaleSkus').innerHTML = '<h3>Chọn phân loại và số lượng</h3>' + skus.map((s, i) => `<div class="wholesale-row">${imageMarkup(s.image || p.main_image)}<div><strong title="${esc(s.sku_id)}">${esc(variantLabel(s) || 'Chưa lấy được tên phân loại')}</strong><small class="price">${esc(money(quote(p, s, Math.max(1, Number(wholesale[s.sku_id] || 0)), total).price))}</small><small>Kho: ${esc(s.stock ?? 'Chưa xác định')}</small></div><div class="stepper"><button data-wholesale-step="${i}" data-delta="-1" aria-label="Giảm SKU ${i + 1}">−</button><input type="number" min="0" max="100000" data-wholesale="${i}" value="${esc(wholesale[s.sku_id] || 0)}" aria-label="Số lượng SKU ${i + 1}" ${s.availability === false ? 'disabled' : ''}><button data-wholesale-step="${i}" data-delta="1" aria-label="Tăng SKU ${i + 1}">+</button></div></div>`).join('');
        $('wholesaleSkus').querySelectorAll('[data-wholesale]').forEach(input => input.onchange = () => { wholesale[skus[input.dataset.wholesale].sku_id] = Number(input.value); renderVariants(); renderPrice(); });
        $('wholesaleSkus').querySelectorAll('[data-wholesale-step]').forEach(button => button.onclick = () => { const key = skus[button.dataset.wholesaleStep].sku_id; wholesale[key] = Math.max(0, Number(wholesale[key] || 0) + Number(button.dataset.delta)); renderVariants(); renderPrice(); });
        return;
    }
    $('wholesaleSkus').replaceChildren();
    $('variantGroups').innerHTML = groups.map((g, gi) => `<div class="variant-group"><div class="variant-label">${esc(g.name)}</div><div class="chips">${g.values.map((v, vi) => {
        const possible = !p.sku_extraction_complete || skus.some(s => s.availability !== false && s.attributes?.some(a => a.group_id === g.group_id && a.value_id === v.value_id) && Object.entries(selection).filter(([id]) => id !== g.group_id).every(([id, val]) => s.attributes?.some(a => a.group_id === id && a.value_id === val)));
        return `<button class="chip ${selection[g.group_id] === v.value_id ? 'active' : ''}" data-group="${gi}" data-value="${vi}" ${v.availability === false || !possible ? 'disabled' : ''}>${imageMarkup(v.image)}${esc(v.label)}</button>`;
    }).join('')}</div></div>`).join('');
    if (!groups.length && skus.length)
        $('variantGroups').innerHTML = '<div class="chips">' + skus.map((s, i) => `<button class="chip ${s === selectedSku ? 'active' : ''}" data-sku="${i}" ${s.availability === false ? 'disabled' : ''}>${imageMarkup(s.image)}${esc(variantLabel(s) || s.sku_id)}</button>`).join('') + '</div>';
    $('variantGroups').querySelectorAll('[data-group]').forEach(b => b.onclick = () => { const g = groups[b.dataset.group], v = g.values[b.dataset.value]; if (selection[g.group_id] === v.value_id)
        delete selection[g.group_id];
    else
        selection[g.group_id] = v.value_id; selectedSku = groups.every(g => selection[g.group_id]) ? skus.find(s => s.availability !== false && groups.every(g => s.attributes?.some(a => a.group_id === g.group_id && a.value_id === selection[g.group_id]))) || null : null; selectionChanged(); });
    $('variantGroups').querySelectorAll('[data-sku]').forEach(b => b.onclick = () => { selectedSku = skus[b.dataset.sku]; selectionChanged(); });
}
function selectionChanged() {
    ++skuGeneration;
    skuLoading = false;
    setImage(selectedSku?.image || currentProduct.main_image);
    renderVariants();
    renderPrice();
    document.dispatchEvent(new Event('product-rendered'));
    if (selectedSku && quote(currentProduct, selectedSku, Number($('quantity').value)).price == null && /^(taobao|tmall)$/i.test(currentProduct.platform))
        void refreshSelectedSku();
}
async function refreshSelectedSku() {
    const seq = skuGeneration, page = generation, product = currentProduct, skuId = selectedSku.sku_id;
    skuLoading = true;
    renderPrice();
    try {
        const response = await chrome.runtime.sendMessage({ action: 'ADMIN_REFRESH_SKU', tab_id: activeTabId, sku_id: skuId, request_id: crypto.randomUUID() });
        if (seq !== skuGeneration || page !== generation) return;
        const fresh = response?.data;
        const sku = fresh?.skus?.find(s => s.sku_id === skuId);
        if (!response?.success || fresh.product_id !== product.product_id || fresh.platform !== product.platform || fresh.selected_sku_id !== skuId || !sku)
            throw new Error('SKU_REFRESH_FAILED');
        // Only replace the verified SKU. Never copy a product-wide price to another SKU.
        currentProduct = { ...product, skus: product.skus.map(s => s.sku_id === skuId ? { ...s, ...sku } : s) };
        selectedSku = currentProduct.skus.find(s => s.sku_id === skuId);
    } catch {
        if (seq === skuGeneration && page === generation) {
            $('productMessage').hidden = false;
            $('productMessage').textContent = 'Chưa lấy được giá phân loại đã chọn. Kiểm tra đăng nhập hoặc xác minh trên trang nguồn rồi thử lại.';
        }
    } finally {
        if (seq === skuGeneration && page === generation) {
            skuLoading = false;
            renderVariants();
            renderPrice();
            document.dispatchEvent(new Event('product-rendered'));
        }
    }
}
export function productDiagnostic() {
    const p = currentProduct;
    return { price_cny: p ? quote(p, selectedSku, Number($('quantity').value)).price : null, tab_id: activeTabId, request_id: p?.request_id || null, platform: p?.platform || null, product_id: p?.product_id || null, title: p?.title || null, seller_name: p?.seller_name || null, selected_sku_id: selectedSku?.sku_id || null, source_selected_sku_id: p?.selected_sku_id || null, selected_sku_ids: (p?.skus || []).filter(s => wholesale[s.sku_id] > 0).map(s => s.sku_id), sku_count: p?.skus?.length || 0, priced_skus: p?.skus?.filter(s => s.price_cny != null || s.quantity_price_tiers?.length).length || 0, unpriced_skus: p?.skus?.filter(s => s.price_cny == null && !s.quantity_price_tiers?.length).length || 0, stocked_skus: p?.skus?.filter(s => s.stock != null).length || 0, stock: selectedSku?.stock ?? null, image_count: p?.images?.length || 0, detail_image_count: p?.detail_images?.length || 0, extracted_at: p?.extracted_at || null, extraction_status: p?.extraction_status || 'not_started', missing_fields: p?.missing_fields || [], content_build: p?.admin_diagnostic?.content_build || null, main_samples: p?.admin_diagnostic?.main_samples || 0, frame_merges: p?.admin_diagnostic?.frame_merges || [], price_source: selectedSku?.price_source?.source || p?.field_sources?.price?.source || null };
}
export async function loadCurrentProduct() {
    const seq = ++generation;
    ++skuGeneration;
    skuLoading = false;
    loading = true;
    $('loadingOverlay').hidden = false;
    $('addToCartBtn').disabled = true;
    try {
        const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
        activeTabId = tab?.id;
        const response = await chrome.runtime.sendMessage({ action: 'ADMIN_EXTRACT_PRODUCT', tab_id: tab?.id, request_id: crypto.randomUUID() });
        if (seq !== generation)
            return;
        if (!response?.success || !response.data?.title)
            throw new Error(response?.error || 'NO_PRODUCT');
        const p = response.data;
        const same = currentProduct?.product_id === p.product_id && currentProduct?.platform === p.platform;
        currentProduct = p;
        selection = {};
        selectedSku = p.skus?.find(s => s.sku_id === p.selected_sku_id) || null;
        for (const a of selectedSku?.attributes || [])
            selection[a.group_id] = a.value_id;
        if (!same) {
            wholesale = {};
            $('quantity').value = String(Math.max(1, p.minimum_quantity || 1));
            $('note').value = '';
            $('noteCount').textContent = '0 / 200';
        }
        else
            wholesale = Object.fromEntries((p.skus || []).map(s => [s.sku_id, wholesale[s.sku_id] || 0]));
        loading = false;
        $('productDetails').hidden = false;
        $('platform').textContent = p.platform;
        $('extractionStatus').textContent = p.extraction_status === 'success' ? 'Đã lấy dữ liệu' : p.extraction_status === 'unavailable' ? 'Cần kiểm tra nguồn' : 'Dữ liệu một phần';
        $('extractionStatus').className = 'pill' + (p.extraction_status === 'success' ? '' : ' partial');
        $('updatedAt').textContent = p.extracted_at ? 'Cập nhật: ' + new Date(p.extracted_at).toLocaleString('vi-VN') : '';
        $('productMessage').hidden = p.extraction_status === 'success';
        $('productMessage').textContent = p.diagnostics?.login_evidence || p.diagnostics?.verification_evidence ? 'Trang nguồn yêu cầu đăng nhập hoặc xác minh. Vui lòng hoàn tất trực tiếp trên tab sản phẩm rồi lấy lại dữ liệu.' : 'Dữ liệu chưa đầy đủ. Giá chưa xác minh được giữ là “Chưa xác định”; kiểm tra trang nguồn và lấy lại dữ liệu.';
        $('productTitle').textContent = p.title;
        $('productSeller').textContent = p.seller_name || 'Chưa xác định';
        const seller = safeUrl(p.seller_url);
        if (seller)
            $('productSeller').href = seller;
        else
            $('productSeller').removeAttribute('href');
        $('sourceLink').href = safeUrl(p.source_url);
        $('sourceLink').hidden = !safeUrl(p.source_url);
        $('priceRange').textContent = p.min_price_cny != null ? `Khoảng giá: ${money(p.min_price_cny)}${p.max_price_cny != null ? ' – ' + money(p.max_price_cny) : ' trở lên'}` : '';
        $('moq').textContent = p.minimum_quantity ? `Đặt tối thiểu: ${p.minimum_quantity} ${p.sales_unit || 'sản phẩm'} · Phạm vi: ${p.moq_scope || 'chưa xác định'}` : '';
        setImage(selectedSku?.image || p.main_image);
        for (const [id, images] of [['galleryThumbs', p.gallery_images?.length ? p.gallery_images : p.images || []], ['detailGallery', p.detail_images || []]]) {
            $(id).innerHTML = images.map(url => `<button class="thumbnail" data-image="${esc(safeUrl(url))}" aria-label="Xem ảnh sản phẩm">${imageMarkup(url)}</button>`).join('');
            $(id).querySelectorAll('button').forEach(b => b.onclick = () => setImage(b.dataset.image));
        }
        $('detailImages').hidden = !p.detail_images?.length;
        renderVariants();
        renderPrice();
    }
    catch (error) {
        if (seq !== generation)
            return;
        currentProduct = null;
        selectedSku = null;
        $('productDetails').hidden = true;
        $('sourceLink').hidden = true;
        $('productMessage').hidden = false;
        $('productSubtotal').textContent = 'Chưa xác định';
        $('platform').textContent = 'Nguồn hàng';
        $('updatedAt').textContent = '';
        $('extractionStatus').textContent = 'Chưa lấy được dữ liệu';
        $('extractionStatus').className = 'pill partial';
        $('productMessage').textContent = /UNSUPPORTED/.test(error.message) ? 'Mở trang sản phẩm Taobao, Tmall hoặc 1688 để bắt đầu.' : /CHANGED/.test(error.message) ? 'Trang hoặc SKU đã thay đổi trong lúc lấy dữ liệu. Vui lòng lấy lại dữ liệu.' : 'Không đọc được sản phẩm. Kiểm tra trang nguồn, hoàn tất đăng nhập hoặc xác minh nếu được yêu cầu, rồi thử lại.';
    }
    finally {
        if (seq === generation) {
            loading = false;
            $('loadingOverlay').hidden = true;
            document.dispatchEvent(new Event('product-rendered'));
        }
    }
}
export function initializeProduct() {
    for (const id of ['refreshBtn', 'reloadProduct', 'diagnoseBtn', 'diagnosticReload'])
        $(id).onclick = loadCurrentProduct;
    $('quantity').oninput = renderPrice;
    $('quantityMinus').onclick = () => { $('quantity').value = Math.max(1, Number($('quantity').value) - 1); renderPrice(); };
    $('quantityPlus').onclick = () => { $('quantity').value = Math.min(100000, Number($('quantity').value) + 1); renderPrice(); };
    $('note').oninput = () => { $('noteCount').textContent = `${$('note').value.length} / 200`; };
    $('productImage').onerror = () => { $('productImage').hidden = true; $('imageError').hidden = false; };
    $('imageZoom').onclick = () => { if (!$('productImage').hidden) {
        $('largeImage').src = $('productImage').src;
        $('imageDialog').showModal();
    } };
    $('closeImage').onclick = () => $('imageDialog').close();
}
