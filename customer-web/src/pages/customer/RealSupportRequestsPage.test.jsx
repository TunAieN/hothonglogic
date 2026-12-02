import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import RealSupportRequestsPage, { OrderSupportActions } from './RealSupportRequestsPage.jsx';
import { createSupportCase, getSupportCase, getSupportCases, getCancellationEligibility, replySupportCase, uploadSupportEvidence } from '../../api/customerPortal.js';

vi.mock('../../api/customerPortal.js', () => ({ createSupportCase: vi.fn(), getSupportCase: vi.fn(), getSupportCases: vi.fn(), getSupportOptions: vi.fn(), getCustomerOrder: vi.fn(), getCancellationEligibility: vi.fn(), replySupportCase: vi.fn(), uploadSupportEvidence: vi.fn(), supportEvidenceUrl: (id, file) => `/customer-portal/support-cases/${id}/attachments/${file}` }));
const row = { id: 51, code: 'YC-QA-51', title: 'Kiểm tra kiện hàng', type: 'support', status: 'waiting_customer', description: 'Vui lòng kiểm tra tình trạng kiện.', updated_at: '2026-12-02T04:00:00Z', order: { id: 7, order_code: 'QA-ORDER-7' } };
const detail = { ...row, messages: [{ id: 1, author: 'Nhân viên hỗ trợ', body: 'Vui lòng gửi ảnh nhãn kiện.', created_at: row.updated_at }], attachments: [], actions: [{ id: 1, action: 'created', created_at: row.updated_at }], refunds: [] };
beforeEach(() => {
  vi.clearAllMocks(); window.history.replaceState({}, '', '/tai-khoan/ho-tro');
  getSupportCases.mockResolvedValue({ data: [row], meta: { total: 1, last_page: 1 }, orders: [row.order] });
  getSupportCase.mockResolvedValue({ case: detail }); createSupportCase.mockResolvedValue({ id: 52 });
  replySupportCase.mockResolvedValue({ ok: true }); uploadSupportEvidence.mockResolvedValue({ ok: true });
});

describe('Customer support backed by customer API', () => {
  it('loads real requests, filters via API and opens customer-visible discussion', async () => {
    render(<RealSupportRequestsPage />);
    expect(await screen.findByText('YC-QA-51 · Hỗ trợ đơn hàng')).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Lọc trạng thái yêu cầu'), { target: { value: 'waiting_customer' } });
    await waitFor(() => expect(getSupportCases).toHaveBeenLastCalledWith({ status: 'waiting_customer', page: 1 }));
    fireEvent.click(screen.getByText('Xem chi tiết ›'));
    expect(await screen.findByText('Vui lòng gửi ảnh nhãn kiện.')).toBeInTheDocument();
    expect(screen.queryByText('Ghi chú nội bộ')).not.toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Nội dung trả lời'), { target: { value: 'Tôi đã kiểm tra nhãn kiện.' } });
    fireEvent.click(screen.getByRole('button', { name: 'Gửi phản hồi' }));
    await waitFor(() => expect(replySupportCase).toHaveBeenCalledWith(51, expect.objectContaining({ body: 'Tôi đã kiểm tra nhãn kiện.', idempotency_key: expect.any(String) })));
  });

  it('submits an actual case and never claims success after API rejection', async () => {
    createSupportCase.mockRejectedValueOnce(new Error('Chức năng ghi nghiệp vụ đang khóa.'));
    render(<RealSupportRequestsPage />); await screen.findByText('YC-QA-51 · Hỗ trợ đơn hàng');
    fireEvent.change(screen.getByLabelText('Tiêu đề vấn đề *'), { target: { value: 'Kiểm tra phí vận chuyển' } });
    fireEvent.change(screen.getByLabelText('Mô tả chi tiết *'), { target: { value: 'Vui lòng đối soát lại phí vận chuyển của đơn.' } });
    fireEvent.click(screen.getByRole('button', { name: 'Gửi yêu cầu hỗ trợ' }));
    expect(await screen.findByText('Chức năng ghi nghiệp vụ đang khóa.')).toBeInTheDocument();
    expect(screen.queryByText('Đã gửi yêu cầu đến nhân viên hỗ trợ.')).not.toBeInTheDocument();
    const firstKey = createSupportCase.mock.calls[0][0].idempotency_key;
    fireEvent.click(screen.getByRole('button', { name: 'Gửi yêu cầu hỗ trợ' }));
    await waitFor(() => expect(createSupportCase).toHaveBeenCalledTimes(2));
    expect(createSupportCase.mock.calls[1][0].idempotency_key).toBe(firstKey);
    expect(await screen.findByText('Đã gửi yêu cầu đến nhân viên hỗ trợ.')).toBeInTheDocument();
  });

  it('submits evidence atomically and retries the same key without claiming a partial case', async () => {
    createSupportCase.mockRejectedValueOnce(new Error('Không thể tải tệp.'));
    render(<RealSupportRequestsPage />); await screen.findByText('YC-QA-51 · Hỗ trợ đơn hàng');
    fireEvent.change(screen.getByLabelText('Tiêu đề vấn đề *'), { target: { value: 'Kiểm tra kiện thiếu hàng' } });
    fireEvent.change(screen.getByLabelText('Mô tả chi tiết *'), { target: { value: 'Kiện hàng đang thiếu hai sản phẩm đã đặt mua.' } });
    fireEvent.change(screen.getByLabelText('Bằng chứng yêu cầu'), { target: { files: [new File(['image'], 'label.png', { type: 'image/png' })] } });
    fireEvent.click(screen.getByRole('button', { name: 'Gửi yêu cầu hỗ trợ' }));
    expect(await screen.findByText('Không thể tải tệp.')).toBeInTheDocument();
    expect(screen.queryByText(/đã được tạo/)).not.toBeInTheDocument();
    const key = createSupportCase.mock.calls[0][0].idempotency_key;
    fireEvent.click(screen.getByRole('button', { name: 'Gửi yêu cầu hỗ trợ' }));
    await waitFor(() => expect(createSupportCase).toHaveBeenCalledTimes(2));
    expect(createSupportCase.mock.calls[1][0].idempotency_key).toBe(key);
    expect(createSupportCase.mock.calls[1][1][0].name).toBe('label.png');
    expect(uploadSupportEvidence).not.toHaveBeenCalled();
  });

  it('shows service errors as unavailable instead of demo cases', async () => {
    getSupportCases.mockRejectedValue(new Error('Chưa kích hoạt migration.'));
    render(<RealSupportRequestsPage />);
    expect(await screen.findByText('Chưa kích hoạt migration.')).toBeInTheDocument();
    expect(screen.queryByText('YC-QA-51')).not.toBeInTheDocument();
    expect(screen.queryByText('0 yêu cầu')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Thử lại' })).toBeInTheDocument();
  });

  it('offers cancellation requests even when direct cancellation is not eligible', async () => {
    getCancellationEligibility.mockResolvedValue({ can_request: false });
    const { unmount } = render(<OrderSupportActions order={{ id: 7 }} routes={{ support: '/tai-khoan/ho-tro' }} />);
    expect(screen.getByText('Yêu cầu hỗ trợ')).toHaveAttribute('href', '/tai-khoan/ho-tro?order=7');
    expect(screen.getByText('Yêu cầu hủy đơn')).toBeInTheDocument(); unmount();
    getCancellationEligibility.mockResolvedValue({ can_request: true });
    render(<OrderSupportActions order={{ id: 7 }} routes={{ support: '/tai-khoan/ho-tro' }} />);
    expect(await screen.findByText('Yêu cầu hủy đơn')).toHaveAttribute('href', '/tai-khoan/ho-tro?order=7&type=cancel');
  });

  it('warns for international shipping without disabling a valid request', async () => {
    getCancellationEligibility.mockResolvedValue({ can_request: false, can_cancel: false, international_shipping: true });
    render(<RealSupportRequestsPage />); await screen.findByText('YC-QA-51 · Hỗ trợ đơn hàng');
    fireEvent.change(screen.getByLabelText('Loại yêu cầu *'), { target: { value: 'cancel' } });
    fireEvent.change(screen.getByLabelText('Đơn hàng liên quan *'), { target: { value: '7' } });
    expect(await screen.findByText('Đơn hàng đã vận chuyển quốc tế. Yêu cầu của bạn sẽ được nhân viên xem xét và phản hồi. Việc gửi yêu cầu không đồng nghĩa đơn được hủy ngay.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Gửi yêu cầu hỗ trợ' })).toBeEnabled();
  });

  it('does not retain a numeric total or empty state when a refreshed list fails', async () => {
    render(<RealSupportRequestsPage />); await screen.findByText('1 yêu cầu');
    getSupportCases.mockRejectedValueOnce(new Error('Không thể tải danh sách lúc này.'));
    fireEvent.click(screen.getByRole('button', { name: 'Làm mới yêu cầu' }));
    expect(await screen.findByText('Chưa thể tải yêu cầu')).toBeInTheDocument();
    expect(screen.queryByText('0 yêu cầu')).not.toBeInTheDocument();
    expect(screen.queryByText('1 yêu cầu')).not.toBeInTheDocument();
    expect(screen.queryByText('Chưa có yêu cầu phù hợp')).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Thử lại' }));
    expect(await screen.findByText('1 yêu cầu')).toBeInTheDocument();
  });
});
