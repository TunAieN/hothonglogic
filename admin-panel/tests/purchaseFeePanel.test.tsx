import React from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { PurchaseFeePanel, type Fee } from '../src/pages/orders/components/PurchaseFeePanel';
import { feeRequest } from '../src/pages/shipping-rates/purchaseFeeApi';
vi.mock('../src/pages/shipping-rates/purchaseFeeApi',()=>({feeRequest:vi.fn()}));
beforeEach(()=>{
  vi.clearAllMocks();
  Object.defineProperty(window,'matchMedia',{writable:true,value:vi.fn(()=>({matches:false,addListener(){},removeListener(){},addEventListener(){},removeEventListener(){}}))});
  vi.stubGlobal('ResizeObserver',class{observe(){}unobserve(){}disconnect(){}});
});
afterEach(()=>{cleanup();vi.unstubAllGlobals();});
const fee:Fee={status:'confirmed',rate_card_name:'Biểu phí tiêu chuẩn',version:1,percentage:'3.0000',base_amount_vnd:12058,gross_amount_vnd:362,discount_amount_vnd:0,final_amount_vnd:362,band:{amount_from_vnd:0,amount_to_vnd:2000000},financial:{original_goods_vnd:12058,goods_reduction_vnd:0,net_goods_vnd:12058,original_fee_vnd:362,fee_reduction_vnd:0,net_fee_vnd:362,position:{trusted:true,stage:'advance',remaining_vnd:0,excess_vnd:0},documents:[]}};
it('keeps the fee action in the separate footer while retaining financial content and the same modal',async()=>{
  vi.mocked(feeRequest).mockResolvedValue(fee);
  const footer=document.createElement('footer');document.body.append(footer);
  try{
    const view=render(<PurchaseFeePanel orderId="3318" footerContainer={footer}/>);
    const action=await within(footer).findByRole('button',{name:/Xem chi tiết phí/});
    expect(within(view.container).queryByRole('button',{name:/Xem chi tiết phí/})).toBeNull();
    expect(within(view.container).getByRole('region',{name:'Trạng thái công nợ'})).toBeTruthy();
    fireEvent.click(action);
    expect(screen.getByRole('dialog',{name:'Chi tiết phí mua hộ'})).toBeTruthy();
    expect(feeRequest).toHaveBeenCalledExactlyOnceWith('orders/3318');
  }finally{cleanup();footer.remove();}
});
it('keeps the summary compact and opens all fee details without submitting or requoting',async()=>{
  vi.mocked(feeRequest).mockResolvedValue(fee);
  render(<PurchaseFeePanel orderId="3318"/>);
  const compact=within(await screen.findByRole('region',{name:'Phí mua hộ'}));
  expect(compact.getByText('362 đ')).toBeTruthy();expect(compact.getByText('3%')).toBeTruthy();
  expect(compact.queryByText('3.0000%')).toBeNull();expect(compact.getByText('Đã xác nhận')).toBeTruthy();
  expect(screen.queryByText('Giảm tiền hàng đã ghi sổ')).toBeNull();
  fireEvent.click(screen.getByRole('button',{name:/Xem chi tiết phí/}));
  const modal=within(screen.getByRole('dialog',{name:'Chi tiết phí mua hộ'}));
  expect(modal.getByText('Giảm tiền hàng đã ghi sổ')).toBeTruthy();expect(modal.getByText('Phí mua hộ ban đầu')).toBeTruthy();
  expect(modal.getByText(/Biểu phí tiêu chuẩn/)).toBeTruthy();expect(modal.getByText(/không đồng nghĩa với đã thanh toán phí/)).toBeTruthy();
  expect(feeRequest).toHaveBeenCalledExactlyOnceWith('orders/3318');
});
it('does not equate a zero deposit-voucher balance with final payment and hides zero excess',async()=>{
  vi.mocked(feeRequest).mockResolvedValue(fee);render(<PurchaseFeePanel orderId="3318"/>);
  const position=within(await screen.findByRole('region',{name:'Trạng thái công nợ'}));
  expect(position.getByText(/Chưa phát hành phiếu thanh toán cuối/)).toBeTruthy();
  expect(position.queryByText('Tiền thừa xét hoàn')).toBeNull();
  expect(position.getByText('0 đ').closest('.is-settled-vouchers')).toBeNull();
});
it('shows real adjustments and excess while retaining adjustment documents in details',async()=>{
  vi.mocked(feeRequest).mockResolvedValue({...fee,financial:{...fee.financial!,goods_reduction_vnd:1000,net_goods_vnd:11058,fee_reduction_vnd:100,net_fee_vnd:262,position:{trusted:true,stage:'settlement',remaining_vnd:0,excess_vnd:800},documents:[{id:1,adjustment_code:'DC-QA',support_case_id:10,total_amount_vnd:1100,adjustment_type:'credit'}]}});
  render(<PurchaseFeePanel orderId="3318"/>);await screen.findByText(/Có điều chỉnh/);
  expect(screen.getByText('800 đ')).toBeTruthy();expect(screen.getByText('262 đ')).toBeTruthy();
  fireEvent.click(screen.getByRole('button',{name:/Xem chi tiết phí/}));
  expect(screen.getByRole('link',{name:'DC-QA'}).getAttribute('href')).toBe('/customer-support?case=10');
});
it.each([['estimated','Dự kiến'],['not_applicable','Không áp dụng'],['disabled','Chưa kích hoạt'],['unavailable','Chưa xác định']])('keeps %s unknown amounts unknown',async(status,label)=>{
  vi.mocked(feeRequest).mockResolvedValue({status});render(<PurchaseFeePanel orderId="3318"/>);
  const compact=within(await screen.findByRole('region',{name:'Phí mua hộ'}));
  expect(compact.getAllByText(label).length).toBeGreaterThan(0);expect(compact.queryByText('0 đ')).toBeNull();
});
it('preserves meaningful decimal percentages and distrusts an unverified zero balance',async()=>{
  vi.mocked(feeRequest).mockResolvedValue({...fee,percentage:'3.1234',financial:{...fee.financial!,position:{trusted:false,remaining_vnd:0}}});
  render(<PurchaseFeePanel orderId="3318"/>);
  expect(await screen.findByText('3,1234%')).toBeTruthy();
  const position=within(screen.getByRole('region',{name:'Trạng thái công nợ'}));
  expect(position.getByText('Chưa xác định')).toBeTruthy();expect(position.queryByText('0 đ')).toBeNull();
});
