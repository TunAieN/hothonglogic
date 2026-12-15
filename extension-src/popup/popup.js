import { fetchCustomers } from '../api/customers.js';
import { logout } from '../api/authentication.js';
import { graphqlRequest } from '../api/graphqlClient.js';
import { clearAuthSession, getAuthSession, saveAuthSession } from '../auth/auth.js';
import { initializeLoginPanel, STAFF_QUERY, verifyStaff, loginError } from './login-panel.js';
import { loadExtensionSettings, saveExtensionSettings } from '../storage/settings.js';
import { initializeCart, cartSummary, buildDraftPayload, loadCart } from './cart.js';
import { initializeProduct, loadCurrentProduct, productDiagnostic, getActiveTabId, setExchangeRate } from './product.js';
import { closeSidePanel, setupTabs, showStatus, escapeHtml as esc } from './ui.js';
import { renderIcons } from './icons.js';
import { money, safeUrl } from './model.js';
import { BUILD_INFO } from '../config/build-info.js';
const $ = id => document.getElementById(id);
let settings = {}, customers = [], selectedCustomer = null, customerPage = 1, hasMore = false, searchSeq = 0, authSeq = 0, connection = 'Chưa kiểm tra', identity = null;
const go = tab => document.querySelector(`.tab[data-tab="${tab}"]`).click();
let loginPanel, savingLogin = false, verifiedUserId = null, authErrorMessage = '';
const login = () => loginPanel.open(authErrorMessage);
function clearPrivateContext() {
    ++searchSeq;
    customers = [];
    selectedCustomer = null;
    hasMore = false;
    $('customerSearch').value = '';
    renderCustomers();
    updateSummary();
}
function updateSummary() { const s = cartSummary(); $('customerSummary').innerHTML = [['Số sản phẩm', s.count], ['Tổng số lượng', s.quantity], ['Tổng tiền hàng (tham khảo)', money(s.total)], ['Khách hàng', selectedCustomer ? `${selectedCustomer.code} · ${selectedCustomer.name}` : 'Chưa chọn']].map(([k, v]) => `<div class="summary-line"><span>${esc(k)}</span><b>${esc(v)}</b></div>`).join(''); }
function renderCustomers() {
    $('customerResults').innerHTML = customers.map((c, i) => `<button class="customer-card ${selectedCustomer?.id === c.id ? 'active' : ''}" data-customer="${i}"><span class="avatar">${esc(c.name?.split(' ').slice(-2).map(n => n[0]).join('') || '?')}</span><span><strong>${esc(c.name)}</strong><small>Mã: ${esc(c.code)} · SĐT: ${esc(c.phone)}</small></span>${selectedCustomer?.id === c.id ? '<span class="pill">✓ Đã chọn</span>' : ''}</button>`).join('');
    $('customerResults').querySelectorAll('button').forEach(b => b.onclick = () => { selectedCustomer = customers[b.dataset.customer]; renderCustomers(); updateSummary(); });
    $('moreCustomers').hidden = !hasMore;
}
async function searchCustomers(append = false) {
    const seq = ++searchSeq;
    if (!settings.token || !identity) {
        customers = [];
        selectedCustomer = null;
        renderCustomers();
        $('customerStatus').textContent = 'Đăng nhập nhân viên để tìm khách hàng.';
        updateSummary();
        return;
    }
    $('customerStatus').textContent = 'Đang tìm khách hàng…';
    try {
        const result = await fetchCustomers({ endpoint: settings.apiEndpoint, token: settings.token, search: $('customerSearch').value.trim(), page: append ? customerPage + 1 : 1 });
        if (seq !== searchSeq)
            return;
        customerPage = append ? customerPage + 1 : 1;
        customers = append ? [...customers, ...result.data] : result.data;
        hasMore = result.paginatorInfo?.hasMorePages === true;
        $('customerStatus').textContent = customers.length ? `${result.paginatorInfo?.total ?? customers.length} khách hàng` : 'Không tìm thấy khách hàng.';
        renderCustomers();
    }
    catch {
        if (seq === searchSeq) {
            customers = [];
            hasMore = false;
            renderCustomers();
            $('customerStatus').textContent = 'Không tải được khách hàng. Kiểm tra phiên đăng nhập và quyền xem khách hàng.';
        }
    }
}
async function updateAuth() {
    const seq = ++authSeq, session = await getAuthSession();
    settings.token = session.token;
    identity = null;
    $('staffName').textContent = session.token ? 'Đang xác thực' : 'Đăng nhập';
    $('staffRole').textContent = 'Tài khoản nhân viên';
    try {
        const data = await graphqlRequest({ endpoint: settings.apiEndpoint, token: session.token, query: session.token ? STAFF_QUERY : 'query { __typename }' });
        if (seq !== authSeq)
            return;
        connection = 'Kết nối';
        authErrorMessage = '';
        if (session.token) {
            identity = verifyStaff(data.me);
            if (verifiedUserId && verifiedUserId !== identity.id) {
                clearPrivateContext();
                await chrome.storage.local.remove('adminLastHandoff');
            }
            verifiedUserId = identity.id;
            $('staffName').textContent = identity.name;
            $('staffRole').textContent = identity.role?.name || 'Nhân viên';
            $('avatar').textContent = identity.name?.[0] || '?';
            $('menuName').textContent = identity.name;
            $('menuRole').textContent = identity.role?.name || 'Nhân viên';
            $('menuEmail').textContent = identity.email || '';
        }
    }
    catch (error) {
        if (seq !== authSeq)
            return;
        connection = error.status === 503 ? 'Máy chủ tạm ngưng' : error.status === 401 || error.errors?.some(e => /authenticat|unauthorized/i.test(e.message)) || error.message === 'SESSION_EXPIRED' ? 'Hết phiên' : 'Mất kết nối';
        $('staffName').textContent = session.token ? 'Cần đăng nhập lại' : 'Đăng nhập';
        identity = null;
        clearPrivateContext();
        authErrorMessage = loginError(error);
        $('loginError').textContent = authErrorMessage;
        $('loginError').hidden = false;
    }
    if (!identity) {
        clearPrivateContext();
        $('avatar').textContent = '?';
        $('menuName').textContent = $('menuRole').textContent = $('menuEmail').textContent = '';
        $('dropdownMenu').hidden = true;
    }
    $('connection').textContent = connection;
    $('connection').classList.toggle('offline', connection !== 'Kết nối');
    $('accountInfo').textContent = identity ? `${identity.name} · ${identity.role?.name || 'Nhân viên'}` : 'Chưa xác thực được tài khoản nhân viên.';
    renderDiagnostic();
    setExchangeRate(null);
    if (identity) {
        const reconciliation=await chrome.runtime.sendMessage({action:'STAFF_SYNC_PENDING'}).catch(()=>null);
        if(reconciliation?.success && reconciliation.data?.some(row=>row.status==='review_required'))showStatus('Có đơn đã tạo cần đối chiếu giỏ hàng. Các dòng chưa khớp được giữ nguyên.', 'warning');
        await loadCart();
    }
    if (identity)
        try {
            const rate = await graphqlRequest({ endpoint: settings.apiEndpoint, token: settings.token, query: 'query { activeExchangeRate { rate from_currency to_currency is_active } }' });
            const r = rate.activeExchangeRate;
            if (seq === authSeq && r?.is_active && r.from_currency === 'CNY' && r.to_currency === 'VND' && Number.isFinite(r.rate) && r.rate > 0)
                setExchangeRate(r.rate);
        }
        catch { /* Optional permission. Never invent a rate. */ }
}
function renderDiagnostic() {
    const d = productDiagnostic();
    $('diagnosticStatus').textContent = ({ success: '✓ Lấy dữ liệu thành công', partial: 'Dữ liệu một phần', unavailable: 'Cần kiểm tra trang nguồn' })[d.extraction_status] || 'Chưa có dữ liệu';
    const fields = [['Nền tảng', d.platform], ['ID sản phẩm', d.product_id], ['Tên sản phẩm', d.title], ['Cửa hàng', d.seller_name], ['SKU đang chọn', d.selected_sku_id], ['Số SKU', d.sku_count], ['SKU có giá', d.priced_skus], ['SKU chưa có giá', d.unpriced_skus], ['SKU có tồn kho', d.stocked_skus], ['Tồn kho SKU', d.stock], ['Số ảnh / mô tả', `${d.image_count} / ${d.detail_image_count}`], ['Thời điểm lấy', d.extracted_at ? new Date(d.extracted_at).toLocaleString('vi-VN') : null], ['Giá tham khảo', money(d.price_cny)], ['Nguồn giá', d.price_source], ['Trường còn thiếu', d.missing_fields.join(', ') || '—'], ['Request ID', d.request_id], ['Content build', d.content_build]];
    const rows = items => items.map(([k, v]) => `<dt>${esc(k)}</dt><dd>${esc(v ?? 'Chưa xác định')}</dd>`).join('');
    $('diagnosticFields').innerHTML = rows(fields);
    $('systemInfo').innerHTML = rows([['Phiên bản extension', BUILD_INFO.version + ' (Admin)'], ['Build ID', BUILD_INFO.build_id], ['Shared Core fingerprint', BUILD_INFO.shared_core_fingerprint], ['Backend', connection], ['Service worker', d.content_build ? 'Đã phản hồi' : 'Chưa kiểm tra'], ['Tab ID', d.tab_id]]);
}
async function handoff() {
    $('handoffBtn').disabled = true;
    try {
        await updateAuth();
        if (!identity) {
            login();
            throw new Error('Đăng nhập nhân viên hợp lệ trước khi chuyển dữ liệu.');
        }
        if (!selectedCustomer)
            throw new Error('Chọn khách hàng trước khi tiếp tục.');
        // Revalidate the selected customer through the permission-protected API.
        const data = await graphqlRequest({ endpoint: settings.apiEndpoint, token: settings.token, query: 'query($id: ID!) { customer(id:$id) { id } }', variables: { id: selectedCustomer.id } });
        if (!data.customer)
            throw new Error('Khách hàng không còn khả dụng.');
        const payload = buildDraftPayload(selectedCustomer.id);
        const signature = JSON.stringify({ customer_id: payload.customer_id, items: payload.items });
        const previous = (await chrome.storage.local.get('adminLastHandoff')).adminLastHandoff;
        if (previous?.signature === signature) {
            payload.draft_id = previous.draft_id;
            payload.created_at = previous.created_at;
        }
        const registered=await chrome.runtime.sendMessage({action:'STAFF_REGISTER_HANDOFF',payload});
        if(!registered?.success)throw new Error('Giỏ hàng đã thay đổi hoặc chưa xác minh được nhân viên. Tải lại giỏ hàng và thử lại.');
        Object.assign(payload,registered.data);
        const url = new URL(settings.frontendOrderUrl);
        if (!safeUrl(url.href))
            throw new Error('URL Admin không hợp lệ.');
        if (['localhost', '127.0.0.1'].includes(url.hostname) && url.port !== '5174')
            throw new Error('Trang Admin local phải dùng cổng 5174.');
        // Keep the established draft URL transport, with product metadata and customer ID only.
        url.searchParams.set('payload', JSON.stringify(payload));
        if (url.href.length > 64000)
            throw new Error('Bản nháp quá lớn cho luồng chuyển hiện tại. Chọn ít sản phẩm hơn trong mỗi lần chuyển.');
        await chrome.storage.local.set({ adminLastHandoff: { signature, draft_id: payload.draft_id, created_at: payload.created_at } });
        await chrome.tabs.create({ url: url.href });
        showStatus('Đã chuyển bản nháp sang form Admin. Giỏ hàng được giữ nguyên.', 'success');
    }
    catch (e) {
        showStatus(e.errors ? 'Không thể xác thực quyền hoặc khách hàng trên máy chủ.' : e.message, 'error');
    }
    finally {
        $('handoffBtn').disabled = false;
    }
}
document.addEventListener('DOMContentLoaded', async () => {
    renderIcons();
    setupTabs();
    initializeProduct();
    settings = await loadExtensionSettings();
    loginPanel = initializeLoginPanel({ getEndpoint: () => settings.apiEndpoint, onAuthenticated: async (token, user) => {
        savingLogin = true;
        try {
            const previous = await getAuthSession();
            if (previous.user?.id && previous.user.id !== user.id) {
                clearPrivateContext();
                await chrome.storage.local.remove('adminLastHandoff');
            }
            await saveAuthSession(token, user);
            await updateAuth();
            if (!identity) {
                await clearAuthSession();
                throw new Error('SESSION_EXPIRED');
            }
            await searchCustomers();
            showStatus('Đăng nhập thành công.', 'success');
        } finally { savingLogin = false; }
    } });
    $('apiEndpoint').value = settings.apiEndpoint;
    $('frontendOrderUrl').value = settings.frontendOrderUrl;
    $('autoExtract').checked = settings.autoExtract;
    document.querySelectorAll('[data-go]').forEach(b => b.onclick = () => go(b.dataset.go));
    $('headerCart').onclick = () => { loginPanel.close(); go('cart'); };
    $('createOrderBtn').onclick = () => { if (!cartSummary().count)
        return showStatus('Chọn ít nhất một sản phẩm.', 'error'); go('customer'); };
    $('handoffBtn').onclick = handoff;
    $('closePanel').hidden = !chrome.sidePanel?.close;
    $('closePanel').onclick = closeSidePanel;
    $('authBtn').onclick = () => identity ? $('dropdownMenu').hidden = !$('dropdownMenu').hidden : login();
    $('loginSettings').onclick = login;
    $('menuAccount').onclick = () => { go('settings'); document.querySelector('[data-settings="account"]').click(); $('dropdownMenu').hidden = true; };
    $('menuSettings').onclick = () => { go('settings'); $('dropdownMenu').hidden = true; };
    document.addEventListener('click', event => { if (!event.target.closest('.auth-wrapper')) $('dropdownMenu').hidden = true; });
    document.addEventListener('keydown', event => { if (event.key === 'Escape') $('dropdownMenu').hidden = true; });
    $('logoutBtn').onclick = async () => { try {
        await logout({ endpoint: settings.apiEndpoint, token: settings.token });
        await clearAuthSession();
        await chrome.storage.local.remove('adminLastHandoff');
        verifiedUserId = null;
        $('dropdownMenu').hidden = true;
        clearPrivateContext();
        await updateAuth();
        await searchCustomers();
    }
    catch {
        showStatus('Máy chủ chưa xác nhận đăng xuất. Vui lòng thử lại.', 'error');
    } };
    $('saveSettingsBtn').onclick = async () => { try {
        settings = await saveExtensionSettings({ apiEndpoint: $('apiEndpoint').value, frontendOrderUrl: $('frontendOrderUrl').value, autoExtract: $('autoExtract').checked });
        showStatus('Đã lưu cài đặt', 'success');
        await updateAuth();
        await searchCustomers();
    }
    catch (e) {
        showStatus(e.message, 'error');
    } };
    document.querySelectorAll('[data-settings]').forEach(b => b.onclick = () => { document.querySelectorAll('[data-settings-panel]').forEach(p => p.hidden = p.dataset.settingsPanel !== b.dataset.settings); document.querySelectorAll('[data-settings]').forEach(el => el.classList.toggle('active', el === b)); });
    $('openExternalOrderFormBtn').onclick = () => chrome.tabs.create({ url: settings.frontendOrderUrl });
    let timer;
    $('customerSearch').oninput = () => { clearTimeout(timer); ++searchSeq; timer = setTimeout(() => searchCustomers(), 300); };
    $('moreCustomers').onclick = () => searchCustomers(true);
    document.addEventListener('cart-rendered', updateSummary);
    document.addEventListener('product-rendered', renderDiagnostic);
    $('exportDiagnostic').onclick = () => { const blob = new Blob([JSON.stringify({ build: BUILD_INFO, backend: connection, product: productDiagnostic() }, null, 2)], { type: 'application/json' }); const url = URL.createObjectURL(blob); const a = document.createElement('a'); a.href = url; a.download = `viettrung-admin-diagnostic-${Date.now()}.json`; a.click(); setTimeout(() => URL.revokeObjectURL(url), 1000); };
    chrome.tabs.onActivated.addListener(() => { if (settings.autoExtract)
        void loadCurrentProduct(); });
    chrome.tabs.onUpdated.addListener((id, info, tab) => { if (settings.autoExtract && tab.active && (info.status === 'complete' || info.url))
        void loadCurrentProduct(); });
    chrome.runtime.onMessage.addListener((request, sender) => { if (request.action === 'ADMIN_SOURCE_CHANGED' && sender.tab?.id === getActiveTabId() && settings.autoExtract)
        void loadCurrentProduct(); });
    chrome.storage.onChanged.addListener((changes, area) => { if (area !== 'local')
        return; if (changes.token) {
        if (!savingLogin) {
        clearPrivateContext();
        void updateAuth().then(() => searchCustomers());
        }
    } if (changes.cart)
        void loadCart(); });
    await initializeCart();
    if(new URLSearchParams(window.location.search).get('view')==='cart')go('cart');
    updateSummary();
    renderDiagnostic();
    await Promise.allSettled([updateAuth().then(() => searchCustomers()), loadCurrentProduct()]);
    window.addEventListener('focus', () => { if (settings.token && !savingLogin) void updateAuth().then(() => searchCustomers()); });
});
