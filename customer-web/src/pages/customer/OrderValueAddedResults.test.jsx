import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import OrderValueAddedResults from './OrderValueAddedResults.jsx';
import { acceptValueAddedParcelScope, getOrderValueAddedServices, requestOrderValueAddedService, valueAddedEvidenceUrl } from '../../api/customerPortal.js';

vi.mock('../../api/customerPortal.js', () => ({
  acceptValueAddedParcelScope: vi.fn(),
  getOrderValueAddedServices: vi.fn(),
  requestOrderValueAddedService: vi.fn(),
  valueAddedEvidenceUrl: vi.fn(path => path.startsWith('/customer-portal/') ? path : ''),
}));

describe('Order value added results', () => {
  it('loads on request and renders completed evidence and a confirmed zero fee', async () => {
    getOrderValueAddedServices.mockResolvedValue({ services: [{ id: 1, name: 'Kiểm đếm', tasks: [{ id: 2, cn_package_id: 3, status: 'completed', amount_vnd: 0, note: 'Đủ số lượng', evidence_urls: ['/customer-portal/value-added-tasks/2/evidence/0', 'https://foreign.invalid/photo'] }] }] });
    render(<OrderValueAddedResults orderId={7} />);
    expect(getOrderValueAddedServices).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Xem dịch vụ và ảnh kết quả' }));
    expect(await screen.findByText('Kiểm đếm')).toBeInTheDocument();
    expect(screen.getByText(/Đã hoàn thành.*0/)).toBeInTheDocument();
    expect(screen.getAllByRole('link')).toHaveLength(1);
    expect(screen.getByRole('link')).toHaveAttribute('href', '/customer-portal/value-added-tasks/2/evidence/0');
    expect(valueAddedEvidenceUrl).toHaveBeenCalled();
  });

  it('reports a read failure and clears prior results when switching orders', async () => {
    getOrderValueAddedServices.mockRejectedValue(new Error('Phiên truy cập đã hết hạn.'));
    const view = render(<OrderValueAddedResults orderId={8} />);
    fireEvent.click(screen.getByRole('button'));
    expect(await screen.findByRole('alert')).toHaveTextContent('Phiên truy cập đã hết hạn.');
    view.rerender(<OrderValueAddedResults orderId={9} />);
    await waitFor(() => expect(screen.queryByRole('alert')).not.toBeInTheDocument());
    expect(screen.getByRole('button')).toHaveAttribute('aria-expanded', 'false');
  });

  it('shows the extra products and requires an explicit confirmation for the exact parcel', async () => {
    const task = { id: 5, cn_package_id: 12, status: 'incident', parcel_scope_offer: {
      hash: 'qa-scope-hash', tracking: 'QA-CN-12',
      items: [{ id: 9, name: 'SKU A', quantity: 1, selected: true }, { id: 10, name: 'SKU B', quantity: 2, selected: false }],
      price: { name: 'Đóng gỗ', version: 3, rules: { components: [], rounding_step: 1000 } },
    } };
    getOrderValueAddedServices.mockResolvedValue({ services: [{ id: 11, name: 'Đóng gỗ', tasks: [task] }] });
    acceptValueAddedParcelScope.mockResolvedValue({ task: { id: 5, cn_package_id: 12, status: 'waiting' } });
    render(<OrderValueAddedResults orderId={10} />);
    fireEvent.click(screen.getByRole('button', { name: 'Xem dịch vụ và ảnh kết quả' }));
    expect(await screen.findByText('SKU B × 2 (ngoài phạm vi ban đầu)')).toBeInTheDocument();
    expect(screen.getByText('Bảng giá phiên bản 3')).toBeInTheDocument();
    const confirm = screen.getByRole('button', { name: 'Xác nhận gia cố toàn kiện' });
    expect(confirm).toBeDisabled();
    fireEvent.click(screen.getByRole('checkbox', { name: /Tôi đồng ý gia cố toàn kiện/ }));
    fireEvent.click(confirm);
    expect(acceptValueAddedParcelScope).toHaveBeenCalledWith(5, 'qa-scope-hash');
    expect(await screen.findByText(/Kiện #12 · Chờ thực hiện/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Xác nhận gia cố toàn kiện' })).toBeNull();
  });

  it('registers an additional service with the chosen product ID and the agreed price revision', async () => {
    getOrderValueAddedServices.mockResolvedValueOnce({ services: [], value_added_options: {
      services: [{ service_id: 6, rate_card_id: 21, name: 'Bọc chống sốc', version: 4, rules: { components: [], rounding_step: 1000 } }],
      items: [{ id: 91, product_name: 'SKU A' }, { id: 113, product_name: 'SKU B' }],
    } }).mockResolvedValueOnce({ services: [{ id: 30, name: 'Bọc chống sốc', tasks: [] }] });
    requestOrderValueAddedService.mockResolvedValue({ id: 30 });
    render(<OrderValueAddedResults orderId={19} />);
    fireEvent.click(screen.getByRole('button', { name: 'Xem dịch vụ và ảnh kết quả' }));
    fireEvent.click(await screen.findByRole('radio', { name: 'Bọc chống sốc' }));
    fireEvent.click(screen.getByRole('checkbox', { name: /Áp dụng toàn đơn/ }));
    fireEvent.click(screen.getByRole('checkbox', { name: /SKU B/ }));
    expect(screen.getByRole('button', { name: 'Đăng ký dịch vụ' })).toBeDisabled();
    fireEvent.click(screen.getByRole('checkbox', { name: /Tôi đồng ý phạm vi/ }));
    fireEvent.click(screen.getByRole('button', { name: 'Đăng ký dịch vụ' }));
    expect(requestOrderValueAddedService).toHaveBeenCalledWith(19, expect.objectContaining({
      service_id: 6, rate_card_id: 21, scope: 'items', item_ids: [113],
    }));
    expect(await screen.findByRole('heading', { name: 'Bọc chống sốc' })).toBeInTheDocument();
  });
});
