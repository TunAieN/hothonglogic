import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import RealSupportRequestsPage, { OrderSupportActions } from './RealSupportRequestsPage.jsx';
import { withdrawSupportCase, createSupportCase, getSupportCase, getSupportCases, getCancellationEligibility, getCustomerOrder, getSupportOptions, getSupportRequestOptions, decideSupportPlan, replySupportCase, uploadSupportEvidence } from '../../api/customerPortal.js';

vi.mock('../../api/customerPortal.js', () => ({ withdrawSupportCase: vi.fn(), getSelfCancellation: vi.fn().mockResolvedValue({can_self_cancel:false}), selfCancelOrder: vi.fn(), createSupportCase: vi.fn(), getSupportCase: vi.fn(), getSupportCases: vi.fn(), getSupportOptions: vi.fn(), getSupportRequestOptions: vi.fn(), decideSupportPlan: vi.fn(), getCustomerOrder: vi.fn(), getCancellationEligibility: vi.fn(), replySupportCase: vi.fn(), uploadSupportEvidence: vi.fn(), supportEvidenceUrl: (id, file) => `/customer-portal/support-cases/${id}/attachments/${file}` }));
const row = { id: 51, code: 'YC-QA-51', title: 'Kiểm tra kiện hàng', type: 'support', status: 'waiting_customer', description: 'Vui lòng kiểm tra tình trạng kiện.', updated_at: '2026-12-02T04:00:00Z', order: { id: 7, order_code: 'QA-ORDER-7' } };
const detail = { ...row, messages: [{ id: 1, author: 'Nhân viên hỗ trợ', body: 'Vui lòng gửi ảnh nhãn kiện.', created_at: row.updated_at }], attachments: [], actions: [{ id: 1, action: 'created', created_at: row.updated_at }], refunds: [] };
beforeEach(() => {
  vi.clearAllMocks(); window.history.replaceState({}, '', '/tai-khoan/ho-tro');
  getSupportCases.mockResolvedValue({ data: [row], meta: { total: 1, last_page: 1 }, orders: [row.order], stats: { total: 1, processing: 0, waiting_customer: 1, resolved: 0 } });
  getSupportCase.mockResolvedValue({ case: detail }); createSupportCase.mockResolvedValue({ id: 52, code: 'YC-QA-52' });
  getSupportOptions.mockResolvedValue({ data: [row.order] }); getCustomerOrder.mockResolvedValue({ order: row.order }); getCancellationEligibility.mockResolvedValue({ can_request: true });
  getSupportRequestOptions.mockResolvedValue({ items: [{ id: 3, product_name: 'SKU nguồn', color: 'Đỏ', size: 'L', quantity: 5 }], trackings: [], vouchers: [], addresses: [] }); decideSupportPlan.mockResolvedValue({ ok: true }); replySupportCase.mockResolvedValue({ ok: true }); uploadSupportEvidence.mockResolvedValue({ ok: true });
});

describe('Customer support backed by customer API', () => {
  it('keeps the list full width and preserves draft when closing the existing modal', async () => {
    render(<RealSupportRequestsPage />); await screen.findByText('YC-QA-51');
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    const trigger = screen.getByRole('button', { name: 'Tạo yêu cầu hỗ trợ' }); trigger.focus(); fireEvent.click(trigger);
    fireEvent.change(screen.getByLabelText('Tiêu đề vấn đề'), { target: { value: 'Bản nháp không bị mất' } });
    fireEvent.keyDown(document, { key: 'Escape' });
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument(); expect(trigger).toHaveFocus();
    fireEvent.click(trigger); expect(screen.getByLabelText('Tiêu đề vấn đề')).toHaveValue('Bản nháp không bị mất');
    expect(createSupportCase).not.toHaveBeenCalled();
  });

  it('validates evidence before submission and permits removing rejected files', async () => {
    render(<RealSupportRequestsPage />); await screen.findByText('YC-QA-51');
    fireEvent.click(screen.getByRole('button', { name: 'Tạo yêu cầu hỗ trợ' }));
    fireEvent.change(screen.getByLabelText('Bằng chứng yêu cầu'), { target: { files: [new File(['x'], 'clip.mp4', { type: 'video/mp4' })] } });
    expect(screen.getByText('Chỉ chấp nhận ảnh JPG, PNG, WebP hoặc tài liệu PDF.')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Gửi yêu cầu' }));
    expect(screen.getByLabelText('Tiêu đề vấn đề')).toHaveAttribute('aria-invalid', 'true'); expect(createSupportCase).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Xóa tệp clip.mp4' }));
    expect(screen.queryByText('clip.mp4')).not.toBeInTheDocument(); expect(screen.queryByText('Chỉ chấp nhận ảnh JPG, PNG, WebP hoặc tài liệu PDF.')).not.toBeInTheDocument();
  });

  it('locks duplicate submissions and unsafe closure until the server confirms success', async () => {
    let resolve; createSupportCase.mockReturnValue(new Promise(done => { resolve = done; }));
    render(<RealSupportRequestsPage />); await screen.findByText('YC-QA-51');
    fireEvent.click(screen.getByRole('button', { name: 'Tạo yêu cầu hỗ trợ' }));
    fireEvent.change(screen.getByLabelText('Tiêu đề vấn đề'), { target: { value: 'Hỗ trợ chung không liên kết đơn' } });
    fireEvent.change(screen.getByLabelText('Mô tả chi tiết'), { target: { value: 'Vui lòng kiểm tra thông tin cho tài khoản của tôi.' } });
    const submit = screen.getByRole('button', { name: 'Gửi yêu cầu' }); fireEvent.click(submit); fireEvent.click(submit);
    fireEvent.keyDown(document, { key: 'Escape' });
    expect(screen.getByRole('dialog')).toBeInTheDocument(); expect(screen.getByRole('button', { name: 'Đang gửi...' })).toBeDisabled();
    expect(createSupportCase).toHaveBeenCalledTimes(1); expect(createSupportCase.mock.calls[0][0].order_id).toBeNull();
    resolve({ id: 52, code: 'YC-QA-52' }); await screen.findByText(/Đã gửi yêu cầu thành công/);
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument(); fireEvent.click(screen.getByRole('button', { name: 'Xem yêu cầu' }));
    await waitFor(() => expect(getSupportCase).toHaveBeenCalledWith(52));
  });

  it('opens and verifies prefilled ownership without creating a ticket', async () => {
    window.history.replaceState({}, '', '/tai-khoan/ho-tro?order=7&create=1&type=cancel');
    render(<RealSupportRequestsPage />); await screen.findByRole('dialog');
    await waitFor(() => expect(screen.getByRole('combobox', { name: /Đơn hàng liên quan/ })).toHaveValue('QA-ORDER-7'));
    expect(getCustomerOrder).toHaveBeenCalledWith('7'); expect(screen.getByLabelText('Loại yêu cầu')).toHaveValue('cancel');
    expect(createSupportCase).not.toHaveBeenCalled();
  });

  it('rejects unavailable prefilled orders and never selects an unverified identifier', async () => {
    getCustomerOrder.mockRejectedValueOnce(new Error('Not found'));
    window.history.replaceState({}, '', '/tai-khoan/ho-tro?order=999&create=1&type=cancel');
    render(<RealSupportRequestsPage />);
    await screen.findByText('Không thể chọn đơn hàng này. Vui lòng tìm một đơn thuộc tài khoản của bạn.');
    expect(screen.getByRole('combobox', { name: /Đơn hàng liên quan/ })).toHaveValue('');
    fireEvent.click(screen.getByRole('button', { name: 'Gửi yêu cầu' })); expect(createSupportCase).not.toHaveBeenCalled();
  });

  it.each([
    [() => Array.from({ length: 6 }, (_, i) => new File(['x'], `file-${i}.pdf`, { type: 'application/pdf' })), 'Bạn chỉ được đính kèm tối đa 5 tệp.'],
    [() => [new File([new Uint8Array(5 * 1024 * 1024 + 1)], 'large.pdf', { type: 'application/pdf' })], 'Mỗi tệp phải có dung lượng không quá 5 MB.'],
  ])('enforces upload count/size limits before calling the API', async (makeFiles, error) => {
    render(<RealSupportRequestsPage />); await screen.findByText('YC-QA-51');
    fireEvent.click(screen.getByRole('button', { name: 'Tạo yêu cầu hỗ trợ' }));
    fireEvent.change(screen.getByLabelText('Bằng chứng yêu cầu'), { target: { files: makeFiles() } });
    expect(screen.getByText(error)).toBeInTheDocument(); fireEvent.click(screen.getByRole('button', { name: 'Gửi yêu cầu' }));
    expect(createSupportCase).not.toHaveBeenCalled();
  });

  it('debounces search and delegates grouped statuses and pagination to the API', async () => {
    getSupportCases.mockResolvedValue({ data: [row], meta: { total: 25, last_page: 2 }, orders: [row.order], stats: { total: 30, processing: 25, waiting_customer: 1, resolved: 4 } });
    render(<RealSupportRequestsPage />); await screen.findByText('25 yêu cầu');
    fireEvent.change(screen.getByLabelText('Lọc trạng thái yêu cầu'), { target: { value: 'processing' } });
    fireEvent.change(screen.getByLabelText('Tìm yêu cầu hỗ trợ'), { target: { value: 'QA-ORDER-7' } });
    await waitFor(() => expect(getSupportCases).toHaveBeenLastCalledWith({ statuses: ['assigned', 'verifying', 'pending_approval', 'in_progress'], q: 'QA-ORDER-7', page: 1 }));
    fireEvent.click(screen.getByRole('button', { name: 'Sau' }));
    await waitFor(() => expect(getSupportCases).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2, q: 'QA-ORDER-7' })));
    expect(screen.getByText('30', { selector: 'strong' })).toBeInTheDocument();
  });

  it('loads real requests, filters via API and opens customer-visible discussion', async () => {
    render(<RealSupportRequestsPage />);
    expect(await screen.findByText('YC-QA-51')).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Lọc trạng thái yêu cầu'), { target: { value: 'waiting_customer' } });
    await waitFor(() => expect(getSupportCases).toHaveBeenLastCalledWith({ statuses: ['waiting_customer'], q: '', page: 1 }));
    fireEvent.click(screen.getByText('Xem chi tiết'));
    expect(await screen.findByText('Vui lòng gửi ảnh nhãn kiện.')).toBeInTheDocument();
    expect(screen.queryByText('Ghi chú nội bộ')).not.toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Nội dung trả lời'), { target: { value: 'Tôi đã kiểm tra nhãn kiện.' } });
    fireEvent.click(screen.getByRole('button', { name: 'Gửi phản hồi' }));
    await waitFor(() => expect(replySupportCase).toHaveBeenCalledWith(51, expect.objectContaining({ body: 'Tôi đã kiểm tra nhãn kiện.', idempotency_key: expect.any(String) })));
  });

  it('submits an actual case and never claims success after API rejection', async () => {
    createSupportCase.mockRejectedValueOnce(new Error('Chức năng ghi nghiệp vụ đang khóa.'));
    render(<RealSupportRequestsPage />); await screen.findByText('YC-QA-51');
    fireEvent.click(screen.getByRole('button', { name: 'Tạo yêu cầu hỗ trợ' }));
    fireEvent.change(screen.getByLabelText('Tiêu đề vấn đề'), { target: { value: 'Kiểm tra phí vận chuyển' } });
    fireEvent.change(screen.getByLabelText('Mô tả chi tiết'), { target: { value: 'Vui lòng đối soát lại phí vận chuyển của đơn.' } });
    fireEvent.click(screen.getByRole('button', { name: 'Gửi yêu cầu' }));
    expect(await screen.findByText('Chức năng ghi nghiệp vụ đang khóa.')).toBeInTheDocument();
    expect(screen.queryByText(/Đã gửi yêu cầu thành công/)).not.toBeInTheDocument();
    const firstKey = createSupportCase.mock.calls[0][0].idempotency_key;
    fireEvent.click(screen.getByRole('button', { name: 'Gửi yêu cầu' }));
    await waitFor(() => expect(createSupportCase).toHaveBeenCalledTimes(2));
    expect(createSupportCase.mock.calls[1][0].idempotency_key).toBe(firstKey);
    expect(await screen.findByText(/Đã gửi yêu cầu thành công/)).toBeInTheDocument();
  });

  it('submits evidence atomically and retries the same key without claiming a partial case', async () => {
    createSupportCase.mockRejectedValueOnce(new Error('Không thể tải tệp.'));
    render(<RealSupportRequestsPage />); await screen.findByText('YC-QA-51');
    fireEvent.click(screen.getByRole('button', { name: 'Tạo yêu cầu hỗ trợ' }));
    fireEvent.change(screen.getByLabelText('Tiêu đề vấn đề'), { target: { value: 'Kiểm tra kiện thiếu hàng' } });
    fireEvent.change(screen.getByLabelText('Mô tả chi tiết'), { target: { value: 'Kiện hàng đang thiếu hai sản phẩm đã đặt mua.' } });
    fireEvent.change(screen.getByLabelText('Bằng chứng yêu cầu'), { target: { files: [new File(['image'], 'label.png', { type: 'image/png' })] } });
    fireEvent.click(screen.getByRole('button', { name: 'Gửi yêu cầu' }));
    expect(await screen.findByText('Không thể tải tệp.')).toBeInTheDocument();
    expect(screen.queryByText(/đã được tạo/)).not.toBeInTheDocument();
    const key = createSupportCase.mock.calls[0][0].idempotency_key;
    fireEvent.click(screen.getByRole('button', { name: 'Gửi yêu cầu' }));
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
    render(<RealSupportRequestsPage />); await screen.findByText('YC-QA-51');
    fireEvent.click(screen.getByRole('button', { name: 'Tạo yêu cầu hỗ trợ' }));
    fireEvent.change(screen.getByLabelText('Loại yêu cầu'), { target: { value: 'cancel' } });
    fireEvent.focus(screen.getByRole('combobox', { name: /Đơn hàng liên quan/ }));
    fireEvent.click(screen.getByRole('option', { name: /QA-ORDER-7/ }));
    expect(await screen.findByText('Đơn hàng đã vận chuyển. Nhân viên sẽ xem xét yêu cầu và phản hồi phương án xử lý. Việc gửi yêu cầu không đồng nghĩa đơn được hủy ngay.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Gửi yêu cầu' })).toBeEnabled();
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


describe('Twelve support groups and public decisions', () => {
  it('uses twelve customer request groups and switches contextual fields', async () => {
    render(<RealSupportRequestsPage />); await screen.findByText('YC-QA-51');
    fireEvent.click(screen.getByRole('button', { name: 'Tạo yêu cầu hỗ trợ' }));
    const group = screen.getByLabelText('Loại yêu cầu');
    expect(group.querySelectorAll('option')).toHaveLength(12);
    fireEvent.change(group, { target: { value: 'item_claim' } });
    expect(screen.getByLabelText(/Sản phẩm \/ SKU liên quan/)).toBeInTheDocument();
    expect(screen.getByLabelText(/Số lượng bị ảnh hưởng/)).toBeInTheDocument();
    expect(screen.queryByLabelText('Phiếu thanh toán liên quan')).not.toBeInTheDocument();
    fireEvent.change(group, { target: { value: 'payment_issue' } });
    await screen.findByLabelText('Phiếu thanh toán liên quan');
    expect(screen.queryByLabelText(/Số lượng bị ảnh hưởng/)).not.toBeInTheDocument();
    await waitFor(() => expect(getSupportRequestOptions).toHaveBeenCalledWith(null));
  });
  it('sends the exact current plan ID and shows a failed decision without a success message', async () => {
    getSupportCase.mockResolvedValue({ case: { ...detail, public_plan: { id: 83, summary: 'Phương án chỉ công khai nội dung đã duyệt.', state: 'waiting', requires_acceptance: true, approved_refund_vnd: 400000, deduction_vnd: 100000 } } });
    decideSupportPlan.mockRejectedValue(new Error('Phương án đã thay đổi, hãy tải lại.'));
    render(<RealSupportRequestsPage />); await screen.findByText('YC-QA-51');
    fireEvent.click(screen.getByRole('button', { name: 'Xem chi tiết' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Tôi đồng ý phương án' }));
    await screen.findByText('Phương án đã thay đổi, hãy tải lại.');
    expect(decideSupportPlan).toHaveBeenCalledWith(51, { plan_id: 83, decision: 'accept', idempotency_key: expect.any(String) });
    expect(screen.queryByText('Bạn đã đồng ý')).not.toBeInTheDocument();
  });
});
describe('Customer withdrawal',()=>{
 it('confirms optional reason, submits once and updates state/history without cancelling Order',async()=>{
  const initial={...detail,version:3,status:'verifying',withdrawal:{can_withdraw:true,withdrawn:false}};const withdrawn={...initial,status:'closed',withdrawal:{can_withdraw:false,withdrawn:true},actions:[...initial.actions,{id:2,action:'customer_withdrawn',created_at:row.updated_at}]};
  getSupportCase.mockResolvedValue({case:initial});let finish;withdrawSupportCase.mockImplementation(()=>new Promise(resolve=>{finish=resolve;}));render(<RealSupportRequestsPage/>);fireEvent.click(await screen.findByRole('button',{name:/Xem chi tiết/}));fireEvent.click(await screen.findByRole('button',{name:'Rút yêu cầu hỗ trợ'}));const dialog=screen.getByRole('dialog',{name:'Rút yêu cầu hỗ trợ'});fireEvent.change(screen.getByLabelText('Lý do rút yêu cầu'),{target:{value:'QA không cần tiếp tục xác minh'}});const submit=dialog.querySelector('button[type=submit]');fireEvent.click(submit);fireEvent.click(submit);expect(withdrawSupportCase).toHaveBeenCalledTimes(1);expect(withdrawSupportCase).toHaveBeenCalledWith(51,expect.objectContaining({version:3,reason:'QA không cần tiếp tục xác minh',idempotency_key:expect.any(String)}));finish({case:withdrawn});await screen.findByText('Đã rút yêu cầu hỗ trợ. Order và các chứng cứ đã lưu được giữ nguyên.');expect(screen.queryByRole('dialog',{name:'Rút yêu cầu hỗ trợ'})).not.toBeInTheDocument();expect(screen.queryByRole('button',{name:'Rút yêu cầu hỗ trợ'})).not.toBeInTheDocument();fireEvent.click(screen.getByRole('button',{name:'Lịch sử',exact:true}));expect(await screen.findByText('Khách rút yêu cầu hỗ trợ')).toBeInTheDocument();
 });
 it('shows a guarded reason when an approved or executed obligation prevents withdrawal',async()=>{getSupportCase.mockResolvedValue({case:{...detail,withdrawal:{can_withdraw:false,reason:'Khoản hoàn đã được phê duyệt; liên hệ CSKH.'}}});render(<RealSupportRequestsPage/>);fireEvent.click(await screen.findByRole('button',{name:/Xem chi tiết/}));await screen.findByText('Khoản hoàn đã được phê duyệt; liên hệ CSKH.');expect(screen.queryByRole('button',{name:'Rút yêu cầu hỗ trợ'})).not.toBeInTheDocument();expect(withdrawSupportCase).not.toHaveBeenCalled();});
 it('retains reason and confirmation when API fails, and ESC closes only the child confirmation',async()=>{getSupportCase.mockResolvedValue({case:{...detail,version:2,withdrawal:{can_withdraw:true}}});withdrawSupportCase.mockRejectedValue(new Error('Hồ sơ đã thay đổi. Vui lòng tải lại.'));render(<RealSupportRequestsPage/>);fireEvent.click(await screen.findByRole('button',{name:/Xem chi tiết/}));fireEvent.click(await screen.findByRole('button',{name:'Rút yêu cầu hỗ trợ'}));fireEvent.change(screen.getByLabelText('Lý do rút yêu cầu'),{target:{value:'Keep withdrawal reason'}});fireEvent.click(screen.getByRole('button',{name:'Xác nhận rút yêu cầu'}));await screen.findAllByText('Hồ sơ đã thay đổi. Vui lòng tải lại.');expect(screen.getByLabelText('Lý do rút yêu cầu')).toHaveValue('Keep withdrawal reason');fireEvent.keyDown(document,{key:'Escape'});expect(screen.queryByRole('dialog',{name:'Rút yêu cầu hỗ trợ'})).not.toBeInTheDocument();expect(screen.getByRole('dialog')).toBeInTheDocument();});
});
