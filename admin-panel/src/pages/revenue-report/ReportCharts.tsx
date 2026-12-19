import { useState } from 'react';
import { ArrowDownOutlined, ArrowUpOutlined, BarChartOutlined, DollarOutlined, FileTextOutlined, InboxOutlined, InfoCircleOutlined, SwapOutlined, WalletOutlined } from '@ant-design/icons';
import { Button, Card, Empty, Segmented, Tooltip } from 'antd';
import type { FinancialReport, RevenueGroupBy, RevenueReportInput } from './api';
import { compactMoney, fee, label, metric, money, number, periodLabel } from './presentation';

export function MainKpis({ report }: { report: FinancialReport }) {
  const rows = [
    { key: 'payable', title: 'Tổng tiền theo phiếu phát sinh', value: metric(report, 'payable'), hint: 'Phiếu tạo trong kỳ, sau các khoản cấn trừ', icon: <FileTextOutlined />, tone: 'blue' },
    { key: 'cash', title: 'Tiền thực nhận trong kỳ', value: metric(report, 'cash'), hint: 'Gồm tiền cọc, thanh toán phiếu và nạp ví', icon: <WalletOutlined />, tone: 'green' },
    { key: 'remaining', title: 'Số dư còn phải thu', value: metric(report, 'remaining'), hint: 'Số dư hiện tại của các phiếu thuộc kỳ này', icon: <DollarOutlined />, tone: 'amber' },
    { key: 'services', title: 'Doanh thu dịch vụ', value: metric(report, 'services'), hint: 'Phí dịch vụ sau điều chỉnh theo ngày lập phiếu', icon: <InboxOutlined />, tone: 'violet' },
  ];
  return <div className="bi-kpis">{rows.map(row => {
    const change = report.metrics.find(m => m.key === row.key)?.changePercent;
    return <article key={row.key} className={`bi-kpi bi-tone-${row.tone}`}>
      <div className="bi-kpi-head"><Tooltip title={row.hint}><span>{row.title}</span></Tooltip><i>{row.icon}</i></div>
      <strong>{money(row.value)}</strong><p>{row.hint}</p>
      {change != null && <small className="bi-kpi-change">{change >= 0 ? <ArrowUpOutlined /> : <ArrowDownOutlined />} {number(Math.abs(change))}% so với kỳ trước</small>}
    </article>;
  })}</div>;
}

export function SecondaryMetrics({ report }: { report: FinancialReport }) {
  return <div className="bi-secondary">
    <div className="bi-counts">{[['orders', 'đơn'], ['vouchers', 'phiếu'], ['packages', 'kiện']].map(([key, text]) => <span key={key}><b>{number(metric(report, key))}</b> {text}</span>)}</div>
    <div className="bi-minor-metrics">
      <span>Tiền cọc <b>{money(metric(report, 'deposit_received'))}</b></span>
      <span>Nạp ví <b>{money(metric(report, 'wallet_topup'))}</b></span>
      <Tooltip title="Các khoản đã khấu trừ hoặc cấn trừ trên phiếu, không phải khoản tiền mới nhận"><span>Cấn trừ <b>{money(metric(report, 'adjustments'))}</b></span></Tooltip>
      <span>Cước Trung–Việt <b>{money(fee(report, "weight_fee", "shipping_fee"))}</b></span>
      <span>Phụ phí <b>{money(fee(report, 'surcharge'))}</b></span>
      <span>Dịch vụ gia tăng <b>{money(metric(report, 'vasRevenue'))}</b></span>
      <Tooltip title="Để trống khi còn dịch vụ chưa xác nhận giá vốn. Giá vốn bằng 0 vẫn là dữ liệu đã xác nhận."><span>Giá vốn dịch vụ <b>{money(metric(report, 'vasConfirmedCost'))}</b></span></Tooltip>
      <span>Chênh lệch dịch vụ <b>{money(metric(report, 'vasContribution'))}</b></span>
    </div>
  </div>;
}

export function MoneyTrend({ report, input, onGroup }: { report: FinancialReport; input: RevenueReportInput; onGroup: (group: RevenueGroupBy) => void }) {
  const [showPrevious, setShowPrevious] = useState(false);
  const rows = report.timeline;
  const values = rows.flatMap(r => [r.sales, r.cash, ...(showPrevious && r.previousSales != null ? [r.previousSales] : [])]);
  const max = Math.max(1, ...values); const min = Math.min(0, ...values);
  const y = (v: number) => 195 - (v - min) / (max - min) * 166;
  const x = (i: number) => 64 + i / Math.max(1, rows.length - 1) * 620;
  const path = (key: 'sales' | 'cash' | 'previousSales') => rows.map((r, i) => r[key] == null ? '' : `${i ? 'L' : 'M'}${x(i)},${y(r[key]!)}`).join(' ');
  const previousAvailable = rows.some(r => r.previousSales != null && r.previousSales !== 0);
  return <Card className="bi-panel bi-trend" title={<div><b>Tiền phát sinh và tiền đã nhận</b><p>Giá trị phiếu theo ngày tạo · Tiền nhận theo ngày thực nhận</p></div>}
    extra={<Segmented aria-label="Nhóm biểu đồ" size="small" value={input.groupBy} options={[{ value: 'DAY', label: 'Ngày' }, { value: 'WEEK', label: 'Tuần' }, { value: 'MONTH', label: 'Tháng' }, ...(!['DAY', 'WEEK', 'MONTH'].includes(input.groupBy) ? [{ value: input.groupBy, label: input.groupBy === 'QUARTER' ? 'Quý' : 'Năm' }] : [])]} onChange={v => onGroup(v as RevenueGroupBy)} />}>
    {!rows.length || values.every(v => v === 0) ? <div className="bi-chart-empty"><Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có phát sinh hoặc tiền nhận trong kỳ" /></div> : <svg viewBox="0 0 710 245" role="img" aria-label="Biểu đồ giá trị phiếu phát sinh và tiền thực nhận">
      {[0, 0.25, 0.5, 0.75, 1].map(t => <g key={t}><line x1="64" x2="688" y1={29 + t * 166} y2={29 + t * 166} className="bi-grid-line" /><text x="54" y={33 + t * 166} textAnchor="end">{compactMoney(max - (max - min) * t)}</text></g>)}
      <path d={`${path('sales')} L${x(rows.length - 1)},${y(0)} L${x(0)},${y(0)} Z`} className="bi-chart-area" />
      {showPrevious && <path d={path('previousSales')} fill="none" stroke="#95a3ba" strokeWidth="2" strokeDasharray="5 5" />}
      <path d={path('sales')} fill="none" stroke="#2d6cf6" strokeWidth="3" strokeLinejoin="round" />
      <path d={path('cash')} fill="none" stroke="#13a57f" strokeWidth="3" strokeLinejoin="round" />
      {rows.map((r, i) => <g key={r.period}>
        {(['sales', 'cash'] as const).map(key => <Tooltip key={key} trigger={['hover', 'focus']} title={<div className="bi-chart-tip"><b>{periodLabel(r.period, input)}</b><span>Phiếu phát sinh <strong>{money(r.sales)}</strong></span><span>Tiền thực nhận <strong>{money(r.cash)}</strong></span>{showPrevious && r.previousSales != null && <span>Phiếu kỳ trước <strong>{money(r.previousSales)}</strong></span>}</div>}>
          <circle tabIndex={0} aria-label={`${periodLabel(r.period, input)}: ${key === 'sales' ? 'Phiếu phát sinh' : 'Tiền thực nhận'} ${money(r[key])}`} cx={x(i)} cy={y(r[key])} r={rows.length > 45 ? 2.5 : 4.5} fill="white" stroke={key === 'sales' ? '#2d6cf6' : '#13a57f'} strokeWidth="2.5" className="bi-chart-point" />
        </Tooltip>)}
        {(i === 0 || i === rows.length - 1 || i % Math.max(1, Math.ceil(rows.length / 5)) === 0) && <text x={x(i)} y="222" textAnchor="middle">{periodLabel(r.period, input)}</text>}
      </g>)}
    </svg>}
    <div className="bi-chart-legend"><span><i className="blue" />Tổng tiền theo phiếu phát sinh</span><span><i className="green" />Tiền thực nhận</span></div>
    <div className="bi-comparison">{previousAvailable ? <Button type="link" size="small" onClick={() => setShowPrevious(v => !v)}>{showPrevious ? 'Ẩn' : 'Xem'} phiếu phát sinh kỳ trước</Button> : <span>Chưa có phát sinh kỳ trước để so sánh.</span>}</div>
  </Card>;
}

export function ReceiptSources({ report }: { report: FinancialReport }) {
  const total = metric(report, 'cash');
  const rows = [{ key: 'deposit_received', title: 'Tiền đặt cọc', tone: 'blue' }, { key: 'wallet_topup', title: 'Tiền nạp ví', tone: 'green' }, { key: 'voucher_payment', title: 'Thanh toán phiếu', tone: 'violet' }];
  return <Card className="bi-panel bi-receipt-sources" title={<div><b>Tiền đã nhận đến từ đâu?</b><p>Tiền mới được xác nhận trong khoảng ngày chọn</p></div>}>
    <div className="bi-receipt-total"><span>Tổng nhận trong kỳ<strong>{money(total)}</strong></span><span className="bi-confirmed">Đã xác nhận</span></div>
    {rows.map(row => {
      const value = metric(report, row.key);
      const percent = total != null && total > 0 && value != null && value >= 0 ? value / total * 100 : null;
      return <div className="bi-breakdown-row" key={row.key}><div><span>{row.title}</span><b>{money(value)}{percent != null && <small> · {number(percent)}%</small>}</b></div><div className="bi-track"><i className={row.tone} style={{ width: `${Math.min(100, percent ?? 0)}%` }} /></div></div>;
    })}
    <p className="bi-footnote"><SwapOutlined /> Tiền dùng từ ví là thanh toán nội bộ, không cộng thành tiền nhận mới.</p>
  </Card>;
}

export function FeeComposition({ report, onDetails }: { report: FinancialReport; onDetails: () => void }) {
  const rows = [
    { title: 'Cước Trung–Việt', amount: fee(report, 'weight_fee', 'shipping_fee'), tone: 'blue' },
    ...(fee(report, 'purchase_fee') ? [{title:'Phí mua hộ',amount:fee(report,'purchase_fee'),tone:'violet'}] : []),
    { title: 'Phí giao nội địa Việt Nam', amount: fee(report, 'domestic_shipping'), tone: 'green' },
    { title: 'Các khoản phụ phí', amount: fee(report, 'surcharge'), tone: 'amber' },
    ...(fee(report, 'china_domestic_shipping') ? [{ title: 'Phí giao nội địa Trung Quốc', amount: fee(report, 'china_domestic_shipping'), tone: 'violet' }] : []),
  ];
  const max = Math.max(1, ...rows.map(r => Math.abs(r.amount ?? 0)));
  return <Card className="bi-panel" title={<div><b>Cơ cấu cước và phụ phí</b><p>Không gồm hàng hóa, tiền đặt cọc và cấn trừ</p></div>} extra={<Button type="link" size="small" onClick={onDetails}>Xem chi tiết →</Button>}>
    {rows.map(row => <div className="bi-fee-row" key={row.title}><span>{row.title}</span><div className="bi-track"><i className={row.amount != null && row.amount < 0 ? 'red' : row.tone} style={{ width: `${Math.abs(row.amount ?? 0) / max * 100}%` }} /></div><b>{money(row.amount)}</b></div>)}
    <p className="bi-footnote">Giá trị cước theo phiếu, không đại diện cho lợi nhuận thực tế.</p>
  </Card>;
}

export function WatchList({ report, onTab, onMissing }: { report: FinancialReport; onTab: (key: string) => void; onMissing: () => void }) {
  const total = metric(report, 'costPackages'); const covered = metric(report, 'costCoveredPackages');
  const missing = total != null && covered != null ? total - covered : null;
  const rows = [
    { title: 'Phiếu đang còn tiền phải thu', note: 'Theo dõi các khoản chưa hoàn tất thanh toán', value: `${number(report.receivables.pagination.total)} phiếu`, tone: 'amber', icon: <DollarOutlined />, action: () => onTab('cash') },
    { title: 'COD đã phê duyệt, chưa tất toán', note: 'Khoản chờ thu hộ, chưa tính là tiền đã nhận', value: money(metric(report, 'cod')), tone: 'violet', icon: <SwapOutlined />, action: () => onTab('cash') },
    { title: 'Kiện chưa có giá vốn xác nhận', note: 'Chưa thể tính chênh lệch cước của các kiện này', value: missing == null ? 'Chưa đủ dữ liệu' : `${number(missing)} kiện`, tone: 'blue', icon: <InboxOutlined />, action: onMissing },
    ...(report.quality.pagination.total ? [{ title: 'Chứng từ cần đối chiếu', note: 'Kiểm tra số tiền và các khoản cấn trừ', value: `${number(report.quality.pagination.total)} cảnh báo`, tone: 'red', icon: <InfoCircleOutlined />, action: () => onTab('quality') }] : []),
  ];
  return <Card className="bi-panel" title={<div><b>Những việc cần theo dõi</b><p>Các dấu hiệu nổi bật trong dữ liệu thuộc bộ lọc</p></div>} extra={<Button type="link" size="small" onClick={() => onTab('quality')}>Xem tất cả →</Button>}>
    <div className="bi-watch-list">{rows.map(row => <button type="button" onClick={row.action} key={row.title} className={`bi-watch-row bi-tone-${row.tone}`}><i>{row.icon}</i><span><b>{row.title}</b><small>{row.note}</small></span><em>{row.value}</em></button>)}</div>
  </Card>;
}

export function SectionTitle({ title, description, icon = <BarChartOutlined /> }: { title: string; description?: string; icon?: React.ReactNode }) {
  return <div className="bi-section-heading"><i>{icon}</i><div><h3>{title}</h3>{description && <p>{description}</p>}</div></div>;
}

export function DimensionBreakdown({ report, dimension, title }: { report: FinancialReport; dimension: string; title: string }) {
  const rows = report.groups.filter(g => g.dimension === dimension);
  const max = Math.max(1, ...rows.map(r => Math.abs(r.amount)));
  return <Card className="bi-panel" title={title}>{rows.length ? rows.map((row, i) => <div className="bi-breakdown-row" key={`${row.label}-${i}`}><div><span>{label(row.label)}</span><b>{money(row.amount)}</b></div><div className="bi-track"><i className={['blue', 'green', 'violet', 'amber'][i % 4]} style={{ width: `${Math.abs(row.amount) / max * 100}%` }} /></div></div>) : <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có dữ liệu trong kỳ" />}</Card>;
}
