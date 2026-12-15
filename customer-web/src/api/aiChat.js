const apiBase = (import.meta.env.VITE_CUSTOMER_API_URL || "").replace(/\/$/, "");

function responseError(response, result = {}, requestId) {
  const messages = {
    401: 'Phiên hỗ trợ đã hết hạn. Vui lòng đăng nhập hoặc tải lại trang.',
    403: 'Bạn không có quyền sử dụng chức năng hỗ trợ này.',
    419: 'Phiên xác thực đã hết hạn. Vui lòng tải lại trang rồi thử lại.',
    429: 'Bạn gửi câu hỏi hơi nhanh hoặc trợ lý đã đạt giới hạn tạm thời. Vui lòng chờ rồi thử lại.',
    500: 'Hệ thống hỗ trợ đang gặp lỗi. Vui lòng thử lại sau.',
    502: 'Kết nối tới trợ lý AI bị gián đoạn. Vui lòng thử gửi lại cùng câu hỏi.',
    503: 'Trợ lý AI tạm thời chưa sẵn sàng. Vui lòng thử lại sau hoặc liên hệ nhân viên.',
    504: 'Trợ lý AI phản hồi quá thời gian chờ. Bạn có thể thử gửi lại cùng câu hỏi.',
  };
  const error = new Error(messages[response.status] || 'Không thể hoàn tất yêu cầu hỗ trợ. Vui lòng thử lại.');
  error.status = response.status;
  error.requestId = requestId;
  const correlation = result.correlation_id || response.headers.get('X-Request-ID');
  if (/^[\da-f-]{36}$/i.test(correlation || '')) error.correlationId = correlation;
  const retry = Number(response.headers.get('Retry-After') || result.retry_after_seconds);
  if (Number.isFinite(retry) && retry > 0) error.retryAfterSeconds = Math.min(86400, Math.ceil(retry));
  return error;
}

export async function chatRequest(authenticated, action, body, signal) {
 try {
  const base = `${apiBase}/customer-portal/${authenticated ? 'chat' : 'public-chat'}`;
  const method = body ? 'POST' : action === 'history' ? 'DELETE' : 'GET';
  if (method !== 'GET') {
    const csrf = await fetch(`${apiBase}/sanctum/csrf-cookie`, { credentials: 'include', signal, headers: { Accept: 'application/json' } });
    if (!csrf.ok) throw responseError(csrf, {}, body?.request_id);
  }
  const token = document.cookie.split('; ').find(value => value.startsWith('XSRF-TOKEN='))?.slice(11) || '';
  const response = await fetch(`${base}/${action}`, { method, credentials: 'include', signal, cache: 'no-store', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(token) }, ...(body ? { body: JSON.stringify(body) } : {}) });
  const result = await response.json().catch(() => ({}));
  if (!response.ok) {
    throw responseError(response, result, body?.request_id);
  }
  return result;
 } catch (error) {
   if (error.name === 'AbortError' || error.status != null) throw error;
   if (error instanceof TypeError) {
     const network = new Error('Không thể kết nối tới hệ thống hỗ trợ. Vui lòng kiểm tra mạng rồi thử lại.');
     network.status = 0;
     network.requestId = body?.request_id;
     throw network;
   }
   throw error;
 }
}
