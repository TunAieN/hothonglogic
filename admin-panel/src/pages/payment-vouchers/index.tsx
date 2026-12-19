import { dimensionalKilograms } from "../../shared/utils/parcelMeasures";
import { formatVietnamDate, formatVietnamDateTime } from "../../../../config/vietnam-time.mjs";
import { isReadCancellation } from "../../shared/data/readRequests";
import { consignmentApi } from '../consignments/api';
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import type { ReactNode } from "react";
import type { Key } from "react";
import { useNavigate } from "react-router";
import { useGetIdentity } from "@refinedev/core";
import { Alert, Button, Card, Checkbox, Form, Input, InputNumber, Modal, Popover, Radio, Select, Space, Spin, Table, Tabs, Tag, Tooltip, Typography, message } from "antd";
import { ArrowLeftOutlined, ArrowRightOutlined, BankOutlined, CalculatorOutlined, CheckOutlined, CopyOutlined, CreditCardOutlined, DeleteOutlined, DollarOutlined, EnvironmentOutlined, FileDoneOutlined, FileTextOutlined, HomeOutlined, InfoCircleOutlined, InboxOutlined, OrderedListOutlined, PhoneOutlined, PlusOutlined, ReloadOutlined, RightOutlined, ShoppingCartOutlined, ShoppingOutlined, TruckOutlined, UserOutlined, WalletOutlined } from "@ant-design/icons";
import type { ColumnsType } from "antd/es/table";
import { createCustomerAddress, createPaymentVoucher, fetchCustomerAddresses, fetchDefaultPaymentAccount, fetchEligiblePaymentPackages, fetchVoucherTaxReadiness, fetchGhnDistricts, fetchGhnProvinces, fetchGhnShippingQuote, fetchGhnWards, fetchPaymentVouchers, getPaymentErrorMessage, notifyPickupWarehouseChange, previewPaymentVoucher, updateCustomerAddress } from "./api";
import type { CustomerAddress, EligiblePaymentPackage, GhnDistrict, GhnProvince, GhnShippingQuote, GhnWard, PaymentAccount, PaymentVoucher, VoucherPreview, VoucherSurchargeInput } from "./types";
import { hasPermission } from "../../shared/auth/permissions";
import { Can } from "../../shared/auth/Can";
import { PaymentCollectionReviews } from "./PaymentCollectionPanel";
import { GhnCodQaPanel } from "./GhnCodQaPanel";
import { getVoucherTypeLabel } from "./voucherTypeLabels";
import type { User } from "../../shared/types";
import "./payment-vouchers.css";

const { Text, Title } = Typography;

const money = (value?: number | null) => `${Number(value ?? 0).toLocaleString("vi-VN")} đ`;
const kg = (value?: number | null) => `${Number(value ?? 0).toLocaleString("vi-VN")} kg`;
const priceTypeLabel = (type?: string | null) => {
  if (type === "progressive") return "Lũy tiến theo khung";
  return type === "fixed" ? "Giá cố định" : "Giá theo kg";
};
const positiveGhnId = (value: unknown) => {
  const id = Number(String(value ?? "").trim());
  return Number.isInteger(id) && id > 0 ? id : undefined;
};
const buildFullAddress = (...parts: unknown[]) => parts
  .map((part) => String(part ?? "").trim())
  .filter(Boolean)
  .join(", ");
const getCustomer = (item?: EligiblePaymentPackage) => item?.cn_package?.order?.customer;
const getOrderCode = (item?: EligiblePaymentPackage) => item?.cn_package?.order?.order_code ?? item?.order_code_snapshot ?? "-";
const hasFreightMeasurements = (item: EligiblePaymentPackage) =>
  [item.actual_weight, item.actual_length, item.actual_width, item.actual_height].every((value) => Number.isFinite(Number(value)) && Number(value) > 0);

const getChargeableWeight = (item: EligiblePaymentPackage) =>
  hasFreightMeasurements(item)
    ? Math.max(Number(item.actual_weight), dimensionalKilograms(item.actual_length, item.actual_width, item.actual_height) ?? 0)
    : 0;

const statusLabels: Record<string, { text: string; color: string }> = {
  waiting_payment: { text: "Chờ thanh toán", color: "gold" },
  partial_paid: { text: "Thanh toán một phần", color: "blue" },
  paid: { text: "Đã thanh toán", color: "green" },
  cancelled: { text: "Đã hủy", color: "red" },
};

const wizardSteps = ["Chọn vận đơn", "Thông tin phiếu", "Tính tiền", "Hình thức thanh toán", "Xác nhận"];


const getPaymentVoucherModalContainer = () => document.body;


const VoucherStepper = ({ activeStep }: { activeStep: number }) => (
  <ol className="payment-vouchers__selection-steps" aria-label="Các bước tạo phiếu">
    {wizardSteps.map((title, index) => (
      <li key={title} aria-current={index === activeStep ? "step" : undefined} data-complete={index < activeStep ? "true" : undefined}>
        <span aria-hidden="true">{index < activeStep ? <CheckOutlined /> : index + 1}</span>
        <strong>{title}</strong>
      </li>
    ))}
  </ol>
);

const SummaryTile = ({ icon, label, value, tone = "blue" }: { icon: ReactNode; label: string; value: ReactNode; tone?: "blue" | "green" | "purple" }) => (
  <div className={`payment-vouchers__selection-tile payment-vouchers__selection-tile--${tone}`}>
    <span className="payment-vouchers__selection-tile-icon" aria-hidden="true">{icon}</span>
    <div><span>{label}</span><strong>{value}</strong></div>
  </div>
);

const SelectionCellText = ({ value, isCode }: { value: string; isCode?: boolean }) => (
  <Tooltip title={value} trigger={["hover", "focus"]}>
    <span className={`payment-vouchers__selection-cell-text${isCode ? " payment-vouchers__code" : ""}`} tabIndex={0}>{value}</span>
  </Tooltip>
);

const toMoneyNumber = (value?: number | string | null) => {
  const numberValue = Number(value ?? 0);
  return Number.isFinite(numberValue) ? numberValue : 0;
};

type PaymentBreakdown = {
  vasTotal: number;
  storageTotal: number;
  storageItems: NonNullable<VoucherPreview['storage_items']>;
  vasItems: NonNullable<VoucherPreview['vas_items']>;
  productAmount: number;
  purchaseFee: number;
  foreignDomesticFee: number;
  orderSurcharge: number;
  orderTotal: number;
  weightShippingFee: number;
  localShippingFee: number;
  shippingSurcharge: number;
  shippingTotal: number;
  importDuty: number;
  importVat: number;
  hasCustomsTax: boolean;
  totalPayable: number;
  depositPaid: number;
  shippingDepositCredit: number;
  previousPaidAmount: number;
  balanceApplied: number;
  discountAmount: number;
  remainingAmount: number;
};

const calculatePaymentBreakdown = (selectedPackages: EligiblePaymentPackage[], preview: VoucherPreview | null): PaymentBreakdown => {
  const ordersById = new Map<string, NonNullable<NonNullable<EligiblePaymentPackage["cn_package"]>["order"]>>();

  selectedPackages.forEach((item) => {
    const order = item.cn_package?.order;
    if (!order?.id || ordersById.has(order.id)) {
      return;
    }
    ordersById.set(order.id, order);
  });

  const orderRows = Array.from(ordersById.values());
  const fallbackProductAmount = orderRows.reduce((sum, order) => sum + toMoneyNumber(order.product_total_vnd), 0);
  const productAmount = preview ? toMoneyNumber(preview.product_total) : fallbackProductAmount;
  const purchaseFee = toMoneyNumber(preview?.purchase_fee_total);
  const foreignDomesticFee = toMoneyNumber(preview?.china_domestic_shipping_total);
  const orderSurcharge = 0;
  const orderTotal = productAmount + purchaseFee + orderSurcharge;

  const weightShippingFee = toMoneyNumber(preview?.weight_shipping_total);
  const localShippingFee = toMoneyNumber(preview?.delivery_fee_total);
  const shippingSurcharge = toMoneyNumber(preview?.additional_charge_total);
  const shippingTotal = weightShippingFee + localShippingFee + shippingSurcharge;

  const totalPayable = preview ? toMoneyNumber(preview.gross_total) : orderTotal + foreignDomesticFee + shippingTotal;
  const fallbackDepositPaid = orderRows.reduce((sum, order) => sum + toMoneyNumber(order.deposit_paid_amount_vnd), 0);
  const depositPaid = preview ? toMoneyNumber(preview.deposit_applied) : fallbackDepositPaid;
  const previousPaidAmount = 0;
  const balanceApplied = toMoneyNumber(preview?.customer_credit_applied);
  const discountAmount = 0;
  const remainingAmount = preview
    ? toMoneyNumber(preview.remaining_amount)
    : Math.max(totalPayable - depositPaid - previousPaidAmount - balanceApplied - discountAmount, 0);

  return {
    vasTotal: toMoneyNumber(preview?.vas_total),
    storageTotal: toMoneyNumber(preview?.storage_total),
    storageItems: preview?.storage_items ?? [],
    vasItems: preview?.vas_items ?? [],
    productAmount,
    purchaseFee,
    foreignDomesticFee,
    orderSurcharge,
    orderTotal,
    weightShippingFee,
    localShippingFee,
    shippingSurcharge,
    shippingTotal,
    importDuty: toMoneyNumber(preview?.import_duty_total),
    importVat: toMoneyNumber(preview?.import_vat_total),
    hasCustomsTax: Boolean(preview?.customs_tax_batches?.length),
    totalPayable,
    depositPaid,
    shippingDepositCredit: toMoneyNumber(preview?.shipping_deposit_credit),
    previousPaidAmount,
    balanceApplied,
    discountAmount,
    remainingAmount,
  };
};

const PaymentBreakdownRow = ({ label, value, subtract = false, strong = false, total = false }: { label: string; value: number; subtract?: boolean; strong?: boolean; total?: boolean }) => (
  <div className={"payment-vouchers__breakdown-row" + (total ? " payment-vouchers__breakdown-row--total" : "") + (subtract ? " payment-vouchers__breakdown-row--subtract" : "")}>
    <span>{label}</span>
    <strong className={strong ? "payment-vouchers__breakdown-value--strong" : undefined}>{subtract ? "-" : ""}{money(value)}</strong>
  </div>
);

const PaymentBreakdownGroup = ({ title, icon, tone, children }: { title: string; icon: ReactNode; tone: "blue" | "green" | "purple"; children: ReactNode }) => (
  <section className={`payment-vouchers__breakdown-group payment-vouchers__breakdown-group--${tone}`}>
    <h4>{icon}{title}</h4>
    {children}
  </section>
);

const VoucherShippingRows = ({ breakdown }: { breakdown: PaymentBreakdown }) => (
  <>
    {breakdown.foreignDomesticFee > 0 && <PaymentBreakdownRow label="Phí vận chuyển nội địa Trung Quốc" value={breakdown.foreignDomesticFee} />}
    <PaymentBreakdownRow label="Cước TQ → VN" value={breakdown.weightShippingFee} />
    <PaymentBreakdownRow label="Phí nội địa Việt Nam (GHN)" value={breakdown.localShippingFee} />
    <PaymentBreakdownRow label="Phụ phí vận chuyển" value={breakdown.shippingSurcharge} />
  </>
);

const VoucherServiceRows = ({ breakdown }: { breakdown: PaymentBreakdown }) => (
  <>
    {breakdown.vasItems.map(item => <PaymentBreakdownRow key={item.id} label={`${item.service_name} · kiện #${item.cn_package_id}`} value={toMoneyNumber(item.amount_vnd)} />)}
    {breakdown.vasTotal > 0 && <PaymentBreakdownRow label="Tổng phí dịch vụ gia tăng" value={breakdown.vasTotal} />}
    {breakdown.storageItems.map(item => <PaymentBreakdownRow key={`${item.site}:${item.cn_package_id}`}
      label={`Lưu kho ${item.site === 'cn' ? 'Trung Quốc' : 'Việt Nam'} · kiện #${item.cn_package_id} · ${item.billable_days} ngày`}
      value={toMoneyNumber(item.amount_vnd)} />)}
    {breakdown.storageTotal > 0 && <PaymentBreakdownRow label="Tổng phí lưu kho" value={breakdown.storageTotal} />}
    {breakdown.hasCustomsTax && <>
      <PaymentBreakdownRow label="Thuế nhập khẩu" value={breakdown.importDuty} />
      <PaymentBreakdownRow label="VAT nhập khẩu" value={breakdown.importVat} />
    </>}
  </>
);

const VoucherDeductions = ({ breakdown, showUnsigned = false }: { breakdown: PaymentBreakdown; showUnsigned?: boolean }) => (
  <>
    <PaymentBreakdownRow label="Đã trả tiền đặt cọc" value={breakdown.depositPaid} subtract={!showUnsigned} />
    {breakdown.shippingDepositCredit > 0 && <PaymentBreakdownRow label="Cọc vận chuyển dư ghi có vào ví" value={breakdown.shippingDepositCredit} />}
    <PaymentBreakdownRow label="Đã thanh toán trước đó" value={breakdown.previousPaidAmount} subtract />
    <PaymentBreakdownRow label="Đã trừ tiền dư/cọc" value={breakdown.balanceApplied} subtract={!showUnsigned} />
    <PaymentBreakdownRow label="Giảm giá" value={breakdown.discountAmount} subtract />
  </>
);

const VoucherRemaining = ({ amount, confirmation = false }: { amount: number; confirmation?: boolean }) => (
  <div className={`payment-vouchers__finance-remaining${confirmation ? " payment-vouchers__finance-remaining--confirmation" : ""}`}>
    <span><DollarOutlined /> {confirmation ? "Còn phải trả" : "Còn phải thanh toán"}</span>
    <strong>{money(amount)}</strong>
  </div>
);

const VoucherSummaryText = ({ values }: { values: string[] }) => (
  values.length > 0 ? <SelectionCellText value={values.join(", ")} /> : <>—</>
);

const WizardInfoCard = ({ title, icon, children }: { title: string; icon: ReactNode; children: ReactNode }) => (
  <section className="payment-vouchers__wizard-card">
    <h3 className="payment-vouchers__wizard-card-header">
      <span className="payment-vouchers__wizard-card-icon" aria-hidden="true">{icon}</span>
      {title}
    </h3>
    <div className="payment-vouchers__wizard-card-body">{children}</div>
  </section>
);

const WizardInfoRow = ({ label, value, valueClassName, suffix }: { label: string; value: ReactNode; valueClassName?: string; suffix?: string }) => (
  <div className="payment-vouchers__wizard-info-row">
    <span>{label}</span>
    <strong className={valueClassName}>{value ?? "-"}{suffix && <span>{suffix}</span>}</strong>
  </div>
);

const WizardFieldValue = ({ label, value }: { label: string; value: ReactNode }) => (
  <div className="payment-vouchers__field-value"><span>{label}</span><strong>{value ?? "—"}</strong></div>
);

const copyTextToClipboard = async (value?: string | null) => {
  const copyValue = String(value ?? "").trim();

  if (!copyValue) {
    return;
  }

  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(copyValue);
    } else {
      const textarea = document.createElement("textarea");
      textarea.value = copyValue;
      textarea.style.position = "fixed";
      textarea.style.opacity = "0";
      document.body.appendChild(textarea);
      textarea.focus();
      textarea.select();
      document.execCommand("copy");
      document.body.removeChild(textarea);
    }
    message.success("Đã sao chép");
  } catch {
    message.error("Không thể sao chép");
  }
};

const CopyValueButton = ({ value }: { value?: string | null }) => {
  const copyValue = String(value ?? "").trim();

  if (!copyValue) {
    return null;
  }

  return (
    <Tooltip title="Sao chép">
      <Button aria-label="Sao chép" icon={<CopyOutlined />} onClick={() => void copyTextToClipboard(copyValue)} />
    </Tooltip>
  );
};

const MethodInfoRow = ({ label, value, copyable = false }: { label: string; value?: ReactNode; copyable?: boolean }) => {
  const copyValue = typeof value === "string" ? value : undefined;

  return (
    <div className="payment-vouchers__method-info-row">
      <span>{label}</span>
      <strong>{value || "-"}</strong>
      {copyable ? <CopyValueButton value={copyValue} /> : null}
    </div>
  );
};

const DeliveryMethodOption = ({ selected, icon, title, description, onClick }: { selected: boolean; icon: ReactNode; title: string; description: string; onClick: () => void }) => (
  <button type="button" aria-pressed={selected} className={"payment-vouchers__delivery-option" + (selected ? " payment-vouchers__delivery-option--selected" : "")} onClick={onClick}>
    <span className="payment-vouchers__delivery-radio" aria-hidden="true" />
    <span className="payment-vouchers__delivery-option-icon">{icon}</span>
    <span className="payment-vouchers__delivery-option-copy">
      <strong>{title}</strong>
      <small>{description}</small>
    </span>
  </button>
);

const getUniqueOrders = (items: EligiblePaymentPackage[]) => {
  const ordersById = new Map<string, NonNullable<NonNullable<EligiblePaymentPackage["cn_package"]>["order"]>>();
  items.forEach((item) => {
    const order = item.cn_package?.order;
    if (order?.id && !ordersById.has(order.id)) {
      ordersById.set(order.id, order);
    }
  });
  return Array.from(ordersById.values());
};

const getDepositStatus = (depositPaid: number, orderTotal: number) => {
  if (depositPaid <= 0) return { text: "Chưa đặt cọc", tone: "warning" as StatusBadgeTone };
  if (orderTotal > 0 && depositPaid < orderTotal) return { text: "Đặt cọc một phần", tone: "warning" as StatusBadgeTone };
  return { text: "Đã đặt cọc", tone: "success" as StatusBadgeTone };
};

type DisplayWarehouse = NonNullable<NonNullable<EligiblePaymentPackage["receipt"]>["warehouse"]> & {
  warehouse_name?: string | null;
  branch_name?: string | null;
  data?: { name?: string | null; address?: string | null } | null;
};

const getSelectedWarehouseInfo = (items: EligiblePaymentPackage[]) => {
  const warehouse = items
    .map((item) => item.receipt?.warehouse as DisplayWarehouse | null | undefined)
    .find((item): item is DisplayWarehouse => Boolean(item));

  return {
    warehouse,
    name: warehouse?.name ?? warehouse?.warehouse_name ?? warehouse?.branch_name ?? warehouse?.data?.name ?? "",
    address: warehouse?.address ?? warehouse?.data?.address ?? "",
  };
};

type StatusBadgeTone = "warning" | "info" | "success" | "danger" | "neutral";

const statusToneMap: Record<string, StatusBadgeTone> = {
  waiting_payment: "warning",
  partial_paid: "info",
  paid: "success",
  cancelled: "danger",
};

const formatDateTime = (value?: string | null) => formatVietnamDateTime(value, "-");
const formatDate = (value?: string | null) => formatVietnamDate(value, "-");

const StatusBadge = ({ label, tone = "neutral" }: { label: ReactNode; tone?: StatusBadgeTone }) => (
  <span className={`payment-vouchers__status payment-vouchers__status--${tone}`}>
    <span className="payment-vouchers__status-dot" aria-hidden="true" />
    {label}
  </span>
);

const PaymentCode = ({ children }: { children: ReactNode }) => (
  <span className="payment-vouchers__code">{children}</span>
);

const PaymentPageHeader = ({ canCreate, loading, onCreate, onRefresh }: { canCreate: boolean; loading: boolean; onCreate: () => void; onRefresh: () => void }) => (
  <div className="payment-vouchers__page-header">
    <div className="payment-vouchers__page-heading">
      <Title level={2} className="payment-vouchers__page-title">Tạo phiếu thanh toán</Title>
      <Text className="payment-vouchers__page-description">Chọn vận đơn đủ điều kiện để tạo phiếu thanh toán.</Text>
    </div>
    <Space wrap className="payment-vouchers__page-actions">
      <Tooltip title="Tải lại dữ liệu">
        <Button aria-label="Tải lại dữ liệu" icon={<ReloadOutlined />} loading={loading} onClick={onRefresh} />
      </Tooltip>
      <Can permission="payment_vouchers.create">
        <Button type="primary" disabled={!canCreate} onClick={onCreate}>
          Tạo phiếu thanh toán
        </Button>
      </Can>
    </Space>
  </div>
);

const PaymentSummaryCard = ({ icon, label, value, suffix, tone }: { icon: ReactNode; label: string; value: ReactNode; suffix?: string; tone: "blue" | "green" | "purple" | "amber" }) => (
  <div className="payment-vouchers__summary-card">
    <div className={`payment-vouchers__summary-icon payment-vouchers__summary-icon--${tone}`} aria-hidden="true">
      {icon}
    </div>
    <div className="payment-vouchers__summary-copy">
      <div className="payment-vouchers__summary-label">{label}</div>
      <div className="payment-vouchers__summary-value">
        {value}
        {suffix && <span>{suffix}</span>}
      </div>
    </div>
  </div>
);

const PaymentSummaryCards = ({ totalPackages, actualWeight, chargeableWeight, selectedCount }: { totalPackages: number; actualWeight: number; chargeableWeight: number; selectedCount: number }) => (
  <div className="payment-vouchers__summary-grid" aria-label="Tổng quan phiếu thanh toán">
    <PaymentSummaryCard icon={<ShoppingOutlined />} label="Tổng vận đơn đủ điều kiện" value={totalPackages.toLocaleString("vi-VN")} suffix="vận đơn" tone="blue" />
    <PaymentSummaryCard icon={<WalletOutlined />} label="Tổng cân thực tế" value={Number(actualWeight.toFixed(2)).toLocaleString("vi-VN")} suffix="kg" tone="green" />
    <PaymentSummaryCard icon={<CreditCardOutlined />} label="Tổng cân tính phí" value={Number(chargeableWeight.toFixed(2)).toLocaleString("vi-VN")} suffix="kg" tone="amber" />
    <PaymentSummaryCard icon={<CheckOutlined />} label="Số vận đơn đang chọn" value={selectedCount.toLocaleString("vi-VN")} suffix="vận đơn" tone="purple" />
  </div>
);

const SectionHeader = ({ title, extra }: { title: string; extra?: ReactNode }) => (
  <div className="payment-vouchers__section-header">
    <Title level={4} className="payment-vouchers__section-title">{title}</Title>
    {extra}
  </div>
);

const PaymentToolbar = ({ loading, onRefresh }: { loading: boolean; onRefresh: () => void }) => (
  <div className="payment-vouchers__toolbar" aria-label="Bộ lọc danh sách vận đơn">
    <div className="payment-vouchers__toolbar-copy">
      <Text strong>Bộ lọc</Text>
      <Text type="secondary">Trang hiện tại chưa có bộ lọc hoạt động, dữ liệu đang theo điều kiện backend trả về.</Text>
    </div>
    <Tooltip title="Tải lại danh sách">
      <Button aria-label="Tải lại danh sách vận đơn" icon={<ReloadOutlined />} loading={loading} onClick={onRefresh} />
    </Tooltip>
  </div>
);

const tablePagination = (totalLabel: string) => ({
  pageSize: 10,
  showTotal: (total: number, range: [number, number]) => `${range[0]}-${range[1]} / ${total} ${totalLabel}`,
});

const EligibleShipmentTable = ({
  columns,
  dataSource,
  loading,
  selectedKeys,
  selectedCount,
  canCreate,
  onSelectionChange,
  onCreate,
}: {
  columns: ColumnsType<EligiblePaymentPackage>;
  dataSource: EligiblePaymentPackage[];
  loading: boolean;
  selectedKeys: Key[];
  selectedCount: number;
  canCreate: boolean;
  onSelectionChange: (selectedRowKeys: Key[]) => void;
  onCreate: () => void;
}) => (
  <>
    <Table<EligiblePaymentPackage>
      rowKey="id"
      loading={loading}
      columns={columns}
      dataSource={dataSource}
      rowSelection={{
        selectedRowKeys: selectedKeys,
        onChange: (keys) => onSelectionChange(keys.filter((key) => dataSource.some((row) => row.id === key && row.taxReadiness?.eligible && hasFreightMeasurements(row)))),
        getCheckboxProps: (row) => ({ disabled: loading || !row.taxReadiness?.eligible || !hasFreightMeasurements(row) }),
        columnWidth: 48,
      }}
      pagination={tablePagination("vận đơn")}
      scroll={{ x: 1350 }}
      className="payment-vouchers__table"
    />
    {selectedCount > 0 && (
      <div className={`payment-vouchers__selection-bar${canCreate ? "" : " payment-vouchers__selection-bar--danger"}`}>
        <Text type={canCreate ? "secondary" : "danger"}>
          Đã chọn {selectedCount} vận đơn{canCreate ? "." : ", nhưng đang trộn nhiều khách hàng."}
        </Text>
        <Can permission="payment_vouchers.create">
          <Button type="primary" disabled={!canCreate} onClick={onCreate}>
            Tạo phiếu thanh toán
          </Button>
        </Can>
      </div>
    )}
  </>
);

const voucherTabs = [
  { key: "waiting_payment", label: "Chờ thanh toán" },
  { key: "partial_paid", label: "Thanh toán một phần" },
  { key: "paid", label: "Đã thanh toán" },
  { key: "cancelled", label: "Đã hủy" },
];

const PaymentVoucherSection = ({
  activeKey,
  columns,
  dataSource,
  loading,
  onTabChange,
}: {
  activeKey: string;
  columns: ColumnsType<PaymentVoucher>;
  dataSource: PaymentVoucher[];
  loading: boolean;
  onTabChange: (activeKey: string) => void;
}) => (
  <Card className="payment-vouchers__card payment-vouchers__card--vouchers">
    <SectionHeader title="Phiếu thanh toán" />
    <Tabs
      activeKey={activeKey}
      onChange={onTabChange}
      className="payment-vouchers__tabs"
      items={voucherTabs.map((tab) => ({
        ...tab,
        children: (
          <Table<PaymentVoucher>
            rowKey="id"
            loading={loading}
            columns={columns}
            dataSource={dataSource}
            pagination={tablePagination("phiếu")}
            scroll={{ x: 1610 }}
            className="payment-vouchers__table"
          />
        ),
      }))}
    />
  </Card>
);

export const PaymentVouchersPage = () => {
  const navigate = useNavigate();
  const { data: identity } = useGetIdentity<User>();
  const taxCheck = useRef<AbortController | null>(null);
  const [taxChecking, setTaxChecking] = useState(false);
  useEffect(() => () => taxCheck.current?.abort(), []);
  const canHandleTax = hasPermission(identity, "cn_batches.read")
    && hasPermission(identity, "cn_batches.journey_read") && hasPermission(identity, "cn_batches.tax_read")
    && (hasPermission(identity, "cn_batches.tax_calculate") || hasPermission(identity, "cn_batches.customs_import"));
  const [packages, setPackages] = useState<EligiblePaymentPackage[]>([]);
  const [vouchers, setVouchers] = useState<PaymentVoucher[]>([]);
  const [selectedKeys, setSelectedKeys] = useState<Key[]>([]);
  const [wizardOpen, setWizardOpen] = useState(false);
  const wizardContentRef = useRef<HTMLDivElement>(null);
  const [successVoucher, setSuccessVoucher] = useState<PaymentVoucher | null>(null);
  const [activeStep, setActiveStep] = useState(0);
  useEffect(() => {
    if (wizardOpen) wizardContentRef.current?.parentElement?.scrollTo({ top: 0, left: 0 });
  }, [activeStep, wizardOpen]);
  const [preview, setPreview] = useState<VoucherPreview | null>(null);
  const [defaultPaymentAccount, setDefaultPaymentAccount] = useState<PaymentAccount | null>(null);
  const [surcharges, setSurcharges] = useState<VoucherSurchargeInput[]>([]);
  const [loading, setLoading] = useState(false);
  const [eligibleLoading, setEligibleLoading] = useState(true);
  const [voucherLoading, setVoucherLoading] = useState(true);
  const [eligibleError, setEligibleError] = useState('');
  const [voucherError, setVoucherError] = useState('');
  const listRead = useRef<AbortController | null>(null);
  const [submitLoading, setSubmitLoading] = useState(false);
  const [quoteLoading, setQuoteLoading] = useState(false);
  const quoteRequest = useRef(0);
  const [shippingQuote, setShippingQuote] = useState<GhnShippingQuote | null>(null);
  const [shippingQuoteError, setShippingQuoteError] = useState("");
  const [ghnProvinces, setGhnProvinces] = useState<GhnProvince[]>([]);
  const [ghnLocationLoading, setGhnLocationLoading] = useState(false);
  const [ghnLocationError, setGhnLocationError] = useState("");
  const locationRequest = useRef(0);
  const [customerAddresses, setCustomerAddresses] = useState<CustomerAddress[]>([]);
  const [selectedAddress, setSelectedAddress] = useState<CustomerAddress | null>(null);
  const [addressesLoading, setAddressesLoading] = useState(false);
  const [addressesLoaded, setAddressesLoaded] = useState(false);
  const [addressPickerOpen, setAddressPickerOpen] = useState(false);
  const [addressEditorOpen, setAddressEditorOpen] = useState(false);
  const [editingAddress, setEditingAddress] = useState<CustomerAddress | null>(null);
  const [editorDistricts, setEditorDistricts] = useState<GhnDistrict[]>([]);
  const [editorWards, setEditorWards] = useState<GhnWard[]>([]);
  const [addressSaving, setAddressSaving] = useState(false);
  const addressSavingRef = useRef(false);
  const addressEditorValuesRef = useRef<Record<string, unknown>>({});
  const [activeVoucherTab, setActiveVoucherTab] = useState("waiting_payment");
  const [form] = Form.useForm();
  const [addressForm] = Form.useForm();
  const watchedDeliveryMethod = Form.useWatch("delivery_method", form);
  const deliveryMethod = watchedDeliveryMethod ?? form.getFieldValue("delivery_method") ?? "pickup_at_warehouse";
  const wizardValues = Form.useWatch(values => values, { form, preserve: true }) ?? {};
  const hasShippingQuote = shippingQuote !== null && Number.isFinite(shippingQuote.total) && shippingQuote.total >= 0;
  useEffect(() => { if (!wizardOpen) quoteRequest.current++; }, [wizardOpen]);
  const saveAddressForLater = Form.useWatch("save_for_later", addressForm) ?? false;

  useEffect(() => {
    if (!addressEditorOpen && !addressPickerOpen) return;

    const closeTopAddressModal = (event: KeyboardEvent) => {
      if (event.key !== "Escape") return;
      event.preventDefault();
      event.stopPropagation();
      event.stopImmediatePropagation();
      if (addressEditorOpen) setAddressEditorOpen(false);
      else setAddressPickerOpen(false);
    };

    document.addEventListener("keydown", closeTopAddressModal, true);
    return () => document.removeEventListener("keydown", closeTopAddressModal, true);
  }, [addressEditorOpen, addressPickerOpen]);

  const eligibleTaxPackages = useMemo(() => packages.filter((item) => item.taxReadiness?.eligible && hasFreightMeasurements(item)), [packages]);
  const selectedPackages = useMemo(
    () => eligibleTaxPackages.filter((item) => selectedKeys.includes(item.id)),
    [eligibleTaxPackages, selectedKeys],
  );
  const checkout = selectedPackages.map((item) => item.cn_package?.order?.deliveryRequest)
    .find((item) => item?.checkout_method);
  const checkoutPayment = checkout?.checkout_method
    ? { prepaid: "Thanh toán trước", cod: "Thu hộ khi giao (COD)", pickup: "Thanh toán tại kho" }[checkout.checkout_method] : null;
  const selectedCustomerIds = useMemo(
    () => Array.from(new Set(selectedPackages.map((item) => getCustomer(item)?.id).filter(Boolean))),
    [selectedPackages],
  );
  const canCreate = !eligibleLoading && !eligibleError && selectedPackages.length > 0 && selectedCustomerIds.length === 1;

  const totalEligibleActualWeight = useMemo(
    () => eligibleTaxPackages.reduce((sum, item) => sum + Number(item.actual_weight ?? 0), 0),
    [eligibleTaxPackages],
  );

  const totalEligibleChargeableWeight = useMemo(
    () => eligibleTaxPackages.reduce((sum, item) => sum + getChargeableWeight(item), 0),
    [eligibleTaxPackages],
  );

  const loadDefaultPaymentAccount = useCallback(async () => {
    try {
      setDefaultPaymentAccount(await fetchDefaultPaymentAccount());
    } catch (error) {
      message.error(getPaymentErrorMessage(error));
    }
  }, []);

  const selectedActualWeight = useMemo(
    () => selectedPackages.reduce((sum, item) => sum + Number(item.actual_weight ?? 0), 0),
    [selectedPackages],
  );

  const selectedChargeableWeight = useMemo(
    () => selectedPackages.reduce((sum, item) => sum + getChargeableWeight(item), 0),
    [selectedPackages],
  );

  const paymentBreakdown = useMemo(
    () => calculatePaymentBreakdown(selectedPackages, preview),
    [preview, selectedPackages],
  );

  const loadData = useCallback(async () => {
    listRead.current?.abort();
    const controller = new AbortController();
    listRead.current = controller;
    setEligibleLoading(true); setVoucherLoading(true);
    setEligibleError(''); setVoucherError('');
    const current = () => listRead.current === controller && !controller.signal.aborted;
    await Promise.all([
      fetchEligiblePaymentPackages(controller.signal).then(eligible => { if (current()) setPackages(eligible); })
        .catch(error => { if (current() && !isReadCancellation(error)) setEligibleError(getPaymentErrorMessage(error)); })
        .finally(() => { if (current()) setEligibleLoading(false); }),
      fetchPaymentVouchers(activeVoucherTab, undefined, controller.signal).then(rows => { if (current()) setVouchers(rows); })
        .catch(error => { if (current() && !isReadCancellation(error)) setVoucherError(getPaymentErrorMessage(error)); })
        .finally(() => { if (current()) setVoucherLoading(false); }),
    ]);
  }, [activeVoucherTab]);

  useEffect(() => {
    void loadData();
    return () => { listRead.current?.abort(); };
  }, [loadData]);

  const openWizard = async () => {
    if (taxCheck.current) return;
    if (!canCreate) {
      message.warning(selectedPackages.length === 0 ? "Vui lòng chọn vận đơn." : "Không được trộn vận đơn khác khách.");
      return;
    }
    const controller = new AbortController();
    taxCheck.current = controller;
    setTaxChecking(true);
    try {
      const latest = await fetchVoucherTaxReadiness(selectedPackages.map(({ id }) => id), controller.signal);
      if (controller.signal.aborted) return;
      setPackages((current) => current.map((item) => latest.has(item.id) ? { ...item, taxReadiness: latest.get(item.id) } : item));
      for (const item of selectedPackages) {
        const state = latest.get(item.id);
        if (!state?.eligible) {
          message.warning(state?.message ?? "Chưa kiểm tra được điều kiện thuế. Vui lòng tải lại.");
          return;
        }
      }
    } catch (error) {
      if (!controller.signal.aborted) message.error(getPaymentErrorMessage(error));
      return;
    } finally {
      taxCheck.current = null;
      if (!controller.signal.aborted) setTaxChecking(false);
    }
    if (checkout) {
      const actualWarehouse = selectedPackages[0].receipt?.warehouse;
      const pickupWarehouse = checkout.checkout_warehouse;
      if (pickupWarehouse && actualWarehouse?.address && (
        actualWarehouse.id !== pickupWarehouse.id || actualWarehouse.address !== pickupWarehouse.address
      ) && selectedPackages.every((item) => item.receipt?.warehouse?.id === actualWarehouse.id
        && item.cn_package?.order?.id === selectedPackages[0].cn_package?.order?.id)) {
        Modal.confirm({
          title: "Cần khách xác nhận lại kho nhận",
          content: `Kho thực tế là ${actualWarehouse.name}, ${actualWarehouse.address}. Gửi thông báo cho khách xem và xác nhận lại trên đơn mua hộ?`,
          okText: "Gửi thông báo",
          cancelText: "Quay lại",
          onOk: async () => {
            try {
              await notifyPickupWarehouseChange(selectedPackages.map((item) => item.id));
              message.success("Đã gửi yêu cầu xác nhận lại kho.");
            } catch (error) {
              message.error(getPaymentErrorMessage(error));
              throw error;
            }
          },
        });
        return;
      }
      const matchesCheckout = selectedPackages.every((item) => {
        const choice = item.cn_package?.order?.deliveryRequest;
        return choice?.checkout_method === checkout.checkout_method
          && choice?.delivery_method === checkout.delivery_method
          && choice?.delivery_note === checkout.delivery_note
          && choice?.checkout_warehouse?.id === checkout.checkout_warehouse?.id
          && JSON.stringify(choice?.address) === JSON.stringify(checkout.address)
          && (!checkout.checkout_warehouse || checkout.checkout_warehouse.id === item.receipt?.warehouse?.id);
      });
      if (!matchesCheckout) {
        message.warning("Các kiện khác lựa chọn giao nhận, thanh toán hoặc chưa ở kho đã chọn. Vui lòng tách phiếu hoặc xác nhận lại với khách.");
        return;
      }
    }
    const first = selectedPackages[0];
    const inheritedAddress = checkout?.address;
    quoteRequest.current++;
    setQuoteLoading(false);
    form.resetFields();
    form.setFieldsValue({
      delivery_method: checkout?.delivery_method ?? "pickup_at_warehouse",
      payment_method_expected: "bank_transfer",
      receiver_name: inheritedAddress?.receiver_name ?? getCustomer(first)?.name ?? "",
      receiver_phone: inheritedAddress?.receiver_phone ?? getCustomer(first)?.phone ?? "",
      province_id: positiveGhnId(inheritedAddress?.province_code),
      district_id: positiveGhnId(inheritedAddress?.district_code),
      ward_code: inheritedAddress?.ward_code ?? undefined,
      address_line: inheritedAddress?.address_line ?? getCustomer(first)?.address ?? "",
      delivery_note: checkout?.delivery_note ?? "",
      carrier: "ghn",
      package_count: selectedPackages.length,
      length_cm: Math.max(...selectedPackages.map((item) => Number(item.actual_length ?? 0)), 0) || undefined,
      width_cm: Math.max(...selectedPackages.map((item) => Number(item.actual_width ?? 0)), 0) || undefined,
      height_cm: selectedPackages.reduce((sum, item) => sum + Number(item.actual_height ?? 0), 0) || undefined,
      cod_amount: 0,
      note: "",
      customer_address_id: undefined,
      save_address: false,
      set_address_default: false,
      address_label: undefined,
    });
    setPreview(null);
    setShippingQuote(null);
    setShippingQuoteError("");
    setCustomerAddresses([]);
    setSelectedAddress(inheritedAddress ?? null);
    setAddressesLoaded(false);
    setSurcharges([]);
    setActiveStep(0);
    setWizardOpen(true);
    void loadDefaultPaymentAccount();
    const customerId = getCustomer(first)?.id;
    if (customerId && !checkout) void loadCustomerAddresses(customerId);
  };

  const getCurrentDeliveryFee = () => {
    const currentDeliveryMethod = form.getFieldValue("delivery_method") ?? deliveryMethod;
    if (currentDeliveryMethod === "pickup_at_warehouse") return 0;
    if (!hasShippingQuote || quoteLoading) throw new Error("Chưa xác định được phí GHN. Vui lòng tính lại cước.");
    return shippingQuote!.total;
  };

  const refreshPreview = async (deliveryFeeOverride?: number) => {
    const deliveryFee = deliveryFeeOverride ?? getCurrentDeliveryFee();
    setLoading(true);
    try {
      const data = await previewPaymentVoucher(selectedPackages.map((item) => item.id), surcharges, deliveryFee);
      setPreview(data);
      if (data.payment_account) {
        setDefaultPaymentAccount(data.payment_account);
      }
      return data;
    } catch (error) {
      message.error(getPaymentErrorMessage(error));
      throw error;
    } finally {
      setLoading(false);
    }
  };

  const invalidateShippingQuote = () => {
    quoteRequest.current++;
    setQuoteLoading(false);
    if (shippingQuote) {
      setShippingQuote(null);
      setShippingQuoteError("Thông tin giao hàng đã thay đổi. Vui lòng tính lại cước.");
      setPreview(null);
    }
  };

  const applyDeliveryAddress = (address: CustomerAddress, snapshot = false) => {
    const provinceId = positiveGhnId(address.province_code);
    const districtId = positiveGhnId(address.district_code);
    setSelectedAddress(address);
    form.setFieldsValue({
      customer_address_id: address.id,
      receiver_name: address.receiver_name,
      receiver_phone: address.receiver_phone,
      province_id: provinceId,
      district_id: districtId,
      ward_code: districtId ? address.ward_code : undefined,
      address_line: address.address_line,
      save_address: !snapshot && !address.id,
      set_address_default: false,
      address_label: address.label,
    });
    setShippingQuoteError("");
    invalidateShippingQuote();

    if (!provinceId || !districtId || !address.ward_code?.trim()) {
      setShippingQuoteError("Địa chỉ này chưa có mã GHN hợp lệ. Vui lòng chỉnh sửa và chọn lại Tỉnh/Quận/Phường.");
    }
  };

  const canUseConsignmentAddress = !checkout && selectedPackages.length > 0
    && selectedPackages.every(item => item.cn_package?.order?.service_order_kind === 'consignment');
  const [loadingConsignmentAddress, setLoadingConsignmentAddress] = useState(false);
  const applyConsignmentAddress = async () => {
    const request = quoteRequest.current;
    setLoadingConsignmentAddress(true);
    try {
      const orderIds = [...new Set(selectedPackages.map(item => item.cn_package!.order!.id))];
      const entries = await Promise.all(orderIds.map(id => consignmentApi<{ delivery_address?: Omit<CustomerAddress, 'is_default'> }>(`/orders/${id}`)));
      if (request !== quoteRequest.current) return;
      const snapshots = entries.map(entry => entry.delivery_address);
      const address = snapshots[0];
      const signature = (value: typeof address) => JSON.stringify(value && [value.receiver_name, value.receiver_phone,
        value.province_code, value.district_code, value.ward_code, value.address_line, value.full_address]);
      if (!address || !snapshots.every(value => signature(address) === signature(value))) {
        message.warning('Các đơn chưa có cùng địa chỉ khai báo. Xác nhận với khách hoặc tách phiếu theo địa chỉ.');
        return;
      }
      if (form.getFieldValue('delivery_method') === 'delivery') applyDeliveryAddress({ ...address, id: undefined, label: 'Địa chỉ khai báo ký gửi', is_default: false }, true);
    } catch (error) {
      message.error(getPaymentErrorMessage(error));
    } finally {
      setLoadingConsignmentAddress(false);
    }
  };

  const loadCustomerAddresses = async (customerId: string) => {
    setAddressesLoading(true);
    try {
      const rows = await fetchCustomerAddresses(customerId);
      setCustomerAddresses(rows);
      setAddressesLoaded(true);
      const initial = rows.find((item) => item.is_default) ?? rows[0];
      if (initial) applyDeliveryAddress(initial);
    } catch (error) {
      message.error(getPaymentErrorMessage(error));
    } finally {
      setAddressesLoading(false);
    }
  };

  const loadEditorLocations = async (provinceId?: number, districtId?: number, includeDistricts = true) => {
    const request = ++locationRequest.current;
    setGhnLocationLoading(true);
    setGhnLocationError("");
    try {
      const [provinces, districts, wards] = await Promise.all([
        ghnProvinces.length ? ghnProvinces : fetchGhnProvinces(),
        provinceId && includeDistricts ? fetchGhnDistricts(provinceId) : undefined,
        provinceId && districtId ? fetchGhnWards(districtId) : undefined,
      ]);
      if (request !== locationRequest.current) return;
      setGhnProvinces(provinces);
      if (districts) setEditorDistricts(districts);
      if (wards) setEditorWards(wards);
    } catch (error) {
      if (request === locationRequest.current) {
        const detail = getPaymentErrorMessage(error);
        setGhnLocationError(detail === "Internal server error" ? "Không thể tải danh mục địa chỉ GHN. Vui lòng thử lại." : detail);
      }
    } finally {
      if (request === locationRequest.current) setGhnLocationLoading(false);
    }
  };

  const openAddressEditor = (address?: CustomerAddress) => {
    const currentCustomer = getCustomer(selectedPackages[0]);
    const currentCustomerName = currentCustomer?.name?.trim() || preview?.customer?.name?.trim() || String(form.getFieldValue("receiver_name") ?? "").trim();
    const currentCustomerPhone = currentCustomer?.phone?.trim() || preview?.customer?.phone?.trim() || String(form.getFieldValue("receiver_phone") ?? "").trim();
    const provinceId = address ? positiveGhnId(address.province_code) : undefined;
    const districtId = address ? positiveGhnId(address.district_code) : undefined;
    const addressValues = address ? {
      ...address,
      receiver_name: address.receiver_name?.trim() ? address.receiver_name : currentCustomerName,
      receiver_phone: address.receiver_phone?.trim() ? address.receiver_phone : currentCustomerPhone,
      province_id: provinceId,
      district_id: provinceId ? districtId : undefined,
      ward_code: provinceId && districtId ? address.ward_code : undefined,
      save_for_later: address.id ? true : Boolean(form.getFieldValue("save_address")),
      delivery_note: form.getFieldValue("delivery_note"),
    } : {
      label: "Nhà riêng",
      receiver_name: currentCustomerName,
      receiver_phone: currentCustomerPhone,
      save_for_later: true,
      is_default: false,
      delivery_note: form.getFieldValue("delivery_note"),
    };

    addressEditorValuesRef.current = addressValues;
    addressForm.resetFields();
    addressForm.setFieldsValue(addressValues);
    setEditingAddress(address ?? null);
    setEditorDistricts([]);
    setEditorWards([]);
    setAddressEditorOpen(true);
    window.requestAnimationFrame(() => addressForm.setFieldsValue(addressValues));
    void loadEditorLocations(provinceId, districtId);
  };

  const saveAddressEditor = async () => {
    if (addressSavingRef.current || ghnLocationLoading || ghnLocationError) return;
    addressSavingRef.current = true;
    setAddressSaving(true);
    try {
      const values = await addressForm.validateFields();
      const province = ghnProvinces.find((item) => item.province_id === Number(values.province_id));
      const district = editorDistricts.find((item) => item.district_id === Number(values.district_id));
      const ward = editorWards.find((item) => item.ward_code === values.ward_code);
      if (!province || district?.province_id !== province.province_id || ward?.district_id !== district.district_id) {
        message.error("Vui lòng chọn địa chỉ từ dữ liệu GHN.");
        return;
      }
      if (values.is_default && !values.save_for_later) {
        message.error("Muốn đặt làm mặc định, bạn phải lưu địa chỉ cho lần sau.");
        return;
      }

      const customerId = getCustomer(selectedPackages[0])?.id;
      if (!customerId) {
        message.error("Không xác định được khách hàng để lưu địa chỉ.");
        return;
      }
      const address: CustomerAddress = {
        ...(editingAddress?.id ? { id: editingAddress.id } : {}),
        label: values.label,
        receiver_name: values.receiver_name,
        receiver_phone: values.receiver_phone,
        province_code: String(province.province_id), province_name: province.name,
        district_code: String(district.district_id), district_name: district.name,
        ward_code: ward.ward_code, ward_name: ward.name,
        address_line: values.address_line,
        full_address: buildFullAddress(values.address_line, ward.name, district.name, province.name),
        is_default: Boolean(values.is_default),
      };
      const addressInput = {
        customer_id: customerId,
        label: address.label,
        receiver_name: address.receiver_name,
        receiver_phone: address.receiver_phone,
        province_code: address.province_code, province_name: address.province_name,
        district_code: address.district_code, district_name: address.district_name,
        ward_code: address.ward_code, ward_name: address.ward_name,
        address_line: address.address_line,
        is_default: address.is_default,
      };

      let applied = address;
      if (editingAddress?.id) {
        applied = await updateCustomerAddress(editingAddress.id, addressInput);
        setCustomerAddresses((rows) => rows.map((row) => row.id === applied.id ? applied : (applied.is_default ? { ...row, is_default: false } : row)));
      } else if (values.save_for_later) {
        applied = await createCustomerAddress(addressInput);
        setCustomerAddresses((rows) => [
          ...(applied.is_default ? rows.map((row) => ({ ...row, is_default: false })) : rows),
          applied,
        ]);
      }
      applyDeliveryAddress(applied);
      form.setFieldsValue({
        save_address: false,
        set_address_default: false,
        address_label: address.label,
        delivery_note: values.delivery_note,
      });
      setAddressEditorOpen(false);
      setAddressPickerOpen(false);
    } catch (error) {
      if (!(typeof error === "object" && error !== null && "errorFields" in error)) {
        message.error(`Không thể lưu địa chỉ. ${getPaymentErrorMessage(error)}`);
      }
    } finally {
      addressSavingRef.current = false;
      setAddressSaving(false);
    }
  };

  const selectEditorProvince = (provinceId?: number) => {
    addressForm.setFieldsValue({ province_id: provinceId, district_id: undefined, ward_code: undefined });
    setEditorDistricts([]);
    setEditorWards([]);
    void loadEditorLocations(positiveGhnId(provinceId));
  };

  const selectEditorDistrict = (districtId?: number) => {
    addressForm.setFieldsValue({ district_id: districtId, ward_code: undefined });
    setEditorWards([]);
    void loadEditorLocations(positiveGhnId(addressForm.getFieldValue("province_id")), positiveGhnId(districtId), false);
  };

  const calculateShippingQuote = async () => {
    const request = ++quoteRequest.current;
    setShippingQuoteError("");
    setShippingQuote(null);
    try {
      const values = await form.validateFields([
        "receiver_name", "receiver_phone", "province_id", "district_id", "ward_code", "address_line",
        "carrier", "package_count", "length_cm", "width_cm", "height_cm",
      ]);
      setQuoteLoading(true);
      const quote = await fetchGhnShippingQuote({
        package_ids: selectedPackages.map((item) => item.id),
        to_district_id: Number(values.district_id),
        to_ward_code: String(values.ward_code),
        insurance_value: paymentBreakdown.productAmount,
        cod_amount: 0,
        length_cm: Number(values.length_cm),
        width_cm: Number(values.width_cm),
        height_cm: Number(values.height_cm),
      });
      if (request !== quoteRequest.current) return;
      if (!quote || !Number.isFinite(quote.total) || quote.total < 0) throw new Error("GHN chưa trả tổng phí hợp lệ. Vui lòng thử lại.");
      const updatedPreview = await previewPaymentVoucher(selectedPackages.map(item => item.id), surcharges, quote.total);
      if (request !== quoteRequest.current) return;
      setShippingQuote(quote);
      setPreview(updatedPreview);
      if (updatedPreview.payment_account) setDefaultPaymentAccount(updatedPreview.payment_account);
    } catch (error) {
      const hasFieldErrors = typeof error === "object" && error !== null && "errorFields" in error;
      if (!hasFieldErrors && request === quoteRequest.current) {
        setShippingQuoteError(getPaymentErrorMessage(error));
      }
    } finally {
      if (request === quoteRequest.current) setQuoteLoading(false);
    }
  };

  const handleNext = async () => {
    if (activeStep === 0) {
      quoteRequest.current++;
      setQuoteLoading(false);
      setShippingQuote(null);
      setShippingQuoteError("");
      await refreshPreview(0);
    }
    if (activeStep === 1) {
      if (deliveryMethod === "delivery") {
        await form.validateFields(["receiver_name", "receiver_phone", "province_id", "district_id", "ward_code", "address_line", "carrier"]);
        if (!hasShippingQuote || quoteLoading) {
          setShippingQuoteError("Vui lòng tính phí vận chuyển trước khi tiếp tục.");
          return;
        }
      }
      await refreshPreview(getCurrentDeliveryFee());
    }
    if (activeStep === 2) {
      await refreshPreview(getCurrentDeliveryFee());
    }
    setActiveStep((step) => Math.min(step + 1, 4));
  };

  const handleCreate = async () => {
    setSubmitLoading(true);
    try {
      const values = {
        delivery_method: "pickup_at_warehouse",
        payment_method_expected: "bank_transfer",
        address_line: getCustomer(selectedPackages[0])?.address ?? "",
        note: "",
        ...form.getFieldsValue(true),
      };

      if (!values.delivery_method) values.delivery_method = "pickup_at_warehouse";
      if (values.delivery_method === "delivery" && (!hasShippingQuote || quoteLoading)) throw new Error("Chưa xác định được phí GHN. Vui lòng tính lại cước trước khi tạo phiếu.");
      if (!values.payment_method_expected) values.payment_method_expected = "bank_transfer";
      const fullAddress = values.delivery_method === "pickup_at_warehouse"
        ? undefined
        : [values.address_line, selectedAddress?.ward_name, selectedAddress?.district_name, selectedAddress?.province_name].filter(Boolean).join(", ");

      const voucher = await createPaymentVoucher({
        package_ids: selectedPackages.map((item) => item.id),
        storage_quote_hash: preview?.storage_quote_hash ?? undefined,
        customs_tax_quote_hash: preview?.customs_tax_quote_hash ?? undefined,
        checkout_revisions: [...new Set(selectedPackages.flatMap((item) => {
          const order = item.cn_package?.order;
          return order?.deliveryRequest?.checkout_version ? [`${order.id}:${order.deliveryRequest.checkout_version}`] : [];
        }))],
        request_uuid: crypto.randomUUID(),
        vn_warehouse_id: selectedPackages[0]?.receipt?.warehouse?.id,
        delivery_method: values.delivery_method,
        customer_address_id: values.delivery_method === "delivery" ? values.customer_address_id : undefined,
        save_address: values.delivery_method === "delivery" ? Boolean(values.save_address) : false,
        set_address_default: values.delivery_method === "delivery" ? Boolean(values.set_address_default) : false,
        address_label: values.address_label,
        receiver_name: values.receiver_name,
        receiver_phone: values.receiver_phone,
        province_name: values.delivery_method === "delivery" ? selectedAddress?.province_name : undefined,
        district_name: values.delivery_method === "delivery" ? selectedAddress?.district_name : undefined,
        ward_name: values.delivery_method === "delivery" ? selectedAddress?.ward_name : undefined,
        province_code: values.province_id ? String(values.province_id) : undefined,
        district_code: values.district_id ? String(values.district_id) : undefined,
        ward_code: values.ward_code,
        address_line: values.address_line,
        full_address: fullAddress,
        preferred_carrier: values.carrier,
        delivery_note: values.delivery_note,
        delivery_fee: values.delivery_method === "pickup_at_warehouse" ? 0 : shippingQuote!.total,
        ...(values.delivery_method === "delivery" ? { length_cm: values.length_cm, width_cm: values.width_cm, height_cm: values.height_cm } : {}),
        insurance_value: values.delivery_method === "delivery" ? paymentBreakdown.productAmount : 0,
        cod_amount: 0,
        payment_method_expected: values.payment_method_expected,
        note: values.note,
        surcharges,
      });
      setWizardOpen(false);
      setSuccessVoucher(voucher);
      setSelectedKeys([]);
      await loadData();
    } catch (error) {
      message.error(getPaymentErrorMessage(error));
    } finally {
      setSubmitLoading(false);
    }
  };

  const packageColumns: ColumnsType<EligiblePaymentPackage> = [
    { title: "Mã vận đơn", dataIndex: "tracking_number_snapshot", width: 180, render: (value) => <PaymentCode>{value ?? "-"}</PaymentCode> },
    { title: "Mã đơn hàng", width: 170, render: (_, item) => <PaymentCode>{getOrderCode(item)}</PaymentCode> },
    { title: "Khách hàng", width: 190, render: (_, item) => getCustomer(item)?.name ?? item.customer_name_snapshot ?? "-" },
    { title: "Cân thực tế", render: (_, item) => kg(item.actual_weight), align: "right", width: 130 },
    { title: "Cân tính phí", render: (_, item) => hasFreightMeasurements(item) ? kg(getChargeableWeight(item)) : <Tag color="warning">Thiếu số đo</Tag>, align: "right", width: 130 },
    { title: "Ngày nhận", render: (_, item) => formatDate(item.received_at), width: 130 },
    { title: "Trạng thái", render: () => <StatusBadge label="Đã kiểm" tone="success" />, width: 130 },
    {
      title: "Thuế nhập khẩu",
      width: 250,
      render: (_, item) => {
        const tax = item.taxReadiness;
        if (!tax) return <Tag>Chưa kiểm tra</Tag>;
        const label = tax.eligible
          ? ({ not_applicable: "Không áp dụng", confirmed: "Đã xác nhận thuế", no_tax: "Đã xác nhận không phát sinh thuế" } as Partial<Record<typeof tax.state, string>>)[tax.state]
          : tax.state === "draft" ? "Đã tính nháp · Chờ xác nhận" : tax.state === "awaiting" ? "Chờ xác nhận thuế" : "Cần đối soát";
        return <Space direction="vertical" size={2}>
          <Tag color={tax.eligible ? "green" : "orange"}>{label}</Tag>
          {tax.message && <Text type="secondary">{tax.message}</Text>}
          {!tax.eligible && tax.batch_id && canHandleTax && (
            <Button type="link" size="small" className="payment-vouchers__link-button"
              onClick={() => navigate(`/cn-batches?batch=${encodeURIComponent(tax.batch_id!)}&tab=customs`)}>
              Xử lý thuế
            </Button>
          )}
        </Space>;
      },
    },
  ];

  const voucherColumns: ColumnsType<PaymentVoucher> = [
    { title: "Mã phiếu", dataIndex: "voucher_code", render: (value, item) => <Button type="link" className="payment-vouchers__link-button" onClick={() => navigate(`/payment-vouchers/${item.id}`)}><PaymentCode>{value}</PaymentCode></Button>, width: 170 },
    {
      title: "Loại phiếu",
      key: "voucher_type",
      width: 220,
      filters: [...new Set(vouchers.map((voucher) => getVoucherTypeLabel(voucher.voucher_type)))].map((label) => ({ text: label, value: label })),
      onFilter: (label, voucher) => getVoucherTypeLabel(voucher.voucher_type) === label,
      render: (_, voucher) => <StatusBadge label={getVoucherTypeLabel(voucher.voucher_type)} tone="info" />,
    },
    { title: "Khách hàng", render: (_, item) => item.customer?.name ?? "-", width: 180 },
    { title: "Tổng phải trả", render: (_, item) => money(item.total_amount), align: "right", width: 150 },
    { title: "Đã thanh toán", render: (_, item) => money(item.paid_amount), align: "right", width: 150 },
    { title: "Còn phải trả", render: (_, item) => money(item.remaining_amount), align: "right", width: 150 },
    { title: "Ngày tạo", dataIndex: "created_at", render: formatDateTime, width: 160 },
    { title: "Trạng thái", render: (_, item) => <StatusBadge label={statusLabels[item.status]?.text ?? item.status} tone={statusToneMap[item.status] ?? "neutral"} />, width: 160 },
    { title: "Người tạo", render: (_, item) => item.creator?.name ?? "-", width: 140 },
    { title: "Hành động", render: (_, item) => <Button type="link" onClick={() => navigate(`/payment-vouchers/${item.id}`)}>Xem chi tiết</Button>, width: 130 },
  ];

  const selectedPackageColumns: ColumnsType<EligiblePaymentPackage> = [
    { ...packageColumns[0], width: 120, render: (value) => <SelectionCellText value={value ?? "-"} isCode /> },
    { ...packageColumns[1], width: 165, render: (_, item) => <SelectionCellText value={getOrderCode(item)} /> },
    { ...packageColumns[2], width: 125, render: (_, item) => <SelectionCellText value={getCustomer(item)?.name ?? item.customer_name_snapshot ?? "-"} /> },
    { ...packageColumns[3], width: 100 },
    { ...packageColumns[4], width: 100 },
    { ...packageColumns[5], width: 105 },
    { ...packageColumns[6], width: 110 },
    {
      title: "Thao tác", width: 80, align: "center",
      render: (_, item) => <Tooltip title="Bỏ vận đơn khỏi danh sách">
        <Button aria-label="Bỏ vận đơn khỏi danh sách" icon={<DeleteOutlined />} onClick={() => setSelectedKeys((keys) => keys.filter((key) => key !== item.id))} />
      </Tooltip>,
    },
  ];

  const renderPaymentMethodCard = ({ value, title, description, badge, icon, tone }: { value: string; title: string; description: string; badge: string; icon: ReactNode; tone: "blue" | "green" | "purple" }) => (
    <Form.Item noStyle shouldUpdate key={value}>{({ getFieldValue }) => {
      const selected = getFieldValue("payment_method_expected") === value;
      return (
        <button
          type="button"
          aria-pressed={selected}
          className={"payment-vouchers__method-card payment-vouchers__method-card--" + tone + (selected ? " payment-vouchers__method-card--selected" : "")}
          onClick={() => form.setFieldsValue({ payment_method_expected: value })}
        >
          <span className="payment-vouchers__method-card-icon">{icon}</span>
          <span className="payment-vouchers__method-card-copy">
            <Text strong>{title}</Text>
            <Text type="secondary">{description}</Text>
            <Tag className="payment-vouchers__method-card-badge">{badge}</Tag>
          </span>
          <span className="payment-vouchers__method-card-radio" aria-hidden="true">
            {selected ? <CheckOutlined /> : null}
          </span>
        </button>
      );
    }}</Form.Item>
  );

  const renderPackageTable = () => (
    <Table<EligiblePaymentPackage>
      className="payment-vouchers__info-package-table"
      rowKey="id"
      dataSource={selectedPackages}
      size="small"
      pagination={false}
      tableLayout="fixed"
      scroll={{ x: 354 }}
      columns={[
        { title: "#", width: 27, align: "center", render: (_, __, index) => index + 1 },
        { ...selectedPackageColumns[0], width: 81 },
        { title: "Số kiện", width: 48, align: "center", render: () => 1 },
        { ...packageColumns[3], width: 58 },
        { ...packageColumns[4], width: 62 },
        { ...packageColumns[6], width: 78 },
      ]}
    />
  );

  const renderDeliverySummary = (warehouseInfo: ReturnType<typeof getSelectedWarehouseInfo>) => (
    <>
      <WizardInfoRow label="Hình thức giao nhận" value={deliveryMethod === "delivery"
        ? <StatusBadge label="Giao tận nơi" tone="info" />
        : <StatusBadge label="Nhận tại kho" tone="success" />} />
      {deliveryMethod === "delivery" ? <>
        <WizardInfoRow label="Địa chỉ giao hàng" value={selectedAddress?.full_address || form.getFieldValue("address_line")} />
        <WizardInfoRow label="Đơn vị vận chuyển" value={form.getFieldValue("carrier") === "ghn" ? "Giao Hàng Nhanh (GHN)" : form.getFieldValue("carrier")} />
      </> : <>
        <WizardInfoRow label="Kho nhận hàng" value={warehouseInfo.name || "Chưa xác định được kho nhận hàng"} />
        {warehouseInfo.address && <WizardInfoRow label="Địa chỉ kho" value={warehouseInfo.address} />}
      </>}
    </>
  );

  const renderStep = () => {
    const customer = getCustomer(selectedPackages[0]);
    const paymentAccount = preview?.payment_account ?? defaultPaymentAccount;
    const transferContent = preview?.transfer_content ?? "TT <ma phieu thanh toan>";

    if (activeStep === 0) return <div className="payment-vouchers__selection-step">
      {selectedCustomerIds.length > 1 && <Tag color="red">Danh sách đang có nhiều khách hàng, vui lòng bỏ bớt vận đơn.</Tag>}
      <div className="payment-vouchers__selection-totals">
        <SummaryTile icon={<ShoppingOutlined />} label="Tổng số kiện" value={selectedPackages.length} />
        <SummaryTile icon={<WalletOutlined />} label="Tổng cân thực tế" value={kg(selectedActualWeight)} tone="green" />
        <SummaryTile icon={<CreditCardOutlined />} label="Tổng cân tính phí" value={kg(Number(selectedChargeableWeight.toFixed(2)))} tone="purple" />
      </div>
      <section className="payment-vouchers__selection-list" aria-labelledby="payment-vouchers-selection-title">
        <h3 id="payment-vouchers-selection-title"><OrderedListOutlined aria-hidden="true" /> Danh sách vận đơn ({selectedPackages.length})</h3>
        <Table rowKey="id" pagination={false} columns={selectedPackageColumns} dataSource={selectedPackages} size="small" bordered tableLayout="fixed" scroll={{ x: 905 }} />
      </section>
    </div>;

    if (activeStep === 1) {
      const selectedOrders = getUniqueOrders(selectedPackages);
      const orderCodes = selectedOrders.map((order) => order.order_code).filter(Boolean);
      const trackingNumbers = selectedPackages.map((item) => item.tracking_number_snapshot).filter(Boolean);
      const visibleTrackingNumbers = trackingNumbers.slice(0, 2);
      const hiddenTrackingCount = Math.max(trackingNumbers.length - visibleTrackingNumbers.length, 0);
      const warehouseInfo = getSelectedWarehouseInfo(selectedPackages);
      const orderDebt = Math.max(paymentBreakdown.orderTotal - paymentBreakdown.depositPaid, 0);
      const depositStatus = getDepositStatus(paymentBreakdown.depositPaid, paymentBreakdown.orderTotal);
      const voucherCreatedAt = new Date().toISOString();

      const quoteFee = deliveryMethod === "delivery" ? shippingQuote?.total ?? 0 : 0;
      const provisionalTotal = paymentBreakdown.totalPayable - paymentBreakdown.localShippingFee + quoteFee;

      return <Form
        form={form}
        layout="vertical"
        requiredMark
        className="payment-vouchers__wizard-step-form"
        onValuesChange={(changed) => {
          if (["delivery_method", "province_id", "district_id", "ward_code", "address_line", "carrier", "package_count", "length_cm", "width_cm", "height_cm"].some((key) => key in changed)) {
            invalidateShippingQuote();
          }
        }}
      >
        <div className="payment-vouchers__info-step-grid">
          <div className="payment-vouchers__info-step-left">
            <WizardInfoCard title="Thông tin khách hàng" icon={<UserOutlined />}>
              <div className="payment-vouchers__customer-fields">
                <WizardInfoRow label="Khách hàng" value={customer?.name} />
                <WizardInfoRow label="Số điện thoại" value={customer?.phone} />
              </div>
            </WizardInfoCard>

            <WizardInfoCard title="Thông tin giao nhận" icon={<TruckOutlined />}>
              <Form.Item hidden name="delivery_method" rules={[{ required: true, message: "Vui lòng chọn hình thức nhận hàng" }]}><Input /></Form.Item>
              <Form.Item noStyle shouldUpdate>{({ getFieldValue }) => {
                const selectedDeliveryMethod = getFieldValue("delivery_method") ?? "pickup_at_warehouse";
                const isPickup = selectedDeliveryMethod === "pickup_at_warehouse";
                return <>
                  {checkout ? <Tag color="blue">{isPickup ? "Nhận tại kho" : "Giao tận nơi"} · {checkoutPayment}</Tag> :
                    <div className="payment-vouchers__delivery-options" aria-label="Hình thức nhận hàng">
                    <DeliveryMethodOption selected={isPickup} icon={<HomeOutlined />} title="Nhận tại kho" description="Khách hàng đến kho để nhận hàng" onClick={() => { invalidateShippingQuote(); form.setFieldsValue({ delivery_method: "pickup_at_warehouse" }); setShippingQuote(null); setShippingQuoteError(""); void refreshPreview(0); }} />
                    <DeliveryMethodOption selected={!isPickup} icon={<TruckOutlined />} title="Giao tận nơi" description="Giao hàng đến địa chỉ khách hàng" onClick={() => { invalidateShippingQuote(); form.setFieldsValue({ delivery_method: "delivery" }); if (addressesLoaded && customerAddresses.length === 0 && !selectedAddress) void openAddressEditor(); }} />
                  </div>}
                  {isPickup ? <div className="payment-vouchers__pickup-section">
                    <h4>Thông tin kho nhận hàng</h4>
                    <WizardInfoRow label="Kho nhận hàng" value={warehouseInfo.name || "Chưa xác định được kho nhận hàng"} />
                    {warehouseInfo.address ? <Text type="secondary">{warehouseInfo.address}</Text> : null}
                    <div className="payment-vouchers__delivery-status"><InfoCircleOutlined /> Khách hàng sẽ đến kho Việt Nam để nhận hàng trực tiếp.</div>
                  </div> : <div className="payment-vouchers__delivery-form">
                    {(["customer_address_id", "receiver_name", "receiver_phone", "province_id", "district_id", "ward_code", "address_line", "save_address", "set_address_default", "address_label"] as const).map((name) => <Form.Item key={name} hidden name={name}><Input /></Form.Item>)}
                    <div className="payment-vouchers__address-heading"><Text strong>Địa chỉ giao hàng</Text>{canUseConsignmentAddress && <Button type="link" loading={loadingConsignmentAddress} onClick={() => void applyConsignmentAddress()}>Dùng địa chỉ khai báo ký gửi</Button>}{!checkout && <Button type="link" icon={<PlusOutlined />} onClick={() => void openAddressEditor()}>Thêm địa chỉ</Button>}</div>
                    {addressesLoading ? <div className="payment-vouchers__address-empty"><Text type="secondary">Đang tải sổ địa chỉ...</Text></div> : selectedAddress ? <div className="payment-vouchers__address-card">
                      <div className="payment-vouchers__address-card-top"><Tag color="blue">{selectedAddress.label || "Địa chỉ giao hàng"}</Tag>{selectedAddress.is_default ? <Tag color="green">Mặc định</Tag> : null}</div>
                      <Text strong>{selectedAddress.receiver_name}</Text>
                      <Text>{selectedAddress.receiver_phone}</Text>
                      <Text type="secondary">{selectedAddress.full_address}</Text>
                      {!checkout && <Space wrap><Button size="small" onClick={() => setAddressPickerOpen(true)}>Đổi địa chỉ</Button><Button size="small" onClick={() => void openAddressEditor(selectedAddress)}>{selectedAddress.id ? "Chỉnh sửa" : "Chỉnh sửa địa chỉ mới"}</Button></Space>}
                    </div> : <div className="payment-vouchers__address-empty">
                      <Text type="secondary">Khách hàng chưa có địa chỉ giao hàng.</Text>
                      <Button type="primary" ghost icon={<PlusOutlined />} onClick={() => void openAddressEditor()}>Thêm địa chỉ giao hàng</Button>
                    </div>}
                    <Form.Item name="delivery_note" label="Ghi chú giao hàng"><Input readOnly={!!checkout} placeholder="Ví dụ: Giao giờ hành chính" /></Form.Item>
                  </div>}
                </>;
              }}</Form.Item>
            </WizardInfoCard>
            <WizardInfoCard title={`Danh sách vận đơn / kiện hàng (${selectedPackages.length})`} icon={<InboxOutlined />}>
              {renderPackageTable()}
            </WizardInfoCard>
            <WizardInfoCard title="Thông tin kiện hàng & kích thước" icon={<InboxOutlined />}>
              <div className="payment-vouchers__dimension-grid">
                <WizardFieldValue label="Số kiện" value={selectedPackages.length} />
                <WizardFieldValue label="Cân thực tế" value={kg(selectedActualWeight)} />
                <WizardFieldValue label="Cân tính phí" value={kg(Number(selectedChargeableWeight.toFixed(2)))} />
                {deliveryMethod === "delivery" ? <>
                  <Form.Item name="length_cm" label="Dài (cm)" rules={[{ required: true, message: "Nhập chiều dài" }]}><InputNumber min={1} /></Form.Item>
                  <Form.Item name="width_cm" label="Rộng (cm)" rules={[{ required: true, message: "Nhập chiều rộng" }]}><InputNumber min={1} /></Form.Item>
                  <Form.Item name="height_cm" label="Cao (cm)" rules={[{ required: true, message: "Nhập chiều cao" }]}><InputNumber min={1} /></Form.Item>
                </> : <>
                  <WizardFieldValue label="Dài (cm)" value={form.getFieldValue("length_cm")} />
                  <WizardFieldValue label="Rộng (cm)" value={form.getFieldValue("width_cm")} />
                  <WizardFieldValue label="Cao (cm)" value={form.getFieldValue("height_cm")} />
                </>}
              </div>
            </WizardInfoCard>
            {deliveryMethod === "delivery" ? <WizardInfoCard title="Thông tin tính phí giao tận nơi" icon={<CalculatorOutlined />}>
              <div className="payment-vouchers__two-field-grid">
                <Form.Item name="carrier" label="Đơn vị vận chuyển" rules={[{ required: true, message: "Vui lòng chọn đơn vị vận chuyển" }]}><Select options={[{ value: "ghn", label: "Giao Hàng Nhanh (GHN)" }]} /></Form.Item>
                <Form.Item label="Hình thức giao"><Input value="Giao tận nơi" readOnly /></Form.Item>
              </div>
              <Form.Item name="cod_amount" label="Giá trị thu hộ COD"><InputNumber min={0} addonAfter="đ" disabled /></Form.Item>
              <Button type="primary" block icon={<CalculatorOutlined />} loading={quoteLoading} onClick={() => void calculateShippingQuote()}>Tính phí vận chuyển</Button>
              {shippingQuoteError ? <Alert type="error" showIcon message={shippingQuoteError} action={<Button size="small" onClick={() => void calculateShippingQuote()}>Thử lại</Button>} /> : null}
              {shippingQuote ? <div className="payment-vouchers__quote-result"><div><Text strong>Giao Hàng Nhanh (GHN)</Text></div><div className="payment-vouchers__quote-values"><span>Cước dự kiến<strong>{money(shippingQuote.total)}</strong></span><span>Service<strong>{shippingQuote.service_name || (shippingQuote.service_type_id === 2 ? "Hàng nhẹ" : `#${shippingQuote.service_id}`)}</strong></span></div><Text type="success"><CheckOutlined /> Đã lấy cước từ GHN</Text></div> : null}
            </WizardInfoCard> : null}
          </div>

          <aside className="payment-vouchers__info-step-summary" aria-label="Tổng quan phiếu">
            <WizardInfoCard title="Thông tin phiếu" icon={<FileTextOutlined />}>
              <WizardInfoRow label="Mã phiếu dự kiến" value="Tự động tạo" />
              <WizardInfoRow label="Ngày tạo phiếu" value={formatDateTime(voucherCreatedAt)} />
              <WizardInfoRow label="Loại phiếu" value={<StatusBadge label={getVoucherTypeLabel("shipping")} tone="info" />} />
              <WizardInfoRow label="Nhân viên tạo" value={identity?.name} />
              <WizardInfoRow label="Trạng thái" value={<StatusBadge label="Chưa thanh toán" tone="warning" />} />
            </WizardInfoCard>
            <WizardInfoCard title="Tóm tắt đơn hàng" icon={<ShoppingCartOutlined />}>
            <WizardInfoRow label="Mã đơn hàng" value={orderCodes.length > 0 ? <Tooltip title={orderCodes.join(", ")} trigger={["hover", "focus"]}><span className="payment-vouchers__selection-cell-text" tabIndex={0}>{orderCodes[0]}</span></Tooltip> : "—"} valueClassName="payment-vouchers__purple-value" suffix={orderCodes.length > 1 ? " +" + (orderCodes.length - 1) : undefined} />
            <WizardInfoRow label="Vận đơn" value={trackingNumbers.length > 0 ? <Tooltip title={trackingNumbers.join(", ")} trigger={["hover", "focus"]}><span className="payment-vouchers__selection-cell-text" tabIndex={0}>{visibleTrackingNumbers.join(", ")}</span></Tooltip> : "Chưa có vận đơn"} suffix={hiddenTrackingCount > 0 ? " +" + hiddenTrackingCount : undefined} />
            <WizardInfoRow label="Số kiện hàng" value={selectedPackages.length + " kiện"} />
            <WizardInfoRow label="Tổng cân thực tế" value={kg(selectedActualWeight)} />
            <WizardInfoRow label="Tổng cân tính phí" value={kg(Number(selectedChargeableWeight.toFixed(2)))} />
            <div className="payment-vouchers__wizard-divider" />
            <WizardInfoRow label="Trạng thái đặt cọc" value={<StatusBadge label={depositStatus.text} tone={depositStatus.tone} />} />
            <WizardInfoRow label="Tiền hàng" value={money(paymentBreakdown.productAmount)} />
              <WizardInfoRow label="Phí mua hộ" value={money(paymentBreakdown.purchaseFee)} />
            <WizardInfoRow label="Đã đặt cọc" value={paymentBreakdown.depositPaid > 0 ? "-" + money(paymentBreakdown.depositPaid) : money(0)} valueClassName="payment-vouchers__negative-value" />
            <WizardInfoRow label="Công nợ đơn hàng" value={money(orderDebt)} valueClassName={orderDebt > 0 ? "payment-vouchers__debt-value" : "payment-vouchers__paid-value"} />
          </WizardInfoCard>
            <WizardInfoCard title="Tạm tính thanh toán" icon={<CalculatorOutlined />}>
              <WizardInfoRow label="Tiền hàng" value={money(paymentBreakdown.productAmount)} />
              <WizardInfoRow label="Phí mua hộ" value={money(paymentBreakdown.purchaseFee)} />
              <WizardInfoRow label="Cước TQ → VN" value={money(paymentBreakdown.weightShippingFee)} />
              {paymentBreakdown.foreignDomesticFee > 0 && <WizardInfoRow label="Phí vận chuyển nội địa Trung Quốc" value={money(paymentBreakdown.foreignDomesticFee)} />}
              <WizardInfoRow label="Phí nội địa VN (GHN)" value={deliveryMethod !== "delivery" ? money(0) : quoteLoading ? <Spin size="small" aria-label="Đang tính phí GHN" /> : hasShippingQuote ? money(quoteFee) : "Chưa xác định"} />
              <WizardInfoRow label="Phụ phí khác" value={money(paymentBreakdown.shippingSurcharge)} />
              <VoucherServiceRows breakdown={paymentBreakdown} />
              <div className="payment-vouchers__wizard-divider" />
              <WizardInfoRow label="Tổng tạm tính" value={deliveryMethod === "delivery" && (!hasShippingQuote || quoteLoading) ? "Chưa xác định" : money(provisionalTotal)} valueClassName="payment-vouchers__estimate-total" />
              {preview && <VoucherDeductions breakdown={paymentBreakdown} />}
              {!loading && (deliveryMethod === "pickup_at_warehouse" || shippingQuote) && preview &&
                <VoucherRemaining amount={paymentBreakdown.remainingAmount} />}
            </WizardInfoCard>
          </aside>
        </div>
      </Form>;
    }

    if (activeStep === 2) {
      const orderCodes = [...new Set(selectedPackages.map(getOrderCode).filter((code) => code !== "-"))];
      const trackingNumbers = selectedPackages.flatMap((item) => item.tracking_number_snapshot ? [item.tracking_number_snapshot] : []);
      const previewPackages = preview?.packages ?? [];
      const rateDescriptions = [...new Set(previewPackages.flatMap((item) => item.rate_description ? [item.rate_description] : []))];
      const pricingTypes = [...new Set(previewPackages.map((item) => priceTypeLabel(item.price_type)))];
      const warehouseInfo = getSelectedWarehouseInfo(selectedPackages);

      return <div className="payment-vouchers__finance-step">
        <div className="payment-vouchers__finance-grid">
          <WizardInfoCard title="Chi tiết tính tiền" icon={<CalculatorOutlined />}>
            <PaymentBreakdownGroup title="1. Tiền hàng" icon={<ShoppingOutlined />} tone="blue">
              <PaymentBreakdownRow label="Tiền hàng" value={paymentBreakdown.productAmount} />
              <PaymentBreakdownRow label="Phí mua hộ" value={paymentBreakdown.purchaseFee} />
              <PaymentBreakdownRow label="Phụ phí đơn hàng" value={paymentBreakdown.orderSurcharge} />
              <PaymentBreakdownRow label="Tổng giá trị đơn hàng" value={paymentBreakdown.orderTotal} strong total />
            </PaymentBreakdownGroup>
            {Boolean(preview?.china_domestic_shipping_items?.length) && <PaymentBreakdownGroup title="Phí vận chuyển nội địa Trung Quốc" icon={<TruckOutlined />} tone="blue">
              {preview?.china_domestic_shipping_items.map((fee) => (
                <PaymentBreakdownRow key={fee.purchase_id} label={fee.purchase_code} value={fee.amount_vnd} />
              ))}
            </PaymentBreakdownGroup>}
            <PaymentBreakdownGroup title="2. Cước vận chuyển" icon={<TruckOutlined />} tone="green">
              <PaymentBreakdownRow label="Cước Trung Quốc → Việt Nam" value={paymentBreakdown.weightShippingFee} />
              <PaymentBreakdownRow label="Phí nội địa Việt Nam" value={paymentBreakdown.localShippingFee} />
              <PaymentBreakdownRow label="Phụ phí vận chuyển" value={paymentBreakdown.shippingSurcharge} />
              <PaymentBreakdownRow label="Tổng phí vận chuyển" value={paymentBreakdown.shippingTotal} strong total />
            </PaymentBreakdownGroup>
            {!!preview?.customs_tax_batches?.length && <PaymentBreakdownGroup title="Thuế nhập khẩu và VAT" icon={<CalculatorOutlined />} tone="blue">
              <PaymentBreakdownRow label="Thuế nhập khẩu" value={toMoneyNumber(preview.import_duty_total)} />
              <PaymentBreakdownRow label="VAT nhập khẩu" value={toMoneyNumber(preview.import_vat_total)} />
              <PaymentBreakdownRow label="Tổng tiền thuế" value={toMoneyNumber(preview.import_duty_total) + toMoneyNumber(preview.import_vat_total)} strong total />
              <WizardInfoRow label="Nguồn thuế" value={<VoucherSummaryText values={preview.customs_tax_batches} />} />
            </PaymentBreakdownGroup>}
            <PaymentBreakdownGroup title="3. Phụ phí & giảm giá" icon={<CreditCardOutlined />} tone="purple">
              <PaymentBreakdownRow label="Phụ phí vận chuyển" value={paymentBreakdown.shippingSurcharge} />
              <PaymentBreakdownRow label="Giảm giá" value={paymentBreakdown.discountAmount} />
            </PaymentBreakdownGroup>
          </WizardInfoCard>

          <div className="payment-vouchers__finance-column">
            <WizardInfoCard title="Tổng hợp thanh toán" icon={<CalculatorOutlined />}>
              <PaymentBreakdownRow label="Tổng giá trị đơn hàng" value={paymentBreakdown.orderTotal} />
              <PaymentBreakdownRow label="Tổng phí vận chuyển" value={paymentBreakdown.shippingTotal} />
              <PaymentBreakdownRow label="Phí vận chuyển nội địa Trung Quốc" value={paymentBreakdown.foreignDomesticFee} />
              <VoucherServiceRows breakdown={paymentBreakdown} />
              <PaymentBreakdownRow label="Tổng phải trả" value={paymentBreakdown.totalPayable} strong total />
              <VoucherDeductions breakdown={paymentBreakdown} />
              <VoucherRemaining amount={paymentBreakdown.remainingAmount} />
            </WizardInfoCard>
            <WizardInfoCard title="Thông tin đơn hàng" icon={<InboxOutlined />}>
              <WizardInfoRow label="Mã đơn hàng" value={<VoucherSummaryText values={orderCodes} />} valueClassName="payment-vouchers__purple-value" />
              <WizardInfoRow label="Vận đơn" value={<VoucherSummaryText values={trackingNumbers} />} />
              <WizardInfoRow label="Số kiện hàng" value={selectedPackages.length + " kiện"} />
              <WizardInfoRow label="Cân thực tế" value={kg(selectedActualWeight)} />
              <WizardInfoRow label="Cân tính phí" value={kg(Number(selectedChargeableWeight.toFixed(2)))} />
              <WizardInfoRow label="Khung giá áp dụng" value={<VoucherSummaryText values={rateDescriptions} />} />
              <WizardInfoRow label="Kiểu tính giá" value={<VoucherSummaryText values={pricingTypes} />} />
            </WizardInfoCard>
            <WizardInfoCard title="Thông tin vận chuyển" icon={<TruckOutlined />}>
              {renderDeliverySummary(warehouseInfo)}
              <WizardInfoRow label="Phí vận chuyển theo cân" value={money(paymentBreakdown.weightShippingFee)} />
              {deliveryMethod === "delivery" && <WizardInfoRow label="Phí giao nội địa Việt Nam" value={money(paymentBreakdown.localShippingFee)} />}
            </WizardInfoCard>
            <WizardInfoCard title="Ghi chú tính tiền" icon={<InfoCircleOutlined />}>
              <Text>Giá trị được tính dựa trên thông tin đơn hàng, vận đơn và bảng giá hiện tại. Vui lòng kiểm tra kỹ trước khi tiếp tục.</Text>
            </WizardInfoCard>
          </div>
        </div>

        <WizardInfoCard title="Chi tiết tính cước từng vận đơn" icon={<OrderedListOutlined />}>
          <div className="payment-vouchers__finance-toolbar">
            <Button icon={<ReloadOutlined />} onClick={() => void refreshPreview()} loading={loading}>Tính lại tiền</Button>
          </div>
          <Table rowKey="id" pagination={false} dataSource={preview?.packages ?? []} size="middle" bordered scroll={{ x: 980 }} columns={[{ title: "Mã vận đơn", dataIndex: "tracking_number", width: 150 }, { title: "Cân thực tế", render: (_, item) => kg(toMoneyNumber(item.actual_weight)), align: "right", width: 110 }, { title: "Cân quy đổi", render: (_, item) => kg(toMoneyNumber(item.volumetric_weight)), align: "right", width: 110 }, { title: "Cân tính phí", render: (_, item) => kg(toMoneyNumber(item.chargeable_weight)), align: "right", width: 110 }, { title: "Khung giá áp dụng", render: (_, item) => item.rate_description ?? "-", width: 180 }, { title: "Đơn giá", render: (_, item) => item.price_type === "progressive" ? `Bình quân ${money(toMoneyNumber(item.unit_price))}` : money(toMoneyNumber(item.unit_price ?? item.price_per_kg)), align: "right", width: 120 }, { title: "Kiểu tính giá", render: (_, item) => priceTypeLabel(item.price_type), width: 120 }, { title: "Phụ phí", render: (_, item) => money(toMoneyNumber(item.additional_charge_amount)), align: "right", width: 110 }, { title: "Thành tiền", render: (_, item) => money(toMoneyNumber(item.total_amount)), align: "right", width: 120 }]} />
        </WizardInfoCard>
        <WizardInfoCard title="Phụ phí khác" icon={<DollarOutlined />}>
          {surcharges.map((item, index) => (
            <div key={index} className="payment-vouchers__surcharge-edit">
              <Select aria-label="Vận đơn áp dụng phụ phí" value={item.vn_package_id} placeholder="Theo phiếu" allowClear
                onChange={(value) => setSurcharges((rows) => rows.map((row, i) => i === index ? { ...row, vn_package_id: value } : row))}
                options={selectedPackages.map((pkg) => ({ value: pkg.id, label: pkg.tracking_number_snapshot }))}
              />
              <Select aria-label="Loại phụ phí" value={item.surcharge_type}
                onChange={(value) => setSurcharges((rows) => rows.map((row, i) => i === index ? { ...row, surcharge_type: value } : row))}
                options={[{ value: "packing", label: "Đóng gói" }, { value: "inspection", label: "Kiểm hàng" }, { value: "fragile", label: "Hàng dễ vỡ" }, { value: "heavy", label: "Hàng nặng" }, { value: "oversized", label: "Quá khổ" }, { value: "domestic_delivery", label: "Giao nội địa" }, { value: "other", label: "Khác" }]}
              />
              <InputNumber aria-label="Số tiền phụ phí" min={0} value={item.amount}
                onChange={(value) => setSurcharges((rows) => rows.map((row, i) => i === index ? { ...row, amount: toMoneyNumber(value) } : row))}
              />
              <Input aria-label="Ghi chú phụ phí" placeholder="Ghi chú" value={item.note}
                onChange={(event) => setSurcharges((rows) => rows.map((row, i) => i === index ? { ...row, note: event.target.value } : row))}
              />
              <Button aria-label="Bỏ phụ phí" icon={<DeleteOutlined />} onClick={() => setSurcharges((rows) => rows.filter((_, i) => i !== index))} />
            </div>
          ))}
          <div className="payment-vouchers__surcharge-footer">
            <Button icon={<PlusOutlined />} onClick={() => setSurcharges((rows) => [...rows, { surcharge_type: "other", amount: 0 }])}>Thêm phụ phí</Button>
            <Text>Tổng phụ phí vận chuyển: <Text strong>{money(paymentBreakdown.shippingSurcharge)}</Text></Text>
          </div>
        </WizardInfoCard>
      </div>;
    }

    if (activeStep === 3) return <Form form={form} layout="vertical" className="payment-vouchers__method-step">
      <Form.Item name="payment_method_expected" rules={[{ required: true, message: "Vui lòng chọn phương thức thanh toán" }]} className="payment-vouchers__method-hidden-field">
        <Radio.Group style={{ display: "none" }} options={[{ value: "bank_transfer", label: "Chuyển khoản" }, { value: "cash", label: "Tiền mặt" }, { value: "mixed", label: "Kết hợp" }]} />
      </Form.Item>

      <div className="payment-vouchers__finance-grid">
        <div className="payment-vouchers__finance-column">
          <WizardInfoCard title="Phương thức thanh toán" icon={<CreditCardOutlined />}>
          {checkout ? <><Tag color="blue">{checkoutPayment}</Tag><Text type="secondary">Kế thừa lựa chọn khách đã xác nhận khi gửi đơn.</Text></> : <>
          <Text type="secondary">Chọn phương thức bạn dự kiến sẽ thanh toán cho phiếu này.</Text>
          <div className="payment-vouchers__method-grid">
            {renderPaymentMethodCard({ value: "bank_transfer", title: "Chuyển khoản", description: "Thanh toán qua tài khoản ngân hàng", badge: "An toàn · Nhanh chóng", icon: <BankOutlined />, tone: "blue" })}
            {renderPaymentMethodCard({ value: "cash", title: "Tiền mặt", description: "Thanh toán bằng tiền mặt", badge: "Linh hoạt · Tiện lợi", icon: <DollarOutlined />, tone: "green" })}
            {renderPaymentMethodCard({ value: "mixed", title: "Kết hợp", description: "Kết hợp nhiều hình thức thanh toán", badge: "Linh hoạt · Chủ động", icon: <CreditCardOutlined />, tone: "purple" })}
          </div>
          <Form.Item shouldUpdate noStyle>{({ getFieldValue }) => {
            const selectedPaymentMethod = getFieldValue("payment_method_expected") ?? "bank_transfer";
            return selectedPaymentMethod !== "cash" ? <div className="payment-vouchers__method-notice">
              <InfoCircleOutlined />
              <div>
                <Text strong>Lưu ý quan trọng</Text>
                <ul>
                  <li>Vui lòng chuyển khoản đúng nội dung để hệ thống ghi nhận nhanh chóng.</li>
                  <li>Sau khi nhận được thanh toán, nhân viên sẽ cập nhật trạng thái phiếu theo quy trình hiện tại.</li>
                </ul>
              </div>
            </div> : null;
          }}</Form.Item>
          </>}
          </WizardInfoCard>
          <WizardInfoCard title="Thông tin thanh toán" icon={<BankOutlined />}>
            {checkout?.checkout_method === "cod" || checkout?.checkout_method === "pickup"
              ? checkout.checkout_method === "cod" ? <Space orientation="vertical">
                <Text strong>Thu hộ dự kiến {money(paymentBreakdown.remainingAmount)}</Text>
                <Text type="secondary">Số còn phải thu được xác nhận khi phát hành phiếu, sau khi áp dụng các khoản khấu trừ hợp lệ.</Text>
              </Space> : <Text>Kho xác minh người nhận và khoản thanh toán trước khi bàn giao.</Text>
              : <Form.Item shouldUpdate noStyle>{({ getFieldValue }) => {
              const selectedPaymentMethod = getFieldValue("payment_method_expected") ?? "bank_transfer";
              const shouldShowBankInfo = ["bank_transfer", "mixed"].includes(selectedPaymentMethod);

              if (!shouldShowBankInfo) {
                return <div className="payment-vouchers__cash-card">
                  <DollarOutlined />
                  <div>
                    <Text strong>Thanh toán bằng tiền mặt</Text>
                    <ul>
                      <li>Thanh toán trực tiếp tại kho hoặc với nhân viên phụ trách.</li>
                      <li>Kiểm tra số tiền trước khi xác nhận.</li>
                      <li>Phiếu sẽ được cập nhật trạng thái theo quy trình hiện tại.</li>
                    </ul>
                  </div>
                </div>;
              }

              return <>
                <div className="payment-vouchers__bank-heading"><BankOutlined /><Text strong>Thông tin chuyển khoản</Text></div>
                {selectedPaymentMethod === "mixed" && <Text>Phương thức kết hợp sử dụng thông tin chuyển khoản bên dưới và phần còn lại theo quy trình thu tiền hiện tại.</Text>}
                <div className="payment-vouchers__bank-info-box">
                  <MethodInfoRow label="Ngân hàng" value={paymentAccount?.bank_name} />
                  <MethodInfoRow label="Số tài khoản" value={paymentAccount?.account_number} copyable />
                  <MethodInfoRow label="Chủ tài khoản" value={paymentAccount?.account_holder} />
                  <MethodInfoRow label="Nội dung chuyển khoản" value={transferContent} copyable />
                </div>
                {!paymentAccount && <Text type="danger">Chưa cấu hình tài khoản nhận tiền mặc định đang hoạt động.</Text>}
              </>;
            }}</Form.Item>}
          </WizardInfoCard>

          <WizardInfoCard title="Ghi chú thanh toán" icon={<FileTextOutlined />}>
            <Form.Item name="note" className="payment-vouchers__payment-note">
              <Input.TextArea aria-label="Ghi chú thanh toán" rows={3} showCount placeholder="Nhập ghi chú (nếu có)..." />
            </Form.Item>
          </WizardInfoCard>
        </div>

        <WizardInfoCard title="Tổng quan thanh toán" icon={<CalculatorOutlined />}>
          <PaymentBreakdownRow label="Tiền hàng" value={paymentBreakdown.productAmount} />
              <PaymentBreakdownRow label="Phí mua hộ" value={paymentBreakdown.purchaseFee} />
          <VoucherShippingRows breakdown={paymentBreakdown} />
          <VoucherServiceRows breakdown={paymentBreakdown} />
              <PaymentBreakdownRow label="Tổng phải trả" value={paymentBreakdown.totalPayable} strong total />
          <VoucherDeductions breakdown={paymentBreakdown} />
          <VoucherRemaining amount={paymentBreakdown.remainingAmount} />
        </WizardInfoCard>
      </div>
    </Form>;

    const trackingNumbers = selectedPackages
      .map((item) => item.tracking_number_snapshot)
      .filter((value): value is string => Boolean(value));
    const noteValue = String(form.getFieldValue("note") ?? "").trim();
    const packageCountText = selectedPackages.length.toLocaleString("vi-VN") + " kiện";
    const packageDetailAction = trackingNumbers.length > 0 ? (
      <Popover
        trigger="click"
        title="Danh sách vận đơn"
        content={<Space direction="vertical" size={6}>{trackingNumbers.map((trackingNumber) => <PaymentCode key={trackingNumber}>{trackingNumber}</PaymentCode>)}</Space>}
      >
        <Button type="link" className="payment-vouchers__confirm-detail-link">
          Xem chi tiết <RightOutlined />
        </Button>
      </Popover>
    ) : null;
    const method = form.getFieldValue("payment_method_expected") ?? "bank_transfer";
    const paymentMethodLabel = method === "cash" ? "Tiền mặt" : method === "mixed" ? "Kết hợp" : "Chuyển khoản";

    return <div className="payment-vouchers__finance-step">
      <div className="payment-vouchers__confirm-banner">
        <FileDoneOutlined />
        <div>
          <Text strong>Xác nhận thông tin tạo phiếu</Text>
          <Text>Vui lòng kiểm tra lại toàn bộ thông tin trước khi hoàn tất tạo phiếu thanh toán.</Text>
        </div>
      </div>

      <div className="payment-vouchers__finance-grid">
        <div className="payment-vouchers__finance-column">
          <WizardInfoCard title="Thông tin khách hàng" icon={<UserOutlined />}>
            <WizardInfoRow label="Khách hàng" value={customer?.name} />
            <WizardInfoRow label="Số điện thoại" value={customer?.phone} />
            <WizardInfoRow label="Ghi chú" value={noteValue || <em>Không có</em>} />
          </WizardInfoCard>
          <WizardInfoCard title="Thông tin giao nhận" icon={<TruckOutlined />}>
            {renderDeliverySummary(getSelectedWarehouseInfo(selectedPackages))}
            {deliveryMethod === "delivery" && form.getFieldValue("delivery_note") && <WizardInfoRow label="Ghi chú giao hàng" value={form.getFieldValue("delivery_note")} />}
          </WizardInfoCard>
          <WizardInfoCard title={`Danh sách vận đơn / kiện hàng (${selectedPackages.length})`} icon={<InboxOutlined />}>
            {renderPackageTable()}
            {packageDetailAction && <div className="payment-vouchers__finance-toolbar">
              <Text type="secondary">{packageCountText}</Text>{packageDetailAction}
            </div>}
          </WizardInfoCard>
          <WizardInfoCard title="Thông tin kiện hàng & kích thước" icon={<InboxOutlined />}>
            <div className="payment-vouchers__dimension-grid">
              <WizardFieldValue label="Số kiện" value={selectedPackages.length} />
              <WizardFieldValue label="Cân thực tế" value={kg(selectedActualWeight)} />
              <WizardFieldValue label="Cân tính phí" value={kg(Number(selectedChargeableWeight.toFixed(2)))} />
              <WizardFieldValue label="Dài (cm)" value={form.getFieldValue("length_cm")} />
              <WizardFieldValue label="Rộng (cm)" value={form.getFieldValue("width_cm")} />
              <WizardFieldValue label="Cao (cm)" value={form.getFieldValue("height_cm")} />
            </div>
          </WizardInfoCard>
        </div>

        <div className="payment-vouchers__finance-column">
          <WizardInfoCard title="Tổng số tiền phải thanh toán" icon={<WalletOutlined />}>
            <VoucherRemaining amount={paymentBreakdown.remainingAmount} confirmation />
          </WizardInfoCard>
          <WizardInfoCard title="Chi tiết tính tiền" icon={<CalculatorOutlined />}>
            <PaymentBreakdownRow label="Tiền hàng" value={paymentBreakdown.productAmount} />
              <PaymentBreakdownRow label="Phí mua hộ" value={paymentBreakdown.purchaseFee} />
            <VoucherShippingRows breakdown={paymentBreakdown} />
            <PaymentBreakdownRow label="Tổng phí vận chuyển" value={paymentBreakdown.shippingTotal} />
            <VoucherServiceRows breakdown={paymentBreakdown} />
              <PaymentBreakdownRow label="Tổng phải trả" value={paymentBreakdown.totalPayable} strong total />
            <VoucherDeductions breakdown={paymentBreakdown} showUnsigned />
          </WizardInfoCard>
          <WizardInfoCard title="Thông tin phiếu" icon={<FileTextOutlined />}>
            <WizardInfoRow label="Mã phiếu dự kiến" value="Tự động tạo" />
            <WizardInfoRow label="Ngày tạo phiếu" value={formatDateTime(new Date().toISOString())} />
            <WizardInfoRow label="Loại phiếu" value={<StatusBadge label={getVoucherTypeLabel("shipping")} tone="info" />} />
            <WizardInfoRow label="Nhân viên tạo" value={identity?.name} />
            <WizardInfoRow label="Trạng thái" value={<StatusBadge label={statusLabels.waiting_payment.text} tone="warning" />} />
          </WizardInfoCard>
          <WizardInfoCard title="Hình thức thanh toán" icon={<CreditCardOutlined />}>
            <WizardInfoRow label="Phương thức" value={paymentMethodLabel} />
            {method !== "cash" && <>
              <WizardInfoRow label="Ngân hàng" value={paymentAccount?.bank_name} />
              <WizardInfoRow label="Số tài khoản" value={paymentAccount?.account_number} />
              <WizardInfoRow label="Chủ tài khoản" value={paymentAccount?.account_holder} />
            </>}
          </WizardInfoCard>
        </div>
      </div>

      <div className="payment-vouchers__confirm-alert">
        <InfoCircleOutlined />
        <div>
          <Text strong>Lưu ý quan trọng</Text>
          <Text>Sau khi xác nhận, hệ thống sẽ tạo phiếu thanh toán với trạng thái “Chờ thanh toán”.</Text>
          <Text>Bạn có thể xem và quản lý phiếu tại danh sách phiếu thanh toán.</Text>
        </div>
      </div>
    </div>;
  };

  const hasDeliveryFields = ["receiver_name", "receiver_phone", "province_id", "district_id", "ward_code", "address_line", "carrier", "length_cm", "width_cm", "height_cm"]
    .every((key) => String((wizardValues as Record<string, unknown>)[key] ?? "").trim().length > 0);
  const pendingChinaFees = preview?.china_domestic_shipping_pending ?? [];
  const canContinueCurrentStep = canCreate && (activeStep < 2 || pendingChinaFees.length === 0) && (activeStep === 0 || deliveryMethod === "pickup_at_warehouse" || (hasDeliveryFields && hasShippingQuote && !quoteLoading));
  const blockedReason = !canCreate
    ? (selectedPackages.length === 0 ? "Chọn ít nhất một vận đơn." : "Các vận đơn phải thuộc cùng một khách hàng.")
    : activeStep >= 2 && pendingChinaFees.length > 0
      ? `Chưa xác định phí ship nội địa Trung Quốc cho ${pendingChinaFees.join(", ")}. Hãy cập nhật đơn mua rồi tính lại.`
    : activeStep === 1 && !canContinueCurrentStep
      ? (!hasDeliveryFields ? "Hoàn tất địa chỉ, đơn vị vận chuyển và kích thước kiện." : "Tính phí vận chuyển để tiếp tục.")
      : null;

  return <div className="payment-vouchers">
    <PaymentPageHeader
      canCreate={canCreate && !taxChecking}
      loading={loading}
      onCreate={openWizard}
      onRefresh={() => void loadData()}
    />

    <PaymentSummaryCards
      totalPackages={eligibleTaxPackages.length}
      actualWeight={totalEligibleActualWeight}
      chargeableWeight={totalEligibleChargeableWeight}
      selectedCount={selectedPackages.length}
    />

    <Card className="payment-vouchers__card">
      <SectionHeader title="Danh sách vận đơn chờ lập phiếu" />
      {eligibleError && <Alert type="error" showIcon title={eligibleError} action={<Button onClick={() => void loadData()}>Thử lại</Button>} />}
      <PaymentToolbar loading={eligibleLoading} onRefresh={() => void loadData()} />
      <EligibleShipmentTable
        columns={packageColumns}
        dataSource={packages}
        loading={eligibleLoading || taxChecking}
        selectedKeys={selectedPackages.map(({ id }) => id)}
        selectedCount={selectedPackages.length}
        canCreate={canCreate && !taxChecking}
        onSelectionChange={setSelectedKeys}
        onCreate={openWizard}
      />
    </Card>

    {voucherError && <Alert type="error" showIcon title={voucherError} action={<Button onClick={() => void loadData()}>Thử lại</Button>} />}
    <PaymentVoucherSection
      activeKey={activeVoucherTab}
      columns={voucherColumns}
      dataSource={voucherError ? [] : vouchers}
      loading={voucherLoading}
      onTabChange={setActiveVoucherTab}
    />

    <Can permission="payment_vouchers.read"><PaymentCollectionReviews /></Can>
    <Can permission="payments.read"><GhnCodQaPanel /></Can>

    <Modal
      className="payment-vouchers__wizard-modal"
      title={<div className="payment-vouchers__modal-heading"><div className="payment-vouchers__modal-title"><span className="payment-vouchers__modal-title-icon"><FileTextOutlined /></span><div className="payment-vouchers__modal-title-copy"><Text strong>Tạo phiếu thanh toán</Text><Text type="secondary">Xác nhận thông tin và hoàn tất tạo phiếu thanh toán</Text></div></div><VoucherStepper activeStep={activeStep} /></div>}
      open={wizardOpen}
      width="min(1100px, calc(100vw - var(--voucher-modal-inset, 48px)))"
      onCancel={() => setWizardOpen(false)}
      centered
      destroyOnHidden
      zIndex={1000}
      getContainer={getPaymentVoucherModalContainer}
      keyboard={!addressPickerOpen && !addressEditorOpen}
      mask={{ closable: !addressPickerOpen && !addressEditorOpen }}
      footer={<div className="payment-vouchers__wizard-footer">
        <div className="payment-vouchers__wizard-footer-status">
          {blockedReason
            ? <span role="status">{blockedReason}</span>
            : activeStep > 1 && preview && !loading && <span>
                Còn phải thu <strong>{money(paymentBreakdown.remainingAmount)}</strong>
              </span>}
        </div>
        <div className="payment-vouchers__wizard-footer-actions">
          <Button icon={<ArrowLeftOutlined />} onClick={() => activeStep === 0 ? setWizardOpen(false) : setActiveStep((step) => step - 1)}>{activeStep === 0 ? "Hủy" : "Quay lại"}</Button>
          {activeStep < 4
            ? <Button type="primary" icon={<ArrowRightOutlined />} disabled={!canContinueCurrentStep} loading={loading} onClick={() => void handleNext().catch(() => undefined)}>Tiếp tục</Button>
            : <Button type="primary" icon={<CheckOutlined />} disabled={!canCreate || submitLoading || pendingChinaFees.length > 0} loading={submitLoading} onClick={() => void handleCreate()}>Xác nhận tạo phiếu</Button>}
        </div>
      </div>}
    >
      <div ref={wizardContentRef}>{renderStep()}</div>
    </Modal>

    <Modal title="Chọn địa chỉ giao hàng" open={addressPickerOpen} onCancel={() => { if (!addressEditorOpen) setAddressPickerOpen(false); }} footer={null} width={620} destroyOnHidden zIndex={1100} getContainer={getPaymentVoucherModalContainer} keyboard={!addressEditorOpen} mask={{ closable: !addressEditorOpen }}>
      <Radio.Group className="payment-vouchers__address-list" value={selectedAddress?.id} onChange={(event) => {
        const address = customerAddresses.find((item) => item.id === event.target.value);
        if (address) { void applyDeliveryAddress(address); setAddressPickerOpen(false); }
      }}>
        {customerAddresses.map((address) => <Radio key={address.id} value={address.id} className="payment-vouchers__address-choice">
          <span className="payment-vouchers__address-choice-title"><strong>{address.label || "Địa chỉ giao hàng"}</strong>{address.is_default ? <Tag color="green">Mặc định</Tag> : null}</span>
          <span>{address.receiver_name} - {address.receiver_phone}</span>
          <span>{address.full_address}</span>
        </Radio>)}
      </Radio.Group>
      <Button type="dashed" block icon={<PlusOutlined />} onClick={() => void openAddressEditor()}>Thêm địa chỉ mới</Button>
    </Modal>

    <Modal
      rootClassName="payment-vouchers__address-modal"
      title={editingAddress?.id ? "Chỉnh sửa địa chỉ" : "Thêm địa chỉ giao hàng"}
      open={addressEditorOpen}
      onCancel={() => setAddressEditorOpen(false)}
      onOk={() => void saveAddressEditor()}
      okText={editingAddress?.id ? "Lưu thay đổi" : "Dùng địa chỉ này"}
      confirmLoading={addressSaving}
      okButtonProps={{ disabled: ghnLocationLoading || Boolean(ghnLocationError) }}
      width={760}
      centered
      forceRender
      afterOpenChange={(open) => { if (open) addressForm.setFieldsValue(addressEditorValuesRef.current); }}
      zIndex={1200}
      getContainer={getPaymentVoucherModalContainer}
      styles={{ body: { maxHeight: "calc(100vh - 220px)", overflowY: "auto" } }}
    >
      <Form form={addressForm} layout="vertical" preserve={false}>
        {ghnLocationError && <Alert type="error" showIcon message={ghnLocationError} action={<Button size="small" onClick={() => void loadEditorLocations(
          positiveGhnId(addressForm.getFieldValue("province_id")), positiveGhnId(addressForm.getFieldValue("district_id")),
        )}>Thử lại</Button>} />}
        <Form.Item name="label" label="Nhãn địa chỉ" rules={[{ required: true, whitespace: true, message: "Nhập nhãn địa chỉ" }]}><Input placeholder="Ví dụ: Nhà riêng, Công ty, Kho hàng" /></Form.Item>
        <div className="payment-vouchers__two-field-grid">
          <Form.Item name="receiver_name" label="Người nhận" rules={[{ required: true, whitespace: true, message: "Nhập người nhận" }]}><Input prefix={<UserOutlined />} /></Form.Item>
          <Form.Item name="receiver_phone" label="Số điện thoại" rules={[{ required: true, whitespace: true, message: "Nhập số điện thoại" }, { pattern: /^(?:\+?84|0)[0-9]{9,10}$/, message: "Số điện thoại chưa đúng định dạng" }]}><Input prefix={<PhoneOutlined />} /></Form.Item>
        </div>
        <div className="payment-vouchers__three-field-grid">
          <Form.Item name="province_id" label="Tỉnh/Thành phố" rules={[{ required: true, message: "Chọn tỉnh/thành" }]}><Select showSearch optionFilterProp="label" loading={ghnLocationLoading} options={ghnProvinces.map((item) => ({ value: item.province_id, label: item.name }))} onChange={(value) => void selectEditorProvince(value)} /></Form.Item>
          <Form.Item name="district_id" label="Quận/Huyện" rules={[{ required: true, message: "Chọn quận/huyện" }]}><Select showSearch optionFilterProp="label" loading={ghnLocationLoading} disabled={!addressForm.getFieldValue("province_id")} options={editorDistricts.map((item) => ({ value: item.district_id, label: item.name }))} onChange={(value) => void selectEditorDistrict(value)} /></Form.Item>
          <Form.Item name="ward_code" label="Phường/Xã" rules={[{ required: true, message: "Chọn phường/xã" }]}><Select showSearch optionFilterProp="label" loading={ghnLocationLoading} disabled={!addressForm.getFieldValue("district_id")} options={editorWards.map((item) => ({ value: item.ward_code, label: item.name }))} /></Form.Item>
        </div>
        <Form.Item name="address_line" label="Địa chỉ chi tiết" rules={[{ required: true, whitespace: true, message: "Nhập địa chỉ chi tiết" }]}><Input prefix={<EnvironmentOutlined />} placeholder="Số nhà, tên đường..." /></Form.Item>
        <Form.Item name="delivery_note" label="Ghi chú giao hàng"><Input placeholder="Ví dụ: Giao giờ hành chính" /></Form.Item>
        <Space direction="vertical">
          <Form.Item name="save_for_later" valuePropName="checked" noStyle><Checkbox disabled={Boolean(editingAddress?.id)}>Lưu địa chỉ này cho lần sau</Checkbox></Form.Item>
          <Form.Item name="is_default" valuePropName="checked" noStyle><Checkbox disabled={!saveAddressForLater && !editingAddress?.id} onChange={(event) => { if (event.target.checked) addressForm.setFieldValue("save_for_later", true); }}>Đặt làm địa chỉ mặc định</Checkbox></Form.Item>
        </Space>
      </Form>
    </Modal>

    <Modal
      className="payment-vouchers__success-modal"
      open={Boolean(successVoucher)}
      width="min(620px, 92vw)"
      centered
      onCancel={() => setSuccessVoucher(null)}
      title={<div className="payment-vouchers__success-heading">
        <div className="payment-vouchers__success-mark" aria-hidden="true"><CheckOutlined /></div>
        <h2>Tạo phiếu thanh toán thành công!</h2>
        <p>Phiếu thanh toán đã được tạo và ghi nhận vào hệ thống.</p>
        {successVoucher?.voucher_code && <div className="payment-vouchers__success-code">
          <FileDoneOutlined aria-hidden="true" /><span title={successVoucher.voucher_code}>{successVoucher.voucher_code}</span>
        </div>}
      </div>}
      footer={<div className="payment-vouchers__success-actions">
        <Button onClick={() => setSuccessVoucher(null)}>Đóng</Button>
        <Button type="primary" icon={<FileTextOutlined />} onClick={() => successVoucher && navigate(`/payment-vouchers/${successVoucher.id}`)}>
          Xem chi tiết phiếu <ArrowRightOutlined aria-hidden="true" />
        </Button>
      </div>}
    >
      {successVoucher && <>
        <div className="payment-vouchers__success-customer">
          <h3><UserOutlined aria-hidden="true" /> Thông tin khách hàng</h3>
          <Tooltip title={successVoucher.customer?.name} trigger={["hover", "focus"]}>
            <strong tabIndex={successVoucher.customer?.name ? 0 : undefined}>{successVoucher.customer?.name || "—"}</strong>
          </Tooltip>
        </div>
        <section className="payment-vouchers__success-overview">
          <h3><CalculatorOutlined aria-hidden="true" /> Tổng quan thanh toán</h3>
          <dl>
            <div><dt>Tổng giá trị đơn hàng</dt><dd>{money(successVoucher.base_amount_vnd)}</dd></div>
            <div><dt>Phí mua hộ</dt><dd>{money(successVoucher.items.filter((item) => item.item_type === "purchase_fee").reduce((sum, item) => sum + Number(item.amount), 0))}</dd></div>
            <div><dt>Tổng trước khấu trừ</dt><dd>{money(successVoucher.subtotal)}</dd></div>
            <div><dt>Tiền cọc được khấu trừ</dt><dd className="payment-vouchers__success-deposit">{money(successVoucher.deposit_applied)}</dd></div>
            <div><dt>Tiền dư áp dụng</dt><dd className="payment-vouchers__success-credit">{money(successVoucher.customer_credit_applied)}</dd></div>
            <div><dt>Số tiền cần thanh toán</dt><dd>{money(successVoucher.total_amount)}</dd></div>
            <div><dt>Đã thanh toán</dt><dd>{money(successVoucher.paid_amount)}</dd></div>
            <div className="payment-vouchers__success-remaining">
              <dt><WalletOutlined aria-hidden="true" /> Còn phải trả</dt><dd>{money(successVoucher.remaining_amount)}</dd>
            </div>
          </dl>
        </section>
        <div className="payment-vouchers__success-status">
          <InfoCircleOutlined aria-hidden="true" />
          <span>Trạng thái:</span>
          <StatusBadge label={statusLabels[successVoucher.status]?.text ?? successVoucher.status} tone={statusToneMap[successVoucher.status] ?? "neutral"} />
        </div>
      </>}
    </Modal>
  </div>;
};
