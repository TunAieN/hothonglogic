import {afterEach,beforeEach,expect,test,vi} from 'vitest';
import {cleanup,fireEvent,render,screen,waitFor} from '@testing-library/react';
import {App,ConfigProvider} from 'antd';
import {ExternalOrderCreate} from '../src/pages/external-orders/ExternalOrderCreate';
import {addExternalOrderDraft,loadExternalOrderDrafts} from '../src/pages/external-orders/externalOrderDraft';
const mocks=vi.hoisted(()=>({options:vi.fn(),receipt:vi.fn(),create:vi.fn(),cart:vi.fn()}));
vi.mock('../src/pages/external-orders/staffCheckoutApi',()=>({getStaffCheckout:mocks.options,getStaffReceipt:mocks.receipt,createStaffOrder:mocks.create,staffCartAction:mocks.cart}));
vi.mock('@refinedev/core',()=>({useGetIdentity:()=>({data:{id:'7',name:'QA Staff'}}),useList:({resource})=>({result:{data:resource==='customers'?[{id:'1',name:'A',code:'QA-A',phone:'0900'},{id:'2',name:'B',code:'QA-B',phone:'0901'}]:[]},query:{isLoading:false}})}));
vi.mock('react-router',()=>({useLocation:()=>({pathname:'/orders/external/create',search:''}),useNavigate:()=>vi.fn()}));
vi.mock('../src/pages/orders/components/OrderEditProducts',()=>({OrderEditProducts:({lines})=><div>QA products: {lines.length}</div>}));
const options={ready:true,customer:{id:'1',name:'A',code:'QA-A'},addresses:[{id:'10',receiver_name:'Receiver A',receiver_phone:'0900',full_address:'Address A',is_default:true}],warehouses:[],services:[],cross_border_enabled:false,cod_available:false,cod_unavailable_reason:'COD disabled by policy',pickup_collection_available:false,quote:{exchange_rate:4006,product_total_cny:1.71,product_total_vnd:6850,purchase_fee:{status:'estimated',final_amount_vnd:206}}};
beforeEach(()=>{localStorage.clear();HTMLElement.prototype.scrollTo=vi.fn();Object.defineProperty(window,'matchMedia',{writable:true,value:vi.fn(()=>({matches:false,addListener(){},removeListener(){},addEventListener(){},removeEventListener(){}}))});globalThis.ResizeObserver=class{observe(){}unobserve(){}disconnect(){}};
 mocks.options.mockReset().mockResolvedValue(options);mocks.receipt.mockReset().mockResolvedValue({used:false});mocks.create.mockReset();mocks.cart.mockReset().mockRejectedValue(new Error('Extension offline; retry sync'));
 addExternalOrderDraft({draft_id:'ADMIN-QA-checkout-123',customer_id:'1',items:[{source_item_id:'row-a',product_name:'Product A',product_link:'https://item.taobao.com/item.htm?id=123',price_cny:1.71,quantity:1}]});});
afterEach(cleanup);
const show=()=>render(<ConfigProvider theme={{token:{motion:false}}}><App><ExternalOrderCreate/></App></ConfigProvider>);
const ready=()=>waitFor(()=>expect(screen.getByRole('button',{name:/Kiểm tra và tạo đơn/}).disabled).toBe(false));
test('review does not submit; create is single-flight and failed cart sync preserves successful order',async()=>{
 let resolve!:(value:unknown)=>void;mocks.create.mockImplementation(()=>new Promise(done=>resolve=done));show();await ready();await screen.findByText('Address A');
 expect(screen.getByRole('radio',{name:/COD disabled/}).disabled).toBe(true);
 fireEvent.click(screen.getByRole('button',{name:/Kiểm tra và tạo đơn/}));await screen.findByRole('dialog');expect(mocks.create).not.toHaveBeenCalled();
 const confirm=screen.getByRole('button',{name:/Xác nhận tạo đơn/});fireEvent.click(confirm);fireEvent.click(confirm);expect(mocks.create).toHaveBeenCalledTimes(1);
 resolve({used:true,order_id:'99',order_code:'STAFF-QA'});await screen.findByText(/Đơn tạm đã sử dụng/);await screen.findByText('Extension offline; retry sync');
 expect(loadExternalOrderDrafts()[0]).toMatchObject({used:true,order_id:'99',cart_sync:'pending'});expect(screen.getByRole('button',{name:/Kiểm tra và tạo đơn/}).disabled).toBe(true);
});
test('failed create retains draft and permits correction without cart mutation',async()=>{
 mocks.create.mockRejectedValue(new Error('Address changed on server'));show();await ready();fireEvent.click(screen.getByRole('button',{name:/Kiểm tra và tạo đơn/}));fireEvent.click(await screen.findByRole('button',{name:/Xác nhận tạo đơn/}));await screen.findByText('Address changed on server');expect(loadExternalOrderDrafts()[0].used).not.toBe(true);expect(mocks.cart).not.toHaveBeenCalled();
});
test('server receipt after reload prevents a second create',async()=>{mocks.receipt.mockResolvedValue({used:true,order_id:'99',order_code:'STAFF-QA'});show();await screen.findByText(/Đơn tạm đã sử dụng/);expect(screen.getByRole('button',{name:/Kiểm tra và tạo đơn/}).disabled).toBe(true);expect(mocks.create).not.toHaveBeenCalled();});
test('changing customer clears previous address and ignores a late response for the old customer',async()=>{
 let resolveOld!:(value:unknown)=>void,resolveNew!:(value:unknown)=>void;mocks.options.mockImplementation(id=>new Promise(done=>{if(id==='1')resolveOld=done;else resolveNew=done;}));show();await waitFor(()=>expect(mocks.options).toHaveBeenCalledTimes(1));
 fireEvent.mouseDown(screen.getByRole('combobox',{name:'Khách hàng'}));fireEvent.click(await screen.findByText('QA-B · B (0901)'));
 await waitFor(()=>expect(mocks.options).toHaveBeenCalledTimes(2));expect(loadExternalOrderDrafts()[0].checkout).toEqual({delivery_method:'delivery',collection_method:'prepaid'});
 resolveOld(options);await new Promise(done=>setTimeout(done,0));expect(screen.queryByText('Address A')).toBeNull();
 resolveNew({...options,customer:{id:'2',name:'B',code:'QA-B'},addresses:[{id:'20',receiver_name:'Receiver B',receiver_phone:'0901',full_address:'Address B',is_default:true}]});await screen.findByText('Address B');expect(screen.queryByText('Address A')).toBeNull();expect(loadExternalOrderDrafts()[0].checkout?.customer_address_id).toBe('20');
});
