import { useState } from 'react';
import { Alert, Button, Card, Checkbox, Input, InputNumber, Select, Space, Spin, Typography } from 'antd';
import { consignmentApi } from '../consignments/api';

export type ConsignmentChangeInput = { operation?: 'amend' | 'split' | 'exclude'; expected_version?: number; split_item_ids?: number[]; transfer_services?: boolean;
  preserve_advance?: boolean;
  exclude_item_ids?: number[]; shop_confirmed_non_delivery?: boolean;
  items?: { id: number; product_name: string; quantity: number; declared_value?: string | null; declared_currency?: string | null }[] };
type Source = { detail?: { declaration_version: number } | null; has_service_work?: boolean; has_paid_shipping_advance?: boolean; order: { items: { id: number; product_name: string; quantity: number }[] };
  declared_items?: { order_item_id: number; declared_value?: string | null; declared_currency?: string | null }[];
  services: { status: string; price_snapshot: { name: string; version: number; rules: { minimum_fee_vnd: string; fixed_fee_vnd: string } } }[] };

export function ConsignmentChangeComposer({ orderId, value, onChange }: { orderId?: number; value?: ConsignmentChangeInput; onChange?: (value?: ConsignmentChangeInput) => void }) {
  const [source, setSource] = useState<Source>();
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const load = async () => {
    if (!orderId) return;
    setLoading(true); setError(''); onChange?.({});
    try {
      const data = await consignmentApi<Source>(`/orders/${orderId}`);
      if (!data.detail) throw new Error('Chức năng này chỉ dùng cho đơn ký gửi.');
      setSource(data);
      onChange?.({ operation: data.has_service_work || data.has_paid_shipping_advance ? 'amend' : 'split',
        preserve_advance: Boolean(data.has_paid_shipping_advance), expected_version: data.detail.declaration_version, transfer_services: false,
        items: data.order.items.filter(item => item.quantity > 0).map(item => ({ ...item, declared_value: data.declared_items?.find(row => row.order_item_id === item.id)?.declared_value ?? null,
          declared_currency: data.declared_items?.find(row => row.order_item_id === item.id)?.declared_currency ?? null })) });
    } catch (reason) { setError(reason instanceof Error ? reason.message : 'Chưa tải được khai báo.'); } finally { setLoading(false); }
  };
  const updateItem = (id: number, change: Partial<NonNullable<ConsignmentChangeInput['items']>[number]>) => {
    onChange?.({ ...value, items: value?.items?.map(item => item.id === id ? { ...item, ...change } : item) });
  };
  return <Card size="small" title="Thay đổi khai báo / tách ký gửi theo phương án">
    <Checkbox checked={value !== undefined} disabled={!orderId || loading} onChange={event => { if (event.target.checked) void load(); else { onChange?.(undefined); setSource(undefined); setError(''); } }}>Gắn nội dung thay đổi ký gửi để khách xác nhận</Checkbox>
    {loading && <Spin size="small" />}{error && <Alert type="error" title={error} action={<Button onClick={() => void load()}>Tải lại</Button>} />}
    {source && value && <Space orientation="vertical" style={{ width: '100%', marginTop: 12 }}>
      <Select aria-label="Loại thay đổi ký gửi" value={value.operation}
        options={[{ value: 'split', label: 'Tách các sản phẩm chưa gửi sang đơn mới', disabled: source.has_service_work },
          { value: 'exclude', label: 'Loại sản phẩm shop xác nhận không giao', disabled: source.has_service_work },
          { value: 'amend', label: source.has_service_work ? 'Điều chỉnh giá trị khai báo' : 'Điều chỉnh khai báo hiện tại' }]}
        onChange={operation => onChange?.({ ...value, operation, split_item_ids: undefined, exclude_item_ids: undefined,
          shop_confirmed_non_delivery: undefined, ...(operation !== 'amend' ? { preserve_advance: false } : {}) })} />
      {value.operation === 'amend' && source.has_paid_shipping_advance && <Checkbox checked={value.preserve_advance} onChange={event => {
        const preserve_advance = event.target.checked;
        const items = value.items?.map(item => preserve_advance
          ? { ...item, ...source.order.items.find(original => original.id === item.id) } : item);
        onChange?.({ ...value, preserve_advance, items });
      }}>Giữ nguyên phiếu cọc đã thu, chỉ sửa giá trị và loại tiền khai báo</Checkbox>}
      {value.operation === 'split' ? <>
        <Typography.Text>Sản phẩm chuyển sang đơn mới</Typography.Text>
        <Select mode="multiple" aria-label="Sản phẩm tách đơn" value={value.split_item_ids} options={source.order.items.filter(item => item.quantity > 0).map(item => ({ value: item.id, label: `${item.product_name} · ${item.quantity} sản phẩm` }))} onChange={split_item_ids => onChange?.({ ...value, split_item_ids })} style={{ width: '100%' }} />
        <Checkbox checked={value.transfer_services} onChange={event => onChange?.({ ...value, transfer_services: event.target.checked })}>Chuyển đăng ký dịch vụ liên quan sang đơn mới theo bảng giá đã chấp thuận</Checkbox>
        {value.transfer_services && source.services.filter(service => service.status === 'requested').map((service, index) => <p key={index}>{service.price_snapshot.name} · phiên bản {service.price_snapshot.version} · phí cố định {service.price_snapshot.rules.fixed_fee_vnd} VND · tối thiểu {service.price_snapshot.rules.minimum_fee_vnd} VND</p>)}
        <Alert type="warning" title="Mỗi đơn nhận đủ và đặt cọc riêng" description="Chỉ tách sản phẩm chưa gắn kiện hoặc vận đơn. Bảng giá dịch vụ, kể cả mức tối thiểu/cố định, được áp dụng độc lập nếu khách đồng ý chuyển dịch vụ." />
      </> : value.operation === 'exclude' ? <>
        <Select mode="multiple" aria-label="Sản phẩm shop không giao" value={value.exclude_item_ids}
          options={source.order.items.filter(item => item.quantity > 0).map(item => ({ value: item.id, label: `${item.product_name} · ${item.quantity} sản phẩm` }))}
          onChange={exclude_item_ids => onChange?.({ ...value, exclude_item_ids, shop_confirmed_non_delivery: false })} />
        <Checkbox checked={value.shop_confirmed_non_delivery} onChange={event => onChange?.({ ...value, shop_confirmed_non_delivery: event.target.checked })}>
          Hồ sơ có bằng chứng shop xác nhận không giao các sản phẩm đã chọn
        </Checkbox>
      </> : value.items?.map(item => <Card key={item.id} size="small"><Space wrap>
        <Input aria-label={`Tên sản phẩm ${item.id}`} value={item.product_name} maxLength={255} disabled={source.has_service_work || value.preserve_advance}
          onChange={event => updateItem(item.id, { product_name: event.target.value })} />
        <InputNumber aria-label={`Số lượng sản phẩm ${item.id}`} min={1} max={100000} precision={0} value={item.quantity} disabled={source.has_service_work || value.preserve_advance}
          onChange={quantity => updateItem(item.id, { quantity: quantity || 1 })} />
        <InputNumber<string> aria-label={`Giá trị khai báo sản phẩm ${item.id}`} placeholder="Giá trị khai báo"
          stringMode min="0" max="9999999999999" precision={4} value={item.declared_value}
          onChange={declared_value => updateItem(item.id, { declared_value, ...(declared_value === null ? { declared_currency: null } : {}) })} />
        <Select aria-label={`Loại tiền khai báo sản phẩm ${item.id}`} placeholder="Loại tiền" value={item.declared_currency}
          disabled={item.declared_value == null} options={['CNY', 'VND', 'USD'].map(currency => ({ value: currency, label: currency }))}
          onChange={declared_currency => updateItem(item.id, { declared_currency })} />
      </Space></Card>)}
    </Space>}
  </Card>;
}
