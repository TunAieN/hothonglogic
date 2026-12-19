import { useEffect, useState } from 'react';
import { Alert, Button, Card, Col, Drawer, Form, InputNumber, Progress, Row, Select, Space, Statistic, Table } from 'antd';
import { crossBorderRequest } from '../../providers/crossBorderTransport';
import type { FinancialOption, RevenueReportInput } from './api';
import { businessDate, money } from './presentation';
import { createXlsx } from './xlsx';

type Money = string | number;
type Metrics = Record<'duty' | 'vat' | 'obligation' | 'billed' | 'unbilled' | 'collected' | 'billed_open' | 'receivable' | 'unallocated' | 'zero_lines', Money>;
type Batch = Metrics & { batch_id: number; batch_code: string; partner?: string; confirmed_at: string; customs_record_id: number };
type Source = Batch & { id: number; order_code: string; voucher_id?: number; voucher_code?: string; issued_at?: string; customer: string;
  product_name?: string; tracking_number?: string; allocation_unknown: number };
type Page<T> = { rows: T[]; total: number; page: number; per_page: number };
type Report = { totals: Metrics; partner: { advanced: Money; settled: Money; payable: Money };
  activity: { issued: Money; collected: Money; partner_settled: Money };
  pending: { count: number; rows: { id: number; batch_code: string; status: string | null; departed_at: string }[] };
  batches: Page<Batch> };
type Pickers = { batchId?: number; orderId?: number };
const metrics: [keyof Metrics, string][] = [
  ['duty', 'Thuế nhập khẩu'], ['vat', 'VAT nhập khẩu'], ['obligation', 'Nghĩa vụ đã xác nhận'],
  ['billed', 'Đã lập phiếu còn hiệu lực'], ['unbilled', 'Chưa lập phiếu'], ['collected', 'Đã thu có phân bổ'],
  ['billed_open', 'Đã lập phiếu, còn phải thu'], ['receivable', 'Tổng còn phải thu xác định'],
  ['unallocated', 'Chưa xác định phân bổ'],
];
const formatMoney = (v: Money) => money(Number(v));

function useTaxRequest<T>(path?: string) {
  const [data, setData] = useState<T>();
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  const [retry, setRetry] = useState(0);
  useEffect(() => {
    if (!path) return;
    const controller = new AbortController();
    setLoading(true);
    setError('');
    crossBorderRequest<T>(path, 'GET', undefined, controller.signal)
      .then(result => { if (!controller.signal.aborted) setData(result); })
      .catch((reason: Error) => { if (!controller.signal.aborted) { setData(undefined); setError(reason.message); } })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [path, retry]);
  return { data, error, loading, retry: () => setRetry(value => value + 1) };
}

export function CustomsTaxReport({ input, options, onVoucher }: { input: RevenueReportInput; options: FinancialOption[]; onVoucher: (id: string) => void }) {
  const [filters, setFilters] = useState<Pickers & { customerId?: string; partnerId?: string; orderKind?: string }>(
    { customerId: input.customerId, partnerId: input.partnerId, orderKind: input.orderKind });
  const [page, setPage] = useState(1);
  const [detailPage, setDetailPage] = useState(1);
  const [selected, setSelected] = useState<Batch>();
  const query = new URLSearchParams({ dateFrom: input.dateFrom.slice(0, 10), dateTo: input.dateTo.slice(0, 10) });
  Object.entries(filters).forEach(([key, value]) => { if (value) query.set(key, String(value)); });
  const result = useTaxRequest<Report>(`reports/customs-tax?${query}&page=${page}`);
  const source = useTaxRequest<Page<Source>>(selected ? `reports/customs-tax/${selected.batch_id}?${query}&page=${detailPage}` : undefined);
  const report = result.data;
  const update = (change: Partial<typeof filters>) => { setFilters(current => ({ ...current, ...change })); setPage(1); setSelected(undefined); };
  const selection = (kind: string) => options.filter(option => option.kind === kind).map(option => ({ value: option.value, label: `${option.label} · #${option.value}` }));
  const scopedToCustomer = Boolean(filters.customerId || filters.orderId || filters.orderKind);
  const exportPage = () => {
    if (!report) return;
    const content = createXlsx([
      { name: 'Tổng hợp', rows: [['Chỉ tiêu', 'Giá trị VND'], ...metrics.map(([key, label]) => [label, Number(report.totals[key])])] },
      { name: 'Lô trang đang xem', rows: [['Mã lô', 'Đối tác', 'Ngày xác nhận (UTC)', ...metrics.map(([, label]) => label)],
        ...report.batches.rows.map(row => [row.batch_code, row.partner, row.confirmed_at, ...metrics.map(([key]) => Number(row[key]))])] },
    ]);
    const url = URL.createObjectURL(new Blob([content], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = `thue-nhap-khau-trang-${page}.xlsx`;
    link.click();
    window.setTimeout(() => URL.revokeObjectURL(url), 1000);
  };
  return <div className="bi-tab-content">
    <Card className="bi-panel" title="Báo cáo thuế nhập khẩu" extra={<Button onClick={exportPage} disabled={!report || result.loading}>Xuất XLSX trang này</Button>}>
      <Form layout="inline" onFinish={(values: Pickers) => update(values)}>
        <Form.Item label="ID lô" name="batchId"><InputNumber min={1} precision={0} /></Form.Item>
        <Form.Item label="ID đơn" name="orderId"><InputNumber min={1} precision={0} /></Form.Item>
        <Form.Item><Button htmlType="submit">Lọc lô và đơn</Button></Form.Item>
      </Form>
      <Space wrap style={{ marginTop: 12 }}>
        <Select aria-label="Khách hàng" allowClear showSearch={{ optionFilterProp: 'label' }} placeholder="Khách hàng"
          value={filters.customerId} options={selection('customer')} style={{ width: 190 }} onChange={customerId => update({ customerId })} />
        <Select aria-label="Đối tác" allowClear showSearch={{ optionFilterProp: 'label' }} placeholder="Đối tác"
          value={filters.partnerId} options={selection('partner')} style={{ width: 180 }} onChange={partnerId => update({ partnerId })} />
        <Select aria-label="Loại đơn" allowClear placeholder="Loại đơn" value={filters.orderKind} style={{ width: 140 }}
          options={[{ value: 'purchase', label: 'Mua hộ' }, { value: 'consignment', label: 'Ký gửi' }]} onChange={orderKind => update({ orderKind })} />
        <Button onClick={result.retry}>Làm mới</Button>
      </Space>
      <p>Kỳ {input.dateFrom.slice(0, 10)} – {input.dateTo.slice(0, 10)} theo giờ Việt Nam. Số dư hiện tại của các lô được xác nhận trong kỳ.</p>
      {result.error && <Alert type="error" showIcon title={result.error} />}
    </Card>
    {report && <>
      <Row gutter={[12, 12]}>{metrics.map(([key, label]) => <Col xs={24} sm={12} lg={8} xl={6} key={key}>
        <Card size="small" className="bi-panel" loading={result.loading}><Statistic title={label} value={formatMoney(report.totals[key])} /></Card>
      </Col>)}</Row>
      <Row gutter={[12, 12]}>
        <Col xs={24} xl={12}><Card className="bi-panel" title="Tình hình thu tiền thuế">
          {(['collected', 'billed_open', 'unbilled', 'unallocated'] as const).map(key => {
            const total = Number(report.totals.obligation);
            const percentage = total ? 100 * Number(report.totals[key]) / total : 0;
            return <div key={key}><span>{metrics.find(metric => metric[0] === key)?.[1]} · {formatMoney(report.totals[key])}</span>
              <Progress percent={percentage} showInfo={false} strokeColor={key === 'collected' ? '#19704e' : '#214c85'} /></div>;
          })}
          <p>{report.totals.zero_lines} dòng thuế 0 đồng đã xác nhận. Thuế chưa xác định phân bổ được theo dõi riêng ngoài số còn phải thu xác định.</p>
        </Card></Col>
        <Col xs={24} xl={12}><Card className="bi-panel" title="Đối soát thuế với đối tác">
          {scopedToCustomer ? <p>Chọn phạm vi lô hoặc đối tác để xem công nợ đối tác cấp lô.</p> : <Space size="large" wrap>
            <Statistic title="Đã ứng" value={formatMoney(report.partner.advanced)} />
            <Statistic title="Đã quyết toán" value={formatMoney(report.partner.settled)} />
            <Statistic title="Còn phải trả" value={formatMoney(report.partner.payable)} />
          </Space>}
          <p>Số dư đối tác hiện tại trong phạm vi lô và đối tác đã chọn.</p>
          <p>Phát sinh trong kỳ · Lập phiếu {formatMoney(report.activity.issued)} · Thu khách theo phân bổ {formatMoney(report.activity.collected)}
            {!scopedToCustomer && <> · Quyết toán đối tác {formatMoney(report.activity.partner_settled)}</>}</p>
        </Card></Col>
      </Row>
      <Card className="bi-panel" title="Thuế đã xác nhận theo lô">
        <Table<Batch> rowKey="batch_id" size="small" loading={result.loading} dataSource={report.batches.rows} scroll={{ x: 1100 }}
          pagination={{ current: page, pageSize: report.batches.per_page, total: report.batches.total, onChange: setPage, showSizeChanger: false }}
          columns={[
            { title: 'Mã lô', dataIndex: 'batch_code', render: (_, row) => <Button type="link" onClick={() => { setSelected(row); setDetailPage(1); }}>{row.batch_code}</Button> },
            { title: 'Đối tác', dataIndex: 'partner' }, { title: 'Ngày xác nhận', dataIndex: 'confirmed_at', render: value => businessDate(value, true) },
            ...metrics.filter(([key]) => ['obligation', 'billed', 'collected', 'receivable', 'unallocated'].includes(key))
              .map(([key, label]) => ({ title: label, dataIndex: key, render: formatMoney })),
          ]} />
      </Card>
      <Card className="bi-panel" title={`Chưa xác nhận chi phí thuế · ${report.pending.count} lô`}>
        <p>Lô yêu cầu xác nhận có ngày xuất kho trong kỳ. Hiển thị tối đa 20 lô gần nhất.</p>
        {report.pending.rows.length > 0 && <Table rowKey="id" size="small" pagination={false} dataSource={report.pending.rows} columns={[
          { title: 'Mã lô', dataIndex: 'batch_code' }, { title: 'Ngày xuất kho', dataIndex: 'departed_at', render: value => businessDate(value, true) },
          { title: 'Trạng thái', dataIndex: 'status', render: value => value === 'estimated' ? 'Đã dự tính' : value === 'draft' ? 'Bản nháp' : 'Chưa có bản tính' },
        ]} />}
      </Card>
    </>}
    <Drawer open={Boolean(selected)} onClose={() => setSelected(undefined)} size="large" title={`Nguồn thuế · ${selected?.batch_code ?? ''}`}>
      {selected && <p>Hồ sơ thông quan #{selected.customs_record_id} · Xác nhận {businessDate(selected.confirmed_at, true)}</p>}
      {source.error && <Alert title={source.error} type="error" />}
      <Table<Source> rowKey="id" size="small" loading={source.loading} scroll={{ x: 770 }} dataSource={source.data?.rows ?? []}
        pagination={{ current: detailPage, pageSize: source.data?.per_page ?? 20, total: source.data?.total ?? 0, onChange: setDetailPage, showSizeChanger: false }}
        columns={[
          { title: 'Dòng thuế', dataIndex: 'id' }, { title: 'Khách / Đơn / Sản phẩm', render: (_, row) => [row.customer, row.order_code, row.product_name].filter(Boolean).join(' · ') },
          { title: 'Kiện', dataIndex: 'tracking_number' }, { title: 'Thuế nhập khẩu', dataIndex: 'duty', render: formatMoney },
          { title: 'VAT', dataIndex: 'vat', render: formatMoney },
          { title: 'Đã thu', render: (_, row) => Number(row.allocation_unknown) ? 'Chưa xác định' : formatMoney(row.collected) },
          { title: 'Phiếu đang hiệu lực', render: (_, row) => row.voucher_id
            ? <><Button type="link" onClick={() => { setSelected(undefined); onVoucher(String(row.voucher_id)); }}>{row.voucher_code}</Button>
              <div>{businessDate(row.issued_at, true)}</div></> : 'Chưa lập phiếu' },
        ]} />
    </Drawer>
  </div>;
}
