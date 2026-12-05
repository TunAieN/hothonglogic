import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import { beforeEach, expect, it, vi } from 'vitest';
import WalletLedger from './WalletLedger.jsx';
import { getCustomerLedger } from '../../api/customerPortal.js';

vi.mock('../../api/customerPortal.js', () => ({ getCustomerLedger: vi.fn() }));
beforeEach(() => vi.clearAllMocks());
it('shows refunds with their original case link and keeps debit signs correct', async () => {
  getCustomerLedger.mockResolvedValue({ data: [
    { id: 1, type: 'refund', amount_vnd: 400000, balance_after_vnd: 450000, description: 'Hoàn yêu cầu hỗ trợ', refund_reference: 'VT-RF-1', support_case_id: 9 },
    { id: 2, type: 'debit', amount_vnd: 200000, balance_after_vnd: 250000, description: 'Thanh toán phiếu' },
  ], meta: { current_page: 1, last_page: 2 } });
  render(<WalletLedger balanceVersion={450000} />);
  expect(await screen.findByText('VT-RF-1')).toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'Xem yêu cầu hỗ trợ' })).toHaveAttribute('href', '/tai-khoan/ho-tro/?case=9');
  expect(screen.getByText(/−200\.000/)).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Trang sau' }));
  await waitFor(() => expect(getCustomerLedger).toHaveBeenLastCalledWith({ page: 2, per_page: 20 }));
});
it('shows an API error and allows retry without manufacturing ledger rows', async () => {
  getCustomerLedger.mockRejectedValueOnce(new Error('Không tải được số dư')).mockResolvedValueOnce({ data: [], meta: { current_page: 1, last_page: 1 } });
  render(<WalletLedger balanceVersion={0} />);
  expect(await screen.findByRole('alert')).toHaveTextContent('Không tải được số dư');
  fireEvent.click(screen.getByRole('button', { name: 'Làm mới số dư' }));
  expect(await screen.findByText('Chưa có biến động số dư.')).toBeInTheDocument();
});
