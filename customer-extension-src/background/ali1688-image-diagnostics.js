// Serialized into the permitted product tab. No fetch, cookies, headers or HTML.
export async function inspect1688Images(expectedOfferId, product) {
  const identity = location.pathname.match(/\/offer\/(\d+)/)?.[1] || new URL(location.href).searchParams.get('offerId');
  if (location.hostname !== 'detail.1688.com' || identity !== expectedOfferId || product?.product_id !== expectedOfferId) return { error: 'IMAGE_OFFER_ID_MISMATCH' };
  const asset = (value) => {
    if (!value || typeof value !== 'string') return null;
    try {
      const url = new URL(value, location.href);
      if (url.protocol !== 'https:' || url.username || url.password || !/(^|\.)alicdn\.com$/.test(url.hostname) || !/\/(?:imgextra|bao\/uploaded|img\/ibank)\//.test(url.pathname)) return null;
      if ([...url.searchParams.keys()].some((key) => /token|cookie|secret|password|auth|session|credential|signature/i.test(key))) return null;
      return { request: url.href, exported: url.origin + url.pathname, query_redacted: Boolean(url.search) };
    } catch { return null; }
  };
  const entries = [
    ...(product.gallery_images || []).map((url) => ({ kind: 'gallery', url })),
    ...(product.skus || []).map((sku) => ({ kind: 'sku', sku_id: sku.sku_id, url: sku.image })),
    ...(product.detail_images || []).map((url) => ({ kind: 'detail', url })),
  ].map((entry) => ({ ...entry, asset: asset(entry.url) })).filter((entry) => entry.asset).slice(0, 60);
  const nodes = [...document.querySelectorAll('img')].slice(0, 1000);
  const unique = [...new Set(entries.map((entry) => entry.asset.request))].slice(0, 12);
  const probes = new Map(await Promise.all(unique.map((url) => new Promise((resolve) => {
    const img = new Image();
    let done = false;
    const finish = (status) => {
      if (done) return; done = true; clearTimeout(timer);
      resolve([url, { status, natural_width: img.naturalWidth || 0, natural_height: img.naturalHeight || 0 }]);
      img.onload = null; img.onerror = null;
    };
    const timer = setTimeout(() => finish('timed_out'), 4000);
    img.referrerPolicy = 'no-referrer';
    img.onload = () => finish(img.naturalWidth > 0 ? 'loaded' : 'failed');
    img.onerror = () => finish('failed');
    img.src = url;
  }))));
  return { scope: 'source_tab_asset_probe_not_customer_acceptance', referrer_policy: 'no-referrer', http_status: 'not_exposed_by_image_element',
    images: entries.map((entry) => {
      const observed = nodes.find((node) => asset(node.currentSrc || node.src)?.exported === entry.asset.exported);
      return { kind: entry.kind, ...(entry.sku_id ? { sku_id: entry.sku_id } : {}), payload_url: entry.asset.exported,
        query_redacted: entry.asset.query_redacted, source_dom: observed ? { complete: observed.complete, natural_width: observed.naturalWidth || 0, natural_height: observed.naturalHeight || 0 } : null,
        probe: probes.get(entry.asset.request) || { status: 'not_probed_limit' } };
    }), probe_count: probes.size, total_valid_image_references: entries.length };
}
