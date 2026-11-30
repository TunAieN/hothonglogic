import { Alert, Empty, Skeleton, Table, Tag, Typography } from "antd";
import type { TableColumnsType } from "antd";
import { Link } from "react-router";
import { formatDateTime, paymentMethodLabels } from "../../invoices/invoiceUtils";
import { formatVnd } from "../../../shared/utils/currency";
import type { PaymentTransaction, PaymentVoucher } from "../../payment-vouchers/types";

type VoucherTransactionRow = PaymentTransaction & { voucherId: string; voucherCode: string };

const columns: TableColumnsType<VoucherTransactionRow> = [
  { title: "Phiếu thanh toán", width: 128, render: (_, row) => <Link to={`/payment-vouchers/${row.voucherId}`}>{row.voucherCode}</Link> },
  { title: "Số tiền", dataIndex: "amount", align: "right", width: 106, render: (value: number) => formatVnd(value) },
  { title: "Phương thức", dataIndex: "payment_method", width: 124, render: (value: keyof typeof paymentMethodLabels) => paymentMethodLabels[value] ?? value },
  { title: "Thời gian", dataIndex: "received_at", width: 120, render: (value: string) => formatDateTime(value) },
  { title: "Trạng thái", dataIndex: "status", width: 102, render: (value: string) => value === "confirmed"
    ? <Tag color="success">Đã xác nhận</Tag> : value === "cancelled" ? <Tag color="error">Đã hủy</Tag> : <Tag>{value || "—"}</Tag> },
  { title: "Mã tham chiếu", width: 112, render: (_, row) => row.bank_transaction_code || row.transaction_code || "—" },
];

export function CustomerVoucherHistory({ vouchers, error }: { vouchers?: PaymentVoucher[]; error?: string }) {
  if (error) return <Alert type="error" showIcon title={error} />;
  if (!vouchers) return <Skeleton active title={false} paragraph={{ rows: 3 }} />;
  const rows = vouchers.flatMap((voucher) => (voucher.transactions ?? []).map((transaction) => ({
    ...transaction, voucherId: voucher.id, voucherCode: voucher.voucher_code,
  }))).sort((a, b) => Date.parse(b.received_at) - Date.parse(a.received_at));

  return <>
    {vouchers.length === 100 && <Typography.Text type="secondary">Giao dịch của 100 phiếu gần nhất.</Typography.Text>}
    <Table<VoucherTransactionRow> size="small" rowKey="id" dataSource={rows} columns={columns}
      scroll={{ x: 700 }} pagination={{ pageSize: 5, hideOnSinglePage: true }}
      locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có giao dịch thanh toán" /> }} />
  </>;
}
