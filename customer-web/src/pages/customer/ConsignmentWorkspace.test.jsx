import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ConsignmentWorkspace from './ConsignmentWorkspace.jsx';
import { createConsignment, getConsignmentOptions, getConsignments, getConsignment, getCustomerAddresses } from '../../api/customerPortal.js';

vi.mock('../../api/customerPortal.js', () => ({ getPickupPasses: async () => ({passes: []}), createConsignment: vi.fn(), getConsignmentOptions: vi.fn(), getConsignments: vi.fn(), getConsignment: vi.fn(), getCustomerAddresses: vi.fn(), valueAddedEvidenceUrl: url => url }));
const routes = { consignments: '/tai-khoan/ky-gui', consignmentCreate: '/tai-khoan/ky-gui/tao' };
const service = { service_id: 9, name: 'Đóng gỗ', version: 3, rules: { combination: 'max', minimum_fee_vnd: '30000', components: [
  { basis_unit: 'actual_kg', method: 'flat_tier', bands: [{ from: '0', to: null, unit_price_vnd: '10000' }] },
] } };

describe('Consignment workspace', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    window.history.replaceState({}, '', routes.consignments);
    getConsignmentOptions.mockResolvedValue({ warehouses: [{ id: 1, name: 'Kho Trung Quốc', customer_code: 'CUSTOMER-123', address: { recipient: 'Người nhận kho', phone: 'QA-PHONE', address_zh: 'QA-ADDRESS' } }], services: [service], shipping_options: [] });
    getConsignments.mockResolvedValue({ data: [] });
    getCustomerAddresses.mockResolvedValue({ addresses: [] });
  });

  it('shows an address without an order or payment and leaves optional paid services unchecked', async () => {
    render(<ConsignmentWorkspace routes={routes} create />);
    fireEvent.change(await screen.findByLabelText(/Kho Trung Quốc/), { target: { value: '1' } });
    expect(await screen.findByText('CUSTOMER-123')).toBeTruthy();
    expect(screen.getByText('QA-ADDRESS')).toBeTruthy();
    expect(screen.getByRole('checkbox', { name: 'Đóng gỗ' }).checked).toBe(false);
    fireEvent.click(screen.getByRole('button', { name: 'Thêm sản phẩm' }));
    expect(screen.getAllByLabelText(/Tên sản phẩm/)).toHaveLength(2);
  });

  it('shows the final measurement and rounding policy before optional service consent', async () => {
    getConsignmentOptions.mockResolvedValue({ warehouses: [], shipping_options: [], services: [{ ...service,
      rules: { ...service.rules, measurement_basis: 'final', rounding_step: '1000', rounding_method: 'CEILING' } }] });
    const { container } = render(<ConsignmentWorkspace routes={routes} create />);
    const dialog = container.querySelector('dialog');
    dialog.showModal = () => { dialog.open = true; };
    fireEvent.click(await screen.findByText('Xem biểu phí'));
    expect(screen.getByText('Thông số tính phí: Cân đo cuối cùng sau các dịch vụ.')).toBeInTheDocument();
    expect(screen.getByText(/Làm tròn theo bước 1.000.*làm tròn lên/)).toBeInTheDocument();
    expect(screen.getByRole('checkbox', { name: 'Đóng gỗ' })).not.toBeChecked();
    expect(screen.getByRole('button', { name: 'Tạo đơn ký gửi' })).toBeDisabled();
  });

  it('blocks saving an item without its tracking number', async () => {
    getConsignmentOptions.mockResolvedValue({ warehouses: [{ id: 1, name: 'Kho Trung Quốc' }], services: [],
      shipping_options: [{ id: 1, cn_warehouse_id: 1, route_id: 1, route_name: 'Quảng Châu → Hà Nội', name: 'Tiêu chuẩn', destination: 'Kho Việt Nam' }] });
    render(<ConsignmentWorkspace routes={routes} create />);
    fireEvent.change(await screen.findByLabelText(/Kho Trung Quốc/), { target: { value: '1' } });
    fireEvent.change(screen.getByLabelText(/Tên sản phẩm/), { target: { value: 'Sản phẩm' } });
    fireEvent.click(screen.getByRole('checkbox', { name: /Tôi đã đọc và đồng ý/ }));
    fireEvent.click(screen.getByRole('button', { name: 'Tạo đơn ký gửi' }));
    expect(await screen.findByText('Nhập mã vận đơn hợp lệ cho tất cả các kiện.')).toBeVisible();
    expect(createConsignment).not.toHaveBeenCalled();
  });

  it('shows missing SKU progress and measured service charges without inventing a deposit', async () => {
    window.history.replaceState({}, '', `${routes.consignments}?order=42`);
    getConsignment.mockResolvedValue({ order: { order_code: 'KG-42', items: [] }, readiness: { received_all: false, package_count: 1, items: [{ id: 1, name: 'Sản phẩm C', expected: 5, verified: 0 }], reasons: ['Sản phẩm C: đã xác minh 0/5.'] }, services: [], measurements: [] });
    render(<ConsignmentWorkspace routes={routes} />);
    expect(await screen.findByText('Sản phẩm C: đã xác minh 0/5.')).toBeTruthy();
    expect(screen.queryByRole('region', {name:'Dịch vụ gia tăng'})).toBeNull();
    expect(screen.getByText('Chưa có kết quả cân đo.')).toBeTruthy();
    await waitFor(() => expect(getConsignment).toHaveBeenCalledWith('42'));
  });

  it('shows the server availability error without pretending there are no orders', async () => {
    getConsignmentOptions.mockRejectedValue(new Error('Dịch vụ ký gửi đang được chuẩn bị.'));
    render(<ConsignmentWorkspace routes={routes} />);
    expect(await screen.findByRole('alert')).toHaveTextContent('Dịch vụ ký gửi đang được chuẩn bị.');
  });

  it('shows confirmed warehouse work separately from its pending cost', async () => {
    window.history.replaceState({}, '', `${routes.consignments}?order=42`);
    getConsignment.mockResolvedValue({ order: { id: 42, order_code: 'KG-42', items: [] },
      readiness: { received_all: true, items: [], reasons: [] }, progress: { packages: [{ id: 9, has_final_measurement: false }] },
      measurements: [], services: [{ id: 2, name: 'Đóng gỗ', tasks: [{ id: 8, cn_package_id: 9, status: 'in_progress',
        amount_vnd: null, pricing: { status: 'blocked', reasons: ['Bảng giá #3 phiên bản 1 chưa được công bố/phê duyệt.'] }, evidence_urls: ['/customer-portal/value-added-tasks/8/evidence/0'],
        calculation_snapshot: { work_confirmed_at: '2026-12-15T10:00:00Z', warehouse_only_finance_pending: true },
      }] }] });
    render(<ConsignmentWorkspace routes={routes} />);
    expect(await screen.findByText(/Đã thực hiện — Chưa đủ điều kiện tính phí/)).toBeVisible();
    expect(screen.getByText('Bảng giá #3 phiên bản 1 chưa được công bố/phê duyệt.')).toBeVisible();
    expect(screen.getByText('Chờ cân đo cuối.')).toBeVisible();
    HTMLDialogElement.prototype.showModal = function(){ this.open=true; };
    HTMLDialogElement.prototype.close = function(){ this.open=false; };
    fireEvent.click(screen.getByText('Xem ảnh'));
    expect(screen.getByRole('link', { name: /Mở ảnh 1/ })).toHaveAttribute('href', '/customer-portal/value-added-tasks/8/evidence/0');
    expect(screen.queryByText(/Kiện #9.*0\s*[₫đ]/)).not.toBeInTheDocument();
  });

  it('uses the default address, allows another to be confirmed, and preserves declaration inputs', async () => {
    getCustomerAddresses.mockResolvedValue({ addresses: [
      { id: 11, receiver_name: 'Người mặc định', receiver_phone: '0900000001', full_address: 'Địa chỉ A', is_default: true },
      { id: 12, receiver_name: 'Người khác', receiver_phone: '0900000002', full_address: 'Địa chỉ B' },
    ] });
    render(<ConsignmentWorkspace routes={routes} create />);
    const product = await screen.findByLabelText(/Tên sản phẩm/);
    fireEvent.change(product, { target: { value: 'Hàng vẫn giữ' } });
    expect(await screen.findByText('Người mặc định')).toBeVisible();
    fireEvent.click(screen.getByRole('button', { name: 'Thay đổi địa chỉ' }));
    fireEvent.click(screen.getByRole('radio', { name: /Người khác/ }));
    fireEvent.click(screen.getByRole('button', { name: 'Xác nhận địa chỉ' }));
    expect(await screen.findByText('Địa chỉ B')).toBeVisible();
    expect(product).toHaveValue('Hàng vẫn giữ');
    expect(createConsignment).not.toHaveBeenCalled();
  });

  it('keeps existing orders visible when new intake options are unavailable', async () => {
    getConsignmentOptions.mockRejectedValue(new Error('Tạm dừng tiếp nhận ký gửi mới.'));
    getConsignments.mockResolvedValue({ data: [{ id: 21, order_code: 'KG-EXISTING', created_at: '2026-12-14T00:00:00Z' }] });
    render(<ConsignmentWorkspace routes={routes} />);
    expect(await screen.findByText('KG-EXISTING')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Xem đơn' })).toHaveAttribute('href', '/tai-khoan/ky-gui?order=21');
    expect(screen.getByRole('alert')).toHaveTextContent('Tạm dừng tiếp nhận ký gửi mới.');
  });

  it('does not show an empty list when the list request failed but options loaded', async () => {
    getConsignments.mockRejectedValue(new Error('Không tải được danh sách đơn.'));
    render(<ConsignmentWorkspace routes={routes} />);
    expect(await screen.findByRole('alert')).toHaveTextContent('Không tải được danh sách đơn.');
    expect(screen.queryByText('Chưa có đơn ký gửi phù hợp.')).toBeNull();
  });

  it('shows the server completion status in the detail and list', async () => {
    getConsignments.mockResolvedValue({ data: [{ id: 21, order_code: 'KG-DONE', status: 'completed', created_at: '2026-12-14T00:00:00Z' }] });
    const list=render(<ConsignmentWorkspace routes={routes} />);
    expect(await screen.findByText('KG-DONE')).toBeInTheDocument();
    expect(screen.getByRole('cell', { name: 'Đã hoàn tất' })).toBeInTheDocument();
    list.unmount();
    window.history.replaceState({}, '', `${routes.consignments}?order=21`);
    getConsignment.mockResolvedValue({ order: { order_code: 'KG-DONE', status: 'completed', items: [] }, readiness: { received_all: true, package_count: 1, items: [], reasons: [] }, services: [], measurements: [] });
    render(<ConsignmentWorkspace routes={routes} />);
    expect(await screen.findByLabelText('Trạng thái đơn ký gửi')).toHaveTextContent('Đã hoàn tất');
  });
});
