// Observe permitted frame DOM only. Never read cookies, storage, HTML or runtime state.
export function inspect1688Frame(expectedOfferId) {
  if (window.top === window) return { frame_kind: 'top' };
  if (!/(^|\.)1688\.com$/.test(location.hostname)) return { frame_kind: 'outside_1688_not_inspected' };
  const idFor = (value) => { try { const url = new URL(value, location.href); return url.pathname.match(/\/offer\/(\d+)/)?.[1] || url.searchParams.get('offerId'); } catch { return null; } };
  const roots = [document];
  let inspected = 0;
  for (let index = 0; index < roots.length && inspected < 5000; index++) {
    for (const node of roots[index].querySelectorAll('*')) {
      if (++inspected > 5000) break;
      if (node.shadowRoot && roots.length < 40 && !roots.includes(node.shadowRoot)) roots.push(node.shadowRoot);
    }
  }
  const all = (selector) => roots.flatMap((root) => [...root.querySelectorAll(selector)]);
  const canonical = document.querySelector('link[rel="canonical"]')?.href;
  const identity = idFor(location.href) || (canonical ? idFor(canonical) : null);
  const titleCount = all('h1.d-title, .offer-title h1, h1[itemprop="name"]').length;
  const priceCount = all('.price-now, [class*="price-component"], [data-price]').length;
  const skuCount = all('[data-sku-id], [data-property-name], #skuOptionsArea').length;
  const verification = all('#nc_1_wrapper, #baxia-dialog-content, [id*="captcha"], input[type="password"]').length > 0;
  return { frame_kind: '1688_subframe', url: location.origin + location.pathname,
    ready_state: document.readyState, visibility_state: document.visibilityState,
    offer_id: /^\d+$/.test(identity || '') ? identity : null, matches_offer: identity === expectedOfferId,
    product_title_regions: titleCount, product_price_regions: priceCount, sku_regions: skuCount,
    image_count: all('img').length, open_shadow_root_count: roots.length - 1, traversal_truncated: inspected > 5000 || roots.length >= 40,
    verification_region_found: verification, product_data_merged: false,
    classification: verification ? 'verification_component_observed' : identity === expectedOfferId && (titleCount || priceCount || skuCount) ? 'matching_product_content_candidate' : titleCount || priceCount || skuCount ? 'product_like_regions_without_offer_identity' : 'no_product_regions_observed_purpose_unconfirmed' };
}
