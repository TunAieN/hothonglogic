import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { ShippingRatesPage } from '../src/pages/shipping-rates';
import { RateEditor } from '../src/pages/shipping-rates/RateEditor';
import type { ComponentProps } from 'react';
const mocks=vi.hoisted(()=>({request:vi.fn()}));
vi.mock('../src/pages/shipping-rates/workspace-api',()=>({workspaceRequest:mocks.request}));
const rate={id:851,kind:'retail',name:'VietTrung Tiêu chuẩn',status:'active',display_status:'active',service_id:1,service_name:'Tiêu chuẩn',route_id:1,route_name:'Quảng Châu → Hà Nội',currency:'VND',calculation_method:'progressive',customer_type:null,warehouse_id:null,effective_from:'2026-12-01',effective_to:null,editable:false,used:true,details:[{id:1,min_weight:0.001,max_weight:5,price:35000,price_type:'per_kg'}]};
const data={retail:[rate,{...rate,id:1,kind:'legacy',name:'Bảng giá cũ',service_id:null}],partner:[{...rate,id:1,kind:'partner',name:'Giá vốn VT',partner_name:'VT Logistics'}],can_cost:true,can_write:true,services:[{id:1,name:'Tiêu chuẩn',code:'normal'}],routes:[{id:1,name:'Quảng Châu → Hà Nội',vn_warehouse_id:1}],customer_groups:[],offerings:[]};
beforeEach(()=>{
  Object.defineProperty(window,'matchMedia',{writable:true,value:vi.fn().mockImplementation(()=>({matches:false,addListener(){},removeListener(){},addEventListener(){},removeEventListener(){}}))});
  globalThis.ResizeObserver=class{observe(){}unobserve(){}disconnect(){}};
  mocks.request.mockReset();mocks.request.mockResolvedValue(data);
});
afterEach(cleanup);
test('separates three tabs, filters names, and protects historical rows',async()=>{
  render(<ShippingRatesPage/>);await screen.findByRole('button',{name:'VietTrung Tiêu chuẩn'});
  expect(screen.queryByRole('button',{name:'Giá vốn VT'})).toBeNull();
  fireEvent.change(screen.getByRole('textbox',{name:'Tìm tên bảng giá'}),{target:{value:'không khớp'}});
  await screen.findByText('Không có bảng giá phù hợp');
  fireEvent.click(screen.getByRole('tab',{name:/Giá vốn đối tác/}));await screen.findByRole('button',{name:'Giá vốn VT'});
  fireEvent.click(screen.getByRole('tab',{name:/Bảng giá chung/}));await screen.findByRole('button',{name:'Bảng giá cũ'});
  expect(screen.queryByRole('button',{name:/Phiên bản mới/})).toBeNull();
});
test('shows real selected detail and does not expose partner tab without permission',async()=>{
  mocks.request.mockResolvedValue({...data,can_cost:false,partner:[],can_write:false});
  render(<ShippingRatesPage/>);await screen.findByRole('button',{name:'VietTrung Tiêu chuẩn'});
  expect(screen.queryByRole('tab',{name:/Giá vốn đối tác/})).toBeNull();
  expect(screen.queryByRole('button',{name:/Tạo bảng giá/})).toBeNull();
  fireEvent.click(screen.getByRole('button',{name:/Chi tiết/}));
  await screen.findByText(/35.000 đ\/kg/);
  expect(screen.getByText(/Đã được tham chiếu bởi chứng từ/)).toBeTruthy();
});
test('new rate form uses catalogs and refuses missing required inputs',async()=>{
  render(<ShippingRatesPage/>);await screen.findByRole('button',{name:/Tạo bảng giá/});
  fireEvent.click(screen.getByRole('button',{name:/Tạo bảng giá/}));
  await screen.findByText('Khung cân và đơn giá');
  fireEvent.click(screen.getByRole('button',{name:'Lưu bảng giá'}));
  await waitFor(()=>expect(document.querySelector('.ant-form-item-explain-error')).toBeTruthy());
  expect(mocks.request).toHaveBeenCalledTimes(1);
});

test('commercial checklist is read-only and shows manual fees, demo catalogue and mapping proposal',async()=>{
  mocks.request.mockImplementation(async(path:string)=>path==='commercial-readiness'?{
    public_options:[],domestic:{source:'GHN Staging',reason:'Chưa có GHN production',customer_fee_policy:'carrier_reference',address_notice:'Danh mục GHN hiện tại'},
    catalogues:{services:[{id:1,name:'Tiêu chuẩn DEMO',code:'normal',is_demo:true}],routes:[],offerings:[]},
    warehouses:[{id:1,name:'Kho Việt Nam',address:'Địa chỉ thực',pickup_mapping_configured:false}],
    purchase_fee:{notice:'Phí mua hộ xác nhận riêng theo đơn'},accounting:'Phí giao chờ xác nhận trên phiếu'
  }:data);
  render(<ShippingRatesPage/>);
  fireEvent.click(await screen.findByRole('button',{name:'Cấu hình thương mại'}));
  await screen.findByText('0 lựa chọn thương mại hiện tại');
  expect(screen.getByText('Chưa có GHN production')).toBeTruthy();
  expect(screen.getByRole('textbox',{name:'Đề xuất cấu hình chưa áp dụng'}).getAttribute('readonly')).not.toBeNull();
  expect(mocks.request.mock.calls.map(c=>c[0])).toEqual([undefined,'commercial-readiness']);
});

test('preview remains an unsaved proposal and becomes stale after changing a band',async()=>{
  mocks.request.mockResolvedValue({draft:true,write_performed:false,eligible_catalogue:true,activation_warnings:[],notice:'Bản chưa lưu',
    lines:[{code:'goods',label:'Tiền hàng',amount_vnd:1800000},{code:'freight',label:'Cước Trung Quốc – Việt Nam',amount_vnd:335000}],known_total_vnd:2135000,
    missing_charges:['Phí mua hộ chờ xác nhận'],configuration:{name:'Giá đề xuất'}});
  render(<RateEditor data={data as ComponentProps<typeof RateEditor>['data']} initialKind="retail" rate={rate as ComponentProps<typeof RateEditor>['rate']} clone onClose={()=>{}} onSaved={vi.fn()}/>);
  fireEvent.change(screen.getByRole('spinbutton',{name:'Giá CNY xem trước'}),{target:{value:'100'}});
  fireEvent.change(screen.getByRole('spinbutton',{name:'Số lượng xem trước'}),{target:{value:'5'}});
  fireEvent.click(screen.getByRole('button',{name:'Xem trước bản chưa lưu'}));
  await screen.findByText('Bản chưa lưu');
  expect(screen.getByText('2.135.000 đ')).toBeTruthy();
  expect(mocks.request).toHaveBeenCalledWith('preview-draft',expect.objectContaining({product_price_cny:100,quantity:5,service_type:'purchase'}));
  expect(mocks.request.mock.calls.some(c=>c[0]==='save')).toBe(false);
  fireEvent.change(screen.getByRole('spinbutton',{name:'Đơn giá khung 1'}),{target:{value:'36000'}});
  await waitFor(()=>expect(screen.queryByText('Bản chưa lưu')).toBeNull());
});
