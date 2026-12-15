import {beforeEach,expect,it,vi} from 'vitest';
import {render,screen,waitFor} from '@testing-library/react';
import PurchaseFeeSummary,{PurchaseFeeDisplay} from './PurchaseFeeSummary.jsx';
import {quotePurchaseFee} from '../../api/publicPricing.js';
vi.mock('../../api/publicPricing.js',async()=>({...await vi.importActual('../../api/publicPricing.js'),quotePurchaseFee:vi.fn()}));
beforeEach(()=>{vi.mocked(quotePurchaseFee).mockReset();});
it('displays the backend quote for selected products and requotes quantity changes',async()=>{
  vi.mocked(quotePurchaseFee).mockResolvedValue({product_total_vnd:1000000,exchange_rate:'2500.0000',purchase_fee:{status:'estimated',base_amount_vnd:1000000,percentage:'3.0000',final_amount_vnd:30000}});
  const {rerender}=render(<PurchaseFeeSummary items={[{reference_price_cny:'200',quantity:2}]}/>);
  await screen.findByText('30.000 đ');
  expect(quotePurchaseFee.mock.calls[0][0]).toEqual({items:[{price_cny:'200',quantity:2}]});
  vi.mocked(quotePurchaseFee).mockResolvedValue({product_total_vnd:2000000,purchase_fee:{status:'estimated',percentage:'3.0000',final_amount_vnd:60000}});
  rerender(<PurchaseFeeSummary items={[{reference_price_cny:'200',quantity:4}]}/>);
  await screen.findByText('60.000 đ');expect(screen.queryByText('30.000 đ')).toBeNull();
});
it('keeps unknown prices null and never fabricates a zero fee',async()=>{
  vi.mocked(quotePurchaseFee).mockResolvedValue({product_total_vnd:null,purchase_fee:{status:'unavailable',message:'Chưa đủ giá và tỷ giá'}});
  render(<PurchaseFeeSummary items={[{reference_price_cny:null,quantity:2}]}/>);
  await screen.findByText('Chưa đủ giá và tỷ giá');
  expect(quotePurchaseFee.mock.calls[0][0].items[0].price_cny).toBeNull();expect(screen.queryByText('0 đ')).toBeNull();
});
it('shows locked and waived states separately from not applicable',()=>{
  const {rerender}=render(<PurchaseFeeDisplay fee={{status:'waived',final_amount_vnd:0}}/>);
  expect(screen.getByText(/Được miễn/)).toBeTruthy();expect(screen.getByText('0 đ')).toBeTruthy();
  rerender(<PurchaseFeeDisplay fee={{status:'not_applicable',message:'Đơn ký gửi'}}/>);
  expect(screen.getByText(/Không áp dụng/)).toBeTruthy();expect(screen.queryByText('0 đ')).toBeNull();
});
it('shows a quote failure and does not substitute zero',async()=>{
  vi.mocked(quotePurchaseFee).mockRejectedValue(new Error('Chưa có bảng giá'));
  render(<PurchaseFeeSummary items={[{reference_price_cny:100,quantity:1}]}/>);
  await waitFor(()=>expect(screen.getByText('Chưa có bảng giá')).toBeTruthy());expect(screen.queryByText('0 đ')).toBeNull();
});
it('adds only the current API amounts in the cart subtotal and clears it while requoting',async()=>{
  vi.mocked(quotePurchaseFee).mockResolvedValue({product_total_vnd:81442,exchange_rate:4006,purchase_fee:{status:'estimated',percentage:3,final_amount_vnd:2443}});
  const footer = (subtotal) => <output data-testid="subtotal">{subtotal ?? 'unknown'}</output>;
  const {rerender}=render(<PurchaseFeeSummary variant="cart" totalLabel="20,33 CNY" items={[{reference_price_cny:20.33,quantity:1}]} footer={footer}/>);
  await waitFor(()=>expect(screen.getByTestId('subtotal').textContent).toBe('83885'));
  vi.mocked(quotePurchaseFee).mockImplementation(()=>new Promise(()=>{}));
  rerender(<PurchaseFeeSummary variant="cart" items={[{reference_price_cny:20.33,quantity:2}]} footer={footer}/>);
  expect(screen.getByTestId('subtotal').textContent).toBe('unknown');
  expect(screen.getByText('Đang tính báo giá…')).toBeTruthy();
});
it.each([
  ['unavailable', null, null, 'unknown'],
  ['not_applicable', 81442, null, 'unknown'],
  ['waived', 81442, 0, '81442'],
  ['estimated', 9000000000, 270000000, '9270000000'],
])('keeps cart subtotal honest for %s',async(status,goods,fee,expected)=>{
  vi.mocked(quotePurchaseFee).mockResolvedValue({product_total_vnd:goods,purchase_fee:{status,final_amount_vnd:fee,message:'Chưa có báo giá đầy đủ'}});
  render(<PurchaseFeeSummary variant="cart" items={[{reference_price_cny:1,quantity:1}]} footer={subtotal=><output data-testid="subtotal">{subtotal ?? 'unknown'}</output>}/>);
  await waitFor(()=>expect(screen.getAllByText(status === 'unavailable' ? 'Chưa xác định' : status === 'not_applicable' ? 'Không áp dụng' : status === 'waived' ? 'Được miễn' : 'Dự kiến').length).toBeGreaterThan(0));
  await waitFor(()=>expect(quotePurchaseFee).toHaveBeenCalled());
  await waitFor(()=>expect(screen.getByTestId('subtotal').textContent).toBe(expected));
  if (fee == null) expect(screen.queryByText('0 đ')).toBeNull();
});
it('shows an empty cart without requesting a quote or inventing a fee',async()=>{
  render(<PurchaseFeeSummary variant="cart" items={[]}/>);
  expect(screen.getByText('Chọn sản phẩm để nhận báo giá.')).toBeTruthy();
  expect(screen.queryByText('0 đ')).toBeNull();
  expect(quotePurchaseFee).not.toHaveBeenCalled();
});
it('shows cart API errors and missing exchange rates explicitly',async()=>{
  vi.mocked(quotePurchaseFee).mockRejectedValue(new Error('Không lấy được tỷ giá'));
  render(<PurchaseFeeSummary variant="cart" items={[{reference_price_cny:100,quantity:1}]} footer={subtotal=><output data-testid="subtotal">{subtotal ?? 'unknown'}</output>}/>);
  await screen.findByText('Không lấy được tỷ giá');
  expect(screen.getByTestId('subtotal').textContent).toBe('unknown');
  expect(screen.queryByText('0 đ')).toBeNull();
});
it.each(['cart','checkout'])('uses the same quote amounts for the %s presentation', async(variant)=>{
  vi.mocked(quotePurchaseFee).mockResolvedValue({product_total_vnd:6850,exchange_rate:4006,purchase_fee:{status:'estimated',base_amount_vnd:6850,percentage:3,final_amount_vnd:206}});
  render(<PurchaseFeeSummary variant={variant} totalLabel="1,71 CNY" items={[{reference_price_cny:1.71,quantity:1}]} footer={subtotal=><output>{subtotal}</output>}/>);
  await screen.findByText('206 đ');
  expect(screen.getByText(variant==='cart' ? '7056' : '7.056 đ')).toBeTruthy();
  expect(quotePurchaseFee.mock.calls[0][0]).toEqual({items:[{price_cny:1.71,quantity:1}]});
});
