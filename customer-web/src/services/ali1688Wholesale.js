// Only 1688. Estimates retain their assumptions and never become confirmed prices.
const SCALE = 1000000n;
export function cnyUnits(value) {
  const match = String(value ?? '').trim().match(/^(\d+)(?:\.(\d{1,6}))?$/);
  return match ? BigInt(match[1]) * SCALE + BigInt((match[2] || '').padEnd(6, '0')) : null;
}
export function formatCny(units) {
  if (units == null) return 'Chưa xác định';
  const value = BigInt(units);
  const fraction = (value % SCALE).toString().padStart(6, '0').replace(/0+$/, '');
  return `${(value / SCALE).toLocaleString('vi-VN')}${fraction ? `,${fraction}` : ''} CNY`;
}
export function tierAt(tiers, quantity) {
  return [...(tiers || [])].filter((tier) => Number(tier.minimum_quantity) <= quantity && (tier.maximum_quantity == null || quantity <= Number(tier.maximum_quantity)))
    .sort((a, b) => Number(b.minimum_quantity) - Number(a.minimum_quantity))[0] || null;
}
export const salesUnitLabel = (unit) => ({ '双': 'đôi (双)', '件': 'chiếc (件)', '个': 'cái (个)', '套': 'bộ (套)', '箱': 'thùng (箱)', '包': 'gói (包)' })[unit] || unit || 'sản phẩm';
export function skuDisplayLabel(sku) {
  const attributes = (sku?.attributes || []).filter((attr) => attr.name && attr.value).map((attr) => `${attr.name}: ${attr.value}`).join(' / ');
  const label = String(sku?.label || '').trim();
  return (label && !/^\d+$/.test(label) && label !== 'Chưa lấy được tên phân loại' && label !== sku?.sku_id ? label : '') || attributes;
}
export function quote1688(product, selections) {
  const rows = selections.filter((row) => Number(row.quantity) > 0);
  const totalQuantity = rows.reduce((sum, row) => sum + Number(row.quantity), 0);
  const policy = product.quantity_price_policy || {};
  const verifiedPolicy = policy.verification_status === 'verified' && ['offer', 'sku'].includes(policy.quantity_basis);
  const quoted = rows.map((row) => {
    const sku = row.sku || null;
    const quantity = Number(row.quantity);
    let reason = '', units = null, tier = null, priceStatus = 'unverified', explanation = '', quantityBasis = 'unknown';
    if (!Number.isSafeInteger(quantity) || quantity < 1 || quantity > 100000) reason = 'Số lượng phải là số nguyên từ 1 đến 100.000.';
    else if (sku?.availability === false || (sku?.stock != null && quantity > Number(sku.stock))) reason = 'Số lượng vượt tồn kho đã xác minh.';
    else if (quantity < (Number(sku?.minimum_quantity) || 1)) reason = `SKU cần tối thiểu ${sku.minimum_quantity}.`;
    const sourceLocked = product.metadataSource === 'extension' && (sku || !row.manual);
    if (!sourceLocked && row.manualPrice !== '' && row.manualPrice != null) {
      units = cnyUnits(row.manualPrice); priceStatus = 'manual';
      explanation = 'Giá khách nhập thủ công; nhân viên cần xác nhận.'; quantityBasis = 'manual';
      if (units == null) reason = 'Giá nhập tay không hợp lệ (tối đa 6 chữ số thập phân).';
    } else {
      const ownTiers = sku?.quantity_price_tiers || [];
      const offerTiers = product.quantity_price_tiers || [];
      const canUseOfferTiers = (!sku && product.sku_extraction_complete && !product.has_variants)
        || (policy.applies_to_all_skus !== false && (!verifiedPolicy || policy.applies_to_all_skus === true));
      const tiers = ownTiers.length ? ownTiers : canUseOfferTiers && (!sku || sku.price_cny == null || policy.applies_to_all_skus === true || (offerTiers.length && cnyUnits(sku.price_cny) === cnyUnits(offerTiers[0].price_cny))) ? offerTiers : [];
      if (tiers.length) {
        const canMix = policy.quantity_basis !== 'offer' || rows.length <= 1 || policy.mixed_sku_allowed === true;
        const verifiedTierScope = verifiedPolicy && canMix && (ownTiers.length > 0 || !sku || policy.applies_to_all_skus === true);
        quantityBasis = verifiedTierScope ? policy.quantity_basis : 'sku_estimate';
        tier = tierAt(tiers, quantityBasis === 'offer' ? totalQuantity : quantity);
        if (tier) {
          units = cnyUnits(tier.price_cny);
          const conditional = ['conditional_unverified', 'account', 'promotion'].includes(tier.eligibility);
          priceStatus = verifiedTierScope && !conditional ? 'verified' : 'estimated';
          explanation = priceStatus === 'estimated' ? `${quantityBasis === 'sku_estimate' ? 'Tạm tính riêng từng dòng theo bậc giá nguồn; chưa xác minh phạm vi áp dụng/cộng gộp SKU.' : 'Tạm tính theo quy tắc số lượng nguồn.'}${conditional ? ' Điều kiện ưu đãi/tài khoản chưa được xác minh.' : ''}` : 'Giá nguồn theo chính sách số lượng đã xác minh; nhân viên xác nhận trước khi mua.';
        } else explanation = 'Không có bậc giá nguồn phù hợp với số lượng này.';
      } else if (sku) units = cnyUnits(sku.price_cny);
      else if (product.sku_extraction_complete && !product.has_variants) units = cnyUnits(product.base_price_cny);
      if (units != null && priceStatus === 'unverified') {
        quantityBasis = sku ? 'fixed_sku' : 'fixed_product';
        const conditional = ['conditional_unverified', 'account', 'promotion'].includes(sku?.price_source?.eligibility);
        priceStatus = conditional ? 'estimated' : 'verified'; explanation = conditional ? 'Tạm tính theo giá SKU nguồn; điều kiện ưu đãi chưa xác minh.' : 'Giá riêng SKU lấy từ nguồn; nhân viên xác nhận trước khi mua.';
      }
      if (units == null && !explanation) explanation = sku ? 'Thiếu giá riêng SKU và bảng giá nguồn có ngưỡng số lượng.' : 'Chưa xác minh phân loại hoặc chưa có giá nguồn đủ căn cứ.';
    }
    const tierSource = tier && !(sku?.quantity_price_tiers || []).includes(tier) ? policy.source || product.field_sources?.price?.source : null;
    const priceContext = { source: priceStatus === 'manual' ? 'customer_manual' : tierSource || sku?.price_source?.source || product.field_sources?.price?.source || 'extension_product_source', observed_at: priceStatus === 'manual' ? null : sku?.price_source?.observed_at || product.extracted_at || null,
      quantity_basis: quantityBasis, minimum_quantity: tier?.minimum_quantity ?? sku?.minimum_quantity ?? product.minimum_quantity ?? null,
      verification_status: priceStatus, conditions: explanation, quantity, unit_price_cny: units == null ? null : Number(units) / Number(SCALE) };
    return { ...row, quantity, units, tier, priceStatus, explanation, priceContext, reason, subtotal: units == null ? null : units * BigInt(Number.isSafeInteger(quantity) ? quantity : 0) };
  });
  const moq = Number(product.minimum_quantity) || 1;
  // Unknown MOQ scope is conservatively checked per selected row as well.
  const moqError = rows.length && (totalQuantity < moq || (rows.length > 1 && product.moq_scope !== 'offer' && rows.some((row) => Number(row.quantity) < moq))) ? `Số lượng đặt tối thiểu: ${moq}. ${rows.length > 1 && product.moq_scope !== 'offer' ? 'Chưa xác minh MOQ cộng gộp; mỗi dòng cần đạt MOQ.' : ''}` : '';
  return { rows: quoted, totalQuantity, total: quoted.length && quoted.every((row) => row.subtotal != null) ? quoted.reduce((sum, row) => sum + row.subtotal, 0n) : null,
    error: quoted.find((row) => row.reason)?.reason || moqError, policyVerified: verifiedPolicy,
    unknownPrices: quoted.filter((row) => row.units == null).length, estimatedPrices: quoted.filter((row) => row.priceStatus === 'estimated').length };
}
export function wholesaleCartPayloads(product, quote) {
  if (quote.error || !quote.rows.length || !product.product_name?.trim()) throw new Error(quote.error || 'Nhập tên sản phẩm và chọn ít nhất một dòng có số lượng.');
  const offerId = new URL(product.product_link).pathname.match(/\/offer\/(\d+)/)?.[1];
  return quote.rows.map((row) => {
    const attributes = row.sku?.attributes || [];
    const label = row.labelOverride || skuDisplayLabel(row.sku) || row.label || 'Phân loại chưa xác minh';
    const statusNote = row.priceStatus === 'manual' ? 'Giá nhập thủ công, cần nhân viên xác nhận.' : row.priceStatus === 'estimated' ? `Tạm tính theo giá nguồn, chưa phải giá đã chốt. ${row.explanation}` : row.units == null ? `Chưa xác minh giá, cần báo lại. ${row.explanation}` : 'Giá nguồn tham khảo, nhân viên xác nhận trước khi mua.';
    return { platform: '1688', product_url: product.product_link, title: product.product_name, main_image: row.sku?.image || product.images?.[0] || product.product_image || null,
      image_source: row.sku?.image ? 'sku' : 'offer_fallback', spec_id: row.sku?.spec_id || null,
      sku_id: row.sku?.sku_id || null, selected_attributes: Object.fromEntries(attributes.map((attribute) => [attribute.name, attribute.value])), variant_label: label,
      quantity: row.quantity, reference_price_cny: row.units == null ? null : Number(row.units) / Number(SCALE),
      reference_price_source: product.metadataSource === 'extension' && (row.sku || !row.manual) ? 'extension' : 'customer',
      product_note: [product.note, row.labelOverride ? 'Tên phân loại khách bổ sung, cần đối chiếu SKU nguồn.' : '', !row.sku && !product.sku_extraction_complete ? 'Phân loại nhập thủ công, chưa xác minh SKU.' : '', product.sales_unit ? `Đơn vị bán: ${salesUnitLabel(product.sales_unit)}.` : '', statusNote].filter(Boolean).join('\n'),
      seller: product.seller, seller_url: product.seller_url, shop_name: product.shop_name, shop_source: product.shop_source,
      sku_required: Boolean(row.sku), offer_id: offerId, price_status: row.priceStatus,
      sales_unit: product.sales_unit || null, price_context: row.priceContext,
      quantity_price_basis: product.quantity_price_policy?.quantity_basis || 'unknown' };
  });
}
