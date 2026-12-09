import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { StrictMode } from 'react';
import { beforeEach, expect, it, vi } from 'vitest';
import { getCustomerOrderHistory } from '../../api/customerPortal.js';
import { journeyFixture, journeyOrder } from '../../test/fixtures/orderJourney.js';
import OrderJourneyHistory from './OrderJourneyHistory.jsx';
vi.mock('../../api/customerPortal.js',()=>({getCustomerOrderHistory:vi.fn()}));
const routes={tracking:'/tai-khoan/kho/tra-cuu-hanh-trinh'};
beforeEach(()=>{vi.resetAllMocks();getCustomerOrderHistory.mockResolvedValue({order_id:91,journey:journeyFixture});});
it('shares the pending request across StrictMode effect checks',async()=>{
  render(<StrictMode><OrderJourneyHistory order={journeyOrder} routes={routes}/></StrictMode>);
  await screen.findByText('Hành trình đơn hàng');
  expect(getCustomerOrderHistory).toHaveBeenCalledTimes(1);
});
it('shows the actual staff acceptance state returned by the source',async()=>{
  getCustomerOrderHistory.mockResolvedValue({order_id:91,journey:{...journeyFixture,staff_status:'Đã phân công; đang chờ nhân viên tiếp nhận.'}});
  render(<OrderJourneyHistory order={journeyOrder} routes={routes}/>);
  expect(await screen.findByText('Đã phân công; đang chờ nhân viên tiếp nhận.')).toBeInTheDocument();
  expect(screen.queryByText('Chưa có mốc xác nhận nhân viên đã tiếp nhận yêu cầu.')).not.toBeInTheDocument();
});
it('switches views, selects actual parcels and filters/sorts without additional requests',async()=>{
  render(<OrderJourneyHistory order={journeyOrder} routes={routes}/>);
  await screen.findByRole('heading',{name:'Hành trình đơn hàng'});
  expect(screen.getByRole('button',{name:'Tiến độ chính'})).toHaveAttribute('aria-pressed','true');
  expect(screen.getByText('Kho Trung Quốc ghi nhận đối khớp kiện · 2 kiện')).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button',{name:'Theo từng kiện'}));
  fireEvent.change(screen.getByLabelText('Chọn kiện'),{target:{value:'502'}});
  expect(screen.getByText('Lô đã xuất kho Trung Quốc')).toBeInTheDocument();
  expect(screen.getByRole('link',{name:'Xem hành trình vận đơn'})).toHaveAttribute('href',routes.tracking+'?code=QA-TRACK-B');
  fireEvent.click(screen.getByRole('button',{name:'Toàn bộ lịch sử'}));
  fireEvent.change(screen.getByLabelText('Loại sự kiện'),{target:{value:'payment'}});
  fireEvent.change(screen.getByLabelText('Thứ tự'),{target:{value:'asc'}});
  expect(screen.getByText('1 bản ghi')).toBeInTheDocument();
  expect(screen.getByText(/tạo\/phát hành chứng từ không xác nhận đã thu tiền/)).toBeInTheDocument();
  fireEvent.click(screen.getByText('Xem chi tiết mốc'));
  expect(screen.getByText('Bản ghi được tạo')).toBeVisible();
  expect(getCustomerOrderHistory).toHaveBeenCalledTimes(1);
});
it('renders loading, no permissions, retry and successful empty history',async()=>{
  let reject;
  getCustomerOrderHistory.mockImplementationOnce(()=>new Promise((_,r)=>{reject=r;}));
  render(<OrderJourneyHistory order={journeyOrder} routes={routes}/>);
  expect(screen.getByRole('status')).toHaveTextContent('Đang tải');
  reject({status:403});
  expect(await screen.findByRole('alert')).toHaveTextContent('Không có quyền');
  getCustomerOrderHistory.mockResolvedValueOnce({order_id:91,journey:{order_id:91,events:[],packages:[]}});
  fireEvent.click(screen.getByRole('button',{name:'Thử tải lại lịch sử'}));
  await screen.findByText('Chưa có mốc phù hợp');
  expect(getCustomerOrderHistory).toHaveBeenCalledTimes(2);
});
it('rejects a history response for a different order',async()=>{
  getCustomerOrderHistory.mockResolvedValue({order_id:92,journey:journeyFixture});
  render(<OrderJourneyHistory order={journeyOrder} routes={routes}/>);
  expect(await screen.findByRole('alert')).toHaveTextContent('Không thể tải');
  expect(screen.queryByText('QA-TRACK-A')).not.toBeInTheDocument();
});
it('keeps already-loaded data and view state when the modal tab is hidden and reopened',async()=>{
  const {rerender}=render(<OrderJourneyHistory order={journeyOrder} routes={routes}/>);
  await screen.findByText('Hành trình đơn hàng');
  fireEvent.click(screen.getByRole('button',{name:'Toàn bộ lịch sử'}));
  fireEvent.change(screen.getByLabelText('Loại sự kiện'),{target:{value:'cn'}});
  rerender(<OrderJourneyHistory order={journeyOrder} routes={routes} active={false}/>);
  rerender(<OrderJourneyHistory order={journeyOrder} routes={routes} active/>);
  await waitFor(()=>expect(getCustomerOrderHistory).toHaveBeenCalledTimes(1));
  expect(screen.getByLabelText('Loại sự kiện')).toHaveValue('cn');
});
