import { detectProductSource, validateProductUrl } from "./productMetadata.js";

export const PRODUCT_PROTOCOL_VERSION = "1.0";
const extensionIds = String(import.meta.env.VITE_CUSTOMER_EXTENSION_IDS || import.meta.env.VITE_CUSTOMER_EXTENSION_ID || "")
  .split(",").map((value) => value.trim()).filter(Boolean);
export const CUSTOMER_EXTENSION_LOCAL_ORIGINS = Object.freeze(
  String(import.meta.env.VITE_CUSTOMER_EXTENSION_LOCAL_ORIGINS || "http://localhost:5173,http://127.0.0.1:5173,http://localhost:5174,http://127.0.0.1:5174")
    .split(",").map((value) => value.trim()).filter(Boolean),
);

const localHostname = (hostname) => ["localhost", "127.0.0.1", "[::1]"].includes(hostname);

export function getCustomerExtensionOriginState(origin = globalThis.location?.origin) {
  if (!origin) return { supported: true };
  try {
    const url = new URL(origin);
    if (!localHostname(url.hostname)) return { supported: true };
    const supported = CUSTOMER_EXTENSION_LOCAL_ORIGINS.includes(url.origin);
    return { supported, origin: url.origin, expectedOrigin: CUSTOMER_EXTENSION_LOCAL_ORIGINS[0] };
  } catch {
    return { supported: false, origin: String(origin), expectedOrigin: CUSTOMER_EXTENSION_LOCAL_ORIGINS[0] };
  }
}

function runtime() {
  return globalThis.chrome?.runtime?.sendMessage ? globalThis.chrome.runtime : null;
}

function send(extensionId, message) {
  return new Promise((resolve, reject) => {
    const api = runtime();
    if (!api) return reject(new Error("EXTENSION_API_UNAVAILABLE"));
    try {
      api.sendMessage(extensionId, message, (response) => {
        const error = globalThis.chrome?.runtime?.lastError;
        if (error) reject(new Error("EXTENSION_NOT_CONNECTED"));
        else resolve(response);
      });
    } catch { reject(new Error("EXTENSION_NOT_CONNECTED")); }
  });
}

export async function detectCustomerExtension({ origin } = {}) {
  const originState = getCustomerExtensionOriginState(origin);
  if (!originState.supported) return { connected: false, reason: "unsupported_origin", ...originState };
  for (const extensionId of extensionIds) {
    try {
      const response = await send(extensionId, { type: "PRODUCT_EXTRACT_PING", protocol_version: PRODUCT_PROTOCOL_VERSION });
      if (response?.ok) return { connected: true, extensionId, build: response.build || null, capabilities: response.capabilities || [] };
      if (response?.error?.code === "ORIGIN_NOT_ALLOWED") {
        return { connected: false, reason: "origin_rejected", error: response.error };
      }
    } catch { /* try the next configured extension ID */ }
  }
  return { connected: false, reason: extensionIds.length ? "not_connected" : "not_configured" };
}

const delay = (milliseconds, signal) => new Promise((resolve, reject) => {
  const timer = setTimeout(resolve, milliseconds);
  signal?.addEventListener("abort", () => { clearTimeout(timer); reject(new DOMException("Aborted", "AbortError")); }, { once: true });
});

export async function extractProductWithExtension(productUrl, { signal, onStatus, onConnection, timeoutMs = null, freshSku = false } = {}) {
  const validation = validateProductUrl(productUrl);
  if (!validation.valid) throw new Error("INVALID_PRODUCT_URL");
  const connection = await detectCustomerExtension();
  onConnection?.(connection);
  if (!connection.connected) return { status: "extension_unavailable", connection };
  const requestId = crypto.randomUUID().replaceAll("-", "");
  const base = { request_id: requestId, protocol_version: PRODUCT_PROTOCOL_VERSION };
  const accepted = await send(connection.extensionId, {
    ...base, client_revision: "1688-diagnostics-v2", type: "PRODUCT_EXTRACT_REQUEST", product_url: validation.sourceUrl,
    platform: detectProductSource(validation.sourceUrl), requested_at: new Date().toISOString(), fresh_sku: freshSku === true,
  });
  if (!accepted?.ok) throw new Error(accepted?.error?.code || "EXTENSION_REQUEST_REJECTED");
  const started = Date.now();
  const requestTimeout = timeoutMs ?? (validation.source === "1688" ? 110_000 : 50_000);
  try {
    while (Date.now() - started < requestTimeout) {
      if (signal?.aborted) throw new DOMException("Aborted", "AbortError");
      await delay(500, signal);
      const response = await send(connection.extensionId, { ...base, type: "PRODUCT_EXTRACT_STATUS" });
      const request = response?.request;
      if (!response?.ok || !request) throw new Error("EXTENSION_REQUEST_LOST");
      onStatus?.(request.status);
      if (request.status === "completed") return { status: request.result?.extraction_status || "success", product: request.result, connection };
      if (request.status === "needs_user_action") return { status: "needs_user_action", product: request.result, error: request.error, tabId: request.tab_id, connection };
      if (request.status === "timed_out") throw new Error("EXTENSION_TIMEOUT");
      if (request.status === "cancelled") throw new DOMException("Aborted", "AbortError");
    }
    throw new Error("EXTENSION_TIMEOUT");
  } catch (error) {
    await send(connection.extensionId, { ...base, type: "PRODUCT_EXTRACT_CANCEL" }).catch(() => {});
    throw error;
  }
}

export function mapExtensionProduct(product) {
  if (product.platform === '1688') console.debug('[viettrung-1688-checkpoint]', { stage: 'bridge',
    sku_count: (product.skus || []).length, priced_skus: (product.skus || []).filter((sku) => sku.price_cny != null).length,
    gallery_count: (product.gallery_images ?? product.images ?? []).length, detail_image_count: (product.detail_images || []).length });
  return {
    status: product.extraction_status,
    source: product.platform,
    normalized_url: product.normalized_url,
    title: product.title,
    seller_name: product.seller_name,
    seller_url: product.seller_url,
    shop_source: product.shop_source || null,
    image: product.main_image,
    images: product.platform === '1688' ? product.gallery_images ?? product.images ?? [] : product.images || [],
    ...(product.platform === '1688' ? { gallery_source: product.gallery_source || 'legacy_unspecified' } : {}),
    price_cny: product.price_cny ?? null,
    product_id: product.product_id,
    min_price_cny: product.min_price_cny ?? null,
    max_price_cny: product.max_price_cny ?? null,
    minimum_quantity: product.minimum_quantity ?? null,
    sales_unit: product.sales_unit ?? null,
    field_sources: product.field_sources || null,
    observed_prices: product.observed_prices || [],
    quantity_price_policy: product.quantity_price_policy || null, moq_scope: product.moq_scope || 'unknown', service_options: product.service_options || [],
    product_attributes: product.product_attributes || [],
    ...(product.platform === '1688' ? { detail_images: product.detail_images || [], extracted_at: product.extracted_at || null } : {}),
    skus: product.skus || [],
    attribute_groups: product.attribute_groups || [],
    valid_sku_combinations: product.valid_sku_combinations || [],
    has_variants: product.has_variants === true,
    sku_extraction_complete: product.sku_extraction_complete === true,
    selected_sku_id: product.selected_sku_id || null,
    variant_price_cny: product.variant_price_cny ?? null,
    quantity_price_tiers: product.quantity_price_tiers || [],
    missing_fields: product.missing_fields || [],
    extraction_source: product.extraction_source,
    ...(product.platform === '1688' ? { data_quality: product.data_quality || null } : {}),
    diagnostics: product.platform === '1688' ? { ...product.diagnostics, data_checkpoints: { ...product.diagnostics?.data_checkpoints,
      bridge: { sku_count: (product.skus || []).length, priced_skus: (product.skus || []).filter((sku) => sku.price_cny != null).length,
        stocked_skus: (product.skus || []).filter((sku) => sku.stock != null).length,
        gallery_count: (product.gallery_images ?? product.images ?? []).length, detail_image_count: (product.detail_images || []).length,
        tier_count: (product.quantity_price_tiers || []).length } } } : product.diagnostics || null,
  };
}

// A weaker response may fill gaps, but may not replace verified extension fields.
export function sameProduct(left, right) {
  try {
    const identity = (value) => {
      const url = new URL(value);
      const platform = detectProductSource(value);
      const id = platform === "1688" ? url.pathname.match(/offer\/(\d+)/)?.[1] || url.searchParams.get("offerId") : url.searchParams.get("id");
      return id ? `${platform}:${id}` : null;
    };
    return Boolean(identity(left) && identity(left) === identity(right));
  } catch { return false; }
}

export function supplementProduct(primary, fallback, requestedUrl) {
  if (!fallback?.normalized_url || !sameProduct(requestedUrl, fallback.normalized_url)) return primary;
  const merged = { ...primary };
  const fallbackTitle = String(fallback.title || '').trim();
  if (fallbackTitle === String(fallback.seller_name || '').trim() || /(?:有限公司|有限责任公司)$/.test(fallbackTitle)) fallback = { ...fallback, title: null };
  for (const key of ["title", "seller_name", "seller_url", "image", "images"]) {
    if (key === 'images' && primary.gallery_source && primary.gallery_source !== 'legacy_unspecified' && detectProductSource(requestedUrl) === '1688') continue;
    if (merged[key] == null || merged[key] === "" || (Array.isArray(merged[key]) && !merged[key].length)) merged[key] = fallback[key];
  }
  // Public metadata cannot establish a missing SKU's price or variant completeness.
  if (merged.price_cny == null && !merged.has_variants && merged.sku_extraction_complete && merged.min_price_cny == null) merged.price_cny = fallback.price_cny ?? null;
  merged.missing_fields = (primary.missing_fields || []).filter((key) => key === "title" ? !merged.title : key === "images" ? !merged.images?.length && !merged.image : key === "price_cny" ? merged.price_cny == null && !merged.skus?.some((sku) => sku.price_cny != null) : true);
  merged.status = merged.missing_fields.length ? "partial" : primary.status === "partial" ? "success" : primary.status;
  return merged;
}

export function extractionDiagnosticMessage(product) {
  const diagnostic = product?.diagnostics;
  if (!diagnostic) return '';
  if (diagnostic.extraction_error) return `Bộ đọc sản phẩm gặp lỗi ${diagnostic.extraction_error.code || 'ISOLATED_EXTRACTION_EXCEPTION'}. Phần dữ liệu đọc được vẫn được giữ; xem lỗi gốc trong JSON chẩn đoán.`;
  if (diagnostic.verification_evidence) return 'Trang nguồn đang hiển thị vùng xác minh. Hãy hoàn tất hợp lệ trên tab 1688 rồi thử lại.';
  if (diagnostic.login_evidence) return 'Trang nguồn đang hiển thị biểu mẫu đăng nhập. Hãy đăng nhập trên tab 1688 rồi thử lại.';
  const labels = {
    TAB_HIDDEN_RENDERING_NOT_CONFIRMED: 'Tab nguồn bị hidden; dữ liệu render thiếu chưa phải bằng chứng sản phẩm không có giá/SKU',
    COMPANY_NAME_REJECTED: 'Tên tìm được là tên doanh nghiệp nên không dùng làm tên sản phẩm',
    PRODUCT_TITLE_NOT_FOUND: 'Chưa tìm thấy tên sản phẩm trong vùng sản phẩm hoặc state khớp offer ID',
    PRODUCT_IMAGES_NOT_FOUND_IN_DOCUMENT_OR_MATCHED_STATE: 'Chưa tìm thấy ảnh sản phẩm trong DOM/state khớp offer ID',
    SOURCE_DISPLAYS_FOREIGN_CURRENCY_CNY_NOT_VERIFIED: 'Trang nguồn đang hiển thị ngoại tệ; chưa xác minh được giá gốc CNY, không tự quy đổi',
    RENDERED_CURRENCY_UNRECOGNIZED_CNY_NOT_ASSUMED: 'Chưa nhận diện được đơn vị tiền trên trang nguồn; không coi số đang hiển thị là CNY',
    PRICE_REGION_FOUND_NO_SCALAR_CANDIDATE: 'Đã thấy vùng giá nhưng chưa tìm được phần tử chứa giá trị; cần đối chiếu selector và cấu trúc vùng giá trong JSON',
    PRICE_REGION_PRESENT_BUT_VALUE_UNRECOGNIZED: 'Có vùng giá nhưng định dạng giá chưa được nhận diện',
    PRICE_REGION_AND_MATCHED_STATE_PRICE_NOT_FOUND: 'Không tìm thấy vùng giá hoặc trường giá trong state khớp offer ID',
    GROUPS_FOUND_WITHOUT_COMPLETE_VERIFIED_SKU_IDS: 'Có nhóm phân loại nhưng thiếu tổ hợp SKU ID đã xác minh',
    SKU_STATE_AND_GROUPS_NOT_FOUND_VARIANTS_UNKNOWN: 'Chưa tìm thấy state/nhóm SKU; chưa thể kết luận không có biến thể',
    REQUESTED_ESKUID_NOT_FOUND_IN_VERIFIED_SKUS: 'eSkuId trong link chưa khớp SKU đã xác minh; không tự chọn SKU khác',
  };
  const reasons = Object.values(diagnostic.missing_reasons || {}).map((code) => labels[code]).filter(Boolean);
  if (product.missing_fields?.includes('sku_prices')) reasons.push(`Đã lấy tổ hợp SKU; còn ${(product.skus || []).filter((sku) => sku.price_cny == null && !sku.quantity_price_tiers?.length).length} SKU chưa xác minh được giá riêng. Giá từ của sản phẩm không được áp cho các SKU này`);
  if (diagnostic.shadow_product_region_count) reasons.push('Có vùng sản phẩm trong Shadow DOM cần đối chiếu chẩn đoán');
  if (diagnostic.iframe_count && !diagnostic.frame_contents_read && !diagnostic.verified_sku_frame) reasons.push('Trang có iframe; chưa đọc được dữ liệu sản phẩm trong iframe');
  if (diagnostic.frame_contents_read && !product.sku_extraction_complete) reasons.push('Đã đọc iframe SKU đúng offer; chưa tìm được dữ liệu xác minh tổ hợp SKU');
  return reasons.length ? `${reasons.join('. ')}. Mở Extension → Xuất chẩn đoán để đối chiếu build và nguồn dữ liệu.` : '';
}
