import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { RealNotificationsPage } from './NotificationsPage.jsx';
import { getCustomerNotifications, markAllCustomerNotificationsRead, markCustomerNotificationRead } from '../../api/customerPortal.js';

vi.mock('../../api/customerPortal.js', () => ({ getCustomerNotifications: vi.fn(), markAllCustomerNotificationsRead: vi.fn(), markCustomerNotificationRead: vi.fn() }));
const row = { id: 10, type: 'order', title: 'Xác nhận thông tin', body: 'Thông tin\ncần xác nhận.', source: 'staff', priority: 'important', read_at: null, sent_at: '2026-12-13T10:00:00Z' };
beforeEach(() => {
  vi.clearAllMocks();
  getCustomerNotifications.mockResolvedValue({ data: [row], meta: { unread: 1, total: 22, current_page: 1, last_page: 2 } });
});
describe('Customer notification integration', () => {
  it('displays staff source, priority and updates the existing unread badge callback', async () => {
    const onUnreadChange = vi.fn(); render(<RealNotificationsPage onUnreadChange={onUnreadChange} />);
    expect(await screen.findByText(/Nhân viên hỗ trợ/)).toHaveTextContent('Quan trọng');
    expect(onUnreadChange).toHaveBeenCalledWith(1);
    expect(getCustomerNotifications).toHaveBeenCalledWith({ per_page: 20, page: 1, category: 'all' });
  });
  it('requests server pagination and category filters instead of filtering only a first page', async () => {
    render(<RealNotificationsPage />); await screen.findByText(/Xác nhận thông tin/);
    fireEvent.click(screen.getByRole('button', { name: 'Trang sau' }));
    await waitFor(() => expect(getCustomerNotifications).toHaveBeenLastCalledWith({ per_page: 20, page: 2, category: 'all' }));
    fireEvent.click(screen.getByRole('button', { name: 'Kho hàng' }));
    await waitFor(() => expect(getCustomerNotifications).toHaveBeenLastCalledWith({ per_page: 20, page: 1, category: 'warehouse' }));
  });
  it('keeps unread state and exposes an error when marking read fails', async () => {
    markCustomerNotificationRead.mockRejectedValue(new Error('Mất kết nối QA')); render(<RealNotificationsPage />);
    fireEvent.click(await screen.findByRole('button', { name: 'Đánh dấu đã đọc' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Mất kết nối QA');
    expect(screen.getByText(/Chưa đọc/, { selector: 'strong' })).toBeInTheDocument();
  });
  it('uses the existing mark-all API and never links an arbitrary external URL', async () => {
    getCustomerNotifications.mockResolvedValue({ data: [{ ...row, action_url: 'https://external.invalid/payment' }], meta: { unread: 1, total: 1, last_page: 1 } });
    markAllCustomerNotificationsRead.mockResolvedValue({ updated: 1 }); render(<RealNotificationsPage />);
    await screen.findByText(/Xác nhận thông tin/);
    expect(screen.queryByRole('link', { name: 'Mở đối tượng liên quan' })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Đánh dấu tất cả đã đọc' }));
    await waitFor(() => expect(markAllCustomerNotificationsRead).toHaveBeenCalledOnce());
  });
});
