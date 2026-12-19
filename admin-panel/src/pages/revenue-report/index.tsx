import { useEffect, useRef, useState } from 'react';
import { BarChartOutlined, CheckCircleFilled, DownloadOutlined, FileSearchOutlined, FileTextOutlined, InfoCircleOutlined, InboxOutlined, ReloadOutlined, SafetyCertificateOutlined, WalletOutlined } from '@ant-design/icons';
import { Alert, Button, Card, Collapse, Empty, Progress, Skeleton, Space, Switch, Table, Tabs, message } from 'antd';
import { fetchAllFinancialRows, fetchFinancialOptions, fetchFinancialReport, type FinancialOption, type FinancialReport, type RevenueGroupBy, type RevenueReportInput } from './api';
import { MainKpis, MoneyTrend, ReceiptSources, FeeComposition, WatchList, SecondaryMetrics, SectionTitle, DimensionBreakdown } from './ReportCharts';
import { ReportFilters } from './ReportFilters';
import { ReportTable } from './ReportTables';
import { CalculationDrawer, VoucherDrawer } from './ReportDrawers';
import { businessDate, initialFilters, methodGroup, metric, money, number, reportInput, filterKey } from './presentation';
import { reportWorkbook } from './xlsx';
import './revenue-report.css';
import { PurchaseFeeReport } from './PurchaseFeeReport';
import { CustomsTaxReport } from './CustomsTaxReport';

function CashView({ report, input, onOpen }: { report: FinancialReport; input: RevenueReportInput; onOpen: (id: string) => void }) {
  const methods = report.groups.filter(g => g.dimension === 'method').map((g, i) => ({ ...g, id: i, title: methodGroup(g.label).title }));
  return <div className="bi-tab-content">
    <section className="bi-section bi-income-section"><SectionTitle title="Tiền đã nhận trong kỳ" description="Những khoản tiền mới đã được xác nhận theo ngày thực nhận." icon={<WalletOutlined />} />
      <div className="bi-cash-summary"><div className="bi-cash-main"><span>Tổng tiền thực nhận</span><strong>{money(metric(report, 'cash'))}</strong><small>Trong khoảng ngày đã áp dụng</small></div>
        {[['deposit_received', 'Tiền đặt cọc', 'blue'], ['wallet_topup', 'Nạp ví', 'green'], ['voucher_payment', 'Thanh toán phiếu', 'violet'], ['wallet_used', 'Thanh toán nội bộ', 'slate']].map(([key, title, tone]) => <div className={`bi-cash-tile bi-tone-${tone}`} key={key}><i><WalletOutlined /></i><span>{title}</span><b>{money(metric(report, key))}</b><small>{key === 'wallet_used' ? 'Không tính là tiền mới nhận' : 'Khoản đã xác nhận'}</small></div>)}
      </div>
      <div className="bi-grid bi-grid--cash"><ReceiptSources report={report} /><Card className="bi-panel" title={<div><b>Chi tiết tiền theo phương thức</b><p>Phân biệt loại khoản thu và nguồn xác nhận</p></div>}>
        <Table rowKey="id" size="small" dataSource={methods} pagination={false} scroll={{ x: 580 }} columns={[
          { title: 'Phương thức và xác nhận', dataIndex: 'title', width: 270 }, { title: 'Số tiền', dataIndex: 'amount', align: 'right', render: money },
          { title: 'Giao dịch', dataIndex: 'count', align: 'right', render: number }, { title: 'Gần nhất', dataIndex: 'latestAt', width: 120, render: v => businessDate(v) },
        ]} locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có khoản thu phù hợp" /> }} />
      </Card></div>
      <Collapse ghost className="bi-inline-collapse" items={[{ key: 'receipts', label: 'Xem từng giao dịch nhận tiền', children: <ReportTable section="cash" initial={report.cash} input={input} onOpen={onOpen} /> }]} />
    </section>
    <div className="bi-convention"><InfoCircleOutlined /><span>Tiền nhận tính theo ngày thực nhận; công nợ là số dư hiện tại của tập phiếu được chọn. Không trừ trực tiếp hai chỉ số này.</span></div>
    <section className="bi-section"><SectionTitle title="Khoản còn phải thu" description="Số dư hiện tại của các phiếu phát sinh trong kỳ, bao gồm khoản trả trước, COD và trả sau." icon={<InboxOutlined />} />
      <div className="bi-receivable-summary">{[
        ['Tổng còn phải thu', money(metric(report, 'remaining')), 'amber'], ['Số phiếu còn nợ', number(report.receivables.pagination.total), 'blue'],
        ['COD chưa tất toán', money(metric(report, 'cod')), 'violet'], ['Khoản trả sau', money(metric(report, 'postpaid')), 'slate'], ['Quá hạn có căn cứ', money(metric(report, 'overdue')), 'red'],
      ].map(([title, value, tone]) => <div className={`bi-tone-${tone}`} key={title}><span>{title}</span><b>{value}</b></div>)}</div>
      <ReportTable section="receivables" initial={report.receivables} input={input} onOpen={onOpen} />
    </section>
  </div>;
}

function FreightView({ report, input, onOpen, missingOnly, onMissing, onHelp }: { report: FinancialReport; input: RevenueReportInput; onOpen: (id: string) => void; missingOnly: boolean; onMissing: (v: boolean) => void; onHelp: () => void }) {
  const cost = metric(report, 'confirmedCost'); const coverage = metric(report, 'coverage');
  const total = metric(report, 'costPackages'); const covered = metric(report, 'costCoveredPackages');
  const noPackages = total === 0;
  return <div className="bi-tab-content">
    <div className="bi-cost-summary"><div><i><InboxOutlined /></i><span>Tỷ lệ kiện đã có giá vốn xác nhận<strong>{coverage == null ? 'Chưa có kiện' : `${number(coverage)}%`}</strong><Progress percent={coverage ?? 0} showInfo={false} strokeColor="#2d6cf6" size="small" /></span></div>
      <div><i><WalletOutlined /></i><span>Giá vốn đã xác nhận<strong>{money(cost)}</strong><small>{input.includeDemo ? 'Đang bao gồm dữ liệu demo' : 'Phân bổ đúng vào các kiện trong bộ lọc'}</small></span></div>
      <div><i><BarChartOutlined /></i><span>Chênh lệch cước và giá vốn đã xác nhận<strong>{metric(report, 'contribution') == null ? 'Chưa thể tính' : money(metric(report, 'contribution'))}</strong><small>{covered != null && total != null ? `Trong phạm vi ${number(covered)}/${number(total)} kiện có giá vốn` : 'Cần có giá vốn hợp lệ trước khi tính'}</small></span></div>
    </div>
    {cost == null && <div className="bi-cost-empty"><div className="bi-cost-illustration"><InboxOutlined /><FileSearchOutlined /></div><div><h3>{noPackages ? 'Không có kiện vận chuyển thuộc bộ lọc này.' : 'Chưa có giá vốn được xác nhận cho các kiện thuộc bộ lọc này.'}</h3><p>{noPackages ? 'Hãy mở rộng khoảng ngày, kho hoặc dịch vụ để xem các kiện liên quan.' : 'Chi phí còn thiếu hoặc chưa chốt đầy đủ, nên chưa thể tính chênh lệch cước. Giá chưa biết không được thay bằng 0.'}</p>
      <Space wrap><Button type="primary" icon={<FileSearchOutlined />} disabled={noPackages} onClick={() => onMissing(true)}>Xem các kiện chưa chốt giá vốn</Button><span className="bi-cost-demo-note"><InfoCircleOutlined /> {input.includeDemo ? 'Số liệu demo chỉ dùng kiểm tra' : 'Theo phạm vi dữ liệu của hệ thống'}</span></Space>
    </div></div>}
    <Card className="bi-panel" title={<Space><InboxOutlined /> So sánh cước khách và giá vốn theo kiện</Space>} extra={<Space><Switch size="small" aria-label="Chỉ xem kiện chưa chốt giá vốn" checked={missingOnly} onChange={onMissing} /><span className="bi-small">Chỉ xem kiện chưa chốt</span></Space>}>
      <ReportTable key={String(missingOnly)} section="freight" initial={report.freight} input={input} onOpen={onOpen} missingOnly={missingOnly} />
    </Card>
    <div className="bi-cost-explanation"><InfoCircleOutlined /><div><b>Vì sao chưa thể gọi đây là lợi nhuận?</b><p>Chênh lệch này mới so sánh cước và giá vốn trên các kiện có đủ dữ liệu. Các chi phí khác và tiền khách chưa thanh toán cần được theo dõi riêng.</p></div><Button onClick={onHelp}>Cách tính các chỉ số</Button></div>
  </div>;
}

function DetailView({ report, input, onOpen, selected }: { report: FinancialReport; input: RevenueReportInput; onOpen: (id: string) => void; selected?: string }) {
  const [warnings, setWarnings] = useState(false);
  const count = report.quality.pagination.total;
  return <div className="bi-tab-content">
    <section className="bi-section bi-quality-section"><SectionTitle title="Cảnh báo đối soát" icon={<SafetyCertificateOutlined />} />
      {count ? <div className="bi-quality-warning"><FileSearchOutlined /><div><b>{number(count)} chứng từ cần kiểm tra</b><p>Có chênh lệch số tiền, chứng từ thiếu hoặc khoản cấn trừ cần đối chiếu. Dữ liệu gốc được giữ nguyên.</p></div><Button onClick={() => setWarnings(v => !v)}>{warnings ? 'Thu gọn cảnh báo' : 'Xem cảnh báo'}</Button></div>
        : <div className="bi-quality-ok"><CheckCircleFilled /><div><b>Không có cảnh báo đối soát</b><p>Các chứng từ trong kỳ không phát hiện sai lệch theo các quy tắc kiểm tra hiện có.</p></div></div>}
      {warnings && count > 0 && <ReportTable section="quality" initial={report.quality} input={input} onOpen={onOpen} selected={selected} />}
    </section>
    <Card className="bi-panel" title={<div><b><FileTextOutlined /> Danh sách phiếu giao dịch</b><p>Bao gồm phiếu đặt cọc và phiếu thanh toán đơn hàng</p></div>}>
      <ReportTable section="sales" initial={report.sales} input={input} onOpen={onOpen} selected={selected} searchable />
    </Card>
    <Collapse ghost className="bi-inline-collapse" items={[{ key: 'components', label: 'Xem chi tiết từng khoản phải trả và cấn trừ', children: <ReportTable section="components" initial={report.components} input={input} onOpen={onOpen} /> }]} />
  </div>;
}

export const RevenueReportPage = () => {
  const [input, setInput] = useState(() => {
    const filters = initialFilters();
    const params = new URLSearchParams(window.location.search);
    const from = params.get('from');
    const to = params.get('to');
    const date = /^\d{4}-\d{2}-\d{2}$/;
    return from && to && date.test(from) && date.test(to) && from <= to
      ? { ...filters, dateFrom: from, dateTo: to }
      : filters;
  });
  const [draft, setDraft] = useState(input);
  const [report, setReport] = useState<FinancialReport>();
  const [options, setOptions] = useState<FinancialOption[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [reload, setReload] = useState(0);
  const [tab, setTab] = useState('overview');
  const [selected, setSelected] = useState<string>();
  const [help, setHelp] = useState(false);
  const [missingOnly, setMissingOnly] = useState(false);
  const [exportPage, setExportPage] = useState(0);
  const exportAbort = useRef<AbortController | null>(null);
  useEffect(() => {
    let active = true;
    fetchFinancialOptions().then(r => { if (active) setOptions(r); }).catch(() => { if (active) message.warning('Chưa tải được danh sách bộ lọc. Bấm Làm mới để thử lại.'); });
    return () => { active = false; };
  }, [reload]);
  useEffect(() => {
    const controller = new AbortController(); setLoading(true); setError('');
    fetchFinancialReport(reportInput(input), controller.signal).then(r => { if (!controller.signal.aborted) setReport(r); })
      .catch(e => { if (!controller.signal.aborted) setError(e.message); }).finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [input, reload]);
  useEffect(() => () => exportAbort.current?.abort(), []);
  const apply = () => { setInput({ ...draft }); setSelected(undefined); setMissingOnly(false); };
  const group = (value: RevenueGroupBy) => { if (value !== input.groupBy) { setInput(i => ({ ...i, groupBy: value })); setDraft(d => ({ ...d, groupBy: value })); } };
  const missing = () => { setMissingOnly(true); setTab('freight'); };
  const exportReport = async () => {
    const controller = new AbortController(); exportAbort.current = controller; setExportPage(1);
    try {
      const all = await fetchAllFinancialRows(input, setExportPage, controller.signal);
      const url = URL.createObjectURL(new Blob([reportWorkbook(all, input)], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
      const anchor = document.createElement('a'); anchor.href = url; anchor.download = `bao-cao-tai-chinh-${input.dateFrom}-${input.dateTo}.xlsx`; anchor.click(); setTimeout(() => URL.revokeObjectURL(url), 1000);
      message.success('Đã xuất đầy đủ báo cáo và định nghĩa chỉ số.');
    } catch (e) { if (!controller.signal.aborted) message.error(e instanceof Error ? e.message : 'Không xuất được báo cáo'); }
    finally { exportAbort.current = null; setExportPage(0); }
  };
  // Children receive the applied input object; table requests never update dashboard totals.
  const contentInput = input;
  const tabs = [{key:'purchase',label:'Phí mua hộ'}, { key: 'overview', label: 'Tổng quan' }, { key: 'cash', label: 'Thu tiền & công nợ' }, { key: 'freight', label: 'Giá vốn & hiệu quả' }, { key: 'quality', label: 'Chi tiết & đối soát' }, { key: 'customs', label: 'Thuế nhập khẩu' }];
  return <div className="revenue-report bi-workspace">
    <header className="bi-header"><div><span>VIỆT TRUNG ORDER · TÀI CHÍNH</span><h1>Báo cáo doanh thu</h1><p>Tổng quan tài chính và hiệu quả vận chuyển</p></div><Space wrap><Button ghost icon={<InfoCircleOutlined />} onClick={() => setHelp(true)}>Cách tính các chỉ số</Button><Button type="primary" icon={<DownloadOutlined />} loading={exportPage > 0} disabled={loading || !!error || !report} onClick={exportReport}>Xuất XLSX{exportPage > 0 ? ` · trang ${exportPage}` : ''}</Button></Space></header>
    <ReportFilters draft={draft} applied={input} options={options} onChange={setDraft} onApply={apply} onReset={() => setDraft(initialFilters())} loading={loading || exportPage > 0} />
    <Tabs className="bi-tabs" activeKey={tab} onChange={setTab} items={tabs} />
    {exportPage > 0 && <div className="bi-export-progress"><span>Đang lấy đầy đủ dữ liệu báo cáo · trang {exportPage}</span><Button size="small" onClick={() => exportAbort.current?.abort()}>Hủy xuất</Button></div>}
    {input.includeDemo && <Alert className="bi-demo-alert" type="warning" showIcon title="Đang xem cả dữ liệu demo" description="Các số liệu này bao gồm dữ liệu thử nghiệm và không đại diện kết quả vận hành chính thức." />}
    {tab === 'customs' ? <CustomsTaxReport key={filterKey(input)} input={input} options={options} onVoucher={setSelected} /> :
      error ? <Alert type="error" showIcon title="Không tải được báo cáo" description={error} action={<Button onClick={() => setReload(n => n + 1)}>Thử lại</Button>} /> : loading || !report ? <div className="bi-loading" aria-label="Đang tải báo cáo"><div className="bi-kpis">{[1, 2, 3, 4].map(i => <Card key={i}><Skeleton active paragraph={{ rows: 2 }} /></Card>)}</div><Card><Skeleton active paragraph={{ rows: 7 }} /></Card></div> : <div key={filterKey(input)}>
      {tab === 'overview' && <div className="bi-tab-content"><MainKpis report={report} /><div className="bi-convention"><InfoCircleOutlined /><span><b>Quy ước:</b> Tiền nhận tính theo ngày thực nhận; công nợ là số dư hiện tại của tập phiếu được chọn.</span></div>
        <Card className="bi-panel" title="Thuế thu hộ và quyết toán trong kỳ"><Space wrap size="large">
          {([['taxBilled', 'Thuế đã lập phiếu'], ['taxRecovered', 'Thuế thu lại theo phân bổ'], ['partnerTaxSettled', 'Đã quyết toán thuế đối tác']] as const)
            .map(([key, label]) => <div key={key}><div>{label}</div><strong>{money(metric(report, key))}</strong></div>)}
        </Space></Card>
        <SecondaryMetrics report={report} /><div className="bi-grid bi-grid--overview"><MoneyTrend report={report} input={input} onGroup={group} /><ReceiptSources report={report} /></div><div className="bi-grid bi-grid--equal"><FeeComposition report={report} onDetails={() => setTab('quality')} /><WatchList report={report} onTab={setTab} onMissing={missing} /></div>
        <Collapse ghost className="bi-inline-collapse" items={[{ key: 'dimensions', label: 'Xem phân bổ theo kho và tuyến vận chuyển', children: <div className="bi-grid bi-grid--equal"><DimensionBreakdown report={report} dimension="warehouse" title="Tổng tiền theo phiếu tại từng kho" /><DimensionBreakdown report={report} dimension="route" title="Cước theo tuyến vận chuyển" /></div> }]} />
      </div>}
    {tab === 'overview' && <DimensionBreakdown report={report} dimension="vasService" title="Phí dịch vụ gia tăng" />}
    {tab === 'purchase' && <PurchaseFeeReport dateFrom={String(input.dateFrom)} dateTo={String(input.dateTo)} customerId={input.customerId ? String(input.customerId) : undefined} />}
      {tab === 'cash' && <CashView report={report} input={contentInput} onOpen={setSelected} />}
      {tab === 'freight' && <FreightView report={report} input={contentInput} onOpen={setSelected} missingOnly={missingOnly} onMissing={setMissingOnly} onHelp={() => setHelp(true)} />}
      {tab === 'quality' && <DetailView report={report} input={contentInput} onOpen={setSelected} selected={selected} />}
      <footer className="bi-footer"><span>Dữ liệu cập nhật lúc {businessDate(report.generatedAt, true)} · Giờ Việt Nam (UTC+7)</span><Button type="text" size="small" icon={<ReloadOutlined />} onClick={() => setReload(n => n + 1)}>Làm mới số liệu</Button></footer>
    </div>}
    <CalculationDrawer open={help} onClose={() => setHelp(false)} report={report} /><VoucherDrawer key={selected ?? 'closed'} selected={selected} input={input} onClose={() => setSelected(undefined)} />
  </div>;
};

export default RevenueReportPage;
