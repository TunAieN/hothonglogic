const apiBase = (import.meta.env.VITE_CUSTOMER_API_URL || "").replace(/\/$/, "");

export async function chatRequest(authenticated, action, body, signal) {
  const base = `${apiBase}/customer-portal/${authenticated ? 'chat' : 'public-chat'}`;
  const method = body ? 'POST' : action === 'history' ? 'DELETE' : 'GET';
  if (method !== 'GET') {
    const csrf = await fetch(`${apiBase}/sanctum/csrf-cookie`, { credentials: 'include', signal, headers: { Accept: 'application/json' } });
    if (!csrf.ok) throw new Error('Không thể xác thực phiên hỗ trợ. Vui lòng tải lại trang.');
  }
  const token = document.cookie.split('; ').find(value => value.startsWith('XSRF-TOKEN='))?.slice(11) || '';
  const response = await fetch(`${base}/${action}`, { method, credentials: 'include', signal, cache: 'no-store', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(token) }, ...(body ? { body: JSON.stringify(body) } : {}) });
  const result = await response.json().catch(() => ({}));
  if (!response.ok) {
    const error = new Error(response.status === 429 ? 'Bạn gửi câu hỏi hơi nhanh. Vui lòng chờ một phút rồi thử lại.' : response.status === 401 || response.status === 419 ? 'Phiên hỗ trợ đã hết hạn. Vui lòng đăng nhập hoặc tải lại trang.' : result.message || 'Không thể kết nối trợ lý AI. Vui lòng thử lại.');
    error.status = response.status;
    throw error;
  }
  return result;
}
