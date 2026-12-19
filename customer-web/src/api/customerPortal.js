import { CustomerAuthError } from "./customerAuth.js";

const apiBase = (import.meta.env.VITE_CUSTOMER_API_URL || "").replace(/\/$/, "");

export const valueAddedEvidenceUrl = path => /^\/customer-portal\/value-added-tasks\/\d+\/evidence\/\d+$/.test(path || '') ? `${apiBase}${path}` : '';
export const getOrderValueAddedServices = id => request(`orders/${encodeURIComponent(id)}/value-added-services`);
export const requestOrderValueAddedService = (id, input) => request(
  `orders/${encodeURIComponent(id)}/value-added-services`,
  { method: 'POST', body: JSON.stringify(input) },
);
export const acceptValueAddedParcelScope = (taskId, scopeHash) => request(
  `value-added-tasks/${encodeURIComponent(taskId)}/parcel-consent`,
  { method: 'POST', body: JSON.stringify({ scope_hash: scopeHash, accepted: true }) },
);
export const decideConsignmentFee = (task, data) => request(`value-added-tasks/${encodeURIComponent(task)}/fee-consent`, {
  method: 'POST', body: JSON.stringify(data),
});
export const getConsignmentOptions = () => request('consignments/options');
export const getConsignments = (params = {}) => request(`consignments?${new URLSearchParams(params)}`);
export const getConsignment = (id) => request(`consignments/${encodeURIComponent(id)}`);
export const createConsignment = (data, images = []) => {
  if (!images.some(Boolean)) return request('consignments', { method: 'POST', body: JSON.stringify(data) });
  const body = new FormData();
  body.append('declaration', JSON.stringify(data));
  images.forEach((file, index) => { if (file) body.append(`images[${index}]`, file); });
  return request('consignments', { method: 'POST', body });
};
export const consignmentProductImageUrl = (order, item) => `${apiBase}/customer-portal/consignments/${encodeURIComponent(order)}?image_item=${encodeURIComponent(item)}`;
export const updateConsignmentTrackings = (id, data) => request(`consignments/${encodeURIComponent(id)}/trackings`, { method: 'PUT', body: JSON.stringify(data) });
export const amendConsignmentDeclaration = (id, data) => request(`consignments/${encodeURIComponent(id)}/declaration`, { method: 'PUT', body: JSON.stringify(data) });
export const estimateConsignment = (data) => request('consignments/estimate', { method: 'POST', body: JSON.stringify(data) });

function cookie(name) {
  const value = document.cookie.split("; ").find((entry) => entry.startsWith(`${name}=`))?.split("=").slice(1).join("=");
  return value ? decodeURIComponent(value) : "";
}

async function portalFetch(url, options, consume = (response) => response) {
  const controller = new AbortController();
  const abort = () => controller.abort();
  options.signal?.addEventListener("abort", abort, { once: true });
  if (options.signal?.aborted) controller.abort();
  const timer = window.setTimeout(abort, 20000);
  try {
    const response = await fetch(url, { ...options, signal: controller.signal });
    return await consume(response);
  } catch (reason) {
    if (options.signal?.aborted) throw reason;
    const error = new CustomerAuthError("CONNECTION_UNAVAILABLE", "Chưa thể kết nối máy chủ. Dữ liệu đang hiển thị chưa được đồng bộ; hệ thống chưa xác nhận kết quả yêu cầu. Hãy kiểm tra trạng thái hiện có khi kết nối phục hồi.");
    error.status = 0;
    error.outcomeUnknown = options.method !== "GET";
    throw error;
  } finally {
    window.clearTimeout(timer);
    options.signal?.removeEventListener("abort", abort);
  }
}

async function request(path, options = {}) {
  const method = options.method || "GET";
  const financial = path.startsWith("finance/");
  const transport = financial ? portalFetch : fetch;
  if (method !== "GET") {
    const csrf = await transport(`${apiBase}/sanctum/csrf-cookie`, { method: "GET", signal: options.signal, credentials: "include", headers: { Accept: "application/json" } });
    if (!csrf.ok) throw new CustomerAuthError("CONNECTION_UNAVAILABLE", "Chưa thể xác thực kết nối máy chủ. Yêu cầu thanh toán chưa được gửi; hãy kiểm tra trạng thái hiện có trước khi thử lại.");
  }
  const fetchOptions = {
    ...options, cache: "no-store", method, credentials: "include",
    headers: { Accept: "application/json", ...(!(options.body instanceof FormData) ? { "Content-Type": "application/json" } : {}), "X-XSRF-TOKEN": cookie("XSRF-TOKEN"), ...options.headers },
  };
  const consume = async (response) => ({ response, body: await response.json().catch((error) => {
    if (financial && response.ok) throw error;
    return {};
  }) });
  const url = `${apiBase}/customer-portal/${path}`;
  const { response, body } = financial
    ? await portalFetch(url, fetchOptions, consume)
    : await consume(await fetch(url, fetchOptions));
  if (response.status === 401) {
    const redirect = encodeURIComponent(`${window.location.pathname}${window.location.search}`);
    window.location.replace(`/dang-nhap?redirect=${redirect}`);
    throw new CustomerAuthError("UNAUTHENTICATED", "Phiên đăng nhập đã hết hạn.", body.errors);
  }
  if (!response.ok) {
    const retryAfterHeader = response.headers.get("Retry-After");
    const retryAfter = retryAfterHeader && /^\d+$/.test(retryAfterHeader) ? Number(retryAfterHeader) : null;
    const fallback = {
      403: "Bạn không có quyền thực hiện yêu cầu này.",
      404: "Không tìm thấy dữ liệu được yêu cầu.",
      422: "Dữ liệu gửi lên chưa hợp lệ.",
      423: "Chức năng ghi nghiệp vụ hiện đang bị khóa.",
      429: retryAfter ? `Bạn thao tác quá nhanh. Vui lòng thử lại sau ${retryAfter} giây.` : "Bạn thao tác quá nhanh. Vui lòng chờ rồi thử lại.",
      500: "Máy chủ chưa thể xử lý yêu cầu. Vui lòng thử lại sau.",
      502: "Mất kết nối với máy chủ xử lý. Chưa xác định kết quả thanh toán; hãy truy vấn lại trạng thái hiện có.",
      503: "Chức năng đang tạm thời chưa sẵn sàng.",
      504: "Máy chủ chưa trả lời kịp thời. Chưa xác định kết quả thanh toán; hãy truy vấn lại trạng thái hiện có.",
    }[response.status] || "Yêu cầu không thành công.";
    const error = new CustomerAuthError(body.code || "REQUEST_FAILED", response.status === 429 ? fallback : (body.message || fallback), body.errors);
    error.status = response.status;
    error.retryAfter = retryAfter;
    error.outcomeUnknown = method !== "GET" && [408, 502, 503, 504].includes(response.status);
    throw error;
  }
  return body;
}

const json = (method, body = {}) => ({ method, body: JSON.stringify(body) });
export const submitCustomerPurchaseRequest = (input) => request("purchase-requests", json("POST", input));
export const getPurchaseCheckoutOptions = () => request("purchase-checkout/options");
export const updatePurchaseCheckout = (orderId, input) => request(`orders/${orderId}/checkout`, json("PUT", input));
export const acceptCrossBorderProposal = (orderId, version) => request(`orders/${encodeURIComponent(orderId)}/cross-border/accept`, json("POST", { version }));
export const getCustomerAddresses = () => request("addresses");
export const createCustomerAddress = (input) => request("addresses", json("POST", input));
export const updateCustomerAddress = (id, input) => request(`addresses/${encodeURIComponent(id)}`, json("PUT", input));
export const deleteCustomerAddress = (id) => request(`addresses/${encodeURIComponent(id)}`, json("DELETE"));
export const setDefaultCustomerAddress = (id) => request(`addresses/${encodeURIComponent(id)}/default`, json("POST"));
export const getAddressProvinces = () => request("address-locations/provinces");
export const getAddressDistricts = (provinceId) => request(`address-locations/districts?${new URLSearchParams({ province_id: provinceId })}`);
export const getAddressWards = (districtId) => request(`address-locations/wards?${new URLSearchParams({ district_id: districtId })}`);
export const getCustomerOrders = (params = {}) => request(`orders?${new URLSearchParams(Object.entries(params).filter(([, value]) => value !== "" && value != null))}`);
export const getCustomerDashboardAnalytics = (months = 6) => request(`dashboard-analytics?${new URLSearchParams({ months })}`);
export const getCustomerWarehousePackages = (params = {}) => request(`warehouse-packages?${new URLSearchParams(Object.entries(params).filter(([, value]) => value !== "" && value != null))}`);
export const getCustomerWarehousePackage = (id) => request(`warehouse-packages/${encodeURIComponent(id)}`);
export const searchCustomerTracking = (code, options = {}) => request(`tracking?${new URLSearchParams({ code })}`, options);
export const getCustomerOrderShipments = (id) => request(`orders/${encodeURIComponent(id)}/shipments`);
export const getPickupPasses = id => request("orders/"+encodeURIComponent(id)+"?view=pickup_passes");
export const getCustomerOrder = (id) => request(`orders/${encodeURIComponent(id)}`);
export const getCustomerOrderHistory = (id) => request(`orders/${encodeURIComponent(id)}/history`);
export const customerPurchaseEvidenceUrl = (orderId, evidenceId) =>
  `${apiBase}/customer-portal/orders/${encodeURIComponent(orderId)}/purchase-evidence/${encodeURIComponent(evidenceId)}`;
export const getProductLookupRequests = () => request("product-lookups");
export const getProductLookupRequest = (id) => request(`product-lookups/${encodeURIComponent(id)}`);
export const createProductLookupRequest = (url) => request("product-lookups", json("POST", { url }));
export const getCustomerFinanceSummary = (options = {}) => request("finance/summary", options);
export const getCustomerLedger = (params = {}) => request(`finance/ledger?${new URLSearchParams(Object.entries(params).filter(([, value]) => value !== "" && value != null))}`);
export const getCustomerPaymentVouchers = (params = {}, options = {}) => request(`finance/payment-vouchers?${new URLSearchParams(Object.entries(params).filter(([, value]) => value !== "" && value != null))}`, options);
export const getCustomerPaymentVoucher = (id, options = {}) => request(`finance/payment-vouchers/${encodeURIComponent(id)}`, options);
export const getCustomerPaymentIntents = (params = {}) => request(`finance/payment-intents?${new URLSearchParams(Object.entries(params).filter(([, value]) => value !== "" && value != null))}`);
export const getCustomerNotifications = (params = {}) => request(`notifications?${new URLSearchParams(Object.entries(params).filter(([, value]) => value !== "" && value != null))}`);
export const markCustomerNotificationRead = (id) => request(`notifications/${encodeURIComponent(id)}/read`, json("POST"));
export const markAllCustomerNotificationsRead = () => request("notifications/read-all", json("POST"));
export const createCustomerTopupIntent = (input) => request("finance/top-up-intents", json("POST", input));
export const getCustomerPaymentIntent = (reference, options = {}) => request(`finance/payment-intents/${encodeURIComponent(reference)}`, options);
export const createVoucherSepayIntent = (voucherId, input) => request(`finance/payment-vouchers/${encodeURIComponent(voucherId)}/sepay-intents`, json("POST", input));
export const payVoucherFromWallet = (voucherId, input) => request(`finance/payment-vouchers/${encodeURIComponent(voucherId)}/wallet-payments`, json("POST", input));
export const payVouchersFromWallet = (input) => request("finance/payment-vouchers/wallet-checkout", json("POST", input));
export const getVoucherCollection = (id) => request(`finance/payment-vouchers/${encodeURIComponent(id)}/collection`);
export const updateVoucherCollection = (id, action, method, deliveryMethod) => {
  const path = `finance/payment-vouchers/${encodeURIComponent(id)}/collection`;
  if (action === "cancel") return request(path, json("DELETE", {}));
  if (action === "receipt") return request(`${path}/receipt`, json("POST", {}));
  return request(path, json("POST", { method, ...(deliveryMethod ? { delivery_method: deliveryMethod } : {}) }));
};
export const getCustomerPricing = () => request("pricing");
export const estimateCustomerPricing = (input) => request("pricing/estimate", json("POST", input));
export const getSupportCases = (params = {}) => {
  const query = new URLSearchParams();
  Object.entries(params).forEach(([key, value]) => {
    if (value === '' || value == null) return;
    if (Array.isArray(value)) value.forEach(item => query.append(`${key}[]`, item));
    else query.set(key, String(value));
  });
  return request(`support-cases?${query}`);
};
export const getSupportCase = (id) => request(`support-cases/${encodeURIComponent(id)}`);
export const getSupportRequestOptions = (orderId) => request(`support-cases/request-options${orderId ? `?order_id=${encodeURIComponent(orderId)}` : ''}`);
export const withdrawSupportCase = (id, input) => request(`support-cases/${encodeURIComponent(id)}/withdraw`, json('POST', input));
export const decideSupportPlan = (id, input) => request(`support-cases/${encodeURIComponent(id)}/plan-decision`, json('POST', input));
export const getSupportOptions = (q) => request(`support-cases/options?${new URLSearchParams({ kind: 'order', q })}`);
export const createSupportCase = (input, files = []) => {
  if (!files.length) return request('support-cases', json('POST', input));
  const body = new FormData();
    Object.entries(input).forEach(([key, value]) => { if (value != null) body.append(key, typeof value === 'object' ? JSON.stringify(value) : String(value)); });
  files.forEach(file => body.append('files[]', file));
  return request('support-cases', { method: 'POST', body });
};
export const replySupportCase = (id, input) => request(`support-cases/${encodeURIComponent(id)}/messages`, json('POST', input));
export const uploadSupportEvidence = (id, files) => { const body = new FormData(); files.forEach(file => body.append('files[]', file)); return request(`support-cases/${encodeURIComponent(id)}/attachments`, { method: 'POST', body }); };
export const supportEvidenceUrl = (id, attachmentId) => `${apiBase}/customer-portal/support-cases/${encodeURIComponent(id)}/attachments/${encodeURIComponent(attachmentId)}`;
export const getCancellationEligibility = (id) => request(`orders/${encodeURIComponent(id)}/cancellation-eligibility`);

export const getSelfCancellation = (id, key) => request(`orders/${encodeURIComponent(id)}/self-cancellation${key ? `?${new URLSearchParams({ idempotency_key: key })}` : ""}`);
export const selfCancelOrder = (id, input) => request(`orders/${encodeURIComponent(id)}/self-cancel`, json('POST', input));
