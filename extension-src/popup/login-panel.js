import { login, logout } from '../api/authentication.js';
import { graphqlRequest } from '../api/graphqlClient.js';

export const STAFF_QUERY = 'query { me { id name email status role { key name permissions } } }';
export function verifyStaff(user) {
    if (!user) throw new Error('SESSION_EXPIRED');
    if (user.status === 'locked') throw new Error('ACCOUNT_LOCKED');
    if (user.status !== 'active') throw new Error('ACCOUNT_INACTIVE');
    if (user.role?.key === 'china_warehouse_partner' || !user.role?.permissions?.some(p => p === 'all' || p === 'orders.create'))
        throw new Error('STAFF_FORBIDDEN');
    return user;
}
export function loginError(error) {
    if (error?.code === 'REQUEST_TIMEOUT') return 'Máy chủ phản hồi quá chậm. Vui lòng thử lại sau.';
    if (error?.code === 'NETWORK_OFFLINE') return 'Thiết bị đang mất kết nối mạng. Vui lòng kiểm tra kết nối.';
    if (error?.code === 'BACKEND_UNREACHABLE') return 'Không kết nối được Backend. Vui lòng kiểm tra máy chủ và đường truyền.';
    if (error?.code === 'RUNTIME_ADMISSION_PAUSED') return 'Máy chủ đang tạm ngưng tiếp nhận yêu cầu. Vui lòng chờ hệ thống sẵn sàng rồi đăng nhập lại.';
    if (error?.status === 404 || error?.status === 405) return 'Không tìm thấy API đăng nhập phù hợp. Vui lòng kiểm tra cấu hình địa chỉ máy chủ.';
    if (error?.status === 429) return 'Có quá nhiều yêu cầu đăng nhập. Vui lòng chờ một lúc rồi thử lại.';
    if (error?.status === 503) return 'Máy chủ xác thực đang tạm thời không khả dụng. Vui lòng thử lại sau.';
    if (error?.status >= 500) return 'Máy chủ gặp lỗi khi xử lý đăng nhập. Vui lòng thử lại sau hoặc liên hệ quản trị viên.';
    if (error?.code === 'INVALID_RESPONSE') return 'Máy chủ trả về dữ liệu không hợp lệ. Vui lòng kiểm tra API hoặc liên hệ quản trị viên.';
    const message = [error?.message, ...(error?.errors || []).map(e => e.message)].join(' ');
    if (/Internal server error/i.test(message)) return 'Máy chủ gặp lỗi khi xử lý đăng nhập. Vui lòng thử lại sau hoặc liên hệ quản trị viên.';
    if (/Invalid credentials|Sai tài khoản/i.test(message)) return 'Email hoặc mật khẩu chưa đúng. Vui lòng thử lại.';
    if (/too many|throttl/i.test(message)) return 'Có quá nhiều yêu cầu đăng nhập. Vui lòng chờ một lúc rồi thử lại.';
    if (/ACCOUNT_LOCKED|tạm khóa/i.test(message)) return 'Tài khoản đang bị khóa. Vui lòng liên hệ quản trị viên.';
    if (/ACCOUNT_INACTIVE|ngừng hoạt động|không ở trạng thái hoạt động/i.test(message)) return 'Tài khoản đã bị vô hiệu hóa. Vui lòng liên hệ quản trị viên.';
    if (error?.status === 403 || /STAFF_FORBIDDEN|forbidden|không có quyền/i.test(message)) return 'Tài khoản chưa có quyền tạo đơn hộ trên Extension Admin.';
    if (error?.status === 401 || /SESSION_EXPIRED|Unauthenticated|unauthorized/i.test(message)) return 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.';
    if (/Cannot query field|Syntax Error|validation/i.test(message)) return 'API xác thực không chấp nhận yêu cầu hiện tại. Vui lòng liên hệ quản trị viên.';
    return 'Chưa hoàn tất xác thực tài khoản. Vui lòng thử lại hoặc liên hệ quản trị viên.';
}

export function initializeLoginPanel({ getEndpoint, onAuthenticated }) {
    const $ = id => document.getElementById(id);
    let busy = false, generation = 0, returnFocus = null;
    const error = message => { $('loginError').textContent = message; $('loginError').hidden = !message; };
    const passwordReset = () => { $('staffPassword').value = ''; $('staffPassword').type = 'password'; $('togglePassword').setAttribute('aria-pressed', 'false'); $('togglePassword').setAttribute('aria-label', 'Hiện mật khẩu'); };
    const close = () => {
        ++generation;
        document.querySelector('.app').classList.remove('login-open');
        $('loginPanel').hidden = true;
        passwordReset();
        error('');
        returnFocus?.focus();
    };
    const open = (message = '') => {
        returnFocus = document.activeElement;
        $('dropdownMenu').hidden = true;
        document.querySelector('.app').classList.add('login-open');
        $('loginPanel').hidden = false;
        error(message);
        $('staffEmail').focus();
    };
    $('loginBack').onclick = close;
    $('togglePassword').onclick = () => {
        const visible = $('staffPassword').type === 'password';
        $('staffPassword').type = visible ? 'text' : 'password';
        $('togglePassword').setAttribute('aria-pressed', String(visible));
        $('togglePassword').setAttribute('aria-label', visible ? 'Ẩn mật khẩu' : 'Hiện mật khẩu');
    };
    $('staffLoginForm').onsubmit = async event => {
        event.preventDefault();
        if (busy) return;
        const email = $('staffEmail').value.trim(), password = $('staffPassword').value;
        error('');
        if (!email || !$('staffEmail').validity.valid) { error(email ? 'Vui lòng nhập địa chỉ email hợp lệ.' : 'Vui lòng nhập email nhân viên.'); $('staffEmail').focus(); return; }
        if (!password) { error('Vui lòng nhập mật khẩu.'); $('staffPassword').focus(); return; }
        const seq = ++generation, endpoint = getEndpoint();
        busy = true;
        $('staffLoginSubmit').disabled = true;
        $('staffLoginForm').setAttribute('aria-busy', 'true');
        $('loginSubmitText').textContent = 'Đang xác thực…';
        let token = null, saved = false;
        try {
            const result = await login({ endpoint, email, password });
            token = result.access_token;
            if (!token) throw new Error('SESSION_EXPIRED');
            const data = await graphqlRequest({ endpoint, token, query: STAFF_QUERY });
            const user = verifyStaff(data.me);
            if (seq !== generation) return;
            await onAuthenticated(token, user);
            saved = true;
            if (seq === generation) close();
        } catch (e) {
            if (seq === generation) error(loginError(e));
        } finally {
            if (token && !saved) await logout({ endpoint, token }).catch(() => {});
            passwordReset();
            busy = false;
            $('staffLoginSubmit').disabled = false;
            $('staffLoginForm').setAttribute('aria-busy', 'false');
            $('loginSubmitText').textContent = 'Đăng nhập';
        }
    };
    return { open, close };
}
