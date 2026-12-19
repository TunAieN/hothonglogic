import { useEffect, useMemo, useState } from 'react';
import { EyeOutlined, FileTextOutlined, InboxOutlined } from '@ant-design/icons';
import { Button, Empty, Input, Space, Table, Tag, Tooltip } from 'antd';
import type { ColumnsType } from 'antd/es/table';
import { fetchFinancialSection, type FinancialPage, type FinancialRow, type ReportSection, type RevenueReportInput } from './api';
import { businessDate, label, methodLabel, money, number, serviceLabel, serviceReason, statusTone, voucherType } from './presentation';

export type ReportTableProps = {
  section: ReportSection; initial: FinancialPage; input: RevenueReportInput; onOpen: (id: string) => void;
  searchable?: boolean; missingOnly?: boolean; selected?: string;
};
export const StatusTag = ({ value }: { value?: string | null }) => <Tag color={statusTone(value)} className="bi-status-tag">{label(value)}</Tag>;
export function ServiceName({ value }: { value?: string | null }) {
  const unknown = !value || value === 'Chưa phân loại';
  return <Tooltip title={unknown ? serviceReason : undefined}><span className={unknown ? 'bi-unknown' : 'bi-service-tag'}>{serviceLabel(value)}</span></Tooltip>;
}

export function ReportTable({ section, initial, input, onOpen, searchable = false, missingOnly = false, selected }: ReportTableProps) {
  const [query, setQuery] = useState({ page: 1, size: 10, search: '', sort: 'date', direction: 'desc' as 'asc' | 'desc' });
  const [search, setSearch] = useState('');
  const initialView = query.page === 1 && query.size === 10 && !query.search && query.sort === 'date' && query.direction === 'desc' && !missingOnly;
  const request = useMemo(() => ({ input, initial, missingOnly, query, section }), [input, initial, missingOnly, query, section]);
  const [response, setResponse] = useState<{ request: typeof request; data?: FinancialPage; error?: string }>();
  const data = initialView ? initial : response?.data ?? initial;
  const loading = !initialView && response?.request !== request;
  const error = !initialView && response?.request === request ? response.error : undefined;
  useEffect(() => {
    if (initialView) return;
    const { input, query, missingOnly, section } = request;
    const controller = new AbortController();
    fetchFinancialSection({ ...input, detailPage: query.page, detailPageSize: query.size, detailSearch: query.search || undefined, detailSortField: query.sort, detailSortDirection: query.direction, freightMissingOnly: missingOnly || undefined }, section, controller.signal)
      .then(data => { if (!controller.signal.aborted) setResponse({ request, data }); })
      .catch(e => { if (!controller.signal.aborted) setResponse(old => ({ request, data: old?.data, error: e.message })); });
    return () => controller.abort();
  }, [initialView, request]);
  const voucherId = (r: FinancialRow) => r.voucherId ?? (section === 'sales' || section === 'receivables' ? r.id : null);
  const open = (r: FinancialRow) => { const id = voucherId(r); if (id) onOpen(id); };
  const code: ColumnsType<FinancialRow>[number] = { title: 'Mã phiếu', dataIndex: section === 'cash' ? 'voucherCode' : 'code', width: 130, sorter: section === 'sales',
    render: (value, row) => voucherId(row) ? <Button type="link" className="bi-code-button" onClick={e => { e.stopPropagation(); open(row); }}>{value ?? row.voucherCode ?? row.code}</Button> : <span>{value ?? 'Không gắn phiếu'}</span> };
  const date: ColumnsType<FinancialRow>[number] = { title: 'Ngày tạo', dataIndex: 'date', width: 115, sorter: true, render: v => businessDate(v) };
  const customer: ColumnsType<FinancialRow>[number] = { title: 'Khách hàng', dataIndex: 'customer', width: 165, ellipsis: true, sorter: section === 'sales' };
  const status: ColumnsType<FinancialRow>[number] = { title: 'Trạng thái', dataIndex: 'status', width: 150, render: v => <StatusTag value={v} />, sorter: section === 'sales' };
  const value = (key: keyof FinancialRow, title: string, sortable = false): ColumnsType<FinancialRow>[number] => ({ title, dataIndex: key, align: 'right', width: 145, sorter: sortable, render: (v: number | null) => <span className={key === 'remaining' && v ? 'bi-unpaid-amount' : 'bi-table-money'}>{v == null ? <Tooltip title="Chứng từ chưa có đủ dữ liệu để xác định số tiền">—</Tooltip> : money(v)}</span> });
  const action: ColumnsType<FinancialRow>[number] = { title: '', key: 'action', fixed: 'right', width: 54, align: 'center', render: (_, r) => <Tooltip title={voucherId(r) ? 'Xem chi tiết phiếu' : 'Khoản nạp ví không gắn với phiếu'}><Button aria-label={`Xem phiếu ${r.code}`} size="small" icon={<EyeOutlined />} disabled={!voucherId(r)} onClick={e => { e.stopPropagation(); open(r); }} /></Tooltip> };
  const allColumns: Record<ReportSection, ColumnsType<FinancialRow>> = {
    sales: [code, date, { title: 'Loại phiếu', width: 180, render: (_, r) => <Tag color={r.voucherType === 'deposit' ? 'blue' : r.status === 'partial_paid' ? 'gold' : 'cyan'} icon={r.voucherType === 'deposit' ? <FileTextOutlined /> : <InboxOutlined />}>{voucherType(r)}</Tag> }, customer, value('amount', 'Tổng tiền theo phiếu', true), value('paid', 'Đã thanh toán', true), value('remaining', 'Còn phải thu', true), status, action],
    receivables: [code, customer, { title: 'Khoản chờ thu', dataIndex: 'category', width: 210, render: label }, { title: 'Hạn thanh toán', dataIndex: 'dueAt', width: 160, render: v => v ? businessDate(v) : <span className="bi-unknown">Chưa xác định hạn</span> }, value('amount', 'Tổng theo phiếu'), value('paid', 'Đã thanh toán'), value('remaining', 'Còn phải thu', true), status, action],
    cash: [{ title: 'Giao dịch', dataIndex: 'code', width: 190 }, { ...date, title: 'Ngày nhận', width: 160, render: v => businessDate(v, true) }, { title: 'Khoản tiền / xác nhận', width: 290, render: (_, r) => methodLabel(r.method, r.provider, r.category) }, value('amount', 'Số tiền', true), code, action],
    freight: [{ title: 'Kiện', dataIndex: 'packageCode', width: 165, render: (v, r) => <span className="bi-tracking-code">{v ?? 'Chưa xác định'}{r.demo && <Tag color="gold">Demo</Tag>}</span> }, { title: 'Lô', dataIndex: 'batchCode', width: 155, render: v => v ?? 'Chưa xác định' }, { title: 'Dịch vụ', dataIndex: 'service', width: 175, render: v => <ServiceName value={v} /> }, value('amount', 'Cước khách', true), value('confirmedCost', 'Giá vốn xác nhận'), value('contribution', 'Chênh lệch cước', true), { title: 'Giá vốn', dataIndex: 'costStatus', width: 190, render: v => <Tag color={v === 'confirmed' ? 'green' : 'gold'}>{v === 'confirmed' ? 'Đã chốt giá vốn' : label(v)}</Tag> }, action],
    quality: [{ ...code, title: 'Chứng từ' }, { title: 'Phiếu liên quan', dataIndex: 'voucherCode', width: 140 }, customer, { title: 'Cần kiểm tra', dataIndex: 'category', width: 220, render: label }, value('expected', 'Theo chứng từ'), value('actual', 'Theo chi tiết'), value('difference', 'Chênh lệch'), action],
    components: [{ ...code, dataIndex: 'voucherCode' }, { title: 'Đơn liên quan', dataIndex: 'orderCode', width: 175, render: v => v ?? 'Xem trên phiếu' }, { title: 'Hóa đơn', dataIndex: 'invoiceCode', width: 140, render: v => v ?? 'Chưa có' }, { title: 'Khoản phải trả / cấn trừ', dataIndex: 'category', width: 230, render: label }, value('amount', 'Giá trị', true), action],
  };
  const columns = allColumns[section].map(c => c.sorter ? { ...c, sortOrder: 'dataIndex' in c && c.dataIndex === query.sort ? query.direction === 'asc' ? 'ascend' as const : 'descend' as const : null } : c);
  return <div className="bi-report-table">
    {searchable && <div className="bi-table-toolbar"><span>Tổng <b>{number(data.pagination.total)}</b> phiếu trong kỳ</span><Input.Search aria-label="Tìm phiếu hoặc khách hàng" placeholder="Tìm mã phiếu, khách hàng…" value={search} allowClear enterButton="Tìm kiếm" onChange={e => { setSearch(e.target.value); if (!e.target.value && query.search) setQuery(q => ({ ...q, search: '', page: 1 })); }} onSearch={text => setQuery(q => ({ ...q, search: text.trim(), page: 1 }))} /></div>}
    {error && <div role="alert" className="bi-table-error"><span>{error}</span><Button size="small" onClick={() => setQuery(q => ({ ...q }))}>Thử lại</Button></div>}
    <Table<FinancialRow> size="middle" rowKey="id" loading={loading} columns={columns} dataSource={error ? [] : data.rows} scroll={{ x: section === 'freight' ? 1250 : section === 'sales' ? 1180 : 1100 }}
      rowClassName={r => voucherId(r) && selected === voucherId(r) ? 'bi-row-selected' : ''}
      onRow={r => ({ onClick: () => open(r), style: { cursor: voucherId(r) ? 'pointer' : undefined } })}
      locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={query.search ? 'Không tìm thấy phiếu phù hợp. Hãy thử mã phiếu hoặc tên khách khác.' : missingOnly ? 'Không có kiện nào cần bổ sung giá vốn trong bộ lọc này.' : 'Chưa có dữ liệu phù hợp bộ lọc'} /> }}
      pagination={{ current: data.pagination.currentPage, pageSize: data.pagination.perPage, total: data.pagination.total, showSizeChanger: true, pageSizeOptions: [10, 20, 50, 100], showTotal: (total, range) => `Hiển thị ${range[0]}–${range[1]} trong ${number(total)} kết quả` }}
      onChange={(p, _, sorter, extra) => { const sort = Array.isArray(sorter) ? sorter[0] : sorter; setQuery(q => ({ ...q, page: p.current ?? 1, size: p.pageSize ?? 10, ...(extra.action === 'sort' ? { sort: sort.order ? String(sort.field) : 'date', direction: sort.order === 'ascend' ? 'asc' : 'desc', page: 1 } : {}) })); }} />
    {section === 'freight' && <div className="bi-table-note"><Space><span>— Chưa có chi phí xác nhận phù hợp</span><span>Chênh lệch cước chưa phải tiền lãi thực nhận</span></Space></div>}
  </div>;
}
