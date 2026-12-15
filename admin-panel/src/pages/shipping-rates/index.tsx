import { useEffect, useState } from 'react';
import { Alert, Button, DatePicker, Descriptions, Drawer, Empty, Form, Input, InputNumber, Popconfirm, Select, Space, Table, Tabs, Tag, Typography, message } from 'antd';
import { CalculatorOutlined, CopyOutlined, DollarOutlined, EyeOutlined, HistoryOutlined, PlusOutlined, ReloadOutlined, SearchOutlined, ShopOutlined } from '@ant-design/icons';
import dayjs from 'dayjs';
import type { ColumnsType } from 'antd/es/table';
import { workspaceRequest } from './workspace-api';
import type { Rate, Workspace, Quote } from './workspace-api';
import { RateEditor } from './RateEditor';
import { CommercialSetup } from './CommercialSetup';
import './shipping-rates.css';
import { PurchaseFeeTab } from './PurchaseFeeTab';

const money = (n: number | string, currency = 'VND') => `${Number(n).toLocaleString('vi-VN', { maximumFractionDigits: currency === 'VND' ? 0 : 2 })} ${currency === 'VND' ? 'đ' : currency}`;
const date = (s: string | null) => s ? dayjs(s).format('DD/MM/YYYY') : 'Không giới hạn';
const method = (s: string) => s === 'progressive' ? 'Lũy tiến theo bậc cân' : 'Toàn bộ khối lượng';
const statusNames: Record<string, string> = { active: 'Đang áp dụng', inactive: 'Chưa áp dụng', expired: 'Hết hiệu lực' };
const basis: Record<string, string> = { batch_chargeable_weight: 'Cân tính phí của lô', batch_actual_weight: 'Cân thực tế của lô', batch_goods_weight: 'Cân hàng của lô' };
const State = ({ rate }: { rate: Rate }) => <Tag className="rate-state" color={rate.display_status === 'active' ? 'success' : 'default'}>{statusNames[rate.display_status]}</Tag>;

export const ShippingRatesPage = () => {
  const [data, setData] = useState<Workspace>();
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [tab, setTab] = useState('retail');
  const [search, setSearch] = useState('');
  const [service, setService] = useState<number>();
  const [route, setRoute] = useState<number>();
  const [group, setGroup] = useState<string>();
  const [state, setState] = useState<string>();
  const [selected, setSelected] = useState<Rate>();
  const [editor, setEditor] = useState<{ rate?: Rate; clone?: boolean }>();
  const [quoteOpen, setQuoteOpen] = useState(false);
  const [commercialOpen, setCommercialOpen] = useState(false);
  const [quote, setQuote] = useState<Quote>();
  const [quoting, setQuoting] = useState(false);
  const [quoteError, setQuoteError] = useState('');
  const [quoteForm] = Form.useForm();
  const quoteRoute = Form.useWatch('route_id', quoteForm);
  const quoteService = Form.useWatch('service_id', quoteForm);
  const load = async () => {
    setLoading(true); setError('');
    try { setData(await workspaceRequest<Workspace>()); }
    catch (e) { setError(e instanceof Error ? e.message : 'Không thể tải bảng giá'); }
    finally { setLoading(false); }
  };
  useEffect(() => { void load(); }, []);
  const all = [...(data?.retail ?? []), ...(data?.partner ?? [])];
  const rows = all.filter(r => r.kind === tab && r.name.toLocaleLowerCase('vi').includes(search.toLocaleLowerCase('vi')) && (!service || r.service_id === service) && (!route || r.route_id === route) && (!group || r.customer_type === group) && (!state || r.display_status === state));
  const deactivate = async (r: Rate) => {
    try { await workspaceRequest('deactivate', { kind: r.kind, id: r.id }); message.success('Đã ngừng áp dụng bảng giá.'); await load(); }
    catch (e) { message.error(e instanceof Error ? e.message : 'Không thể ngừng áp dụng'); }
  };
  const columns: ColumnsType<Rate> = [
    { title: tab === 'partner' ? 'Đối tác / Bảng giá' : 'Tên bảng giá', key: 'name', width: tab === 'partner' ? 225 : 250, render: (_, r) => <div className="rate-name"><Button type="link" onClick={() => setSelected(r)}>{r.name}{r.is_demo && <Tag color="orange">DEMO</Tag>}</Button><span>{tab === 'partner' ? r.partner_name : tab === 'legacy' ? 'Bảng giá luồng cũ' : `${r.details.length} khung giá · ${r.currency}`}</span></div> },
    ...(tab !== 'legacy' ? [
      { title: 'Dịch vụ', key: 'service', width: 112, render: (_: unknown, r: Rate) => <Tag color="blue">{r.service_name?.replace(/^Vận chuyển\s+/i, '')}</Tag> },
      { title: 'Tuyến vận chuyển', key: 'route', width: 170, render: (_: unknown, r: Rate) => r.route_name ?? '—' },
    ] : []),
    tab === 'partner' ? { title: 'Tiền tệ / Cân', key: 'basis', width: 155, render: (_, r) => <>{r.currency}<div className="rate-muted">{basis[r.pricing_basis ?? ''] ?? '—'}</div></> }
      : { title: 'Đối tượng', key: 'customer', width: 115, render: (_, r) => r.customer_type ?? 'Tất cả khách hàng' },
    { title: 'Phương pháp', key: 'method', width: 145, render: (_, r) => method(r.calculation_method) },
    { title: 'Ngày bắt đầu', key: 'from', width: 115, render: (_, r) => date(r.effective_from) },
    { title: 'Ngày kết thúc', key: 'to', width: 115, render: (_, r) => date(r.effective_to) },
    { title: 'Trạng thái', key: 'status', width: 125, render: (_, r) => <State rate={r} /> },
    { title: 'Thao tác', key: 'actions', width: 158, fixed: 'right', render: (_, r) => <Space size={0} wrap><Button type="text" size="small" icon={<EyeOutlined />} onClick={() => setSelected(r)}>Chi tiết</Button>{data?.can_write && r.kind !== 'legacy' && <>
      {r.editable && <Button type="link" size="small" onClick={() => setEditor({ rate: r })}>Sửa</Button>}
      <Button type="link" size="small" icon={<CopyOutlined />} onClick={() => setEditor({ rate: r, clone: true })}>Phiên bản mới</Button>
      {r.status === 'active' && !r.used && <Popconfirm title="Ngừng áp dụng bảng giá?" description="Các báo giá mới sẽ không sử dụng bảng giá này." onConfirm={() => deactivate(r)}><Button type="link" danger size="small">Ngừng áp dụng</Button></Popconfirm>}
    </>}</Space> },
  ];
  const calculate = async () => {
    const values = await quoteForm.validateFields().catch(() => null); if (!values) return; setQuoting(true); setQuote(undefined); setQuoteError('');
    try { setQuote(await workspaceRequest<Quote>('quote', { ...values, date: values.date.format('YYYY-MM-DD') })); }
    catch (e) { setQuoteError(e instanceof Error ? e.message : 'Không thể tính cước'); }
    finally { setQuoting(false); }
  };
  return <div className="shipping-workspace">
    <header className="shipping-header"><div><div className="rate-eyebrow">VẬN CHUYỂN TRUNG QUỐC – VIỆT NAM</div><Typography.Title level={2}>Quản lý bảng giá cước</Typography.Title><Typography.Text type="secondary">Thiết lập giá bán, giá vốn đối tác và quản lý hiệu lực bảng giá vận chuyển.</Typography.Text></div><Space wrap><Button icon={<ReloadOutlined />} loading={loading} onClick={() => void load()}>Tải lại</Button>{data?.can_write && <Button type="primary" icon={<PlusOutlined />} onClick={() => setEditor({})}>Tạo bảng giá</Button>}</Space></header>
    <section className="rate-simulator"><div><Typography.Title level={4}>Sẵn sàng công khai giá thương mại</Typography.Title><Typography.Text type="secondary">Kiểm tra danh mục thật, biểu phí, GHN và quy tắc thu khách trước khi áp dụng.</Typography.Text></div><Button onClick={()=>setCommercialOpen(true)}>Cấu hình thương mại</Button></section>
    {error && <Alert type="error" showIcon title={error} action={<Button onClick={() => void load()}>Thử lại</Button>} />}
    <section className="rate-list-card">
      <Tabs activeKey={tab} onChange={key => { setTab(key); setSearch(''); setService(undefined); setRoute(undefined); setGroup(undefined); setState(undefined); }} items={[
        { key: 'purchase', label: 'Phí mua hộ' },
        { key: 'retail', label: <span><ShopOutlined /> Giá bán khách hàng <b>{all.filter(r => r.kind === 'retail').length}</b></span> },
        ...(data?.can_cost ? [{ key: 'partner', label: <span><DollarOutlined /> Giá vốn đối tác <b>{data.partner.length}</b></span> }] : []),
        { key: 'legacy', label: <span><HistoryOutlined /> Bảng giá chung / Lịch sử <b>{all.filter(r => r.kind === 'legacy').length}</b></span> },
      ]} />
      {tab === 'purchase' ? <PurchaseFeeTab /> : <><div className="rate-filters"><Input aria-label="Tìm tên bảng giá" prefix={<SearchOutlined />} placeholder="Tìm tên bảng giá…" allowClear value={search} onChange={e => setSearch(e.target.value)} />{tab !== 'legacy' && <><Select aria-label="Lọc dịch vụ" placeholder="Tất cả dịch vụ" allowClear value={service} onChange={setService} options={data?.services.map(s => ({ value: s.id, label: s.name }))} /><Select aria-label="Lọc tuyến" placeholder="Tất cả tuyến" allowClear value={route} onChange={setRoute} options={data?.routes.map(s => ({ value: s.id, label: s.name }))} /></>}{tab !== 'partner' && <Select aria-label="Lọc nhóm khách" placeholder="Tất cả nhóm khách" allowClear value={group} onChange={setGroup} options={data?.customer_groups.map(s => ({ value: s, label: s }))} />}<Select aria-label="Lọc trạng thái" placeholder="Tất cả trạng thái" allowClear value={state} onChange={setState} options={Object.entries(statusNames).map(([value,label]) => ({ value,label }))} /></div>
      {tab === 'legacy' && <Alert className="rate-legacy-note" type="info" showIcon title="Bảng giá luồng cũ được giữ nguyên để tra cứu và đối chứng chứng từ lịch sử." />}
      <Table rowKey={r => `${r.kind}-${r.id}`} loading={loading} columns={columns} dataSource={rows} scroll={{ x: tab === 'legacy' ? 950 : 1260 }} pagination={{ pageSize: 8, showSizeChanger: false, hideOnSinglePage: true }} locale={{ emptyText: <Empty description="Không có bảng giá phù hợp" /> }} />
      <footer className="rate-list-footer"><span>{rows.length} bảng giá · {rows.filter(r => r.display_status === 'active').length} đang áp dụng</span><span>{tab === 'partner' ? 'Giá đối tác thu VietTrung' : tab === 'legacy' ? 'Chỉ tra cứu lịch sử' : 'Giá VietTrung thu khách hàng'}</span></footer></>}
    </section>
    <section className="rate-simulator"><div className="rate-simulator-icon"><CalculatorOutlined /></div><div><Typography.Title level={4}>Tính cước thử</Typography.Title><Typography.Text type="secondary">Kiểm tra giá bán theo dịch vụ, tuyến và ngày áp dụng. Không phát sinh chứng từ.</Typography.Text></div><Button icon={<CalculatorOutlined />} onClick={() => { setQuoteOpen(true); setQuote(undefined); setQuoteError(''); }}>Tính cước</Button></section>
    <Drawer title="Chi tiết bảng giá" open={!!selected} size={600} onClose={() => setSelected(undefined)}>{selected && <>
      <div className="rate-detail-heading"><Typography.Title level={4}>{selected.name}</Typography.Title><State rate={selected} /></div>
      <Descriptions column={1} size="small" items={[
        { key:'kind', label:'Loại bảng giá', children:selected.kind === 'partner' ? 'Giá vốn đối tác' : selected.kind === 'legacy' ? 'Bảng giá luồng cũ' : 'Giá bán khách hàng' },
        { key:'service', label:'Dịch vụ', children:selected.service_name ?? 'Không phân loại (luồng cũ)' },
        { key:'route', label:'Tuyến', children:selected.route_name ?? 'Phạm vi chung' },
        { key:'customer', label:'Đối tượng', children:selected.customer_type ?? 'Tất cả khách hàng' },
        { key:'currency', label:'Đơn vị tiền', children:selected.currency },
        ...(!selected.kind.includes('partner') && selected.warehouse_id ? [{key:'warehouse',label:'Kho áp dụng',children:selected.warehouse_name ?? `Kho #${selected.warehouse_id}`}] : []),
        ...(selected.kind === 'partner' ? [{ key:'basis', label:'Cách tính cân', children:basis[selected.pricing_basis ?? ''] }] : []),
        { key:'effective', label:'Hiệu lực', children:`${date(selected.effective_from)} – ${date(selected.effective_to)}` },
      ]} />
      <Typography.Title level={5}>Khung giá · {selected.details.length} bậc</Typography.Title>
      <Table rowKey={(_,i) => String(i)} size="small" pagination={false} dataSource={selected.details} columns={[
        { title:'Khung cân (kg)', render:(_,b) => b.description || `${selected.kind === 'partner' ? 'Trên ' : 'Từ '}${Number(b.min_weight).toLocaleString('vi-VN')} ${b.max_weight == null ? 'trở lên' : `– ${Number(b.max_weight).toLocaleString('vi-VN')}`}` },
        { title:'Đơn giá', align:'right', render:(_,b) => `${money(b.price,selected.currency)}${b.price_type === 'per_kg' ? '/kg' : '/khung'}` },
      ]} />
      <div className="rate-method-note"><strong>{method(selected.calculation_method)}</strong><p>{selected.calculation_method === 'progressive' ? 'Cộng tiền theo từng bậc khối lượng. Giá bán dùng mốc chính xác đến 0,001 kg.' : 'Nhân toàn bộ khối lượng với đơn giá của bậc tương ứng; khung giá cố định tính theo mức đã cấu hình.'}</p></div>
      {selected.note && <Typography.Paragraph>{selected.note}</Typography.Paragraph>}
      <Typography.Title level={5}>Thông tin lưu trữ</Typography.Title><Typography.Paragraph type="secondary">Mã biểu giá: #{selected.id} · Cập nhật: {selected.updated_at ? dayjs(selected.updated_at).format('DD/MM/YYYY HH:mm') : 'Chưa có dữ liệu'}. {selected.used ? 'Đã được tham chiếu bởi chứng từ; tạo phiên bản mới để thay đổi giá.' : 'Chưa được tham chiếu bởi chứng từ.'}</Typography.Paragraph><Typography.Text type="secondary">Hệ thống chưa có quan hệ phiên bản và nhật ký thay đổi riêng cho bảng giá.</Typography.Text>
    </>}</Drawer>
    <Drawer title="Tính cước thử · Giá bán khách hàng" open={quoteOpen} size={600} onClose={() => setQuoteOpen(false)}>
      <Form form={quoteForm} layout="vertical" initialValues={{ weight:10, date:dayjs() }} onValuesChange={changed => { if ('route_id' in changed || 'service_id' in changed) quoteForm.setFieldValue('offering_id', undefined); setQuote(undefined); setQuoteError(''); }}>
        <Form.Item name="route_id" label="Tuyến vận chuyển" rules={[{ required:true }]}><Select options={data?.routes.map(s=>({value:s.id,label:s.name}))} /></Form.Item>
        <Form.Item name="service_id" label="Dịch vụ" rules={[{ required:true }]}><Select options={data?.services.map(s=>({value:s.id,label:s.name}))} /></Form.Item>
        <div className="rate-form-grid"><Form.Item name="weight" label="Cân tính phí (kg)" rules={[{ required:true }]}><InputNumber min={0.001} max={9999999.999} precision={3} /></Form.Item><Form.Item name="date" label="Ngày áp dụng" rules={[{ required:true }]}><DatePicker format="DD/MM/YYYY" /></Form.Item></div>
        <Form.Item name="customer_type" label="Nhóm khách hàng"><Select allowClear placeholder="Áp dụng chung" options={data?.customer_groups.map(s=>({value:s,label:s}))} /></Form.Item>
        {data?.can_cost && <Form.Item name="offering_id" label="So sánh giá vốn (tùy chọn)"><Select allowClear placeholder="Chọn đối tác cùng tuyến và dịch vụ" options={data.offerings.filter(o => o.route_id === quoteRoute && o.service_id === quoteService).map(o => ({value:o.id,label:o.partner.name}))} /></Form.Item>}
        <Button type="primary" block loading={quoting} icon={<CalculatorOutlined />} onClick={() => void calculate()}>Tính cước</Button>
      </Form>
      {quoteError && <Alert style={{marginTop:20}} type="error" showIcon title={quoteError} />}
      {quote && <div className="rate-quote-result"><Typography.Text type="secondary">BẢNG GIÁ ĐƯỢC ÁP DỤNG</Typography.Text><Typography.Title level={5}>{quote.rate_name}</Typography.Title><p>{quote.snapshot.chargeable_weight} kg · {method(quote.snapshot.calculation_method)}</p>
        {quote.snapshot.charged_tiers ? <Table size="small" rowKey={(_,i)=>String(i)} pagination={false} dataSource={quote.snapshot.charged_tiers} columns={[
          { title:'Cân áp dụng', dataIndex:'charged_weight', render:v=>`${v} kg` },{title:'Đơn giá',dataIndex:'unit_price',render:v=>money(v)}, {title:'Thành tiền',dataIndex:'amount_before_rounding',align:'right',render:v=>money(v)},
        ]} /> : <p>Đơn giá: {money(quote.snapshot.unit_price)}</p>}
        <div className="rate-quote-total"><span>Tổng tiền dự kiến</span><strong>{money(quote.total)}</strong></div><Typography.Text type="secondary">Kết quả được tính bằng bộ tính cước của backend.</Typography.Text>{quote.comparison && <div className="rate-method-note"><p>Giá vốn dự kiến: <strong>{money(quote.comparison.cost)}</strong></p><p>Chênh lệch: <strong>{money(quote.comparison.difference)}</strong> · {quote.comparison.percent}% giá bán</p><Typography.Text type="secondary">Mô phỏng với giả định cân tính vốn và bán bằng nhau. Chưa gồm phụ phí, phân bổ và đối soát; chưa phải lợi nhuận thực tế.</Typography.Text></div>}</div>}
    </Drawer>
    {data && editor && <RateEditor data={data} initialKind={tab === 'partner' ? 'partner' : 'retail'} rate={editor.rate} clone={editor.clone} onClose={() => setEditor(undefined)} onSaved={async () => { setEditor(undefined); await load(); }} />}
    {commercialOpen && <CommercialSetup onClose={()=>setCommercialOpen(false)} onSaved={load}/>}
  </div>;
};
