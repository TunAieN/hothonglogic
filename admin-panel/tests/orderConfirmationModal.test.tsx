import React, { type ComponentProps } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { OrderConfirmationModal, type DepositPolicyPreview } from '../src/pages/orders/components/OrderConfirmationModal';
import type { Order } from '../src/shared/types';

const { feePanel } = vi.hoisted(() => ({ feePanel: vi.fn(() => <div>Phí mua hộ</div>) }));
vi.mock('../src/pages/orders/components/PurchaseFeePanel', () => ({ PurchaseFeePanel: feePanel }));
beforeEach(() => {
  vi.clearAllMocks();
  Object.defineProperty(window, 'matchMedia', { writable: true, value: vi.fn(() => ({ matches: false, addListener() {}, removeListener() {}, addEventListener() {}, removeEventListener() {} })) });
  vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
});
afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

const props = (): ComponentProps<typeof OrderConfirmationModal> => ({
  open: true, loading: false, policiesLoading: false, previewLoading: false,
  order: { id: '3318', order_code: 'QA-MODAL-3318', customer: { name: 'Khách QA' }, items: [{ id: '1', product_name: 'Sản phẩm QA', quantity: 2, price_cny: 10 }] } as Order,
  policies: [{ id: '1', code: 'low', name: 'Thấp', priority: 1, requires_manager_approval: false, is_active: true }],
  preview: { vip_name: 'VIP QA', qualified_spend_vnd: 1000000, vip_policy_enabled: false, recommended_percent: 70, fallback_percent: 70, product_total_cny: 20, exchange_rate: 4000, product_total_vnd: 80000, deposit_amount_vnd: 56000, can_calculate: true, calculation_message: 'Số tiền đặt cọc do backend tính.', can_approve_exception: false } as DepositPolicyPreview,
  riskLevel: 'low', riskReason: 'Đã kiểm tra shop và giá sản phẩm', waiveDeposit: false, exceptionReason: '',
  evidence: { seller_checked: true, product_checked: true, anomaly_checked: true, returns_checked: true },
  onRiskLevelChange: vi.fn(), onRiskReasonChange: vi.fn(), onWaiveDepositChange: vi.fn(), onExceptionReasonChange: vi.fn(), onEvidenceChange: vi.fn(), onRetry: vi.fn(), onCancel: vi.fn(), onConfirm: vi.fn(),
});

it('omits the fee panel while keeping deposit preview, products and confirmation callbacks', () => {
  const input = props();
  render(<OrderConfirmationModal {...input} />);
  expect(feePanel).not.toHaveBeenCalled();
  expect(screen.queryByText('Phí mua hộ')).toBeNull();
  expect(screen.getByText('QA-MODAL-3318')).toBeTruthy();
  expect(screen.getByText('Khách QA')).toBeTruthy();
  expect(screen.getByText('Tiêu chí đánh giá')).toBeTruthy();
  expect(screen.getByText('Tính toán mức đặt cọc')).toBeTruthy();
  expect(screen.getByText(/56\.000/)).toBeTruthy();
  expect(screen.getByText('Danh sách sản phẩm (1)')).toBeTruthy();
  const confirm = screen.getByRole('button', { name: /Xác nhận & tạo yêu cầu cọc/ });
  expect((confirm as HTMLButtonElement).disabled).toBe(false);
  fireEvent.click(confirm);
  expect(input.onConfirm).toHaveBeenCalledOnce();
  fireEvent.click(screen.getByRole('button', { name: 'Hủy' }));
  expect(input.onCancel).toHaveBeenCalledOnce();
});

it('preserves risk validation and loading protection after removing the fee presentation', () => {
  const input = props();
  const { rerender } = render(<OrderConfirmationModal {...input} riskReason="" />);
  expect((screen.getByRole('button', { name: /Xác nhận & tạo yêu cầu cọc/ }) as HTMLButtonElement).disabled).toBe(true);
  expect(screen.getByText('Nhập căn cứ đánh giá rủi ro tối thiểu 10 ký tự.')).toBeTruthy();
  rerender(<OrderConfirmationModal {...input} loading />);
  expect((screen.getByRole('button', { name: /Xác nhận & tạo yêu cầu cọc/ }) as HTMLButtonElement).disabled).toBe(true);
  expect((screen.getByRole('button', { name: 'Hủy' }) as HTMLButtonElement).disabled).toBe(true);
  expect(input.onConfirm).not.toHaveBeenCalled();
  expect(feePanel).not.toHaveBeenCalled();
});
it('keeps absent preview data unknown and blocks confirmation without showing a zero total or disabled VIP policy', () => {
  const input=props();
  input.order={...input.order!, items:[{id:'1',product_name:'Sản phẩm QA',quantity:1,price_cny:3.01}]} as Order;
  render(<OrderConfirmationModal {...input} preview={null} previewError="Backend trả phản hồi rỗng (HTTP 200)." />);
  expect(screen.queryByText('Chính sách VIP: Chưa kích hoạt')).toBeNull();
  expect(screen.queryByText('Chưa cấu hình')).toBeNull();
  expect(screen.queryByText(/0,00 CNY/)).toBeNull();
  expect(screen.getAllByText(/3,01/).length).toBeGreaterThan(0);
  expect((screen.getByRole('button',{name:/Xác nhận & tạo yêu cầu cọc/}) as HTMLButtonElement).disabled).toBe(true);
  fireEvent.click(screen.getByRole('button',{name:'Thử lại'}));
  expect(input.onRetry).toHaveBeenCalledOnce();
  expect(input.onConfirm).not.toHaveBeenCalled();
});
it('recovers from loading/error through a successful retry and can close and reopen without the fee panel', () => {
  const input=props();
  const {rerender}=render(<OrderConfirmationModal {...input} preview={null} previewLoading />);
  expect((screen.getByRole('button',{name:/Xác nhận & tạo yêu cầu cọc/}) as HTMLButtonElement).disabled).toBe(true);
  rerender(<OrderConfirmationModal {...input} preview={null} previewError="Mất kết nối backend" />);
  fireEvent.click(screen.getByRole('button',{name:'Thử lại'}));
  expect(input.onRetry).toHaveBeenCalledOnce();
  rerender(<OrderConfirmationModal {...input} />);
  expect((screen.getByRole('button',{name:/Xác nhận & tạo yêu cầu cọc/}) as HTMLButtonElement).disabled).toBe(false);
  rerender(<OrderConfirmationModal {...input} open={false} />);
  rerender(<OrderConfirmationModal {...input} />);
  expect(screen.getByText(/56\.000/)).toBeTruthy();
  expect(feePanel).not.toHaveBeenCalled();
});
it('displays an active VIP policy and updates the backend amount when the risk preview changes', () => {
  const input=props();
  const preview={...input.preview!,vip_name:'Bronze',vip_policy_enabled:true,vip_effective_percent:60,risk_surcharge_percent:5,product_total_cny:3.01,exchange_rate:4006,product_total_vnd:12058,recommended_percent:65,deposit_amount_vnd:7838};
  const {rerender}=render(<OrderConfirmationModal {...input} preview={preview} />);
  expect(screen.getByText('Chính sách VIP: Đang hoạt động')).toBeTruthy();
  expect(screen.getAllByText(/3,01/).length).toBeGreaterThan(0);
  expect(screen.getByText('4.006 VND/CNY')).toBeTruthy();
  expect(screen.getByText(/7\.838/)).toBeTruthy();
  rerender(<OrderConfirmationModal {...input} riskLevel="high" preview={{...preview,recommended_percent:80,deposit_amount_vnd:9646}} />);
  expect(screen.queryByText(/7\.838/)).toBeNull();
  expect(screen.getByText(/9\.646/)).toBeTruthy();
  expect(input.onConfirm).not.toHaveBeenCalled();
});
