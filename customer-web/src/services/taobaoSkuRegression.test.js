import { expect, it } from 'vitest';
import observations from '../../../scripts/fixtures/taobao-sku-prices-chrome-20261212.json';
import { mapExtensionProduct } from './customerExtension.js';
import { priceForQuantity, resolveSelectedSku } from './skuSelection.js';

it('keeps actual Chrome per-SKU prices and selection identity through frontend normalization', () => {
  const observed = observations.records.filter((record) => record.product.selected_sku_id === record.requested_sku_id);
  expect(observed.length).toBeGreaterThanOrEqual(4);
  for (const record of observed) {
    const product = mapExtensionProduct({ ...record.product, platform: 'Taobao', normalized_url: record.requested_url,
      has_variants: true, sku_extraction_complete: true });
    const sourceSku = record.product.skus.find((sku) => sku.sku_id === record.requested_sku_id);
    const selection = Object.fromEntries(sourceSku.attributes.map((attribute) => [attribute.group_id, attribute.value_id]));
    const sku = resolveSelectedSku(product.attribute_groups, product.skus, selection);
    expect(sku.sku_id).toBe(record.requested_sku_id);
    expect(priceForQuantity({ product, sku, quantity: 3 })).toBe(sourceSku.price_cny);
    for (const unpriced of product.skus.filter((entry) => entry.price_cny == null)) {
      expect(priceForQuantity({ product, sku: unpriced, quantity: 5, fallbackPrice: product.price_cny })).toBeNull();
    }
  }
});
