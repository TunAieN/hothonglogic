import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { ShippingDispatchWizard } from '../src/pages/shipping/CreateTaskPage';
const mocks=vi.hoisted(()=>({identity:{data:undefined as unknown,isLoading:false,isError:false},issue:vi.fn(),context:vi.fn(),queue:vi.fn(),draft:vi.fn(),quote:vi.fn()}));
vi.mock('@refinedev/core',()=>({useGetIdentity:()=>mocks.identity}));
vi.mock('react-router',()=>({Link:({children})=><span>{children}</span>,useNavigate:()=>vi.fn()}));
vi.mock('../src/pages/shipping/GhnTaskLabelPanel',()=>({GhnTaskLabelPanel:()=>null}));
vi.mock('../src/pages/shipping/ShippingTaskSuccess',()=>({ShippingTaskSuccess:()=>null}));
vi.mock('../src/pages/shipping/api',()=>({
  fetchShippingQueueOptions:mocks.queue,fetchShippingTaskContext:mocks.context,fetchShippingDispatchDraft:mocks.draft,
  fetchShippingTaskGhnPreview:mocks.quote,issueShippingDispatchDraft:mocks.issue,
  fetchShippingTaskCreationResult:async()=>null,finishShippingDispatchDraft:vi.fn(),cancelShippingDispatchDraft:vi.fn(),
  shippingErrorMessage:(e:Error)=>e.message,
}));
const user=(id='alice',name='Alice QA',permissions=['shipping_tasks.create'])=>({id,name,status:'active',role:{id:'role',name:'Nhân viên kho QA',permissions}});
const orders=[{id:'qa-order',order_code:'QA-ORDER',customer_name:'QA',tracking_numbers:[],package_count:1,total_weight:1,settled_value:100,packages:[]}];
const warehouse={id:'qa-warehouse',name:'QA Warehouse',address:'QA'};
const context={warehouse,shop_id:null,package_count:1,total_weight:1,packages:[],payments:[{voucher_code:'QA',voucher_status:'paid',
  status:'prepaid_complete',method:'prepaid',remaining_vnd:0,paid_vnd:100,delivery_method:'delivery',domestic_fee_vnd:0,address:null}]};
const preview={warehouse,mode:'test',validation_status:'valid',can_create_ghn_order:true,ghn_blocking_reasons:[],
  service_id:200,service_type_id:2,service_name:'QA service',services:[],estimated_delivery_at:'2026-12-14T10:00:00Z',
  collected_fee:0,current_fee:0,fee_difference:0,fee_status:'matched',cod_amount:0,package_count:1,total_weight:1,length:10,width:10,height:10,
  address:{receiver_name:'QA',receiver_phone:'0900000012',full_address:'QA address',district_code:'1',ward_code:'1'}};
beforeEach(()=>{
  HTMLElement.prototype.scrollTo=vi.fn();
  Object.defineProperty(window,'matchMedia',{writable:true,value:vi.fn(()=>({matches:false,addListener(){},removeListener(){},addEventListener(){},removeEventListener(){}}))});
  globalThis.ResizeObserver=class{observe(){}unobserve(){}disconnect(){}};
  mocks.identity={data:user(),isLoading:false,isError:false};
  mocks.queue.mockReset().mockResolvedValue(orders);mocks.context.mockReset().mockResolvedValue(context);mocks.draft.mockReset().mockResolvedValue(null);
  mocks.quote.mockReset().mockResolvedValue(preview);
  mocks.issue.mockReset().mockImplementation(async input=>({id:'qa-draft',state:'issued',order_code:'QA-CODE',input:JSON.stringify(input)}));
});
afterEach(cleanup);
async function details(){
  const button=await screen.findByRole('button',{name:/Tiếp tục/});
  await waitFor(()=>expect(button.disabled).toBe(false));fireEvent.click(button);
  return screen.findByRole('group',{name:'Nhân viên phụ trách xuất hàng'});
}
test('shows authenticated employee and role with lock; continues without choosing an assignee',async()=>{
  render(<ShippingDispatchWizard requestedIds={['qa-order']} onClose={vi.fn()}/>);
  const card=await details();
  expect(within(card).getByText('Alice QA')).toBeTruthy();
  expect(within(card).getByText('Nhân viên kho QA')).toBeTruthy();
  expect(within(card).getByText('Tự động xác định theo tài khoản đăng nhập')).toBeTruthy();
  expect(within(card).getByRole('img',{name:'lock'})).toBeTruthy();
  expect(screen.queryByPlaceholderText('Chọn nhân viên phụ trách')).toBeNull();
  fireEvent.click(screen.getByRole('button',{name:/Tiếp tục/}));
  expect(await screen.findByRole('button',{name:/Tạo mã vận đơn GHN/})).toBeTruthy();
  expect(mocks.issue).not.toHaveBeenCalled();
});
test('switching identities discards prior wizard state and shows the new employee',async()=>{
  const props={requestedIds:['qa-order'],onClose:vi.fn()};
  const view=render(<ShippingDispatchWizard {...props}/>);await details();
  mocks.identity={data:user('bob','Bob QA',['exports.create']),isLoading:false,isError:false};
  view.rerender(<ShippingDispatchWizard {...props}/>);
  const card=await details();expect(within(card).getByText('Bob QA')).toBeTruthy();
  expect(within(card).queryByText('Alice QA')).toBeNull();
  expect(mocks.draft).toHaveBeenCalledTimes(2);
});
test.each(['expired','inactive','denied'])('blocks missing or unauthorized identity: %s',async mode=>{
  mocks.identity={data:mode==='expired'?undefined:mode==='inactive'?{...user(),status:'inactive'}:user('reader','Reader',[]),isLoading:false,isError:mode==='expired'};
  render(<ShippingDispatchWizard requestedIds={['qa-order']} onClose={vi.fn()}/>);
  await screen.findByRole('alert');
  expect((await screen.findByRole('button',{name:/Tiếp tục/})).disabled).toBe(true);
  expect(mocks.issue).not.toHaveBeenCalled();
});
