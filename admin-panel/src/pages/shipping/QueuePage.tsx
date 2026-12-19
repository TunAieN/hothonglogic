import { formatVietnamDateTime, parseUtcInstant } from "../../../../config/vietnam-time.mjs";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { ManagementFilterPanel } from "../../shared/components/ManagementFilterPanel";
import { countAppliedFilters } from "../../shared/components/filter-count";
import type { Dayjs } from "dayjs";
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
  Tooltip,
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
import { plan, finance } from "./PickupWizard";
import "./shipping.css";

const { RangePicker } = DatePicker;
const emptyPage: ShippingQueuePageData = {
  data: [],
  stats: { total_orders: 0, total_packages: 0, dispatchable_packages: 0, total_weight: 0, total_value: 0 },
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
const canDispatch = (row: ShippingQueueOrder) => row.packages.some(pkg => pkg.can_dispatch === true);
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
  const [params] = useSearchParams();
  const initialSearch = params.get("search")?.trim() || "";
  const initialAttention = params.get("section") === "attention";
  const [pageData, setPageData] = useState<ShippingQueuePageData>(emptyPage);
  const [loading, setLoading] = useState(true);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);
  const [draft, setDraft] = useState<FilterDraft>(() => ({ ...initialDraft, search: initialSearch }));
  const [filter, setFilter] = useState<ShippingQueueFilter>(() => ({
    status: "pending", search: initialSearch || undefined, dispatch_method: initialAttention ? "attention" : undefined,
  }));
  const [selectedKeys, setSelectedKeys] = useState<React.Key[]>([]);
  const [selectedRows, setSelectedRows] = useState<Record<string, ShippingQueueOrder>>({});
  const [dispatchOrderIds, setDispatchOrderIds] = useState<string[] | null>(null);
  const [selection, setSelection] = useState<ShippingQueueOrder[]>();
  const reviewOnly = filter.dispatch_method === "attention";
  const loadVersion = useRef(0);

  const load = useCallback(async () => {
    const version = ++loadVersion.current;
    setLoading(true);
    try {
      const result = await fetchShippingQueue(page, pageSize, filter);
      if (version === loadVersion.current) {
        setPageData(result);
        const blocked = new Set(result.data.filter(row => !canDispatch(row)).map(row => row.id));
        setSelectedKeys(keys => keys.filter(key => !blocked.has(String(key))));
        setSelectedRows(rows => ({ ...rows, ...Object.fromEntries(result.data.map(row => [row.id, row])) }));
      }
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
  useEffect(() => {
    const refresh = () => { void load(); };
    window.addEventListener("shipping-queue-changed", refresh);
    window.addEventListener("focus", refresh);
    return () => {
      window.removeEventListener("shipping-queue-changed", refresh);
      window.removeEventListener("focus", refresh);
    };
  }, [load]);

  const applyFilters = () => {
    setPage(1);
    setSelectedKeys([]);
    setFilter({
      receive_method: filter.receive_method,
      ...(draft.search.trim() ? { search: draft.search.trim() } : {}),
      ...(draft.status ? { status: draft.status } : {}),
      ...(draft.carrier ? { carrier: draft.carrier } : {}),
      ...(reviewOnly ? { dispatch_method: "attention" } : draft.dispatchMethod ? { dispatch_method: draft.dispatchMethod } : {}),
      ...(draft.dates?.[0] ? { date_from: draft.dates[0].format("YYYY-MM-DD") } : {}),
      ...(draft.dates?.[1] ? { date_to: draft.dates[1].format("YYYY-MM-DD") } : {}),
    });
  };

  const resetFilters = () => {
    setDraft(initialDraft);
    setFilter({ status: "pending", ...(reviewOnly ? { dispatch_method: "attention" } : {}) });
    setPage(1);
    setSelectedKeys([]);
  };

  const selected = useMemo(() => selectedKeys.map((key) => selectedRows[String(key)]).filter(row => row && canDispatch(row)), [selectedKeys, selectedRows]);
  const openSection = (review: boolean) => {
    if (review === reviewOnly) return;
    ++loadVersion.current;
    setLoading(true);
    setPageData(emptyPage);
    setPage(1);
    setSelectedKeys([]);
    setSelectedRows({});
    setFilter((current) => ({
      ...current, receive_method: review ? undefined : current.receive_method, search: draft.search.trim() || undefined,
      dispatch_method: review ? "attention" : draft.dispatchMethod,
    }));
  };
  const selectedSummary = useMemo(() => ({
    packages: selected.reduce((sum, row) => sum + row.packages.filter(pkg => pkg.can_dispatch).length, 0),
    weight: selected.flatMap(row => row.packages).reduce((sum, p) => sum + (p.can_dispatch ? p.weight : 0), 0),
    value: selected.reduce((sum, row) => sum + row.settled_value, 0),
  }), [selected]);

  const createTask = () => {
    if (reviewOnly || !selected.length) return;
    const methods = new Set(selected.flatMap(row => row.packages.filter(p => p.can_dispatch).map(p => p.receive_method)));
    if (methods.size > 1) {
      message.warning("Vui lòng lọc và chọn cùng một hình thức nhận hàng.");
      return;
    }
    setSelection(selected);
    setDispatchOrderIds(selected.map(row => row.id));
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
        return <div key={value}>{value}
          {pkg?.dispatch_warehouse && <small className="shipping-table__secondary">{pkg.dispatch_warehouse}</small>}
        </div>;
      })}</Space> : "-",
    },
    {
      title: "Khách hàng",
      width: 190,
      render: (_, row) => <><strong>{row.customer_name}</strong><span className="shipping-table__secondary">{row.customer_phone || "-"}</span></>,
    },
    { title: "Nhận hàng / thanh toán", width: 255, render: (_, row) => <Space orientation="vertical" size={6}>
      {[...new Map(row.packages.map(p => [p.payment_voucher_id || p.id,p])).values()].map(p => <div key={p.id}>
        <Tag color={p.receive_method === "pickup" ? "blue" : "default"}>{p.receive_method === "pickup" ? "Nhận tại kho" : "Giao tận nơi"}</Tag>
        {p.voucher_code}
        <div>{plan(p)}</div><strong>{finance(p)}</strong>
        {!p.can_dispatch && <div style={{color:"#9b4f00"}}>{p.dispatch_reason}</div>}
      </div>)}
    </Space> },
    {
      title: "Ngày thanh toán",
      dataIndex: "payment_date",
      width: 160,
      sorter: (a, b) => (parseUtcInstant(a.payment_date)?.getTime() ?? 0) - (parseUtcInstant(b.payment_date)?.getTime() ?? 0),
      render: (value, row) => value && row.packages.some(p => p.payment_status === "paid" || Number(p.paid_vnd) > 0) ? formatVietnamDateTime(value, "-") : "-",
    },
    { title: "Tổng kiện", dataIndex: "package_count", align: "center", width: 100, render: (value) => `${value} kiện` },
    { title: "Tổng khối lượng", dataIndex: "total_weight", align: "right", width: 140, render: formatWeight },
    { title: "Giá trị đã tất toán", dataIndex: "settled_value", align: "right", width: 165, render: formatSettledValue },
    { title: "Trạng thái", dataIndex: "status", width: 160, render: (_, row) => {
      const blocked = row.packages.filter(pkg => !pkg.can_dispatch);
      if (!blocked.length) return <Tag color="green">Sẵn sàng xuất</Tag>;
      const status = canDispatch(row)
        ? <Tag color="green">Một số kiện đủ điều kiện</Tag>
        : <Tag color="gold">Khóa tạo nhiệm vụ</Tag>;
      return <Tooltip trigger={["hover", "focus"]} title={blocked.map(pkg =>
        <div key={pkg.id}>{pkg.tracking_number || `Kiện #${pkg.id}`}: {pkg.dispatch_reason || "Kiện chưa đủ điều kiện xuất."}</div>,
      )}><span tabIndex={0}>{status}</span></Tooltip>;
    } },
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
          ...(reviewOnly ? [...new Set(row.packages.map(pkg => pkg.payment_voucher_id).filter(Boolean))].map(voucherId => ({
            key: `voucher-${voucherId}`,
            label: <Link to={`/payment-vouchers/${voucherId}`}>Xem phiếu và kiểm tra lại{row.packages.some(pkg => pkg.payment_voucher_id !== voucherId) ? ` #${voucherId}` : ""}</Link>,
          })) : []),
        ] }}><Button aria-label="Thêm thao tác" icon={<MoreOutlined />} /></Dropdown>
      </Space>,
    },
  ];

  const stats = [
    { label: reviewOnly ? "Tổng đơn cần xử lý" : "Tổng đơn chờ xuất", value: `${pageData.stats.total_orders} đơn hàng`, icon: <AppstoreAddOutlined />, color: "#2563eb", bg: "#eff6ff" },
    { label: reviewOnly ? "Tổng kiện cần xử lý" : "Kiện đủ điều kiện / Tổng kiện", value: reviewOnly ? `${pageData.stats.total_packages} kiện`
      : `${pageData.stats.dispatchable_packages} / ${pageData.stats.total_packages} kiện`, icon: <InboxOutlined />, color: "#16a34a", bg: "#ecfdf5" },
    { label: "Tổng khối lượng", value: formatWeight(pageData.stats.total_weight), icon: <ShoppingOutlined />, color: "#7c3aed", bg: "#f5f3ff" },
    { label: "Tổng giá trị", value: formatSettledValue(pageData.stats.total_value), icon: <WalletOutlined />, color: "#ea580c", bg: "#fff7ed" },
  ];

  return <div className="shipping-page">
    <div className="shipping-page__header">
      <div><Typography.Title level={2} className="shipping-page__title">Danh sách xuất hàng (chờ xuất)</Typography.Title><span className="shipping-page__subtitle">Theo dõi đơn sẵn sàng xuất và hồ sơ COD chờ xử lý</span></div>
      <div className="shipping-page__actions">
        <Can permission="shipping_tasks.create"><Button type="primary" icon={<PlusOutlined />} disabled={reviewOnly || loading || !selected.length} onClick={createTask}>Tạo nhiệm vụ xuất hàng</Button></Can>
      </div>
    </div>

    <Space wrap aria-label="Khu vực quản lý xuất kho">
      {!reviewOnly && <Select aria-label="Hình thức nhận hàng" style={{width:195}} value={filter.receive_method || "all"}
        options={[{value:"all",label:"Tất cả"},{value:"delivery",label:"Giao tận nơi"},{value:"pickup",label:"Nhận tại kho"}]}
        onChange={value => {
          setPage(1); setSelectedKeys([]); setSelectedRows({});
          setFilter(prev => ({...prev,receive_method:value === "all" ? undefined : value}));
        }}/>}
      <Button type={!reviewOnly ? "primary" : "default"} aria-pressed={!reviewOnly} onClick={() => openSection(false)}>Chờ xuất</Button>
      <Button type={reviewOnly ? "primary" : "default"} aria-pressed={reviewOnly} onClick={() => openSection(true)}>Cần xử lý</Button>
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
          { value: "prepaid", label: "Đã thanh toán" }, { value: "cod", label: "COD" },
          { value: "postpaid", label: "Trả sau" },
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
        scroll={{ x: 1690 }}
        rowSelection={reviewOnly ? undefined : {
          selectedRowKeys: selectedKeys,
          getCheckboxProps: row => ({ disabled: !canDispatch(row) }),
          preserveSelectedRowKeys: true,
          onChange: (keys, rows) => {
            setSelectedKeys(keys);
            setSelectedRows((current) => ({ ...current, ...Object.fromEntries(rows.map((row) => [row.id, row])) }));
          },
        }}
        locale={{ emptyText: <div className="shipping-empty"><span className="shipping-empty__icon"><InboxOutlined /></span><div className="shipping-empty__title">{reviewOnly ? "Không có kiện cần xử lý" : "Không có đơn hàng chờ xuất"}</div></div> }}
      />}
      <div className="shipping-paginator"><span>Hiển thị {pageData.paginatorInfo.firstItem ?? 0} đến {pageData.paginatorInfo.lastItem ?? 0} của {pageData.paginatorInfo.total} kết quả</span><Pagination current={page} pageSize={pageSize} total={pageData.paginatorInfo.total} showSizeChanger pageSizeOptions={[10, 20, 50, 100]} showTotal={(_, range) => `${range[0]}-${range[1]}`} onChange={(nextPage, nextSize) => { setPage(nextPage); if (nextSize !== pageSize) { setPageSize(nextSize); setPage(1); } }} /></div>
    </Card>
    {dispatchOrderIds && <ShippingDispatchWizard requestedIds={dispatchOrderIds} selection={selection} onClose={(created) => {
      setDispatchOrderIds(null);
      setSelection(undefined);
      if (created) {
        setSelectedKeys([]);
        setSelectedRows({});
        void load();
      }
    }} />}
  </div>;
};
