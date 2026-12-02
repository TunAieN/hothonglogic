import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { SupportCenterPage } from '../src/pages/support-center';
import { CaseDetail } from '../src/pages/support-center/CaseDetail';
import type { CaseDetail as Detail, Workspace } from '../src/pages/support-center/api';

const request = vi.hoisted(() => vi.fn());
vi.mock('react-router', () => ({ MemoryRouter: ({ children }: { children: React.ReactNode }) => <>{children}</>, Link: ({ to, children }: { to: string; children: React.ReactNode }) => <a href={to}>{children}</a> }));
vi.mock('../src/providers/graphqlClient', () => ({ BACKEND_API_URL: 'http://api.example.test', getGraphqlAuthHeaders: () => ({}) }));
vi.mock('../src/pages/support-center/api', async original => ({ ...await original<typeof import('../src/pages/support-center/api')>(), caseRequest: request }));
const detail: Detail = { id: 7, code: 'YC-QA-7', type: 'support', category: 'order', title: 'Tra cứu tiến độ đơn hàng', description: 'Khách cần kiểm tra tiến độ.', status: 'verifying', priority: 'normal', department: 'customer_service', version: 3, created_at: '2026-12-02T05:00:00Z', updated_at: '2026-12-02T06:00:00Z', customer: { id: 4, name: 'Khách kiểm thử' }, order: { id: 8, order_code: 'QA-8' }, transitions: ['waiting_customer', 'resolved'], assignees: [], messages: [], attachments: [], actions: [], refunds: [], transactions: [] };
const workspace: Workspace = { data: [detail], stats: { open: 12, verifying: 4, pending_approval: 2, overdue: 1 }, permissions: ['read', 'support.read', 'update'], orders: [], meta: { total: 1, last_page: 1, current_page: 1 } };
beforeEach(() => {
  request.mockReset(); request.mockImplementation(path => Promise.resolve(path.startsWith('/7') ? { case: detail } : workspace));
  Object.defineProperty(window, 'matchMedia', { writable: true, value: vi.fn().mockImplementation(() => ({ matches: false, addListener: vi.fn(), removeListener: vi.fn(), addEventListener: vi.fn(), removeEventListener: vi.fn(), dispatchEvent: vi.fn() })) });
  global.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
});
afterEach(cleanup);

describe('Support center administration', () => {
  it('renders server totals and opens a case rather than using demo records', async () => {
    render(<MemoryRouter><SupportCenterPage /></MemoryRouter>);
    await screen.findByText('12');
    expect(screen.queryByText('Nguyễn Minh Anh')).toBeNull();
    fireEvent.click(screen.getAllByText('YC-QA-7')[0]);
    await screen.findByRole('tab', { name: 'Thông tin & liên kết' });
    expect(request).toHaveBeenCalledWith('/7');
    expect(screen.queryByRole('tab', { name: 'Phê duyệt & tài chính' })).not.toBeNull();
  });
  it('sends internal notes explicitly and does not expose finance actions without permissions', async () => {
    const run = vi.fn(async work => { await work(); });
    render(<MemoryRouter><CaseDetail value={detail} permissions={['update']} busy={false} run={run} /></MemoryRouter>);
    fireEvent.click(screen.getByRole('tab', { name: 'Trao đổi (0)' }));
    fireEvent.change(screen.getByLabelText('Nội dung phản hồi'), { target: { value: 'Phản hồi cho khách hàng' } });
    fireEvent.click(screen.getByText('Gửi phản hồi'));
    await waitFor(() => expect(request).toHaveBeenCalledWith('/7/messages', expect.objectContaining({ internal: false, body: 'Phản hồi cho khách hàng' })));
    fireEvent.click(screen.getByRole('tab', { name: 'Phê duyệt & tài chính' }));
    expect(screen.queryByText('Gửi đề xuất')).toBeNull();
    expect(screen.queryByText('Ghi nhận hoàn thủ công')).toBeNull();
  });
  it('shows backend failures and no fabricated totals', async () => {
    request.mockRejectedValue(new Error('Trung tâm hỗ trợ chưa được kích hoạt migration.'));
    render(<MemoryRouter><SupportCenterPage /></MemoryRouter>);
    await screen.findByText('Trung tâm hỗ trợ chưa được kích hoạt migration.');
    expect(screen.queryByText('12')).toBeNull();
    expect(screen.queryByText('YC-QA-7')).toBeNull();
  });
});
