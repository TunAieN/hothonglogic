import { fireEvent, render, screen, within, waitFor } from '@testing-library/react';
import { beforeEach, expect, it, vi } from 'vitest';
import Ali1688PurchasePanel from './Ali1688PurchasePanel.jsx';
import { getPublicPricing } from '../../api/publicPricing.js';

vi.mock('../../api/publicPricing.js', () => ({ getPublicPricing: vi.fn() }));
beforeEach(() => getPublicPricing.mockResolvedValue({}));

// Logic/render regression only. Not a live 1688 capture or acceptance screenshot.
const group = (id, name, values) => ({ group_id: id, name, values: values.map((value) => ({ value_id: value, label: value })) });
const groups = [group('color', '颜色', ['红', '黑']), group('size', '尺码', ['S', 'L']), group('material', '材质', ['棉'])];
const sku = (id, color, size, stock) => ({ sku_id: id, label: `${color}/${size}`, image: `https://img.test/${id}.jpg`, stock, price_cny: 30.99,
  attributes: [{ group_id: 'color', value_id: color, name: '颜色', value: color }, { group_id: 'size', value_id: size, name: '尺码', value: size }, { group_id: 'material', value_id: '棉', name: '材质', value: '棉' }] });
const product = { product_link: 'https://detail.1688.com/offer/123.html', product_name: 'Synthetic component test', images: ['https://img.test/gallery.jpg'], product_image: 'https://img.test/gallery.jpg', attribute_groups: groups,
  skus: [sku('real-red-s', '红', 'S', 5), sku('real-black-l', '黑', 'L', 10)], has_variants: true, sku_extraction_complete: true, metadataStatus: 'success', metadataSource: 'extension', note: '' };
it('locks source title and SKU prices while allowing quantities and separate manual rows', () => {
  render(<Ali1688PurchasePanel product={product} routes={{ cart: '/cart' }} cart={{ items: [], totals: {}, addManyItems: vi.fn() }} onFieldChange={vi.fn()} />);
  expect(screen.getByRole('button', { name: 'Sửa tên sản phẩm' })).toBeDisabled();
  expect(screen.getByRole('button', { name: 'Bổ sung giá thủ công real-red-s' })).toBeDisabled();
  expect(screen.queryByLabelText('Giá nhập tay real-red-s')).not.toBeInTheDocument();
  fireEvent.change(screen.getByLabelText('Số lượng real-red-s'), { target: { value: '2' } });
  expect(screen.getAllByText('61,98 CNY')).toHaveLength(2);
});

it('logs image failures using source host and query presence without leaking URL values', () => {
  const debug = vi.spyOn(console, 'debug').mockImplementation(() => {});
  render(<Ali1688PurchasePanel product={{ ...product, product_image: 'https://cbu01.alicdn.com/img/ibank/a.jpg?token=PRIVATE_CANARY', images: [] }} routes={{ cart: '/cart' }} cart={{ items: [] }} onFieldChange={vi.fn()} />);
  const hero = within(screen.getByLabelText('Xem ảnh sản phẩm lớn')).getByRole('img');
  fireEvent.error(hero);
  expect(debug).toHaveBeenCalledWith('[viettrung-1688-checkpoint]', expect.objectContaining({ stage: 'customer_image_load', outcome: 'failed', source_host: 'cbu01.alicdn.com', has_query: true }));
  expect(JSON.stringify(debug.mock.calls)).not.toContain('PRIVATE_CANARY');
  debug.mockRestore();
});
it('renders arbitrary attribute groups and real combinations, clamps stock and adds all selected lines once', async () => {
  const addManyItems = vi.fn();
  render(<Ali1688PurchasePanel product={product} routes={{ cart: '/cart' }} cart={{ items: [], totals: { totalQuantity: 0 }, addManyItems }} onFieldChange={vi.fn()} />);
  expect(screen.getByRole('group', { name: '材质' })).toBeInTheDocument();
  expect(screen.getAllByRole('row')).toHaveLength(3);
  fireEvent.change(screen.getByLabelText('Số lượng real-red-s'), { target: { value: '99' } });
  expect(screen.getByLabelText('Số lượng real-red-s')).toHaveValue(5);
  fireEvent.change(screen.getByLabelText('Số lượng real-black-l'), { target: { value: '3' } });
  expect(screen.getByText('247,92 CNY')).toBeInTheDocument();
  const gallery = screen.getByLabelText('Gallery sản phẩm');
  expect(within(gallery).getAllByRole('button')).toHaveLength(1);
  fireEvent.click(screen.getByLabelText('Xem ảnh SKU real-red-s'));
  expect(within(gallery).getAllByRole('button')).toHaveLength(1);
  fireEvent.click(screen.getByRole('button', { name: 'Thêm vào giỏ hàng' }));
  expect(addManyItems).toHaveBeenCalledTimes(1);
  const payloads = addManyItems.mock.calls[0][0];
  expect(payloads.map((item) => [item.sku_id, item.quantity])).toEqual([['real-red-s', 5], ['real-black-l', 3]]);
  expect(payloads[0].selected_attributes).toEqual({ 颜色: '红', 尺码: 'S', 材质: '棉' });
  await waitFor(() => expect(screen.getByLabelText('Số lượng real-red-s')).toHaveValue(0));
});
it('keeps row edits when late SKU evidence arrives and does not manufacture color/size groups', () => {
  const cart = { items: [], totals: { totalQuantity: 0 }, addManyItems: vi.fn() };
  const props = { routes: { cart: '/cart' }, cart, onFieldChange: vi.fn() };
  const { rerender } = render(<Ali1688PurchasePanel {...props} product={{ ...product, skus: [], attribute_groups: [], sku_extraction_complete: false }} />);
  expect(document.querySelectorAll('fieldset')).toHaveLength(0);
  fireEvent.change(screen.getByLabelText('Phân loại thủ công unresolved'), { target: { value: 'Khách nhập mẫu' } });
  fireEvent.change(screen.getByLabelText('Số lượng unresolved'), { target: { value: '2' } });
  fireEvent.click(screen.getByRole('button', { name: 'Bổ sung giá thủ công unresolved' }));
  fireEvent.change(screen.getByLabelText('Giá nhập tay unresolved'), { target: { value: '20.99' } });
  rerender(<Ali1688PurchasePanel {...props} product={product} />);
  expect(screen.getByLabelText('Phân loại thủ công unresolved')).toHaveValue('Khách nhập mẫu');
  expect(screen.getByLabelText('Giá nhập tay unresolved')).toHaveValue(20.99);
});

it('keeps quantities for hidden rows when filtering and does not add anything automatically', () => {
  const cart = { items: [], totals: { totalQuantity: 0 }, addManyItems: vi.fn() };
  render(<Ali1688PurchasePanel product={product} routes={{ cart: '/cart' }} cart={cart} onFieldChange={vi.fn()} />);
  fireEvent.change(screen.getByLabelText('Số lượng real-red-s'), { target: { value: '2' } });
  fireEvent.change(screen.getByLabelText('Số lượng real-black-l'), { target: { value: '3' } });
  const color = screen.getByRole('group', { name: '颜色' });
  fireEvent.click(within(color).getByRole('button', { name: '红' }));
  expect(screen.queryByLabelText('Số lượng real-black-l')).not.toBeInTheDocument();
  expect(screen.getByText('154,95 CNY')).toBeInTheDocument();
  fireEvent.click(within(color).getByRole('button', { name: 'Tất cả' }));
  expect(screen.getByLabelText('Số lượng real-red-s')).toHaveValue(2);
  expect(screen.getByLabelText('Số lượng real-black-l')).toHaveValue(3);
  expect(cart.addManyItems).not.toHaveBeenCalled();
});

it('does not mark the 50-unit tier for 16 units and updates a verified tier at its real threshold', () => {
  const priced = { ...product, skus: product.skus.map((row) => ({ ...row, stock: 100 })),
    quantity_price_tiers: [{ minimum_quantity: 1, price_cny: 30.99 }, { minimum_quantity: 50, price_cny: 29.99 }, { minimum_quantity: 100, price_cny: 28.99 }],
    quantity_price_policy: { verification_status: 'verified', quantity_basis: 'offer', mixed_sku_allowed: true, applies_to_all_skus: true, source: 'Synthetic verified policy' } };
  render(<Ali1688PurchasePanel product={priced} routes={{ cart: '/cart' }} cart={{ items: [], totals: {} }} onFieldChange={vi.fn()} />);
  fireEvent.change(screen.getByLabelText('Số lượng real-red-s'), { target: { value: '16' } });
  expect(screen.getAllByText('495,84 CNY').length).toBeGreaterThan(0);
  expect(screen.getByLabelText('1–49 sản phẩm, đang áp dụng')).toBeInTheDocument();
  expect(screen.queryByLabelText('50–99 sản phẩm, đang áp dụng')).not.toBeInTheDocument();
  fireEvent.change(screen.getByLabelText('Số lượng real-red-s'), { target: { value: '50' } });
  expect(screen.getByLabelText('50–99 sản phẩm, đang áp dụng')).toBeInTheDocument();
  expect(screen.getAllByText('1.499,5 CNY').length).toBeGreaterThan(0);
});

it('saves selected SKU payloads to existing drafts without changing the cart or clearing quantities', async () => {
  const cart = { items: [], totals: {}, addManyItems: vi.fn(), saveDraft: vi.fn() };
  render(<Ali1688PurchasePanel product={product} routes={{ cart: '/cart' }} cart={cart} onFieldChange={vi.fn()} />);
  fireEvent.change(screen.getByLabelText('Số lượng real-black-l'), { target: { value: '2' } });
  fireEvent.click(screen.getByRole('button', { name: 'Lưu vào bản nháp' }));
  await screen.findByText('Đã lưu bản nháp gồm 1 dòng phân loại.');
  expect(cart.saveDraft).toHaveBeenCalledTimes(1);
  expect(cart.saveDraft.mock.calls[0][0][0]).toMatchObject({ sku_id: 'real-black-l', quantity: 2, reference_price_cny: 30.99, price_status: 'verified' });
  expect(cart.addManyItems).not.toHaveBeenCalled();
  expect(screen.getByLabelText('Số lượng real-black-l')).toHaveValue(2);
});

it('uses gallery focus, accessible image zoom and description/specification tabs without mixing images', () => {
  render(<Ali1688PurchasePanel product={{ ...product, detail_images: ['https://img.test/detail-1.jpg', 'https://img.test/detail-2.jpg'], product_attributes: [{ name: '材质', value: '牛皮' }] }} routes={{ cart: '/cart' }} cart={{ items: [], totals: {} }} onFieldChange={vi.fn()} />);
  const hero = screen.getByRole('button', { name: 'Xem ảnh sản phẩm lớn' }); hero.focus(); fireEvent.click(hero);
  expect(screen.getByRole('dialog', { name: 'Xem ảnh sản phẩm' })).toBeInTheDocument();
  fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
  expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  expect(hero).toHaveFocus();
  fireEvent.click(screen.getByRole('tab', { name: 'Hình ảnh mô tả (2)' }));
  fireEvent.click(screen.getByRole('button', { name: 'Phóng lớn ảnh mô tả 1' }));
  fireEvent.keyDown(screen.getByRole('dialog'), { key: 'ArrowRight' });
  expect(within(screen.getByRole('dialog')).getByRole('img')).toHaveAttribute('src', 'https://img.test/detail-2.jpg');
  fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
  fireEvent.click(screen.getByRole('tab', { name: 'Thông số' }));
  expect(screen.getByText('牛皮')).toBeInTheDocument();
  expect(within(screen.getByLabelText('Gallery sản phẩm')).getAllByRole('button')).toHaveLength(1);
});

it('converts only with an actual positive approved rate returned by the existing catalogue API', async () => {
  getPublicPricing.mockResolvedValueOnce({ exchange_rate: { rate: '3410.0000', effective_from: '2026-12-03' } });
  render(<Ali1688PurchasePanel product={product} routes={{ cart: '/cart' }} cart={{ items: [], totals: {} }} onFieldChange={vi.fn()} />);
  fireEvent.change(screen.getByLabelText('Số lượng real-red-s'), { target: { value: '2' } });
  expect(await screen.findByText('≈ 211.352 VND')).toBeInTheDocument();
  expect(screen.getAllByText('61,98 CNY').length).toBeGreaterThan(0);
});

it('does not show demo-catalogue rates as a real currency conversion', async () => {
  getPublicPricing.mockResolvedValueOnce({ demo: true, exchange_rate: { rate: 3600 } });
  render(<Ali1688PurchasePanel product={product} routes={{ cart: '/cart' }} cart={{ items: [], totals: {} }} onFieldChange={vi.fn()} />);
  fireEvent.change(screen.getByLabelText('Số lượng real-red-s'), { target: { value: '2' } });
  await waitFor(() => expect(getPublicPricing).toHaveBeenCalled());
  expect(screen.queryByText(/VND\/CNY/)).not.toBeInTheDocument();
});

it('keeps provisional price explanations out of rows while preserving their status in cart payloads', async () => {
  const cart = { items: [], totals: {}, addManyItems: vi.fn() };
  render(<Ali1688PurchasePanel product={{ ...product, quantity_price_tiers: [{ minimum_quantity: 1, price_cny: 30.99 }, { minimum_quantity: 50, price_cny: 29.99 }] }} routes={{ cart: '/cart' }} cart={cart} onFieldChange={vi.fn()} />);
  fireEvent.change(screen.getByLabelText('Số lượng real-red-s'), { target: { value: '2' } });
  const row = screen.getByLabelText('Số lượng real-red-s').closest('tr');
  expect(row.textContent).not.toContain('Tạm tính riêng từng dòng');
  expect(within(row).getByText('Giá tham khảo')).toBeInTheDocument();
  expect(screen.queryByLabelText(/đang áp dụng/)).not.toBeInTheDocument();
  const summary = screen.getByText('Chi tiết điều kiện giá');
  const details = summary.closest('details');
  expect(details).not.toHaveAttribute('open');
  expect(within(details).getByText(/Tạm tính riêng từng dòng/)).not.toBeVisible();
  fireEvent.click(summary);
  expect(details).toHaveAttribute('open');
  fireEvent.click(screen.getByRole('button', { name: 'Thêm vào giỏ hàng' }));
  await waitFor(() => expect(cart.addManyItems).toHaveBeenCalled());
  expect(cart.addManyItems.mock.calls[0][0][0]).toMatchObject({ price_status: 'estimated', price_context: { verification_status: 'estimated', quantity_basis: 'sku_estimate' } });
});
