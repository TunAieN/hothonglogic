import { useEffect, useMemo, useState } from 'react';
import { CheckCircleFilled, ExportOutlined, FileTextOutlined, InfoCircleOutlined, LinkOutlined, SwapOutlined, WalletOutlined } from '@ant-design/icons';
import { Alert, Button, Collapse, Drawer, Empty, Pagination, Skeleton, Space, Table, Tabs, Tag } from 'antd';
import { fetchFinancialTrace, type FinancialReport, type FinancialRow, type FinancialTrace, type RevenueReportInput } from './api';
import { businessDate, helpSections, label, methodLabel, money, number, voucherType } from './presentation';
import { ServiceName, StatusTag } from './ReportTables';

export function CalculationDrawer({ open, onClose, report }: { open: boolean; onClose: () => void; report?: FinancialReport }) {
  const [section, setSection] = useState('overview');
  const current = helpSections.find(s => s.key === section)!;
  return <Drawer open={open} onClose={onClose} title={<Space><InfoCircleOutlined /> Cách tính các chỉ số</Space>} size={760} className="bi-help-drawer">
    <p className="bi-drawer-intro">Một chỉ số, một ý nghĩa rõ ràng. Các khoản thu, phải trả và giá vốn được theo dõi theo chứng từ riêng.</p>
    <div className="bi-help-layout"><nav aria-label="Nhóm chỉ số">{helpSections.map(item => <button type="button" key={item.key} onClick={() => setSection(item.key)} className={section === item.key ? 'active' : ''}>{item.title}</button>)}</nav>
      <div className="bi-help-entries"><h3>Ý nghĩa và cách tính</h3>{current.items.map(([title, description]) => <article key={title}><i><FileTextOutlined /></i><div><h4>{title}</h4><p>{description}</p></div></article>)}</div>
    </div>
    <div className="bi-help-convention"><b>Quy ước chung</b><p>Tiền tệ: VND (₫). Ngày báo cáo theo giờ Việt Nam / Bangkok (UTC+7). Dấu “—” nghĩa là chưa có đủ dữ liệu, không phải số tiền bằng 0.</p></div>
    <Collapse ghost items={[{ key: 'technical', label: 'Tài liệu dành cho quản trị viên hệ thống', children: <ul className="bi-technical-notes">{report?.notes.map(note => <li key={note}>{note}</li>)}</ul> }]} />
  </Drawer>;
}

const RelatedLink = ({ row }: { row: FinancialRow }) => {
  const prefix = row.category === 'invoice' ? '/invoices/' : row.category === 'order' ? '/orders/show/' : row.category === 'voucher' ? '/payment-vouchers/' : null;
  return <div className="bi-related-row"><FileTextOutlined /><span>{label(row.category)}: <b>{row.code}</b>{row.status === 'cancelled' && <Tag>Đã hủy</Tag>}</span>{prefix && <a href={`${prefix}${row.id.split(':')[1]}`} target="_blank" rel="noreferrer">Xem <ExportOutlined /></a>}</div>;
};

export function VoucherDrawer({ selected, input, onClose }: { selected?: string; input: RevenueReportInput; onClose: () => void }) {
  const [page, setPage] = useState(1);
  const [tab, setTab] = useState('overview');
  const [retry, setRetry] = useState(0);
  const [selection, setSelection] = useState(selected);
  if (selection !== selected) {
    setSelection(selected); setPage(1); setTab('overview');
  }
  const request = useMemo(() => ({ selected, input, page, retry }), [selected, input, page, retry]);
  const [response, setResponse] = useState<{ request: typeof request; trace?: FinancialTrace; error?: string }>();
  const trace = response?.request === request ? response.trace : undefined;
  const error = response?.request === request ? response.error : undefined;
  useEffect(() => {
    if (!request.selected) return;
    const controller = new AbortController();
    fetchFinancialTrace({ ...request.input, detailPage: request.page, detailPageSize: 10, detailSortField: 'date', detailSortDirection: 'desc' }, request.selected, controller.signal)
      .then(trace => { if (!controller.signal.aborted) setResponse({ request, trace }); })
      .catch(e => { if (!controller.signal.aborted) setResponse({ request, error: e.message }); });
    return () => controller.abort();
  }, [request]);
  const v = trace?.voucher;
  const positive = trace?.components.filter(r => r.amount != null && r.amount >= 0) ?? [];
  const deductions = trace?.components.filter(r => r.amount != null && r.amount < 0) ?? [];
  const related = trace?.related;
  const payments = trace?.payments;
  const delta = v?.actual != null && v.amount != null ? v.actual - v.amount : null;
  const receiptRows = (rows: FinancialRow[]) => rows.map(r => <div className="bi-payment-row" key={r.id}><i><WalletOutlined /></i><span><b>{methodLabel(r.method, r.provider)}</b><small>{businessDate(r.date, true)} · {r.code}</small></span><div><strong>{money(r.amount)}</strong><StatusTag value={r.status} /></div></div>);
  return <Drawer open={!!selected} onClose={onClose} size={610} className="bi-voucher-drawer" title={<div className="bi-voucher-drawer-title"><span>Chi tiết phiếu</span><strong>{v?.code ?? 'Đang tải…'}</strong></div>}
    footer={<div className="bi-drawer-footer"><Button onClick={onClose}>Đóng</Button><Button type="primary" href={`/payment-vouchers/${selected}`} target="_blank" icon={<ExportOutlined />}>Xem đầy đủ phiếu</Button></div>}>
    {error ? <Alert type="error" showIcon title="Không tải được chi tiết phiếu" description={error} action={<Button onClick={() => setRetry(n => n + 1)}>Thử lại</Button>} /> : !v || !trace ? <Skeleton active paragraph={{ rows: 12 }} /> : <>
      <div className="bi-voucher-meta"><Tag color="blue" icon={<FileTextOutlined />}>{voucherType(v)}</Tag><StatusTag value={v.status} /></div>
      <Tabs activeKey={tab} onChange={value => { setTab(value); setPage(1); }} items={[{ key: 'overview', label: 'Tổng quan' }, { key: 'payments', label: 'Lịch sử thu tiền' }, { key: 'related', label: 'Chứng từ liên quan' }]} />
      {tab === 'overview' && <div className="bi-voucher-sections">
        <section className="bi-drawer-card"><h3><InfoCircleOutlined /> Thông tin chung</h3><dl>
          <div><dt>Khách hàng</dt><dd>{v.customer ?? 'Chưa xác định'}</dd></div><div><dt>Ngày tạo</dt><dd>{businessDate(v.date, true)}</dd></div>
          <div><dt>Hạn thanh toán</dt><dd>{v.dueAt ? businessDate(v.dueAt, true) : 'Chưa xác định hạn'}</dd></div>
          <div><dt>Kho nhận hàng</dt><dd>{v.vnWarehouse ?? 'Chưa xác định kho'}</dd></div><div><dt>Dịch vụ vận chuyển</dt><dd><ServiceName value={v.service} /></dd></div>
        </dl></section>
        <section className="bi-drawer-card"><h3><FileTextOutlined /> Khoản phải trả theo phiếu</h3>
          {positive.length ? positive.map(r => <div className="bi-value-line" key={r.id}><span>{label(r.code)}</span><b>{money(r.amount)}</b></div>) : <p className="bi-footnote">Chưa có đủ chi tiết các khoản phải trả.</p>}
          <div className="bi-value-line bi-value-total"><span>Tổng các khoản phát sinh</span><b>{money(v.positiveAmount)}</b></div>
          {!!deductions.length && <div className="bi-deduction-block"><h4><SwapOutlined /> Các khoản đã khấu trừ hoặc cấn trừ</h4>{deductions.map(r => <div className="bi-value-line" key={r.id}><span>{label(r.code)}</span><b>{money(r.amount)}</b></div>)}</div>}
          <div className="bi-value-line bi-value-total"><span>Tổng tiền khách cần thanh toán theo phiếu</span><b>{money(v.amount)}</b></div>
          <div className="bi-value-line bi-value-paid"><span>Đã thanh toán</span><b>{money(v.paid)}</b></div><div className="bi-value-line bi-value-remaining"><span>Còn phải thu</span><b>{money(v.remaining)}</b></div>
          {delta != null && delta !== 0 && <Alert type="warning" showIcon title={`Chi tiết đang lệch ${money(delta)} so với tổng phiếu`} description="Cần đối chiếu chứng từ và khoản cấn trừ cũ. Báo cáo giữ nguyên số tiền trên phiếu." />}
        </section>
        <section className="bi-drawer-card"><h3><WalletOutlined /> Lịch sử thanh toán gần nhất</h3>{payments?.rows.length ? receiptRows(payments.rows.slice(0, 3)) : <p className="bi-footnote">Chưa có giao dịch thanh toán được ghi nhận.</p>}<Button type="link" size="small" onClick={() => setTab('payments')}>Xem toàn bộ lịch sử →</Button></section>
        <section className="bi-drawer-card"><h3><CheckCircleFilled /> Trạng thái phiếu</h3><div className="bi-voucher-state"><CheckCircleFilled /><span>Đã tạo phiếu <small>{businessDate(v.date, true)}</small></span><i /><StatusTag value={v.status} /></div></section>
        <section className="bi-drawer-card"><h3><LinkOutlined /> Chứng từ liên quan</h3>{related?.rows.length ? related.rows.slice(0, 4).map(r => <RelatedLink key={r.id} row={r} />) : <p className="bi-footnote">Chưa có chứng từ liên quan.</p>}<Button type="link" size="small" onClick={() => setTab('related')}>Xem các chứng từ và kiện hàng →</Button></section>
      </div>}
      {tab === 'payments' && <section className="bi-drawer-card"><h3><WalletOutlined /> Lịch sử thanh toán</h3><p className="bi-footnote">Giao dịch từ ví được ghi rõ là thanh toán nội bộ. Chỉ khoản đã xác nhận mới được tính là đã thanh toán.</p>{payments?.rows.length ? receiptRows(payments.rows) : <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có giao dịch" />}<Pagination size="small" current={page} pageSize={10} total={payments?.pagination.total ?? 0} onChange={setPage} /></section>}
      {tab === 'related' && <><section className="bi-drawer-card"><h3><LinkOutlined /> Chứng từ liên quan</h3>{related?.rows.length ? related.rows.map(r => <RelatedLink key={r.id} row={r} />) : <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có chứng từ" />}<Pagination size="small" current={page} pageSize={10} total={related?.pagination.total ?? 0} onChange={setPage} /></section>
        <section className="bi-drawer-card"><h3><FileTextOutlined /> Kiện và giá vốn liên quan</h3><Table<FinancialRow> size="small" rowKey="id" dataSource={trace.freight.rows} scroll={{ x: 650 }} columns={[{ title: 'Kiện / lô', render: (_, r) => <span>{r.packageCode ?? 'Chưa xác định'}<small className="bi-cell-sub">{r.batchCode}</small></span> }, { title: 'Dịch vụ', dataIndex: 'service', render: value => <ServiceName value={value} /> }, { title: 'Cước', dataIndex: 'amount', align: 'right', render: money }, { title: 'Giá vốn', dataIndex: 'confirmedCost', align: 'right', render: value => value == null ? 'Chưa chốt' : money(value) }]} pagination={{ current: page, pageSize: 10, total: trace.freight.pagination.total, onChange: setPage }} locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Phiếu này chưa có liên kết kiện" /> }} />
          <Collapse ghost items={[{ key: 'terms', label: 'Thông tin bảng cước đã áp dụng', children: trace.freight.rows.map(r => <div key={r.id} className="bi-rate-terms"><b>{r.packageCode}</b><span>Tuyến: {r.route ?? 'Chưa xác định'}</span><span>Đối tác: {r.partner ?? 'Chưa xác định'}</span><span>Khối lượng tính cước: {number(r.weight)} kg</span><span>Bảng cước khách: {r.customerRateId ?? 'Chưa có thông tin'}</span><span>Bảng giá vốn: {r.partnerRateId ?? 'Chưa có thông tin'}</span><span>Giá dự kiến toàn lô: {r.batchEstimated == null ? 'Chưa đủ dữ liệu' : `${number(r.batchEstimated)} ${r.currency ?? ''}`}</span><small>Giá dự kiến là của cả lô, không cộng lặp theo từng kiện.</small></div>) }]} />
        </section></>}
    </>}
  </Drawer>;
}
