import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { ManagementFilterPanel } from "../../shared/components/ManagementFilterPanel";
import { countAppliedFilters } from "../../shared/components/filter-count";
import dayjs, { type Dayjs } from "dayjs";
import {
  Button,
  Card,
  Col,
  DatePicker,
  Dropdown,
  Input,
  Pagination,
  Row,
  Select,
  Skeleton,
  Space,
  Table,
  Tag,
  Typography,
  message,
} from "antd";
import type { TableColumnsType } from "antd";
import {
  AppstoreAddOutlined,
  EyeOutlined,
  FilterOutlined,
  InboxOutlined,
  MoreOutlined,
  PlusOutlined,
  ReloadOutlined,
  SearchOutlined,
  ShoppingOutlined,
  WalletOutlined,
} from "@ant-design/icons";
import { Link, useNavigate, useSearchParams } from "react-router";
import { fetchShippingQueue, shippingErrorMessage } from "./api";
import { formatWeight } from "./helpers";
import type { ShippingQueueFilter, ShippingQueueOrder, ShippingQueuePage as ShippingQueuePageData } from "./types";
import { Can } from "../../shared/auth/Can";
import { ManageShippingTaskLabel, ShippingDispatchWizard } from "./CreateTaskPage";
import "./shipping.css";

const { RangePicker } = DatePicker;
const emptyPage: ShippingQueuePageData = {
  data: [],
  stats: { total_orders: 0, total_packages: 0, total_weight: 0, total_value: 0 },
  paginatorInfo: { currentPage: 1, lastPage: 1, perPage: 10, total: 0 },
};

type FilterDraft = {
  search: string;
  status?: string;
  carrier?: string;
  dispatchMethod?: string;
  dates: [Dayjs | null, Dayjs | null] | null;
};

const initialDraft: FilterDraft = { search: "", status: "pending", carrier: undefined, dates: null };
const formatSettledValue = (value?: number | null) => `${new Intl.NumberFormat("vi-VN", { maximumFractionDigits: 0 }).format(value ?? 0)} đ`;

export const ShippingDispatchRoute = () => {
  const navigate = useNavigate();
  const [params] = useSearchParams();
  const taskId = params.get("task");
  const orders = params.get("orders") ?? "";
  const requestedIds = useMemo(() => Array.from(new Set(orders.split(",").filter(Boolean))), [orders]);
  if (taskId) return <ManageShippingTaskLabel taskId={taskId} />;
  return <>
    <Can permission="shipping_queue.read"><ShippingQueuePage /></Can>
    <ShippingDispatchWizard key={orders} requestedIds={requestedIds} onClose={() => navigate("/shipping/queue", { replace: true })} />
  </>;
};

export const ShippingQueuePage = () => {
  const navigate = useNavigate();
  const [pageData, setPageData] = useState<ShippingQueuePageData>(emptyPage);
  const [loading, setLoading] = useState(true);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);
  const [draft, setDraft] = useState<FilterDraft>(initialDraft);
  const [filter, setFilter] = useState<ShippingQueueFilter>({ status: "pending" });
  const [selectedKeys, setSelectedKeys] = useState<React.Key[]>([]);
  const [selectedRows, setSelectedRows] = useState<Record<string, ShippingQueueOrder>>({});
  const [dispatchOrderIds, setDispatchOrderIds] = useState<string[] | null>(null);
  const reviewOnly = ["cod_pending", "cod_review", "cod_blocked"].includes(filter.dispatch_method ?? "");
  const loadVersion = useRef(0);

  const load = useCallback(async () => {
    const version = ++loadVersion.current;
    setLoading(true);
    try {
      const result = await fetchShippingQueue(page, pageSize, filter);
      if (version === loadVersion.current) setPageData(result);
    } catch (error) {
      if (version === loadVersion.current) {
        setPageData(emptyPage);
        message.error(shippingErrorMessage(error));
      }
    } finally {
      if (version === loadVersion.current) setLoading(false);
    }
  }, [filter, page, pageSize]);

  useEffect(() => { void load(); }, [load]);

  const applyFilters = () => {
    setPage(1);
    setSelectedKeys([]);
    setFilter({
      ...(draft.search.trim() ? { search: draft.search.trim() } : {}),
      ...(draft.status ? { status: draft.status } : {}),
      ...(draft.carrier ? { carrier: draft.carrier } : {}),
      ...(reviewOnly ? { dispatch_method: "cod_pending" } : draft.dispatchMethod ? { dispatch_method: draft.dispatchMethod } : {}),
      ...(draft.dates?.[0] ? { date_from: draft.dates[0].format("YYYY-MM-DD") } : {}),
      ...(draft.dates?.[1] ? { date_to: draft.dates[1].format("YYYY-MM-DD") } : {}),
    });
  };

  const resetFilters = () => {
    setDraft(initialDraft);
    setFilter({ status: "pending", ...(reviewOnly ? { dispatch_method: "cod_pending" } : {}) });
    setPage(1);
    setSelectedKeys([]);
  };

  const selected = useMemo(() => selectedKeys.map((key) => selectedRows[String(key)]).filter(Boolean), [selectedKeys, selectedRows]);
  const openSection = (review: boolean) => {
    if (review === reviewOnly) return;
    ++loadVersion.current;
    setLoading(true);
    setPageData(emptyPage);
    setPage(1);
    setSelectedKeys([]);
    setSelectedRows({});
    setFilter((current) => ({
      ...current, search: draft.search.trim() || undefined,
      dispatch_method: review ? "cod_pending" : draft.dispatchMethod,
    }));
  };
  const selectedSummary = useMemo(() => ({
    packages: selected.reduce((sum, row) => sum + row.package_count, 0),
    weight: selected.reduce((sum, row) => sum + row.total_weight, 0),
    value: selected.reduce((sum, row) => sum + row.settled_value, 0),
  }), [selected]);

  const createTask = () => {
    if (reviewOnly || !selectedKeys.length) return;
    setDispatchOrderIds(selectedKeys.map(String));
  };

  const columns: TableColumnsType<ShippingQueueOrder> = [
    {
      title: "Mã đơn hàng",
      dataIndex: "order_code",
      width: 170,
      render: (value: string, row) => <Link className="shipping-table__order-link" to={`/orders/show/${row.id}`}>{value}</Link>,
    },
    {
      title: "Mã vận đơn",
      dataIndex: "tracking_numbers",
      width: 190,
      render: (values: string[], row) => values.length ? <Space orientation="vertical" size={1}>{values.map((value) => {
        const pkg = row.packages.find((item) => item.tracking_number === value);
        const isCod = ["cod", "deposit_cod"].includes(pkg?.dispatch_method ?? "");
        return <div key={value}>{value} {pkg?.dispatch_method === "postpaid" && <Tag color="blue">Trả sau đã duyệt</Tag>}
          {isCod && <Tag color={pkg?.dispatch_reason || row.status === "cod_blocked" ? "red" : "purple"}>{pkg?.dispatch_reason || row.status === "cod_blocked"
            ? "COD chưa đủ điều kiện" : row.status === "cod_review" ? "COD chờ kiểm tra" : "COD đủ điều kiện chờ xuất"}</Tag>}
          {pkg?.dispatch_warehouse && <small className="shipping-table__secondary">{pkg.dispatch_warehouse}</small>}
          {!!pkg?.remaining_vnd && <small className="shipping-table__secondary">{isCod ? "Giao tận nơi · GHN · Còn phải thu" : "Còn phải thu"} · {formatSettledValue(pkg.remaining_vnd)}</small>}
          {pkg?.cod_held_vnd != null && <small className="shipping-table__secondary">COD đã duyệt và giữ · {formatSettledValue(pkg.cod_held_vnd)}</small>}
          {pkg?.dispatch_reason && <small className="shipping-table__secondary">{pkg.dispatch_reason}</small>}
          {reviewOnly && pkg?.payment_voucher_id && <Link to={`/payment-vouchers/${pkg.payment_voucher_id}`}>Xem phiếu và kiểm tra lại</Link>}</div>;
      })}</Space> : "-",
    },
    {
      title: "Khách hàng",
      width: 190,
      render: (_, row) => <><strong>{row.customer_name}</strong><span className="shipping-table__secondary">{row.customer_phone || "-"}</span></>,
    },
    { title: "Đơn vị vận chuyển", dataIndex: "carrier", width: 170, render: (value) => value || "Chưa chỉ định" },
    {
      title: "Ngày thanh toán",
      dataIndex: "payment_date",
      width: 160,
      sorter: (a, b) => dayjs(a.payment_date).valueOf() - dayjs(b.payment_date).valueOf(),
      render: (value) => value ? <>{dayjs(value).format("DD/MM/YYYY")}<span className="shipping-table__secondary">{dayjs(value).format("HH:mm")}</span></> : "-",
    },
    { title: "Tổng kiện", dataIndex: "package_count", align: "center", width: 100, render: (value) => `${value} kiện` },
    { title: "Tổng khối lượng", dataIndex: "total_weight", align: "right", width: 140, render: formatWeight },
    { title: "Giá trị đã tất toán", dataIndex: "settled_value", align: "right", width: 165, render: formatSettledValue },
    { title: "Trạng thái", dataIndex: "status", width: 160, render: (status) => <Tag color="gold">{status === "cod_review" ? "Chưa vào hàng đợi" : status === "cod_blocked" ? "Không thể xuất" : "Chưa tạo nhiệm vụ"}</Tag> },
    {
      title: "Thao tác",
      fixed: "right",
      width: 105,
      render: (_, row) => <Space>
        <Button aria-label="Xem chi tiết" icon={<EyeOutlined />} onClick={() => navigate(`/orders/show/${row.id}`)} />
        <Dropdown trigger={["click"]} menu={{ items: [
          { key: "order", label: <Link to={`/orders/show/${row.id}`}>Xem đơn hàng</Link> },
          { key: "tracking", label: "Xem vận đơn", disabled: !row.tracking_numbers.length },
          { key: "note", label: "Ghi chú", disabled: true },
        ] }}><Button aria-label="Thêm thao tác" icon={<MoreOutlined />} /></Dropdown>
      </Space>,
    },
  ];

  const stats = [
    { label: "Tổng đơn chờ xuất", value: `${pageData.stats.total_orders} đơn hàng`, icon: <AppstoreAddOutlined />, color: "#2563eb", bg: "#eff6ff" },
    { label: "Tổng kiện", value: `${pageData.stats.total_packages} kiện`, icon: <InboxOutlined />, color: "#16a34a", bg: "#ecfdf5" },
    { label: "Tổng khối lượng", value: formatWeight(pageData.stats.total_weight), icon: <ShoppingOutlined />, color: "#7c3aed", bg: "#f5f3ff" },
    { label: "Tổng giá trị", value: formatSettledValue(pageData.stats.total_value), icon: <WalletOutlined />, color: "#ea580c", bg: "#fff7ed" },
  ];

  return <div className="shipping-page">
    <div className="shipping-page__header">
      <div><Typography.Title level={2} className="shipping-page__title">Danh sách xuất hàng (chờ xuất)</Typography.Title><span className="shipping-page__subtitle">Theo dõi đơn sẵn sàng xuất và hồ sơ COD chờ xử lý</span></div>
      <div className="shipping-page__actions">
        <Can permission="shipping_tasks.create"><Button type="primary" icon={<PlusOutlined />} disabled={reviewOnly || loading || !selectedKeys.length} onClick={createTask}>Tạo nhiệm vụ xuất hàng</Button></Can>
      </div>
    </div>

    <Space wrap aria-label="Khu vực quản lý xuất kho">
      <Button type={!reviewOnly ? "primary" : "default"} aria-pressed={!reviewOnly} onClick={() => openSection(false)}>Sẵn sàng xuất</Button>
      <Button type={reviewOnly ? "primary" : "default"} aria-pressed={reviewOnly} onClick={() => openSection(true)}>COD chờ xử lý</Button>
      <Can permission="shipping_tasks.read"><Link to="/shipping/tasks">Đã tạo nhiệm vụ</Link></Can>
      <Can permission="export_slips.read"><Link to="/shipping/slips">Phiếu xuất hàng</Link></Can>
    </Space>
    <Row gutter={[14, 14]} className="shipping-stats">
      {stats.map((stat) => <Col xs={24} sm={12} xl={6} key={stat.label}><Card loading={loading}><div className="shipping-stat"><span className="shipping-stat__icon" style={{ "--shipping-stat-color": stat.color, "--shipping-stat-bg": stat.bg } as React.CSSProperties}>{stat.icon}</span><div><div className="shipping-stat__label">{stat.label}</div><div className="shipping-stat__value">{stat.value}</div></div></div></Card></Col>)}
    </Row>

    <ManagementFilterPanel cardProps={{ styles: { body: { padding: 16 } } }}
      activeFilterCount={countAppliedFilters(filter.search, filter.carrier, reviewOnly ? undefined : filter.dispatch_method, filter.date_from || filter.date_to, filter.status === "pending" ? undefined : filter.status)}>
      <Space wrap style={{ marginBottom: 12 }}>
        <Input className="shipping-page__search" prefix={<SearchOutlined />} value={draft.search} placeholder="Tìm mã đơn, vận đơn, khách hàng..." onChange={(event) => setDraft((current) => ({ ...current, search: event.target.value }))} onPressEnter={applyFilters} allowClear />
        <Button icon={<FilterOutlined />} onClick={applyFilters}>Bộ lọc</Button>
      </Space>
      <div className="shipping-filter-grid">
        <RangePicker value={draft.dates} format="DD/MM/YYYY" placeholder={["Từ ngày thanh toán", "Đến ngày"]} onChange={(dates) => setDraft((current) => ({ ...current, dates: dates as FilterDraft["dates"] }))} />
        <Select value={draft.status} options={[{ value: "pending", label: "Chưa tạo nhiệm vụ" }]} onChange={(status) => setDraft((current) => ({ ...current, status }))} />
        {!reviewOnly && <Select aria-label="Phương án thu tiền" allowClear value={draft.dispatchMethod} placeholder="Tất cả phương án" options={[
          { value: "prepaid", label: "Đã thanh toán" }, { value: "cod", label: "COD đủ điều kiện xuất" },
          { value: "postpaid", label: "Trả sau đã duyệt" },
        ]} onChange={(dispatchMethod) => setDraft((current) => ({ ...current, dispatchMethod }))} />}
        <Select allowClear value={draft.carrier} placeholder="Tất cả đơn vị vận chuyển" options={["Giao hàng nhanh", "Viettel Post", "GHTK", "VNPost", "Khác"].map((value) => ({ value, label: value }))} onChange={(carrier) => setDraft((current) => ({ ...current, carrier }))} />
        <Input value={draft.search} prefix={<SearchOutlined />} placeholder="Mã đơn, vận đơn, tên hoặc SĐT" onChange={(event) => setDraft((current) => ({ ...current, search: event.target.value }))} onPressEnter={applyFilters} allowClear />
        <Space><Button type="primary" icon={<FilterOutlined />} onClick={applyFilters}>Áp dụng</Button><Button icon={<ReloadOutlined />} onClick={resetFilters}>Làm mới</Button></Space>
      </div>
    </ManagementFilterPanel>

    <Card className="shipping-panel" styles={{ body: { padding: 16 } }}>
      {selectedKeys.length > 0 && <div className="shipping-selection-bar"><div><strong>Đã chọn {selectedKeys.length} đơn hàng</strong><div className="shipping-selection-bar__meta">{selectedSummary.packages} kiện • {formatWeight(selectedSummary.weight)} • {formatSettledValue(selectedSummary.value)}</div></div><Can permission="shipping_tasks.create"><Button type="primary" icon={<PlusOutlined />} onClick={createTask}>Tạo nhiệm vụ xuất hàng</Button></Can></div>}
      {loading && !pageData.data.length ? <><Skeleton active paragraph={{ rows: 2 }} /><Skeleton active paragraph={{ rows: 7 }} /></> : <Table<ShippingQueueOrder>
        className="shipping-table"
        rowKey="id"
        columns={columns}
        dataSource={pageData.data}
        loading={loading}
        pagination={false}
        scroll={{ x: 1450 }}
        rowSelection={reviewOnly ? undefined : {
          selectedRowKeys: selectedKeys,
          preserveSelectedRowKeys: true,
          onChange: (keys, rows) => {
            setSelectedKeys(keys);
            setSelectedRows((current) => ({ ...current, ...Object.fromEntries(rows.map((row) => [row.id, row])) }));
          },
        }}
        locale={{ emptyText: <div className="shipping-empty"><span className="shipping-empty__icon"><InboxOutlined /></span><div className="shipping-empty__title">Không có đơn hàng chờ xuất</div><div className="shipping-empty__subtitle">Các đơn hàng đã thanh toán sẽ tự động xuất hiện tại đây.</div></div> }}
      />}
      <div className="shipping-paginator"><span>Hiển thị {pageData.paginatorInfo.firstItem ?? 0} đến {pageData.paginatorInfo.lastItem ?? 0} của {pageData.paginatorInfo.total} kết quả</span><Pagination current={page} pageSize={pageSize} total={pageData.paginatorInfo.total} showSizeChanger pageSizeOptions={[10, 20, 50, 100]} showTotal={(_, range) => `${range[0]}-${range[1]}`} onChange={(nextPage, nextSize) => { setPage(nextPage); if (nextSize !== pageSize) { setPageSize(nextSize); setPage(1); } }} /></div>
    </Card>
    {dispatchOrderIds && <ShippingDispatchWizard requestedIds={dispatchOrderIds} onClose={(created) => {
      setDispatchOrderIds(null);
      if (created) {
        setSelectedKeys([]);
        setSelectedRows({});
        void load();
      }
    }} />}
  </div>;
};
