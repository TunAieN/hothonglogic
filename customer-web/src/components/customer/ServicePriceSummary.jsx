import { formatVnd } from '../../utils/customerFormatters.js';
import styles from '../../pages/customer/ConsignmentWorkspace.module.css';

const basisLabels = { item: 'sản phẩm', actual_kg: 'kg thực tế', m3: 'm³', package: 'kiện', volumetric_kg: 'kg quy đổi', chargeable_kg: 'kg tính cước' };
const stages = { initial: 'Cân đo ban đầu trước gia cố', before_service: 'Cân đo trước dịch vụ cụ thể', final: 'Cân đo cuối cùng sau các dịch vụ' };

export default function ServicePriceSummary({ service }) {
  const rules = service.rules;
  return <div className={styles.priceSummary}>
    {rules.components.map(component => {
      const basis = basisLabels[component.basis_unit] || component.basis_unit;
      return <div key={component.basis_unit}>
        <strong>Theo {basis}</strong>
        <span>{component.method === 'progressive' ? 'Tính lũy tiến theo số lượng thực hiện' : 'Áp dụng đơn giá của bậc đạt được'}</span>
        {component.bands.map(band => <div className={styles.priceRow} key={band.from}>
          <span>Trên {band.from}{band.to == null ? '' : ` đến ${band.to}`}</span>
          <b>{formatVnd(band.unit_price_vnd)}/{basis}</b>
        </div>)}
      </div>;
    })}
    {Number(rules.minimum_fee_vnd) > 0 && <p>Phí tối thiểu: {formatVnd(rules.minimum_fee_vnd)}</p>}
    {Number(rules.fixed_fee_vnd) > 0 && <p>Phí cố định: {formatVnd(rules.fixed_fee_vnd)}</p>}
    {rules.combination === 'max' && rules.components.length > 1 && <p>Lấy mức cao hơn giữa các cách tính.</p>}
    <p>Thông số tính phí: {stages[rules.measurement_basis] || 'Chưa xác định'}.</p>
    <p>Làm tròn theo bước {formatVnd(rules.rounding_step)} · {rules.rounding_method === 'CEILING' ? 'làm tròn lên' : 'gần nhất, 0,5 lên'}.</p>
    <p>Phí được xác định theo thực tế và bảng giá bạn chấp thuận.</p>
  </div>;
}
