import { render } from "./renderWithQuery";
import React from 'react';
import { Modal } from 'antd';
import { EvidenceGallery, EvidenceUpload } from '../src/pages/support-center/EvidenceGallery';
import { ProposalWorkspace } from '../src/pages/support-center/ProposalWorkspace';
import { EvidenceXhr } from './evidenceXhr';
import '../../customer-web/node_modules/@testing-library/jest-dom/vitest.js';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react';
import { CaseDetail } from '../src/pages/support-center/CaseDetail';
import { currentCustomerStep, stepState } from '../src/pages/support-center/customerWorkflow';
import { trapCustomerModalTab } from '../src/pages/support-center/customerModalFocus';
import { SupportCaseHeader } from '../src/pages/support-center/SupportCaseHeader';
import type { CaseDetail as Detail } from '../src/pages/support-center/api';
import type { Investigation, Procedure, ProcedureStep } from '../src/pages/support-center/InvestigationPanel';

const request = vi.hoisted(() => vi.fn());
vi.mock('../src/pages/support-center/api', async original => ({ ...await original<typeof import('../src/pages/support-center/api')>(), caseRequest: request }));
vi.mock('../src/providers/graphqlClient', () => ({ BACKEND_API_URL: 'http://api.example.test', getGraphqlAuthHeaders: () => ({}) }));
vi.mock('react-router', () => ({ Link: ({ to, children }: { to: string; children: React.ReactNode }) => <a href={to}>{children}</a> }));
beforeEach(() => {
  window.history.replaceState(null, '', '/');
  vi.resetAllMocks();request.mockResolvedValue({actor_user_id:10,is_super_admin:false,can_manage_all:false,can_assign:false,qa_enabled:false,contexts:{}});
  Object.defineProperty(window, 'matchMedia', { writable: true, value: vi.fn(() => ({ matches: false, addListener: vi.fn(), removeListener: vi.fn(), addEventListener: vi.fn(), removeEventListener: vi.fn() })) });
  global.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
});
afterEach(cleanup);
function step(key: string, done = false, unlocked = false): ProcedureStep { return { key, title: key === 'intake' ? 'CSKH tiếp nhận' : key === 'conclusion' ? 'CSKH kết luận' : key === 'shop' ? 'Mua hàng xác minh shop' : 'Kho VN xác minh', department: key === 'shop' ? 'sales' : 'customer_service', kind: key === 'shop' ? 'shop_verification' : undefined, instruction: 'Đối chiếu theo dữ liệu nguồn.', evidence: 'Chứng cứ phù hợp', completion: 'Đủ kết quả đã xác minh', done, unlocked, can_act: unlocked && !done, work: [] }; }
function procedure(steps = [step('intake', false, true), step('shop'), step('conclusion')], current = 'intake'): Procedure { return { key: 'qa', title: 'Quy trình từ API', steps, current, can_manage: true, closed: false, intake_owner: 'CSKH', verification_complete: false }; }
function detail(p = procedure()): Detail {
  return { capabilities: {can_claim:true,can_coordinate:false}, id: 17, code: 'QA-UI-17', title: 'QA kiểm tra bố cục thật', description: 'QA customer request for verification.', type: 'support', category: 'consultation', group: 'consultation', group_label: 'Tư vấn', module: 'customer', status: 'open', priority: 'normal', department: 'customer_service', version: 1, created_at: '2026-12-05T00:00:00Z', updated_at: '2026-12-05T00:00:00Z', customer: { id: 5, name: 'QA customer' }, order: { id: 8, order_code: 'QA-ORDER-8', status: 'pending' }, transitions: ['verifying', 'rejected'], attachments: [], messages: [], actions: [], refunds: [], transactions: [], work_items: [], assignees: [{ id: 10, name: 'QA CSKH', department: 'customer_service', can_manage_case: true }], investigation: { procedure: p, guidance: { stage: 'submitted', reason: 'Source evidence required', certainty: 'needs_verification', waiting_for: [] }, source_evidence: [], conflicts: [], items: [], purchases: [], trackings: [], cn_packages: [], vn_packages: [], receipts: [], deliveries: [], related_cases: [], candidates: [], observed_at: '2026-12-05T00:00:00Z' } as unknown as Investigation };
}
const renderCase = (c = detail(), run: (work: () => Promise<unknown>) => Promise<void> = async work => { await work(); }) => render(<CaseDetail value={c} module="customer" permissions={['read', 'update', 'assign', 'support.read']} actorId={10} busy={false} run={run} />);

it('keeps secondary dialogs out of the keyboard stack until opened', async()=>{
 render(<Modal open footer={null}><CaseDetail value={detail()} module="customer" permissions={['read','update']} actorId={10} busy={false} run={async work=>{await work();}} /></Modal>);
 await screen.findByRole('dialog');expect(screen.getAllByRole('dialog',{hidden:true})).toHaveLength(1);
});
it('wraps modal Tab both ways without including disabled or hidden actions',()=>{
 render(<div className="csr-secondary"><button>First</button><button disabled>Disabled</button><div hidden><button>Hidden</button></div><button>Last</button></div>);
 const first=screen.getByRole('button',{name:'First'}),last=screen.getByRole('button',{name:'Last'});
 for(const e of [first,last])vi.spyOn(e,'getClientRects').mockReturnValue([{width:80,height:32}] as unknown as DOMRectList);
 last.focus();const forward=new KeyboardEvent('keydown',{key:'Tab',cancelable:true});trapCustomerModalTab(forward);expect(first).toHaveFocus();expect(forward.defaultPrevented).toBe(true);
 trapCustomerModalTab(new KeyboardEvent('keydown',{key:'Tab',shiftKey:true,cancelable:true}));expect(last).toHaveFocus();
});
it('recovers Tab inside the top support modal when a collapsed tabs menu released focus to body',()=>{
 render(<div role="dialog" className="csr-shell"><button>Recover first</button><button>Recover last</button></div>);
 const dialog=screen.getByRole('dialog'),first=screen.getByRole('button',{name:'Recover first'}),last=screen.getByRole('button',{name:'Recover last'});
 for(const e of [dialog,first,last])vi.spyOn(e,'getClientRects').mockReturnValue([{width:80,height:32}] as unknown as DOMRectList);
 (document.activeElement as HTMLElement)?.blur();expect(document.body).toHaveFocus();
 const event=new KeyboardEvent('keydown',{key:'Tab',cancelable:true});trapCustomerModalTab(event);expect(first).toHaveFocus();expect(event.defaultPrevented).toBe(true);
});
it('does not recover focus into a support modal behind another confirmation dialog',()=>{
 render(<><div role="dialog" className="csr-shell"><button>Behind</button></div><div role="dialog"><button>Confirmation</button></div></>);
 for(const e of screen.getAllByRole('dialog'))vi.spyOn(e,'getClientRects').mockReturnValue([{width:80,height:32}] as unknown as DOMRectList);
 (document.activeElement as HTMLElement)?.blur();const event=new KeyboardEvent('keydown',{key:'Tab',cancelable:true});trapCustomerModalTab(event);expect(event.defaultPrevented).toBe(false);
});
it('opens a new overview with no intake dropdown and no numbered workflow',()=>{
 renderCase();expect(screen.getByText('Nội dung yêu cầu')).toBeVisible();expect(screen.getByRole('button',{name:'Tiếp nhận và xử lý'})).toBeEnabled();
 expect(screen.queryByLabelText('CSKH quản lý hồ sơ')).not.toBeInTheDocument();expect(screen.queryByText(/BƯỚC \d/)).not.toBeInTheDocument();expect(screen.queryByText('BƯỚC ĐÃ HOÀN THÀNH')).not.toBeInTheDocument();
});
it('claims from the authenticated endpoint without sending an assignee',async()=>{
 request.mockResolvedValue({ok:true});renderCase();fireEvent.click(screen.getByRole('button',{name:'Tiếp nhận và xử lý'}));
 await waitFor(()=>expect(request).toHaveBeenCalledWith('/17/claim',{version:1}));
});
it('does not offer self claim when the backend denies the capability',()=>{
 const c=detail();c.capabilities={can_claim:false,can_coordinate:false};renderCase(c);expect(screen.queryByRole('button',{name:'Tiếp nhận và xử lý'})).not.toBeInTheDocument();
});
it('does not confuse a missing identity and a missing owner with the current handler',()=>{
 const c=detail();c.capabilities={can_claim:false,can_coordinate:false};
 render(<SupportCaseHeader value={c} expanded={false} onExpand={()=>{}} />);
 expect(screen.getByText(/CSKH: Chưa tiếp nhận/)).not.toHaveTextContent('(Bạn)');cleanup();
 render(<CaseDetail value={c} module="customer" permissions={['read','update']} busy={false} run={async work=>{await work();}} />);
 expect(screen.queryByRole('button',{name:'Tiếp tục xử lý'})).not.toBeInTheDocument();
 expect(screen.getByRole('button',{name:'Xem công việc'})).toBeInTheDocument();
});
it('does not claim merely by viewing or opening handling',()=>{
 renderCase();fireEvent.click(screen.getByRole('tab',{name:'Xử lý yêu cầu'}));expect(screen.getByRole('navigation',{name:'Công việc và tiến độ hồ sơ'})).toBeVisible();expect(request.mock.calls.every(([,body])=>body===undefined)).toBe(true);
});
it('preserves public reply drafts across tabs and source dialogs',async()=>{
 renderCase();fireEvent.click(screen.getByRole('tab',{name:'Trao đổi (0)'}));fireEvent.change(screen.getByLabelText('Nội dung phản hồi'),{target:{value:'QA unsent response'}});
 fireEvent.click(screen.getByRole('tab',{name:'Tổng quan'}));fireEvent.click(within(document.querySelector('.csf-overview .csr-source') as HTMLElement).getAllByRole('button',{name:'Chi tiết'})[0]);
 await screen.findByRole('dialog');fireEvent.click(screen.getByRole('button',{name:'Quay lại hồ sơ'}));fireEvent.click(screen.getByRole('tab',{name:'Trao đổi (0)'}));expect(screen.getByLabelText('Nội dung phản hồi')).toHaveValue('QA unsent response');expect(request.mock.calls.every(([,body])=>body===undefined)).toBe(true);
});
it('publishes public and internal messages with the existing API contract',async()=>{
 request.mockResolvedValue({ok:true});renderCase();fireEvent.click(screen.getByRole('tab',{name:'Trao đổi (0)'}));fireEvent.change(screen.getByLabelText('Nội dung phản hồi'),{target:{value:'QA public reply'}});fireEvent.click(screen.getByRole('button',{name:'Gửi phản hồi'}));
 await waitFor(()=>expect(request).toHaveBeenCalledWith('/17/messages',expect.objectContaining({body:'QA public reply',internal:false,idempotency_key:expect.any(String)})));
 fireEvent.mouseDown(screen.getByLabelText('Phạm vi phản hồi'));fireEvent.click(screen.getAllByText('Ghi chú nội bộ').at(-1)!);fireEvent.change(screen.getByLabelText('Nội dung phản hồi'),{target:{value:'QA internal reply'}});fireEvent.click(screen.getByRole('button',{name:'Gửi phản hồi'}));
 await waitFor(()=>expect(request).toHaveBeenCalledWith('/17/messages',expect.objectContaining({internal:true})));
});
it('can create buying work before warehouse verification and sends no procedure ordinal',async()=>{
 const c=detail();c.status='verifying';c.assignee={id:10,name:'QA CSKH'};c.capabilities={can_claim:false,can_coordinate:true};request.mockResolvedValue({ok:true});renderCase(c);
 fireEvent.click(screen.getByRole('button',{name:'Giao việc phối hợp'}));const dialog=await screen.findByRole('dialog');
 fireEvent.mouseDown(within(dialog).getByLabelText('Bộ phận phối hợp'));fireEvent.click(screen.getAllByText('Mua hộ / kinh doanh').at(-1)!);
 fireEvent.click(within(dialog).getByRole('radio',{name:'Gửi hàng đợi bộ phận'}));fireEvent.change(within(dialog).getByLabelText('Tên công việc'),{target:{value:'QA ask buyer independently'}});fireEvent.click(within(dialog).getByRole('button',{name:'Giao công việc'}));
 await waitFor(()=>expect(request).toHaveBeenCalledWith('/17/work-items',expect.objectContaining({department:'sales',kind:'shop_verification',assignment_mode:'queue',idempotency_key:expect.any(String)})));
 const payload=request.mock.calls.find(([path])=>path==='/17/work-items')![1];expect(payload.details).not.toHaveProperty('procedure_step');expect(payload).not.toHaveProperty('assigned_to');
});
it('shows dynamic parallel work independent of stale API sequential flags',()=>{
 const c=detail();c.work_items=[{id:1,version:1,title:'QA buying now',department:'sales',kind:'shop_verification',status:'verifying',required:true},{id:2,version:1,title:'QA warehouse now',department:'vietnam_warehouse',kind:'warehouse_verification',status:'pending',required:true}];renderCase(c);
 fireEvent.click(screen.getByRole('tab',{name:'Xử lý yêu cầu'}));const nav=screen.getByRole('navigation',{name:'Công việc và tiến độ hồ sơ'});fireEvent.click(within(nav).getByRole('button',{name:/QA buying now/}));expect(within(nav).getByRole('button',{name:/QA buying now/})).toHaveClass('selected');fireEvent.click(within(nav).getByRole('button',{name:/QA warehouse now/}));expect(within(nav).getByRole('button',{name:/QA warehouse now/})).toHaveClass('selected');expect(request.mock.calls.every(([,body])=>body===undefined)).toBe(true);
});
it('keeps legacy navigation helpers backward compatible without using their step count in the customer UI',()=>{
 const p=procedure();expect(currentCustomerStep(p)).toBe('intake');expect(stepState(p.steps[1])).toBe('Chờ đủ điều kiện');p.closed=true;p.steps[2].done=true;expect(currentCustomerStep(p)).toBe('conclusion');
});
it('keeps a missing workflow usable for read-only case details without inventing seven steps',()=>{
 const c=detail();c.investigation!.procedure=undefined;renderCase(c);expect(screen.getByText('Nội dung yêu cầu')).toBeVisible();expect(screen.queryByText(/BƯỚC \d/)).not.toBeInTheDocument();expect(request.mock.calls.every(([,body])=>body===undefined)).toBe(true);
});
it('keeps an unsaved proposal when a refreshed server resolution has a newer version',()=>{
 const p=procedure([step('intake',true,true),step('proposal',false,true),step('conclusion')],'proposal');
 const c=detail(p);c.status='verifying';c.assignee={id:10,name:'QA CSKH'};
 const ui=renderCase(c);fireEvent.click(screen.getByRole('tab',{name:'Xử lý yêu cầu'}));
 fireEvent.click(within(screen.getByRole('navigation',{name:'Công việc và tiến độ hồ sơ'})).getByRole('button',{name:/Phương án xử lý/}));
 fireEvent.change(screen.getByLabelText('Nhận xét riêng của CSKH (không cần chép lại kết quả đã có)'),{target:{value:'QA unsaved proposal draft'}});
 const newer={...c,version:2,resolution:{id:7,version:2,plan:'investigate',root_cause:'unknown',responsible_party:'unknown',findings:'QA another server proposal',compensation_limit_vnd:0,evidence_attachment_id:3,proposed_by:11}};
 ui.rerender(<CaseDetail value={newer} module="customer" permissions={['read','update','assign','support.read']} actorId={10} busy={false} run={async work=>{await work();}} />);
 expect(screen.getByLabelText('Nhận xét riêng của CSKH (không cần chép lại kết quả đã có)')).toHaveValue('QA unsaved proposal draft');expect(request.mock.calls.every(([,body])=>body===undefined)).toBe(true);
});
it.each(['open','assigned','warehouse_wait','buyer_wait','queue','claimed','returned','proposal','pending_approval','finance','resolved','rejected','closed','parallel','multiple_sources','conflict'])('renders %s as case and work data rather than seven mandatory steps',scenario=>{
 const c=detail();if(scenario!=='open'){c.status='verifying';c.assignee={id:10,name:'QA CSKH'};c.capabilities={can_claim:false,can_coordinate:true};}
 if(['warehouse_wait','buyer_wait','queue','claimed','returned','parallel'].includes(scenario)){c.work_items=[{id:50,version:3,title:'QA buying verification',kind:'shop_verification',department:'sales',required:true,status:scenario==='returned'?'completed':scenario==='claimed'?'verifying':'pending',assigned_to:12,result:scenario==='returned'?'QA verified evidence':undefined}];}
 if(scenario==='parallel')c.work_items!.push({...c.work_items![0],id:51,title:'QA warehouse verification',department:'vietnam_warehouse',kind:'warehouse_verification'});
 if(['resolved','rejected','closed'].includes(scenario)){c.status=scenario;c.capabilities={can_claim:false,can_coordinate:false};}
 if(scenario==='multiple_sources'){c.investigation!.trackings=[{id:1,tracking_number:'QA-1'},{id:2,tracking_number:'QA-2'}] as Investigation['trackings'];}
 if(scenario==='conflict')c.investigation!.conflicts=['QA source needs verification'];
 renderCase(c);expect(screen.getByText('Nội dung yêu cầu')).toBeVisible();fireEvent.click(screen.getByRole('tab',{name:'Xử lý yêu cầu'}));const nav=screen.getByRole('navigation',{name:'Công việc và tiến độ hồ sơ'});expect(within(nav).getAllByRole('button')).toHaveLength(2+(c.work_items?.length||0)+c.investigation!.procedure!.steps.filter(s=>!s.kind&&s.key!=='intake'&&s.key!=='customer_confirmation').length);expect(screen.queryByText(/BƯỚC \d/)).not.toBeInTheDocument();expect(request.mock.calls.every(([,body])=>body===undefined)).toBe(true);
});
it('customer-module finance modal submits a validated proposal once and never approves or credits money', async () => {
 const c=detail(procedure([step('intake',true,true),step('finance',false,true)],'finance'));c.type='refund';c.group='refund';c.status='verifying';c.assignee={id:10,name:'QA CSKH'};c.transactions=[{id:91,transaction_code:'QA-TX-91',amount:'500000',payment_method:'bank_transfer',available_vnd:500000}];
 let release:((v:unknown)=>void)|undefined;request.mockImplementation((path:string)=>path.endsWith('/refunds')?new Promise(r=>{release=r;}):Promise.resolve({qa_enabled:false,contexts:{}}));
 render(<CaseDetail value={c} module="customer" permissions={['read','update','refund.propose','refund.read']} actorId={10} busy={false} run={async work=>{await work();}} />);
 fireEvent.click(screen.getByRole('tab',{name:'Xử lý yêu cầu'}));fireEvent.click(screen.getByRole('button',{name:/Nghĩa vụ tài chính/}));fireEvent.click(screen.getByRole('button',{name:'Mở quy trình phê duyệt và quyết toán'}));const send=await screen.findByRole('button',{name:'Gửi đề xuất phê duyệt'});const modal=send.closest('[role=dialog]') as HTMLElement;expect(modal).not.toBeNull();
 fireEvent.click(send);await waitFor(()=>expect(within(modal).getAllByText(/required|bắt buộc|Please/i).length).toBeGreaterThan(0));expect(request.mock.calls.filter(x=>x[0].endsWith('/refunds'))).toHaveLength(0);
 fireEvent.mouseDown(within(modal).getByLabelText('Giao dịch thu làm căn cứ'));fireEvent.click(screen.getAllByText(/QA-TX-91/).at(-1)!);
 fireEvent.change(within(modal).getByLabelText('Số tiền đề xuất hoàn (VND)'),{target:{value:'300000'}});fireEvent.change(within(modal).getByLabelText('Khấu trừ có căn cứ (VND)'),{target:{value:'200000'}});fireEvent.change(within(modal).getByPlaceholderText('Nhập lý do và căn cứ...'),{target:{value:'QA verified receipt and documented deduction.'}});
 fireEvent.click(send);fireEvent.click(send);await waitFor(()=>expect(request.mock.calls.filter(x=>x[0].endsWith('/refunds'))).toHaveLength(1));const sent=request.mock.calls.find(x=>x[0].endsWith('/refunds'))!;expect(sent[1]).toMatchObject({payment_transaction_id:91,amount_vnd:300000,deduction_vnd:200000,settlement_method:'wallet'});expect(request.mock.calls.some(x=>x[1]?.action==='execute'||x[1]?.action==='approve')).toBe(false);release?.({ok:true});
});

it('does not offer a proposal against unverified purchased-order obligations', async()=>{
 const c=detail(procedure([step('intake',true,true),step('shop',false,true),step('finance',false,true)],'shop'));c.type='cancel';c.status='verifying';c.assignee={id:10,name:'QA owner'};
 render(<CaseDetail value={c} module="customer" permissions={['read','update','refund.propose']} actorId={10} busy={false} run={async work=>{await work();}} />);
 fireEvent.click(screen.getByRole('tab',{name:'Xử lý yêu cầu'}));fireEvent.click(screen.getByRole('button',{name:/Nghĩa vụ tài chính/}));fireEvent.click(screen.getByRole('button',{name:'Mở quy trình phê duyệt và quyết toán'}));
 expect(await screen.findByText('Cần đủ kết quả xác minh và phương án được duyệt trước khi đề xuất tài chính.')).toBeInTheDocument();expect(screen.queryByRole('button',{name:'Gửi đề xuất phê duyệt'})).not.toBeInTheDocument();
});

it('separates customer case owner tabs from assigned work and shows an owned case without jobs', async()=>{
  const { CustomerSupportList }=await import('../src/pages/support-center/CustomerSupportList');
  const onScope=vi.fn(),onOpen=vi.fn();const c={...detail(),assignee:{id:10,name:'QA CSKH'},pending_work_count:0};
  render(<CustomerSupportList workspace={{data:[c],stats:{total:1},permissions:[],orders:[],meta:{total:1,last_page:1,current_page:1}}} loading={false} error="" filters={{type:'',status:'',department:'',category:'',assigned_to:'',priority:'',q:'',page:1}} filter={vi.fn()} onPage={vi.fn()} onOpen={onOpen} onCreate={vi.fn()} onRefresh={vi.fn()} onReadNotification={vi.fn()} caseScope="all" onScope={onScope} dateRange={{from:'',to:''}} onDates={vi.fn()} />);
  expect(screen.getByText('Hồ sơ tôi phụ trách')).toBeInTheDocument();
  expect(screen.queryByText('Công việc của tôi')).not.toBeInTheDocument();
  expect(screen.queryByText('Công việc bộ phận')).not.toBeInTheDocument();
  expect(screen.getByText('0 đang chờ')).toBeInTheDocument();
  fireEvent.click(screen.getByText('Hồ sơ tôi phụ trách'));expect(onScope).toHaveBeenCalledWith('mine');
  fireEvent.click(screen.getByRole('button',{name:c.code}));expect(onOpen).toHaveBeenCalledWith(c.id);
});

function proposalCase(){const c=detail(procedure([step('intake',true,true),step('proposal',false,true)],'proposal'));c.type='cancel';c.group='cancel';c.status='verifying';c.assignee={id:10,name:'QA CSKH'};c.proposal={issues:[],can_submit:true,draft:null};c.investigation!.procedure!.verification_complete=true;return c;}
it('allows financial policy responsibility on an enrolled refund case and opens the approved finance workspace',async()=>{
 const c=Object.assign(proposalCase(),{type:'refund' as const,group:'refund',financial_adjustment_available:true});
 c.resolution={id:7,version:2,plan:'refund',root_cause:'shop_shortage',responsible_party:'shop',findings:'QA approved partial goods credit',compensation_limit_vnd:0,evidence_attachment_id:3,proposed_by:10,approved_by:11};
 c.approval=null;const finance=vi.fn();render(<ProposalWorkspace value={c} permissions={['update']} busy={false} run={async w=>{await w();}} onFinance={finance} onMessages={vi.fn()}/>);
 await waitFor(()=>expect(screen.getByRole('button',{name:'Mở đề xuất tài chính theo chứng từ'})).toBeEnabled());
 expect(screen.getByLabelText('Trách nhiệm phát sinh')).toBeVisible();
 expect(screen.getByLabelText('Trách nhiệm phát sinh')).toBeDisabled();
 fireEvent.click(screen.getByRole('button',{name:'Mở đề xuất tài chính theo chứng từ'}));expect(finance).toHaveBeenCalledOnce();
 expect(request).not.toHaveBeenCalled();
});
const proof={id:91,name:'QA-protected.png',mime:'image/png',size:120,internal:true,uploaded_by:'QA buyer',created_at:'2026-12-07T00:00:00Z',work_ids:[6]};
it('saves an incomplete server draft without validation, proposal or financial calls',async()=>{
 request.mockResolvedValue({draft:{draft_version:42,saved_at:'2026-12-07T00:00:00Z'}});const dirty=vi.fn();render(<ProposalWorkspace value={proposalCase()} permissions={['update']} busy={false} run={async w=>{await w();}} onFinance={vi.fn()} onMessages={vi.fn()} onDirtyChange={dirty}/>);
 fireEvent.change(screen.getByLabelText('Nhận xét riêng của CSKH (không cần chép lại kết quả đã có)'),{target:{value:'QA private incomplete'}});fireEvent.click(screen.getByRole('button',{name:'Lưu nháp'}));
 await waitFor(()=>expect(request).toHaveBeenCalledWith('/17/resolution',expect.objectContaining({action:'draft',draft_version:0,values:expect.objectContaining({findings:'QA private incomplete',responsible_party:'unknown'}),idempotency_key:expect.any(String)})));expect(request.mock.calls).toHaveLength(1);expect(await screen.findByText(/Đã lưu nháp trên hệ thống/)).toBeVisible();expect(dirty).toHaveBeenLastCalledWith(false);
});
it('loads the authors persisted draft while keeping a fresh decision separate',async()=>{
 const c=proposalCase();c.proposal!.draft={draft_version:9,base_resolution_version:0,values:{handling_direction:'investigate',findings:'QA persisted draft'},saved_at:'2026-12-07T00:00:00Z'};render(<ProposalWorkspace value={c} permissions={['update']} busy={false} run={async w=>{await w();}} onFinance={vi.fn()} onMessages={vi.fn()}/>);await waitFor(()=>expect(screen.getByLabelText('Nhận xét riêng của CSKH (không cần chép lại kết quả đã có)')).toHaveValue('QA persisted draft'));expect(screen.queryByRole('button',{name:'Gửi phê duyệt phương án'})).toBeNull();expect(screen.getByText('Trách nhiệm phát sinh: Không áp dụng / Chưa cần xác định.')).toBeVisible();
});
it('blocks consequential submission with source conflicts but keeps drafting usable',async()=>{
 const c=proposalCase();c.proposal!.issues=['QA conflicting source'];c.proposal!.can_submit=false;c.proposal!.draft={draft_version:1,base_resolution_version:0,values:{handling_direction:'cancel'},saved_at:'2026-12-07T00:00:00Z'};render(<ProposalWorkspace value={c} permissions={['update']} busy={false} run={async w=>{await w();}} onFinance={vi.fn()} onMessages={vi.fn()}/>);await waitFor(()=>expect(screen.getByRole('button',{name:'Gửi phê duyệt phương án'})).toBeDisabled());expect(screen.getByRole('button',{name:'Lưu nháp'})).toBeEnabled();expect(screen.getByText('QA conflicting source')).toBeVisible();
});
it('loads thumbnails through protected blobs and revokes object URLs on unmount',async()=>{
 const revoked=vi.fn();URL.createObjectURL=vi.fn(()=> 'blob:QA-private');URL.revokeObjectURL=revoked;const fetched=vi.fn().mockResolvedValue({ok:true,blob:async()=>new Blob(['QA'],{type:'image/png'})});vi.stubGlobal('fetch',fetched);
 const ui=render(<EvidenceGallery caseId={17} workId={6} files={[proof]}/>);await screen.findByAltText(proof.name);expect(fetched).toHaveBeenCalledWith('http://api.example.test/api/support-cases/my-work/6/evidence?attachment=91',expect.objectContaining({signal:expect.any(AbortSignal),cache:'no-store'}));ui.unmount();expect(revoked).toHaveBeenCalledWith('blob:QA-private');vi.unstubAllGlobals();
});
it('never executes unsupported MIME and provides download fallback',()=>{
 const fetched=vi.fn();vi.stubGlobal('fetch',fetched);render(<EvidenceGallery caseId={17} files={[{...proof,mime:'image/svg+xml',name:'legacy.svg'}]}/>);expect(screen.getByText('Định dạng này chỉ hỗ trợ tải xuống, không thực thi preview.')).toBeVisible();expect(screen.getByRole('button',{name:'Tải xuống'})).toBeEnabled();expect(screen.queryByRole('button',{name:'Xem'})).toBeNull();expect(fetched).not.toHaveBeenCalled();vi.unstubAllGlobals();
});
it('shows protected file failure without opening preview or leaking source paths',async()=>{
 vi.stubGlobal('fetch',vi.fn().mockResolvedValue({ok:false,status:403}));render(<EvidenceGallery caseId={17} files={[proof]}/>);expect(await screen.findByText(/HTTP 403/)).toBeVisible();expect(screen.getByRole('button',{name:'Xem'})).toBeDisabled();expect(screen.getByRole('button',{name:'Thử lại'})).toBeEnabled();vi.unstubAllGlobals();
});
it('retries a failed work link with the uploaded ID and no second physical upload',async()=>{
 EvidenceXhr.instances=[];EvidenceXhr.fail=false;vi.stubGlobal('XMLHttpRequest',EvidenceXhr);URL.createObjectURL=vi.fn(()=> 'blob:QA');URL.revokeObjectURL=vi.fn();const link=vi.fn().mockRejectedValueOnce(new Error('QA stale work version')).mockResolvedValue(undefined);
 render(<EvidenceUpload label="QA link upload" uploadPath="/my-work/6/attachments" onLink={link}/>);fireEvent.change(screen.getByLabelText('QA link upload'),{target:{files:[new File(['QA'],'QA.png',{type:'image/png'})]}});fireEvent.click(screen.getByRole('button',{name:'Tải và lưu chứng cứ'}));await screen.findByText('Đã lưu tệp — Chưa lưu kết quả / chứng cứ chính; thử lại');fireEvent.click(screen.getByRole('button',{name:'Thử lại tải / lưu liên kết'}));await screen.findByText('Đã lưu vào công việc/hồ sơ');expect(EvidenceXhr.instances).toHaveLength(1);expect(link).toHaveBeenCalledTimes(2);expect(link.mock.calls[1][0].id).toBe(90);vi.unstubAllGlobals();
});
