import { Alert, Card, Checkbox, Input, Select, Space, Typography } from 'antd';
import type { ValueAddedOption, ValueAddedRequest } from './staffCheckoutApi';

export function StaffValueAddedSelection({ options, selected, onChange, disabled, items }: { options: ValueAddedOption[]; selected: ValueAddedRequest[]; onChange: (value: ValueAddedRequest[]) => void; disabled: boolean; items: string[] }) {
  if (!options.length) return null;
  return <Card className="sc-card" title="Dịch vụ gia tăng theo yêu cầu khách"><Typography.Paragraph type="secondary">Chỉ đăng ký dịch vụ khách đã đồng ý; lưu căn cứ chấp thuận. Phí được tính theo thực tế và thu khi quyết toán.</Typography.Paragraph><Space orientation="vertical" style={{ width: '100%' }}>{options.map(service => {
    const request = selected.find(row => row.service_id === service.service_id);
    return <div key={service.service_id}><Checkbox disabled={disabled} checked={!!request} onChange={event => onChange(event.target.checked ? [...selected, { service_id: service.service_id, rate_card_id: service.rate_card_id, scope: 'order', item_ids: [], consent_evidence: '' }] : selected.filter(row => row.service_id !== service.service_id))}>{service.name} · Giá phiên bản {service.version}</Checkbox>
      <details><summary>Xem bảng giá</summary>{service.rules.components.map(component => <div key={component.basis_unit}><Typography.Text strong>{({ item: 'Sản phẩm', actual_kg: 'Kg thực tế', m3: 'Thể tích m³', package: 'Kiện' } as Record<string, string>)[component.basis_unit] || component.basis_unit}</Typography.Text>{component.bands.map((band, i) => <p key={i}>Trên {band.from}{band.to ? ` đến ${band.to}` : ''}: {Number(band.unit_price_vnd).toLocaleString('vi-VN')} VNĐ/đơn vị</p>)}</div>)}<p>Phí tối thiểu: {Number(service.rules.minimum_fee_vnd).toLocaleString('vi-VN')} VNĐ. {service.rules.combination === 'max' ? 'Lấy mức cao hơn giữa các cách tính.' : 'Cộng các thành phần đã cấu hình.'}</p></details>
      {request && <>
        {items.length > 1 && <Checkbox disabled={disabled} checked={request.scope === 'order'} onChange={event => onChange(selected.map(row =>
          row.service_id === service.service_id ? { ...row, scope: event.target.checked ? 'order' : 'items', item_positions: [], consent_evidence: '' } : row
        ))}>Áp dụng toàn đơn</Checkbox>}
        {request.scope === 'items' && <Select mode="multiple" style={{ width: '100%' }} disabled={disabled}
          aria-label={`Sản phẩm áp dụng ${service.name}`} placeholder="Chọn sản phẩm khách đã đồng ý"
          options={items.map((label, value) => ({ label: `${value + 1}. ${label}`, value }))} value={request.item_positions ?? []}
          onChange={item_positions => onChange(selected.map(row => row.service_id === service.service_id ? { ...row, item_positions, consent_evidence: '' } : row))} />}
        <Input.TextArea aria-label={`Căn cứ khách đồng ý ${service.name}`} disabled={disabled} maxLength={2000}
          placeholder="Căn cứ khách đã chấp thuận phạm vi và bảng giá (tin nhắn, cuộc gọi đã xác nhận…)" value={request.consent_evidence}
          onChange={event => onChange(selected.map(row => row.service_id === service.service_id ? { ...row, consent_evidence: event.target.value } : row))} />
        {request.rate_card_id !== service.rate_card_id && <Alert type="warning" title="Bảng giá đã thay đổi. Xác nhận lại với khách và chọn lại dịch vụ." />}
      </>}
    </div>;
  })}</Space></Card>;
}
