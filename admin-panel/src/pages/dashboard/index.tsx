import { useQuery } from "@tanstack/react-query";
import { client } from "../../providers/graphqlClient";
import { useAuthReadScope } from "../../shared/data/authSession";
import { useMemo } from "react";
import { ManagementFilterPanel } from "../../shared/components/ManagementFilterPanel";
import { useGetIdentity } from "@refinedev/core";
import { Alert, Avatar, Button, Card, DatePicker, Empty, Select, Skeleton, Tooltip, Typography } from "antd";
import type { Dayjs } from "dayjs";
import dayjs from "dayjs";
import { Link, useLocation, useNavigate, useSearchParams } from "react-router";
import {
  AlertOutlined,
  BankOutlined,
  BarChartOutlined,
  CalendarOutlined,
  CheckCircleOutlined,
  ClockCircleOutlined,
  DollarOutlined,
  ExclamationCircleOutlined,
  FileDoneOutlined,
  FileTextOutlined,
  InboxOutlined,
  PlusOutlined,
  ProfileOutlined,
  RightOutlined,
  ShoppingCartOutlined,
  TeamOutlined,
  UserOutlined,
  WalletOutlined,
} from "@ant-design/icons";
import type { User } from "../../shared/types";
import { formatVnd } from "../../shared/utils/currency";
import { hasPermission } from "../../shared/auth/permissions";
import "./dashboard.css";

const { RangePicker } = DatePicker;
const { Title, Text } = Typography;

const DATE_FORMAT = "DD/MM/YYYY";
const API_DATE_TIME_FORMAT = "YYYY-MM-DD HH:mm:ss";
type DashboardSummary = {
  orders: number; purchaseOrders: number; consignmentOrders: number; shipments: number;
  weight: number | null; revenue: number | null; receivable: number | null; cancelled: number;
  days: RevenuePoint[]; statuses: { status: string; value: number }[];
  warehouses: WarehouseRow[]; customers: CustomerRow[];
  alerts: { key: string; value: number }[]; notes: string[];
};
const DASHBOARD_QUERY = `query DashboardSummary($from:DateTime!,$to:DateTime!,$today:String!) {
  dashboardSummary(from:$from,to:$to,today:$today) {
    orders purchaseOrders consignmentOrders shipments weight revenue receivable cancelled
    days { label value } statuses { status value }
    warehouses { key country warehouse opening inbound outbound inventory }
    customers { key name totalOrders revenue }
    alerts { key value } notes
  }
}`;
const EMPTY_SUMMARY: DashboardSummary = {
  orders: 0, purchaseOrders: 0, consignmentOrders: 0, shipments: 0, cancelled: 0,
  weight: null, revenue: null, receivable: null, days: [], statuses: [], warehouses: [], customers: [], alerts: [], notes: [],
};

type RangeKey = "today" | "7d" | "30d" | "thisMonth" | "lastMonth";
type DateRange = [Dayjs, Dayjs];

type KpiItem = {
  key: string;
  label: string;
  value: string;
  caption?: React.ReactNode;
  hint: string;
  icon: React.ReactNode;
  tone: "blue" | "green" | "purple" | "orange" | "cyan";
};

type StatusSlice = {
  key: string;
  label: string;
  value: number;
  color: string;
};

type RevenuePoint = {
  label: string;
  value: number;
};

type WarehouseRow = {
  key: string;
  warehouse: string;
  country: "CN" | "VN";
  opening: number | null;
  inbound: number;
  outbound: number | null;
  inventory: number | null;
};

type CustomerRow = {
  key: string;
  name: string;
  avatar?: string | null;
  totalOrders: number;
  revenue: number;
};

type AlertItem = {
  key: string;
  title: string;
  description: string;
  tone: "danger" | "warning" | "info" | "success";
  route?: string;
};

const rangeOptions: Array<{ label: string; value: RangeKey }> = [
  { label: "Hôm nay", value: "today" },
  { label: "7 ngày qua", value: "7d" },
  { label: "30 ngày qua", value: "30d" },
  { label: "Tháng này", value: "thisMonth" },
  { label: "Tháng trước", value: "lastMonth" },
];

const vietnamToday = () => new Intl.DateTimeFormat("sv-SE", { timeZone: "Asia/Ho_Chi_Minh", dateStyle: "short" }).format(new Date());
const getRangeByKey = (key: RangeKey): DateRange => {
  const today = dayjs(vietnamToday());

  switch (key) {
    case "today":
      return [today.startOf("day"), today.endOf("day")];
    case "30d":
      return [today.subtract(29, "day").startOf("day"), today.endOf("day")];
    case "thisMonth":
      return [today.startOf("month"), today.endOf("day")];
    case "lastMonth": {
      const lastMonth = today.subtract(1, "month");
      return [lastMonth.startOf("month"), lastMonth.endOf("month")];
    }
    case "7d":
    default:
      return [today.subtract(6, "day").startOf("day"), today.endOf("day")];
  }
};

const normalizeStatus = (value?: string | null) => String(value ?? "").trim().toLowerCase();

const statusLabels: Record<string, string> = {
  draft: "Bản nháp",
  awaiting_deposit: "Chờ đặt cọc",
  deposited: "Đã đặt cọc",
  purchasing: "Đang mua hàng",
  awaiting_tracking: "Chờ mã vận đơn",
  delivered: "Đã giao hàng",
  completed: "Hoàn thành",
  shipped: "Đang vận chuyển",
  receiving: "Đang tiếp nhận",
  waiting_cn_warehouse: "Chờ nhập kho Trung Quốc",
  pending: "Chờ xử lý",
  cancelled: "Đã hủy",
  rejected: "Đã hủy",
  complaint: "Khiếu nại",
};

const statusColors: Record<string, string> = {
  delivered: "#4f7df3",
  completed: "#4f7df3",
  shipped: "#5ecf86",
  receiving: "#5ecf86",
  waiting_cn_warehouse: "#86c5cc",
  awaiting_tracking: "#86c5cc",
  pending: "#86c5cc",
  cancelled: "#f4777d",
  rejected: "#f4777d",
  complaint: "#f39b59",
};

const compactNumber = (value: number) =>
  Math.round(value).toLocaleString("vi-VN", { maximumFractionDigits: 0 });

const compactWeight = (value: number) => `${value.toLocaleString("vi-VN", { maximumFractionDigits: 3 })} kg`;
const showNumber = (value: number | null) => value === null ? "—" : compactNumber(value);

const formatShortMoney = (value: number) => {
  if (Math.abs(value) >= 1_000_000_000) {
    return `${(value / 1_000_000_000).toLocaleString("vi-VN", { maximumFractionDigits: 1 })} tỷ`;
  }

  if (Math.abs(value) >= 1_000_000) {
    return `${(value / 1_000_000).toLocaleString("vi-VN", { maximumFractionDigits: 1 })} tr`;
  }

  return compactNumber(value);
};

const cardHeaderIconMap = {
  warehouse: <BankOutlined />,
  customers: <TeamOutlined />,
  alerts: <AlertOutlined />,
} as const;

const DashboardCardHeader = ({
  icon,
  title,
  to,
}: {
  icon: keyof typeof cardHeaderIconMap;
  title: string;
  to?: string;
}) => (
  <div className="dashboard-page__card-header dashboard-page__compact-card-header">
    <div className="dashboard-page__card-title-wrap">
      <span className="dashboard-page__card-title-icon">{cardHeaderIconMap[icon]}</span>
      <Title level={2}>{title}</Title>
    </div>
    {to && <Link className="dashboard-page__view-all-link" to={to}>
      {"Xem tất cả"} <RightOutlined />
    </Link>}
  </div>
);

const CompactEmpty = ({ icon, text }: { icon: React.ReactNode; text: string }) => (
  <div className="dashboard-page__compact-empty">
    <span>{icon}</span>
    <p>{text}</p>
  </div>
);

const SkeletonRows = ({ count = 4 }: { count?: number }) => (
  <div className="dashboard-page__skeleton-rows" aria-hidden="true">
    {Array.from({ length: count }).map((_, index) => (
      <div className="dashboard-page__skeleton-row" key={index}>
        <Skeleton.Input active size="small" />
      </div>
    ))}
  </div>
);

const avatarTones = [
  { background: "#eef2ff", color: "#4f46e5" },
  { background: "#f3e8ff", color: "#7c3aed" },
  { background: "#e8f8ef", color: "#16a34a" },
  { background: "#eaf4ff", color: "#1877f2" },
  { background: "#fff3e6", color: "#d46b08" },
];

const getAvatarTone = (name: string) => {
  const total = Array.from(name).reduce((sum, char) => sum + char.charCodeAt(0), 0);
  return avatarTones[total % avatarTones.length];
};

const getInitial = (name: string) => name.trim().charAt(0).toUpperCase() || "?";

const CustomerAvatar = ({ name, src }: { name: string; src?: string | null }) => {
  const tone = getAvatarTone(name);

  return (
    <Avatar
      src={src || undefined}
      size={28}
      className="dashboard-page__customer-avatar"
      style={src ? undefined : tone}
      icon={src ? undefined : <UserOutlined />}
      aria-label={`Khách hàng ${name}`}
    >
      {src ? null : getInitial(name)}
    </Avatar>
  );
};
const DashboardHeader = ({
  range,
  pathname,
  rangeKey,
  onRangeChange,
  onRangeKeyChange,
}: {
  range: DateRange;
  pathname: string;
  rangeKey?: RangeKey;
  onRangeChange: (range: DateRange) => void;
  onRangeKeyChange: (rangeKey: RangeKey) => void;
}) => {
  const defaultRange = getRangeByKey("7d");
  const isDefaultRange = range.every((date, index) => date.isSame(defaultRange[index], "day"));

  return (
    <>
      <div className="dashboard-page__header">
        <div>
          <Title level={1} className="dashboard-page__title">
            {"Tổng quan"}
          </Title>
          <Text className="dashboard-page__description">
            {"Cập nhật tình hình hoạt động của hệ thống Logistics Pro"}
          </Text>
        </div>
      </div>

      <ManagementFilterPanel key={pathname} style={{ marginBottom: 18 }} activeFilterCount={isDefaultRange ? 0 : 1}>
        <div className="dashboard-page__filters">
          <RangePicker
            value={range}
            format={DATE_FORMAT}
            allowClear={false}
            suffixIcon={<CalendarOutlined />}
            onChange={(value) => {
              if (value?.[0] && value[1]) {
                onRangeChange([value[0].startOf("day"), value[1].endOf("day")]);
              }
            }}
          />
          <Select<RangeKey>
            value={rangeKey}
            placeholder="Khoảng tùy chọn"
            options={rangeOptions}
            className="dashboard-page__range-select"
            onChange={(value) => {
              onRangeKeyChange(value);
              onRangeChange(getRangeByKey(value));
            }}
          />
        </div>
      </ManagementFilterPanel>
    </>
  );
};

const KpiCard = ({ item }: { item: KpiItem }) => (
  <Card className="dashboard-page__kpi-card">
    <div className={`dashboard-page__kpi-icon dashboard-page__kpi-icon--${item.tone}`}>{item.icon}</div>
    <div className="dashboard-page__kpi-copy">
      <Tooltip title={item.hint}><Text className="dashboard-page__kpi-label" tabIndex={0}>{item.label}</Text></Tooltip>
      <div className="dashboard-page__kpi-value">{item.value}</div>
      {item.caption ? <Text className="dashboard-page__kpi-caption">{item.caption}</Text> : null}
    </div>
  </Card>
);

const DashboardSkeleton = () => (
  <div className="dashboard-page__skeleton-grid">
    {Array.from({ length: 5 }).map((_, index) => (
      <Card key={index} className="dashboard-page__card">
        <Skeleton active paragraph={{ rows: 2 }} />
      </Card>
    ))}
  </div>
);

const RevenueChart = ({ data, loading }: { data: RevenuePoint[]; loading: boolean }) => {
  const width = 640;
  const height = 220;
  const chartData = data;
  const values = chartData.map((point) => point.value);
  const minValue = Math.min(0, ...values);
  const maxValue = Math.max(0, ...values);
  const span = maxValue - minValue || 1;
  const xFor = (index: number) => chartData.length > 1 ? index * width / (chartData.length - 1) : width / 2;
  const yFor = (value: number) => height * (maxValue - value) / span;
  const path = values.map((value, index) => `${index === 0 ? "M" : "L"}${xFor(index)},${yFor(value)}`).join(" ");
  const labelStep = Math.max(1, Math.ceil(chartData.length / 7));
  const monthly = chartData[0]?.label.length === 7;
  const gridValues = [...new Map([1, 0.75, 0.5, 0.25, 0].map(ratio => {
    const value = minValue + (maxValue - minValue) * ratio;
    return [formatShortMoney(value), value] as const;
  })).entries()];

  return (
    <Card className="dashboard-page__card dashboard-page__revenue-card">
      <div className="dashboard-page__card-header">
        <Title level={2}>{monthly ? "Doanh thu dịch vụ theo tháng" : "Doanh thu dịch vụ theo ngày"}</Title>
        <Text>Đơn vị đồng</Text>
      </div>

      {loading ? (
        <Skeleton.Node active className="dashboard-page__chart-skeleton" />
      ) : chartData.length === 0 ? (
        <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa đủ dữ liệu doanh thu hoặc quyền xem" />
      ) : (
        <div className="dashboard-page__line-chart" role="img" aria-label="Biểu đồ doanh thu dịch vụ">
          <svg viewBox={`0 0 ${width + 72} ${height + 56}`} preserveAspectRatio="none">
            {gridValues.map(([label, value]) => {
              const y = 18 + yFor(value);
              return (
                <g key={label}>
                  <line x1="56" x2={width + 56} y1={y} y2={y} className="dashboard-page__grid-line" />
                  <text x="0" y={y + 4} className="dashboard-page__axis-label">
                    {label}
                  </text>
                </g>
              );
            })}
            <path d={path} transform="translate(56 18)" className="dashboard-page__line-path" />
            {chartData.map((point, index) => {
              const x = 56 + xFor(index);
              const y = 18 + yFor(point.value);
              const date = monthly ? point.label + "-01" : point.label;
              return (
                <g key={point.label}>
                  <circle cx={x} cy={y} r={labelStep > 4 ? 2 : 4} className="dashboard-page__line-dot">
                    <title>{`${dayjs(date).format(monthly ? "MM/YYYY" : DATE_FORMAT)} · ${formatVnd(point.value)}`}</title>
                  </circle>
                  {index % labelStep === 0 &&
                    <text x={x} y={height + 48} textAnchor="middle" className="dashboard-page__axis-label">
                      {dayjs(date).format(monthly ? "MM/YY" : "DD/MM")}
                    </text>}
                </g>
              );
            })}
          </svg>
        </div>
      )}
    </Card>
  );
};

const OrderStatusChart = ({ data, total, loading }: { data: StatusSlice[]; total: number; loading: boolean }) => {
  const radius = 48;
  const circumference = 2 * Math.PI * radius;

  const slicesWithOffset = data.map((slice, index) => {
    const dash = total > 0 ? (slice.value / total) * circumference : 0;
    const strokeOffset = data
      .slice(0, index)
      .reduce((sum, previousSlice) => sum + (total > 0 ? (previousSlice.value / total) * circumference : 0), 0);

    return { ...slice, dash, strokeOffset };
  });
  return (
    <Card className="dashboard-page__card dashboard-page__status-card">
      <div className="dashboard-page__card-header">
        <Title level={2}>Cơ cấu trạng thái đơn hàng</Title>
        <Text>Trạng thái hiện tại của đơn phát sinh trong kỳ</Text>
      </div>

      {loading ? (
        <Skeleton active paragraph={{ rows: 4 }} />
      ) : data.length === 0 ? (
        <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={"Chưa có dữ liệu trạng thái"} />
      ) : (
        <div className="dashboard-page__donut-wrap">
          <div className="dashboard-page__donut" role="img" aria-label="Biểu đồ cơ cấu trạng thái đơn hàng">
            <svg viewBox="0 0 120 120">
              <circle cx="60" cy="60" r={radius} className="dashboard-page__donut-bg" />
              {slicesWithOffset.map((slice) => (
                <circle
                  key={slice.key}
                  cx="60"
                  cy="60"
                  r={radius}
                  className="dashboard-page__donut-slice"
                  stroke={slice.color}
                  strokeDasharray={`${slice.dash} ${circumference - slice.dash}`}
                  strokeDashoffset={-slice.strokeOffset}
                />
              ))}
            </svg>
            <div className="dashboard-page__donut-center">
              <strong>{compactNumber(total)}</strong>
              <span>Tổng đơn</span>
            </div>
          </div>

          <div className="dashboard-page__legend-list">
            {data.map((slice) => (
              <div className="dashboard-page__legend-row" key={slice.key}>
                <span className="dashboard-page__legend-dot" style={{ backgroundColor: slice.color }} />
                <span>{slice.label}</span>
                <strong>{compactNumber(slice.value)}</strong>
                <em>{((slice.value / total) * 100).toLocaleString("vi-VN", { maximumFractionDigits: 1 })}%</em>
              </div>
            ))}
          </div>
        </div>
      )}
    </Card>
  );
};

const WarehouseActivityCard = ({ rows, loading, to }: { rows: WarehouseRow[]; loading: boolean; to?: string }) => (
  <Card className="dashboard-page__card dashboard-page__operation-card dashboard-page__warehouse-card">
    <DashboardCardHeader icon="warehouse" title="Hoạt động kho hàng" to={to} />
    <div className="dashboard-page__operation-body">
      {loading ? (
        <SkeletonRows count={4} />
      ) : rows.length === 0 ? (
        <CompactEmpty icon={<BankOutlined />} text={"Chưa có dữ liệu kho hàng"} />
      ) : (
        <div className="dashboard-page__compact-table-wrap">
          <table className="dashboard-page__compact-table dashboard-page__warehouse-table">
            <colgroup>
              <col style={{ width: "32%" }} />
              <col style={{ width: "17%" }} />
              <col style={{ width: "16%" }} />
              <col style={{ width: "17%" }} />
              <col style={{ width: "18%" }} />
            </colgroup>
            <thead>
              <tr>
                <th>{"Kho hàng"}</th>
                <th className="dashboard-page__number-cell">Tồn đầu kỳ</th>
                <th className="dashboard-page__number-cell">Nhập trong kỳ</th>
                <th className="dashboard-page__number-cell">Xuất trong kỳ</th>
                <th className="dashboard-page__number-cell">Tồn cuối kỳ</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((row) => (
                  <tr key={row.key}>
                    <td>
                      <Tooltip title={row.warehouse}>
                        <Link className="dashboard-page__ellipsis" to={row.country === "CN" ? "/china-warehouse" : "/vietnam-warehouse"}>
                          {row.country === "CN" ? "TQ" : "VN"} · {row.warehouse}
                        </Link>
                      </Tooltip>
                    </td>
                    <td className="dashboard-page__number-cell">{showNumber(row.opening)}</td>
                    <td className="dashboard-page__number-cell">{compactNumber(row.inbound)}</td>
                    <td className="dashboard-page__number-cell">{showNumber(row.outbound)}</td>
                    <td className="dashboard-page__number-cell">{showNumber(row.inventory)}</td>
                  </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  </Card>
);

const TopCustomersCard = ({ rows, loading, to }: { rows: CustomerRow[]; loading: boolean; to?: string }) => (
  <Card className="dashboard-page__card dashboard-page__operation-card dashboard-page__customers-card">
    <DashboardCardHeader icon="customers" title="Top khách hàng theo doanh thu dịch vụ" to={to} />
    <div className="dashboard-page__operation-body">
      {loading ? (
        <SkeletonRows count={5} />
      ) : rows.length === 0 ? (
        <CompactEmpty icon={<TeamOutlined />} text="Chưa có khách phát sinh doanh thu dịch vụ hoặc quyền xem" />
      ) : (
        <table className="dashboard-page__compact-table dashboard-page__customers-table">
          <colgroup>
            <col style={{ width: "55%" }} />
            <col style={{ width: "20%" }} />
            <col style={{ width: "25%" }} />
          </colgroup>
          <thead>
            <tr>
              <th>{"Khách hàng"}</th>
              <th className="dashboard-page__number-cell">{"Tổng đơn hàng"}</th>
              <th className="dashboard-page__number-cell">Doanh thu</th>
            </tr>
          </thead>
          <tbody>
            {rows.map((row) => (
              <tr key={row.key}>
                <td>
                  <div className="dashboard-page__customer-cell">
                    <CustomerAvatar name={row.name} src={row.avatar} />
                    <Tooltip title={row.name}>
                      <span className="dashboard-page__ellipsis">{row.name}</span>
                    </Tooltip>
                  </div>
                </td>
                <td className="dashboard-page__number-cell">{compactNumber(row.totalOrders)}</td>
                <td className="dashboard-page__number-cell">{formatVnd(row.revenue)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  </Card>
);

const AlertsCard = ({ alerts, loading }: { alerts: AlertItem[]; loading: boolean }) => {
  const navigate = useNavigate();
  const iconMap = {
    danger: <ExclamationCircleOutlined />,
    warning: <AlertOutlined />,
    info: <ClockCircleOutlined />,
    success: <CheckCircleOutlined />,
  };

  return (
    <Card className="dashboard-page__card dashboard-page__operation-card dashboard-page__alerts-card">
      <DashboardCardHeader icon="alerts" title="Cảnh báo nghiệp vụ" />
      <div className="dashboard-page__operation-body">
        {loading ? (
          <SkeletonRows count={4} />
        ) : alerts.length === 0 ? (
          <CompactEmpty icon={<CheckCircleOutlined />} text="Không có cảnh báo đủ căn cứ trong phạm vi đang xem" />
        ) : (
          <div className="dashboard-page__alerts-list">
            {alerts.map((item) => (
              <button
                key={item.key}
                type="button"
                className={`dashboard-page__alert-row dashboard-page__alert-row--${item.tone}`}
                onClick={() => item.route && navigate(item.route)}
                disabled={!item.route}
              >
                <span className="dashboard-page__alert-icon">{iconMap[item.tone]}</span>
                <span className="dashboard-page__alert-copy">
                  <strong>{item.title}</strong>
                  <small>{item.description}</small>
                </span>
                {item.route ? <RightOutlined /> : null}
              </button>
            ))}
          </div>
        )}
      </div>
    </Card>
  );
};

const QuickActions = ({ onNavigate, user }: { onNavigate: (path: string) => void; user?: User | null }) => {
  const actions = [
    {
      key: "create-order",
      title: "Tạo đơn hàng",
      description: "Tạo đơn hàng mới",
      icon: <PlusOutlined />,
      path: "/orders/external/create",
      permission: "orders.create",
    },
    {
      key: "orders",
      title: "Đơn hàng",
      description: "Theo dõi danh sách đơn",
      icon: <ShoppingCartOutlined />,
      path: "/orders",
      permission: "orders.read",
    },
    {
      key: "china-warehouse",
      title: "Nhập hàng",
      description: "Nhập hàng từ TQ",
      icon: <InboxOutlined />,
      path: "/china-warehouse",
      permission: "cn_packages.read",
    },
    {
      key: "payment-vouchers",
      title: "Phiếu thanh toán",
      description: "Quản lý phiếu thu chi",
      icon: <FileTextOutlined />,
      path: "/payment-vouchers",
      permission: "payment_vouchers.read",
    },
    {
      key: "shipping-rates",
      title: "Bảng giá cước",
      description: "Xem cấu hình cước",
      icon: <BarChartOutlined />,
      path: "/shipping-rates",
      permission: "shipping_rates.read",
    },
  ];

  return (
    <Card className="dashboard-page__card dashboard-page__quick-card">
      <div className="dashboard-page__card-header">
        <Title level={2}>{"Thao tác nhanh"}</Title>
      </div>
      <div className="dashboard-page__quick-grid">
        {actions.filter((action) => hasPermission(user, action.permission)).map((action) => (
          <button key={action.key} type="button" className="dashboard-page__quick-action" onClick={() => onNavigate(action.path)}>
            <span>{action.icon}</span>
            <strong>{action.title}</strong>
            <small>{action.description}</small>
          </button>
        ))}
      </div>
    </Card>
  );
};


const alertDetails: Record<string, Omit<AlertItem, "key" | "title"> & { label: string }> = {
  storage_cn: { label: "kiện quá hạn lưu kho Trung Quốc", description: "Theo thời hạn lưu kho đã lưu trên đơn", tone: "warning", route: "/china-warehouse" },
  storage_vn: { label: "kiện quá hạn lưu kho Việt Nam", description: "Theo thời hạn lưu kho đã lưu trên đơn", tone: "warning", route: "/vietnam-warehouse" },
  delayed: { label: "lô vận chuyển quá hạn", description: "Đã xuất và đã qua ngày dự kiến đến", tone: "danger", route: "/cn-batches" },
  overdue: { label: "phiếu trả sau quá hạn", description: "Còn phải thu và đã qua hạn thanh toán", tone: "danger" },
  services: { label: "kiện chờ xử lý dịch vụ", description: "Có công việc dịch vụ đang chờ hoặc gặp sự cố", tone: "info", route: "/value-added-services" },
  tax: { label: "lô chờ xác nhận thuế", description: "Đang thông quan nhập và cần đối chiếu thuế", tone: "warning", route: "/cn-batches" },
  shipping: { label: "nhiệm vụ xuất gặp sự cố", description: "Giao thất bại hoặc đang hoàn", tone: "warning", route: "/shipping/tasks" },
};

function selectedRange(params: URLSearchParams): DateRange {
  const from = params.get("from");
  const to = params.get("to");
  if (from && to && [from, to].every(value => /^\d{4}-\d{2}-\d{2}$/.test(value) && dayjs(value).format("YYYY-MM-DD") === value) && from <= to) {
    return [dayjs(from), dayjs(to)];
  }
  return getRangeByKey("today");
}

export const DashboardPage = () => {
  const navigate = useNavigate();
  const { pathname } = useLocation();
  const [params, setParams] = useSearchParams();
  const { data: identity } = useGetIdentity<User>();
  const canReadOrders = hasPermission(identity, "orders.read");
  const canReadPackages = hasPermission(identity, "cn_packages.read");
  const canReadVn = hasPermission(identity, "vn_warehouse.read");
  const canReadCustomers = hasPermission(identity, "customers.read");
  const canReadRevenue = hasPermission(identity, "revenue_report.read");
  const canReadVouchers = hasPermission(identity, "payment_vouchers.read");
  const range = selectedRange(params);
  const rangeKey = rangeOptions.find(({ value }) => getRangeByKey(value).every((date, i) => date.isSame(range[i], "day")))?.value;
  const changeRange = (next: DateRange) => {
    const updated = new URLSearchParams(params);
    updated.set("from", next[0].format("YYYY-MM-DD"));
    updated.set("to", next[1].format("YYYY-MM-DD"));
    setParams(updated, { replace: true });
  };

  const reportUrl = "/revenue-report?" + new URLSearchParams({
    from: range[0].format("YYYY-MM-DD"), to: range[1].format("YYYY-MM-DD"),
  });
  const session = useAuthReadScope();
  const variables = { from: range[0].startOf("day").format(API_DATE_TIME_FORMAT), to: range[1].endOf("day").format(API_DATE_TIME_FORMAT), today: vietnamToday() };
  const summaryQuery = useQuery({
    queryKey: ["dashboard-summary", session, variables],
    enabled: Boolean(identity),
    queryFn: ({ signal }) => client.request<{ dashboardSummary: DashboardSummary }>({ document: DASHBOARD_QUERY, variables, signal }),
  });
  const summary = summaryQuery.data?.dashboardSummary ?? EMPTY_SUMMARY;
  const isLoading = !identity || summaryQuery.isPending;
  const hasError = summaryQuery.isError;
  const endLabel = range[1].format(DATE_FORMAT);

  const kpis: KpiItem[] = [
    {
      key: "orders",
      label: "Đơn hàng phát sinh",
      value: canReadOrders ? compactNumber(summary.orders) : "—",
      caption: canReadOrders ? `${summary.purchaseOrders} mua hộ · ${summary.consignmentOrders} ký gửi · ${summary.cancelled} hủy` : "Thiếu quyền xem",
      hint: "Số đơn mua hộ và ký gửi tạo trong kỳ. Đơn hủy vẫn tính vào tổng.",
      icon: <ProfileOutlined />,
      tone: "blue",
    },
    {
      key: "shipments",
      label: "Kiện hàng tiếp nhận",
      value: canReadPackages ? compactNumber(summary.shipments) : "—",
      caption: "Kho Trung Quốc · kiện",
      hint: "Số kiện có thời điểm xác nhận tiếp nhận ở kho Trung Quốc trong kỳ.",
      icon: <FileDoneOutlined />,
      tone: "green",
    },
    {
      key: "weight",
      label: "Khối lượng tiếp nhận",
      value: summary.weight === null ? "—" : compactWeight(summary.weight),
      caption: "Cân thực tế tại kho Trung Quốc",
      hint: "Tổng kg thực tế của kiện tiếp nhận. Dùng số đo còn lưu, một số kiện cũ thiếu bản cân ban đầu.",
      icon: <InboxOutlined />,
      tone: "purple",
    },
    {
      key: "revenue",
      label: "Doanh thu dịch vụ",
      value: summary.revenue === null ? "—" : formatVnd(summary.revenue),
      caption: canReadRevenue ? <Link to={reportUrl}>Báo cáo doanh thu</Link> : "Theo Báo cáo doanh thu",
      hint: "Phí dịch vụ sau điều chỉnh theo kỳ lập phiếu, không gồm tiền hàng, cọc, thuế hay khoản thu hộ.",
      icon: <DollarOutlined />,
      tone: "orange",
    },
    {
      key: "receivable",
      label: "Công nợ phải thu",
      value: summary.receivable === null ? "—" : formatVnd(summary.receivable),
      caption: `Số dư đến ngày ${endLabel}`,
      hint: "Nghĩa vụ còn phải thu theo phiếu và khoản thanh toán còn hiệu lực, kể cả các phiếu từ kỳ trước. Kỳ lịch sử thiếu snapshot hiển thị dấu —.",
      icon: <WalletOutlined />,
      tone: "cyan",
    },
  ];

  const statusSlices = useMemo(() => {
    const grouped = new Map<string, StatusSlice>();
    summary.statuses.forEach((entry) => {
      const status = normalizeStatus(entry.status);
      const label = statusLabels[status] ?? "Trạng thái khác";
      const current = grouped.get(label);
      grouped.set(label, {
        key: label,
        label,
        color: current?.color ?? statusColors[status] ?? "#8ea0b8",
        value: (current?.value ?? 0) + entry.value,
      });
    });
    return Array.from(grouped.values());
  }, [summary.statuses]);

  const alerts = summary.alerts.flatMap(({ key, value }) => {
    const detail = alertDetails[key];
    if (!detail) return [];
    const route = key === "overdue"
      ? (canReadRevenue ? reportUrl : canReadVouchers ? "/payment-vouchers" : undefined)
      : detail.route;
    return [{ ...detail, key, title: `${compactNumber(value)} ${detail.label}`, route }];
  });

  return (
    <div className="dashboard-page">
      <DashboardHeader pathname={pathname} range={range} rangeKey={rangeKey} onRangeChange={changeRange}
        onRangeKeyChange={(key) => changeRange(getRangeByKey(key))} />

      {hasError ? (
        <Alert type="error" showIcon message="Không tải được dữ liệu tổng quan"
          action={<Button onClick={() => void summaryQuery.refetch()}>Thử lại</Button>}
          className="dashboard-page__error" />
      ) : <>
        {isLoading ? <DashboardSkeleton /> : (
          <div className="dashboard-page__kpi-grid" aria-busy={summaryQuery.isFetching}>
            {kpis.map((item) => <KpiCard key={item.key} item={item} />)}
          </div>
        )}

        <div className="dashboard-page__analytics-grid">
          <RevenueChart data={summary.days} loading={isLoading} />
          <OrderStatusChart data={statusSlices} total={summary.orders} loading={isLoading} />
        </div>

        <div className="dashboard-page__operations-grid">
          <WarehouseActivityCard rows={summary.warehouses} loading={isLoading}
            to={canReadPackages ? "/china-warehouse" : canReadVn ? "/vietnam-warehouse" : undefined} />
          <TopCustomersCard rows={summary.customers} loading={isLoading} to={canReadCustomers ? "/customers" : undefined} />
          <AlertsCard alerts={alerts} loading={isLoading} />
        </div>

        {summary.notes.length > 0 && (
          <ul className="dashboard-page__metric-notes" aria-label="Cách đọc số liệu">
            {summary.notes.map((note) => <li key={note}>{note}</li>)}
          </ul>
        )}
      </>}

      <QuickActions onNavigate={navigate} user={identity} />
    </div>
  );
};
