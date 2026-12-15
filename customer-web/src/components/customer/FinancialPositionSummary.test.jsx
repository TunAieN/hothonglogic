import { render, screen, cleanup } from '@testing-library/react';
import { afterEach, expect, it } from 'vitest';
import FinancialPositionSummary from './FinancialPositionSummary.jsx';
afterEach(cleanup);
it('shows the net obligation, genuine refund and remaining debt as separate amounts', () => {
  render(<FinancialPositionSummary voucher={{ financial_position: { original_gross_vnd: 2004000, adjustments_vnd: 309000, net_obligation_vnd: 1695000, prepaid_vnd: 1260000, settled_vnd: 1695000, refunded_vnd: 309000, remaining_vnd: 0, excess_vnd: 0 }, financial_adjustments: [{ id: 9, adjustment_code: 'DC-QA-9', adjustment_type: 'credit', total_amount_vnd: 309000 }] }} />);
  expect(screen.getByRole('region', { name: 'Nghĩa vụ sau điều chỉnh' })).toBeInTheDocument();
  expect(screen.getByText('Tiền thừa chờ xét hoàn')).toBeInTheDocument();
  expect(screen.getByText('Đã hoàn từ nguồn này')).toBeInTheDocument();
  expect(screen.getByText(/DC-QA-9/)).toBeInTheDocument();
});
it('does not invent financial allocation information for legacy vouchers', () => {
  const { container } = render(<FinancialPositionSummary voucher={{ total_vnd: 744000, paid_vnd: 200000 }} />);
  expect(container).toBeEmptyDOMElement();
});
