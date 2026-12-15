import {afterEach,beforeEach,expect,test,vi} from 'vitest';
import {cleanup,fireEvent,render,screen,waitFor} from '@testing-library/react';
import {PurchaseFeeTab} from '../src/pages/shipping-rates/PurchaseFeeTab';
const card={id:12,name:'Biểu phí QA',version:2,status:'published',effective_from:'2026-12-11T00:00:00Z',effective_to:null,details:[{amount_from_vnd:0,amount_to_vnd:null,percentage:'3.0000'}]};
beforeEach(()=>{
  Object.defineProperty(window,'matchMedia',{writable:true,value:vi.fn(()=>({matches:false,addListener(){},removeListener(){},addEventListener(){},removeEventListener(){}}))});
  globalThis.ResizeObserver=class{observe(){}unobserve(){}disconnect(){}};
});
afterEach(()=>{cleanup();vi.unstubAllGlobals();});
test('read-only users inspect and preview backend fees without editing published cards',async()=>{
  const fetcher=vi.fn().mockResolvedValue({ok:true,json:async()=>({enabled:false,installed:true,can_edit:false,can_publish:false,cards:[card],audit:[]})});vi.stubGlobal('fetch',fetcher);
  render(<PurchaseFeeTab/>);await screen.findByText('Biểu phí QA');
  expect(screen.queryByRole('button',{name:'Tạo phiên bản'})).toBeNull();expect(screen.queryByRole('button',{name:'Ngừng áp dụng'})).toBeNull();
  fireEvent.click(screen.getByRole('button',{name:'Chi tiết / Tính thử'}));
  fetcher.mockResolvedValue({ok:true,json:async()=>({gross_amount_vnd:12345})});
  fireEvent.change(screen.getByRole('spinbutton',{name:'Tiền hàng tính thử'}),{target:{value:'1000000'}});fireEvent.click(screen.getByRole('button',{name:'Tính phí'}));
  await screen.findByText('12.345 đ');
  await waitFor(()=>expect(fetcher.mock.calls.at(-1)?.[0]).toContain('/api/purchase-fees/preview'));
  expect(JSON.parse(fetcher.mock.calls.at(-1)?.[1].body)).toEqual({card_id:12,base_amount_vnd:1000000});
});
test('published rates offer a new version instead of draft editing',async()=>{
  vi.stubGlobal('fetch',vi.fn().mockResolvedValue({ok:true,json:async()=>({enabled:true,installed:true,can_edit:true,can_publish:false,cards:[card],audit:[]})}));
  render(<PurchaseFeeTab/>);await screen.findByText('Biểu phí QA');
  expect(screen.getByRole('button',{name:'Phiên bản mới'})).toBeTruthy();expect(screen.queryByRole('button',{name:'Sửa nháp'})).toBeNull();expect(screen.queryByRole('button',{name:'Công bố'})).toBeNull();
});
