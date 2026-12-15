import React from 'react';
import '../../customer-web/node_modules/@testing-library/jest-dom/vitest.js';
import { beforeEach, afterEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, screen, waitFor } from '@testing-library/react';
import { render } from './renderWithQuery';
import { FinancialAdjustmentPanel, type FinancialCase, type FinancialDocument } from '../src/pages/support-center/FinancialAdjustmentPanel';
import { FinancialPositionCard } from '../src/pages/payment-vouchers/FinancialPositionCard';
import type { PaymentVoucher } from '../src/pages/payment-vouchers/types';
const request = vi.hoisted(() => vi.fn());
vi.mock('../src/pages/support-center/api', async original => ({ ...await original<typeof import('../src/pages/support-center/api')>(), caseRequest: request }));
vi.mock('../src/providers/graphqlClient', () => ({ BACKEND_API_URL: 'http://api.example.test', getGraphqlAuthHeaders: () => ({}) }));
beforeEach(() => {
  request.mockReset(); sessionStorage.clear();
  Object.defineProperty(window, 'matchMedia', { writable: true, value: vi.fn(() => ({ matches: false, addListener() {}, removeListener() {}, addEventListener() {}, removeEventListener() {} })) });
  global.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
});
afterEach(cleanup);
const doc: FinancialDocument = { id: 9, adjustment_code: 'DC-QA-9', adjustment_type: 'credit', policy_reason: 'shop_missing', total_amount_vnd: 309000, status: 'approved', version: 3, created_by: 10, approved_by: 11, reason: 'QA independently verified shortage', items: [{ id: 1, order_id: 8, component_type: 'order_amount', amount_vnd: 300000 }, { id: 2, order_id: 8, component_type: 'purchase_fee', amount_vnd: 9000 }] };
const value = { id: 17, status: 'verifying', version: 5, attachments: [], financial_adjustment_available: true, financial_adjustments: [doc] } as unknown as FinancialCase;
const workspace = { installed: true, documents: [doc], items: [], position: { trusted: true, remaining_vnd: 235000, excess_vnd: 0, net_obligation_vnd: 1695000 } };
const run = async (work: () => Promise<unknown>) => { await work(); };

it('financial summary keeps original obligation distinct from net debt and settled money', () => {
  const voucher = { financial_position: { version: 1, original_gross_vnd: 2004000, original_payable_vnd: 744000, net_obligation_vnd: 1695000, adjustments_vnd: 309000, net_payable_vnd: 435000, net_paid_vnd: 200000, remaining_vnd: 235000, excess_vnd: 0, settled_vnd: 1460000, prepaid_vnd: 1260000, refunded_vnd: 0 }, financial_adjustments: [{ id: '9', adjustment_code: 'DC-QA-9', adjustment_type: 'credit', total_amount_vnd: 309000, status: 'posted' }] } as PaymentVoucher;
  render(<FinancialPositionCard voucher={voucher} />);
  expect(screen.getByText('Tổng nghĩa vụ gốc')).toBeVisible();expect(screen.getByText('2.004.000 đ')).toBeVisible();
  expect(screen.getByText('1.695.000 đ')).toBeVisible();expect(screen.getByText('235.000 đ')).toBeVisible();
  expect(screen.getByText(/Khoản giảm|Tiền thừa cần được xét hoàn/)).toBeVisible();
});

it('financial posting is hidden from the approving actor even when execute permission is present', async () => {
  request.mockResolvedValue(workspace);
  render(<FinancialAdjustmentPanel value={value} permissions={['refund.read', 'refund.execute']} actorId={11} busy={false} run={run} />);
  await screen.findByText('QA independently verified shortage');
  expect(screen.queryByRole('button', { name: 'Ghi sổ chứng từ đã duyệt' })).toBeNull();
});

it('financial posting preserves the durable intention after a timeout and component reload', async () => {
  let failed = false;
  request.mockImplementation(async (_path, body) => { if (!body) return workspace; if (!failed) { failed = true; throw new Error('QA timeout after commit'); } return { adjustment: { ...doc, status: 'posted' } }; });
  const guardedRun = async (work: () => Promise<unknown>) => { try { await work(); } catch { /* caller displays the transport error and allows checking the same intention */ } };
  const mount = () => render(<FinancialAdjustmentPanel value={value} permissions={['refund.read', 'refund.execute']} actorId={12} busy={false} run={guardedRun} />);
  const first = mount(); await screen.findByText('QA independently verified shortage');
  fireEvent.change(screen.getByLabelText('Căn cứ chứng từ DC-QA-9'), { target: { value: 'QA approved independent posting' } });
  fireEvent.click(screen.getByRole('button', { name: 'Ghi sổ chứng từ đã duyệt' }));
  await waitFor(() => expect(request.mock.calls.filter(([, body]) => body)).toHaveLength(1));
  const key = request.mock.calls.find(([, body]) => body)![1].idempotency_key;
  first.unmount();mount();await screen.findByText('QA independently verified shortage');
  fireEvent.change(screen.getByLabelText('Căn cứ chứng từ DC-QA-9'), { target: { value: 'QA approved independent posting' } });
  fireEvent.click(screen.getByRole('button', { name: 'Ghi sổ chứng từ đã duyệt' }));
  await waitFor(() => expect(request.mock.calls.filter(([, body]) => body)).toHaveLength(2));
  expect(request.mock.calls.filter(([, body]) => body)[1][1]).toMatchObject({ idempotency_key: key, action: 'post', version: 3 });
});
