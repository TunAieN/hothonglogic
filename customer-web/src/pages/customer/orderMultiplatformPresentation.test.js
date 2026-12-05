import { expect, it } from 'vitest';
import { groupRecordedTotals, groupsByProduct, groupsByShop, itemPlatform, itemSubtotal, itemVariant, itemPriceState, orderCny, orderDisplayCounts, orderPlatform, orderVnd } from './orderMultiplatformPresentation.js';

const item = (platform, id) => ({ id, product_link: `https://detail.${platform}.com/${platform === '1688' ? `offer/${id}.html` : `item.htm?id=${id}`}` });
it('recognizes every item host and a mixed order independently of the first item', () => {
  expect(['1688', 'taobao', 'tmall'].map((p) => itemPlatform(item(p, 1)))).toEqual(['1688', 'taobao', 'tmall']);
  expect(orderPlatform({ items: [item('tmall', 1), item('1688', 2)] })).toBe('mixed');
  for (const product_link of ['https://detail.1688.com.evil.test/offer/1.html', 'https://evil.test/?url=https://1688.com', 'javascript:alert(1)', 'https://user@1688.com/']) expect(itemPlatform({ product_link })).toBe('unknown');
});

it('counts products, SKU rows and quantities separately without merging unknown product identities', () => {
  const items = [{ ...item('1688', 100), quantity: 2 }, { ...item('1688', 100), id: 101, quantity: 3 }, { ...item('tmall', 200), quantity: 4 }];
  expect(orderDisplayCounts({ items })).toMatchObject({ products: 2, rows: 3, quantity: 9 });
  expect(groupsByProduct({ items: [{ id: 1, product_link: 'https://unknown.test/product?offer=1' }, { id: 2, product_link: 'https://unknown.test/product?offer=2' }] })).toHaveLength(2);
  expect(itemVariant({ variant_label: '1' })).toBe('Chưa ghi nhận phân loại');
});
it('groups only actual shop identities and keeps same-name or conflicting shops separate', () => {
  const rows = [
    { ...item('taobao', 1), shop_id: '10', shop_name: 'Cùng tên' },
    { ...item('taobao', 2), shop_id: '10', shop_name: 'Tên khác' },
    { ...item('taobao', 3), shop_id: '20', shop_name: 'Cùng tên' },
    { ...item('taobao', 4), shop_name: 'Cùng tên' },
    { ...item('taobao', 5), shop_name: 'Cùng tên' },
    { ...item('taobao', 6), shop_id: '10', shop_source: { verification_status: 'conflict' } },
  ];
  expect(groupsByShop(rows).map((g) => g.items.length)).toEqual([2, 1, 1, 1, 1]);
});
it('sums recorded decimal subtotals and saved VND only, never current prices or current exchange rates', () => {
  const rows = [{ quantity: 2, price_cny: 100, reference_subtotal_cny: '0.10', subtotal_vnd: '100.00' }, { quantity: 3, reference_subtotal_cny: '0.20', subtotal_vnd: 200 }];
  expect(groupRecordedTotals(rows, { exchange_rate: 9999 })).toEqual({ cny: '0,3 CNY', vnd: '300 VND', quantity: 5 });
  expect(groupRecordedTotals(rows, { exchange_rate: null }).vnd).toBeNull();
  expect(groupRecordedTotals([...rows, { quantity: 1, reference_price_known: false }], { exchange_rate: 9999 }).cny).toBe('Chưa đủ dữ liệu giá');
});
it('keeps zero with a real saved rate and distinguishes missing portal conversion', () => {
  expect(orderVnd({ product_total_vnd: 0, exchange_rate: 3500, creation_source: 'customer_portal' })).toMatch(/0/);
  expect(orderVnd({ product_total_vnd: 0, exchange_rate: null, creation_source: 'customer_portal' })).toBe('Chưa chốt');
  expect(orderVnd({ product_total_vnd: null, exchange_rate: 3500 })).toBe('Chưa chốt');
  expect(orderVnd({ product_total_vnd: 0, creation_source: 'legacy' })).toMatch(/0/);
  expect(orderVnd({ product_total_vnd: 123456, exchange_rate: 9999 })).toMatch(/123.456/);
  expect(orderVnd({ product_total_vnd: 0, product_total_cny: '0.00', creation_source: 'customer_portal', items: [{ price_cny: 0, reference_price_known: true }] })).toMatch(/0/);
  expect(orderCny({ product_total_cny: 0, items: [{ reference_price_known: false }] })).toBe('Chưa đủ dữ liệu giá');
});
it('uses recorded subtotals including zero, never recalculates using source tiers', () => {
  expect(itemSubtotal({ price_cny: 50, quantity: 10, reference_subtotal_cny: '5.00', quantity_price_tiers: [{ price_cny: 1 }] })).toBe('5.00');
  expect(itemSubtotal({ reference_subtotal_cny: '0.00', subtotal_cny: 99 })).toBe('0.00');
  expect(itemSubtotal({ reference_price_known: false, subtotal_cny: 0 })).toBeNull();
  expect(itemPriceState({ creation_source: 'customer_portal', status: 'completed' }, { price_cny: 99 })).toBe('Giá tham khảo');
});
it('uses meaningful attributes before index labels and groups only matching products', () => {
  expect(itemVariant({ variant_label: '0', color: 'Đỏ', size: 'L' })).toBe('Đỏ / L');
  expect(itemVariant({ variant_label: 'Đen / M' })).toBe('Đen / M');
  const rows = [item('1688', 11), { ...item('1688', 11), id: 12, product_link: 'https://detail.1688.com/offer/11.html?eSkuId=22' }, item('1688', 13), item('tmall', 11)];
  expect(groupsByProduct({ items: rows }).map((g) => g.items.length)).toEqual([2, 1, 1]);
});
