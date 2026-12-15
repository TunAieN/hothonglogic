import { useCallback, useEffect, useRef, useState } from 'react';
import { Alert, Button, DatePicker, Empty, Input, Modal, Select, Skeleton, Steps, Table, Tag, Tooltip, message } from 'antd';
import type { ColumnsType } from 'antd/es/table';
import { BankOutlined, CheckCircleOutlined, ClockCircleOutlined, CloseCircleOutlined, EyeOutlined, InfoCircleOutlined, QuestionCircleOutlined, ReloadOutlined, ThunderboltOutlined, WalletOutlined } from '@ant-design/icons';
import dayjs from 'dayjs';
import type { Dayjs } from 'dayjs';
import dateLocale from 'antd/es/date-picker/locale/vi_VN';
import { EventDrawer } from './EventDrawer';
import { fetchSepayEvents, fetchLookupSepayEvent, retrySepayEvent } from './api';
import type { SepayEvent, SepaySummary } from './api';
import { canRetry, date, dateBoundary, money, reason, statuses, today, types } from './presentation';
import './sepay-reconciliation.css';

const process = [
  { title: 'Khách chuyển khoản', content: 'Thanh toán phiếu hoặc nạp ví theo yêu cầu.', icon: <BankOutlined /> },
  { title: 'SePay gửi thông báo', content: 'Hệ thống tiếp nhận thông tin chuyển khoản.', icon: <ThunderboltOutlined /> },
  { title: 'Hệ thống xác minh', content: 'Đối chiếu tài khoản, số tiền và mã tham chiếu.', icon: <ReloadOutlined /> },
  { title: 'Ghi nhận kết quả', content: 'Xử lý hợp lệ hoặc chuyển sang cần kiểm tra.', icon: <CheckCircleOutlined /> },
];
function errorText(error: unknown) {
  const response = (error as { response?: { errors?: { message: string }[] } })?.response;
  return response?.errors?.map(item => item.message).join('; ') || (error instanceof Error ? error.message : 'Không thể kết nối dữ liệu SePay.');
}
export const SepayReconciliationPage = () => {
  const eventId = useRef(new URLSearchParams(window.location.search).get('event') || '').current;

  const reference = useRef(new URLSearchParams(window.location.search).get('reference') || '').current;
  const [range, setRange] = useState<[Dayjs, Dayjs] | null>(() => reference ? null : [dayjs(today()), dayjs(today())]);
  const [filter, setFilter] = useState<Record<string, string>>(() => ({ reference, date_from: reference ? '' : dateBoundary(today()), date_to: reference ? '' : dateBoundary(today(), true) }));
  const [search, setSearch] = useState(reference);
  const [rows, setRows] = useState<SepayEvent[]>([]);
  const [summary, setSummary] = useState<SepaySummary | null>(null);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [selected, setSelected] = useState<SepayEvent | null>(null);
  const [guide, setGuide] = useState(false);
  const [retrying, setRetrying] = useState<string | null>(null);
  const [modal, modalContext] = Modal.useModal();
  const [toast, toastContext] = message.useMessage();
  const request = useRef(0);
  const load = useCallback(async () => {
    const sequence = ++request.current;
    setLoading(true); setError('');
    try {
      const result = await fetchSepayEvents(filter, page);
      if (sequence !== request.current) return;
      setRows(result.data); setTotal(result.paginatorInfo.total); setSummary(result.summary);
      setSelected(old => old ? result.data.find(row => row.id === old.id) || (old.id === eventId ? old : null) : null);
    } catch (failure) {
      if (sequence !== request.current) return;
      setRows([]); setSummary(null); setTotal(0); setError(errorText(failure));
    } finally { if (sequence === request.current) setLoading(false); }
  }, [filter, page, eventId]);
  useEffect(() => {
    if (!/^\d+$/.test(eventId)) return;
    let active = true;
    void fetchLookupSepayEvent(eventId).then(event => { if (active) { setSelected(event); if (!event) setError('Không tìm thấy giao dịch được liên kết.'); } }).catch(() => { if (active) setError('Chưa thể mở giao dịch được liên kết. Vui lòng thử tải lại trang.'); });
    return () => { active = false; };
  }, [eventId]);
  const invalidateReads = useCallback(() => { ++request.current; }, []);
  useEffect(() => { void load(); return invalidateReads; }, [load, invalidateReads]);
  const updateFilter = (values: Record<string, string>) => { setPage(1); setSelected(null); setFilter(old => ({ ...old, ...values })); };
  const retry = (event: SepayEvent) => {
    if (!canRetry(event) || retrying) return;
    modal.confirm({ title: 'Thử xử lý lại giao dịch?', content: 'Thao tác chỉ chạy lại quá trình xử lý thông báo SePay. Hệ thống vẫn kiểm tra số tiền, tài khoản và yêu cầu thanh toán; không bỏ qua bước đối soát.', okText: 'Thử xử lý lại', cancelText: 'Hủy',
      onOk: async () => {
        setRetrying(event.id);
        try {
          const result = await retrySepayEvent(event.id);
          setSelected(result);
          const detail = reason(result.reconciliation_reason || result.last_error_code);
          if (result.status === 'processed') toast.success('Hệ thống đã xử lý giao dịch.');
          else if (result.status === 'retryable_failed') toast.error(detail || result.last_error_message || 'Giao dịch vẫn gặp lỗi kỹ thuật.');
          else toast.warning(`${statuses[result.status]?.label || result.status}${detail ? `: ${detail}` : ''}`);
          await load();
        } catch (failure) { toast.error(errorText(failure)); await load(); }
        finally { setRetrying(null); }
      },
    });
  };
  const columns: ColumnsType<SepayEvent> = [
    { title: 'Thời gian tiếp nhận', key: 'created_at', width: 172, sorter: true, sortOrder: filter.sort_by === 'created_at' ? filter.sort_direction === 'asc' ? 'ascend' : 'descend' : !filter.sort_by ? 'descend' : null, render: (_, row) => date(row.created_at) },
    { title: 'Số tiền', key: 'amount_vnd', align: 'right', width: 140, sorter: true, sortOrder: filter.sort_by === 'amount_vnd' ? filter.sort_direction === 'asc' ? 'ascend' : 'descend' : null, render: (_, row) => <strong className="sepay-money">{money(row.amount_vnd)}</strong> },
    { title: 'Loại giao dịch', width: 160, render: (_, row) => <Tag color={row.context.transaction_type === 'wallet_topup' ? 'purple' : 'blue'} icon={row.context.transaction_type === 'wallet_topup' ? <WalletOutlined /> : <BankOutlined />}>{types[row.context.transaction_type] || types.unknown}</Tag> },
    { title: 'Nội dung / Mã tham chiếu', width: 230, render: (_, row) => <div className="sepay-reference"><strong>{row.context.voucher_code || row.reference || 'Chưa có tham chiếu'}</strong><span>{row.context.voucher_code ? row.reference || types[row.context.transaction_type] : types[row.context.transaction_type]}</span></div> },
    { title: 'Khách hàng', width: 160, render: (_, row) => row.context.customer_name || <span className="sepay-muted">Chưa xác định</span> },
    { title: 'Trạng thái', width: 155, render: (_, row) => <Tag color={statuses[row.status]?.color}>{statuses[row.status]?.label || row.status}</Tag> },
    { title: 'Thao tác', width: 100, fixed: 'right', render: (_, row) => <Button size="small" icon={<EyeOutlined />} onClick={event => { event.stopPropagation(); setSelected(row); }}>Chi tiết</Button> },
  ];
  const cards = [
    { title: 'Tổng giao dịch', value: summary ? money(summary.total_amount) : '—', subtitle: `${summary?.total_count ?? 0} giao dịch được tiếp nhận`, icon: <WalletOutlined />, tone: 'blue', tip: 'Toàn bộ sự kiện thuộc bộ lọc, mỗi sự kiện một lần. Chỉ cộng số tiền lớn hơn 0. Đây không phải doanh thu.' },
    { title: 'Đã xử lý', value: summary ? money(summary.processed_amount) : '—', subtitle: `${summary?.processed_count ?? 0} giao dịch`, icon: <CheckCircleOutlined />, tone: 'green', tip: 'Sự kiện đã xử lý thành công. Có thể bao gồm tiền cọc, nạp ví và thanh toán phiếu.' },
    { title: 'Cần kiểm tra', value: `${summary?.review_count ?? 0} giao dịch`, subtitle: `${summary?.received_count ?? 0} đã tiếp nhận · ${summary?.processing_count ?? 0} đang xử lý`, icon: <ClockCircleOutlined />, tone: 'amber', tip: 'Chỉ đếm sự kiện cần đối soát. Sự kiện đã tiếp nhận và đang xử lý được hiển thị riêng bên dưới.' },
    { title: 'Lỗi xử lý', value: `${summary?.failed_count ?? 0} giao dịch`, subtitle: `${summary?.failed_count ?? 0} lỗi có thể thử lại`, icon: <CloseCircleOutlined />, tone: 'red', tip: `Lỗi kỹ thuật có thể thử xử lý lại khi có quyền. Tổng ${summary?.retryable_count ?? 0} sự kiện đủ trạng thái thử lại, gồm lỗi và đã tiếp nhận. Backend kiểm tra lại tại thời điểm thực hiện.` },
  ];
  return <main className="sepay-page">
    {modalContext}{toastContext}
    <header className="sepay-heading"><div className="sepay-title"><div className="sepay-logo"><ThunderboltOutlined /></div><div><h1>Đối soát SePay</h1><p>Theo dõi và kiểm tra các giao dịch chuyển khoản ngân hàng được hệ thống tiếp nhận qua SePay.</p></div></div><div className="sepay-actions"><Button icon={<QuestionCircleOutlined />} onClick={() => setGuide(true)}>Hướng dẫn</Button><Button type="primary" icon={<ReloadOutlined />} loading={loading} onClick={() => void load()}>Làm mới</Button></div></header>
    {error && <Alert type="error" showIcon title="Không thể tải dữ liệu SePay" description={error} action={<Button onClick={() => void load()}>Tải lại</Button>} />}
    <section className="sepay-kpis" aria-label="Chỉ số giao dịch">{cards.map(card => <article key={card.title} className={`sepay-kpi sepay-${card.tone}`}><div className="sepay-kpi-icon">{card.icon}</div><div><div className="sepay-kpi-label">{card.title} <Tooltip title={card.tip}><InfoCircleOutlined tabIndex={0} /></Tooltip></div>{loading ? <Skeleton active paragraph={false} title={{ width: 140 }} /> : <><strong>{summary ? card.value : '—'}</strong><p>{summary ? card.subtitle : 'Chưa có dữ liệu'}</p></>}</div></article>)}</section>
    <section className="sepay-filter" aria-label="Bộ lọc giao dịch">
      <DatePicker.RangePicker locale={dateLocale} placeholder={["Từ ngày", "Đến ngày"]} value={range} format="DD/MM/YYYY" presets={[{ label: 'Hôm nay', value: [dayjs(today()), dayjs(today())] }, { label: '7 ngày gần đây', value: [dayjs(today()).subtract(6, 'day'), dayjs(today())] }]} onChange={values => { const next = values?.[0] && values[1] ? [values[0], values[1]] as [Dayjs, Dayjs] : null; setRange(next); updateFilter({ date_from: next ? dateBoundary(next[0].format('YYYY-MM-DD')) : '', date_to: next ? dateBoundary(next[1].format('YYYY-MM-DD'), true) : '' }); }} />
      <Select aria-label="Loại giao dịch" value={filter.transaction_type || undefined} placeholder="Tất cả loại giao dịch" allowClear options={Object.entries(types).map(([value, label]) => ({ value, label }))} onChange={value => updateFilter({ transaction_type: value || '' })} />
      <Select aria-label="Trạng thái xử lý" value={filter.status || undefined} placeholder="Tất cả trạng thái" allowClear options={Object.entries(statuses).map(([value, item]) => ({ value, label: item.label }))} onChange={value => updateFilter({ status: value || '' })} />
      <Input.Search aria-label="Tìm giao dịch" placeholder="Mã tham chiếu, phiếu, khách hàng…" value={search} allowClear onChange={event => { setSearch(event.target.value); if (!event.target.value) updateFilter({ reference: '' }); }} onSearch={value => updateFilter({ reference: value.trim() })} />
      <Button type="text" onClick={() => { setRange(null); setSearch(''); setPage(1); setSelected(null); setFilter({}); }}>Xóa bộ lọc</Button>
    </section>
    <div className="sepay-scope"><span><ClockCircleOutlined /> Mốc ngày: thời điểm hệ thống tiếp nhận · Giờ Việt Nam (UTC+7)</span><span>{range ? `${range[0].format('DD/MM/YYYY')} – ${range[1].format('DD/MM/YYYY')}` : 'Toàn bộ thời gian'}</span></div>
    <section className="sepay-table-card"><div className="sepay-table-heading"><h2>Danh sách giao dịch</h2><span>{total.toLocaleString('vi-VN')} giao dịch thuộc bộ lọc</span></div>
      <Table<SepayEvent> rowKey="id" loading={loading} columns={columns} dataSource={rows} scroll={{ x: 1120 }} locale={{ emptyText: <Empty description={error ? 'Chưa tải được dữ liệu. Vui lòng thử lại.' : 'Không có giao dịch phù hợp với bộ lọc.'} /> }}
        rowClassName={row => row.id === selected?.id ? 'sepay-selected' : ''} onRow={row => ({ onClick: () => setSelected(row), tabIndex: 0, onKeyDown: event => { if (event.key === 'Enter') setSelected(row); } })}
        pagination={{ current: page, pageSize: 20, total, showSizeChanger: false, showTotal: (count, limits) => `Hiển thị ${count ? limits[0] : 0}–${count ? limits[1] : 0} trên ${count} giao dịch` }}
        onChange={(pagination, _, sorter, extra) => { if (extra.action === 'paginate') { setSelected(null); setPage(pagination.current || 1); } else if (extra.action === 'sort' && !Array.isArray(sorter)) updateFilter({ sort_by: sorter.order ? String(sorter.columnKey) : 'created_at', sort_direction: sorter.order === 'ascend' ? 'asc' : 'desc' }); }} />
    </section>
    <Alert className="sepay-info" showIcon type="info" title="SePay tự động xử lý giao dịch hợp lệ. Các giao dịch sai thông tin hoặc cần đối soát sẽ được hiển thị để kiểm tra." />
    <section className="sepay-process"><h2><InfoCircleOutlined /> Quy trình đối soát SePay</h2><Steps responsive current={-1} items={process} /></section>
    <EventDrawer event={selected} close={() => setSelected(null)} retry={retry} retrying={retrying === selected?.id} />
    <Modal title="Hướng dẫn đối soát SePay" open={guide} onCancel={() => setGuide(false)} footer={<Button type="primary" onClick={() => setGuide(false)}>Đã hiểu</Button>} width={700}>
      <Steps orientation="vertical" current={-1} items={process} />
      <div className="sepay-guide"><p><b>Đã tiếp nhận:</b> Hệ thống đã lưu thông báo, chưa đồng nghĩa tiền đã được ghi nhận vào phiếu hoặc ví.</p><p><b>Đã xử lý:</b> Hệ thống hoàn tất xử lý thông báo hợp lệ.</p><p><b>Cần kiểm tra:</b> Mở chi tiết để đối chiếu số tiền, tài khoản và yêu cầu liên kết. Trạng thái này không được thử lại tự động.</p><p><b>Lỗi kỹ thuật:</b> Người có quyền xác nhận thanh toán có thể thử xử lý lại. Sự kiện đã tiếp nhận cũng có thể thử lại; mọi kiểm tra nghiệp vụ vẫn được áp dụng.</p><p>Bốn chỉ số sử dụng toàn bộ bộ lọc hiện tại. Tổng giá trị giao dịch SePay có thể gồm tiền cọc và nạp ví, không đại diện cho doanh thu.</p></div>
    </Modal>
  </main>;
};
