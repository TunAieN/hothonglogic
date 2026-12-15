import { render, screen } from '@testing-library/react';
import { expect, it } from 'vitest';
import ConsignmentPlanSummary from './ConsignmentPlanSummary.jsx';

it('shows the exact split items and independent service pricing before customer acceptance', () => {
  render(<ConsignmentPlanSummary change={{ input: { operation: 'split', transfer_services: true },
    items: [{ id: 9, product_name: 'Sản phẩm chưa gửi', quantity: 5 }], notice: 'Mỗi đơn nhận đủ và đặt cọc riêng.',
    services: [{ name: 'Đóng gỗ', version: 4, rules: { combination: 'sum', fixed_fee_vnd: '5000', minimum_fee_vnd: '30000', components: [
      { basis_unit: 'actual_kg', method: 'flat_tier', bands: [{ from: '0', to: null, unit_price_vnd: '10000' }] },
    ] } }],
  }} />);
  expect(screen.getByText('Sản phẩm chưa gửi: 5 sản phẩm')).toBeTruthy();
  expect(screen.getByText('Mỗi đơn nhận đủ và đặt cọc riêng.')).toBeTruthy();
  expect(screen.getByText('Đóng gỗ · phiên bản 4')).toBeTruthy();
  expect(screen.getByText('Phí cố định: 5.000 ₫')).toBeTruthy();
  expect(screen.getByText('Phí tối thiểu: 30.000 ₫')).toBeTruthy();
});
