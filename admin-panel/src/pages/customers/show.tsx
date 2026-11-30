import { useEffect, useMemo, useState, type ReactNode } from "react";
import dayjs from "dayjs";
import { Link, useLocation, useNavigate } from "react-router";
import { formatCny, formatVnd, resolveLegacyCnyTotal, toNumber } from "../../shared/utils/currency";
import { useGetIdentity, useShow } from "@refinedev/core";
import {
    Avatar,
    Breadcrumb,
    Button,
    Card,
    Collapse,
    DatePicker,
    Dropdown,
    Empty,
    Grid,
    Input,
    Modal,
    Select,
    Skeleton,
    message,
    Space,
    Table,
    Tabs,
    Tag,
    Typography,
} from "antd";
import type { ColumnsType } from "antd/es/table";
import {
    CalendarOutlined,
    ClockCircleOutlined,
    CrownOutlined,
    EditOutlined,
    EnvironmentOutlined,
    FileTextOutlined,
    HomeOutlined,
    IdcardOutlined,
    MailOutlined,
    MoreOutlined,
    PhoneOutlined,
    RiseOutlined,
    SafetyCertificateOutlined,
    SearchOutlined,
    ShoppingOutlined,
    StarFilled,
    TeamOutlined,
    UserOutlined,
    WalletOutlined,
} from "@ant-design/icons";
import type { Customer as ICustomer, CustomerStatus, OrderSummary } from "../../shared/types";
import { CustomerFormModal } from "./components/CustomerFormModal";
import { CustomerPaymentPolicy } from "./components/CustomerPaymentPolicy";
import { client, syncGraphqlAuthToken } from "../../providers/graphqlClient";
import { hasPermission } from "../../shared/auth/permissions";
import { DetailMetric } from "../../components/admin-detail/DetailMetric";
import { CustomerVoucherHistory } from "./components/CustomerVoucherHistory";
import { fetchCustomerAddresses, fetchPaymentVouchers, getPaymentErrorMessage } from "../payment-vouchers/api";
import type { CustomerAddress, PaymentVoucher } from "../payment-vouchers/types";
import type { User } from "../../shared/types";
import "./customer-show.css";

const { Text, Title } = Typography;

const EMPTY_VALUE = "—";
const UNASSIGNED_LABEL = "Chưa phân công";

interface PurchaseHistoryItem {
    id: string;
    orderCode: string;
    orderDate: string;
    totalAmount: number;
    totalCny: number;
    isExchangeRateLocked: boolean;
    paidAmount: number;
    paidAt?: string | null;
    debtAmount: number;
    depositAmount: number;
    depositStatus?: string | null;
    status: string;
}

interface CustomerSummary {
    totalOrders: number;
    totalSpent: number;
    totalPaid: number;
    totalDebt: number;
    averageOrderValue: number;
    successfulOrders: number;
    complaintOrders: number;
    lastPurchaseDate?: string;
}

interface InfoRowProps {
    icon?: ReactNode;
    label: string;
    value: ReactNode;
}

interface SimpleRowProps {
    label: string;
    value: ReactNode;
    accent?: "success" | "danger" | "primary";
}

const safeText = (value?: string | number | null, fallback = EMPTY_VALUE) => {
    if (value === null || value === undefined) {
        return fallback;
    }

    const text = String(value).trim();

    return text || fallback;
};

const formatDate = (value?: string | null) => {
    if (!value) {
        return EMPTY_VALUE;
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return EMPTY_VALUE;
    }

    return new Intl.DateTimeFormat("vi-VN", {
        day: "2-digit",
        month: "2-digit",
        year: "numeric",
    }).format(date);
};

const formatDateTime = (value?: string | null) => {
    if (!value) {
        return EMPTY_VALUE;
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return EMPTY_VALUE;
    }

    return new Intl.DateTimeFormat("vi-VN", {
        day: "2-digit",
        month: "2-digit",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
    }).format(date);
};

const formatCustomerLocation = (customer: Pick<ICustomer, "province" | "district" | "ward">) =>
    [customer.ward, customer.district, customer.province].filter(Boolean).join(", ");

const normalizeAddressPart = (value?: string | null) =>
    value
        ?.trim()
        .toLocaleLowerCase()
        .normalize("NFD")
        .replace(/[\u0300-\u036f]/g, "")
        .replace(/đ/g, "d")
        .replace(/Đ/g, "d")
        .replace(/\s+/g, " ")
        .replace(/[.,;/\\-]+/g, " ")
        .replace(/,+/g, ",")
        .replace(/^,|,$/g, "")
        .trim() ?? "";

const formatFullAddress = (customer: Pick<ICustomer, "address" | "ward" | "district" | "province">) => {
    const address = customer.address?.trim();
    const addressNormalized = normalizeAddressPart(address);

    const locationParts = [customer.ward, customer.district, customer.province]
        .map((part) => part?.trim())
        .filter((part): part is string => Boolean(part))
        .filter((part) => {
            const normalizedPart = normalizeAddressPart(part);

            return normalizedPart !== "" && !addressNormalized.includes(normalizedPart);
        });

    return [address, ...locationParts].filter(Boolean).join(", ");
};

const getOrderVndTotal = (order: OrderSummary) => {
    if (order.exchange_rate_locked_at) {
        return toNumber(order.product_total_vnd);
    }

    return 0;
};

const getOrderPaidAmount = (order: OrderSummary) => toNumber(order.deposit_paid_amount_vnd);

const getOrderDebtAmount = (order: OrderSummary) => {
    if (order.deposit_remaining_amount_vnd !== null && order.deposit_remaining_amount_vnd !== undefined) {
        return Math.max(toNumber(order.deposit_remaining_amount_vnd), 0);
    }

    return Math.max(toNumber(order.deposit_amount_vnd) - toNumber(order.deposit_paid_amount_vnd), 0);
};

const mapOrders = (orders?: OrderSummary[]): PurchaseHistoryItem[] => {
    if (!Array.isArray(orders)) {
        return [];
    }

    return orders.map((order) => ({
        id: order.id,
        orderCode: order.order_code || `ORD-${order.id}`,
        orderDate: order.created_at,
        totalAmount: getOrderVndTotal(order),
        totalCny: resolveLegacyCnyTotal(order),
        isExchangeRateLocked: Boolean(order.exchange_rate_locked_at),
        paidAmount: getOrderPaidAmount(order),
        paidAt: order.deposit_paid_at,
        debtAmount: getOrderDebtAmount(order),
        depositAmount: toNumber(order.deposit_amount_vnd),
        depositStatus: order.deposit_status,
        status: order.status,
    }));
};

const buildSummary = (customer?: ICustomer): CustomerSummary => {
    const orders = Array.isArray(customer?.orders) ? customer.orders : [];
    const purchaseItems = mapOrders(orders);
    const totalOrders = customer?.orders_count ?? purchaseItems.length;
    const totalSpent = purchaseItems.reduce((total, order) => total + order.totalAmount, 0);
    const totalPaid = purchaseItems.reduce((total, order) => total + order.paidAmount, 0);
    const totalDebt = purchaseItems.reduce((total, order) => total + order.debtAmount, 0);
    const successfulOrders = purchaseItems.filter((order) => ["delivered", "completed"].includes(order.status)).length;
    const complaintOrders = purchaseItems.filter((order) => order.status === "complaint").length;
    const lastPurchaseDate = purchaseItems
        .map((order) => order.orderDate)
        .filter(Boolean)
        .sort((a, b) => new Date(b).getTime() - new Date(a).getTime())[0];

    return {
        totalOrders,
        totalSpent,
        totalPaid,
        totalDebt,
        averageOrderValue: totalOrders > 0 ? totalSpent / totalOrders : 0,
        successfulOrders,
        complaintOrders,
        lastPurchaseDate,
    };
};

const customerStatusMeta: Record<CustomerStatus, { color: string; label: string }> = {
    active: { color: "success", label: "Hoạt động" },
    inactive: { color: "default", label: "Ngừng hoạt động" },
    blocked: { color: "error", label: "Tạm khóa" },
};

const orderStatusMeta: Record<string, { color: string; label: string }> = {
    draft: { color: "default", label: "Nháp" },
    pending: { color: "gold", label: "Chờ xử lý" },
    awaiting_deposit: { color: "orange", label: "Chờ đặt cọc" },
    deposited: { color: "cyan", label: "Đã đặt cọc" },
    purchasing: { color: "blue", label: "Đang mua hàng" },
    awaiting_tracking: { color: "geekblue", label: "Chờ mã vận đơn" },
    waiting_cn_warehouse: { color: "purple", label: "Chờ kho Trung Quốc" },
    receiving: { color: "processing", label: "Đang nhận hàng" },
    shipped: { color: "blue", label: "Đang vận chuyển" },
    delivered: { color: "success", label: "Đã giao hàng" },
    completed: { color: "success", label: "Hoàn thành" },
    complaint: { color: "volcano", label: "Khiếu nại" },
    cancelled: { color: "error", label: "Đã hủy" },
};

const getStatusTag = (status?: string | null) => {
    const meta = status ? orderStatusMeta[status] : undefined;

    return <Tag color={meta?.color ?? "default"}>{meta?.label ?? safeText(status, "Khác")}</Tag>;
};

const InfoRow = ({ icon, label, value }: InfoRowProps) => (
    <div className="customer-info-row">
        {icon ? <span className="customer-info-row__icon">{icon}</span> : null}
        <div className="customer-info-row__body">
            <Text className="customer-muted customer-small-text">{label}</Text>
            <div className="customer-info-row__value">{value}</div>
        </div>
    </div>
);

const SimpleRow = ({ label, value, accent }: SimpleRowProps) => (
    <div className="customer-simple-row">
        <Text className="customer-muted">{label}</Text>
        <span className={accent ? `customer-simple-row__value customer-simple-row__value--${accent}` : "customer-simple-row__value"}>
            {value}
        </span>
    </div>
);

const EmptyData = ({ description }: { description: string }) => (
    <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={description} />
);

const CustomerProfileCard = ({ customer, lifetimeValue, defaultAddress }: { customer: ICustomer; lifetimeValue: string; defaultAddress?: CustomerAddress }) => {
    const statusMeta = customerStatusMeta[customer.status] ?? { color: "default", label: safeText(customer.status) };
    const fullAddress = formatFullAddress(customer);
    const location = formatCustomerLocation(customer);

    return (
        <Card className="customer-profile-card" styles={{ body: { padding: 0 } }}>
            <div className="customer-profile-card__hero">
                <Avatar
                    alt={customer.name}
                    className="customer-profile-card__avatar"
                    icon={<UserOutlined />}
                    size={74}
                    src={customer.avatar}
                />
                <Title level={4} className="customer-profile-card__name">
                    {safeText(customer.name)}
                </Title>
                <Space size={6} wrap className="customer-profile-card__badges">
                    {customer.vip_group ? <Tag color="blue">{customer.vip_group}</Tag> : <Tag>{EMPTY_VALUE}</Tag>}
                    <Tag color={statusMeta.color}>{statusMeta.label}</Tag>
                </Space>
            </div>

            <div className="customer-profile-card__details">
                <InfoRow
                    icon={<MailOutlined />}
                    label="Email"
                    value={customer.email ? <a href={`mailto:${customer.email}`}>{customer.email}</a> : EMPTY_VALUE}
                />
                <InfoRow
                    icon={<PhoneOutlined />}
                    label="Số điện thoại"
                    value={customer.phone ? <a href={`tel:${customer.phone}`}>{customer.phone}</a> : EMPTY_VALUE}
                />
                <InfoRow icon={<HomeOutlined />} label={fullAddress ? "Địa chỉ hồ sơ" : "Địa chỉ giao mặc định"} value={safeText(fullAddress || defaultAddress?.full_address)} />
                {location && <InfoRow icon={<EnvironmentOutlined />} label="Tỉnh/thành, quận/huyện, phường/xã" value={location} />}
                <InfoRow icon={<CalendarOutlined />} label="Tham gia" value={formatDate(customer.created_at)} />
                <InfoRow icon={<StarFilled />} label="Nguồn khách hàng" value={EMPTY_VALUE} />
                <InfoRow icon={<TeamOutlined />} label="Nhân viên phụ trách" value={UNASSIGNED_LABEL} />
            </div>
            <div className="customer-profile-value"><WalletOutlined /><div>Giá trị trọn đời (LTV)<strong>{lifetimeValue}</strong></div></div>
        </Card>
    );
};

const CustomerDebtCard = ({ summary, onOpen }: { summary: CustomerSummary; onOpen: () => void }) => (
    <Card className="customer-side-card" title={<><WalletOutlined />Công nợ</>}>
        <SimpleRow
            label="Cọc còn phải thu"
            value={formatVnd(summary.totalDebt)}
            accent={summary.totalDebt > 0 ? "danger" : "success"}
        />
        <Button type="link" onClick={onOpen}>{summary.totalDebt > 0 ? "Xem công nợ cần theo dõi" : "Xem chi tiết công nợ"}</Button>
    </Card>
);

const OrderHistoryCard = ({ customerId, orders, activeTab, onTabChange, canReadVouchers, canReadPolicy }: {
    customerId: string; orders: PurchaseHistoryItem[]; activeTab: string; onTabChange: (tab: string) => void; canReadVouchers: boolean; canReadPolicy: boolean;
}) => {
    const navigate = useNavigate();
    const [search, setSearch] = useState("");
    const [status, setStatus] = useState<string>();
    const [dates, setDates] = useState<[dayjs.Dayjs | null, dayjs.Dayjs | null] | null>(null);
    const [page, setPage] = useState(1);
    const [vouchers, setVouchers] = useState<PaymentVoucher[]>();
    const [voucherError, setVoucherError] = useState<string>();
    const shouldLoadVouchers = canReadVouchers && (activeTab === "payments" || activeTab === "debt") && !vouchers && !voucherError;
    useEffect(() => {
        if (!shouldLoadVouchers) return;
        let active = true;
        void fetchPaymentVouchers(undefined, customerId)
            .then((result) => { if (active) setVouchers(result); })
            .catch((error) => { if (active) setVoucherError(getPaymentErrorMessage(error)); });
        return () => { active = false; };
    }, [customerId, shouldLoadVouchers]);
    const debtRows = orders.filter((order) => order.debtAmount > 0 || order.depositAmount > 0 || order.paidAmount > 0);
    const complaintRows = orders.filter((order) => order.status === "complaint");
    const deposits = orders.filter((order) => order.paidAmount > 0);
    const statuses = [...new Set(orders.map((order) => order.status))];
    const filteredOrders = orders.filter((order) =>
        order.orderCode.toLowerCase().includes(search.trim().toLowerCase()) &&
        (!status || order.status === status) &&
        (!dates?.[0] || !dayjs(order.orderDate).isBefore(dates[0], "day")) &&
        (!dates?.[1] || !dayjs(order.orderDate).isAfter(dates[1], "day")));

    const columns: ColumnsType<PurchaseHistoryItem> = [
        { title: "#", width: 35, render: (_, __, index) => (page - 1) * 5 + index + 1 },
        {
            title: "Mã đơn hàng",
            dataIndex: "orderCode",
            key: "orderCode",
            width: 174,
            render: (value: string, order) => <Link to={`/orders/show/${order.id}`}>{value}</Link>,
        },
        {
            title: "Ngày đặt",
            dataIndex: "orderDate",
            key: "orderDate",
            width: 120,
            render: (value: string) => <Text>{formatDateTime(value)}</Text>,
        },
        {
            title: "Trạng thái",
            dataIndex: "status",
            key: "status",
            width: 114,
            render: (value: string) => getStatusTag(value),
        },
        {
            title: "Tổng tiền",
            dataIndex: "totalAmount",
            key: "totalAmount",
            align: "right",
            width: 118,
            render: (_value: number, order) => order.isExchangeRateLocked ? (
                <Space direction="vertical" size={0} align="end">
                    <Text strong>{formatVnd(order.totalAmount)}</Text>
                    <Text type="secondary">{formatCny(order.totalCny)}</Text>
                </Space>
            ) : (
                <Space direction="vertical" size={0} align="end">
                    <Text>{formatCny(order.totalCny)}</Text>
                    <Text type="secondary">Chưa chốt tỷ giá</Text>
                </Space>
            ),
        },
        {
            title: "Thao tác",
            key: "actions",
            align: "center",
            width: 70,
            render: (_, order) => (
                <Dropdown
                    trigger={["click"]}
                    menu={{
                        items: [{ key: "view", label: "Xem chi tiết" }],
                        onClick: () => navigate(`/orders/show/${order.id}`),
                    }}
                >
                    <Button aria-label="Thao tác đơn hàng" icon={<MoreOutlined />} size="small" type="text" />
                </Dropdown>
            ),
        },
    ];

    const debtColumns: ColumnsType<PurchaseHistoryItem> = [
        { title: "Mã đơn", dataIndex: "orderCode", key: "orderCode", render: (value: string, order) => <Link to={`/orders/show/${order.id}`}>{value}</Link> },
        { title: "Ngày phát sinh", dataIndex: "orderDate", key: "orderDate", render: (value: string) => formatDate(value) },
        { title: "Giá trị", dataIndex: "depositAmount", key: "depositAmount", align: "right", render: (value: number) => formatVnd(value) },
        { title: "Đã thanh toán", dataIndex: "paidAmount", key: "paidAmount", align: "right", render: (value: number) => formatVnd(value) },
        { title: "Còn nợ", dataIndex: "debtAmount", key: "debtAmount", align: "right", render: (value: number) => <Text type={value > 0 ? "danger" : "secondary"}>{formatVnd(value)}</Text> },
        { title: "Trạng thái", dataIndex: "depositStatus", key: "depositStatus", render: (value?: string | null) => <Tag>{safeText(value, "Chưa có")}</Tag> },
    ];

    return (
        <Card id="customer-history" className="customer-history-card">
            <Tabs
                className="customer-tabs"
                activeKey={activeTab}
                onChange={onTabChange}
                items={[
                    {
                        key: "orders",
                        label: <><ShoppingOutlined /> Lịch sử mua hàng</>,
                        children: (
                            <>
                                <div className="customer-order-filters">
                                    <Input aria-label="Tìm mã đơn hàng" prefix={<SearchOutlined />} placeholder="Tìm mã đơn hàng…" allowClear value={search} onChange={(event) => { setSearch(event.target.value); setPage(1); }} />
                                    <Select aria-label="Lọc trạng thái đơn" placeholder="Tất cả trạng thái" allowClear value={status} options={statuses.map((value) => ({ value, label: orderStatusMeta[value]?.label ?? value }))} onChange={(value) => { setStatus(value); setPage(1); }} />
                                    <DatePicker.RangePicker format="DD/MM/YYYY" value={dates} placeholder={["Từ ngày", "Đến ngày"]} onChange={(value) => { setDates(value); setPage(1); }} />
                                </div>
                                <Table<PurchaseHistoryItem>
                                    size="small"
                                    columns={columns}
                                    dataSource={filteredOrders}
                                    pagination={{ current: page, pageSize: 5, size: "small", onChange: setPage, showSizeChanger: false, showTotal: (total, range) => `${range[0]}–${range[1]} / ${total} đơn` }}
                                    rowKey="id"
                                    locale={{ emptyText: <EmptyData description="Khách hàng chưa có đơn hàng" /> }}
                                    scroll={{ x: 630 }}
                                />
                                <div className="customer-table-footer">
                                    <Button type="link" onClick={() => navigate("/orders")}>Xem tất cả đơn hàng</Button>
                                </div>
                            </>
                        ),
                    },
                    {
                        key: "payments",
                        label: <><WalletOutlined /> Giao dịch & Thanh toán</>,
                        children: canReadVouchers ? <CustomerVoucherHistory vouchers={vouchers} error={voucherError} /> : deposits.length ? <Table<PurchaseHistoryItem> size="small" rowKey="id" scroll={{ x: 510 }} dataSource={deposits}
                            pagination={{ pageSize: 5, hideOnSinglePage: true }} columns={[
                                debtColumns[0],
                                { title: "Ngày thanh toán cọc", dataIndex: "paidAt", render: (value?: string) => formatDateTime(value) },
                                { title: "Đã thanh toán cọc", dataIndex: "paidAmount", align: "right", render: (value: number) => formatVnd(value) },
                                debtColumns[5],
                            ]} /> : <EmptyData description="Chưa có dữ liệu thanh toán cọc" />,
                    },
                    {
                        key: "debt",
                        label: <><FileTextOutlined /> Công nợ</>,
                        children: <>
                            {canReadPolicy && <a className="customer-policy-link" href="#payment-policy">Xem hạn mức trả sau và chính sách COD</a>}
                            {debtRows.length ? (
                            <Table<PurchaseHistoryItem>
                                size="small"
                                columns={debtColumns}
                                dataSource={debtRows}
                                pagination={false}
                                rowKey="id"
                                scroll={{ x: 780 }}
                            />
                            ) : <EmptyData description="Không có khoản cọc phải theo dõi" />}
                            {canReadVouchers && !!vouchers?.some((voucher) => voucher.voucher_type !== "deposit" && voucher.remaining_amount > 0 && voucher.status !== "cancelled") && <>
                                <Title level={5}>Phiếu còn phải thu</Title>
                                <Table<PaymentVoucher> size="small" rowKey="id" scroll={{ x: 480 }} pagination={{ pageSize: 5, hideOnSinglePage: true }}
                                    dataSource={vouchers.filter((voucher) => voucher.voucher_type !== "deposit" && voucher.remaining_amount > 0 && voucher.status !== "cancelled")}
                                    columns={[
                                        { title: "Mã phiếu", render: (_, voucher) => <Link to={`/payment-vouchers/${voucher.id}`}>{voucher.voucher_code}</Link> },
                                        { title: "Ngày lập", dataIndex: "created_at", render: (value: string) => formatDate(value) },
                                        { title: "Còn phải thu", dataIndex: "remaining_amount", align: "right", render: (value: number) => formatVnd(value) },
                                    ]} />
                            </>}
                        </>,
                    },
                    {
                        key: "complaints",
                        label: `Khiếu nại (${complaintRows.length})`,
                        children: complaintRows.length ? (
                            <Table<PurchaseHistoryItem>
                                size="small"
                                columns={columns.slice(1, 4)}
                                dataSource={complaintRows}
                                pagination={false}
                                rowKey="id"
                                scroll={{ x: 680 }}
                            />
                        ) : <EmptyData description="Chưa có khiếu nại" />,
                    },
                ]}
            />
        </Card>
    );
};

const DeliveryCoverageCard = ({ defaultAddress }: { defaultAddress?: CustomerAddress }) => (
    <Card className="customer-section-card customer-delivery-card" title={<><EnvironmentOutlined />Phạm vi giao hàng</>}>
        <dl className="customer-coverage-fields">
            <div><dt>Địa chỉ giao mặc định</dt><dd>{safeText(defaultAddress?.full_address)}</dd></div>
            <div><dt>Khu vực giao thường xuyên</dt><dd>{EMPTY_VALUE}</dd></div>
            <div><dt>Số lần giao thành công</dt><dd>{EMPTY_VALUE}</dd></div>
            <div><dt>Lần giao gần nhất</dt><dd>{EMPTY_VALUE}</dd></div>
        </dl>
    </Card>
);

const ActivityCard = ({ orders, vipHistory, onViewOrders }: {
    orders: PurchaseHistoryItem[]; vipHistory: ICustomer["vipHistories"]; onViewOrders: () => void;
}) => {
    const [expanded, setExpanded] = useState(false);
    const recent = [
        ...orders.map((order) => ({ key: `order-${order.id}`, date: order.orderDate, icon: <ShoppingOutlined />,
            type: "Đơn hàng", reference: order.orderCode, to: `/orders/show/${order.id}`, title: order.orderCode })),
        ...(vipHistory ?? []).map((entry) => ({ key: `vip-${entry.id}`, date: entry.created_at, icon: <CrownOutlined />,
            type: "Điều chỉnh VIP", reference: entry.toTier?.name ?? EMPTY_VALUE, to: null, title: entry.reason })),
    ].sort((a, b) => Date.parse(b.date) - Date.parse(a.date));

    return (
        <Card className="customer-section-card customer-activity-card" title={<><ClockCircleOutlined />Hoạt động gần đây</>}
            extra={recent.length > 4 && <Button type="link" size="small" aria-expanded={expanded} aria-controls="customer-activity-list"
                onClick={() => setExpanded((previous) => !previous)}>{expanded ? "Thu gọn" : "Xem tất cả"}</Button>}>
            {recent.length ? (
                <ul className="customer-activity-list" id="customer-activity-list">
                    {(expanded ? recent : recent.slice(0, 4)).map((item) => (
                        <li key={item.key}>
                            <span className="customer-timeline__dot" aria-hidden="true">{item.icon}</span>
                            <div className="customer-activity-list__body">
                                <span className="customer-activity-list__type">{item.type}</span>
                                {item.to ? <Link className="customer-activity-list__reference" title={item.title} to={item.to}>{item.reference}</Link>
                                    : <span className="customer-activity-list__reference" title={item.title}>{item.reference}</span>}
                                <div className="customer-muted customer-small-text">{formatDateTime(item.date)}</div>
                            </div>
                        </li>
                    ))}
                </ul>
            ) : <EmptyData description="Chưa có hoạt động từ dữ liệu hiện có" />}
            {orders.length > 0 && <Button type="link" onClick={onViewOrders}>Xem lịch sử mua hàng</Button>}
        </Card>
    );
};

const AdditionalInfoCard = ({ addresses }: { addresses: CustomerAddress[] }) => {
    const { sm } = Grid.useBreakpoint();
    const items = [
                {
                    key: "personal",
                    label: "Thông tin cá nhân",
                    children: (
                        <div className="customer-additional-grid">
                            <SimpleRow label="Ngày sinh" value={EMPTY_VALUE} />
                            <SimpleRow label="Giới tính" value={EMPTY_VALUE} />
                            <SimpleRow label="CMND/CCCD" value={EMPTY_VALUE} />
                            <SimpleRow label="Mã số thuế" value={EMPTY_VALUE} />
                        </div>
                    ),
                },
                { key: "addresses", label: "Địa chỉ khác", children: addresses.length ? addresses.map((address) =>
                    <SimpleRow key={address.id} label={address.label || address.receiver_name} value={address.full_address} />
                ) : <EmptyData description="Chưa có dữ liệu địa chỉ khác" /> },
                { key: "banks", label: "Tài khoản ngân hàng", children: <EmptyData description="Chưa có dữ liệu tài khoản ngân hàng" /> },
                { key: "files", label: "Tài liệu đính kèm", children: <EmptyData description="Chưa có tài liệu đính kèm" /> },
    ];
    return <Card className="customer-section-card customer-additional-card" title={<><FileTextOutlined />Thông tin bổ sung</>}>
        {sm ? <Tabs className="customer-tabs customer-tabs--compact" tabBarGutter={16} size="small" items={items} />
            : <Collapse accordion size="small" defaultActiveKey="personal" items={items} />}
    </Card>;
};

const CustomerInfoCard = ({ customer }: { customer: ICustomer }) => {
    const statusMeta = customerStatusMeta[customer.status] ?? { color: "default", label: safeText(customer.status) };

    return (
        <Card className="customer-side-card" title={<><CrownOutlined />Thông tin VIP</>}>
            <SimpleRow label="Hạng VIP" value={customer.vipTier?.name || customer.vip_group ? <Tag color="purple">{customer.vipTier?.name ?? customer.vip_group}</Tag> : EMPTY_VALUE} />
            <SimpleRow label="Chi tiêu VIP hợp lệ" value={formatVnd(Number(customer.vip_qualified_spend_vnd ?? 0))} />
            <SimpleRow label="Tiến độ hạng tiếp theo" value={customer.next_vip_tier_name ? `${customer.vip_progress_percent ?? 0}% đến ${customer.next_vip_tier_name}` : "Hạng cao nhất"} />
            <SimpleRow label="Cọc cơ bản" value={customer.vipTier?.deposit_policy_enabled && customer.vipTier.base_deposit_percent != null ? `${customer.vipTier.base_deposit_percent}%` : "Chưa kích hoạt"} />
            <SimpleRow label="Hạn mức ứng vốn" value={customer.vipTier?.credit_limit_vnd != null ? formatVnd(customer.vipTier.credit_limit_vnd) : EMPTY_VALUE} />
            <SimpleRow label="Hạn mức còn lại" value={EMPTY_VALUE} />
            <SimpleRow label="Số dư tài khoản" value={EMPTY_VALUE} />
            <SimpleRow label="Điểm tích lũy" value={EMPTY_VALUE} />
            <SimpleRow label="Trạng thái" value={<Tag color={statusMeta.color}>{statusMeta.label}</Tag>} />
            {customer.vipHistories?.slice(0, 3).map((entry) => <SimpleRow key={entry.id} label={entry.change_type === "manual" ? "Điều chỉnh thủ công" : "Tự động nâng hạng"} value={`${entry.toTier?.name ?? "—"}: ${entry.reason}`} />)}
        </Card>
    );
};

const InternalNoteCard = ({ note, onEdit }: { note?: string | null; onEdit?: () => void }) => (
    <Card className="customer-side-card customer-internal-note" title={<><StarFilled />Ghi chú nội bộ</>}
        extra={onEdit && <Button size="small" type="link" icon={<EditOutlined />} onClick={onEdit}>Chỉnh sửa</Button>}>
        {note?.trim() ? <div className="customer-note-box">{note}</div> : <EmptyData description="Chưa có ghi chú" />}
    </Card>
);

const QuickStatsCard = ({ orders, summary }: { orders: PurchaseHistoryItem[]; summary: CustomerSummary }) => {
    const groups = [
        { label: "Đang xử lý / vận chuyển", color: "#1769f5", statuses: ["deposited", "purchasing", "awaiting_tracking", "waiting_cn_warehouse", "receiving", "shipped"] },
        { label: "Chờ xử lý", color: "#e39b07", statuses: ["draft", "pending", "awaiting_deposit"] },
        { label: "Hoàn thành", color: "#14a85a", statuses: ["completed", "delivered"] },
        { label: "Đã hủy", color: "#e53e55", statuses: ["cancelled"] },
    ].map((group) => ({ ...group, count: orders.filter((order) => group.statuses.includes(order.status)).length }));
    const other = orders.length - groups.reduce((sum, group) => sum + group.count, 0);
    const segments = other ? [...groups, { label: "Khác", count: other, color: "#8496b3" }] : groups;
    let offset = 0;
    const stops = segments.filter((item) => item.count > 0).map((item) => {
        const start = offset;
        offset += item.count;
        return `${item.color} ${start / orders.length * 100}% ${offset / orders.length * 100}%`;
    });
    return <Card className="customer-side-card" title={<><RiseOutlined />Thống kê nhanh</>}>
        {orders.length && orders.length === summary.totalOrders ? <div className="customer-order-chart">
            <div className="customer-order-donut" aria-hidden="true" style={{ background: `conic-gradient(${stops.join(", ")})` }}><div><strong>{orders.length}</strong><small>Đơn hàng</small></div></div>
            <ul>{segments.map((item) => <li key={item.label}><span style={{ backgroundColor: item.color }} /><span>{item.label}</span><strong>{item.count} ({Math.round(item.count / orders.length * 100)}%)</strong></li>)}</ul>
        </div> : <EmptyData description="Chưa đủ dữ liệu đơn hàng để thống kê" />}
        <SimpleRow label="Đơn hàng trung bình" value={orders.length > 0 && orders.every((order) => order.isExchangeRateLocked) ? formatVnd(summary.averageOrderValue) : EMPTY_VALUE} />
        <SimpleRow label="Lần mua cuối" value={formatDate(summary.lastPurchaseDate)} />
    </Card>;
};

export const CustomerShow = () => {
    const location = useLocation();
    const [activeTab, setActiveTab] = useState("orders");
    const [editingCustomerId, setEditingCustomerId] = useState<string | null>(null);
    const { query } = useShow<ICustomer>({ resource: "customers" });
    const { data: identity } = useGetIdentity<User>();
    const canManageVip = hasPermission(identity, "customer_vip.manage");
    const canReadVouchers = hasPermission(identity, "payment_vouchers.read");
    const canReadPolicy = hasPermission(identity, "payment_collection.manage_credit");
    const [addressBook, setAddressBook] = useState<{ customerId: string; addresses: CustomerAddress[] }>();
    const [vipModalOpen, setVipModalOpen] = useState(false);
    const [vipTiers, setVipTiers] = useState<Array<{ id: string; name: string }>>([]);
    const [selectedVipTier, setSelectedVipTier] = useState<string>();
    const [vipReason, setVipReason] = useState("");
    const [vipSaving, setVipSaving] = useState(false);
    const [messageApi, contextHolder] = message.useMessage();
    const { data, isLoading, isError } = query;
    const customer = data?.data;
    const customerId = customer?.id;
    useEffect(() => {
        if (!customerId || !canReadVouchers) return;
        let active = true;
        void fetchCustomerAddresses(customerId).then((addresses) => {
            if (active) setAddressBook({ customerId, addresses });
        }).catch(() => { if (active) setAddressBook({ customerId, addresses: [] }); });
        return () => { active = false; };
    }, [customerId, canReadVouchers]);
    const addresses = canReadVouchers && addressBook?.customerId === customerId ? addressBook?.addresses ?? [] : [];
    const defaultAddress = addresses.find((address) => address.is_default);
    const orders = useMemo(() => mapOrders(customer?.orders), [customer?.orders]);
    const summary = useMemo(() => buildSummary(customer), [customer]);
    const lifetimeValue = orders.length === summary.totalOrders && orders.every((order) => order.isExchangeRateLocked)
        ? formatVnd(summary.totalSpent) : "Chưa có dữ liệu";
    const lockedOrders = orders.filter((order) => order.isExchangeRateLocked).length;
    const successRate = orders.length > 0 && orders.length === summary.totalOrders
        ? `${Math.round(summary.successfulOrders / orders.length * 100)}%` : EMPTY_VALUE;
    const showHistoryTab = (tab: string) => {
        setActiveTab(tab);
        document.getElementById("customer-history")?.scrollIntoView({ block: "nearest" });
    };
    useEffect(() => {
        if (!vipModalOpen) return;
        syncGraphqlAuthToken();
        void client.request<{ vipTiers: Array<{ id: string; name: string; is_active: boolean }> }>(`query VipTierOptions { vipTiers { id name is_active } }`)
            .then((result) => setVipTiers(result.vipTiers.filter((tier) => tier.is_active)))
            .catch(() => messageApi.error("Không thể tải danh sách hạng VIP."));
    }, [messageApi, vipModalOpen]);
    const submitVipAdjustment = async () => {
        if (!customer || !selectedVipTier || !vipReason.trim()) { messageApi.error("Chọn hạng và nhập lý do điều chỉnh."); return; }
        setVipSaving(true); syncGraphqlAuthToken();
        try {
            await client.request(`mutation AdjustVip($customer_id: ID!, $vip_tier_id: ID!, $reason: String!) { adjustCustomerVip(customer_id: $customer_id, vip_tier_id: $vip_tier_id, reason: $reason) { id vip_group } }`, { customer_id: customer.id, vip_tier_id: selectedVipTier, reason: vipReason.trim() });
            await query.refetch(); setVipModalOpen(false); setVipReason(""); messageApi.success("Đã điều chỉnh VIP và lưu lịch sử.");
        } catch (error) { messageApi.error(error instanceof Error ? error.message : "Không thể điều chỉnh VIP."); }
        finally { setVipSaving(false); }
    };

    if (!isLoading && (isError || !customer)) {
        return <div className="customer-detail-page admin-detail"><EmptyData description="Không tìm thấy khách hàng" /><Link to="/customers">Quay lại danh sách khách hàng</Link></div>;
    }

    return (
        <>
            {contextHolder}
            {customer ? (
                <div className="customer-detail-page admin-detail">
                    <div className="customer-detail-header">
                        <div>
                            <Breadcrumb
                                items={[
                                    { title: <Link to="/customers">Khách hàng</Link> },
                                    { title: "Chi tiết khách hàng" },
                                    { title: safeText(customer.name) },
                                ]}
                            />
                            <div className="customer-heading">
                                <span className="customer-heading__icon"><IdcardOutlined /></span>
                                <div>
                                    <Title level={2} className="customer-detail-title">Chi tiết khách hàng</Title>
                                    <p>Quản lý thông tin, lịch sử mua hàng và chính sách thanh toán của khách hàng.</p>
                                </div>
                            </div>
                        </div>
                        <Space wrap className="customer-detail-actions">
                            <Button icon={<EditOutlined />} onClick={() => setEditingCustomerId(customer.id)}>
                                Chỉnh sửa
                            </Button>
                            {canManageVip ? <Button icon={<CrownOutlined />} onClick={() => setVipModalOpen(true)}>Điều chỉnh VIP</Button> : null}
                            <Button
                                disabled={!customer.email}
                                href={customer.email ? `mailto:${customer.email}` : undefined}
                                icon={<MailOutlined />}
                                type="primary"
                            >
                                Liên hệ khách hàng
                            </Button>
                            <Dropdown
                                trigger={["click"]}
                                menu={{
                                    items: [
                                        {
                                            key: "edit",
                                            icon: <EditOutlined />,
                                            label: "Chỉnh sửa",
                                            onClick: () => setEditingCustomerId(customer.id),
                                        },
                                        {
                                            key: "email",
                                            icon: <MailOutlined />,
                                            label: "Gửi email",
                                            disabled: !customer.email,
                                            onClick: () => { if (customer.email) window.location.href = `mailto:${customer.email}`; },
                                        },
                                    ],
                                }}
                            >
                                <Button aria-label="Thao tác khác" icon={<MoreOutlined />} />
                            </Dropdown>
                        </Space>
                    </div>

                    <div className="customer-detail-grid">
                        <aside className="customer-detail-left">
                            <CustomerProfileCard customer={customer} lifetimeValue={lifetimeValue} defaultAddress={defaultAddress} />
                        </aside>

                        <main className="customer-detail-main">
                            <Card className="customer-section-card" title="Tổng quan khách hàng">
                                <div className="detail-metrics customer-overview-metrics">
                                    <DetailMetric icon={<ShoppingOutlined />} label="Tổng đơn hàng" value={summary.totalOrders} />
                                    <DetailMetric icon={<WalletOutlined />} label="Tổng chi tiêu" value={lockedOrders ? formatVnd(summary.totalSpent) : lifetimeValue}
                                        caption={lockedOrders > 0 && lockedOrders < summary.totalOrders ? "Đơn đã chốt tỷ giá" : undefined} tone="purple" />
                                    <DetailMetric icon={<FileTextOutlined />} label="Cọc còn phải thu" value={formatVnd(summary.totalDebt)} tone={summary.totalDebt > 0 ? "red" : "green"} />
                                    <DetailMetric icon={<SafetyCertificateOutlined />} label="Tỷ lệ đơn thành công" value={successRate} tone="green" />
                                </div>
                            </Card>
                            <OrderHistoryCard key={customer.id} customerId={customer.id} orders={orders} activeTab={activeTab} onTabChange={setActiveTab}
                                canReadVouchers={canReadVouchers} canReadPolicy={canReadPolicy} />
                        </main>

                        <aside className="customer-detail-right">
                            <CustomerInfoCard customer={customer} />
                            <QuickStatsCard orders={orders} summary={summary} />
                            <CustomerDebtCard summary={summary} onOpen={() => showHistoryTab("debt")} />
                        </aside>
                        <div className={`customer-detail-below${canReadPolicy ? "" : " customer-detail-below--no-policy"}`}>
                            {canReadPolicy && <CustomerPaymentPolicy
                                key={customer.id} customerId={customer.id} scrollToPolicy={location.hash === "#payment-policy"} />}
                            <DeliveryCoverageCard defaultAddress={defaultAddress} />
                            <AdditionalInfoCard addresses={addresses.filter((address) => !address.is_default)} />
                            <InternalNoteCard note={customer.note}
                                onEdit={hasPermission(identity, "customers.update") ? () => setEditingCustomerId(customer.id) : undefined} />
                            <ActivityCard key={customer.id} orders={orders} vipHistory={customer.vipHistories} onViewOrders={() => showHistoryTab("orders")} />
                        </div>
                    </div>
                </div>
            ) : <div className="admin-detail"><Skeleton active paragraph={{ rows: 12 }} /></div>}

            <CustomerFormModal
                customerId={editingCustomerId ?? undefined}
                mode="edit"
                onClose={() => setEditingCustomerId(null)}
                onCompleted={async () => {
                    await query.refetch();
                }}
                open={Boolean(editingCustomerId)}
            />
            <Modal open={vipModalOpen} onCancel={() => setVipModalOpen(false)} onOk={() => void submitVipAdjustment()} confirmLoading={vipSaving} title="Điều chỉnh hạng VIP" okText="Lưu điều chỉnh">
                <Space direction="vertical" style={{ width: "100%" }}>
                    <Select style={{ width: "100%" }} placeholder="Chọn hạng VIP" value={selectedVipTier} onChange={setSelectedVipTier} options={vipTiers.map((tier) => ({ value: tier.id, label: tier.name }))} />
                    <Input.TextArea rows={4} value={vipReason} onChange={(event) => setVipReason(event.target.value)} placeholder="Lý do bắt buộc để kiểm toán" />
                </Space>
            </Modal>
        </>
    );
};
