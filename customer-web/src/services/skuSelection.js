export const selectionEntries = (groups, selection) => (groups || []).map((group) => ({
  group,
  value: group.values?.find((option) => option.value_id === selection?.[group.group_id]) || null,
}));

export function skuMatchesSelection(sku, selection, ignoredGroupId = null) {
  const selected = Object.entries(selection || {}).filter(([groupId, valueId]) => groupId !== ignoredGroupId && valueId);
  return selected.every(([groupId, valueId]) => sku.attributes?.some((attribute) => attribute.group_id === groupId && attribute.value_id === valueId));
}

export function optionIsSelectable(groupId, valueId, skus, selection, extractionComplete) {
  if (!extractionComplete || !(skus || []).length) return true;
  return skus.some((sku) => sku.availability !== false
    && skuMatchesSelection(sku, selection, groupId)
    && sku.attributes?.some((attribute) => attribute.group_id === groupId && attribute.value_id === valueId));
}

export function resolveSelectedSku(groups, skus, selection) {
  if (!(groups || []).length || Object.keys(selection || {}).length < groups.length) return null;
  return (skus || []).find((sku) => sku.availability !== false && groups.every((group) => sku.attributes?.some((attribute) => attribute.group_id === group.group_id && attribute.value_id === selection[group.group_id]))) || null;
}

export function variantLabel(groups, selection) {
  return selectionEntries(groups, selection).map(({ group, value }) => value ? `${group.name}: ${value.label}` : null).filter(Boolean).join(" / ");
}

export function semanticValue(groups, selection, semantic) {
  return selectionEntries(groups, selection).find(({ group, value }) => group.semantic === semantic && value)?.value?.label || "";
}

export function priceForQuantity({ sku, productTiers = [], quantity, fallbackPrice = null, product = null }) {
  // Unknown variants cannot establish that an offer-wide tier applies to this SKU.
  const is1688 = String(product?.platform || product?.source).toLowerCase() === '1688';
  if (!sku && product && (product.has_variants || (is1688 && (product.sku_extraction_complete !== true || product.requested_sku_id || product.diagnostics?.requested_sku_id)))) return null;
  const tiers = sku ? (sku.quantity_price_tiers || []) : productTiers;
  const numericQuantity = Math.max(1, Number(quantity) || 1);
  const tier = [...(tiers || [])].filter((entry) => Number(entry.minimum_quantity) <= numericQuantity && (entry.maximum_quantity == null || numericQuantity <= Number(entry.maximum_quantity)) && entry.price_cny != null).sort((a, b) => Number(b.minimum_quantity) - Number(a.minimum_quantity))[0];
  return tier?.price_cny ?? (sku ? sku.price_cny ?? null : fallbackPrice ?? null);
}
