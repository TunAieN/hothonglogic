import { render } from "./renderWithQuery";
import React from 'react';
import { EvidenceXhr } from './evidenceXhr';
import '../../customer-web/node_modules/@testing-library/jest-dom/vitest.js';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, screen, waitFor } from '@testing-library/react';
import { setQaContext } from '../src/pages/support-center/qaContextState';
import { MemoryRouter } from 'react-router';
import { SupportCenterPage } from '../src/pages/support-center';
import { CaseDetail } from '../src/pages/support-center/CaseDetail';
import { RefundPanel } from '../src/pages/support-center/RefundPanel';
import { HandlingPanel } from '../src/pages/support-center/HandlingPanel';
import { GuidancePanel, InvestigationPanel, type Investigation } from '../src/pages/support-center/InvestigationPanel';
import { ProcedurePanel, ProcedureSummary } from '../src/pages/support-center/ProcedurePanel';
import { PublicPlanPanel } from '../src/pages/support-center/PublicPlanPanel';
import { AssignedWorkInbox } from '../src/pages/support-center/AssignedWorkInbox';
import { ActionEvidencePicker } from '../src/pages/support-center/ActionEvidencePicker';
import { RelatedCasesPanel } from '../src/pages/support-center/RelatedCasesPanel';
import { LegacySupportRedirect } from '../src/pages/support-center/LegacySupportRedirect';
import type { CaseDetail as Detail, Workspace } from '../src/pages/support-center/api';
import { SupportApiError } from '../src/pages/support-center/api';

vi.mock('@refinedev/core', async original => ({ ...await original<typeof import('@refinedev/core')>(), useGetIdentity: () => ({ data: { id: 10 } }) }));
const request = vi.hoisted(() => vi.fn());
const moduleCall = vi.hoisted(() => vi.fn());
const navigate = vi.hoisted(() => vi.fn());
const routeLocation = vi.hoisted(() => ({ search: '?case=7', hash: '#detail' }));
vi.mock('../src/pages/support-center/moduleApi', async original => ({ ...await original<typeof import('../src/pages/support-center/moduleApi')>(), moduleRequest: moduleCall }));
vi.mock('react-router', () => ({ useNavigate: () => navigate, useLocation: () => routeLocation, MemoryRouter: ({ children }: { children: React.ReactNode }) => <>{children}</>, Link: ({ to, children }: { to: string; children: React.ReactNode }) => <a href={to}>{children}</a> }));
vi.mock('../src/providers/graphqlClient', () => ({ BACKEND_API_URL: 'http://api.example.test', getGraphqlAuthHeaders: () => ({}) }));
vi.mock('../src/pages/support-center/api', async original => ({ ...await original<typeof import('../src/pages/support-center/api')>(), caseRequest: request }));
const detail: Detail = { id: 7, code: 'YC-QA-7', type: 'support', category: 'order', title: 'Tra cứu tiến độ đơn hàng', description: 'Khách cần kiểm tra tiến độ.', status: 'verifying', priority: 'normal', department: 'customer_service', version: 3, created_at: '2026-12-02T05:00:00Z', updated_at: '2026-12-02T06:00:00Z', customer: { id: 4, name: 'Khách kiểm thử' }, order: { id: 8, order_code: 'QA-8' }, transitions: ['waiting_customer', 'resolved'], assignees: [], messages: [], attachments: [], actions: [], refunds: [], transactions: [] };
const workspace: Workspace = { data: [detail], stats: { open: 12, verifying: 4, pending_approval: 2, overdue: 1 }, permissions: ['read', 'support.read', 'update'], orders: [], meta: { total: 1, last_page: 1, current_page: 1 } };
beforeEach(() => {
  window.history.replaceState(null, '', '/');
  EvidenceXhr.fail=false;EvidenceXhr.instances=[];vi.stubGlobal('XMLHttpRequest',EvidenceXhr);URL.createObjectURL=vi.fn(()=> 'blob:QA');URL.revokeObjectURL=vi.fn();
  request.mockReset(); request.mockImplementation(path => Promise.resolve(path.startsWith('/7') ? { case: detail } : workspace));
  moduleCall.mockReset(); moduleCall.mockImplementation((_module, path) => Promise.resolve(path.startsWith('/7') ? { case: detail } : workspace)); navigate.mockReset();
  Object.defineProperty(window, 'matchMedia', { writable: true, value: vi.fn().mockImplementation(() => ({ matches: false, addListener: vi.fn(), removeListener: vi.fn(), addEventListener: vi.fn(), removeEventListener: vi.fn(), dispatchEvent: vi.fn() })) });
  global.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
});
afterEach(cleanup);

describe('Support center administration', () => {
  it('keeps the same unsent reply mounted while the QA context reloads the case', async () => {
    render(<SupportCenterPage module="customer" />);
    fireEvent.click(await screen.findByRole('button', { name: detail.code }));
    fireEvent.click(await screen.findByRole('tab', { name: /Trao đổi/ }));
    const input = screen.getByLabelText('Nội dung phản hồi');
    fireEvent.change(input, { target: { value: 'QA draft across context refresh' } });
    const previous = moduleCall.mock.calls.length;
    await act(async () => { setQaContext('sales'); });
    await waitFor(() => expect(moduleCall.mock.calls.length).toBeGreaterThan(previous));
    expect(screen.getByLabelText('Nội dung phản hồi')).toBe(input);
    expect(input).toHaveValue('QA draft across context refresh');
    await act(async () => { setQaContext(''); });
  });
  it('reloads the latest case after a conflict without remounting the unsent reply draft', async () => {
    let version = detail.version;
    moduleCall.mockImplementation((_module, path) => Promise.resolve(path.startsWith('/7') ? { case: { ...detail, version } } : workspace));
    request.mockImplementation(path => path === '/7/messages' ? Promise.reject(new SupportApiError('QA conflict', 409)) : Promise.resolve(workspace));
    render(<SupportCenterPage module="customer" />);
    fireEvent.click(await screen.findByRole('button', { name: detail.code }));
    fireEvent.click(await screen.findByRole('tab', { name: /Trao đổi/ }));
    fireEvent.change(screen.getByLabelText('Nội dung phản hồi'), { target: { value: 'QA unsent draft after conflict' } });
    fireEvent.click(screen.getByRole('button', { name: 'Gửi phản hồi' }));
    const reload = await screen.findByRole('button', { name: 'Tải lại hồ sơ, giữ bản nháp' });
    await waitFor(() => expect(reload).toBeEnabled());
    version++;
    fireEvent.click(reload);
    await waitFor(() => expect(screen.queryByText(/QA conflict/)).toBeNull());
    expect(screen.getByLabelText('Nội dung phản hồi')).toHaveValue('QA unsent draft after conflict');
    expect(moduleCall).toHaveBeenLastCalledWith('customer', '/7');
  });
  it('loads the compact customer workspace and keeps reply attachments inline alongside the evidence tab', async () => {
    render(<SupportCenterPage module="customer" />);
    await screen.findByRole('heading', { name: 'Hỗ trợ khách hàng' });
    await waitFor(() => expect(moduleCall).toHaveBeenCalledWith('customer', expect.stringContaining('?'), undefined, { signal: expect.any(AbortSignal) }));
    expect(screen.getByText('Chờ phản hồi')).toBeTruthy();
    fireEvent.click(await screen.findByRole('button', { name: detail.code }));
    await screen.findByRole('tab', { name: 'Tổng quan' });
    expect(screen.getByRole('tab', { name: /Tài liệu & chứng cứ/ })).toBeTruthy();
    fireEvent.click(screen.getByRole('tab', { name: /Trao đổi/ }));
    expect(await screen.findByLabelText('Tải Tài liệu đính kèm phản hồi')).toBeTruthy();
    expect(screen.queryByText('Đính kèm tại tab Bằng chứng')).toBeNull();
  });
  it('loads incidents independently with investigation and partner counters', async () => {
    const incident = { ...detail, module: 'incidents', type: 'cn_warehouse', title: 'Nhãn kiện chưa khớp', department: 'china_warehouse', source_label: 'TRACK-QA' };
    moduleCall.mockImplementation((_module, path) => Promise.resolve(path.startsWith('/7') ? { case: incident } : { ...workspace, data: [incident] }));
    render(<SupportCenterPage module="incidents" />);
    await screen.findByRole('heading', { name: 'Xử lý sự cố' });
    await waitFor(() => expect(moduleCall).toHaveBeenCalledWith('incidents', expect.stringContaining('?'), undefined, { signal: expect.any(AbortSignal) }));
    expect(screen.getByText('Chờ đối tác')).toBeTruthy(); expect(screen.getByText('Tổng sự cố')).toBeTruthy();
    fireEvent.click(await screen.findByRole('button', { name: detail.code }));
    expect(await screen.findByRole('tab', { name: 'Điều tra & phân công' })).toBeTruthy();
    expect(screen.getByRole('tab', { name: 'Sự cố & nguồn' })).toBeTruthy();
  });
  it('shows investigation results and links to the separate incident without closing support', () => {
    const linked = { ...detail, id: 8, code: 'SC-QA', module: 'incidents' as const, url: '/incident-management?case=8', result: 'Kho xác minh đã tìm thấy kiện', work_items: [] };
    render(<RelatedCasesPanel value={{ ...detail, module: 'customer', related_cases: [linked] }} busy={false} run={vi.fn()} permissions={['read']} />);
    expect(screen.getByRole('link', { name: /SC-QA/ })).toHaveAttribute('href', '/incident-management?case=8');
    expect(screen.getByText(/Kho xác minh đã tìm thấy kiện/)).toBeTruthy(); expect(request).not.toHaveBeenCalled();
  });
  it('resolves old deep links to the proper module while preserving query and hash', async () => {
    request.mockResolvedValue({ case: { ...detail, module: 'incidents', type: 'cn_warehouse' } });
    render(<LegacySupportRedirect />);
    await waitFor(() => expect(navigate).toHaveBeenCalledWith('/incident-management?case=7#detail', { replace: true }));
  });
  const investigation: Investigation = {
    observed_at: '2026-12-05T06:00:00Z', conflicts: ['Đơn và tracking cần đối chiếu'], finance: null,
    items: [], purchases: [], cn_packages: [], vn_packages: [], receipts: [], deliveries: [], source_evidence: [], related_cases: [], candidates: [],
    trackings: [31, 32].map(id => ({ id, tracking_number: `TRACK-${id}`, carrier: 'QA Carrier', status: 'received', items: [], source: { table: 'order_trackings', id, url: '/orders/show/8', verification: 'source_record' } })),
    guidance: { stage: 'international', certainty: 'needs_verification', severity: 'high', plan: 'investigate', reason: 'Có mốc xuất quốc tế, cần xác minh với shop.', met: ['Có lô nguồn'], missing: ['Cần bằng chứng shop'], departments: ['sales'], workflow_step: 1, waiting_for: [], evidence_needed: ['Ảnh nhãn'], suggested_work: [{ kind: 'shop_verification', department: 'sales', title: 'Xác minh shop đồng ý hủy' }], allowed_actions: [{ key: 'create_work', label: 'Giao việc', reason: 'Cần xác minh' }], blocked_actions: [{ key: 'cancel_order', label: 'Hủy đơn', reason: 'Đang quốc tế' }] },
  };
  it('keeps source detail compact and opens actual multiple trackings in a detail modal', async () => {
    request.mockResolvedValue({ case: { ...detail, investigation } });
    render(<InvestigationPanel value={{ ...detail, investigation }} />);
    expect(screen.getByText('Dữ liệu cần đối chiếu')).toBeTruthy();
    expect(screen.queryByText(/TRACK-31/)).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Chi tiết vận đơn và kiện hàng' }));
    await screen.findByText(/TRACK-31/); expect(screen.getByText(/TRACK-32/)).toBeTruthy();
    expect(screen.getByRole('link', { name: /Nguồn order_trackings #31/ })).toHaveAttribute('href', '/orders/show/8');
    expect(screen.queryByText('0 ₫')).toBeNull(); expect(request).toHaveBeenCalledWith('/7');
  });
  it('offers a relevant verification action and does not execute cancellation or money', () => {
    const onWork = vi.fn();
    render(<GuidancePanel value={{ ...detail, investigation }} onAction={vi.fn()} onWork={onWork} />);
    fireEvent.click(screen.getByRole('button', { name: 'Giao việc xác minh với shop' }));
    expect(onWork).toHaveBeenCalledWith(expect.objectContaining({ kind: 'shop_verification', department: 'sales' }));
    expect(screen.queryByRole('button', { name: 'Phê duyệt hoàn tiền' })).toBeNull(); expect(request).not.toHaveBeenCalled();
  });
  it('identifies the next department and keeps future forms disabled', () => {
    const steps = [
      {key:'intake',title:'CSKH tiếp nhận',department:'customer_service',done:true,unlocked:true,can_act:false},
      {key:'warehouse_check',title:'Kho VN xác minh vị trí và giữ kiện',department:'vietnam_warehouse',kind:'warehouse_verification',done:false,unlocked:true,can_act:true},
      {key:'shop_check',title:'Mua hàng xác minh với shop',department:'sales',kind:'shop_verification',done:false,unlocked:false,can_act:false},
      {key:'proposal',title:'CSKH tổng hợp phương án',department:'customer_service',done:false,unlocked:false,can_act:false},
    ].map(s=>({...s,instruction:'Thực hiện tại nguồn đúng bộ phận.',evidence:'Biên bản nguồn',completion:'Kết quả có chứng cứ',work:[]}));
    const value = {...detail,investigation:{...investigation,procedure:{key:'cancel_vietnam_warehouse',title:'Hủy / trả đơn tại VN',current:'warehouse_check',steps,manager:{id:10,name:'CSKH Mai'},intake_owner:'CSKH',can_manage:true,verification_complete:false,closed:false}}};
    render(<><ProcedureSummary value={value} onOpen={vi.fn()} /><ProcedurePanel value={value} permissions={['update','assign']} busy={false} run={vi.fn()} intake={<p>Tiếp nhận</p>} conclusion={<p>Kết luận</p>} onFinance={vi.fn()} onMessages={vi.fn()} /></>);
    expect(screen.getByText(/CSKH quản lý: CSKH Mai/)).toBeTruthy();
    expect(screen.queryByRole('button',{name:'Lưu đề xuất để trình duyệt'})).toBeNull();
    fireEvent.click(screen.getByRole('button',{name:/Mua hàng xác minh với shop/}));
    expect(screen.getByRole('textbox',{name:'Công việc cụ thể'})).toBeDisabled();
    expect(request).not.toHaveBeenCalled();
  });
  it('uploads action evidence inline and reuses the returned attachment without navigating tabs', async () => {
    request.mockResolvedValue({attachments:[{id:90,name:'inspection.png',mime:'image/png',size:4,internal:true}]});
    const changed=vi.fn();
    render(<ActionEvidencePicker caseValue={detail} busy={false} run={async work=>{await work();}} onChange={changed} label="Chứng cứ kiểm kho" />);
    fireEvent.change(screen.getByLabelText('Tải Chứng cứ kiểm kho'),{target:{files:[new File(['qa'],'inspection.png',{type:'image/png'})]}});
    expect(changed).not.toHaveBeenCalled();expect(screen.getByText('Đã chọn — Chưa tải lên')).toBeTruthy();
    fireEvent.click(screen.getByRole('button',{name:'Tải và lưu chứng cứ'}));
    await waitFor(()=>expect(changed).toHaveBeenCalledWith(90));
    expect(EvidenceXhr.instances[0].url).toBe('http://api.example.test/api/support-cases/7/attachments');
    const data=EvidenceXhr.instances[0].body!;
    expect(data.get('internal')).toBe('1');
  });
  it('prefills source-derived work as an editable draft without creating it automatically', async () => {
    render(<HandlingPanel value={detail} permissions={['update']} busy={false} run={vi.fn()} workSuggestion={investigation.guidance.suggested_work[0]} />);
    await waitFor(() => expect(screen.getByLabelText('Nội dung cần thực hiện')).toHaveValue('Xác minh shop đồng ý hủy'));
    expect(request).not.toHaveBeenCalled();
  });
  it('executes an approved wallet refund without asking for a bank receipt', async () => {
    render(<RefundPanel value={{ ...detail, refunds: [{ id: 2, status: 'approved', amount_vnd: 400000, deduction_vnd: 100000, reason: 'Hoàn số dư đã duyệt', payment_transaction_id: 31, proposed_by: 3, approved_by: 4, settlement_method: 'wallet' }] }} permissions={['refund.execute']} actorId={10} busy={false} run={async work => { await work(); }} />);
    expect(screen.queryByLabelText('Mã chứng từ hoàn tiền')).toBeNull();
    fireEvent.change(screen.getByLabelText('Ghi chú đề xuất 2'), { target: { value: 'Đã kiểm tra phê duyệt và số tiền hoàn' } });
    fireEvent.click(screen.getByRole('button', { name: 'Hoàn vào số dư khách hàng', exact: true }));
    await waitFor(() => expect(request).toHaveBeenCalledWith('/7/refunds/2', expect.objectContaining({ action: 'execute' })));
  });

  it('shows settled ledger references and cannot execute the same refund again', () => {
    render(<RefundPanel value={{ ...detail, refunds: [{ id: 2, status: 'executed', amount_vnd: 400000, deduction_vnd: 100000, reason: 'Hoàn số dư đã duyệt', payment_transaction_id: 31, proposed_by: 3, approved_by: 4, executed_by: 10, settlement_method: 'wallet', credited_ledger_id: 99, payment_reference: 'VT-RF-2', settlement_snapshot: { balance_before_vnd: 50000, balance_after_vnd: 450000 } }] }} permissions={['refund.execute']} actorId={10} busy={false} run={vi.fn()} />);
    expect(screen.queryByRole('button', { name: 'Hoàn vào số dư khách hàng' })).toBeNull();
    expect(screen.getByText(/VT-RF-2/)).toBeTruthy();
    expect(screen.getByText(/50.000 ₫ → 450.000 ₫/)).toBeTruthy();
  });

  it('uses unique field IDs and tracks unsaved work item edits', async () => {
    const dirty = vi.fn();
    const view = render(<HandlingPanel value={{ ...detail, work_items: [{ id: 5, version: 1, title: 'Đối chiếu thiếu hàng', kind: 'missing_items', status: 'pending', required: true, department: 'vietnam_warehouse' }] }} permissions={['update', 'assign']} busy={false} run={vi.fn()} onDirtyChange={dirty} />);
    const ids = [...view.container.querySelectorAll('[id]')].map(node => node.id);
    expect(new Set(ids).size).toBe(ids.length);
    fireEvent.change(screen.getByLabelText('Nội dung cần thực hiện'), { target: { value: 'Tra soát với đối tác vận chuyển' } });
    await waitFor(() => expect(dirty).toHaveBeenLastCalledWith(true));
  });

  it('shows all six tabs read-only without performing any mutation', async () => {
    render(<CaseDetail value={{ ...detail, status: 'closed', transitions: [] }} permissions={['read']} busy={false} run={vi.fn()} />);
    expect(screen.getAllByRole('tab')).toHaveLength(6);
    for (const label of ['Trao đổi (0)', 'Bằng chứng (0)', 'Lịch sử', 'Phân công & xử lý', 'Phê duyệt & tài chính']) fireEvent.click(screen.getByRole('tab', { name: label }));
    expect(screen.queryByRole('button', { name: 'Gửi đề xuất' })).toBeNull(); expect(request).not.toHaveBeenCalled();
  });

  it('retains drafts across tabs and reports dirty state to the modal', async () => {
    const dirty = vi.fn();
    render(<CaseDetail value={detail} permissions={['update', 'refund.propose']} busy={false} run={vi.fn()} onDirtyChange={dirty} />);
    fireEvent.click(screen.getByRole('tab', { name: 'Trao đổi (0)' })); fireEvent.change(screen.getByLabelText('Nội dung phản hồi'), { target: { value: 'Bản nháp chưa gửi' } });
    fireEvent.click(screen.getByRole('tab', { name: 'Phân công & xử lý' })); fireEvent.change(screen.getByLabelText('Phương án / kết quả xử lý (khách hàng có thể xem)'), { target: { value: 'Xác minh tại kho' } });
    fireEvent.click(screen.getByRole('tab', { name: 'Phê duyệt & tài chính' })); fireEvent.change(screen.getByLabelText('Lý do, căn cứ mức hoàn và khấu trừ'), { target: { value: 'Chờ kế toán kiểm tra chứng từ' } });
    fireEvent.click(screen.getByRole('tab', { name: 'Trao đổi (0)' })); expect(screen.getByLabelText('Nội dung phản hồi')).toHaveValue('Bản nháp chưa gửi');
    fireEvent.click(screen.getByRole('tab', { name: 'Phân công & xử lý' })); expect(screen.getByLabelText('Phương án / kết quả xử lý (khách hàng có thể xem)')).toHaveValue('Xác minh tại kho');
    fireEvent.click(screen.getByRole('tab', { name: 'Phê duyệt & tài chính' })); expect(screen.getByLabelText('Lý do, căn cứ mức hoàn và khấu trừ')).toHaveValue('Chờ kế toán kiểm tra chứng từ');
    await waitFor(() => expect(dirty).toHaveBeenLastCalledWith(true)); expect(request).not.toHaveBeenCalled();
  });

  it('warns before discarding modal drafts and allows continuing to edit', async () => {
    render(<SupportCenterPage />); await screen.findByText('12'); fireEvent.click(screen.getAllByText('YC-QA-7')[0]);
    fireEvent.click(await screen.findByRole('tab', { name: 'Trao đổi (0)' })); fireEvent.change(screen.getByLabelText('Nội dung phản hồi'), { target: { value: 'Không bỏ bản nháp' } });
    await waitFor(() => expect(screen.getByText('Có nội dung chưa lưu')).toBeTruthy()); fireEvent.click(screen.getByRole('button', { name: 'Đóng', exact: true }));
    await screen.findAllByText('Bỏ nội dung chưa lưu?'); fireEvent.click(screen.getByRole('button', { name: 'Tiếp tục chỉnh sửa' }));
    expect(screen.getByLabelText('Nội dung phản hồi')).toHaveValue('Không bỏ bản nháp'); expect(request.mock.calls.filter(call => call[1])).toHaveLength(0);
  });

  it('validates upload and keeps selected files after a failed upload', async () => {
    const run = vi.fn(async work => { try { await work(); } catch { /* page presents the API error */ } });
    render(<CaseDetail value={detail} permissions={['update']} busy={false} run={run} />);
    fireEvent.click(screen.getByRole('tab', { name: 'Bằng chứng (0)' }));
    fireEvent.change(screen.getByLabelText('Chọn bằng chứng'), { target: { files: [new File(['bad'], 'video.mp4', { type: 'video/mp4' })] } });
    fireEvent.click(screen.getByRole('button',{name:'Tải và lưu chứng cứ'}));
    expect(await screen.findByText('Tối đa 5 ảnh/PDF, mỗi tệp không quá 5 MB.')).toBeTruthy();expect(EvidenceXhr.instances).toHaveLength(0);
    fireEvent.click(screen.getByRole('button',{name:'Bỏ file'}));
    fireEvent.change(screen.getByLabelText('Chọn bằng chứng'), { target: { files: [new File(['%PDF'], 'proof.pdf', { type: 'application/pdf' })] } });
    EvidenceXhr.fail=true;fireEvent.click(screen.getByRole('button',{name:'Tải và lưu chứng cứ'}));
    await screen.findByText('QA upload failed');expect(screen.getByText('proof.pdf · 1 KB')).toBeTruthy();
    EvidenceXhr.fail=false;fireEvent.click(screen.getByRole('button',{name:'Thử lại tải / lưu liên kết'}));
    await screen.findByText('Đã lưu vào hồ sơ; chọn Lưu phương án để gắn quyết định');expect(EvidenceXhr.instances).toHaveLength(2);
  });

  it.each([
    ['reviewed', 'approve', 'Phê duyệt', { proposed_by: 10 }],
    ['approved', 'execute', 'Ghi nhận hoàn thủ công', { approved_by: 10 }],
    ['executed', 'reconcile', 'Xác nhận đối soát', { executed_by: 10 }],
  ])('hides forbidden same-person refund action %s', (status, action, label, actors) => {
    const refund = { id: 2, status, amount_vnd: 100, deduction_vnd: 0, reason: 'QA refund', payment_transaction_id: 1, proposed_by: 2, ...actors };
    render(<RefundPanel value={{ ...detail, refunds: [refund] }} permissions={[`refund.${action}`]} actorId={10} busy={false} run={vi.fn()} />);
    expect(screen.queryByRole('button', { name: label })).toBeNull(); expect(screen.getByText('Bước này cần người xử lý độc lập theo quy tắc tách người.')).toBeTruthy(); expect(request).not.toHaveBeenCalled();
  });

  it('keeps existing refund action payload for an independent approver', async () => {
    const run = vi.fn(async work => { await work(); });
    render(<RefundPanel value={{ ...detail, refunds: [{ id: 2, status: 'reviewed', amount_vnd: 100, deduction_vnd: 0, reason: 'QA refund', payment_transaction_id: 1, proposed_by: 2 }] }} permissions={['refund.approve']} actorId={10} busy={false} run={run} />);
    fireEvent.change(screen.getByLabelText('Ghi chú đề xuất 2'), { target: { value: 'Đã kiểm tra đầy đủ căn cứ' } }); fireEvent.click(screen.getByRole('button', { name: 'Phê duyệt', exact: true }));
    await waitFor(() => expect(request).toHaveBeenCalledWith('/7/refunds/2', expect.objectContaining({ action: 'approve', note: 'Đã kiểm tra đầy đủ căn cứ' })));
  });

  it('submits proposal numeric VND values with the existing idempotency payload', async () => {
    const run = vi.fn(async work => { await work(); });
    render(<RefundPanel value={{ ...detail, transactions: [{ id: 31, transaction_code: 'QA-RECEIPT', amount: '1000000', payment_method: 'cash', available_vnd: 700000, refunded_vnd: 100000, reserved_vnd: 200000 }] }} permissions={['refund.propose']} actorId={10} busy={false} run={run} />);
    fireEvent.mouseDown(screen.getByLabelText('Giao dịch thu làm căn cứ')); fireEvent.click(await screen.findByText('QA-RECEIPT · Thu 1.000.000 ₫ · cash'));
    fireEvent.change(screen.getByLabelText('Số tiền đề xuất hoàn (VND)'), { target: { value: '200000' } });
    fireEvent.change(screen.getByLabelText('Khấu trừ có căn cứ (VND)'), { target: { value: '10000' } });
    fireEvent.change(screen.getByLabelText('Lý do, căn cứ mức hoàn và khấu trừ'), { target: { value: 'QA chỉ kiểm thử hợp đồng API hiện tại.' } });
    fireEvent.click(screen.getByRole('button', { name: 'Gửi đề xuất' }));
    await waitFor(() => expect(request).toHaveBeenCalledWith('/7/refunds', expect.objectContaining({ payment_transaction_id: 31, amount_vnd: 200000, deduction_vnd: 10000, idempotency_key: expect.any(String) })));
  });

  it('renders server totals and opens a case rather than using demo records', async () => {
    render(<MemoryRouter><SupportCenterPage /></MemoryRouter>);
    await screen.findByText('12');
    expect(screen.queryByText('Nguyễn Minh Anh')).toBeNull();
    fireEvent.click(screen.getAllByText('YC-QA-7')[0]);
    await screen.findByRole('tab', { name: 'Thông tin & liên kết' });
    expect(request).toHaveBeenCalledWith('/7', undefined, { signal: expect.any(AbortSignal) });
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


describe('Customer support public plans and delegated work', () => {
  it('publishes explicit public text with optimistic version and a stable request key', async () => {
    request.mockResolvedValue({ ok: true });
    const onDirty = vi.fn();
    const value = { ...detail, investigation: { procedure: { can_manage: true } } } as Detail;
    render(<PublicPlanPanel value={value} busy={false} permissions={['update']} onDirtyChange={onDirty} run={async work => { await work(); }} />);
    fireEvent.click(screen.getByRole('button', { name: 'Soạn phương án gửi khách' }));
    fireEvent.change(screen.getByLabelText('Nội dung phương án công khai'), { target: { value: 'Phương án công khai đã kiểm tra và có điều kiện rõ ràng.' } });
    fireEvent.click(screen.getByRole('button', { name: 'Gửi phương án cho khách' }));
    await waitFor(() => expect(request).toHaveBeenCalledWith('/7/publish-plan', expect.objectContaining({ version: 3, summary: 'Phương án công khai đã kiểm tra và có điều kiện rõ ràng.', requires_acceptance: false, idempotency_key: expect.any(String) })));
    expect(onDirty).toHaveBeenLastCalledWith(false);
  });
  it('keeps public plans read only for a specialist outside case management', () => {
    render(<PublicPlanPanel value={{ ...detail, public_plan: { id: 31, summary: 'Phương án đang chờ khách đồng ý', state: 'waiting', requires_acceptance: true, approved_refund_vnd: 0, deduction_vnd: 0, published_at: '' } }} busy={false} permissions={['update']} run={async () => {}} />);
    expect(screen.getByText('Phương án đang chờ khách đồng ý')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Gửi phương án cho khách' })).not.toBeInTheDocument();
  });
  it('surfaces a delegated inbox API failure without claiming success', async () => {
    request.mockRejectedValue(new Error('Không có quyền nhận việc bộ phận này.'));
    render(<AssignedWorkInbox />);
    await screen.findByText('Không có quyền nhận việc bộ phận này.');
    expect(screen.queryByRole('button', { name: 'Nhận công việc' })).not.toBeInTheDocument();
  });
});
