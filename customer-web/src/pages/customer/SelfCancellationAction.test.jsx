import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, expect, it, vi } from 'vitest';
import SelfCancellationAction from './SelfCancellationAction.jsx';
import { getSelfCancellation, selfCancelOrder } from '../../api/customerPortal.js';

vi.mock('../../api/customerPortal.js',()=>({getSelfCancellation:vi.fn(),selfCancelOrder:vi.fn()}));
const order={id:21,order_code:'QA-NEW-21',status:'pending',items:[{id:1,product_name:'QA product',quantity:2}]};
beforeEach(()=>{vi.resetAllMocks();getSelfCancellation.mockResolvedValue({can_self_cancel:true,order,confirmed_vnd:0,checks:[{key:'unpaid',passed:true,label:'Chưa có khoản thu'}]});});
it('confirms with a reason and waits for a real successful response before updating the order',async()=>{
 let resolve;selfCancelOrder.mockReturnValue(new Promise(r=>{resolve=r;}));const changed=vi.fn();render(<SelfCancellationAction order={order} routes={{support:'/ho-tro'}} onCancelled={changed}/>);
 fireEvent.click(await screen.findByRole('button',{name:'Hủy đơn hàng'}));fireEvent.change(screen.getByLabelText('Lý do hủy'),{target:{value:'Không còn nhu cầu đơn mới'}});
 const send=screen.getByRole('button',{name:'Xác nhận hủy đơn'});fireEvent.click(send);fireEvent.click(send);
 expect(selfCancelOrder).toHaveBeenCalledTimes(1);expect(changed).not.toHaveBeenCalled();expect(screen.getByRole('button',{name:'Đang kiểm tra và hủy…'})).toBeDisabled();
 resolve({cancelled:true,order:{...order,status:'cancelled'}});await screen.findByRole('status');expect(changed).toHaveBeenCalledWith(expect.objectContaining({status:'cancelled'}));
});
it('routes paid or already-started orders to CSKH instead of promising direct cancellation',async()=>{
 getSelfCancellation.mockResolvedValue({can_self_cancel:false,reason:'Đã có khoản thu confirmed, cần đối soát.'});render(<SelfCancellationAction order={order} routes={{support:'/ho-tro'}}/>);
 await screen.findByText('Đã có khoản thu confirmed, cần đối soát.');expect(screen.getByRole('link',{name:'Yêu cầu hủy đơn'})).toHaveAttribute('href','/ho-tro?order=21&type=cancel');expect(screen.queryByRole('button',{name:'Hủy đơn hàng'})).toBeNull();
});
it('preserves the request key on retry and never shows success for an API failure',async()=>{
 selfCancelOrder.mockRejectedValue(new Error('Nhân viên vừa bắt đầu mua, không thể hủy.'));render(<SelfCancellationAction order={order} routes={{support:'/ho-tro'}}/>);
 fireEvent.click(await screen.findByRole('button',{name:'Hủy đơn hàng'}));fireEvent.change(screen.getByLabelText('Lý do hủy'),{target:{value:'Yêu cầu hủy chưa mua'}});fireEvent.click(screen.getByRole('button',{name:'Xác nhận hủy đơn'}));await screen.findByRole('alert');expect(screen.queryByRole('status')).toBeNull();
 const key=selfCancelOrder.mock.calls[0][1].idempotency_key;fireEvent.click(screen.getByRole('button',{name:'Xác nhận hủy đơn'}));await waitFor(()=>expect(selfCancelOrder).toHaveBeenCalledTimes(2));expect(selfCancelOrder.mock.calls[1][1].idempotency_key).toBe(key);
});
