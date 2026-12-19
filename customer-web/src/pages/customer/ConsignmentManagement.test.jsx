import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ConsignmentManagement from './ConsignmentManagement.jsx';
import ConsignmentEstimator from './ConsignmentEstimator.jsx';
import { amendConsignmentDeclaration, estimateConsignment, getConsignment, updateConsignmentTrackings } from '../../api/customerPortal.js';

vi.mock('../../api/customerPortal.js', () => ({ amendConsignmentDeclaration: vi.fn(), estimateConsignment: vi.fn(), getConsignment: vi.fn(), updateConsignmentTrackings: vi.fn() }));
const detail = { order: { id: 42, items: [{ id: 8, product_name: 'Sản phẩm A', quantity: 5 }] }, declaration: { declaration_version: 3 }, declared_items: [], trackings: [], shipping_deposit: null };

describe('Consignment changes and estimates', () => {
  beforeEach(() => { vi.clearAllMocks(); getConsignment.mockResolvedValue(detail); });

  it('saves a real tracking with per-product quantities and refreshes from the server', async () => {
    const refresh = vi.fn(); updateConsignmentTrackings.mockResolvedValue([]);
    render(<ConsignmentManagement detail={detail} onRefresh={refresh} />);
    fireEvent.click(screen.getByRole('button', { name: 'Cập nhật vận đơn' }));
    fireEvent.click(screen.getByRole('button', { name: 'Thêm vận đơn thực tế' }));
    fireEvent.change(screen.getByLabelText('Mã vận đơn'), { target: { value: 'SF-REAL-TEST' } });
    fireEvent.change(screen.getByLabelText('Sản phẩm A (tối đa 5)'), { target: { value: '3' } });
    fireEvent.change(screen.getByLabelText('Lý do thay đổi'), { target: { value: 'Khách bổ sung vận đơn thực tế.' } });
    fireEvent.submit(screen.getByRole('button', { name: 'Lưu thay đổi' }).closest('form'));
    await waitFor(() => expect(updateConsignmentTrackings).toHaveBeenCalledWith(42, { reason: 'Khách bổ sung vận đơn thực tế.', trackings: [{ tracking_number: 'SF-REAL-TEST', carrier: '', items: [{ order_item_id: 8, quantity: 3 }] }] }));
    await waitFor(() => expect(refresh).toHaveBeenCalledWith(detail));
  });

  it('keeps the exact amendment intention on a retry and exposes a server conflict', async () => {
    amendConsignmentDeclaration.mockRejectedValue(new Error('Khai báo đã thay đổi; tải lại trước khi sửa.'));
    render(<ConsignmentManagement detail={detail} onRefresh={vi.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Điều chỉnh khai báo' }));
    fireEvent.change(screen.getByLabelText('Số lượng'), { target: { value: '4' } });
    fireEvent.change(screen.getByLabelText('Lý do thay đổi'), { target: { value: 'Khách điều chỉnh số lượng trước gửi.' } });
    fireEvent.click(screen.getByRole('checkbox'));
    fireEvent.submit(screen.getByRole('button', { name: 'Lưu thay đổi' }).closest('form'));
    expect(await screen.findByRole('alert')).toHaveTextContent('Khai báo đã thay đổi');
    fireEvent.submit(screen.getByRole('button', { name: 'Lưu thay đổi' }).closest('form'));
    await waitFor(() => expect(amendConsignmentDeclaration).toHaveBeenCalledTimes(2));
    const first = amendConsignmentDeclaration.mock.calls[0][1];
    expect(first.expected_version).toBe(3);
    expect(first.items[0].quantity).toBe(4);
    expect(amendConsignmentDeclaration.mock.calls[1][1]).toEqual(first);
  });

  it('shows excluded products in history and omits them from active declaration and tracking inputs', () => {
    const excluded = { id: 9, product_name: 'Sản phẩm shop không giao', quantity: 0 };
    render(<ConsignmentManagement detail={{ ...detail, order: { ...detail.order, items: [...detail.order.items, excluded] } }} onRefresh={vi.fn()} />);
    expect(screen.getByText(excluded.product_name)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Điều chỉnh khai báo' }));
    expect(screen.getAllByLabelText('Tên sản phẩm')).toHaveLength(1);
    fireEvent.click(screen.getByRole('button', { name: 'Cập nhật vận đơn' }));
    fireEvent.click(screen.getByRole('button', { name: 'Thêm vận đơn thực tế' }));
    expect(screen.getByLabelText('Sản phẩm A (tối đa 5)')).toBeInTheDocument();
    expect(screen.queryByLabelText(/Sản phẩm shop không giao/)).toBeNull();
  });

  it('sends dimensions to the backend and displays the server estimate without enrolling services', async () => {
    estimateConsignment.mockResolvedValue({ estimated_total_vnd: 52000, shipping_total_vnd: 49000, services_total_vnd: 3000, packages: [], notice: 'Dự toán từ bộ tính phí Backend.' });
    render(<ConsignmentEstimator warehouseId="1" shippingOptions={[{ id: 2, route_id: 3, name: 'Tiêu chuẩn', route_name: 'QC–HN' }]} services={[{ service_id: 9, name: 'Kiểm đếm' }]} />);
    fireEvent.click(screen.getByText('Dự toán cước và dịch vụ ký gửi'));
    fireEvent.change(screen.getByLabelText('Tuyến / phương thức'), { target: { value: '2:3' } });
    for (const [label, value] of [['Cân nặng (kg)', '1'], ['Dài (cm)', '10'], ['Rộng (cm)', '20'], ['Cao (cm)', '30']]) fireEvent.change(screen.getByLabelText(label), { target: { value } });
    fireEvent.click(screen.getByRole('checkbox', { name: 'Dự toán Kiểm đếm' }));
    fireEvent.submit(screen.getByRole('button', { name: 'Tính dự toán' }).closest('form'));
    expect(await screen.findByRole('status')).toHaveTextContent('52.000');
    expect(estimateConsignment).toHaveBeenCalledWith({ cn_warehouse_id: 1, route_id: 3, transport_service_id: 2, service_ids: [9], packages: [{ weight_kg: '1', length_cm: '10', width_cm: '20', height_cm: '30', item_quantity: 1 }] });
    expect(amendConsignmentDeclaration).not.toHaveBeenCalled();
  });
});

it('keeps a new consignment finance section free of deposit requirements', () => {
  render(<ConsignmentManagement section="finance" detail={{ ...detail, deposit_required: false }} />);
  expect(screen.queryByText(/Cọc vận chuyển|Yêu cầu đặt cọc|Xem phiếu và thanh toán/)).not.toBeInTheDocument();
});

it('preserves an actual historical advance and its payment link', () => {
  render(<ConsignmentManagement section="finance" detail={{ ...detail, shipping_deposit: {
    shipping_deposit_voucher_id: 19, shipping_policy_snapshot: { deposit_amount_vnd: 100000 },
    voucher: { status: 'partial', paid_amount: 40000, remaining_amount: 60000 },
  } }} />);
  expect(screen.getByRole('heading', { name: 'Cọc vận chuyển' })).toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'Xem phiếu và thanh toán' })).toHaveAttribute('href', '/tai-khoan/thanh-toan-don?voucher=19');
});
