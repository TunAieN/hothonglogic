import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import ServicePriceSummary from './ServicePriceSummary.jsx';

describe('configured base increment price summary', () => {
  it('explains the approved kg versus m3 maximum without adding fees', () => {
    render(<ServicePriceSummary service={{ rules: { pricing_policy: 'wood_max_kg_m3_v1', components: [
      { basis_unit: 'actual_kg', method: 'base_increment', bands: [{ from: '0', to: null, base_fee_vnd: '70000', base_quantity: '1', increment_step: '1', unit_price_vnd: '3500' }] },
      { basis_unit: 'm3', method: 'base_increment', bands: [{ from: '0', to: '0.01', base_fee_vnd: '70000', base_quantity: '0.01', increment_step: '0.01', unit_price_vnd: '0' }] },
    ], measurement_basis: 'before_each_service', combination: 'max', rounding_method: 'CEILING', rounding_step: '1' } }} />);
    expect(screen.getByText(/chỉ thu mức cao hơn; không cộng hai mức phí/)).toBeVisible();
    expect(screen.getByText('Theo kg thực tế')).toBeVisible();
    expect(screen.getByText('Theo m³')).toBeVisible();
  });
  it('shows included quantity, increment and the correct measurement source', () => {
    render(<ServicePriceSummary service={{ rules: { components: [{ basis_unit: 'm3', method: 'base_increment',
      bands: [{ from: '0.01', to: '0.1', base_fee_vnd: '70000', base_quantity: '0.01',
        increment_step: '0.01', unit_price_vnd: '15000' }] }],
      measurement_basis: 'before_each_service', combination: 'max', rounding_method: 'CEILING', rounding_step: '1' } }} />);
    expect(screen.getByText(/Phí cơ sở.*bước tăng thêm/)).toBeInTheDocument();
    expect(screen.getByText(/Chống sốc theo thông số ban đầu; đóng gỗ theo sau chống sốc/)).toBeInTheDocument();
    expect(screen.getByText(/cho 0,?01|cho 0.01/)).toBeInTheDocument();
  });
});
