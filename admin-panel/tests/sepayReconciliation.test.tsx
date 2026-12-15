import React from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import type { SepayEvent } from '../src/pages/sepay-reconciliation/api';
const mocks = vi.hoisted(() => ({ fetch: vi.fn(), lookup: vi.fn(), retry: vi.fn(), confirm: true }));
vi.mock('../src/pages/sepay-reconciliation/api', () => ({ fetchSepayEvents: mocks.fetch, fetchLookupSepayEvent: mocks.lookup, retrySepayEvent: mocks.retry }));
vi.mock('../src/shared/auth/Can', () => ({ Can: ({ permission, children }) => permission === 'payments.confirm' && !mocks.confirm ? null : children }));
vi.mock('react-router', () => ({ MemoryRouter: ({ children }) => children, Link: ({ to, children, ...props }) => <a href={to} {...props}>{children}</a> }));
import { SepayReconciliationPage } from '../src/pages/sepay-reconciliation';
import { canRetry, date, dateBoundary, history, statuses } from '../src/pages/sepay-reconciliation/presentation';
const row: SepayEvent = { id: 'event-1', provider_transaction_id: 'provider-private-1', reference: 'VT-LIVE-ONE', status: 'processed', amount_vnd: 100,
  attempt_count: 1, created_at: '2026-12-02 03:16:00', occurred_at: '2026-12-02 02:00:00', processing_history_json: '[{"at":"2026-12-02T03:16:00Z","status":"processed"}]',
  context: { transaction_type: 'wallet_topup', customer_id: 'c1', customer_name: 'Khách kiểm thử', masked_account: '•••• 6789' },
  intent: { id: 'intent-1', customer_id: 'c1', reference: 'VT-LIVE-ONE', type: 'wallet_topup', amount_vnd: 100, status: 'completed' } };
const response = (data = [row], total = 41) => ({ data, paginatorInfo: { currentPage: 1, lastPage: 3, total }, summary: {
  total_count: total, total_amount: '9876543', processed_count: 30, processed_amount: '8765432', review_count: 4, received_count: 3, processing_count: 1, failed_count: 3, retryable_count: 6 } });
beforeEach(() => {
  Object.defineProperty(window, 'matchMedia', { writable: true, value: vi.fn().mockImplementation(() => ({ matches: false, addListener() {}, removeListener() {}, addEventListener() {}, removeEventListener() {} })) });
  globalThis.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
  window.history.replaceState({}, '', '/sepay-reconciliation');
  mocks.fetch.mockReset().mockResolvedValue(response()); mocks.lookup.mockReset(); mocks.retry.mockReset(); mocks.confirm = true;
});
afterEach(cleanup);
function mount() { return render(<MemoryRouter><SepayReconciliationPage /></MemoryRouter>); }
async function open() { await screen.findByText('Khách kiểm thử'); fireEvent.click(screen.getByRole('button', { name: /Chi tiết/ })); return screen.findByRole('dialog'); }

test('lookup ID opens the exact event outside today filter without changing native financial filters', async () => {
  window.history.replaceState({}, '', '/sepay-reconciliation?event=22');
  mocks.lookup.mockResolvedValue({...row,id:'22'});mocks.fetch.mockResolvedValue(response([],0));
  mount();const drawer=await screen.findByRole('dialog');expect(within(drawer).getByText('Khách kiểm thử')).toBeTruthy();
  expect(mocks.lookup).toHaveBeenCalledWith('22');expect(mocks.fetch.mock.calls[0][0].event_id).toBeUndefined();expect(mocks.retry).not.toHaveBeenCalled();
});

test('uses full filtered summary and hides technical identifiers in main table', async () => {
  mount(); await screen.findByText('9.876.543 ₫');
  expect(screen.getByText('41 giao dịch được tiếp nhận')).toBeTruthy();
  expect(screen.getByText('8.765.432 ₫')).toBeTruthy();
  expect(screen.getAllByText('Nạp ví').length).toBeGreaterThan(0); expect(screen.getAllByText('Đã xử lý').length).toBeGreaterThan(0);
  expect(screen.queryByText('provider-private-1')).toBeNull(); expect(screen.queryByText('attempt_count')).toBeNull();
});
test('drawer opens correct linked data, masks bank account, technical collapse starts closed', async () => {
  mount(); const drawer = await open();
  expect(within(drawer).getByText(/•••• 6789/)).toBeTruthy();
  expect(within(drawer).getByText('Chưa có phiếu liên kết')).toBeTruthy();
  expect(within(drawer).getByRole('link', { name: 'Mở Khách kiểm thử' }).getAttribute('href')).toBe('/customers/show/c1');
  expect(within(drawer).queryByText('provider-private-1')).toBeNull();
  fireEvent.click(within(drawer).getByText('Thông tin kỹ thuật (SePay)'));
  await within(drawer).findByText('provider-private-1');
  expect(within(drawer).queryByText(/"status": "processed"/)).toBeNull();
});
test('unknown event never fabricates customer or voucher identifiers', async () => {
  mocks.fetch.mockResolvedValue(response([{ ...row, intent: null, context: { transaction_type: 'unknown' } }]));
  mount(); await screen.findAllByText('Chưa xác định');
  fireEvent.click(screen.getByRole('button', { name: /Chi tiết/ })); const drawer = await screen.findByRole('dialog');
  expect(within(drawer).queryByRole('link')).toBeNull();
  expect(within(drawer).getByText('Chưa có phiếu liên kết')).toBeTruthy();
});
test('refresh only reads and pagination requests backend page two', async () => {
  mount(); await screen.findByText('Khách kiểm thử');
  await waitFor(() => expect(screen.getByRole('button', { name: /Làm mới/ }).className).not.toContain('loading'));
  fireEvent.click(screen.getByRole('button', { name: /Làm mới/ }));
  await waitFor(() => expect(mocks.fetch).toHaveBeenCalledTimes(2)); expect(mocks.retry).not.toHaveBeenCalled();
  fireEvent.click(screen.getByTitle('2'));
  await waitFor(() => expect(mocks.fetch).toHaveBeenLastCalledWith(expect.any(Object), 2));
});
test('clear resets time and search filters including incoming reference deep link', async () => {
  window.history.replaceState({}, '', '/sepay-reconciliation?reference=provider-deep-link');
  mount(); await screen.findByText('Khách kiểm thử');
  expect(mocks.fetch).toHaveBeenLastCalledWith(expect.objectContaining({ reference: 'provider-deep-link', date_from: '' }), 1);
  fireEvent.click(screen.getByRole('button', { name: 'Xóa bộ lọc' }));
  await waitFor(() => expect(mocks.fetch).toHaveBeenLastCalledWith({}, 1));
});
test('search and real server sorting update shared filters', async () => {
  mount(); await screen.findByText('Khách kiểm thử');
  fireEvent.change(screen.getByLabelText('Tìm giao dịch'), { target: { value: 'LIVE-SEARCH' } });
  fireEvent.click(screen.getByRole('button', { name: 'search' }));
  await waitFor(() => expect(mocks.fetch).toHaveBeenLastCalledWith(expect.objectContaining({ reference: 'LIVE-SEARCH' }), 1));
  fireEvent.click(screen.getAllByText('Số tiền')[0]);
  await waitFor(() => expect(mocks.fetch).toHaveBeenLastCalledWith(expect.objectContaining({ sort_by: 'amount_vnd', sort_direction: 'asc' }), 1));
});
test('transaction type and status filters reach the shared API query', async () => {
  mount(); await screen.findByText('Khách kiểm thử');
  fireEvent.mouseDown(screen.getByRole('combobox', { name: 'Loại giao dịch' }));
  fireEvent.click((await screen.findAllByText('Đặt cọc')).at(-1)!);
  await waitFor(() => expect(mocks.fetch).toHaveBeenLastCalledWith(expect.objectContaining({ transaction_type: 'deposit' }), 1));
  fireEvent.mouseDown(screen.getByRole('combobox', { name: 'Trạng thái xử lý' }));
  fireEvent.click((await screen.findAllByText('Lỗi kỹ thuật')).at(-1)!);
  await waitFor(() => expect(mocks.fetch).toHaveBeenLastCalledWith(expect.objectContaining({ transaction_type: 'deposit', status: 'retryable_failed' }), 1));
});
test.each(['processed','reconciliation_needed','processing'])('never exposes retry for %s', async status => {
  mocks.fetch.mockResolvedValue(response([{ ...row, status }])); mount(); const drawer = await open();
  expect(within(drawer).queryByRole('button', { name: /Thử xử lý lại/ })).toBeNull();
});
test('reader without confirm permission cannot retry a technical failure', async () => {
  mocks.confirm = false; mocks.fetch.mockResolvedValue(response([{ ...row, status: 'retryable_failed' }]));
  mount(); const drawer = await open(); expect(within(drawer).queryByRole('button', { name: /Thử xử lý lại/ })).toBeNull();
});
test.each(['received','retryable_failed'])('retry %s requires confirmation and preserves mismatch outcome', async status => {
  mocks.fetch.mockResolvedValue(response([{ ...row, status }])); mocks.retry.mockResolvedValue({ ...row, status: 'reconciliation_needed', reconciliation_reason: 'amount_mismatch' });
  mount(); const drawer = await open(); fireEvent.click(within(drawer).getByRole('button', { name: /Thử xử lý lại/ }));
  expect(mocks.retry).not.toHaveBeenCalled();
  const confirmation = (await screen.findAllByText('Thử xử lý lại giao dịch?'))[0].closest('.ant-modal')!;
  fireEvent.click(within(confirmation).getByRole('button', { name: 'Thử xử lý lại' }));
  await waitFor(() => expect(mocks.retry).toHaveBeenCalledWith('event-1'));
  await screen.findByText(/Cần kiểm tra: Số tiền chuyển khoản không khớp/);
  expect(screen.queryByText('Hệ thống đã xử lý giao dịch.')).toBeNull();
  await waitFor(() => expect(mocks.fetch).toHaveBeenCalledTimes(2));
});
test('backend failure message is surfaced without a success claim', async () => {
  mocks.fetch.mockResolvedValue(response([{ ...row, status: 'received' }])); mocks.retry.mockRejectedValue({ response: { errors: [{ message: 'Yêu cầu không còn hợp lệ để thử lại.' }] } });
  mount(); const drawer = await open(); fireEvent.click(within(drawer).getByRole('button', { name: /Thử xử lý lại/ }));
  const confirmation = (await screen.findAllByText('Thử xử lý lại giao dịch?'))[0].closest('.ant-modal')!; fireEvent.click(within(confirmation).getByRole('button', { name: 'Thử xử lý lại' }));
  await screen.findByText('Yêu cầu không còn hợp lệ để thử lại.'); expect(screen.queryByText('Hệ thống đã xử lý giao dịch.')).toBeNull();
});
test('API failure clears summary instead of retaining misleading totals', async () => {
  mocks.fetch.mockRejectedValue(new Error('Không có quyền đọc dữ liệu.')); mount();
  await screen.findByText('Không có quyền đọc dữ liệu.'); expect(screen.queryByText('9.876.543 ₫')).toBeNull();
});
test('business day bounds and date display agree across UTC midnight', () => {
  expect(dateBoundary('2026-12-02')).toBe('2026-12-01 17:00:00');
  expect(dateBoundary('2026-12-02', true)).toBe('2026-12-02 16:59:59');
  expect(date('2026-12-01 17:01:00')).toBe('02/12/2026 00:01');
  expect(canRetry({ status: 'processed' })).toBe(false); expect(canRetry({ status: 'received' })).toBe(true);
  expect(history('bad json')).toEqual([]); expect(Object.values(statuses).map(item => item.label)).toContain('Đang xử lý');
});
