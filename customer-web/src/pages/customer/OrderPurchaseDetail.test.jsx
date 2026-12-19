import { beforeEach, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { OrderPurchaseDetail } from './OrderPurchaseDetail.jsx';
import { getCustomerOrderShipments } from '../../api/customerPortal.js';

vi.mock('../../api/customerPortal.js', async () => ({ ...await vi.importActual('../../api/customerPortal.js'), getCustomerOrderShipments: vi.fn() }));
const routes = { orders: '/tai-khoan/don-mua-ho', support: '/tai-khoan/ho-tro', tracking: '/tai-khoan/tra-cuu' };
const order = {
  id: 3317, order_code: 'REQ-QA-READONLY', status: 'pending', creation_source: 'customer_portal', created_at: '2026-12-12T09:34:00Z',
  item_count: 1, quantity: 1, product_total_cny: 1.71, product_total_vnd: null,
  items: [{ id: 1, product_name: '洁厕清香型球家用蓝泡泡宝洁厕灵剂清洁剂马桶厕所除臭神器去异味', source_sku_id: '6321264759718', quantity: 1, price_cny: 1.71, reference_subtotal_cny: 1.71 }],
  purchase_fee: { status: 'estimated', base_amount_vnd: 6850, percentage: 3, final_amount_vnd: 206, rate_card_name: 'Biểu phí tiêu chuẩn', version: 1 },
  customer_contact: { name: 'Khách QA', phone: '0900000000', email: 'qa@example.test' },
  checkout: { delivery_method: 'delivery', collection_method: 'cod', eligibility: 'verify_at_voucher', editable: true, address: { receiver_name: 'Khách QA', full_address: 'Địa chỉ dài '.repeat(20) } },
};
beforeEach(() => { vi.clearAllMocks(); vi.mocked(getCustomerOrderShipments).mockResolvedValue({ results: [] }); });

it('shows the saved recipient for each delivery attempt', async () => {
  const user = userEvent.setup();
  vi.mocked(getCustomerOrderShipments).mockResolvedValue({ results: [], dispatch_history: [
    { package_id: 1, export_code: 'PXH-A', task_code: 'NVX-A', status: 'cancelled', carrier_order_code: 'GHN-A',
      delivery_address: { receiver_name: 'Người nhận A', full_address: 'Địa chỉ A' } },
    { package_id: 1, export_code: 'PXH-B', task_code: 'NVX-B', status: 'handed_over', carrier_order_code: 'GHN-B',
      delivery_address: { receiver_name: 'Người nhận B', full_address: 'Địa chỉ B' } },
  ] });
  render(<OrderPurchaseDetail order={order} routes={routes} />);
  await user.click(await screen.findByRole('button', { name: 'Chi tiết giao hàng' }));
  expect(screen.getByText('Người nhận A · Địa chỉ A')).toBeInTheDocument();
  expect(screen.getByText('Người nhận B · Địa chỉ B')).toBeInTheDocument();
  expect(screen.getByText(/NVX-B · Đã bàn giao/)).toBeInTheDocument();
});

it('keeps shipping and notes in the product column and places progress after both columns', async () => {
  render(<OrderPurchaseDetail order={order} routes={routes} />);
  await screen.findByText('Chưa có mã vận đơn nội địa.');
  const products = screen.getByRole('region', { name: 'Sản phẩm (1)' });
  const shipping = screen.getByRole('region', { name: 'Vận chuyển & giao nhận' });
  expect(shipping.parentElement).toBe(products.parentElement);
  expect(screen.getByRole('region', { name: 'Yêu cầu & ghi chú' }).parentElement).toBe(products.parentElement);
  expect(screen.getByRole('region', { name: 'Thông tin liên hệ' }).closest('aside')).toBeTruthy();
  const progress = screen.getByRole('region', { name: 'Tiến trình xử lý' });
  expect(within(progress).getAllByRole('listitem')).toHaveLength(7);
  expect(within(progress).getByRole('button', { name: 'Xem toàn bộ lịch sử' })).toBeInTheDocument();
  expect(within(progress).queryByText(/Yêu cầu hỗ trợ|Yêu cầu hủy đơn|không còn cho phép tự hủy/)).not.toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'Liên hệ hỗ trợ' }).closest('aside')).toBeTruthy();
  expect(progress.closest('aside')).toBeNull();
  expect(getCustomerOrderShipments).toHaveBeenCalledExactlyOnceWith(3317);
  expect(screen.queryByRole('button', { name: 'Tạo yêu cầu tương tự' })).not.toBeInTheDocument();
});

it('preserves fee amounts, unknown costs, deposit values and the original callbacks', async () => {
  const user = userEvent.setup(), copy = vi.fn(), edit = vi.fn();
  render(<OrderPurchaseDetail order={{ ...order, payment: { status: 'partial_paid', requested_amount_vnd: 50000, paid_amount_vnd: 20000 } }} routes={routes} copyOrderCode={copy} onEditCheckout={edit} />);
  const overview = within(screen.getByRole('region', { name: 'Tổng quan đơn hàng' }));
  const fee = within(overview.getByRole('region', { name: 'Phí dịch vụ mua hộ' }));
  expect(fee.getByText('6.850 đ')).toBeInTheDocument();
  expect(fee.getByText('206 đ')).toBeInTheDocument();
  expect(fee.getByText('3%')).toBeInTheDocument();
  expect(overview.getAllByText('Chưa xác định').length).toBeGreaterThan(0);
  expect(overview.queryByText('0 ₫')).not.toBeInTheDocument();
  expect(overview.getByText(/50\.000/)).toBeInTheDocument();
  expect(overview.getByText(/20\.000/)).toBeInTheDocument();
  await user.click(screen.getByRole('button', { name: 'Sao chép mã đơn' }));
  expect(copy).toHaveBeenCalledOnce();
  await user.click(screen.getByRole('button', { name: 'Đổi lựa chọn' }));
  expect(edit).toHaveBeenCalledOnce();
  expect(screen.getByRole('link', { name: 'Liên hệ hỗ trợ' })).toHaveAttribute('href', '/tai-khoan/ho-tro?order=3317&create=1');
});
