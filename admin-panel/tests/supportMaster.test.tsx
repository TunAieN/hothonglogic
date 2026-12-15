import { render } from "./renderWithQuery";
import React from 'react';
import '../../customer-web/node_modules/@testing-library/jest-dom/vitest.js';
import { afterEach,beforeEach,expect,it,vi } from 'vitest';
import { cleanup,fireEvent,screen,waitFor } from '@testing-library/react';
import { PurchaseOwnershipPanel } from '../src/pages/orders/components/PurchaseOwnershipPanel';
import { WorkResultPanel } from '../src/pages/support-center/WorkResultPanel';
import { WorkCoordinationPanel } from '../src/pages/support-center/WorkCoordinationPanel';
import type { CaseDetail } from '../src/pages/support-center/api';
const workCall=vi.hoisted(()=>vi.fn());
vi.mock('../src/providers/graphqlClient',()=>({BACKEND_API_URL:'http://api.example.test',getGraphqlAuthHeaders:()=>({})}));
vi.mock('../src/pages/support-center/api',async original=>({...await original<typeof import('../src/pages/support-center/api')>(),caseRequest:workCall}));
beforeEach(()=>{vi.resetAllMocks();Object.defineProperty(window,'matchMedia',{writable:true,value:vi.fn(()=>({matches:false,addListener:vi.fn(),removeListener:vi.fn(),addEventListener:vi.fn(),removeEventListener:vi.fn()}))});global.ResizeObserver=class{observe(){}unobserve(){}disconnect(){}};});
afterEach(()=>{cleanup();vi.unstubAllGlobals();});
it('returns support work to its queue with a reason without changing Order ownership',async()=>{
 workCall.mockResolvedValue({ok:true});const value={id:7,status:'verifying',work_items:[{id:18,version:4,title:'Check shop',department:'sales',status:'verifying'}],assignees:[],investigation:{procedure:{can_manage:true}}} as unknown as CaseDetail;
 render(<WorkCoordinationPanel value={value} busy={false} run={async w=>{await w();}}/>);fireEvent.click(screen.getByRole('button',{name:'Chuyển công việc #18'}));fireEvent.change(screen.getByLabelText('Lý do chuyển công việc'),{target:{value:'Buyer unavailable, department coordinator will allocate'}});fireEvent.click(screen.getByRole('button',{name:'Xác nhận chuyển công việc'}));
 await waitFor(()=>expect(workCall).toHaveBeenCalledWith('/7/work-items/18',{assigned_to:null,transfer_reason:'Buyer unavailable, department coordinator will allocate',version:4}));
});
it('accepts the whole Order assignment with version and an idempotency key',async()=>{
 const packet={assignment:{version:3,state:'assigned',owner:{id:11,name:'QA buyer',status:'active'},available:true,history:[]},can_accept:true,can_assign:false,staff:[]};
 const fetcher=vi.fn().mockResolvedValue({ok:true,json:async()=>packet});vi.stubGlobal('fetch',fetcher);render(<PurchaseOwnershipPanel orderId={17}/>);
 fireEvent.click(await screen.findByRole('button',{name:'Nhận xử lý đơn mua'}));await waitFor(()=>expect(fetcher.mock.calls.some(([,o])=>o?.method==='POST')).toBe(true));
 const call=fetcher.mock.calls.find(([,o])=>o?.method==='POST');expect(call?.[0]).toBe('http://api.example.test/api/orders/17/purchase-owner');expect(JSON.parse(call?.[1].body)).toEqual(expect.objectContaining({action:'accept',version:3,idempotency_key:expect.any(String)}));
});
it('creates clarification work through the handoff API without rewriting the completed result',async()=>{
 workCall.mockResolvedValue({ok:true});const value={id:7,version:5,work_results:[{id:23,work_id:18,department:'sales'}],work_items:[{id:18,title:'Shop verification',result:'Verified return conditions'}],attachments:[],investigation:{procedure:{can_manage:true}}} as unknown as CaseDetail;
 render(<WorkResultPanel value={value} busy={false} run={async w=>{await w();}}/>);fireEvent.click(screen.getByRole('button',{name:'Xem xét / yêu cầu bổ sung'}));fireEvent.change(screen.getByLabelText('Nhận xét, căn cứ hoặc thông tin cần làm rõ'),{target:{value:'Please provide the carrier fee proof'}});fireEvent.click(screen.getByRole('button',{name:'Yêu cầu xác minh bổ sung'}));
 await waitFor(()=>expect(workCall).toHaveBeenCalledWith('/7/work-results',expect.objectContaining({decision:'clarify',result_action_id:23,version:5})));
});
