import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, expect, it, vi } from 'vitest';
import MultiplatformOrdersPage, { OrderQuickView } from './MultiplatformOrdersPage.jsx';
import { getCustomerOrder, getCustomerOrders, getCustomerOrderShipments, getCustomerOrderHistory, getSelfCancellation, selfCancelOrder } from '../../api/customerPortal.js';
vi.mock('../../api/customerPortal.js', () => ({ getCustomerOrder: vi.fn(), getCustomerOrders: vi.fn(), getCustomerOrderShipments: vi.fn(), getCustomerOrderHistory: vi.fn(), getSelfCancellation: vi.fn(), selfCancelOrder: vi.fn() }));
const routes = { createOrder: '/tai-khoan/tao-don', orderDetail: '/tai-khoan/don-mua-ho/chi-tiet', tracking: '/tai-khoan/tra-cuu' };
const line = (id, url, variant) => ({ id, product_link: url, product_name: 'Túi đã đặt', product_image: 'https://img.test/product.jpg', source_sku_id: `sku-${id}`, variant_label: variant, quantity: 2, price_cny: '30.99', reference_subtotal_cny: '61.98', reference_price_known: true, shop_name: 'Nhà bán đã lưu' });
const order = { self_cancellation: { can_self_cancel: false, can_request: true }, id: 91, order_code: 'REQ-QA-91', status: 'purchasing', creation_source: 'customer_portal', created_at: '2026-12-01T10:00:00Z', updated_at: '2026-12-03T10:00:00Z', product_total_cny: '123.96', product_total_vnd: 0, exchange_rate: null, item_count: 2, quantity: 4, items: [line(1, 'https://detail.1688.com/offer/1047564809125.html?eSkuId=1', 'Đỏ / L'), line(2, 'https://detail.1688.com/offer/1047564809125.html?eSkuId=2', 'Đen / M')], history: [{ type: 'created', occurred_at: '2026-12-01T10:00:00Z', status: 'pending' }], payment: null };
const result = { orders: [order], pagination: { total: 21, last_page: 3 }, statistics: { total: 21, by_status: { pending: 8, purchasing: 2, shipped: 11 } }, platform_counts: { '1688': 12, taobao: 4, tmall: 6, mixed: 1 } };
beforeEach(() => { vi.resetAllMocks(); getCustomerOrders.mockResolvedValue(result); getCustomerOrderHistory.mockResolvedValue({ order_id: 91, journey: { version: 1, order_id: 91, order_status: order.status, packages: [], events: [{ id: "orders:91:created", type: "created", category: "order", title: "Đã gửi yêu cầu", important: true, verified: true, occurred_at: order.created_at, flags: [], package_ids: [] }] } }); getSelfCancellation.mockResolvedValue({ can_self_cancel: false, can_request: true }); getCustomerOrder.mockResolvedValue({ order }); getCustomerOrderShipments.mockResolvedValue({ results: [] }); });
it('combines platform, search, status, date and pagination at the server endpoint', async () => {
  const user = userEvent.setup(); render(<MultiplatformOrdersPage routes={routes} />);
  await screen.findByRole('button', { name: /Đa sàn/ });
  await user.type(screen.getByRole('textbox', { name: 'Tìm kiếm đơn hàng' }), 'REQ-QA');
  await user.selectOptions(screen.getByLabelText('Lọc trạng thái'), 'purchasing');
  fireEvent.change(screen.getByLabelText('Từ ngày'), { target: { value: '2026-12-01' } });
  fireEvent.change(screen.getByLabelText('Đến ngày'), { target: { value: '2026-12-03' } });
  await user.click(screen.getByRole('button', { name: 'Lọc', exact: true }));
  await user.click(screen.getByRole('button', { name: /1688 12/ }));
  await waitFor(() => expect(getCustomerOrders).toHaveBeenLastCalledWith({ platform: '1688', search: 'REQ-QA', status: 'purchasing', created_from: '2026-12-01', created_to: '2026-12-03', page: 1, per_page: 10 }));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Trang 2' })).toBeEnabled());
  await user.click(screen.getByRole('button', { name: 'Trang 2' }));
  await waitFor(() => expect(getCustomerOrders).toHaveBeenLastCalledWith(expect.objectContaining({ platform: '1688', search: 'REQ-QA', page: 2 })));
  await user.click(screen.getByRole('button', { name: 'Taobao 4' }));
  await waitFor(() => expect(getCustomerOrders).toHaveBeenLastCalledWith(expect.objectContaining({ platform: 'taobao', search: 'REQ-QA', page: 1 })));
});
it('opens a read-only 1688 quick view with saved SKU prices and the original full route', async () => {
  const user = userEvent.setup(); render(<MultiplatformOrdersPage routes={routes} />);
  const triggers = await screen.findAllByRole('button', { name: `Chi tiết ${order.order_code}` });
  await user.click(triggers[0]);
  const dialog = screen.getByRole('dialog');
  await within(dialog).findByText('Đỏ / L');
  expect(getCustomerOrder).toHaveBeenCalledWith(91);
  expect(within(dialog).getByText(/Không có dữ liệu bậc giá đã lưu/)).toBeInTheDocument();
  expect(within(dialog).getByText('SKU: sku-2')).toBeInTheDocument();
  expect(within(dialog).getAllByText('61,98 CNY')).toHaveLength(2);
  expect(within(dialog).getByText('Tổng VND: Chưa chốt')).toBeInTheDocument();
  expect(within(dialog).getByRole('link', { name: /Xem trang chi tiết đầy đủ/ })).toHaveAttribute('href', `${routes.orderDetail}?id=91`);
  await user.keyboard('{Escape}'); expect(screen.queryByRole('dialog')).not.toBeInTheDocument(); expect(triggers[0]).toHaveFocus();
});
it('groups a mixed 1688/Tmall order without assigning the first source to every item', async () => {
  getCustomerOrder.mockResolvedValue({ order: { ...order, items: [order.items[0], line(3, 'https://detail.tmall.com/item.htm?id=33', 'Trắng / 39')] } });
  render(<OrderQuickView id={91} routes={routes} onClose={vi.fn()} />);
  const dialog = screen.getByRole('dialog'); await within(dialog).findByText('Trắng / 39');
  expect(within(dialog).getAllByText('Đa sàn').length).toBeGreaterThan(0);
  expect(within(dialog).getByText('Tmall')).toBeInTheDocument();
  expect(within(dialog).getAllByText('Chi tiết giá sỉ')).toHaveLength(1);
  expect(within(dialog).getAllByRole('table')).toHaveLength(1);
});
it('keeps Tmall compact, uses only recorded history and fetches shipments only on the shipping tab', async () => {
  getCustomerOrder.mockResolvedValue({ order: { ...order, items: [line(3, 'https://detail.tmall.com/item.htm?id=33', 'Trắng / 39')] } });
  const user = userEvent.setup(); render(<OrderQuickView id={91} routes={routes} onClose={vi.fn()} />);
  await screen.findByText('Trắng / 39'); expect(screen.queryByText('Bậc giá sỉ tại thời điểm đặt')).not.toBeInTheDocument();
  expect(getCustomerOrderShipments).not.toHaveBeenCalled();
  await user.click(screen.getByRole('tab', { name: 'Vận chuyển' }));
  await screen.findByText('Chưa có dữ liệu vận đơn và kiện hàng.'); expect(getCustomerOrderShipments).toHaveBeenCalledWith(91);
  await user.click(screen.getByRole('tab', { name: 'Thanh toán & chi phí' }));
  expect(screen.getByText('Chưa có yêu cầu thanh toán.')).toBeInTheDocument();
  expect(screen.queryByText('Đã thanh toán cọc')).not.toBeInTheDocument();
  await user.click(screen.getByRole('tab', { name: 'Lịch sử xử lý' }));
  expect(within(screen.getByRole('tabpanel')).getAllByText('Đã gửi yêu cầu').length).toBeGreaterThan(0);
});
it('contains keyboard focus and restores body scrolling on close', async () => {
  const onClose = vi.fn(); const user = userEvent.setup(); const { unmount } = render(<OrderQuickView id={91} routes={routes} onClose={onClose} />);
  await screen.findByText('Đỏ / L');
  const first = screen.getByRole('button', { name: 'Sao chép mã đơn' }); first.focus();
  await user.keyboard('{Shift>}{Tab}{/Shift}'); expect(screen.getByRole('button', { name: 'Đóng', exact: true })).toHaveFocus();
  await user.keyboard('{Tab}'); expect(first).toHaveFocus();
  expect(document.body.style.overflow).toBe('hidden'); unmount(); expect(document.body.style.overflow).toBe('');
});
it('does not expose stale order data after an ownership rejection or a late response', async () => {
  let resolveOld; getCustomerOrder.mockImplementationOnce(() => new Promise((resolve) => { resolveOld = resolve; })).mockRejectedValueOnce(new Error('Không tìm thấy đơn hàng.'));
  const { rerender } = render(<OrderQuickView key="91" id={91} routes={routes} onClose={vi.fn()} />);
  rerender(<OrderQuickView key="92" id={92} routes={routes} onClose={vi.fn()} />);
  await screen.findByRole('alert'); resolveOld({ order });
  await waitFor(() => expect(screen.queryByText('Đỏ / L')).not.toBeInTheDocument());
  expect(screen.queryByText('REQ-QA-91')).not.toBeInTheDocument();
});

it('shows the full product name and SKU on hover, keyboard focus and touch activation without changing the order', async () => {
  const user = userEvent.setup(); render(<MultiplatformOrdersPage routes={routes} />);
  const triggers = await screen.findAllByRole('button', { name: 'Xem đầy đủ tên sản phẩm: Túi đã đặt' });
  await user.hover(triggers[0]);
  expect(screen.getByRole('tooltip')).toHaveTextContent('Túi đã đặt');
  expect(screen.getByRole('tooltip')).toHaveTextContent('2 dòng sản phẩm/SKU');
  await user.keyboard('{Escape}');
  expect(screen.queryByRole('tooltip')).not.toBeInTheDocument();
  triggers[0].focus();
  expect(await screen.findByRole('tooltip')).toBeInTheDocument();
  await user.keyboard('{Escape}');
  fireEvent.click(triggers[0]);
  expect(screen.getByRole('tooltip')).toBeInTheDocument();
  fireEvent.pointerDown(document.body);
  expect(screen.queryByRole('tooltip')).not.toBeInTheDocument();
  expect(getCustomerOrder).not.toHaveBeenCalled();
});

it('retains applied filters and pagination when opening and closing a specific order', async () => {
  const user = userEvent.setup(); render(<MultiplatformOrdersPage routes={routes} />);
  await screen.findByRole('button', { name: /1688 12/ });
  await user.click(screen.getByRole('button', { name: /1688 12/ }));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Trang 2' })).toBeEnabled());
  await user.click(screen.getByRole('button', { name: 'Trang 2' }));
  await waitFor(() => expect(getCustomerOrders).toHaveBeenLastCalledWith(expect.objectContaining({ platform: '1688', page: 2 })));
  const calls = getCustomerOrders.mock.calls.length;
  await user.click(screen.getAllByRole('button', { name: `Chi tiết ${order.order_code}` })[0]);
  expect(await screen.findByRole('button', { name: 'Sao chép mã đơn' })).toBeInTheDocument();
  await user.keyboard('{Escape}');
  expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  expect(screen.getByRole('button', { name: /1688 12/ })).toHaveAttribute('aria-pressed', 'true');
  expect(screen.getByRole('button', { name: 'Trang 2' })).toHaveAttribute('aria-current', 'page');
  expect(getCustomerOrders).toHaveBeenCalledTimes(calls);
});

it('uses backend eligibility and updates the row before a failed list refresh', async () => {
  getCustomerOrders.mockResolvedValue({ ...result, orders: [{ ...order, self_cancellation: { can_self_cancel: true, can_request: true } }] });
  getSelfCancellation.mockResolvedValue({ can_self_cancel: true, can_request: true, order, confirmed_vnd: 0 });
  selfCancelOrder.mockResolvedValue({ cancelled: true, order: { id: order.id, status: 'cancelled' } });
  const user = userEvent.setup(); render(<MultiplatformOrdersPage routes={routes} />);
  const buttons = await screen.findAllByRole('button', { name: `Hủy đơn ${order.order_code}` });
  await user.click(buttons[0]);
  expect(selfCancelOrder).not.toHaveBeenCalled();
  await user.click(screen.getByRole('radio', { name: 'Không còn nhu cầu mua hàng' }));
  // Refresh may fail; the confirmed local status must still be visible.
  getCustomerOrders.mockRejectedValue(new Error('Refresh unavailable'));
  await user.click(screen.getByRole('button', { name: 'Xác nhận hủy' }));
  expect(await screen.findByText(/Đã hủy đơn hàng thành công/)).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: `Hủy đơn ${order.order_code}` })).toBeNull();
  expect(screen.getAllByRole('button', { name: `Chi tiết ${order.order_code}` })).toHaveLength(2);
});
it('never presents a cancellation action for a terminal order', async () => {
  getCustomerOrders.mockResolvedValue({ ...result, orders: [{ ...order, status: 'cancelled', self_cancellation: { can_self_cancel: false, can_request: false } }] });
  render(<MultiplatformOrdersPage routes={routes} />);
  await screen.findAllByRole('button', { name: `Chi tiết ${order.order_code}` });
  expect(getSelfCancellation).not.toHaveBeenCalled();
  expect(screen.queryByRole('button', { name: /Hủy đơn|Yêu cầu hủy/ })).toBeNull();
});

it('uses batched list eligibility without one request per row and checks only the clicked order', async () => {
  let resolve; getSelfCancellation.mockReturnValue(new Promise(done => { resolve = done; }));
  render(<MultiplatformOrdersPage routes={routes} />);
  const buttons = await screen.findAllByRole('button', { name: `Yêu cầu hủy ${order.order_code}` });
  expect(getSelfCancellation).not.toHaveBeenCalled();
  fireEvent.click(buttons[0]); fireEvent.click(buttons[0]);
  expect(getSelfCancellation).toHaveBeenCalledTimes(1);
  expect(screen.getAllByRole('button', { name: `Yêu cầu hủy ${order.order_code}` })[0]).toBeDisabled();
  resolve({ can_self_cancel: true, can_request: true, order });
  await screen.findByRole('dialog');
});

it('does not interpret incomplete eligibility as a support decision', async () => {
  getCustomerOrders.mockResolvedValue({ ...result, orders: [{ ...order, self_cancellation: { can_request: true } }] });
  getSelfCancellation.mockResolvedValue({ can_request: true });
  render(<MultiplatformOrdersPage routes={routes} />);
  const buttons = await screen.findAllByRole('button', { name: `Kiểm tra điều kiện ${order.order_code}` });
  expect(screen.queryByRole('button', { name: `Yêu cầu hủy ${order.order_code}` })).toBeNull();
  fireEvent.click(buttons[0]); await screen.findByText('Chưa kiểm tra được điều kiện hủy. Vui lòng thử lại.');
  expect(screen.queryByRole('dialog')).toBeNull();
});
