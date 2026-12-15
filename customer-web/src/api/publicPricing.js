const base = (import.meta.env.VITE_CUSTOMER_API_URL || "").replace(/\/$/, "");
async function request(path, signal, data) {
  const headers = { Accept: "application/json" };
  if (data !== undefined) {
    await fetch(`${base}/sanctum/csrf-cookie`, { credentials:"include", signal });
    const cookie = document.cookie.split("; ").find((c) => c.startsWith("XSRF-TOKEN="))?.split("=").slice(1).join("=");
    headers["Content-Type"]="application/json";
    if (cookie) headers["X-XSRF-TOKEN"]=decodeURIComponent(cookie);
  }
  const response = await fetch(`${base}/customer-portal/public-pricing${path}`, { credentials: "include", cache: "no-store", headers, signal,
    ...(data !== undefined ? { method:"POST", body:JSON.stringify(data) } : {}),
  });
  const body = await response.json().catch(() => ({}));
  if (!response.ok) {
    const error = new Error(body.message || "Không thể tải giá. Vui lòng thử lại.");
    error.fields = body.errors || {};
    throw error;
  }
  return body;
}
export const quotePurchaseFee = (data, signal) => request('/purchase-fee',signal,data);
export const getPublicPricing = (signal) => request("", signal);
export const estimatePublicPricing = (data, signal) => request('/estimate', signal, data);
export const getDomesticLocations = (kind, parent, signal) => request(`/domestic/locations/${kind}${parent ? `?parent_id=${parent}` : ""}`,signal);
export const getDomesticServices = (warehouse, district, signal) => request(`/domestic/services?${new URLSearchParams({warehouse_id:warehouse,district_id:district})}`,signal);
export const quoteDomesticDelivery = (data, signal) => request('/domestic/quote',signal,data);
export const money = (value) => value == null ? "Chưa xác định" : `${Number(value).toLocaleString("vi-VN")} đ`;
export const dateTime = (value) => value ? new Date(value).toLocaleString("vi-VN") : "";
