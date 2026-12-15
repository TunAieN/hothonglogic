import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { PaymentVouchersPage } from '../src/pages/payment-vouchers';

const mocks=vi.hoisted(()=>({eligible:vi.fn(),quote:vi.fn(),preview:vi.fn(),create:vi.fn()}));
vi.mock('../src/pages/payment-vouchers/api',async original=>({...await original<typeof import('../src/pages/payment-vouchers/api')>(),
  fetchEligiblePaymentPackages:mocks.eligible, fetchPaymentVouchers:async()=>[], fetchDefaultPaymentAccount:async()=>null,
  fetchCustomerAddresses:async()=>[],fetchGhnShippingQuote:mocks.quote,previewPaymentVoucher:mocks.preview,createPaymentVoucher:mocks.create,
  getPaymentErrorMessage:(e:Error)=>e.message,
}));
vi.mock('../src/pages/payment-vouchers/PaymentCollectionPanel',()=>({PaymentCollectionReviews:()=>null}));
vi.mock('../src/pages/payment-vouchers/GhnCodQaPanel',()=>({GhnCodQaPanel:()=>null}));
vi.mock('../src/shared/auth/Can',()=>({Can:({children})=>children}));
vi.mock('@refinedev/core',()=>({useGetIdentity:()=>({data:{id:'qa',role:{permissions:['all']}}})}));
vi.mock('react-router',()=>({useNavigate:()=>vi.fn()}));
const address={receiver_name:'QA',receiver_phone:'0900000012',province_code:'201',province_name:'QA',district_code:'1482',district_name:'QA',ward_code:'1A0607',ward_name:'QA',address_line:'QA address',full_address:'QA address',is_default:true};
const pkg={id:'qa',tracking_number_snapshot:'QA-GHN',actual_weight:1,actual_length:10,actual_width:10,actual_height:10,inspection_status:'inspected',
  receipt:{warehouse:{id:'1',name:'QA warehouse',address:'QA pickup'}},
  cn_package:{order:{id:'order',order_code:'QA-ORDER',product_total_vnd:12058,deposit_paid_amount_vnd:7838,customer:{id:'qa-customer',name:'QA'},
    deliveryRequest:{checkout_method:'prepaid',checkout_version:1,delivery_method:'delivery',address}}}};
const fee={total:38500,service_fee:38500,insurance_fee:0,service_id:200,service_type_id:2,service_name:'QA service'};
const preview=(amount=0)=>({customer:{id:'qa-customer',name:'QA'},packages:[],product_total:12058,order_total:12058,purchase_fee_total:362,
  weight_shipping_total:35000,delivery_fee_total:amount,china_domestic_shipping_total:0,china_domestic_shipping_pending:[],china_domestic_shipping_items:[],
  additional_charge_total:0,gross_total:47420+amount,deposit_applied:7838,customer_credit_available:0,customer_credit_applied:0,total_amount:39582+amount,remaining_amount:39582+amount});
beforeEach(()=>{
  HTMLElement.prototype.scrollTo=vi.fn();
  Object.defineProperty(window,'matchMedia',{writable:true,value:vi.fn(()=>({matches:false,addListener(){},removeListener(){},addEventListener(){},removeEventListener(){}}))});
  globalThis.ResizeObserver=class{observe(){}unobserve(){}disconnect(){}};
  mocks.eligible.mockReset().mockResolvedValue([pkg]);mocks.quote.mockReset().mockResolvedValue(fee);
  mocks.preview.mockReset().mockImplementation(async(_ids,_surcharges,amount)=>preview(amount));mocks.create.mockReset();
});
afterEach(cleanup);
async function open(){
  render(<PaymentVouchersPage/>);
  const row=(await screen.findByText('QA-GHN')).closest('tr')!;
  fireEvent.click(within(row).getByRole('checkbox'));
  const createButton=screen.getAllByRole('button',{name:'Tạo phiếu thanh toán'})[0];
  await waitFor(()=>expect(createButton.disabled).toBe(false));
  fireEvent.click(createButton);
  fireEvent.click(screen.getByRole('button',{name:/Tiếp tục/}));
  await screen.findByText('Phí nội địa VN (GHN)');
}
const quoteRow=()=>screen.getByText('Phí nội địa VN (GHN)').closest('.payment-vouchers__wizard-info-row')!;
test('unknown fee stays unknown on failure; retry uses entered dimensions and updates total once',async()=>{
  mocks.quote.mockRejectedValueOnce(new Error('GHN mất kết nối')).mockResolvedValue(fee);
  await open();
  expect(quoteRow().textContent).toContain('Chưa xác định');
  expect(screen.getByRole('button',{name:/Tiếp tục/}).disabled).toBe(true);
  fireEvent.click(screen.getByRole('button',{name:/Tính phí vận chuyển/}));
  await screen.findByText('GHN mất kết nối');
  expect(quoteRow().textContent).toContain('Chưa xác định');
  fireEvent.change(screen.getByLabelText('Dài (cm)'),{target:{value:'30'}});
  fireEvent.click(screen.getByRole('button',{name:'Thử lại'}));
  await screen.findByText(/Đã lấy cước từ GHN/);
  expect(mocks.quote.mock.lastCall[0]).toMatchObject({length_cm:30,width_cm:10,height_cm:10,package_ids:['qa']});
  expect(quoteRow().textContent).toContain('38.500');
  expect(screen.getByText('Còn phải thanh toán').parentElement?.textContent).toContain('78.082');
  await waitFor(()=>expect(screen.getByRole('button',{name:/Tiếp tục/}).disabled).toBe(false));
  fireEvent.change(screen.getByLabelText('Cao (cm)'),{target:{value:'20'}});
  await waitFor(()=>expect(quoteRow().textContent).toContain('Chưa xác định'));
  expect(screen.getByRole('button',{name:/Tiếp tục/}).disabled).toBe(true);
  expect(mocks.create).not.toHaveBeenCalled();
});
test('late quote cannot revive a quote invalidated during the request',async()=>{
  let resolve!:(value:typeof fee)=>void;
  mocks.quote.mockReturnValue(new Promise(r=>{resolve=r;}));
  await open();fireEvent.click(screen.getByRole('button',{name:/Tính phí vận chuyển/}));
  await screen.findByLabelText('Đang tính phí GHN');
  fireEvent.change(screen.getByLabelText('Cao (cm)'),{target:{value:'20'}});
  await act(async()=>resolve(fee));
  expect(quoteRow().textContent).toContain('Chưa xác định');
  expect(screen.queryByText(/Đã lấy cước từ GHN/)).toBeNull();
});
test('a confirmed zero quote is valid, and the next step remains available',async()=>{
  mocks.quote.mockResolvedValue({...fee,total:0,service_fee:0});
  await open();fireEvent.click(screen.getByRole('button',{name:/Tính phí vận chuyển/}));
  await screen.findByText(/Đã lấy cước từ GHN/);
  expect(quoteRow().textContent).toContain('0 đ');
  fireEvent.click(screen.getByRole('button',{name:/Tiếp tục/}));
  await screen.findByRole('button',{name:/Tính lại tiền/});
  expect(screen.getByRole('button',{name:/Tiếp tục/}).disabled).toBe(false);
});
test('warehouse pickup remains available without requesting a carrier fee',async()=>{
  const choice={...pkg.cn_package.order.deliveryRequest,delivery_method:'pickup_at_warehouse',checkout_method:'pickup'};
  mocks.eligible.mockResolvedValue([{...pkg,cn_package:{order:{...pkg.cn_package.order,deliveryRequest:choice}}}]);
  await open();
  expect(quoteRow().textContent).toContain('0 đ');
  expect(screen.getByRole('button',{name:/Tiếp tục/}).disabled).toBe(false);
  expect(mocks.quote).not.toHaveBeenCalled();
});

test('VAS preview shows each selected package fee and includes it once in the provisional total',async()=>{
  const choice={...pkg.cn_package.order.deliveryRequest,delivery_method:'pickup_at_warehouse',checkout_method:'pickup'};
  mocks.eligible.mockResolvedValue([{...pkg,cn_package:{order:{...pkg.cn_package.order,deliveryRequest:choice}}}]);
  mocks.preview.mockResolvedValue({...preview(),vas_total:21000,vas_items:[
    {id:'shock',cn_package_id:'17653',service_name:'Chống sốc',amount_vnd:7000},
    {id:'wood',cn_package_id:'17653',service_name:'Đóng gỗ',amount_vnd:14000},
  ],gross_total:68420,total_amount:60582,remaining_amount:60582});
  await open();
  expect(screen.getByText('Chống sốc · kiện #17653').parentElement?.textContent).toContain('7.000');
  expect(screen.getByText('Đóng gỗ · kiện #17653').parentElement?.textContent).toContain('14.000');
  expect(screen.getByText('Tổng phí dịch vụ gia tăng').parentElement?.textContent).toContain('21.000');
  expect(screen.getByText('Tổng tạm tính').parentElement?.textContent).toContain('68.420');
  expect(mocks.create).not.toHaveBeenCalled();
});
test('invalid fee response is retryable and never treated as free shipping',async()=>{
  mocks.quote.mockResolvedValue({...fee,total:NaN});
  await open();fireEvent.click(screen.getByRole('button',{name:/Tính phí vận chuyển/}));
  await screen.findByText('GHN chưa trả tổng phí hợp lệ. Vui lòng thử lại.');
  expect(quoteRow().textContent).toContain('Chưa xác định');
  expect(screen.getByRole('button',{name:/Tiếp tục/}).disabled).toBe(true);
  expect(screen.getByRole('button',{name:'Thử lại'})).toBeTruthy();
});
