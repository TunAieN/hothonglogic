import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, expect, it, vi } from 'vitest';
import OrderQuickView from './OrderQuickView.jsx';
import { getCustomerOrder, getCustomerOrderHistory, getCustomerOrderShipments } from '../../api/customerPortal.js';
vi.mock('../../api/customerPortal.js', () => ({ getCustomerOrder: vi.fn(), getCustomerOrderHistory: vi.fn(), getCustomerOrderShipments: vi.fn() }));
const routes = { orderDetail: '/tai-khoan/don-mua-ho/chi-tiet', tracking: '/tai-khoan/tra-cuu' };
const line = (id, platform = 'tmall', product = id, shop = null) => ({ id, product_link: platform === '1688' ? `https://detail.1688.com/offer/${product}.html?eSkuId=${id}` : `https://detail.${platform}.com/item.htm?id=${product}`, product_name: `商品 ${product} 长名称 — sản phẩm`, source_sku_id: `sku-${id}`, variant_label: `Màu ${id} / L`, quantity: 2, price_cny: '30.99', reference_subtotal_cny: '61.98', subtotal_vnd: 200000, reference_price_known: true, shop_id: shop, shop_name: shop ? 'Tên shop giống nhau' : null });
const makeOrder = (items, extra = {}) => ({ id: 91, order_code: 'REQ-MODAL-QA-91', status: 'purchasing', creation_source: 'customer_portal', created_at: '2026-12-01T10:00:00Z', updated_at: '2026-12-03T10:00:00Z', items, quantity: items.reduce((n, row) => n + row.quantity, 0), item_count: items.length, product_total_cny: '123.96', product_total_vnd: 400000, exchange_rate: '3500', history: [], ...extra });
beforeEach(() => { vi.resetAllMocks(); getCustomerOrderShipments.mockResolvedValue({ results: [] }); getCustomerOrderHistory.mockImplementation(id => Promise.resolve({order_id:id,journey:{order_id:id,events:[{id:'created',type:'created',title:'Đã gửi yêu cầu mua hộ',category:'order',occurred_at:'2026-12-01T10:00:00Z',verified:true,important:true}],packages:[]}})); });
async function open(order, props = {}) {
  getCustomerOrder.mockResolvedValue({ order });
  const rendered = render(<OrderQuickView id={order.id} routes={routes} onClose={vi.fn()} {...props} />);
  await screen.findByRole('button', { name: 'Sao chép mã đơn' });
  return rendered;
}
for (const count of [1, 3, 10, 20]) it(`renders ${count} retail products as compact rows without wholesale tables`, async () => {
  const items = Array.from({ length: count }, (_, i) => line(i + 1, count === 1 ? 'taobao' : 'tmall'));
  await open(makeOrder(items));
  const panel = screen.getByRole('tabpanel');
  expect(within(panel).getAllByRole('article')).toHaveLength(count);
  expect(within(panel).queryByRole('table')).not.toBeInTheDocument();
  expect(within(panel).getAllByRole('img', { name: 'Chưa có ảnh sản phẩm' })).toHaveLength(count);
  expect(within(panel).getAllByRole('link', { name: /Xem nguồn/ })).toHaveLength(count);
  expect(within(screen.getByRole('complementary')).getByText(/Tổng VND: 400\.000/)).toBeInTheDocument();
  expect(getCustomerOrderShipments).not.toHaveBeenCalled();
  expect(screen.getByRole('dialog')).not.toHaveAttribute('data-size');
});
it('groups by real shop IDs, preserves all SKU rows and amounts when toggling the view', async () => {
  const user = userEvent.setup();
  await open(makeOrder([line(1, 'taobao', 101, '10'), line(2, 'taobao', 101, '10'), line(3, 'taobao', 102, '20')]));
  const panel = screen.getByRole('tabpanel');
  expect(within(panel).getAllByRole('banner')).toHaveLength(2);
  expect(within(panel).getAllByRole('article')).toHaveLength(3);
  const summary = screen.getByRole('complementary').textContent;
  await user.click(screen.getByRole('button', { name: 'Danh sách', exact: true }));
  expect(within(panel).queryByRole('banner')).not.toBeInTheDocument();
  expect(within(panel).getAllByRole('article')).toHaveLength(3);
  expect(screen.getByRole('complementary').textContent).toBe(summary);
  await user.click(screen.getByRole('button', { name: 'Nhóm theo shop' }));
  expect(within(panel).getAllByRole('banner')).toHaveLength(2);
  expect(getCustomerOrder).toHaveBeenCalledTimes(1);
});
it('uses one expandable 1688 product for fifteen SKU lines and sums saved subtotals exactly', async () => {
  const user = userEvent.setup();
  const items = Array.from({ length: 15 }, (_, i) => line(i + 1, '1688', 1047564809125));
  await open(makeOrder(items, { quantity: 30, product_total_cny: '929.70' }));
  const panel = screen.getByRole('tabpanel');
  expect(within(panel).getAllByRole('table')).toHaveLength(1);
  expect(within(panel).getAllByRole('row')).toHaveLength(6);
  expect(screen.getByRole('dialog')).not.toHaveAttribute('data-size');
  expect(within(panel).getByText('929,7 CNY')).toBeInTheDocument();
  await user.click(within(panel).getByRole('button', { name: 'Xem đủ 15 dòng SKU' }));
  expect(within(panel).getAllByRole('row')).toHaveLength(16);
  const facts = within(screen.getByRole('complementary')).getByText('Số sản phẩm').closest('div'); expect(facts).toHaveTextContent('1');
  expect(within(screen.getByRole('complementary')).getByText('Dòng phân loại / SKU').closest('div')).toHaveTextContent('15');
  await user.click(within(panel).getByRole('button', { name: 'Thu gọn phân loại' }));
  expect(within(panel).getAllByRole('row')).toHaveLength(6);
});
it('renders multiple 1688 offers and retail in one order with independent layouts and no duplicated totals', async () => {
  await open(makeOrder([line(1, '1688', 111), line(2, '1688', 111), line(3, '1688', 222), line(4, 'tmall', 333)]));
  const panel = screen.getByRole('tabpanel');
  expect(within(panel).getAllByRole('table')).toHaveLength(2);
  expect(within(panel).getAllByRole('article')).toHaveLength(1);
  const side = screen.getByRole('complementary');
  expect(within(side).getByText('Số sản phẩm').closest('div')).toHaveTextContent('3');
  expect(within(side).getByText('Dòng phân loại / SKU').closest('div')).toHaveTextContent('4');
  expect(within(side).getByText('Tổng số lượng').closest('div')).toHaveTextContent('8');
  expect(within(side).getByText('123,96 CNY')).toBeInTheDocument();
  expect(screen.getAllByText(/Đa sàn/).length).toBeGreaterThan(0);
});
it('keeps unknown prices explicit and does not apply a current source tier or rate to old totals', async () => {
  const items = [line(1, '1688', 111), { ...line(2, '1688', 111), price_cny: null, reference_price_known: false, reference_subtotal_cny: null }];
  await open(makeOrder(items, { product_total_vnd: null, exchange_rate: null }));
  const panel = screen.getByRole('tabpanel');
  expect(within(panel).getByText('Cần xác nhận')).toBeInTheDocument();
  expect(within(panel).getByText('Chưa đủ dữ liệu giá')).toBeInTheDocument();
  expect(screen.getByText('Tổng VND: Chưa chốt')).toBeInTheDocument();
});
it('copies the stored code and shows only real payment costs/history without a financial mutation', async () => {
  const user = userEvent.setup(); const clipboard = vi.spyOn(navigator.clipboard, 'writeText').mockResolvedValue();
  await open(makeOrder([line(1)], { payment: { status: 'paid', requested_amount_vnd: 100000, paid_amount_vnd: 100000 }, purchases: [{ id: 1, status: 'confirmed', external_order_code: 'PURCHASE-QA', goods_cny: '61.98', net_shipping_cny: '0.00', purchase_total_cny: '61.98', purchase_total_vnd: 200000 }], history: [{ type: 'created', occurred_at: '2026-12-01T10:00:00Z' }] }));
  await user.click(screen.getByRole('button', { name: 'Sao chép mã đơn' }));
  expect(clipboard).toHaveBeenCalledWith('REQ-MODAL-QA-91');
  await user.click(screen.getByRole('tab', { name: 'Thanh toán & chi phí' }));
  const panel = screen.getByRole('tabpanel'); expect(within(panel).getAllByText('Đã thanh toán cọc')).toHaveLength(2);
  expect(within(panel).getByText('0 CNY')).toBeInTheDocument();
  expect(within(panel).getByText('3.500')).toBeInTheDocument();
  await user.click(screen.getByRole('tab', { name: 'Lịch sử xử lý' }));
  expect(await within(screen.getByRole('tabpanel')).findByText('Đã gửi yêu cầu mua hộ', { selector: 'h5' })).toBeInTheDocument();
  expect(getCustomerOrder).toHaveBeenCalledTimes(1);
});
it('drops late data even when an unkeyed modal receives a different order id', async () => {
  let resolveOld;
  getCustomerOrder.mockImplementationOnce(() => new Promise((resolve) => { resolveOld = resolve; })).mockResolvedValueOnce({ order: makeOrder([line(2)], { id: 92, order_code: 'REQ-92' }) });
  const { rerender } = render(<OrderQuickView id={91} routes={routes} onClose={vi.fn()} />);
  rerender(<OrderQuickView id={92} routes={routes} onClose={vi.fn()} />);
  await screen.findByText('REQ-92'); resolveOld({ order: makeOrder([line(1)]) });
  await waitFor(() => expect(screen.queryByText('REQ-MODAL-QA-91')).not.toBeInTheDocument());
});
it('starts with a compact overview and uses full width content in all three non-product tabs', async () => {
  const user = userEvent.setup(); await open(makeOrder([line(1)]));
  const progress = screen.getByText('Tiến trình & thông tin shop').closest('details');
  expect(progress).not.toHaveAttribute('open');
  for (const name of ['Vận chuyển', 'Thanh toán & chi phí', 'Lịch sử xử lý']) {
    await user.click(screen.getByRole('tab', { name }));
    expect(screen.queryByRole('complementary')).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: /Xem trang chi tiết đầy đủ/ })).toBeVisible();
  }
  await user.click(screen.getByRole('tab', { name: 'Sản phẩm & phân loại' }));
  expect(screen.getByRole('complementary')).toBeInTheDocument();
  expect(screen.getByRole('dialog')).not.toHaveAttribute('data-size');
});
it('shows real shipment references and delivery selection without inventing warehouse arrivals', async () => {
  const user = userEvent.setup();
  getCustomerOrderHistory.mockResolvedValue({order_id:91,journey:{order_id:91,events:[{id:'tracking:1',type:'tracking_snapshot',title:'Vận đơn có cập nhật tiếp nhận; chưa xác định điểm nhận',category:'purchase',occurred_at:'2026-12-01T10:00:00Z',important:false,snapshot:true,tracking_number:'TRACK-QA',reference:'Vận đơn #1'}],packages:[]}});
  getCustomerOrderShipments.mockResolvedValue({ results: [{ key: 'TRACK-QA', tracking: { number: 'TRACK-QA', carrier: 'ZTO' }, packages: [{ id: 1, display_code: 'PKG-QA', status: { label: 'Đã nhận TQ' }, warehouse: { name: 'Kho CN đã lưu' } }] }] });
  await open(makeOrder([line(1)], { checkout: { delivery_method: 'delivery', address: { full_address: 'Địa chỉ QA đã lưu' } }, history: [{ type: 'tracking', tracking_number: 'TRACK-QA', object_label: 'Kiện PKG-QA', occurred_at: '2026-12-01T10:00:00Z' }] }));
  await user.click(screen.getByRole('tab', { name: 'Vận chuyển' }));
  expect(await screen.findByText('TRACK-QA')).toBeInTheDocument();
  expect(screen.getByText('Giao tận nơi')).toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'Xem hành trình' })).toHaveAttribute('href', '/tai-khoan/tra-cuu?code=TRACK-QA');
  expect(screen.getByText(/Kho CN đã lưu/)).toBeInTheDocument();
  await user.click(screen.getByRole('tab', { name: 'Lịch sử xử lý' }));
  await screen.findByText('Hành trình đơn hàng');
  await user.click(screen.getByRole('button', {name:'Toàn bộ lịch sử'}));
  expect(await screen.findByText('Vận đơn có cập nhật tiếp nhận; chưa xác định điểm nhận')).toBeInTheDocument();
  expect(screen.getByText('Vận đơn #1', {selector:'p'})).toBeInTheDocument();
});
