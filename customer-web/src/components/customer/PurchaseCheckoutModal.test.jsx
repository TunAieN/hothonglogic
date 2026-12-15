import { beforeEach, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { PurchaseCheckoutModal } from './CustomerAddressBook.jsx';
import { getCustomerAddresses, getPurchaseCheckoutOptions } from '../../api/customerPortal.js';
import { quotePurchaseFee } from '../../api/publicPricing.js';

vi.mock('../../api/customerPortal.js', async () => ({
  ...await vi.importActual('../../api/customerPortal.js'),
  getPurchaseCheckoutOptions: vi.fn(), getCustomerAddresses: vi.fn(),
}));
vi.mock('../../api/publicPricing.js', async () => ({ ...await vi.importActual('../../api/publicPricing.js'), quotePurchaseFee: vi.fn() }));

const item = { local_item_id: 'one', title: '洁厕清香型球家用蓝泡泡宝洁厕灵剂清洁剂马桶厕所除臭神器去异味', platform: 'Taobao', quantity: 1, reference_price_cny: 1.71, sku_id: '6321264759718', selected_attributes: { 香味: '2块装促销价' } };
const address = { id: 3, label: 'Nhà riêng', receiver_name: 'Người nhận QA', receiver_phone: '0900000000', full_address: 'Địa chỉ rất dài '.repeat(15), is_default: true };
const options = {
  ready: true, cod_available: true, pickup_collection_available: true, cross_border_enabled: true,
  warehouses: [{ id: 2, name: 'Kho Việt Nam', address: 'Địa chỉ kho '.repeat(15) }],
  cross_border_options: [{ id: 4, route_id: 5, name: 'Vận chuyển nhanh', route_name: 'Quảng Châu → Hà Nội', destination: 'Kho Hà Nội', vn_warehouse_id: 2 }],
};
beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(getPurchaseCheckoutOptions).mockResolvedValue(options);
  vi.mocked(getCustomerAddresses).mockResolvedValue({ addresses: [address] });
  vi.mocked(quotePurchaseFee).mockResolvedValue({ product_total_vnd: 6850, exchange_rate: 4006, purchase_fee: { status: 'estimated', base_amount_vnd: 6850, percentage: 3, final_amount_vnd: 206, rate_card_name: 'Biểu phí tiêu chuẩn', version: 1 } });
});

it('shows the actual products, selected delivery/COD and backend costs without sending an order', async () => {
  const user = userEvent.setup(), confirm = vi.fn();
  render(<PurchaseCheckoutModal items={[item]} onClose={vi.fn()} onConfirm={confirm} />);
  const submit = screen.getByRole('button', { name: 'Xác nhận và gửi yêu cầu mua hộ' });
  expect(submit).toBeDisabled();
  await screen.findByText('Vận chuyển nhanh');
  await user.click(screen.getByRole('radio', { name: 'Giao tận nơi' }));
  await screen.findByRole('button', { name: 'Chọn địa chỉ Nhà riêng' });
  await user.click(screen.getByRole('radio', { name: /Thanh toán khi nhận hàng/ }));
  await user.click(screen.getByRole('radio', { name: /Vận chuyển nhanh/ }));
  const summary = within(screen.getByRole('region', { name: 'Tóm tắt yêu cầu mua hộ' }));
  expect(summary.getByText(item.title)).toHaveAttribute('title', item.title);
  expect(summary.getByText(/6321264759718/)).toBeInTheDocument();
  expect(summary.getByRole('img', { name: 'Chưa có ảnh sản phẩm' })).toBeInTheDocument();
  expect(summary.getByText('Người nhận QA · 0900000000')).toBeInTheDocument();
  expect(summary.getByText(/Địa chỉ rất dài/)).toBeInTheDocument();
  expect(summary.getByText('Thu hộ khi giao (COD)')).toBeInTheDocument();
  expect(await summary.findByText('7.056 đ')).toBeInTheDocument();
  expect(summary.getByText('206 đ')).toBeInTheDocument();
  expect(summary.getByText('Chờ xác nhận')).toBeInTheDocument();
  expect(summary.getByText('Biểu phí tiêu chuẩn · Phiên bản 1')).toBeInTheDocument();
  expect(submit).toBeEnabled();
  expect(confirm).not.toHaveBeenCalled();
});

it('preserves pickup acknowledgement and the exact submit payload', async () => {
  const user = userEvent.setup(), confirm = vi.fn();
  render(<PurchaseCheckoutModal items={[item]} onClose={vi.fn()} onConfirm={confirm} />);
  await screen.findByText('Vận chuyển nhanh');
  await user.click(screen.getByRole('radio', { name: 'Nhận tại kho Việt Nam' }));
  await user.click(screen.getByRole('radio', { name: /Kho Việt Nam/ }));
  await user.click(screen.getByRole('radio', { name: /Thanh toán khi nhận tại kho/ }));
  await user.click(screen.getByRole('radio', { name: /Vận chuyển nhanh/ }));
  const submit = screen.getByRole('button', { name: 'Xác nhận và gửi yêu cầu mua hộ' });
  expect(submit).toBeDisabled();
  await user.click(screen.getByRole('checkbox', { name: 'Tôi đã xem địa chỉ của kho đã chọn' }));
  const summary = within(screen.getByRole('region', { name: 'Tóm tắt yêu cầu mua hộ' }));
  expect(summary.getByText('Thanh toán tại kho')).toBeInTheDocument();
  expect(summary.getByText(/Địa chỉ kho/)).toBeInTheDocument();
  await user.click(submit);
  expect(confirm).toHaveBeenCalledExactlyOnceWith({ delivery_method: 'pickup_at_warehouse', collection_method: 'pickup', vn_warehouse_id: 2, warehouse_confirmed: true, cross_border_service_id: 4, cross_border_route_id: 5 });
});

it('shows multiple SKU lines and keeps unknown quote totals unknown', async () => {
  vi.mocked(quotePurchaseFee).mockRejectedValue(new Error('Không lấy được tỷ giá'));
  const close = vi.fn(), confirm = vi.fn(), user = userEvent.setup();
  render(<PurchaseCheckoutModal items={[item, { ...item, local_item_id: 'two', sku_id: 'SKU-2', reference_price_cny: null }]} onClose={close} onConfirm={confirm} />);
  const summary = within(screen.getByRole('region', { name: 'Tóm tắt yêu cầu mua hộ' }));
  expect(summary.getByText('2 sản phẩm')).toBeInTheDocument();
  expect(summary.getByText('SKU: SKU-2')).toBeInTheDocument();
  expect(await summary.findByText('Không lấy được tỷ giá')).toBeInTheDocument();
  expect(summary.queryByText('0 đ')).not.toBeInTheDocument();
  await user.click(screen.getByRole('button', { name: 'Hủy' }));
  expect(close).toHaveBeenCalledOnce(); expect(confirm).not.toHaveBeenCalled();
});
