(() => {
  const PROTOCOL_VERSION = "1.0";
  const ROOTS = Object.freeze({ "taobao.com": "Taobao", "tmall.com": "Tmall", "1688.com": "1688" });

  const text = (value) => String(value ?? "").replace(/\s+/g, " ").trim();
  const number = (value) => {
    if (value === null || value === undefined || value === "") return null;
    const match = String(value).replace(/,/g, "").match(/\d+(?:\.\d+)?/);
    return match ? Number(match[0]) : null;
  };
  const absoluteImage = (value, baseUrl) => {
    const candidate = text(value).replace(/^\/\//, "https://");
    if (!candidate || /^(?:data|javascript|file):/i.test(candidate)) return null;
    try {
      const url = new URL(candidate, baseUrl);
      return ["http:", "https:"].includes(url.protocol) ? url.toString() : null;
    } catch { return null; }
  };
  const platformForUrl = (value) => {
    try {
      const host = new URL(value).hostname.toLowerCase().replace(/\.$/, "");
      return Object.entries(ROOTS).find(([root]) => host === root || host.endsWith(`.${root}`))?.[1] ?? null;
    } catch { return null; }
  };
  const normalizeUrl = (value) => {
    const url = new URL(String(value || "").trim());
    if (!["http:", "https:"].includes(url.protocol) || url.username || url.password || !platformForUrl(url)) {
      throw new Error("UNSUPPORTED_PRODUCT_URL");
    }
    url.hash = "";
    for (const key of [...url.searchParams.keys()]) {
      if (/^(?:spm|scm|utm_|ali_trackid|pvid)/i.test(key)) url.searchParams.delete(key);
    }
    return url.toString();
  };
  const productId = (value) => {
    try {
      const url = new URL(value);
      return url.searchParams.get("id") || url.pathname.match(/(?:offer|item)\/(\d+)/i)?.[1] || url.searchParams.get("offerId") || null;
    } catch { return null; }
  };
  const images = (values, baseUrl, limit = 30) => [...new Set((values || []).map((value) => absoluteImage(value, baseUrl)).filter(Boolean))].slice(0, limit);
  const quantityTiers = (values) => (values || []).map((tier) => ({
    minimum_quantity: number(tier?.minimum_quantity),
    ...(tier?.maximum_quantity != null ? { maximum_quantity: number(tier.maximum_quantity) } : {}),
    price_cny: number(tier?.price_cny ?? tier?.price),
    ...(tier?.eligibility ? { eligibility: ['public', 'conditional_unverified', 'account', 'promotion'].includes(tier.eligibility) ? tier.eligibility : 'unspecified' } : {}),
  })).filter((tier) => tier.minimum_quantity !== null && tier.price_cny !== null).sort((a, b) => a.minimum_quantity - b.minimum_quantity);
  const attributes = (values) => (values || []).map((attribute) => ({
    group_id: text(attribute?.group_id) || null,
    value_id: text(attribute?.value_id) || null,
    name: text(attribute?.name),
    value: text(attribute?.value),
  })).filter((attribute) => attribute.name && attribute.value);
  const sku = (value, baseUrl, index, observedAt) => {
    const normalizedAttributes = attributes(value?.attributes);
    const is1688 = platformForUrl(baseUrl) === '1688';
    const sourceLabel = text(value?.label);
    const readableLabel = is1688 && (/^\d+$/.test(sourceLabel) || sourceLabel === 'Chưa lấy được tên phân loại') ? '' : sourceLabel;
    const displayLabel = readableLabel || normalizedAttributes.map((attribute) => attribute.value).join(' / ') || [value?.color, value?.size].filter(Boolean).join(' / ');
    return ({
    ...(value?.stock != null ? { stock: number(value.stock) } : {}),
    sku_id: text(value?.sku_id || value?.id) || null,
    ...(is1688 && value?.spec_id ? { spec_id: text(value.spec_id) } : {}),
    combination_id: text(value?.combination_id) || null,
    label: is1688 ? displayLabel || 'Chưa lấy được tên phân loại' : text(value?.label || normalizedAttributes.map((attribute) => attribute.value).join(' / ') || [value?.color, value?.size].filter(Boolean).join(' / ')) || `Phân loại ${index + 1}`,
    ...(is1688 ? { label_verified: Boolean(displayLabel), specifications: (value?.specifications || []).map((attribute) => ({ name: text(attribute.name), value: text(attribute.value) })).filter((attribute) => attribute.name && attribute.value), price_source: { ...(value?.price_source || {}), source: value?.price_source?.source || '1688_source_sku', observed_at: value?.price_source?.observed_at || observedAt || null } } : {}),
    attributes: normalizedAttributes,
    color: text(value?.color) || null,
    size: text(value?.size) || null,
    price_cny: number(value?.price_cny ?? value?.price),
    image: absoluteImage(value?.image, baseUrl),
    availability: typeof value?.availability === "boolean" ? value.availability : null,
    minimum_quantity: number(value?.minimum_quantity),
    quantity_price_tiers: quantityTiers(value?.quantity_price_tiers),
  });
  };
  const attributeGroups = (groups, baseUrl) => (groups || []).map((group, index) => ({
    group_id: text(group?.group_id || group?.id) || `group-${index + 1}`,
    name: text(group?.name || group?.label) || `Phân loại ${index + 1}`,
    semantic: ["color", "size"].includes(group?.semantic) ? group.semantic : null,
    values: (group?.values || []).map((value) => ({
      value_id: text(value?.value_id || value?.id) || null,
      label: text(value?.label || value?.value || value?.name),
      image: absoluteImage(value?.image, baseUrl),
      availability: typeof value?.availability === "boolean" ? value.availability : null,
    })).filter((value) => value.label),
  })).filter((group) => group.values.length);
  const normalizeProduct = (raw, context = {}) => {
    const normalizedUrl = normalizeUrl(raw?.normalized_url || raw?.source_url || raw?.url || context.url);
    const platform = platformForUrl(normalizedUrl);
    const normalizedImages = images([raw?.main_image, raw?.image, raw?.img, ...(raw?.images || [])], normalizedUrl);
    const skus = (raw?.skus || []).map((entry, index) => typeof entry === "string" ? sku({ label: entry }, normalizedUrl, index, raw?.extracted_at || new Date().toISOString()) : sku(entry, normalizedUrl, index, raw?.extracted_at || new Date().toISOString()));
    const groups = attributeGroups(raw?.attribute_groups, normalizedUrl);
    const inferredVariants = groups.length > 0 || skus.some((entry) => entry.attributes.length > 0);
    const hasVariants = typeof raw?.has_variants === "boolean" ? raw.has_variants : inferredVariants;
    const skuComplete = typeof raw?.sku_extraction_complete === "boolean"
      ? raw.sku_extraction_complete
      : (platform === "1688" ? false : hasVariants ? skus.length > 0 && skus.every((entry) => entry.sku_id && (!groups.length || entry.attributes.length === groups.length)) : true);
    const rawPrice = raw?.price_cny ?? raw?.price;
    const range = String(rawPrice ?? "").match(/(\d+(?:\.\d+)?)\s*[-~～–]\s*(\d+(?:\.\d+)?)/);
    const price = range ? null : number(rawPrice);
    const title = text(raw?.title || raw?.name) || null;
    const missing = [];
    if (!title) missing.push("title");
    if (!normalizedImages.length) missing.push("images");
    if (platform === '1688' && Array.isArray(raw?.gallery_images) && !raw.gallery_images.length) missing.push('gallery_images');
    if (price === null && !skus.some((entry) => entry.price_cny !== null || entry.quantity_price_tiers.length) && !quantityTiers(raw?.quantity_price_tiers).length && raw?.min_price_cny == null && !range) missing.push("price_cny");
    if (!skuComplete) missing.push("skus");
    const missingSkuPrices = platform === '1688' ? skus.filter((entry) => entry.price_cny == null && !entry.quantity_price_tiers.length
      && !(raw?.quantity_price_policy?.verification_status === 'verified' && raw.quantity_price_policy.applies_to_all_skus === true && quantityTiers(raw.quantity_price_tiers).length)).length : 0;
    if (missingSkuPrices) missing.push('sku_prices');
    if (raw?.diagnostics?.requested_sku_id && !raw?.selected_sku_id) missing.push("selected_sku_id");
    return {
      protocol_version: PROTOCOL_VERSION,
      request_id: context.requestId || raw?.request_id || null,
      platform,
      product_id: text(raw?.product_id) || productId(normalizedUrl),
      source_url: text(raw?.source_url || raw?.url || context.url) || normalizedUrl,
      normalized_url: normalizedUrl,
      title,
      title_original: text(raw?.title_original || raw?.title) || null,
      seller_name: text(raw?.seller_name || raw?.seller).replace(/\s*(?:\d+(?:\.\d+)?\s*(?:好评率|综合评分|评分)|好评率|平均\s*\d+\s*(?:小时|天)).*$/u, "").trim() || null,
      shop_source: normalizeShopSource(raw, normalizedUrl),
      seller_name_original: text(raw?.seller_name || raw?.seller) || null,
      seller_url: text(raw?.seller_url || raw?.sellerUrl) || null,
      main_image: normalizedImages[0] || null,
      images: normalizedImages,
      ...(platform === '1688' ? { gallery_images: images(raw?.gallery_images ?? raw?.images ?? [], normalizedUrl, 100), detail_images: images(raw?.detail_images || [], normalizedUrl, 200), gallery_source: text(raw?.gallery_source) || 'legacy_unspecified' } : {}),
      minimum_quantity: number(raw?.minimum_quantity),
      sales_unit: text(raw?.sales_unit) || null,
      field_sources: raw?.field_sources || null,
      observed_prices: Array.isArray(raw?.observed_prices) ? raw.observed_prices : [],
      ...(platform === '1688' ? {
        data_quality: { sku_mapping_complete: skuComplete, sku_count: skus.length, missing_sku_prices: missingSkuPrices,
          price_complete: missingSkuPrices === 0 && (skus.length > 0 || price != null),
          gallery_url_count: images(raw?.gallery_images ?? raw?.images ?? [], normalizedUrl, 100).length,
          sku_image_url_count: skus.filter((entry) => entry.image).length,
          detail_url_count: images(raw?.detail_images || [], normalizedUrl, 200).length, customer_image_loading: 'not_observed' },
        quantity_price_policy: raw?.quantity_price_policy?.verification_status === 'verified' && ['offer', 'sku'].includes(raw.quantity_price_policy.quantity_basis) && text(raw.quantity_price_policy.source)
          ? { verification_status: 'verified', quantity_basis: raw.quantity_price_policy.quantity_basis, mixed_sku_allowed: raw.quantity_price_policy.mixed_sku_allowed === true, applies_to_all_skus: raw.quantity_price_policy.applies_to_all_skus === true, source: text(raw.quantity_price_policy.source) }
          : { verification_status: 'unverified', quantity_basis: 'unknown', ...(raw?.quantity_price_policy?.applies_to_all_skus === false ? { applies_to_all_skus: false, source: text(raw.quantity_price_policy.source) || 'scope_unverified' } : {}) },
        moq_scope: ['offer', 'sku'].includes(raw?.moq_scope) ? raw.moq_scope : 'unknown',
        product_attributes: (Array.isArray(raw?.product_attributes) ? raw.product_attributes : []).slice(0, 100).map((attribute) => ({ name: text(attribute.name || attribute.label), value: text(attribute.value) })).filter((attribute) => attribute.name && attribute.value),
        service_options: (Array.isArray(raw?.service_options) ? raw.service_options : []).slice(0, 50).map((option) => ({ name: text(option.name || option.label), values: (Array.isArray(option.values) ? option.values : []).slice(0, 50).map((value) => text(value?.name || value?.label || value)).filter(Boolean) })).filter((option) => option.name),
      } : {}),
      diagnostics: platform === '1688' ? { ...raw?.diagnostics, data_checkpoints: { ...raw?.diagnostics?.data_checkpoints,
        normalized: { sku_count: skus.length, priced_skus: skus.filter((entry) => entry.price_cny != null).length,
          stocked_skus: skus.filter((entry) => entry.stock != null).length,
          gallery_count: images(raw?.gallery_images ?? raw?.images ?? [], normalizedUrl, 100).length,
          detail_image_count: images(raw?.detail_images || [], normalizedUrl, 200).length,
          tier_count: quantityTiers(raw?.quantity_price_tiers).length } } } : raw?.diagnostics || null,
      currency: "CNY",
      price_cny: price,
      original_price_cny: number(raw?.original_price_cny ?? raw?.originalPrice),
      min_price_cny: number(raw?.min_price_cny ?? range?.[1]),
      max_price_cny: number(raw?.max_price_cny ?? range?.[2]),
      selected_sku_id: text(raw?.selected_sku_id) || null,
      selected_color: text(raw?.selected_color || raw?.color) || null,
      selected_size: text(raw?.selected_size || raw?.size) || null,
      quantity: number(raw?.quantity) || 1,
      skus,
      attribute_groups: groups,
      valid_sku_combinations: skus.filter((entry) => entry.sku_id).map((entry) => ({ sku_id: entry.sku_id, attribute_value_ids: entry.attributes.map((attribute) => attribute.value_id).filter(Boolean) })),
      has_variants: hasVariants,
      sku_extraction_complete: skuComplete,
      variant_price_cny: number(raw?.variant_price_cny),
      quantity_price_tiers: quantityTiers(raw?.quantity_price_tiers),
      extraction_source: context.source || raw?.extraction_source || "extension_dom",
      extraction_status: missing.length === 0 ? "success" : (title || normalizedImages.length || price !== null ? "partial" : "unavailable"),
      missing_fields: missing,
      extracted_at: new Date().toISOString(),
    };
  };

  function normalizeShopSource(raw, productUrl) {
    const sourcePlatform = platformForUrl(productUrl);
    const platform = sourcePlatform === "1688" ? "1688" : sourcePlatform ? "taobao" : null;
    const product_id = productId(productUrl);
    const candidate = text(raw?.seller_url || raw?.sellerUrl || raw?.shop_url);
    let shop_url = null, shop_id = null;
    try {
      const url = new URL(candidate);
      const host = url.hostname.toLowerCase();
      if (!["http:", "https:"].includes(url.protocol) || url.username || url.password || url.port) throw new Error("INVALID_SHOP_URL");
      const numeric = /^shop(\d+)\.(?:taobao\.com|world\.taobao\.com|tmall\.com)$/.exec(host);
      const reserved = ["detail","www","m","s","login","passport","work","trade","member","offer","open","buyer","seller"];
      if (platform !== "1688" && numeric) shop_id = numeric[1];
      else if (platform === "1688" && /^[a-z0-9-]+\.1688\.com$/.test(host) && !reserved.includes(host.split(".")[0])) shop_id = `url:${host}`;
      if (shop_id) shop_url = `https://${host}/`;
    } catch { /* Missing or unknown structures remain unidentified. */ }
    const observed = text(raw?.shop_id) || null;
    if (!shop_id && platform === "taobao" && raw?.shop_id_source === "shop_block_attribute" && /^\d+$/.test(observed || "")) { shop_id=observed; shop_url=`https://shop${shop_id}.taobao.com/`; }
    if (shop_id && observed && platform === "taobao" && observed !== shop_id) { shop_id=null; shop_url=null; }
    return { platform, product_id, shop_id_observed: observed, product_url: productUrl, source_url: text(raw?.source_url || productUrl),
      shop_id, shop_url, shop_url_original: candidate || null,
      shop_name: text(raw?.seller_name || raw?.seller).replace(/\s*(?:\d+(?:\.\d+)?\s*(?:好评率|综合评分|评分)|好评率|平均\s*\d+\s*(?:小时|天)).*$/u, "").trim() || null,
      seller_id: text(raw?.seller_id) || null, collected_at: new Date().toISOString(), collection_source: "customer_extension",
      verification_status: shop_id && product_id ? "identified" : "unavailable" };
  }

  function mergeSameOffer(primary, incoming, context) {
    const expectedId = productId(context.url);
    if (!expectedId || incoming?.platform !== '1688' || incoming.product_id !== expectedId || productId(incoming.normalized_url) !== expectedId) throw new Error('FRAME_PRODUCT_ID_MISMATCH');
    const base = primary || normalizeProduct({ url: context.url });
    if (base.product_id !== expectedId) throw new Error('PRIMARY_PRODUCT_ID_MISMATCH');
    const merged = { ...base, url: context.url, source_url: context.url, normalized_url: context.url };
    for (const key of ['title', 'seller_name', 'seller_url', 'price_cny', 'min_price_cny', 'max_price_cny', 'minimum_quantity', 'sales_unit']) {
      if (merged[key] == null && incoming[key] != null) merged[key] = incoming[key];
    }
    merged.images = [...new Set([...(base.images || []), ...(incoming.images || [])])];
    merged.gallery_images = [...new Set([...(base.gallery_images || []), ...(incoming.gallery_images || [])])];
    merged.detail_images = [...new Set([...(base.detail_images || []), ...(incoming.detail_images || [])])];
    merged.main_image = base.main_image || incoming.main_image;
    if (!base.sku_extraction_complete && incoming.skus?.length && (!base.skus?.length || incoming.sku_extraction_complete)) {
      merged.skus = incoming.skus; merged.attribute_groups = incoming.attribute_groups?.length ? incoming.attribute_groups : base.attribute_groups;
      merged.has_variants = base.has_variants || incoming.has_variants; merged.sku_extraction_complete = incoming.sku_extraction_complete && (!base.attribute_groups?.length || incoming.attribute_groups?.length > 0);
      merged.selected_sku_id = incoming.selected_sku_id;
    }
    // Complete combinations do not imply complete prices/images/stock. Fill only
    // missing scalar fields for the same explicit SKU ID in a verified frame.
    merged.skus = (merged.skus || []).map((sku) => {
      const extra = incoming.skus?.find((entry) => entry.sku_id === sku.sku_id);
      if (!extra) return sku;
      const result = { ...sku };
      for (const key of ['price_cny', 'image', 'stock', 'availability', 'minimum_quantity']) if (result[key] == null && extra[key] != null) {
        result[key] = extra[key];
        if (key === 'price_cny') result.price_source = extra.price_source;
      }
      if (!result.quantity_price_tiers?.length && extra.quantity_price_tiers?.length) result.quantity_price_tiers = extra.quantity_price_tiers;
      return result;
    });
    if (!base.quantity_price_tiers?.length && incoming.quantity_price_tiers?.length) merged.quantity_price_tiers = incoming.quantity_price_tiers;
    if (base.quantity_price_policy?.verification_status !== 'verified' && incoming.quantity_price_policy?.verification_status === 'verified') merged.quantity_price_policy = incoming.quantity_price_policy;
    if (!base.service_options?.length && incoming.service_options?.length) merged.service_options = incoming.service_options;
    if (!base.product_attributes?.length && incoming.product_attributes?.length) merged.product_attributes = incoming.product_attributes;
    merged.observed_prices = [...(base.observed_prices || []), ...(incoming.observed_prices || [])];
    merged.field_sources = { ...base.field_sources, verified_sku_frame: { product_id: expectedId, source: context.frameUrl, verification_status: 'matched_offer_id', frame_id: context.frameId } };
    merged.diagnostics = { ...base.diagnostics, verified_sku_frame: { frame_id: context.frameId, offer_id: expectedId, missing_fields: incoming.missing_fields, diagnostics: incoming.diagnostics } };
    const normalized = normalizeProduct(merged, { url: context.url, source: '1688_document_and_verified_sku_frame' });
    normalized.diagnostics.missing_reasons = Object.fromEntries(Object.entries(base.diagnostics?.missing_reasons || {}).filter(([field]) => normalized.missing_fields.includes(field)));
    return normalized;
  }

  globalThis.VietTrungProductContract = Object.freeze({ PROTOCOL_VERSION, platformForUrl, normalizeUrl, normalizeProduct, normalizeShopSource, mergeSameOffer });
})();
