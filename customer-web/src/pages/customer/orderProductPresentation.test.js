import { describe, expect, it } from 'vitest';
import { knownShopCount, productPresentation, safeExternalUrl, shopLink, splitLegacyShopNote } from './orderProductPresentation.js';

const item = (id, shopId = '496732320') => ({ id, product_link: `https://detail.tmall.com/item.htm?id=${id}`, shop_id: shopId,
  shop_source: { verification_status: 'identified', shop_id: shopId, shop_url: `https://shop${shopId}.taobao.com/category.htm?spm=tracking&topIds=${id}`, shop_name: '源店铺' } });

describe('customer product display metadata', () => {
  it('uses structured metadata first and normalizes shop navigation without changing the item', () => {
    const input = { ...item(1), note: 'Shop URL nguồn: https://shop433094810.taobao.com/?topIds=1\nĐóng gói cẩn thận', price_cny: '5.01', quantity: 2 };
    const before = structuredClone(input);
    expect(productPresentation(input)).toMatchObject({ platform: 'Tmall', shopName: '源店铺', shopUrl: 'https://shop496732320.taobao.com/', note: 'Đóng gói cẩn thận', shopKey: 'taobao:496732320' });
    expect(input).toEqual(before);
  });

  it('extracts only the labeled valid legacy URL and preserves real notes without trusting them', () => {
    const note = 'Giữ màu xanh\nShop URL nguồn: https://shop496732320.taobao.com/category.htm?spm=x&topIds=2\nGói riêng\nhttps://example.com/my-note';
    const display = productPresentation({ product_link: item(1).product_link, note });
    expect(display.shopUrl).toBe('https://shop496732320.taobao.com/');
    expect(display.note).toBe('Giữ màu xanh\nGói riêng\nhttps://example.com/my-note');
    expect(display.shopKey).toBeNull();
    expect(knownShopCount([{ note, product_link: item(1).product_link }])).toBeNull();
  });

  it('counts only complete trusted identities and does not group by names or tracking parameters', () => {
    expect(knownShopCount([item(1), item(2), item(3, '433094810')])).toBe(2);
    expect(knownShopCount([item(1)])).toBe(1);
    expect(knownShopCount([item(1), { shop_name: '源店铺' }])).toBeNull();
    expect(knownShopCount([])).toBeNull();
    expect(productPresentation({ ...item(1), shop_source: { verification_status: 'conflict' } }).shopKey).toBeNull();
    expect(productPresentation({ ...item(1), shop_id: 'OTHER' }).shopKey).toBeNull();
    expect(productPresentation({ ...item(1), shop_source: { ...item(1).shop_source, platform: '1688' } }).shopUrl).toBeNull();
  });

  it('does not invent a URL when only a shop ID is known', () => {
    const display = productPresentation({ product_link: item(1).product_link, shop_id: '496732320' });
    expect(display.shopName).toBe('Shop Taobao #496732320');
    expect(display.shopUrl).toBeNull();
  });

  it('rejects unsafe links, lookalike domains and product URLs used as shop URLs', () => {
    for (const value of ['javascript:alert(1)', 'data:text/html,hello', '//shop123.taobao.com/', 'https://user:pass@shop123.taobao.com/', 'https://shop123.taobao.com:444/']) {
      expect(safeExternalUrl(value)).toBeNull();
      expect(shopLink(value)).toBeNull();
    }
    for (const value of ['https://shop123.taobao.com.evil.test/', 'https://detail.1688.com/offer/12.html', 'https://item.taobao.com/item.htm?id=123']) {
      expect(shopLink(value)).toBeNull();
      const note = `Shop URL nguồn: ${value}\nGhi chú thật`;
      expect(splitLegacyShopNote(note).note).toBe(note);
    }
    expect(shopLink('http://shop123.world.taobao.com/category.htm?topIds=4').url).toBe('https://shop123.taobao.com/');
    expect(shopLink('https://vendor.1688.com/page/offerlist.htm').url).toBe('https://vendor.1688.com/');
  });

  it('preserves long variants, SKU source fields and manual notes without duplicate attributes', () => {
    const variant = '颜色分类: 蓝色'.repeat(40);
    const input = { variant_label: variant, selected_attributes: { 颜色分类: '蓝色' }, source_sku_id: '123', note: 'Chọn hộ màu xanh' };
    expect(productPresentation(input).variant).toBe(variant);
    expect(productPresentation(input).note).toBe(input.note);
    expect(input.source_sku_id).toBe('123');
    expect(productPresentation({ variant_label: '蓝色', selected_attributes: { 尺码: 'L' } }).variant).toBe('蓝色 / 尺码: L');
  });
});
