import { Alert, Button, Card, Form, Input, InputNumber, Select, Space, Tag, Typography } from 'antd';
import { AppstoreOutlined, ClockCircleOutlined, FileTextOutlined, InfoCircleOutlined, SaveOutlined, TruckOutlined, UserOutlined } from '@ant-design/icons';
import { OrderTrackingModalFrame } from '../orders/components/OrderTrackingModalFrame';
import { ConsignmentThumbnail } from './ConsignmentThumbnail';
import { useState } from 'react';
import { replaceConsignmentTrackings } from './api';
import type { ConsignmentItemDetails, ConsignmentTrackingInput, Detail } from './api';
import { formatDeclarationAmount } from './declarationAmount';
import { statusLabels, trackingError } from '../tracking-numbers/api';

type Props = {
  detail: Detail & ConsignmentItemDetails;
  onClose: () => void;
  onSaved: () => Promise<void>;
  showPhoto: (itemId: number) => void;
};

export function ConsignmentTrackingDialog({ detail, onClose, onSaved, showPhoto }: Props) {
  const [form] = Form.useForm<{ trackings: ConsignmentTrackingInput[]; reason: string }>();
  const [editing, setEditing] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const { order, trackings = [], declared_items: declarations = [] } = detail;
  const names = new Map(order.items.map(item => [item.id, item.product_name]));
  const allocated = trackings.flatMap(row => row.tracking_items || []);
  const usedFor = (id: number) => allocated.filter(item => item.order_item_id === id).reduce((sum, item) => sum + item.quantity, 0);
  const servicesFor = (id: number) => detail.services
    .filter(service => service.status !== 'cancelled' && (service.scope === 'order' || service.item_ids?.includes(id)))
    .map(service => service.price_snapshot.name);
  const save = async () => {
    const values = await form.validateFields().catch(() => undefined);
    if (!values || !detail.tracking_revision) return;
    setBusy(true);
    setError('');
    try {
      await replaceConsignmentTrackings(order.id, detail.tracking_revision, values.reason, values.trackings);
      setEditing(false);
      await onSaved();
    } catch (reason) {
      setError(trackingError(reason));
    } finally {
      setBusy(false);
    }
  };

  const declaredQuantity = order.items.reduce((sum, item) => sum + item.quantity, 0);
  const allocatedQuantity = allocated.reduce((sum, item) => sum + item.quantity, 0);
  return <OrderTrackingModalFrame orderCode={order.order_code} open
    onClose={() => { if (!busy) onClose(); }}
    footer={<footer className="tracking-manager-modal__footer">
      <span />
      <div className="tracking-manager-modal__footer-actions">
        {editing ? <>
          <Button disabled={busy} onClick={() => setEditing(false)}>Quay lại</Button>
          <Button type="primary" icon={<SaveOutlined />} loading={busy} onClick={() => void save()}>Lưu tất cả</Button>
        </> : <>
          <Button onClick={onClose}>Đóng</Button>
          {detail.can_edit_trackings && <Button type="primary" onClick={() => { setError(''); setEditing(true); }}>Điều chỉnh vận đơn</Button>}
        </>}
      </div>
    </footer>}>

      {error && <Alert type="error" showIcon title={error} />}
      <section className="tracking-manager-modal__overview">
        <div className="tracking-manager-modal__order">
          <span className="tracking-manager-modal__order-icon"><FileTextOutlined /></span>
          <div><small>Mã đơn ký gửi</small><strong>{order.order_code}</strong></div>
          <p><UserOutlined /> Khách hàng: <b>{order.customer.name}</b></p>
          <p><ClockCircleOutlined /> Ngày khai báo: {new Date(order.created_at).toLocaleString('vi-VN')}</p>
        </div>
        <div className="tracking-manager-modal__metrics">
          <div className="tracking-manager-modal__metric"><span><AppstoreOutlined /></span><small>Dòng sản phẩm</small><strong>{order.items.length}</strong></div>
          <div className="tracking-manager-modal__metric tracking-manager-modal__metric--success"><span><TruckOutlined /></span><small>Mã vận đơn</small><strong>{trackings.length}</strong></div>
          <div className="tracking-manager-modal__metric tracking-manager-modal__metric--warning"><span><AppstoreOutlined /></span><small>SL phân bổ / khai báo</small><strong>{allocatedQuantity} / {declaredQuantity}</strong></div>
        </div>
        <aside className="tracking-manager-modal__notice">
          <span><InfoCircleOutlined /></span>
          <div><strong>Khai báo theo sản phẩm</strong><p>{detail.archive_notice || 'Phân bổ căn cứ số lượng từng dòng hàng. Dữ liệu đã tiếp nhận được khóa theo nghiệp vụ kho.'}</p></div>
        </aside>
      </section>
      <div className="tracking-manager-modal__columns">
        <section className="tracking-manager-modal__panel">
          <header className="tracking-manager-modal__panel-header"><h3><AppstoreOutlined />1. Sản phẩm đã khai báo</h3></header>
          <Space className="tracking-manager-modal__panel-body" orientation="vertical" style={{ width: '100%' }}>
          {order.items.map(item => {
            const metadata = declarations.find(row => row.order_item_id === item.id);
            const used = usedFor(item.id);
            return <Card key={item.id} size="small" title={item.product_name}
              extra={metadata?.has_image && <Button type="text" title="Xem ảnh chính" aria-label={`Xem ảnh chính ${item.product_name}`}
                onClick={() => showPhoto(item.id)}>
                <ConsignmentThumbnail orderId={order.id} itemId={item.id} className="tracking-product-cell__image" />
              </Button>}>
              <div>{[metadata?.sku, item.color, item.size].filter(Boolean).join(' · ')}</div>
              <div>SL {item.quantity} · Đã phân bổ {used} · Chưa phân bổ {Math.max(0, item.quantity - used)}</div>
              {metadata?.total_cny != null && <div>{formatDeclarationAmount(metadata.total_cny, 'CNY')}</div>}
                  {metadata?.total_vnd != null && <div>{formatDeclarationAmount(metadata.total_vnd, 'VND')}</div>}
                  {metadata?.declared_currency === 'USD' && metadata.declared_value != null && <div>{formatDeclarationAmount(metadata.declared_value, 'USD')}</div>}
              {metadata?.declared_trackings?.map(line => <div key={line.code}>Mã trong bản khai cũ · {line.code} · SL {line.quantity}</div>)}
              {servicesFor(item.id).map(service => <Tag key={service}>{service}</Tag>)}
            </Card>;
          })}
          </Space>
        </section>
        <section className="tracking-manager-modal__panel">
          <header className="tracking-manager-modal__panel-header"><h3><TruckOutlined />2. Danh sách mã vận đơn nội địa</h3></header>
          <div className="tracking-manager-modal__panel-body">
        {editing ? <Form form={form} layout="vertical" clearOnDestroy initialValues={{ reason: '', trackings: trackings.map(row => ({
          id: row.id, tracking_number: row.tracking_number, carrier: row.carrier,
          items: (row.tracking_items || []).map(({ order_item_id, quantity }) => ({ order_item_id, quantity })),
        })) }}>
          <Form.List name="trackings">{(rows, list) => <>
            {rows.map(row => <Card key={row.key} size="small" style={{ marginBottom: 8 }}
              extra={<Button type="text" danger onClick={() => list.remove(row.name)}>Bỏ mã</Button>}>
              <Form.Item name={[row.name, 'id']} hidden><Input /></Form.Item>
              <Form.Item name={[row.name, 'tracking_number']} label="Mã vận đơn" rules={[{ required: true, max: 100 }]}><Input /></Form.Item>
              <Form.Item name={[row.name, 'carrier']} label="Đơn vị vận chuyển"><Input maxLength={100} /></Form.Item>
              <Form.List name={[row.name, 'items']}>{(items, allocations) => <>
                {items.map(field => <Space key={field.key} align="baseline" wrap>
                  <Form.Item name={[field.name, 'order_item_id']} rules={[{ required: true }]}>
                    <Select aria-label="Sản phẩm" placeholder="Chọn sản phẩm" options={order.items.map(item => ({ value: item.id, label: item.product_name }))} />
                  </Form.Item>
                  <Form.Item name={[field.name, 'quantity']} rules={[{ required: true }]}>
                    <InputNumber aria-label="Số lượng phân bổ" min={1} max={100000} precision={0} />
                  </Form.Item>
                  <Button type="text" onClick={() => allocations.remove(field.name)}>Bỏ dòng</Button>
                </Space>)}
                <Button onClick={() => allocations.add({ quantity: 1 })}>Thêm sản phẩm</Button>
              </>}</Form.List>
            </Card>)}
            <Button onClick={() => list.add({ tracking_number: '', items: [] })}>Thêm vận đơn</Button>
          </>}</Form.List>
          <Form.Item name="reason" label="Lý do điều chỉnh" rules={[{ required: true, min: 5, max: 2000 }]}><Input.TextArea /></Form.Item>
        </Form> : <Space orientation="vertical" style={{ width: '100%' }}>
          {!trackings.length && <Typography.Text type="secondary">Chưa có mã vận đơn đang liên kết.</Typography.Text>}
          {trackings.map(row => <Card key={row.id} size="small" title={row.tracking_number}
            extra={<Tag>{statusLabels[row.status || ''] || row.status}</Tag>}>
            <div>{row.carrier || 'Chưa xác định hãng vận chuyển'} · {detail.shipping?.cn || 'Chưa có kho tiếp nhận'}</div>
            {row.created_at && <div>{new Date(row.created_at).toLocaleString('vi-VN')}</div>}
            {row.note && <div>{row.note}</div>}
            {row.tracking_items?.map(item => <div key={item.order_item_id}>
              {names.get(item.order_item_id)} · SL {item.quantity} {servicesFor(item.order_item_id).map(service => <Tag key={service}>{service}</Tag>)}
            </div>)}
          </Card>)}
        </Space>}
          </div>
        </section>
      </div>
  </OrderTrackingModalFrame>;
}
