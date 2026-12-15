import ServicePriceSummary from '../../components/customer/ServicePriceSummary.jsx';

export default function ConsignmentPlanSummary({ change }) {
  if (!change) return null;
  const heading = { split: 'Các sản phẩm chuyển sang đơn ký gửi mới', exclude: 'Sản phẩm shop xác nhận không giao', amend: 'Khai báo hàng hóa sau điều chỉnh' };
  return <div className="support-consignment-plan"><h4>{heading[change.input.operation]}</h4>
    <ul>{change.items.map(item => <li key={item.id}>{item.product_name}: {item.quantity} sản phẩm{item.declared_value != null ? ` · Giá trị khai báo ${item.declared_value} ${item.declared_currency || ''}` : ''}</li>)}</ul>
    <p>{change.notice}</p>
    {change.input.operation === 'split' && <p>{change.input.transfer_services ? 'Bạn đồng ý áp dụng các dịch vụ dưới đây cho đơn mới theo bảng giá đã chấp thuận.' : 'Đơn mới chưa đăng ký dịch vụ gia tăng; bạn có thể lựa chọn và xác nhận riêng sau khi tách.'}</p>}
    {(change.services || []).map((service, index) => <details key={index}><summary>{service.name} · phiên bản {service.version}</summary><ServicePriceSummary service={service} /></details>)}
  </div>;
}
