import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { resolve } from 'node:path';
import { cwd } from 'node:process';
import { expect, it } from 'vitest';
import evidence from '../../../scripts/fixtures/1688-price-image-evidence-20261212.json';
import { mapExtensionProduct, extractionDiagnosticMessage } from './customerExtension.js';
import { quote1688 } from './ali1688Wholesale.js';

const context = vm.createContext({ URL, Date });
vm.runInContext(readFileSync(resolve(cwd(), '../extension-src/shared/product-contract.js'), 'utf8'), context);

it('replays the exact 1.0.9 request and does not mark 0/16 SKU prices complete despite the 101 starting price', () => {
  const capture = evidence.records.find((record) => record.request_id === '4785ddaec76c470f989bd615200ec09d');
  expect(capture.offer_id).toBe('1063253764759');
  expect(capture.diagnostic_mode).toBe('website_request');
  expect(capture.visibility_state).toBe('hidden');
  const raw = { ...capture.product, url: `https://detail.1688.com/offer/${capture.offer_id}.html`, has_variants: true, sku_extraction_complete: true };
  const normalized = context.VietTrungProductContract.normalizeProduct(raw);
  expect(normalized.skus).toHaveLength(16);
  expect(normalized.extraction_status).toBe('partial');
  expect(normalized.missing_fields).toContain('sku_prices');
  expect(normalized.data_quality.missing_sku_prices).toBe(16);
  const mapped = mapExtensionProduct(normalized);
  expect(extractionDiagnosticMessage(mapped)).toContain('16 SKU');
  expect(mapped.images).toEqual(capture.product.gallery_images);
  const quote = quote1688({ ...mapped, base_price_cny: 101, metadataSource: 'extension' }, mapped.skus.slice(0, 2).map((sku) => ({ sku, quantity: 2 })));
  expect(quote.total).toBeNull();
  expect(quote.rows.every((row) => row.units === null)).toBe(true);
});

it('distinguishes the visible one-SKU control and the duplicate detail observations from lost unique images', () => {
  const capture = evidence.records.find((record) => record.offer_id === '902736997689' && record.diagnostic_mode === 'current_visible_tab');
  expect(capture.visibility_state).toBe('visible');
  expect(capture.checkpoints.extracted.detail_image_count).toBe(10);
  expect(new Set(capture.product.detail_images).size).toBe(5);
  const normalized = context.VietTrungProductContract.normalizeProduct({ ...capture.product, url: 'https://detail.1688.com/offer/902736997689.html', has_variants: true, sku_extraction_complete: true });
  expect(normalized.detail_images).toEqual(capture.product.detail_images);
  expect(normalized.data_quality.missing_sku_prices).toBe(1);
  expect(normalized.data_quality.customer_image_loading).toBe('not_observed');
});
