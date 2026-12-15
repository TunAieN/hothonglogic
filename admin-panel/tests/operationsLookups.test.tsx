import {afterEach,beforeEach,expect,test,vi} from 'vitest';
import {cleanup,fireEvent,render,screen,waitFor} from '@testing-library/react';
import {App} from 'antd';
import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
import {LookupsPage} from '../src/pages/lookups';
import {LookupQuickSearch} from '../src/pages/lookups/LookupQuickSearch';
import {useLookup} from '../src/pages/lookups/useLookup';
import {lookupError,type LookupGroup,type LookupResult} from '../src/pages/lookups/lookupApi';

const mocks=vi.hoisted(()=>({fetch:vi.fn(),navigate:vi.fn(),user:{id:'7',name:'QA Staff',status:'active',role:{key:'staff',permissions:['all']}}}));
vi.mock('@refinedev/core',()=>({useGetIdentity:()=>({data:mocks.user,isLoading:false})}));
vi.mock('react-router',()=>({useLocation:()=>({pathname:'/lookups',state:null,key:'qa'}),useNavigate:()=>mocks.navigate,Link:({to,children,...props})=><a href={to} {...props}>{children}</a>}));
vi.mock('../src/pages/lookups/lookupApi',async original=>({...await original<typeof import('../src/pages/lookups/lookupApi')>(),fetchLookup:mocks.fetch}));
const group=(term='',total=1):LookupGroup=>({key:'orders',category:'orders',title:'Đơn hàng',status:term?'ready':'idle',total:term?total:null,page:1,has_more:total>5,reference:null,items:term&&total?[{key:'orders:'+term,kind:'orders',code:term,title:'Đơn QA',status:'pending',match:'exact',route:'/orders/show/9',fields:[{label:'ID',value:'9'}],links:[],links_truncated:false,relation_state:'none'}]:[]});
let client:QueryClient;
const show=(node=<LookupsPage/>)=>render(<QueryClientProvider client={client}><App>{node}</App></QueryClientProvider>);
beforeEach(()=>{client=new QueryClient({defaultOptions:{queries:{retry:false,gcTime:0}}});mocks.fetch.mockReset();mocks.navigate.mockReset();mocks.user={id:'7',name:'QA Staff',status:'active',role:{key:'staff',permissions:['all']}};mocks.fetch.mockImplementation(async(term:string)=>({searched:!!term,groups:[group(term)]}));
 Object.defineProperty(window,'matchMedia',{writable:true,value:vi.fn(()=>({matches:false,addListener(){},removeListener(){},addEventListener(){},removeEventListener(){}}))});vi.stubGlobal('ResizeObserver',class{observe(){}unobserve(){}disconnect(){}});
});
afterEach(()=>{cleanup();client.clear();vi.unstubAllGlobals();});
test('initial guidance does not search business data and only offers authorized groups',async()=>{show();await screen.findByText(/Bắt đầu từ một mã/);await waitFor(()=>expect(mocks.fetch).toHaveBeenCalled());expect(mocks.fetch.mock.calls.every(args=>args[0]==='')).toBe(true);expect(screen.queryByRole('button',{name:'Tài chính'})).toBeNull();expect(screen.queryByText('No data')).toBeNull();});
test('Enter searches, preview links use existing routes, and clear removes old results',async()=>{show();const input=screen.getByRole('textbox',{name:'Từ khóa tra cứu nghiệp vụ'});fireEvent.change(input,{target:{value:'ORD-QA'}});fireEvent.submit(input.closest('form')!);await screen.findAllByText('ORD-QA');expect(screen.getByRole('link',{name:/Xem chi tiết/}).getAttribute('href')).toBe('/orders/show/9');expect(screen.queryByRole('button',{name:/Thanh toán ngay|Xóa đơn|Xuất kho/})).toBeNull();fireEvent.change(input,{target:{value:''}});await screen.findByText(/Bắt đầu từ một mã/);expect(screen.queryByText('ORD-QA')).toBeNull();});
test('backend failure is distinct from an empty result and does not expose SQL or GraphQL JSON',async()=>{mocks.fetch.mockImplementation(async(term:string)=>{if(term)throw new Error('SQLSTATE secret-token GraphQL request payload');return {searched:false,groups:[group()]};});show();const input=screen.getByRole('textbox',{name:'Từ khóa tra cứu nghiệp vụ'});fireEvent.change(input,{target:{value:'FAIL'}});fireEvent.submit(input.closest('form')!);await screen.findByText(/Chưa thể tải kết quả tra cứu/);expect(screen.getByRole('button',{name:/Thử lại/})).toBeTruthy();expect(document.body.textContent).not.toMatch(/SQLSTATE|secret-token|payload/);expect(screen.queryByText(/Không tìm thấy dữ liệu phù hợp/)).toBeNull();});
test('a failed group has unknown total and a support reference instead of fake zero results',async()=>{mocks.fetch.mockImplementation(async(term:string)=>({searched:!!term,groups:[term?{...group(term),status:'error',total:null,items:[],reference:'LOOKUP-QA'}:group()]}));show();const input=screen.getByRole('textbox',{name:'Từ khóa tra cứu nghiệp vụ'});fireEvent.change(input,{target:{value:'ERROR'}});fireEvent.submit(input.closest('form')!);await screen.findByText(/Mã hỗ trợ: LOOKUP-QA/);expect(screen.queryByText('0 kết quả')).toBeNull();expect(screen.queryByText(/Không tìm thấy dữ liệu phù hợp/)).toBeNull();});
test('pagination requests only the chosen group with the same backend and bounded page size',async()=>{mocks.fetch.mockImplementation(async(term:string,kind:string,page:number)=>({searched:!!term,groups:[{...group(term,8),page,has_more:page===1}]}));show();const input=screen.getByRole('textbox',{name:'Từ khóa tra cứu nghiệp vụ'});fireEvent.change(input,{target:{value:'MANY'}});fireEvent.submit(input.closest('form')!);fireEvent.click(await screen.findByRole('button',{name:/Xem thêm đơn hàng/}));await waitFor(()=>expect(mocks.fetch.mock.calls.some(args=>args[0]==='MANY'&&args[1]==='orders'&&args[2]===2&&args[3]===5)).toBe(true));});
test('a late response for an old term never replaces the new query result',async()=>{
 let finish!:(data:LookupResult)=>void;mocks.fetch.mockImplementation((term:string)=>term==='OLD'?new Promise(done=>{finish=done;}):Promise.resolve({searched:true,groups:[group(term)]}));
 function Harness({term}:{term:string}){const q=useLookup(term);return <span>{q.data?.groups[0].items[0]?.code??'loading'}</span>;}
 const view=show(<Harness term="OLD"/>);await waitFor(()=>expect(mocks.fetch).toHaveBeenCalled());view.rerender(<QueryClientProvider client={client}><App><Harness term="NEW"/></App></QueryClientProvider>);await screen.findByText('NEW');finish({searched:true,groups:[group('OLD')]});await new Promise(done=>setTimeout(done,0));expect(screen.queryByText('OLD')).toBeNull();expect(screen.getByText('NEW')).toBeTruthy();
});
test('quick search opens the center without placing the keyword in the URL',async()=>{show(<LookupQuickSearch/>);const input=screen.getByRole('combobox',{name:'Tra cứu nhanh nghiệp vụ'});fireEvent.change(input,{target:{value:'0901234567'}});fireEvent.keyDown(input,{key:'Enter',code:'Enter'});await waitFor(()=>expect(mocks.navigate).toHaveBeenCalled());const [url,options]=mocks.navigate.mock.calls[0];expect(url).toBe('/lookups');expect(options.state.lookupTerm).toBe('0901234567');expect(url).not.toContain('0901234567');});
test('no permission means no query and readable errors never reveal private backend detail',()=>{mocks.user.role.permissions=[];show();expect(screen.getByText(/Bạn chưa có quyền tra cứu/)).toBeTruthy();expect(mocks.fetch).not.toHaveBeenCalled();expect(lookupError(new Error('SQLSTATE SELECT private'))).not.toContain('SELECT');});

test('switching accounts clears the previous term and results',async()=>{
 const view=show();const input=screen.getByRole('textbox',{name:'Từ khóa tra cứu nghiệp vụ'});fireEvent.change(input,{target:{value:'OLD-ACCOUNT'}});fireEvent.submit(input.closest('form')!);await screen.findAllByText('OLD-ACCOUNT');
 mocks.user={...mocks.user,id:'8'};view.rerender(<QueryClientProvider client={client}><App><LookupsPage/></App></QueryClientProvider>);
 await screen.findByText(/Bắt đầu từ một mã/);expect(screen.queryByText('OLD-ACCOUNT')).toBeNull();expect((screen.getByRole('textbox',{name:'Từ khóa tra cứu nghiệp vụ'}) as HTMLInputElement).value).toBe('');
});
test('successful zero results show the dedicated empty state',async()=>{
 mocks.fetch.mockImplementation(async(term:string)=>({searched:!!term,groups:[group(term,0)]}));show();const input=screen.getByRole('textbox',{name:'Từ khóa tra cứu nghiệp vụ'});fireEvent.change(input,{target:{value:'NONE'}});fireEvent.submit(input.closest('form')!);
 await screen.findByText('Không tìm thấy dữ liệu phù hợp trong phạm vi được phép xem.');expect(screen.queryByRole('button',{name:/Thử lại/})).toBeNull();
});
