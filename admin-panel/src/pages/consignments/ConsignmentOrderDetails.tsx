import { ConsignmentPackageModal } from '../china-warehouse/components/ConsignmentPackageModal';
import { packageStatus } from '../china-warehouse/components/consignmentPackageStatus';
import { useEffect, useRef, useState } from 'react';
import { useGetIdentity } from '@refinedev/core';
import { Alert, Button, Card, Collapse, Descriptions, Progress, Form, Input, Modal, Select, Table, Tag, Typography } from 'antd';
import { DollarCircleOutlined, InboxOutlined, TruckOutlined } from '@ant-design/icons';
import { Link } from 'react-router';
import dayjs from 'dayjs';
import type { Order, User } from '../../shared/types';
import { hasPermission } from '../../shared/auth/permissions';
import { OrderDetailWorkspace } from '../orders/components/OrderDetailWorkspace';
import type { HistoryEntry, ProductRow } from '../orders/components/OrderDetailWorkspace';
import { consignmentApi, consignmentEvidence, consignmentProductImage } from './api';
import type { ConsignmentItemDetails, DepositQuote, Detail, StorageRow } from './api';
import { ConsignmentTrackingDialog } from './ConsignmentTrackingDialog';
import { ConsignmentThumbnail } from './ConsignmentThumbnail';
import { declarationLineAmount, formatDeclarationAmount } from './declarationAmount';
import { consignmentJourney, consignmentStep, historyLabels } from './consignmentProgress';

const money = (value: number) => `${value.toLocaleString('vi-VN')} ₫`;
const date = (value?: string) => value ? dayjs(value).format('DD/MM/YYYY HH:mm') : '—';

export function ConsignmentOrderDetails({ order, onRefresh }: { order: Order; onRefresh: () => void }) {
  const orderId = order.id;
  const { data: identity } = useGetIdentity<User>();
  const [detail, setDetail] = useState<Detail & ConsignmentItemDetails>();
  const [refresh, setRefresh] = useState(0);
  const [packageOpen, setPackageOpen] = useState<number>();
  const [trackingOpen, setTrackingOpen] = useState(false);
  const [quote, setQuote] = useState<DepositQuote>();
  const [note, setNote] = useState('');
  const [photo, setPhoto] = useState<string>();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [feedback, setFeedback] = useState('');
  const [storageContact, setStorageContact] = useState<StorageRow>();
  const [storageForm] = Form.useForm();
  const storageContactKey = useRef('');
  const depositKey = useRef('');

  useEffect(() => () => { if (photo) URL.revokeObjectURL(photo); }, [photo]);
  useEffect(() => {
    let active = true;
    consignmentApi<Detail & ConsignmentItemDetails>(`/orders/${orderId}`)
      .then(result => { if (active) { setDetail(result); setError(''); } })
      .catch(reason => { if (active) setError(reason.message); });
    return () => { active = false; };
  }, [orderId, refresh]);

  const refreshDetail = async (id: number) => setDetail(await consignmentApi<Detail & ConsignmentItemDetails>(`/orders/${id}`));
  const run = async (work: () => Promise<void>) => {
    setBusy(true);
    setError('');
    try { await work(); } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Yêu cầu thất bại.');
    } finally { setBusy(false); }
  };
  if (!detail) return error ? <Alert type="error" showIcon title={error}
    action={<Button onClick={() => setRefresh(value => value + 1)}>Tải lại</Button>} /> : <Typography.Text>Đang tải chi tiết đơn…</Typography.Text>;

  const cancelled = detail.order.status === 'cancelled';
  const registeredServices = detail.services.filter(service => service.status !== 'cancelled');
  const canDeposit = !cancelled && !detail.finance_hold && detail.readiness?.ready_for_deposit && hasPermission(identity, 'payment_vouchers.create');
  const deposit = detail.financial?.vouchers.find(voucher => voucher.voucher_type === 'shipping_deposit' && !voucher.cancelled_at);
  const journey = consignmentJourney(registeredServices.length > 0);
  const step = consignmentStep(detail);
  const history: HistoryEntry[] = (detail.history || []).map(entry => ({
    key: String(entry.id), title: historyLabels[entry.action] || entry.action, createdAt: entry.at,
    description: [entry.actor, entry.reason].filter(Boolean).join(' · '),
  }));
  if (detail.archive_notice) history.unshift({
    key: 'archived', title: 'Khai báo thử đã đóng', description: detail.archive_notice, createdAt: detail.order.created_at,
  });
  const cancellation = history.find(entry => /hủy đơn/i.test(entry.title));
  const showPhoto = (id: number) => void run(async () => setPhoto(await consignmentProductImage(detail.order.id, id)));
  const products: ProductRow[] = detail.order.items.map(item => {
    const metadata = detail.declared_items?.find(row => row.order_item_id === item.id);
    const allocations = (detail.trackings || []).flatMap(tracking => (tracking.tracking_items || [])
      .filter(line => line.order_item_id === item.id).map(line => ({ code: tracking.tracking_number, quantity: line.quantity })));
    for (const archived of metadata?.declared_trackings || []) {
      if (!allocations.some(line => line.code === archived.code)) allocations.push(archived);
    }
    const services = registeredServices.filter(service => service.scope === 'order' || service.item_ids?.includes(item.id));
    return {
      key: String(item.id), image: null,
      imageAction: metadata?.has_image ? () => showPhoto(item.id) : undefined,
      imageContent: metadata?.has_image ? <ConsignmentThumbnail orderId={detail.order.id} itemId={item.id}
        className="order-workspace__product-placeholder" /> : undefined,
      productLink: item.product_link && /^https?:\/\//i.test(item.product_link) ? item.product_link : null,
      productName: item.product_name, sku: metadata?.sku ?? '', shop: item.seller || '',
      variant: [metadata?.category, item.color, item.size].filter(Boolean).join(' · '), orderedQuantity: item.quantity,
      assignedQuantity: allocations.reduce((sum, line) => sum + line.quantity, 0), remainingQuantity: 0, unitPrice: 0, subtotal: 0,
      unitPriceLabel: declarationLineAmount(metadata?.declared_value, metadata?.declared_currency, item.quantity),
      subtotalLabel: metadata?.declared_value != null && metadata.declared_currency
        ? formatDeclarationAmount(metadata.declared_value, metadata.declared_currency) : 'Chưa khai',
      extras: <>
        {allocations.map(line => <div key={line.code}>{line.code} · SL {line.quantity}</div>)}
        {services.map(service => <Tag key={service.id}>{service.price_snapshot.name}</Tag>)}
      </>,
    };
  });
  const openDeposit = () => void run(async () => {
    const result = await consignmentApi<DepositQuote>(`/orders/${detail.order.id}/deposit-preview`, {});
    depositKey.current = crypto.randomUUID();
    setNote('');
    setQuote(result);
  });
  const summary = <>
    <div className="order-workspace__summary-row"><span>Giá trị khai báo</span><strong>
      {(detail.declared_totals || []).map(total => formatDeclarationAmount(total.amount, total.currency)).join(' · ') || 'Chưa khai'}
    </strong></div>
    <div className="order-workspace__summary-row"><span>Tiền hàng phải thu</span><strong>{money(Number(order.product_total_vnd ?? 0))}</strong></div>
    <div className="order-workspace__summary-row"><span>Cước vận chuyển</span><strong>{detail.financial?.shipping_total_vnd == null ? 'Chưa chốt' : money(Number(detail.financial.shipping_total_vnd))}</strong></div>
    <div className="order-workspace__summary-deposit"><span><DollarCircleOutlined /> Cọc vận chuyển</span><div className="order-workspace__deposit-value">
      <strong>{deposit ? money(Number(deposit.total_amount)) : detail.financial?.zero_deposit ? 'Không yêu cầu cọc' : 'Chưa lập phiếu'}</strong>
      {detail.finance_hold && <Tag>Đang khóa</Tag>}
    </div></div>
  </>;
  const payment = <section className="order-workspace__tab-main">
    <div className="order-workspace__section-heading"><DollarCircleOutlined /><Typography.Title level={4}>Cọc vận chuyển và quyết toán</Typography.Title></div>
    {detail.finance_hold ? <Alert type="info" title="Chưa mở lập cọc, tính phí dịch vụ và quyết toán cho đơn này." />
      : detail.financial ? <>
        {detail.financial.zero_deposit && <p>Đã xác nhận không yêu cầu cọc vận chuyển.</p>}
        {detail.financial.vouchers.map(voucher => <p key={voucher.id}>
          <Link to={`/payment-vouchers/${voucher.id}`}>{voucher.voucher_code}</Link> · {voucher.voucher_type === 'shipping_deposit' ? 'Cọc vận chuyển' : 'Quyết toán'} · Tổng phiếu {money(Number(voucher.total_amount))} · Đã thu {money(Number(voucher.paid_amount))} <Tag>{voucher.status}</Tag>
        </p>)}
        {!detail.financial.vouchers.length && !detail.financial.zero_deposit && <p>Chưa lập phiếu.</p>}
        {canDeposit && <Button type="primary" onClick={openDeposit}>Xem dự toán và lập cọc vận chuyển</Button>}
      </> : <p>Chi tiết phiếu theo quyền tài chính.</p>}
    {!cancelled && !!detail.readiness?.reasons.length && <Alert type="info" showIcon title="Điều kiện cọc và xuất lô"
      description={<ul>{detail.readiness.reasons.map(reason => <li key={reason}>{reason}</li>)}</ul>} />}
  </section>;
  const assembly = detail.readiness?.assembly;
  const percent = assembly?.declared_quantity ? Math.min(100, Math.floor(100 * assembly.verified_quantity / assembly.declared_quantity)) : 0;
  const processLabels = { incident: 'Có sự cố cần giải quyết', done: 'Đã hoàn tất xử lý toàn đơn',
    received: 'Đã nhận đủ, chờ xử lý kiện', assembling: 'Đang tập kết', waiting: 'Chờ hàng về kho' };
  const shipping = <div className="consignment-shipping">
    <Card size="small" title={<><TruckOutlined /> Thông tin vận chuyển</>}
      extra={<Button size="small" icon={<InboxOutlined />} onClick={() => setTrackingOpen(true)}>Quản lý mã vận đơn</Button>}>
      <div className="consignment-facts consignment-summary">
        {[
          ['Kho Trung Quốc', detail.shipping?.cn], ['Tuyến vận chuyển', detail.shipping?.route],
          ['Phương thức', detail.shipping?.service], ['Kho Việt Nam', detail.shipping?.vn],
        ].map(([label, value]) => <div key={label}><small>{label}</small><strong>{value || '—'}</strong></div>)}
      </div>
    </Card>
    {assembly && <Card size="small" title={<><InboxOutlined /> Tiến độ tập kết hàng hóa</>}
      extra={<Tag color={cancelled ? 'default' : assembly.status === 'done' ? 'green' : 'orange'}>
        {cancelled ? 'Đã đóng' : processLabels[assembly.status]}</Tag>}>
      <div className="consignment-facts consignment-summary">
        {[
          ['Vận đơn đã nhận đủ', `${assembly.tracking_complete}/${assembly.tracking_total}`],
          ['Kiện thực nhận', assembly.package_total],
          ['Sản phẩm xác minh', `${assembly.verified_quantity}/${assembly.declared_quantity}`],
          ['Kiện đã xử lý xong', `${assembly.package_complete}/${assembly.package_total}`],
        ].map(([label, value]) => <div key={label}><strong>{value}</strong><small>{label}</small></div>)}
      </div>
      <div className="consignment-progress-label"><strong>Tiến độ xác minh sản phẩm</strong><span>{percent}%</span></div>
      <Progress percent={percent} showInfo={false} status={assembly.incident ? 'exception' : 'normal'} />
      <Typography.Title level={5}>Danh sách vận đơn và kiện hàng</Typography.Title>
      <Table rowKey="id" size="small" pagination={false} scroll={{ x: 640 }} dataSource={[
        ...assembly.trackings,
        ...assembly.packages.filter(pkg => !assembly.trackings.some(row => row.package_ids.includes(pkg.id))).map(pkg => ({
          id: -pkg.id, code: pkg.code, products: [], package_ids: [pkg.id], expected: 0,
          verified: Object.values(pkg.verified).reduce((sum, n) => sum + n, 0), short: 0, complete: false,
        })),
      ]} expandable={{
        rowExpandable: row => row.package_ids.length > 1,
        expandedRowRender: row => row.package_ids.map(id => {
          const pkg = assembly.packages.find(item => item.id === id);
          return <div className="consignment-package-item" key={id}>Kiện #{id} · {pkg ? packageStatus[pkg.status] : '—'}
            {hasPermission(identity, 'cn_packages.read') && <Button type="link" onClick={() => setPackageOpen(id)}>Xem kiện</Button>}</div>;
        }),
      }} columns={[
        { title: 'Mã vận đơn / Sản phẩm', render: (_, row) => <div><strong>{row.code}</strong><div>{row.products.join(', ')}</div></div> },
        { title: 'Kiện hàng', render: (_, row) => row.package_ids.map(id => '#' + id).join(', ') || '—' },
        { title: 'Thực nhận', render: (_, row) => <div>{row.verified}/{row.expected || '—'}{row.package_ids.length > 0 && row.short > 0 && <div>Thiếu {row.short}</div>}</div> },
        { title: 'Xử lý tại kho', render: (_, row) => {
          const pkg = assembly.packages.find(item => item.id === row.package_ids[0]);
          return row.package_ids.length > 1 ? `${row.package_ids.length} kiện · xem từng kiện` : pkg ? packageStatus[pkg.status] : 'Chưa về kho';
        } },
        { title: 'Thao tác', render: (_, row) => row.package_ids.length === 1 && hasPermission(identity, 'cn_packages.read')
          ? <Button type="link" size="small" onClick={() => setPackageOpen(row.package_ids[0])}>
            {assembly.packages.find(pkg => pkg.id === row.package_ids[0])?.status === 'done' ? 'Chi tiết' : 'Xử lý kiện'}</Button> : '—' },
      ]} />
      {!cancelled && detail.readiness.reasons.length > 0 && <Alert type="warning" showIcon title="Điều kiện tập kết và xuất lô"
        description={<ul>{detail.readiness.reasons.map(reason => <li key={reason}>{reason}</li>)}</ul>} />}
      {!cancelled && detail.readiness.ready_for_deposit && !detail.has_paid_shipping_advance && !detail.financial?.zero_deposit
        && <Alert type="info" title="Đã xử lý xong toàn đơn. Chờ xác nhận chính sách hoặc thanh toán cọc vận chuyển trước khi xuất lô." />}
    </Card>}
        {!!detail.storage?.length && <Collapse items={[{ key: "storage", label: "Theo dõi lưu kho", extra: `${detail.storage.length} kiện`, children: <Card size="small" extra={!detail.finance_hold && hasPermission(identity, 'support_cases.create') && <Button loading={busy} onClick={() => void run(async () => { await consignmentApi(`/orders/${detail.order.id}/storage-reminder`, {}); setFeedback('Đã kiểm tra thời hạn, nhắc trong ứng dụng và chuyển CSKH theo điều kiện.'); })}>Nhắc lưu kho / chuyển CSKH</Button>}><Table rowKey={row => `${row.site}:${row.vn_package_id ?? row.cn_package_id}`} dataSource={detail.storage} pagination={false} scroll={{ x: 650 }} columns={[{ title: 'Kiện', dataIndex: 'cn_package_id' }, { title: 'Kho', render: (_, row) => row.site === 'cn' ? 'Trung Quốc' : 'Việt Nam' }, { title: 'Ngày tiếp nhận', render: (_, row) => date(row.received_at) }, { title: 'Số ngày', dataIndex: 'storage_days' }, { title: 'Miễn phí đến', render: (_, row) => row.free_until || 'Chưa có chính sách' }, { title: 'Trạng thái', render: (_, row) => <Tag color={row.state === 'overdue' ? 'red' : row.state === 'due_soon' ? 'gold' : 'default'}>{({ free: 'Miễn phí', due_soon: 'Sắp quá hạn', overdue: 'Quá hạn', departed: 'Đã rời kho', unconfigured: 'Chưa có chính sách' } as Record<string, string>)[row.state]}</Tag> }, { title: 'Phí', render: (_, row) => row.fee_vnd == null ? 'Chưa có chính sách phí được chấp thuận' : money(row.fee_vnd) }, {
          title: 'Hỗ trợ', render: (_, row) => row.state === 'overdue' && hasPermission(identity, 'support_cases.create') &&
            (row.site === 'cn' || hasPermission(identity, 'vn_warehouse.read')) && <Button onClick={() => {
              storageContactKey.current = crypto.randomUUID();
              storageForm.resetFields();
              setStorageContact(row);
            }}>Ghi nhận liên hệ</Button>,
        }]} /></Card> }]} />}
  </div>;
  const services = <section className="order-workspace__tab-main">
    <div className="order-workspace__section-heading"><InboxOutlined /><Typography.Title level={4}>Dịch vụ gia tăng đã đăng ký</Typography.Title></div>
    <Table rowKey="id" size="small" pagination={false} dataSource={detail.services} columns={[
      { title: 'Dịch vụ', render: (_, service) => service.price_snapshot.name },
      { title: 'Sản phẩm', render: (_, service) => service.scope === 'order' ? 'Toàn đơn'
        : detail.order.items.filter(item => service.item_ids?.includes(item.id)).map(item => item.product_name).join(', ') },
      { title: 'Kiện, kết quả và phí', render: (_, service) => service.tasks.length ? service.tasks.map(task => <div key={task.id}>
        {hasPermission(identity, 'cn_packages.read') ? <Link to={`/china-warehouse?package=${task.cn_package_id}&work=1`}>Kiện #{task.cn_package_id}</Link> : `Kiện #${task.cn_package_id}`}
        {' · '}{({ waiting: 'Chờ thực hiện', completed: 'Đã hoàn thành', cancelled: 'Đã hủy', in_progress: 'Đang thực hiện', incident: 'Chờ xử lý sự cố' } as Record<string, string>)[task.status] || task.status}
        {' · '}{task.amount_vnd == null ? 'Chưa chốt phí' : money(Number(task.amount_vnd))}
        {task.evidence?.map((_, index) => <Button type="link" key={index} onClick={() => void run(async () => setPhoto(await consignmentEvidence(task.id, index)))}>Ảnh {index + 1}</Button>)}
      </div>) : service.status === 'cancelled' ? 'Đã hủy' : 'Chưa giao việc cho kiện' },
    ]} />
  </section>;
  return <>
    {error && <Alert type="error" showIcon title={error} />}
    {feedback && <Alert type="success" showIcon title={feedback} />}
    <OrderDetailWorkspace order={order} statusMeta={{
      label: cancelled ? (detail.archive_notice ? 'Khai báo thử đã đóng' : 'Đã hủy') : step.title,
      color: cancelled ? 'red' : step.key === 'completed' ? 'green' : 'blue',
    }} currentStep={cancelled ? -1 : journey.findIndex(item => item.key === step.key)}
      journeySteps={journey.map(item => ({ ...item, icon: <TruckOutlined /> }))}
      primaryAction={canDeposit ? { label: 'Lập cọc vận chuyển', enabled: true } : { label: 'Quản lý mã vận đơn', enabled: true }}
      updating={busy} productRows={products} trackingRows={[]} historyEntries={history}
      itemsSubtotal={0} depositPercent={0} depositAmount={0} depositRemainingAmount={0} hasDepositRequest={false} hasPaidDeposit={false}
      sourceLabel={order.creation_source === 'customer_portal' ? 'Khách khai báo' : 'Admin'} creatorLabel={order.customer?.name || '—'}
      formatDateTime={date} onPrimaryAction={canDeposit ? openDeposit : () => setTrackingOpen(true)}
      onManageTracking={() => setTrackingOpen(true)} onRefresh={() => { onRefresh(); setRefresh(value => value + 1); }}
      onOpenDeposit={openDeposit} onOpenTaobaoPurchases={() => undefined}
      consignment={{ summary, payment, shipping, services, deliveryAddress: detail.delivery_address, archivedNotice: cancelled
        ? <Alert type="warning" showIcon title={detail.archive_notice ? 'Khai báo thử đã đóng' : 'Đã hủy'}
          description={detail.archive_notice ? `${date(detail.order.created_at)} · ${detail.archive_notice}`
            : cancellation ? `${date(cancellation.createdAt)} · ${cancellation.description}` : 'Chưa có lý do trong lịch sử được phép xem.'} />
        : undefined }} />
    <Modal title="Hình ảnh" open={!!photo} footer={null} onCancel={() => setPhoto(undefined)}>
      {photo && <img src={photo} alt="Hình ảnh đơn ký gửi" style={{ width: '100%' }} />}
    </Modal>
    {packageOpen && <ConsignmentPackageModal key={packageOpen} orderId={String(orderId)} packageId={String(packageOpen)}
      onClose={() => setPackageOpen(undefined)} onChanged={() => { void refreshDetail(detail.order.id).catch(reason => setError(reason.message)); onRefresh(); }} />}
    {trackingOpen && <ConsignmentTrackingDialog detail={detail} onClose={() => setTrackingOpen(false)}
      onSaved={() => refreshDetail(detail.order.id)} showPhoto={showPhoto} />}
    <Modal title="Ghi nhận liên hệ về kiện lưu kho quá hạn" open={!!storageContact} confirmLoading={busy}
      onCancel={() => !busy && setStorageContact(undefined)} okText="Lưu vào hồ sơ CSKH"
      onOk={() => void run(async () => {
        if (!storageContact || !detail) return;
        const fields = await storageForm.validateFields();
        const contactedAt = new Date(fields.contacted_at);
        if (!Number.isFinite(contactedAt.getTime())) throw new Error('Chọn ngày giờ đã liên hệ.');
        const result = await consignmentApi<{ code: string }>('/orders/' + detail.order.id + '/storage-unclaimed', {
          ...fields, contacted_at: contactedAt.toISOString(), site: storageContact.site, cn_package_id: storageContact.cn_package_id,
          vn_package_id: storageContact.vn_package_id, idempotency_key: storageContactKey.current,
        });
        setStorageContact(undefined);
        setFeedback('Đã lưu lịch sử liên hệ vào hồ sơ ' + result.code + '.');
      })}>
      <Form form={storageForm} layout="vertical">
        <Form.Item name="contacted_at" label="Thời điểm đã liên hệ" rules={[{ required: true }]}><Input type="datetime-local" /></Form.Item>
        <Form.Item name="channel" label="Kênh liên hệ" rules={[{ required: true }]}><Select options={[
          { value: 'phone', label: 'Điện thoại' }, { value: 'in_app', label: 'Trong ứng dụng' },
          { value: 'email', label: 'Email' }, { value: 'in_person', label: 'Trực tiếp' },
        ]} /></Form.Item>
        <Form.Item name="outcome" label="Kết quả" rules={[{ required: true }]}><Select options={[
          { value: 'no_response', label: 'Chưa phản hồi' }, { value: 'declined', label: 'Khách từ chối nhận' },
          { value: 'needs_follow_up', label: 'Cần liên hệ lại' },
        ]} /></Form.Item>
        <Form.Item name="note" label="Nội dung liên hệ đã thực hiện" rules={[{ required: true, min: 10 }]}><Input.TextArea maxLength={2000} /></Form.Item>
      </Form>
    </Modal>
    <Modal title="Tạo phiếu đặt cọc vận chuyển" open={!!quote} width={1000} onCancel={() => !busy && setQuote(undefined)} confirmLoading={busy} okText={quote?.deposit_amount_vnd === 0 ? 'Xác nhận chính sách không yêu cầu cọc' : 'Tạo phiếu cọc toàn bộ đơn'} onOk={() => void run(async () => { const result = await consignmentApi<{ id?: number; deposit_required?: boolean }>(`/orders/${detail?.order.id}/shipping-deposit`, { idempotency_key: depositKey.current, scope_hash: quote?.scope_hash, quote_hash: quote?.quote_hash, note, confirm_zero_deposit: quote?.deposit_amount_vnd === 0 }); setQuote(undefined); setFeedback(result.deposit_required === false ? 'Đã khóa chính sách không yêu cầu cọc. Không tạo phiếu tiền 0.' : `Đã tạo phiếu #${result.id}. Xem và thanh toán trong danh sách phiếu thanh toán.`); if (detail) await refreshDetail(detail.order.id); })} styles={{ body: { maxHeight: '70vh', overflow: 'auto' } }}>
      {error && <Alert type="error" showIcon title={error} />}
      {quote && <>{quote.deposit_amount_vnd === 0 && <Alert type="info" showIcon title="Chính sách hiện hành không yêu cầu cọc" description="Xác nhận toàn bộ phạm vi hàng theo chính sách này. Cước và các phí thực tế được thu khi quyết toán." />}<Descriptions bordered size="small" items={[{ key: 'order', label: 'Đơn ký gửi', children: quote.order_code }, { key: 'customer', label: 'Khách hàng', children: `${quote.customer_code} · ${quote.customer_name}` }, { key: 'route', label: 'Tuyến / phương thức', children: `${quote.route_name} · ${quote.transport_service_name}` }, { key: 'warehouse', label: 'Kho tiếp nhận / đến', children: `${quote.cn_warehouse_name} → ${quote.vn_warehouse_name}` }, { key: 'vip', label: 'Hạng VIP', children: `${quote.policy.vip_name || 'Theo chính sách hiện hành'} · cọc ${quote.policy.percent}%` }]} /><Typography.Paragraph style={{ marginTop: 18 }}>Phiếu áp dụng cho toàn bộ kiện đã nhận đủ. Cơ sở cọc chỉ gồm cước quốc tế theo giá khách hàng.</Typography.Paragraph><Table rowKey="cn_package_id" pagination={false} scroll={{ x: 700 }} dataSource={quote.packages} columns={[{ title: 'Vận đơn', dataIndex: 'tracking_number' }, { title: 'Kg thực tế', dataIndex: 'actual_kg' }, { title: 'Kg quy đổi', dataIndex: 'volumetric_kg' }, { title: 'Kg tính cước', dataIndex: 'chargeable_kg' }, { title: 'Đơn giá / kg', render: (_, row) => money(Number(row.unit_price_vnd)) }, { title: 'Cước dự kiến', render: (_, row) => money(row.shipping_fee_vnd) }]} /><Descriptions style={{ marginTop: 20 }} items={[{ key: 'total', label: 'Tổng cước dự kiến', children: money(quote.shipping_total_vnd) }, { key: 'deposit', label: 'Cọc cần thanh toán', children: <strong>{money(quote.deposit_amount_vnd)}</strong> }, { key: 'remaining', label: 'Cước dự kiến còn lại', children: money(quote.remaining_shipping_vnd) }]} /><Input.TextArea value={note} onChange={event => setNote(event.target.value)} placeholder="Ghi chú cho phiếu cọc" maxLength={2000} /></>}
    </Modal>
  </>;
}
