import { getCart } from '../storage/cart.js';
import { normalizeCartItem, summary, money, safeUrl, draftPayload, repriceCart } from './model.js';
import { escapeHtml as esc, showStatus } from './ui.js';
import { getProductRows } from './product.js';
const $ = id => document.getElementById(id);
let cart = [];
export const cartSummary = () => summary(cart);
export const buildDraftPayload = id => draftPayload(cart, id);
let writes = Promise.resolve();
const mutate = change => { const task = writes.then(async () => { const before=await getCart(); cart = before.map(normalizeCartItem); await change(cart); repriceCart(cart); const response=await chrome.runtime.sendMessage({action:'STAFF_CART_SAVE',expected:before,cart}); if(!response?.success)throw new Error('Giỏ hàng vừa thay đổi. Đã tải lại; vui lòng thử thao tác lại.'); renderCart(); }); writes = task.catch(e => { showStatus(e.message, 'error'); void loadCart(); }); return task; };
export async function loadCart() { cart = (await getCart()).map(normalizeCartItem); renderCart(); }
function renderCart() {
    const stats = summary(cart);
    $('cartBadge').textContent = cart.length;
    $('navCartCount').textContent = cart.length || '';
    $('cartCount').textContent = cart.length;
    $('emptyCart').hidden = cart.length > 0;
    $('cartSummary').hidden = cart.length === 0;
    $('selectedCount').textContent = `Đã chọn: ${stats.count} sản phẩm`;
    $('totalItems').textContent = `Tổng số lượng: ${stats.quantity}`;
    $('totalAmount').textContent = money(stats.total);
    $('selectAllProducts').checked = cart.length > 0 && stats.count === cart.length;
    $('selectAllProducts').indeterminate = stats.count > 0 && stats.count < cart.length;
    const groups = new Map();
    cart.forEach((item, index) => { const key = JSON.stringify([item.platform, item.shop_source?.shop_id || item.seller_url || item.seller_name || `unknown-${index}`]); if (!groups.has(key))
        groups.set(key, []); groups.get(key).push({ item, index }); });
    $('cartItems').innerHTML = [...groups.values()].map(rows => `<article class="shop-group"><div class="shop-heading"><input type="checkbox" data-group="${rows.map(r => r.index).join(',')}" aria-label="Chọn cửa hàng" ${rows.every(r => r.item.selected !== false) ? 'checked' : ''}><a ${safeUrl(rows[0].item.seller_url) ? `href="${esc(safeUrl(rows[0].item.seller_url))}" target="_blank" rel="noopener noreferrer"` : ''}>${esc(rows[0].item.seller_name || 'Chưa xác định cửa hàng')}${safeUrl(rows[0].item.seller_url) ? ' ↗' : ''}</a><small>${rows.length} sản phẩm</small></div>${rows.map(({ item: i, index }) => `<div class="cart-row"><input type="checkbox" data-select="${index}" aria-label="Chọn sản phẩm ${index + 1}" ${i.selected !== false ? 'checked' : ''}><img class="cart-image" ${safeUrl(i.main_image) ? `src="${esc(safeUrl(i.main_image))}"` : ''} alt="Ảnh sản phẩm" referrerpolicy="no-referrer"><div><a class="cart-title" href="${esc(safeUrl(i.source_url))}" target="_blank" rel="noopener noreferrer" title="${esc(i.title)}">${esc(i.title)}</a><div class="cart-variant">${esc(i.variant || [i.selected_color, i.selected_size].filter(Boolean).join(' / ') || 'Chưa có phân loại')} ${i.selected_sku_id ? '· SKU ' + esc(i.selected_sku_id) : ''}</div><div class="cart-price">${esc(money(i.price_cny))}</div>${i.needs_review ? '<small>Cần kiểm tra dữ liệu giỏ hàng cũ</small>' : ''}${i.validation_error ? '<small>' + esc(i.validation_error) + '</small>' : ''}</div><div class="cart-actions"><div class="stepper"><button data-step="${index}" data-delta="-1" aria-label="Giảm sản phẩm ${index + 1}">−</button><input type="number" min="1" max="100000" value="${i.quantity}" data-quantity="${index}" aria-label="Số lượng sản phẩm ${index + 1}"><button data-step="${index}" data-delta="1" aria-label="Tăng sản phẩm ${index + 1}">+</button></div><strong>${esc(money(i.price_cny == null ? null : Math.round(i.price_cny * 1e6) * i.quantity / 1e6))}</strong><button class="icon-control" data-remove="${index}" aria-label="Xóa sản phẩm ${index + 1}">×</button></div><details class="cart-details"><summary>Ghi chú và chỉnh sửa thông tin</summary>${['title', 'source_url', 'selected_color', 'selected_size'].map(f => `<label>${({ title: 'Tên sản phẩm', source_url: 'Link sản phẩm', selected_color: 'Màu / mẫu', selected_size: 'Kích thước' })[f]}<input data-edit="${index}" data-field="${f}" value="${esc(i[f] || '')}"></label>`).join('')}<label>Ghi chú<textarea maxlength="200" data-edit="${index}" data-field="note">${esc(i.note || '')}</textarea></label></details></div>`).join('')}</article>`).join('');
    $('cartItems').querySelectorAll('[data-select]').forEach(el => el.onchange = () => mutate(items => { items[el.dataset.select].selected = el.checked; }));
    $('cartItems').querySelectorAll('[data-group]').forEach(el => el.onchange = () => mutate(items => { for (const i of el.dataset.group.split(','))
        items[i].selected = el.checked; }));
    $('cartItems').querySelectorAll('[data-remove]').forEach(el => el.onclick = () => mutate(items => { items.splice(Number(el.dataset.remove), 1); }));
    $('cartItems').querySelectorAll('[data-edit]').forEach(el => el.onchange = () => mutate(items => { const i = items[el.dataset.edit]; if (el.dataset.field === 'source_url' && !safeUrl(el.value))
        throw new Error('Link sản phẩm không hợp lệ.'); i[el.dataset.field] = el.value; if (['selected_color', 'selected_size'].includes(el.dataset.field)) {
        i.selected_sku_id = null;
        i.price_cny = null;
        i.variant = '';
        i.needs_review = true;
    } }));
    $('cartItems').querySelectorAll('[data-step]').forEach(el => el.onclick = () => updateQuantity(Number(el.dataset.step), Math.max(1, cart[el.dataset.step].quantity + Number(el.dataset.delta))));
    $('cartItems').querySelectorAll('[data-quantity]').forEach(el => el.onchange = () => updateQuantity(Number(el.dataset.quantity), Number(el.value)));
    document.dispatchEvent(new Event('cart-rendered'));
}
function updateQuantity(index, quantity) { return mutate(items => { const item = items[index]; if (!Number.isSafeInteger(quantity) || quantity < 1 || quantity > 100000)
    throw new Error('Số lượng không hợp lệ.'); const sku = item.skus?.find(s => s.sku_id === item.selected_sku_id); if (sku?.availability === false || sku?.stock != null && quantity > Number(sku.stock))
    throw new Error('Số lượng vượt tồn kho hoặc SKU ngừng bán.'); item.quantity = quantity; }); }
export async function initializeCart() {
    await loadCart();
    $('addToCartBtn').onclick = async () => { try {
        const rows = getProductRows();
        await mutate(items => { items.push(...rows); });
        showStatus('Đã thêm vào giỏ hàng', 'success');
    }
    catch (e) {
        showStatus(e.message, 'error');
    } };
    $('selectAllProducts').onchange = e => mutate(items => items.forEach(i => { i.selected = e.target.checked; }));
    $('clearCartBtn').onclick = () => mutate(items => { for (let i = items.length - 1; i >= 0; i--)
        if (items[i].selected !== false)
            items.splice(i, 1); });
}
