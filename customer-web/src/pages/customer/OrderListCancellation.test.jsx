import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, expect, it, vi } from 'vitest';
import OrderListCancellation from './OrderListCancellation.jsx';
import { getSelfCancellation, selfCancelOrder, getCustomerOrder, getCancellationEligibility, createSupportCase } from '../../api/customerPortal.js';

vi.mock('../../api/customerPortal.js', () => ({ getSelfCancellation: vi.fn(), selfCancelOrder: vi.fn(), getCustomerOrder: vi.fn(), getCancellationEligibility: vi.fn(), createSupportCase: vi.fn(), getSupportOptions: vi.fn() }));
const order = { id: 17, order_code: 'QA-CANCEL-17', status: 'pending', quantity: 3, product_total_cny: '96.00', creation_source: 'customer_portal', items: [{ id: 1, product_name: 'Áo khoác QA', product_image: '/qa.jpg', quantity: 3 }] };
const eligible = { can_self_cancel: true, can_request: true, confirmed_vnd: 0, order };
const renderModal = (extra = {}) => render(<OrderListCancellation order={order} eligibility={eligible} routes={{ support: '/tai-khoan/ho-tro' }} onClose={vi.fn()} onEligibility={vi.fn()} onCancelled={vi.fn()} onCaseCreated={vi.fn()} {...extra} />);
const submit = () => {
  fireEvent.click(screen.getByRole('radio', { name: 'Không còn nhu cầu mua hàng' }));
  fireEvent.click(screen.getByRole('button', { name: 'Xác nhận hủy' }));
};
beforeEach(() => { vi.resetAllMocks(); getSelfCancellation.mockResolvedValue(eligible); getCustomerOrder.mockResolvedValue({ order }); getCancellationEligibility.mockResolvedValue({}); });

it('requires confirmation, locks double clicks and waits for the backend', async () => {
  let resolve; selfCancelOrder.mockReturnValue(new Promise(done => { resolve = done; }));
  const onCancelled = vi.fn(), onClose = vi.fn(); renderModal({ onCancelled, onClose });
  expect(screen.getByRole('dialog')).toHaveTextContent('Số lượng: 3');
  expect(selfCancelOrder).not.toHaveBeenCalled(); submit();
  fireEvent.click(screen.getByRole('button', { name: 'Đang hủy…' }));
  fireEvent.keyDown(document, { key: 'Escape' });
  expect(onClose).not.toHaveBeenCalled(); expect(selfCancelOrder).toHaveBeenCalledTimes(1);
  expect(onCancelled).not.toHaveBeenCalled();
  resolve({ cancelled: true, order: { ...order, status: 'cancelled' } });
  await waitFor(() => expect(onCancelled).toHaveBeenCalledWith(expect.objectContaining({ status: 'cancelled' })));
});
it('keeps the idempotency key on timeout retry and never accepts a malformed success', async () => {
  selfCancelOrder.mockRejectedValueOnce(new TypeError('Mất kết nối')).mockResolvedValueOnce({ cancelled: false });
  const onCancelled = vi.fn(); renderModal({ onCancelled }); submit();
  await screen.findByRole('alert'); const key = selfCancelOrder.mock.calls[0][1].idempotency_key;
  fireEvent.click(screen.getByRole('button', { name: 'Xác nhận hủy' }));
  await screen.findByText('Chưa ghi nhận kết quả hủy. Bạn có thể gửi lại cùng yêu cầu.');
  expect(selfCancelOrder.mock.calls[1][1].idempotency_key).toBe(key); expect(onCancelled).not.toHaveBeenCalled();
});
it('moves a newly blocked order into the existing support composer with a prefilled order', async () => {
  selfCancelOrder.mockRejectedValue(Object.assign(new Error('Nhân viên vừa bắt đầu mua.'), { status: 422 }));
  getSelfCancellation.mockResolvedValue({ ...eligible, can_self_cancel: false, reason: 'Cần CSKH xác minh.' });
  createSupportCase.mockResolvedValue({ id: 51, code: 'YC-QA-51' });
  const onCaseCreated = vi.fn(); renderModal({ onCaseCreated }); submit();
  await screen.findByRole('alert');
  await waitFor(() => expect(screen.queryByRole('button', { name: 'Xác nhận hủy' })).toBeNull());
  expect(screen.queryByText('Đủ điều kiện hủy đơn')).toBeNull();
  fireEvent.click(screen.getByRole('button', { name: 'Gửi yêu cầu hủy' }));
  await screen.findByDisplayValue(order.order_code);
  expect(screen.getByLabelText('Loại yêu cầu')).toHaveValue('cancel');
  expect(screen.getByLabelText('Mô tả chi tiết')).toHaveValue('Không còn nhu cầu mua hàng');
  fireEvent.change(screen.getByLabelText('Mô tả chi tiết'), { target: { value: 'Tôi không còn nhu cầu mua đơn này.' } });
  fireEvent.click(screen.getByRole('button', { name: 'Gửi yêu cầu' }));
  await waitFor(() => expect(onCaseCreated).toHaveBeenCalledWith({ id: 51, code: 'YC-QA-51' }));
  expect(createSupportCase).toHaveBeenCalledWith(expect.objectContaining({ type: 'cancel', order_id: 17 }), []);
});

it('requires a reason, shows the real product and keeps the order unchanged when closed', () => {
  const onClose = vi.fn(); renderModal({ onClose });
  expect(screen.getByRole('button', { name: 'Xác nhận hủy' })).toBeDisabled();
  expect(screen.getByRole('img', { name: 'Áo khoác QA' })).toHaveAttribute('src', '/qa.jpg');
  expect(screen.getByText(/Tổng tiền tạm tính: 96 CNY/)).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Giữ đơn hàng' }));
  expect(onClose).toHaveBeenCalledTimes(1); expect(selfCancelOrder).not.toHaveBeenCalled();
});
it('validates other reason and submits its trimmed structured detail', async () => {
  selfCancelOrder.mockResolvedValue({ cancelled: true, order: { ...order, status: 'cancelled' } });
  renderModal(); fireEvent.click(screen.getByRole('radio', { name: /Lý do khác/ }));
  const send = screen.getByRole('button', { name: 'Xác nhận hủy' });
  fireEvent.change(screen.getByLabelText(/Chi tiết lý do hủy/), { target: { value: '  ' } }); expect(send).toBeDisabled();
  fireEvent.change(screen.getByLabelText(/Chi tiết lý do hủy/), { target: { value: '  Cần thay đổi địa chỉ mua  ' } }); fireEvent.click(send);
  await waitFor(() => expect(selfCancelOrder).toHaveBeenCalledWith(17, expect.objectContaining({ reason_code: 'other', reason_detail: 'Cần thay đổi địa chỉ mua' })));
});
it('recovers a timeout after commit by the original idempotency key without another POST', async () => {
  selfCancelOrder.mockRejectedValue(new TypeError('Timeout'));
  getSelfCancellation.mockResolvedValue({ ...eligible, cancellation_result: { cancelled: true, order: { ...order, status: 'cancelled' } } });
  const onCancelled = vi.fn(); renderModal({ onCancelled }); submit();
  await waitFor(() => expect(onCancelled).toHaveBeenCalledTimes(1));
  expect(getSelfCancellation).toHaveBeenCalledWith(17, selfCancelOrder.mock.calls[0][1].idempotency_key);
  expect(selfCancelOrder).toHaveBeenCalledTimes(1);
});
it('blocks retries until an unknown network outcome can be checked', async () => {
  selfCancelOrder.mockRejectedValue(new TypeError('Timeout')); getSelfCancellation.mockRejectedValue(new TypeError('Offline'));
  renderModal(); submit(); await screen.findByText('Không thể xác nhận kết quả hủy. Vui lòng kiểm tra lại trạng thái đơn.', { selector: '[role="alert"]' });
  expect(screen.queryByRole('button', { name: 'Xác nhận hủy' })).toBeNull();
  expect(screen.getByRole('radio', { name: 'Không còn nhu cầu mua hàng' })).toBeDisabled();
  getSelfCancellation.mockResolvedValue(eligible); fireEvent.click(screen.getByRole('button', { name: 'Kiểm tra trạng thái đơn' }));
  await screen.findByRole('button', { name: 'Xác nhận hủy' }); expect(selfCancelOrder).toHaveBeenCalledTimes(1);
});
it('keeps an incomplete timeout inspection unknown instead of recommending support', async () => {
  selfCancelOrder.mockRejectedValue(new TypeError('Timeout'));
  getSelfCancellation.mockResolvedValue({ can_request: true });
  renderModal(); submit();
  await screen.findByText('Không thể xác nhận kết quả hủy. Vui lòng kiểm tra lại trạng thái đơn.', { selector: '[role="alert"]' });
  expect(screen.queryByRole('button', { name: 'Gửi yêu cầu hủy' })).toBeNull();
  expect(screen.getByRole('button', { name: 'Kiểm tra trạng thái đơn' })).toBeInTheDocument();
  expect(screen.getByRole('radio', { name: 'Không còn nhu cầu mua hàng' })).toBeDisabled();
});
