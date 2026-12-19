import { formatVietnamDate, formatVietnamDateTime } from "../../../../config/vietnam-time.mjs";
import { consignmentOrdersPath } from '../orders/orderPaths';
import { useEffect, useMemo, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { useGetIdentity } from "@refinedev/core";
import type { User } from "../../shared/types";
import { hasPermission } from "../../shared/auth/permissions";
import type { ReactNode } from "react";
import dayjs from "dayjs";
import { Link, useNavigate, useParams } from "react-router";
import { Descriptions, Alert, Breadcrumb, Button, Card, DatePicker, Empty, Form, Input, InputNumber, Modal, Radio, Skeleton, Space, Table, Tag, Typography, message } from "antd";
import { ArrowLeftOutlined, BankOutlined, CalendarOutlined, CheckCircleOutlined, CloseOutlined, CloseCircleOutlined, DollarOutlined, FileTextOutlined, InfoCircleOutlined, PrinterOutlined, SafetyCertificateOutlined, SendOutlined, UserOutlined } from "@ant-design/icons";
import type { ColumnsType } from "antd/es/table";
import { cancelPaymentVoucher, confirmPaymentTransaction, fetchPaymentVoucher, getPaymentErrorMessage } from "./api";
import { PaymentCollectionPanel } from "./PaymentCollectionPanel";
import { FinancialPositionCard } from './FinancialPositionCard';
import { getVoucherTypeLabel } from "./voucherTypeLabels";
import { completeReceipt, pendingReceipt, readReceipt, receiptIntent } from "./manualReceiptIntent";
import type { PaymentTransaction, PaymentVoucher, PaymentVoucherRelatedOrder } from "./types";
import "./payment-vouchers.css";

const { Text, Title } = Typography;
const EMPTY_VALUE = "-";

const money = (value?: number | null) => Number(value ?? 0).toLocaleString("vi-VN") + " đ";

const statusLabels: Record<string, { text: string; tone: "warning" | "info" | "success" | "danger" | "neutral" }> = {
  waiting_payment: { text: "Chờ thanh toán", tone: "warning" },
  partial_paid: { text: "Thanh toán một phần", tone: "info" },
  paid: { text: "Đã thanh toán", tone: "success" },
  cancelled: { text: "Đã hủy", tone: "danger" },
};

type VoucherPackage = PaymentVoucher["packages"][number];
type DetailRow = {
  label: string;
  value?: ReactNode;
  full?: boolean;
};

const customsTaxTypes = ["import_duty", "import_vat"];

const formatDateTime = (value?: string | null) => formatVietnamDateTime(value, EMPTY_VALUE);
const formatDate = (value?: string | null) => formatVietnamDate(value, EMPTY_VALUE);
const formatPercent = (value?: number | null) => (value === null || value === undefined ? undefined : Number(value).toLocaleString("vi-VN", { maximumFractionDigits: 2 }) + "%");

const paymentMethodLabel = (value?: string | null) => {
  if (value === "cash") return "Tiền mặt";
  if (value === "bank_transfer") return "Chuyển khoản";
  if (value === "ghn_cod_qa") return "Thu hộ GHN · QA";
  if (value === "mixed") return "Kết hợp";
  return value || EMPTY_VALUE;
};

const isOrderDepositVoucher = (voucher: PaymentVoucher) => ['deposit', 'shipping_deposit'].includes(voucher.voucher_type);
const itemTotal = (voucher: PaymentVoucher, itemType: string) => voucher.items
  .filter((item) => item.item_type === itemType)
  .reduce((sum, item) => sum + Number(item.amount ?? 0), 0);

const renderValue = (value?: ReactNode) => {
  if (value === null || value === undefined || value === "") return EMPTY_VALUE;
  return value;
};
const paymentAccountLabel = (bankName?: string | null, accountNumber?: string | null, accountHolder?: string | null) => {
  if (bankName && accountNumber && accountHolder) {
    return `${bankName} (${accountNumber}) - ${accountHolder}`;
  }
  return EMPTY_VALUE;
};
const getPaymentAccount = (voucher: PaymentVoucher) => {
  return paymentAccountLabel(voucher.paymentAccount?.bank_name, voucher.paymentAccount?.account_number, voucher.paymentAccount?.account_holder);
};

const StatusBadge = ({ status }: { status: string }) => {
  const config = statusLabels[status] ?? { text: status || "Khác", tone: "neutral" as const };


  return (
    <span className={`payment-vouchers__status payment-vouchers__status--${config.tone}`}>
      <span className="payment-vouchers__status-dot" aria-hidden="true" />
      {config.text}
    </span>
  );
};

const DetailCard = ({ title, children, className }: { title: string; children: ReactNode; className?: string }) => (
  <Card className={`payment-vouchers__card payment-vouchers-show__card${className ? ` ${className}` : ""}`}>
    <Title level={3} className="payment-vouchers-show__card-title">{title}</Title>
    {children}
  </Card>
);

const DetailRows = ({ rows }: { rows: DetailRow[] }) => (
  <dl className="payment-vouchers-show__detail-list">
    {rows.map((row) => (
      <div className={`payment-vouchers-show__detail-row${row.full ? " payment-vouchers-show__detail-row--full" : ""}`} key={row.label}>
        <dt>{row.label}</dt>
        <dd>{renderValue(row.value)}</dd>
      </div>
    ))}
  </dl>
);

const SummaryLine = ({ label, value, danger, strong }: { label: string; value: ReactNode; danger?: boolean; strong?: boolean }) => (
  <div className={`payment-vouchers-show__summary-line${strong ? " payment-vouchers-show__summary-line--total" : ""}${danger ? " payment-vouchers-show__summary-line--danger" : ""}`}>
    <span>{label}</span>
    <strong>{value}</strong>
  </div>
);

const PaymentConfirmMethodOption = ({ selected, icon, title, description, tone, onClick, disabled }: { disabled?: boolean; selected: boolean; icon: ReactNode; title: string; description: string; tone: "blue" | "green"; onClick: () => void }) => (
  <button
    type="button"
    className={"payment-vouchers-show__pay-method payment-vouchers-show__pay-method--" + tone + (selected ? " payment-vouchers-show__pay-method--selected" : "")}
    onClick={onClick}
    disabled={disabled}
  >
    <span className="payment-vouchers-show__pay-method-icon">{icon}</span>
    <span className="payment-vouchers-show__pay-method-copy">
      <Text strong>{title}</Text>
      <Text type="secondary">{description}</Text>
    </span>
    <span className="payment-vouchers-show__pay-method-radio" aria-hidden="true">
      {selected ? <CheckCircleOutlined /> : null}
    </span>
  </button>
);

const PageLoading = () => (
  <div className="payment-vouchers-show">
    <Card className="payment-vouchers__card payment-vouchers-show__card">
      <Skeleton active paragraph={{ rows: 3 }} />
    </Card>
    <div className="payment-vouchers-show__top-grid">
      {Array.from({ length: 3 }).map((_, index) => (
        <Card className="payment-vouchers__card payment-vouchers-show__card" key={index}>
          <Skeleton active paragraph={{ rows: 5 }} />
        </Card>
      ))}
    </div>
  </div>
);

const VoucherHeader = ({ voucher, isDeposit, canPay, canCancel, onBack, onConfirmPayment, onCancelVoucher }: {
  voucher: PaymentVoucher;
  isDeposit: boolean;
  canPay: boolean;
  canCancel: boolean;
  onBack: () => void;
  onConfirmPayment: () => void;
  onCancelVoucher: () => void;
}) => {
  const title = isDeposit ? "Chi tiết phiếu đặt cọc" : "Chi tiết phiếu thanh toán";
  const breadcrumbTitle = isDeposit ? `Phiếu đặt cọc ${voucher.voucher_code}` : `Chi tiết phiếu thanh toán ${voucher.voucher_code}`;

  return (
    <div className="payment-vouchers-show__header">
      <div className="payment-vouchers-show__heading">
        <Breadcrumb
          className="payment-vouchers-show__breadcrumb"
          items={[
            { title: <Link to="/payment-vouchers">Phiếu thanh toán</Link> },
            { title: breadcrumbTitle },
          ]}
        />
        <Title level={1} className="payment-vouchers-show__title">{title}</Title>
        <StatusBadge status={voucher.status} />
      </div>

      <Space wrap className="payment-vouchers-show__actions">
        <Button icon={<ArrowLeftOutlined />} onClick={onBack}>Quay lại</Button>
        {canPay ? <Button type="primary" icon={<CheckCircleOutlined />} onClick={onConfirmPayment}>Xác nhận thanh toán</Button> : null}
        {canPay ? <Button icon={<SendOutlined />}>Gửi phiếu</Button> : null}
        <Button icon={<PrinterOutlined />} onClick={() => window.print()}>In phiếu</Button>
        {canCancel ? <Button danger icon={<CloseCircleOutlined />} onClick={onCancelVoucher}>Hủy phiếu</Button> : null}
      </Space>
    </div>
  );
};

const VoucherInfoCard = ({ voucher, isDeposit }: { voucher: PaymentVoucher; isDeposit: boolean }) => {
  const hasBankSnapshot = Boolean(voucher.transfer_content || voucher.bank_name_snapshot || voucher.bank_account_number_snapshot || voucher.bank_account_holder_snapshot);
  const confirmedTransaction = voucher.transactions.find((transaction) => transaction.status === "confirmed" && transaction.received_at);

  return (
    <DetailCard title="Thông tin phiếu thanh toán">
      <DetailRows
        rows={[
          { label: "Mã phiếu", value: <span className="payment-vouchers__code">{voucher.voucher_code}</span> },
          { label: "Ngày tạo", value: formatDateTime(voucher.created_at) },
          { label: "Ngày thanh toán", value: formatDateTime(confirmedTransaction?.received_at) },
          { label: "Loại phiếu", value: getVoucherTypeLabel(voucher.voucher_type) },
          ...(voucher.deliveryRequest?.checkout_method === "cod" ? [
            { label: "Phương án thu tiền", value: "COD khi giao tận nơi" },
            { label: "Thanh toán bổ sung dự kiến", value: paymentMethodLabel(voucher.payment_method_expected) },
          ] : [{ label: "Phương thức thanh toán", value: paymentMethodLabel(voucher.payment_method_expected) }]),
          { label: "Kho hàng", value: isDeposit ? undefined : voucher.warehouse?.name },
          { label: "Tài khoản nhận", value: hasBankSnapshot ? voucher.bank_account_number_snapshot : undefined },
          { label: "Ngân hàng / Đơn vị nhận", value: hasBankSnapshot ? [voucher.bank_name_snapshot, voucher.bank_account_holder_snapshot].filter(Boolean).join(" - ") : undefined, full: true },
          { label: "Nội dung trên chứng từ gốc (lịch sử)", value: voucher.transfer_content, full: true },
        ]}
      />
    </DetailCard>
  );
};

const CustomerInfoCard = ({ voucher }: { voucher: PaymentVoucher }) => (
  <DetailCard title="Thông tin khách hàng">
    <DetailRows
      rows={[
        { label: "Khách hàng", value: <Link to={`/customers/show/${voucher.customer.id}`}>{voucher.customer.name}</Link> },
        { label: "Mã khách hàng", value: voucher.customer.code },
        { label: "Số điện thoại", value: voucher.customer.phone },
        { label: "Email", value: voucher.customer.email },
        { label: "Địa chỉ", value: voucher.deliveryRequest?.address?.full_address ?? voucher.customer.address, full: true },
      ]}
    />
  </DetailCard>
);

const DepositSummaryCard = ({ voucher }: { voucher: PaymentVoucher }) => {
  const orderTotalAmount = voucher.base_amount_vnd ?? voucher.order?.product_total_vnd ?? undefined;
  const requiredDepositAmount = voucher.total_amount;
  const paidAmount = voucher.paid_amount;
  const voucherRemainingAmount = voucher.remaining_amount ?? Math.max(requiredDepositAmount - paidAmount, 0);
  const remainingOrderAmount = orderTotalAmount === undefined ? undefined : Math.max(orderTotalAmount - requiredDepositAmount, 0);

  return (
    <DetailCard title="Tổng quan đặt cọc" className="payment-vouchers-show__summary-card">
      <div className="payment-vouchers-show__summary-list">
        {orderTotalAmount !== undefined ? <SummaryLine label="Tổng giá trị đơn hàng" value={money(orderTotalAmount)} /> : null}
        {voucher.deposit_percent !== null && voucher.deposit_percent !== undefined ? <SummaryLine label="Tỷ lệ đặt cọc" value={formatPercent(voucher.deposit_percent)} /> : null}
        <SummaryLine label="Số tiền cần đặt cọc" value={money(requiredDepositAmount)} />
        <SummaryLine label="Đã thanh toán" value={money(paidAmount)} />
        <SummaryLine label="Còn phải trả cho phiếu" value={money(voucherRemainingAmount)} />
        {remainingOrderAmount !== undefined ? <SummaryLine label="Giá trị đơn hàng còn lại" value={money(remainingOrderAmount)} /> : null}
        <SummaryLine label="Tổng tiền phiếu" value={money(requiredDepositAmount)} strong />
      </div>
    </DetailCard>
  );
};

const ShipmentPaymentSummaryCard = ({ voucher }: { voucher: PaymentVoucher }) => {
  const purchaseFee = itemTotal(voucher, "purchase_fee");
  const weightShippingTotal = itemTotal(voucher, "weight_fee");
  const deliveryFeeTotal = itemTotal(voucher, "domestic_shipping");
  const chinaShippingItems = voucher.items?.filter((item) => item.item_type === "china_domestic_shipping") ?? [];
  const additionalChargeTotal = itemTotal(voucher, "surcharge");

  return (
    <DetailCard title="Tổng quan thanh toán" className="payment-vouchers-show__summary-card">
      <div className="payment-vouchers-show__summary-list">
        {(itemTotal(voucher, 'order_amount') > 0 || Number(voucher.base_amount_vnd) > 0) && <SummaryLine label="Tổng giá trị đơn hàng" value={money(voucher.base_amount_vnd)} />}
        {purchaseFee > 0 && <SummaryLine label="Phí mua hộ" value={money(purchaseFee)} />}
        {voucher.items.filter(item => item.item_type === 'vas_fee' || item.item_type === 'storage_fee').map(item => <SummaryLine key={item.id} label={item.description} value={money(Number(item.amount))} />)}
        {chinaShippingItems.map((item) => <SummaryLine key={item.id} label={item.description} value={money(Number(item.amount))} />)}
        <SummaryLine label="Phí cân nặng / vận chuyển" value={money(weightShippingTotal)} />
        <SummaryLine label="Phí vận chuyển nội địa Việt Nam" value={money(deliveryFeeTotal)} />
        <SummaryLine label="Phụ phí khác" value={money(additionalChargeTotal)} />
        <VoucherTaxRows voucher={voucher} />
        <SummaryLine label="Tổng trước khấu trừ" value={money(voucher.subtotal)} />
        <SummaryLine label="Tiền cọc được khấu trừ" value={money(voucher.deposit_applied)} danger />
        <SummaryLine label="Tiền dư áp dụng" value={money(voucher.customer_credit_applied)} danger />
        <SummaryLine label="Đã thanh toán" value={money(voucher.paid_amount)} />
        <SummaryLine label="Còn phải trả" value={money(voucher.remaining_amount)} />
        <SummaryLine label="Số tiền cần thanh toán" value={money(voucher.remaining_amount)} strong />
      </div>
    </DetailCard>
  );
};

const VoucherTaxRows = ({ voucher }: { voucher: PaymentVoucher }) => {
  const taxes = voucher.items.filter(item => customsTaxTypes.includes(item.item_type));
  if (!taxes.length) return null;
  const duty = itemTotal(voucher, "import_duty");
  const vat = itemTotal(voucher, "import_vat");
  return <>
    <SummaryLine label="Thuế nhập khẩu" value={money(duty)} />
    <SummaryLine label="VAT nhập khẩu" value={money(vat)} />
    <SummaryLine label="Tổng tiền thuế" value={money(duty + vat)} />
    <SummaryLine label="Nguồn thuế" value={[...new Set(taxes.map(item => item.customs_batch_code).filter(Boolean))].join(", ")} />
  </>;
};

const VoucherPrint = ({ voucher }: { voucher: PaymentVoucher }) => createPortal(
  <article className="payment-voucher-print">
    <h1>{isOrderDepositVoucher(voucher) ? 'Phiếu đặt cọc' : 'Phiếu thanh toán'} {voucher.voucher_code}</h1>
    <p>{voucher.customer?.name} · {formatDateTime(voucher.created_at)}</p>
    <table><thead><tr><th>Khoản thanh toán</th><th>Số tiền</th></tr></thead><tbody>
      {voucher.items.map(item => <tr key={item.id}><td>{item.description}</td><td>{money(item.amount)}</td></tr>)}
    </tbody></table>
    <div className="payment-vouchers-show__summary-list">
      <VoucherTaxRows voucher={voucher} />
      <SummaryLine label="Tổng trước khấu trừ" value={money(voucher.subtotal)} />
      <SummaryLine label="Tiền cọc được khấu trừ" value={money(voucher.deposit_applied)} />
      <SummaryLine label="Tiền dư áp dụng" value={money(voucher.customer_credit_applied)} />
      <SummaryLine label="Đã thanh toán" value={money(voucher.paid_amount)} />
      <SummaryLine label="Còn phải trả" value={money(voucher.remaining_amount)} strong />
    </div>
  </article>, document.body,
);

const DepositOrdersSection = ({ order, voucher }: { order?: PaymentVoucherRelatedOrder | null; voucher: PaymentVoucher }) => {
  const columns: ColumnsType<PaymentVoucherRelatedOrder> = [
    {
      title: "Mã đơn hàng",
      dataIndex: "order_code",
      render: (value: string, item) => <Link to={`/orders/show/${item.id}`}>{value}</Link>,
      width: 180,
    },
    { title: "Ngày tạo", dataIndex: "created_at", render: formatDate, width: 140 },
    { title: "Giá trị đơn hàng", render: (_, item) => money(voucher.base_amount_vnd ?? item.product_total_vnd), align: "right", width: 170 },
    { title: "Tỷ lệ đặt cọc", render: (_, item) => formatPercent(voucher.deposit_percent ?? item.deposit_percent) ?? EMPTY_VALUE, align: "right", width: 130 },
    { title: "Số tiền đặt cọc", render: () => money(voucher.total_amount), align: "right", width: 160 },
    { title: "Trạng thái đơn hàng", dataIndex: "status", render: (value: string) => value || EMPTY_VALUE, width: 160 },
  ];

  return (
    <DetailCard title="Đơn hàng được đặt cọc">
      <Table
        rowKey="id"
        pagination={false}
        dataSource={order ? [order] : []}
        columns={columns}
        className="payment-vouchers__table payment-vouchers-show__table"
        scroll={{ x: 920 }}
        locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có thông tin đơn hàng liên quan" /> }}
      />
    </DetailCard>
  );
};

const ShipmentItemsSection = ({ voucher, columns }: { voucher: PaymentVoucher; columns: ColumnsType<VoucherPackage> }) => (
  <DetailCard title="Danh sách vận đơn / kiện hàng">
    <Table
      rowKey="id"
      pagination={false}
      dataSource={voucher.packages}
      columns={columns}
      className="payment-vouchers__table payment-vouchers-show__table"
      scroll={{ x: 920 }}
      locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Không có kiện hàng" /> }}
      summary={() => (
        <Table.Summary.Row>
          <Table.Summary.Cell index={0} colSpan={4}><Text strong>Tổng cộng</Text></Table.Summary.Cell>
          <Table.Summary.Cell index={4} align="right"><Text strong>{money(itemTotal(voucher, "weight_fee"))}</Text></Table.Summary.Cell>
          <Table.Summary.Cell index={5} align="right"><Text strong>{money(voucher.total_amount)}</Text></Table.Summary.Cell>
        </Table.Summary.Row>
      )}
    />
  </DetailCard>
);

const PaymentHistoryCard = ({ voucher, columns, isDeposit }: { voucher: PaymentVoucher; columns: ColumnsType<PaymentTransaction>; isDeposit: boolean }) => (
  <DetailCard title="Lịch sử thanh toán">
    <Table
      rowKey="id"
      pagination={false}
      dataSource={voucher.transactions}
      columns={columns}
      className="payment-vouchers__table payment-vouchers-show__table"
      scroll={{ x: 760 }}
      locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có giao dịch thanh toán" /> }}
    />
    {voucher.status === "paid" ? (
      <Alert className="payment-vouchers-show__paid-alert" type="info" showIcon message={isDeposit ? "Phiếu đặt cọc đã được thanh toán đầy đủ." : "Phiếu thanh toán đã được thanh toán đầy đủ."} />
    ) : null}
  </DetailCard>
);

const InvoiceCard = ({ voucher }: { voucher: PaymentVoucher }) => {
  if (!voucher.invoice) {
    return (
      <DetailCard title="Thông tin hóa đơn">
        <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có hóa đơn" />
      </DetailCard>
    );
  }

  return (
    <DetailCard title="Thông tin hóa đơn">
      <div className="payment-vouchers-show__document">
        <div className="payment-vouchers-show__document-preview" aria-hidden="true">
          <FileTextOutlined />
        </div>
        <DetailRows
          rows={[
            { label: "Mã hóa đơn", value: voucher.invoice.invoice_code },
            { label: "Ngày phát hành", value: formatDateTime(voucher.invoice.issued_at) },
            { label: "Tổng tiền", value: money(voucher.invoice.total_amount) },
            { label: "Trạng thái", value: voucher.invoice.status },
          ]}
        />
      </div>
    </DetailCard>
  );
};

const NotesCard = ({ voucher }: { voucher: PaymentVoucher }) => (
  <DetailCard title="Ghi chú">
    <div className="payment-vouchers-show__note">{voucher.note?.trim() || voucher.cancelled_reason?.trim() || "Không có ghi chú"}</div>
  </DetailCard>
);

export const SepayAutomationCard = ({ voucher, onRefresh }: { voucher: PaymentVoucher; onRefresh: () => void }) => {
  const automation = voucher.paymentAutomation;
  const intent = automation?.intent;
  const event = automation?.review_event ?? automation?.latest_event;
  const review = event?.status === "reconciliation_needed";
  const status = review ? "Cần đối soát" : voucher.status === "paid" ? "Đã thanh toán"
    : ["received", "processing", "retryable_failed"].includes(event?.status ?? "") ? "Đang xác minh"
      : intent?.display_status === "expired" ? "QR hết hạn — chờ đối soát nếu đã chuyển tiền"
        : intent?.status === "cancelled" ? "Mã thanh toán đã hủy"
          : intent ? "Chờ khách chuyển khoản" : "Chưa có yêu cầu VietQR";
  return <Card title="Thanh toán tự động qua SePay" extra={<Button onClick={onRefresh}>Làm mới trạng thái</Button>}>
    <Space orientation="vertical" style={{ width: "100%" }}>
      <Tag color={review ? "orange" : voucher.status === "paid" ? "green" : "blue"}>{status}</Tag>
      {!automation?.enabled && <Alert type="warning" title="Kênh xác nhận tự động đang tạm tắt" />}
      <Descriptions column={2} items={[
        { key: "amount", label: "Số tiền cần thanh toán", children: money(voucher.status === "paid" || intent?.status === "completed" ? voucher.remaining_amount : intent?.amount_vnd ?? voucher.remaining_amount) },
        { key: "reference", label: "Mã thanh toán", children: intent ? <Text copyable>{intent.reference}</Text> : "Khách tạo VietQR trên Customer Web để nhận mã" },
        { key: "bank", label: "Ngân hàng nhận", children: intent ? `${intent.bank_name ?? ""} · ${intent.account_number ?? ""} · ${intent.account_holder ?? ""}` : EMPTY_VALUE },
        { key: "expiry", label: "Hiệu lực đến", children: formatDateTime(intent?.expires_at) },
        { key: "provider", label: "Mã giao dịch SePay", children: event?.provider_transaction_id ?? EMPTY_VALUE },
        { key: "received", label: "Số tiền thực nhận", children: event ? money(event.amount_vnd) : EMPTY_VALUE },
        { key: "time", label: "Thời điểm nhận tiền", children: formatDateTime(event?.occurred_at) },
        { key: "source", label: "Nguồn xác nhận", children: voucher.transactions.some((row) => row.confirmation_source === "sepay_auto") ? "SePay tự động" : "Chưa xác nhận qua SePay" },
      ]} />
      {review && <Link to={`/sepay-reconciliation?reference=${encodeURIComponent(event?.provider_transaction_id ?? "")}`}>Xem chi tiết đối soát · {event?.reconciliation_reason}</Link>}
      <Text type="secondary">Chỉ chuyển khoản với mã VT của intent còn hiệu lực. Nội dung TT trên chứng từ cũ là dữ liệu lịch sử, không dùng để xác nhận SePay tự động.</Text>
    </Space>
  </Card>;
};

export const PaymentVoucherShow = () => {
  const { data: identity } = useGetIdentity<User>();
  const canConfirm = ["payments.confirm", "payment_transactions.confirm", "payments.all"].some(permission => hasPermission(identity, permission));
  const canUpdate = ["payment_vouchers.update", "payment_vouchers.cancel", "payments.all"].some(permission => hasPermission(identity, permission));
  const { id } = useParams();
  const navigate = useNavigate();
  const [voucher, setVoucher] = useState<PaymentVoucher | null>(null);
  const [loading, setLoading] = useState(false);
  const [paymentOpen, setPaymentOpen] = useState(false);
  const paymentMutex = useRef(false);
  const [confirmingPayment, setConfirmingPayment] = useState(false);
  const [receiptPending, setReceiptPending] = useState(() => id ? pendingReceipt(id) : false);
  useEffect(() => { setReceiptPending(id ? pendingReceipt(id) : false); }, [id]);
  const [cancelOpen, setCancelOpen] = useState(false);
  const [form] = Form.useForm();
  const [cancelForm] = Form.useForm();
  const [refreshNonce, setRefreshNonce] = useState(0);
  useEffect(() => {
    if (!id) return;
    let disposed = false;
    let timer: ReturnType<typeof setTimeout>;
    const poll = async () => {
      if (document.visibilityState === "hidden") { timer = setTimeout(poll, 10000); return; }
      setLoading(true);
      try {
        const next = await fetchPaymentVoucher(id);
        if (!disposed) {
          setVoucher(next);
          if (["waiting_payment", "partial_paid"].includes(next.status)) timer = setTimeout(poll, 10000);
        }
      } catch (error) {
        if (!disposed) { message.error(getPaymentErrorMessage(error)); timer = setTimeout(poll, 15000); }
      } finally { if (!disposed) setLoading(false); }
    };
    void poll();
    return () => { disposed = true; clearTimeout(timer); };
  }, [id, refreshNonce]);

  const handleConfirmPayment = async () => {
    if (!voucher || !canConfirm || paymentMutex.current) return;
    paymentMutex.current = true;
    setConfirmingPayment(true);
    try {
      const values = pendingReceipt(voucher.id) ? form.getFieldsValue() : await form.validateFields();
      const input = receiptIntent(voucher.id, {
        amount: Number(values.amount),
        payment_method: values.payment_method,
        bank_name: values.payment_method === "bank_transfer" ? values.bank_name : undefined,
        bank_transaction_code: values.payment_method === "bank_transfer" ? values.bank_transaction_code : undefined,
        received_at: values.received_at?.toISOString(),
        note: values.note,
        proof_image_path: values.proof_image_path,
      });
      setReceiptPending(true);
      const updated = await confirmPaymentTransaction(voucher.id, input);
      completeReceipt(voucher.id);
      setReceiptPending(false);
      setVoucher(updated);
      setRefreshNonce((value) => value + 1);
      setPaymentOpen(false);
      form.resetFields();
      message.success("Đã xác nhận thanh toán.");
    } catch (error) {
      const rejected = (error as { response?: { errors?: Array<{ path?: unknown[]; extensions?: { status?: number } }> } }).response?.errors?.some((entry) =>
        entry.extensions?.status === 422 && entry.path?.length === 1 && entry.path[0] === "confirmPaymentTransaction");
      if (rejected) {
        completeReceipt(voucher.id);
        setReceiptPending(false);
      }
      message.error(getPaymentErrorMessage(error));
    } finally {
      paymentMutex.current = false;
      setConfirmingPayment(false);
    }
  };

  const handleCancel = async () => {
    if (!voucher || !canUpdate) return;
    try {
      const values = await cancelForm.validateFields();
      const updated = await cancelPaymentVoucher(voucher.id, values.reason);
      setVoucher(updated);
      setCancelOpen(false);
      cancelForm.resetFields();
      message.success("Đã hủy phiếu thanh toán.");
    } catch (error) {
      message.error(getPaymentErrorMessage(error));
    }
  };

  const transactionColumns: ColumnsType<PaymentTransaction> = useMemo(() => [
    { title: "Thời gian", dataIndex: "received_at", render: (value?: string | null) => formatDateTime(value), width: 160 },
    { title: "Nội dung", dataIndex: "transaction_code", render: (value: string | null | undefined, item) => value || item.note || EMPTY_VALUE },
    { title: "Số tiền", dataIndex: "amount", render: (value: number | null | undefined, item) => <Text className={item.status === "confirmed" ? "payment-vouchers-show__money-success" : undefined}>{money(value)}</Text>, align: "right", width: 150 },
    { title: "Phương thức", dataIndex: "payment_method", render: paymentMethodLabel, width: 150 },
    { title: "Nguồn xác nhận", render: (_, item) => item.confirmation_source === "sepay_auto" ? "SePay tự động" : item.payment_method === "customer_balance" ? "Ví VietTrung" : "Nhân viên xác nhận", width: 170 },
    { title: "Trạng thái", dataIndex: "status", render: (value: string) => <Tag color={value === "confirmed" ? "green" : "default"}>{value || EMPTY_VALUE}</Tag>, width: 130 },
  ], []);

  const packageColumns: ColumnsType<VoucherPackage> = useMemo(() => [
    {
      title: "Mã vận đơn",
      render: (_, item) => <span className="payment-vouchers__code">{item.vnPackage.tracking_number_snapshot ?? EMPTY_VALUE}</span>,
      width: 170,
    },
    {
      title: "Mã đơn hàng",
      render: (_, item) => {
        const order = item.vnPackage.cn_package?.order;
        if (!order?.id) return order?.order_code ?? EMPTY_VALUE;
        return <Link to={`/orders/show/${order.id}`}>{order.order_code}</Link>;
      },
      width: 170,
    },
    { title: "Ngày nhận", render: (_, item) => formatDate(item.vnPackage.received_at), width: 130 },
    { title: "Cân tính phí", render: (_, item) => Number(item.chargeable_weight ?? 0).toLocaleString("vi-VN") + " kg", align: "right", width: 130 },
    { title: "Phí vận chuyển", render: (_, item) => money(item.shipping_fee), align: "right", width: 150 },
    { title: "Thành tiền", render: (_, item) => money(item.total_amount), align: "right", width: 150 },
    { title: "Trạng thái", render: (_, item) => <StatusBadge status={item.vnPackage.payment_status ?? voucher?.status ?? ""} />, width: 160 },
  ], [voucher?.status]);

  if (loading && !voucher) {
    return <PageLoading />;
  }

  if (!voucher) {
    return (
      <Card className="payment-vouchers__card payment-vouchers-show__card">
        <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Không tìm thấy phiếu thanh toán." />
      </Card>
    );
  }

  const isDeposit = isOrderDepositVoucher(voucher);
  const statusAllowsPayment = ["waiting_payment", "partial_paid"].includes(voucher.status);
  const canPay = canConfirm && statusAllowsPayment;
  const canCancel = canUpdate && statusAllowsPayment && !receiptPending;

  return (
    <div className="payment-vouchers-show">
      <VoucherPrint voucher={voucher} />
      <VoucherHeader
        voucher={voucher}
        isDeposit={isDeposit}
        canPay={canPay || (canConfirm && receiptPending)}
        canCancel={canCancel}
        onBack={() => navigate("/payment-vouchers")}
        onConfirmPayment={() => {
          const pending = readReceipt(voucher.id);
          form.setFieldsValue({
            amount: voucher.remaining_amount,
            payment_method: "cash",
            bank_name: getPaymentAccount(voucher),
            ...pending,
            received_at: pending?.received_at ? dayjs(pending.received_at) : dayjs(),
          });
          setPaymentOpen(true);
        }}
        onCancelVoucher={() => setCancelOpen(true)}
      />

      <SepayAutomationCard voucher={voucher} onRefresh={() => setRefreshNonce((value) => value + 1)} />
      <FinancialPositionCard voucher={voucher} />

      <div className="payment-vouchers-show__top-grid">
        <VoucherInfoCard voucher={voucher} isDeposit={isDeposit} />
        <CustomerInfoCard voucher={voucher} />
        {voucher.voucher_type === 'shipping_deposit' ? <DetailCard title="Cọc vận chuyển ký gửi"><div className="payment-vouchers-show__summary-list"><SummaryLine label="Số tiền cọc theo phiếu" value={money(voucher.total_amount)} /><SummaryLine label="Đã thanh toán" value={money(voucher.paid_amount)} /><SummaryLine label="Còn phải thanh toán" value={money(voucher.remaining_amount)} strong /><p>Cọc chỉ tính trên cước quốc tế của toàn bộ kiện đã xác nhận, được khấu trừ khi quyết toán.</p></div></DetailCard> : isDeposit ? <DepositSummaryCard voucher={voucher} /> : <ShipmentPaymentSummaryCard voucher={voucher} />}
      </div>

      {voucher.voucher_type === 'shipping_deposit' ? <DetailCard title="Phạm vi cọc vận chuyển">{voucher.items.map(item => <p key={item.id}>{item.description} · {money(Number(item.amount))}</p>)}<Link to={voucher.order?.id ? `/orders/show/${voucher.order.id}` : consignmentOrdersPath}>Xem toàn bộ kiện và căn cứ cân đo của đơn ký gửi</Link></DetailCard> : isDeposit ? <DepositOrdersSection order={voucher.order} voucher={voucher} /> : <ShipmentItemsSection voucher={voucher} columns={packageColumns} />}

      <div className="payment-vouchers-show__secondary-grid">
        <PaymentHistoryCard voucher={voucher} columns={transactionColumns} isDeposit={isDeposit} />
        <InvoiceCard voucher={voucher} />
      </div>

      <NotesCard voucher={voucher} />
      {!isDeposit && voucher.voucher_type !== 'financial_settlement' && <PaymentCollectionPanel voucherId={voucher.id} customerId={voucher.customer.id} paymentStatus={voucher.status} />}

      <Modal
        className="payment-vouchers-show__payment-modal"
        title={<div className="payment-vouchers-show__payment-modal-title"><span><SafetyCertificateOutlined /></span><div><Text strong>Xác nhận thanh toán</Text><Text type="secondary">Xác nhận thông tin thanh toán để cập nhật trạng thái phiếu.</Text></div></div>}
        open={paymentOpen}
        width={840}
        centered
        onCancel={() => setPaymentOpen(false)}
        footer={<div className="payment-vouchers-show__payment-modal-footer"><Button disabled={confirmingPayment} icon={<CloseOutlined />} onClick={() => setPaymentOpen(false)}>Đóng</Button><Button type="primary" loading={confirmingPayment} disabled={confirmingPayment} icon={<CheckCircleOutlined />} onClick={() => void handleConfirmPayment()}>{receiptPending ? "Kiểm tra lại yêu cầu thu tiền" : "Xác nhận đã nhận tiền"}</Button></div>}
      >
        {receiptPending && <Alert type="warning" title="Đang giữ yêu cầu thu tiền trước đó" description="Thử lại sẽ gửi đúng mã và nội dung ban đầu. Không lập lần thu mới khi chưa xác định kết quả. Nếu nội dung bị từ chối, cần đối soát trước khi xóa yêu cầu." />}
        <Form form={form} layout="vertical" disabled={confirmingPayment || receiptPending} style={{ pointerEvents: confirmingPayment || receiptPending ? "none" : undefined }} className="payment-vouchers-show__payment-form">
          <div className="payment-vouchers-show__payment-card">
            <Form.Item noStyle shouldUpdate>
              {({ getFieldValue }) => {
                const selectedMethod = getFieldValue("payment_method") ?? "bank_transfer";
                return <div className="payment-vouchers-show__payment-section">
                  <div className="payment-vouchers-show__payment-label"><span>*</span> Phương thức thanh toán</div>
                  <Form.Item name="payment_method" rules={[{ required: true }]} className="payment-vouchers-show__hidden-form-item">
                    <Radio.Group style={{ display: "none" }} options={[{ value: "bank_transfer", label: "Chuyển khoản" }, { value: "cash", label: "Tiền mặt" }]} />
                  </Form.Item>
                  <div className="payment-vouchers-show__pay-method-grid">
                    <PaymentConfirmMethodOption disabled={voucher.paymentAutomation?.manual_bank_blocked} selected={selectedMethod === "bank_transfer"} icon={<BankOutlined />} title="Chuyển khoản ngoại lệ" description={voucher.paymentAutomation?.manual_bank_blocked ? "Đang chờ SePay / cần đối soát — không thể xác nhận thủ công" : "Cần chứng từ và quyền xác nhận"} tone="blue" onClick={() => { if (!voucher.paymentAutomation?.manual_bank_blocked) form.setFieldsValue({ payment_method: "bank_transfer" }); }} />
                    <PaymentConfirmMethodOption selected={selectedMethod === "cash"} icon={<DollarOutlined />} title="Tiền mặt" description="Thanh toán bằng tiền mặt" tone="green" onClick={() => form.setFieldsValue({ payment_method: "cash" })} />
                  </div>
                </div>;
              }}
            </Form.Item>

            <Form.Item noStyle shouldUpdate>
              {({ getFieldValue }) => getFieldValue("payment_method") === "bank_transfer" ? (
                <div className="payment-vouchers-show__bank-fields">
                  <Form.Item name="bank_name" label="Ngân hàng nhận" rules={[{ required: true, message: "Vui lòng nhập ngân hàng" }]}> 
                    <Input className="payment-vouchers-show__large-input" prefix={<BankOutlined />} placeholder="Chọn ngân hàng nhận"  readOnly />
                  </Form.Item>
                  <Form.Item name="bank_transaction_code" rules={[{ required: true }]} label="Mã giao dịch ngân hàng" extra="Mã giao dịch giúp đối soát nhanh hơn.">
                    <Input className="payment-vouchers-show__large-input" prefix={<SafetyCertificateOutlined />} placeholder="Nhập mã giao dịch / tham chiếu (nếu có)" />
                  </Form.Item>
                  <Form.Item name="proof_image_path" label="Đường dẫn chứng từ đã kiểm tra" rules={[{ required: true }]}><Input placeholder="Đường dẫn chứng từ lưu trong hệ thống" /></Form.Item>
                </div>
              ) : null}
            </Form.Item>

            <Form.Item name="amount" label="Số tiền nhận" rules={[{ required: true }]} extra={voucher.remaining_amount !== undefined && voucher.remaining_amount !== null ? "Còn phải thanh toán: " + money(voucher.remaining_amount) : undefined}>
              <InputNumber<number>
                min={1}
                className="payment-vouchers-show__amount-input"
                style={{ width: "100%" }}
                prefix={<DollarOutlined />}
                addonAfter="VND"
                formatter={(value) => Number(value ?? 0).toLocaleString("vi-VN")}
                parser={(value) => Number(String(value ?? "").replace(/\./g, "").replace(/,/g, "")) || 0}
              />
            </Form.Item>

            <div className="payment-vouchers-show__two-field-grid">
              <Form.Item name="received_at" label="Thời gian nhận" rules={[{ required: true }]}> 
                <DatePicker showTime format="DD/MM/YYYY HH:mm:ss" className="payment-vouchers-show__large-picker" suffixIcon={<CalendarOutlined />} style={{ width: "100%" }} />
              </Form.Item>
              <Form.Item label="Người xác nhận">
                <Input className="payment-vouchers-show__large-input" prefix={<UserOutlined />} value="Người dùng hiện tại" readOnly />
              </Form.Item>
            </div>

            <Alert
              className="payment-vouchers-show__payment-notice"
              type="warning"
              showIcon
              icon={<InfoCircleOutlined />}
              message="Lưu ý"
              description={<ul><li>Vui lòng kiểm tra kỹ thông tin trước khi xác nhận.</li><li>Hệ thống sẽ ghi nhận thanh toán và cập nhật trạng thái phiếu.</li><li>Kiểm tra lại chứng từ hoặc thông tin đối soát trước khi lưu.</li></ul>}
            />

            <Form.Item name="note" label="Ghi chú / lý do xử lý ngoại lệ" rules={[{ validator: (_, value) => form.getFieldValue("payment_method") === "bank_transfer" && String(value ?? "").trim().length < 10 ? Promise.reject(new Error("Nhập lý do ít nhất 10 ký tự")) : Promise.resolve() }]} className="payment-vouchers-show__payment-note">
              <Input.TextArea rows={4} maxLength={500} showCount placeholder="Nhập ghi chú (nếu có)..." />
            </Form.Item>
          </div>
        </Form>
      </Modal>
      <Modal title="Hủy phiếu thanh toán" open={cancelOpen} onCancel={() => setCancelOpen(false)} onOk={() => void handleCancel()} okText="Hủy phiếu" okButtonProps={{ danger: true }}>
        <Form form={cancelForm} layout="vertical">
          <Form.Item name="reason" label="Lý do hủy" rules={[{ required: true, message: "Vui lòng nhập lý do hủy" }]}><Input.TextArea rows={4} /></Form.Item>
        </Form>
      </Modal>
    </div>
  );
};
