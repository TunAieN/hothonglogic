import React from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { PaymentVouchersPage } from '../src/pages/payment-vouchers';
const mocks = vi.hoisted(() => ({ eligible: vi.fn(), vouchers: vi.fn() }));
vi.mock('../src/pages/payment-vouchers/api', async original => ({ ...await original<typeof import('../src/pages/payment-vouchers/api')>(), fetchEligiblePaymentPackages: mocks.eligible, fetchPaymentVouchers: mocks.vouchers }));
vi.mock('../src/pages/payment-vouchers/PaymentCollectionPanel', () => ({ PaymentCollectionReviews: () => null }));
vi.mock('../src/pages/payment-vouchers/GhnCodQaPanel', () => ({ GhnCodQaPanel: () => null }));
vi.mock('../src/shared/auth/Can', () => ({ Can: ({ children }: { children: React.ReactNode }) => children }));
vi.mock('@refinedev/core', () => ({ useGetIdentity: () => ({ data: { id: 'qa', role: { permissions: ['all'] } } }) }));
vi.mock('react-router', () => ({ useNavigate: () => vi.fn() }));
const deferred = <T,>() => { let resolve!: (value: T) => void; const promise = new Promise<T>(r => { resolve = r; }); return { promise, resolve }; };
const voucher = (code: string) => ({ id: code, voucher_code: code, status: 'waiting_payment', total_amount: 1000, paid_amount: 0, remaining_amount: 1000, created_at: '2026-12-09 12:00:00', customer: { id: 'qa', name: 'QA customer' } });
beforeEach(() => {
  mocks.eligible.mockReset(); mocks.vouchers.mockReset();
  Object.defineProperty(window, 'matchMedia', { writable: true, value: vi.fn(() => ({ matches: false, addListener() {}, removeListener() {}, addEventListener() {}, removeEventListener() {} })) });
  globalThis.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
});
afterEach(cleanup);

it('renders voucher rows while eligible packages are still loading', async () => {
  const pending = deferred<[]>(); mocks.eligible.mockReturnValue(pending.promise); mocks.vouchers.mockResolvedValue([voucher('QA-READY')]);
  render(<PaymentVouchersPage />);
  const row = await screen.findByText('QA-READY');
  const card = row.closest('.payment-vouchers__card--vouchers');
  expect(card).toBeTruthy();
  await waitFor(() => expect(card?.querySelector('.ant-spin-spinning')).toBeNull());
  expect(document.querySelectorAll('.ant-spin-spinning').length).toBeGreaterThan(0);
  await act(async () => { pending.resolve([]); });
});

it('keeps the independent voucher list when package loading fails and offers a retry', async () => {
  mocks.eligible.mockRejectedValueOnce(new Error('QA package failure')).mockResolvedValue([]);
  mocks.vouchers.mockResolvedValue([voucher('QA-INDEPENDENT')]); render(<PaymentVouchersPage />);
  await screen.findByText('QA package failure'); expect(await screen.findByText('QA-INDEPENDENT')).toBeTruthy();
  fireEvent.click(screen.getByRole('button', { name: 'Thử lại' }));
  await act(async () => {}); expect(mocks.eligible).toHaveBeenCalledTimes(2);
});
