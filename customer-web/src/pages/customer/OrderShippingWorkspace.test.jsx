import { beforeEach, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { getCustomerOrderShipments } from '../../api/customerPortal.js';
import { OrderShippingWorkspace } from './OrderShippingWorkspace.jsx';
import { orderMilestones, serviceEta, sortedOrderHistory } from './orderShippingPresentation.js';

vi.mock('../../api/customerPortal.js', () => ({ getCustomerOrderShipments: vi.fn() }));
const routes = { tracking: '/tai-khoan/tra-cuu' };
const checkout = { delivery_method: 'delivery', collection_method: 'cod', eligibility: 'verify_at_voucher', editable: false,
  address: { receiver_name: 'Lê Văn Anh', receiver_phone: '0901234567', full_address: '38 Bạch Liêu, phường Bến Thủy, thành phố Vinh, Nghệ An' }, version: 1 };
const order = { id: 3307, status: 'receiving', created_at: '2026-12-01T10:00:00Z', quantity: 3, checkout,
  cross_border_shipping: { status: 'confirmed', service: { name: 'Tiêu chuẩn', eta_min_days: 5, eta_max_days: 8 }, route_name: 'Quảng Châu → Hà Nội' },
  history: [{ type: 'cn_warehouse_received', occurred_at: '2026-12-01T12:00:00Z', tracking_number: 'MVB2', object_label: 'Kiện #2', status: 'matched' },
    { type: 'created', occurred_at: '2026-12-01T10:00:00Z', status: 'pending' },
    { type: 'cn_warehouse_received', occurred_at: '2026-12-01T11:00:00Z', tracking_number: 'MVB1', object_label: 'Kiện #1', status: 'matched' }] };
const group = (number, carrier = 'ZTO Express') => ({ key: number, tracking: { number, carrier }, packages: [{ id: number, display_code: number, received_cn_at: '2026-12-01T11:00:00Z', status: { key: 'cn_received', label: 'Đã đến kho Trung Quốc' } }] });
beforeEach(() => { vi.clearAllMocks(); getCustomerOrderShipments.mockResolvedValue({ results: [group('MVB1'), group('MVB2', 'YTO Express')] }); });

it('shows real tracking links, service ETA and COD registration without claiming payment', async () => {
  render(<OrderShippingWorkspace order={order} routes={routes} />);
  expect(await screen.findByText('MVB1')).toBeInTheDocument();
  expect(screen.getByText('MVB2')).toBeInTheDocument();
  expect(screen.getByText('ZTO Express · 1 kiện')).toBeInTheDocument();
  expect(screen.getByText('YTO Express · 1 kiện')).toBeInTheDocument();
  expect(screen.getByText('Quảng Châu → Hà Nội')).toBeInTheDocument();
  expect(screen.getByText(/5–8 ngày/)).toBeInTheDocument();
  expect(screen.getByText('COD — Đã đăng ký')).toBeInTheDocument();
  expect(screen.getByText('Chờ xác định số tiền khi lập phiếu')).toBeInTheDocument();
  expect(screen.queryByText('Đã thanh toán')).not.toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Đổi lựa chọn' })).not.toBeInTheDocument();
  expect(screen.getAllByRole('link', { name: 'Xem hành trình' }).map((link) => link.getAttribute('href'))).toEqual(['/tai-khoan/tra-cuu?code=MVB1', '/tai-khoan/tra-cuu?code=MVB2']);
});

it('limits ten trackings to three on the page and supports search, close and focus return in details', async () => {
  getCustomerOrderShipments.mockResolvedValue({ results: Array.from({ length: 10 }, (_, i) => group(`TRACK-${i + 1}`)) });
  const user = userEvent.setup();
  render(<OrderShippingWorkspace order={order} routes={routes} />);
  const all = await screen.findByRole('button', { name: 'Xem tất cả (10)' });
  expect(screen.getAllByRole('link', { name: 'Xem hành trình' })).toHaveLength(3);
  await user.click(all);
  const dialog = screen.getByRole('dialog', { name: 'Tất cả vận đơn & kiện hàng' });
  expect(within(dialog).getAllByRole('link', { name: 'Xem hành trình' })).toHaveLength(10);
  await user.type(within(dialog).getByRole('searchbox'), 'TRACK-10');
  expect(within(dialog).getAllByRole('link', { name: 'Xem hành trình' })).toHaveLength(1);
  expect(within(dialog).getByText('TRACK-10')).toBeInTheDocument();
  await user.keyboard('{Escape}');
  expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  expect(all).toHaveFocus();
});

it('keeps repeated history events, exact object references and chronological order in the modal', async () => {
  const user = userEvent.setup();
  render(<OrderShippingWorkspace order={order} routes={routes} />);
  await user.click(screen.getByRole('button', { name: 'Xem toàn bộ lịch sử' }));
  const dialog = screen.getByRole('dialog', { name: 'Toàn bộ lịch sử đơn hàng' });
  expect(within(dialog).getAllByText('Đã tới kho Trung Quốc')).toHaveLength(2);
  expect(within(dialog).getAllByRole('listitem').map((node) => node.textContent)).toEqual([
    expect.stringContaining('Đã gửi yêu cầu'), expect.stringContaining('Kiện #1 · MVB1'), expect.stringContaining('Kiện #2 · MVB2'),
  ]);
  expect(dialog.querySelectorAll('time')).toHaveLength(3);
  await user.click(within(dialog).getByRole('button', { name: 'Đóng hộp thoại' }));
  expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  expect(order.history[0].tracking_number).toBe('MVB2');
});

it('opens full delivery details and preserves the edit callback only when editable', async () => {
  const user = userEvent.setup(), edit = vi.fn();
  render(<OrderShippingWorkspace order={{ ...order, checkout: { ...checkout, editable: true } }} routes={routes} onEditCheckout={edit} />);
  await user.click(screen.getByRole('button', { name: 'Chi tiết giao nhận' }));
  const dialog = screen.getByRole('dialog', { name: 'Chi tiết giao nhận và thanh toán' });
  expect(dialog).toHaveTextContent(checkout.address.full_address);
  expect(dialog).toHaveTextContent('0901234567');
  await user.click(within(dialog).getByRole('button', { name: 'Đóng hộp thoại' }));
  await user.click(screen.getByRole('button', { name: 'Đổi lựa chọn' }));
  expect(edit).toHaveBeenCalledOnce();
});

it.each(['prepaid', 'pickup'])('does not claim a %s payment has succeeded based on the selection', (method) => {
  render(<OrderShippingWorkspace order={{ ...order, checkout: { ...checkout, collection_method: method, eligibility: 'confirmed', delivery_method: 'pickup_at_warehouse', warehouse: { name: 'Kho Hà Nội', address: 'Địa chỉ kho' } } }} routes={routes} />);
  expect(screen.getByText('Nhận tại kho Việt Nam')).toBeInTheDocument();
  expect(screen.getByText('Kho Hà Nội')).toBeInTheDocument();
  expect(screen.getByText('Đã xác nhận lựa chọn')).toBeInTheDocument();
  expect(screen.queryByText('Đã thanh toán')).not.toBeInTheDocument();
});

it('shows an empty tracking state and does not fabricate completed milestones', async () => {
  getCustomerOrderShipments.mockResolvedValue({ results: [] });
  const input = { id: 1, status: 'purchasing', created_at: order.created_at, quantity: 3, history: [] };
  render(<OrderShippingWorkspace order={input} routes={routes} />);
  expect(await screen.findByText('Chưa có mã vận đơn nội địa.')).toBeInTheDocument();
  expect(orderMilestones(input).map((step) => step.state)).toEqual(['done', 'current', 'pending', 'pending', 'pending', 'pending', 'pending']);
  const onePurchase = { ...input, purchases: [{ status: 'confirmed', items: [{ quantity: 1 }] }] };
  expect(orderMilestones(onePurchase, [{ tracking: { number: 'ONE' }, packages: [] }])[2].state).toBe('pending');
  expect(orderMilestones({ ...input, status: 'completed' }).slice(2, 6).every((step) => step.state === 'pending')).toBe(true);
});

it('keeps actual service proposal actions and shows neutral missing ETA', async () => {
  const accept = vi.fn(), user = userEvent.setup();
  render(<OrderShippingWorkspace order={{ ...order, cross_border_shipping: { ...order.cross_border_shipping, status: 'change_requested', proposal: { name: 'Nhanh', route_name: 'Tuyến mới' } } }} routes={routes} onAcceptService={accept} />);
  await user.click(screen.getByRole('button', { name: 'Đồng ý phương án thay thế' }));
  expect(accept).toHaveBeenCalledOnce();
  expect(serviceEta({})).toBeNull();
  expect(serviceEta({ eta_min_days: 5, eta_max_days: 3 })).toBeNull();
  expect(sortedOrderHistory(order.history)[0].type).toBe('created');
});
