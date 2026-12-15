import { fireEvent, render, screen, within, waitFor } from '@testing-library/react';
import { beforeEach, expect, it, vi } from 'vitest';
import capture from '../../../scripts/fixtures/1688-sku-current-price-20261212.json';
import { replay1688Capture } from '../../../scripts/replay-1688-capture.mjs';
import { mapExtensionProduct } from './customerExtension.js';
import { cnyUnits, quote1688, wholesaleCartPayloads } from './ali1688Wholesale.js';
import { addManyItems, getCart, getDrafts, saveDraft } from './customerLocalCart.js';
import Ali1688PurchasePanel from '../components/customer/Ali1688PurchasePanel.jsx';
vi.mock('../api/publicPricing.js', () => ({ getPublicPricing: vi.fn().mockResolvedValue({}) }));
beforeEach(() => { localStorage.clear(); document.body.replaceChildren(); });
const actual = () => capture.records.find((record) => record.request_id === 'e600ea1a1a874b2780667d3dfccdbdf1');
const formFor = (product) => { const mapped = mapExtensionProduct(product); return { ...mapped, product_link: mapped.normalized_url,
  product_name: mapped.title, product_image: mapped.image, base_price_cny: mapped.price_cny, metadataStatus: mapped.status, metadataSource: 'extension', note: '' }; };

it('replays both real 1.0.10 captures through MAIN, parser, contract, bridge and exact cart/draft arithmetic', () => {
  for (const record of capture.records) {
    const { product } = replay1688Capture(record, document);
    expect(product.product_id).toBe('902736997689');
    expect(product.skus).toHaveLength(1);
    expect(product.skus[0]).toMatchObject({ sku_id: '6319060087741', spec_id: '31cc26b4365a214fb4a4c81bf6589bed', price_cny: 5.01, stock: 53006, image: null });
    expect(product.skus[0].price_cny).not.toBe(1);
    expect(product.quantity_price_tiers).toEqual([{ minimum_quantity: 1, price_cny: 5.01, eligibility: 'unspecified' }]);
    expect(product.skus[0].price_source).toMatchObject({ currency: 'CNY', currency_source: 'same_offer_product_dom_CNY', field: 'currentPrice' });
    const form = formFor(product), quote = quote1688(form, [{ sku: product.skus[0], quantity: 2 }]);
    expect(quote.total).toBe(cnyUnits('10.02'));
    expect(quote.error).toBe('');
    expect(quote.rows[0].priceStatus).toBe('verified'); // Reference price, never official settlement.
    const payload = wholesaleCartPayloads(form, quote);
    expect(payload[0]).toMatchObject({ offer_id: '902736997689', sku_id: '6319060087741', spec_id: product.skus[0].spec_id, reference_price_cny: 5.01, quantity: 2, image_source: 'offer_fallback' });
    expect(payload[0].main_image).toBe(product.gallery_images[0]);
    const qaId = record.diagnostic_mode === 'website_request' ? 991001 : 991002;
    addManyItems(qaId, payload);
    expect(getCart(qaId).items[0]).toMatchObject({ reference_price_cny: 5.01, quantity: 2, spec_id: product.skus[0].spec_id, image_source: 'offer_fallback' });
    saveDraft(qaId, payload, '', 'Captured product');
    expect(getDrafts(qaId)[0].items[0]).toMatchObject({ reference_price_cny: 5.01, quantity: 2 });
    expect(quote1688(form, [{ sku: product.skus[0], quantity: 53007 }]).error).toContain('tồn kho');
  }
});

it('renders the actual captured price, quantity total, locked price and clearly marked offer image fallback', async () => {
  const { product } = replay1688Capture(actual(), document);
  document.body.replaceChildren();
  const add = vi.fn();
  render(<Ali1688PurchasePanel product={formFor(product)} routes={{ cart: '/cart' }} cart={{ items: [], addManyItems: add }} onFieldChange={vi.fn()} />);
  const image = screen.getByRole('button', { name: 'Xem ảnh SKU 6319060087741' });
  expect(image).toHaveAttribute('data-image-source', 'offer_fallback');
  expect(image.querySelector('img')).toHaveAttribute('src', product.gallery_images[0]);
  expect(image.querySelector('img')).toHaveAttribute('referrerpolicy', 'no-referrer');
  expect(screen.getByText('Ảnh đại diện sản phẩm')).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Bổ sung giá thủ công 6319060087741' })).toBeDisabled();
  fireEvent.change(screen.getByLabelText('Số lượng 6319060087741'), { target: { value: '2' } });
  expect(screen.getAllByText('10,02 CNY')).toHaveLength(2);
  const row = screen.getByLabelText('Số lượng 6319060087741').closest('tr');
  expect(within(row).getByText('5,01 CNY')).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Thêm vào giỏ hàng' }));
  await waitFor(() => expect(add).toHaveBeenCalledTimes(1));
  expect(add.mock.calls[0][0][0]).toMatchObject({ reference_price_cny: 5.01, quantity: 2 });
});
