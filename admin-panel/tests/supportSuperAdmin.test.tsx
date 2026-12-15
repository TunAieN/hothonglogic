import { render } from "./renderWithQuery";
import React from 'react';
import '../../customer-web/node_modules/@testing-library/jest-dom/vitest.js';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react';
import { AssignedWorkInbox } from '../src/pages/support-center/AssignedWorkInbox';
import { SupportQaControl, SupportQaSimulation } from '../src/pages/support-center/SupportQaControl';
import { getQaContext, setQaContext, supportQaHeaders } from '../src/pages/support-center/qaContextState';

const request = vi.hoisted(() => vi.fn());
vi.mock('../src/pages/support-center/api', async original => ({ ...await original<typeof import('../src/pages/support-center/api')>(), caseRequest: request }));
vi.mock('../src/providers/graphqlClient', () => ({ BACKEND_API_URL: 'http://api.example.test', getGraphqlAuthHeaders: () => ({}) }));
vi.mock('react-router', () => ({ Link: ({ to, children }: { to: string; children: React.ReactNode }) => <a href={to}>{children}</a> }));
let capabilities: { actor_user_id: number; is_super_admin: boolean; can_manage_all: boolean; can_assign: boolean; qa_enabled: boolean; contexts: Record<string,string> };
let work: Record<string, unknown>;
const caseValue = { id: 7, code: 'QA-SUPER-CASE', title: 'QA cancel', status: 'verifying', type: 'cancel' };
let own = false;
let foreign = false;
beforeEach(() => {
  window.history.replaceState(null, '', '/');
  setQaContext(''); request.mockReset(); own = false; foreign = false;
  capabilities = { actor_user_id: 90, is_super_admin: true, can_manage_all: true, can_assign: true, qa_enabled: false, contexts: { sales: 'Mua hàng', vietnam_warehouse: 'Kho Việt Nam', approval_manager: 'Quản lý phê duyệt' } };
  work = { id: 18, version: 1, title: 'QA buying task', department: 'sales', status: 'pending', assigned_to: null, created_by: 91, requester_name: 'QA requester', assignee_name: '', case: caseValue, required: true };
  request.mockImplementation((path: string, body?: Record<string, unknown>) => {
    if (path === '/work-context') return Promise.resolve(capabilities);
    if (path.startsWith('/my-work?')) return Promise.resolve({ data: [work], meta: { total: 1 } });
    if (path === '/my-work/18/claim') { own = true; work = { ...work, version: 2, status: 'verifying', assigned_to: 90, needs_claim: false }; return Promise.resolve({ ok: true }); }
    if (path === '/my-work/18/transfer') return Promise.resolve({ ok: true });
    if (path === '/my-work/18') return Promise.resolve({ work: { ...work, needs_claim: !own && !foreign }, case: caseValue, is_super_admin: true, can_claim: !own && !foreign, can_update: own, can_transfer: true, can_coordinate: own, cooperation_context: { id: 7, code: caseValue.code, status: 'verifying', module: 'customer', assignees: [{ id: 90, name: 'QA Admin', department: 'operations', is_super_admin: true }], attachments: [] }, instruction: 'QA native verification', items: [], trackings: [], source_url: '/orders/show/8', source_action_url: '/orders/show/8' });
    if (path === '/7/qa-simulation' && !body) return Promise.resolve({ fingerprint: 'a'.repeat(64), actual_status: 'verifying', stage: null, events: [] });
    if (path === '/7/qa-simulation' && body) return Promise.resolve({ ok: true, is_qa_simulation: true });
    return Promise.resolve({ ok: true });
  });
  Object.defineProperty(window, 'matchMedia', { writable: true, value: vi.fn(() => ({ matches: false, addListener: vi.fn(), removeListener: vi.fn(), addEventListener: vi.fn(), removeEventListener: vi.fn() })) });
  global.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
});
afterEach(() => { cleanup(); setQaContext(''); });

it('offers All Work only with a backend management capability', async () => {
  capabilities.is_super_admin = false; capabilities.can_manage_all = false;
  render(<AssignedWorkInbox standalone />);
  await screen.findByText('QA requester');
  expect(screen.queryByRole('tab', { name: 'Tất cả công việc' })).toBeNull();
  expect(screen.queryByLabelText('Kiểm thử với vai trò')).toBeNull();
  expect(request).toHaveBeenCalledWith(expect.stringMatching(/scope=mine/));
});
it('shows the complete work table and sends the dedicated All Work scope', async () => {
  render(<AssignedWorkInbox standalone />);
  fireEvent.click(await screen.findByRole('tab', { name: 'Tất cả công việc' }));
  await waitFor(() => expect(request).toHaveBeenCalledWith(expect.stringMatching(/scope=all/)));
  expect(screen.getByText('QA requester')).toBeTruthy();
  expect(screen.getByRole('link', { name: 'QA-SUPER-CASE' })).toBeTruthy();
});
it('claims with the actual authenticated Admin without sending an actor or assignee', async () => {
  render(<AssignedWorkInbox />);
  fireEvent.click(await screen.findByRole('button', { name: 'Xem chi tiết' }));
  fireEvent.click(await screen.findByRole('button', { name: 'Nhận và xử lý bằng quyền Admin' }));
  await waitFor(() => expect(request).toHaveBeenCalledWith('/my-work/18/claim', { version: 1 }));
  await waitFor(() => expect(screen.getByLabelText('Kết quả xác minh và kết luận chuyên môn')).toBeEnabled());
});
it('does not enable the report or offer claim for another performer', async () => {
  foreign = true; work = { ...work, assigned_to: 91, status: 'verifying', needs_claim: false };
  render(<AssignedWorkInbox initialWorkId={18} compact />);
  expect(await screen.findByLabelText('Kết quả xác minh và kết luận chuyên môn')).toBeDisabled();
  expect(screen.queryByRole('button', { name: 'Nhận và xử lý bằng quyền Admin' })).toBeNull();
  expect(screen.getByRole('button', { name: 'Phân công / chuyển giao' })).toBeEnabled();
});
it('transfers only with an explicit reason and current version', async () => {
  foreign = true; work = { ...work, assigned_to: 91, status: 'verifying' };
  render(<AssignedWorkInbox initialWorkId={18} compact />);
  fireEvent.click(await screen.findByRole('button', { name: 'Phân công / chuyển giao' }));
  const dialog = (await screen.findByText('Phân công / chuyển giao công việc',{selector:'.ant-modal-title'})).closest('[role=dialog]') as HTMLElement;
  fireEvent.change(within(dialog).getByLabelText('Lý do chuyển công việc'), { target: { value: 'QA administrative transfer with recorded reason' } });
  fireEvent.click(within(dialog).getByRole('button', { name: 'Xác nhận chuyển công việc' }));
  await waitFor(() => expect(request).toHaveBeenCalledWith('/my-work/18/transfer', { version: 1, assigned_to: 91, transfer_reason: 'QA administrative transfer with recorded reason' }));
});
it('switches QA context inside a work dialog without replacing the actor or losing a report draft', async () => {
  capabilities.qa_enabled = true; own = true; work = { ...work, assigned_to: 90, status: 'verifying' };
  render(<AssignedWorkInbox initialWorkId={18} compact />);
  const input = await screen.findByLabelText('Kết quả xác minh và kết luận chuyên môn');
  fireEvent.change(input, { target: { value: 'QA unsaved professional report' } });
  const dialog = (await screen.findByText('QA buying task',{selector:'.ant-modal-title'})).closest('[role=dialog]') as HTMLElement;
  fireEvent.mouseDown(within(dialog).getByLabelText('Kiểm thử với vai trò'));
  fireEvent.click(await screen.findByText('Kho Việt Nam', { selector: '.ant-select-item-option-content' }));
  await waitFor(() => expect(getQaContext()).toBe('vietnam_warehouse'));
  expect(supportQaHeaders()).toEqual({ 'X-Support-QA-Context': 'vietnam_warehouse' });
  expect(input).toHaveValue('QA unsaved professional report');
  expect(within(dialog).getByText(/Actor #90/)).toBeTruthy();
});
it('does not show QA controls from client storage when the backend disables them', async () => {
  localStorage.setItem('is_super_admin', 'true'); localStorage.setItem('qa_enabled', 'true');
  render(<SupportQaControl />);
  await waitFor(() => expect(request).toHaveBeenCalledWith('/work-context', undefined, { signal: expect.any(AbortSignal) }));
  expect(screen.queryByLabelText('Kiểm thử với vai trò')).toBeNull();
  localStorage.removeItem('is_super_admin'); localStorage.removeItem('qa_enabled');
});
it('keeps Admin all-work global when the QA role changes after a manual department filter', async () => {
  capabilities.qa_enabled = true;
  render(<AssignedWorkInbox standalone />);
  await screen.findByLabelText('Kiểm thử với vai trò');expect(screen.getByRole('tab',{name:'Công việc của tôi'})).toHaveAttribute('aria-selected','true');
  fireEvent.click(screen.getByRole('tab',{name:'Tất cả công việc'}));
  fireEvent.mouseDown(screen.getByLabelText('Lọc bộ phận công việc'));
  fireEvent.click(await screen.findByText('Mua hộ / kinh doanh', { selector: '.ant-select-item-option-content' }));
  fireEvent.mouseDown(screen.getByLabelText('Kiểm thử với vai trò'));
  fireEvent.click((await screen.findAllByText('Kho Việt Nam', { selector: '.ant-select-item-option-content' })).at(-1)!);
  await waitFor(() => expect(request.mock.calls.filter(([p])=>String(p).startsWith('/my-work?')).at(-1)?.[0]).toMatch(/scope=all/));
  await waitFor(() => expect(request.mock.calls.filter(([p])=>String(p).startsWith('/my-work?')).at(-1)?.[0]).not.toContain('department='));
});
it('uses a separate clearly marked QA decision endpoint without an approval identity', async () => {
  capabilities.qa_enabled = true;
  render(<><SupportQaControl /><SupportQaSimulation caseId={7} /></>);
  fireEvent.mouseDown(await screen.findByLabelText('Kiểm thử với vai trò'));
  fireEvent.click(await screen.findByText('Quản lý phê duyệt', { selector: '.ant-select-item-option-content' }));
  await screen.findByText(/Trạng thái thật: verifying/);
  fireEvent.change(screen.getByLabelText('Căn cứ mô phỏng QA'), { target: { value: 'QA simulation only, no real financial approval' } });
  fireEvent.click(screen.getByRole('button', { name: 'Mô phỏng phê duyệt QA' }));
  await waitFor(() => expect(request).toHaveBeenCalledWith('/7/qa-simulation', expect.objectContaining({ decision: 'approve', fingerprint: 'a'.repeat(64) })));
  const call = request.mock.calls.find(([path, body]) => path === '/7/qa-simulation' && body);
  expect(call?.[1]).not.toHaveProperty('actor_user_id'); expect(call?.[1]).not.toHaveProperty('approved_by');
  expect(request.mock.calls.some(([path]) => String(path).includes('/resolution'))).toBe(false);
  expect(screen.getByText('Chỉ ghi sự kiện mô phỏng QA')).toBeTruthy();
});

it('refreshes the QA fingerprint after the actual case or proposal revision changes and preserves the reason', async () => {
  capabilities.qa_enabled = true;
  let fingerprint = 'a'.repeat(64), loads = 0;
  const original = request.getMockImplementation()!;
  request.mockImplementation((path: string, body?: Record<string, unknown>) => {
    if (path === '/7/qa-simulation' && !body) { loads++; return Promise.resolve({ fingerprint, actual_status: 'verifying', stage: null, events: [] }); }
    return original(path, body);
  });
  const view = render(<><SupportQaControl /><SupportQaSimulation caseId={7} revision="1:0" /></>);
  fireEvent.mouseDown(await screen.findByLabelText('Kiểm thử với vai trò'));
  fireEvent.click(await screen.findByText('Quản lý phê duyệt', { selector: '.ant-select-item-option-content' }));
  await screen.findByText(/Trạng thái thật: verifying/);
  fireEvent.change(screen.getByLabelText('Căn cứ mô phỏng QA'), { target: { value: 'QA reason kept after server proposal refresh' } });
  fingerprint = 'b'.repeat(64);
  view.rerender(<><SupportQaControl /><SupportQaSimulation caseId={7} revision="2:1" /></>);
  await waitFor(() => expect(loads).toBeGreaterThanOrEqual(2));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Mô phỏng phê duyệt QA' })).toBeEnabled());
  expect(screen.getByLabelText('Căn cứ mô phỏng QA')).toHaveValue('QA reason kept after server proposal refresh');
  fireEvent.click(screen.getByRole('button', { name: 'Mô phỏng phê duyệt QA' }));
  await waitFor(() => expect(request).toHaveBeenCalledWith('/7/qa-simulation', expect.objectContaining({ decision: 'approve', fingerprint: 'b'.repeat(64) })));
});
