import { Link, useNavigate, useParams } from "react-router";
import { useEffect, useState } from "react";
import { Alert, Breadcrumb, Button, Card, Descriptions, Dropdown, Empty, Result, Skeleton, Space, Table, Tabs, Tag, Timeline, Typography, message } from "antd";
import type { ColumnsType } from "antd/es/table";
import {
  ArrowLeftOutlined,
  BankOutlined,
  CalendarOutlined,
  CheckCircleOutlined,
  ClockCircleOutlined,
  CreditCardOutlined,
  DownloadOutlined,
  FileTextOutlined,
  PaperClipOutlined,
  MoreOutlined,
  PrinterOutlined,
  SendOutlined,
  UserOutlined,
  WalletOutlined,
} from "@ant-design/icons";
import type { Invoice, InvoiceActivity, InvoiceItem, InvoicePayment } from "./types";
import { fetchInvoice } from "./api";
import { formatDate, formatDateTime, getOverdueDays, invoiceTypeLabels, money, paymentMethodLabels, safeText } from "./invoiceUtils";
import { InvoiceStatusTag } from "./InvoiceStatusTag";
import { DetailMetric } from "../../components/admin-detail/DetailMetric";
import { FinancialPositionCard } from '../payment-vouchers/FinancialPositionCard';
import "./invoice-pages.css";

const { Text, Title } = Typography;

const developmentMessage = () => message.info("Chức năng đang được phát triển.");

export const InvoiceDetailPage = () => {
  const navigate = useNavigate();
  const { id } = useParams();
  const [invoice, setInvoice] = useState<Invoice | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!id) {
      setError("Không tìm thấy mã hóa đơn trên URL.");
      setLoading(false);
      return;
    }

    const loadInvoice = async () => {
      setLoading(true);
      try {
        const data = await fetchInvoice(id);
        setInvoice(data);
        setError(data ? null : "Không tìm thấy hóa đơn.");
      } catch (loadError) {
        setError(loadError instanceof Error ? loadError.message : "Không thể tải chi tiết hóa đơn.");
      } finally {
        setLoading(false);
      }
    };

    void loadInvoice();
  }, [id]);

  if (loading) {
    return <div className="admin-detail"><Skeleton active paragraph={{ rows: 12 }} /></div>;
  }

  if (error || !invoice) {
    return <Result status="404" title={error ?? "Không tìm thấy hóa đơn"} extra={<Button onClick={() => navigate("/invoices")}>Quay lại danh sách</Button>} />;
  }

  const overdueDays = getOverdueDays(invoice);
  const subtotal = invoice.items.reduce((sum, item) => sum + item.total_amount, 0);

  const itemColumns: ColumnsType<InvoiceItem> = [
    { title: "STT", width: 72, render: (_value, _record, index) => index + 1 },
    { title: "Nội dung", dataIndex: "description" },
    { title: "Số lượng", dataIndex: "quantity", align: "right", width: 110 },
    { title: "Đơn giá", dataIndex: "unit_price", align: "right", width: 150, render: (value: number) => money(value) },
    { title: "Thành tiền", dataIndex: "total_amount", align: "right", width: 160, render: (value: number) => money(value) },
  ];

  const paymentColumns: ColumnsType<InvoicePayment> = [
    { title: "Mã phiếu thanh toán", dataIndex: "voucher_code", width: 145, render: (code: string) => invoice.payment_voucher_id ? <Link to={`/payment-vouchers/${invoice.payment_voucher_id}`}>{code}</Link> : code },
    { title: "Thời gian", dataIndex: "paid_at", width: 150, render: (value: string) => formatDateTime(value) },
    { title: "Phương thức", dataIndex: "payment_method", width: 140, render: (value: InvoicePayment["payment_method"]) => paymentMethodLabels[value] },
    { title: "Số tiền", dataIndex: "amount", align: "right", width: 150, render: (value: number) => money(value) },
    { title: "Mã giao dịch", dataIndex: "transaction_code", width: 160, render: (value?: string | null) => safeText(value) },
    { title: "Trạng thái", dataIndex: "status", width: 110, render: (value: InvoicePayment["status"]) => value === "success" ? <Tag color="success">Thành công</Tag> : value === "failed" ? <Tag color="error">Đã hủy</Tag> : <Tag color="warning">Chờ xác nhận</Tag> },
    { title: "Người xác nhận", dataIndex: "confirmed_by", width: 150, render: (value?: string | null) => safeText(value) },
  ];

  const timelineItems = [...invoice.activities].reverse().map((activity: InvoiceActivity) => ({
    color: activity.tone === "green" ? "green" : activity.tone === "red" ? "red" : activity.tone === "orange" ? "orange" : "blue",
    children: (
      <div className="invoice-activity-item">
        <Text strong>{activity.title}</Text>
        <div className="invoice-muted invoice-small-text">{activity.actor} • {formatDateTime(activity.occurred_at)}</div>
      </div>
    ),
  }));

  return (
    <div className="invoice-page invoice-detail-page admin-detail">
      <Breadcrumb items={[{ title: "Tài chính" }, { title: <Link to="/invoices">Hóa đơn</Link> }, { title: "Chi tiết hóa đơn" }]} />
      <div className="invoice-page__header invoice-detail-header">
        <Space align="start">
          <Button icon={<ArrowLeftOutlined />} onClick={() => navigate("/invoices")}>Quay lại</Button>
          <div>
            <Title level={2} className="invoice-page__title">Chi tiết hóa đơn</Title>
            <Space wrap>
              <Text strong>{invoice.invoice_code}</Text>
              <InvoiceStatusTag status={invoice.status} rawStatus={invoice.backend_status} />
            </Space>
          </div>
        </Space>
        <Space wrap className="invoice-page__actions">
          <Button icon={<PrinterOutlined />} onClick={developmentMessage}>In hóa đơn</Button>
          <Button icon={<DownloadOutlined />} onClick={developmentMessage}>Tải PDF</Button>
          <Button type="primary" icon={<SendOutlined />} onClick={developmentMessage}>Gửi hóa đơn</Button>
          <Dropdown trigger={["click"]} menu={{ items: [{ key: "edit", label: "Chỉnh sửa", onClick: developmentMessage }, { key: "cancel", label: "Hủy hóa đơn", danger: true, onClick: developmentMessage }] }}>
            <Button icon={<MoreOutlined />} aria-label="Mở menu hành động khác" />
          </Dropdown>
        </Space>
      </div>

      {overdueDays > 0 && (
        <Alert type="error" showIcon className="invoice-alert" message={`Hóa đơn đã quá hạn ${overdueDays} ngày.`} />
      )}

      <div className="detail-metrics">
        <DetailMetric icon={<WalletOutlined />} label="Tổng tiền" value={money(invoice.total_amount)} />
        <DetailMetric icon={<CheckCircleOutlined />} label="Đã thanh toán" value={money(invoice.paid_amount)} tone="green" />
        <DetailMetric icon={<CreditCardOutlined />} label="Còn phải thu" value={money(invoice.remaining_amount)} tone={invoice.remaining_amount > 0 ? "red" : "green"} />
        <DetailMetric icon={<CalendarOutlined />} label="Ngày đến hạn" value={formatDate(invoice.due_at)} />
      </div>

      {invoice.financial_position && <FinancialPositionCard voucher={{financial_position:invoice.financial_position,financial_adjustments:invoice.financial_adjustments,invoice:{invoice_code:invoice.invoice_code}}} />}
      <div className="invoice-detail-grid">
        <main className="invoice-detail-main">
          <div className="invoice-detail-info-grid">
            <Card title={<><FileTextOutlined />Thông tin hóa đơn</>} className="invoice-card">
              <Descriptions column={1} size="small" items={[
                { key: "code", label: "Mã hóa đơn", children: <Text copyable strong>{invoice.invoice_code}</Text> },
                { key: "type", label: "Loại hóa đơn", children: invoiceTypeLabels[invoice.invoice_type] },
                { key: "issued", label: "Ngày phát hành", children: formatDateTime(invoice.issued_at) },
                { key: "due", label: "Ngày đến hạn", children: formatDate(invoice.due_at) },
                { key: "order", label: "Mã đơn hàng", children: invoice.order_id && invoice.order_code ? <Link to={`/orders/show/${invoice.order_id}`}>{invoice.order_code}</Link> : safeText(invoice.order_code) },
                { key: "creator", label: "Người tạo", children: invoice.created_by },
                { key: "note", label: "Ghi chú nội bộ", children: safeText(invoice.note) },
              ]} />
            </Card>

            <Card title={<><UserOutlined />Thông tin khách hàng</>} className="invoice-card">
              <Descriptions column={1} size="small" items={[
                { key: "name", label: "Tên khách hàng", children: invoice.customer.id ? <Link to={`/customers/show/${invoice.customer.id}`}>{invoice.customer.name}</Link> : invoice.customer.name },
                { key: "code", label: "Mã khách hàng", children: invoice.customer.customer_code },
                { key: "phone", label: "Số điện thoại", children: safeText(invoice.customer.phone) },
                { key: "email", label: "Email", children: safeText(invoice.customer.email) },
                { key: "address", label: "Địa chỉ", children: safeText(invoice.customer.address) },
                { key: "tax", label: "Mã số thuế", children: safeText(invoice.customer.tax_code) },
                { key: "company", label: "Tên công ty", children: safeText(invoice.customer.company_name) },
              ]} />
            </Card>
          </div>

          <Card title={<><FileTextOutlined />Chi tiết các khoản phí</>} className="invoice-card invoice-detail-items">
            <Table<InvoiceItem> size="small" columns={itemColumns} dataSource={invoice.items} rowKey="id" pagination={false} scroll={{ x: 580 }} />
            <div className="invoice-total-box">
              <div><span>Tạm tính</span><strong>{money(subtotal)}</strong></div>
              <div><span>Giảm giá</span><strong>-{money(invoice.discount_amount)}</strong></div>
              <div><span>Thuế VAT</span><strong>{money(invoice.tax_amount)}</strong></div>
              <div className="invoice-total-box__strong"><span>Tổng cộng</span><strong>{money(invoice.total_amount)}</strong></div>
              <div><span>Đã thanh toán</span><strong>{money(invoice.paid_amount)}</strong></div>
              <div className="invoice-total-box__due"><span>Còn phải thu</span><strong>{money(invoice.remaining_amount)}</strong></div>
            </div>
          </Card>

          <Card title={<><BankOutlined />Lịch sử thanh toán</>} className="invoice-card invoice-detail-payments">
            <Table<InvoicePayment>
              size="small"
              columns={paymentColumns}
              dataSource={invoice.payments}
              rowKey="id"
              pagination={false}
              scroll={{ x: 790 }}
              locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có giao dịch thanh toán cho hóa đơn này." /> }}
            />
          </Card>
        </main>

        <aside className="invoice-detail-side">
          <Card title={<><CreditCardOutlined />Tổng quan thanh toán</>} className="invoice-card invoice-detail-payment-summary">
            <div className="invoice-total-box invoice-total-box--compact">
              <div><span>Tổng cộng</span><strong>{money(invoice.total_amount)}</strong></div>
              <div><span>Đã thanh toán</span><strong>{money(invoice.paid_amount)}</strong></div>
              <div className="invoice-total-box__due"><span>Còn phải thu</span><strong>{money(invoice.remaining_amount)}</strong></div>
            </div>
            <Alert showIcon type={invoice.remaining_amount > 0 ? "warning" : invoice.paid_amount >= invoice.total_amount && invoice.total_amount > 0 ? "success" : "info"}
              title={invoice.remaining_amount > 0 ? "Còn số tiền phải thu" : invoice.paid_amount >= invoice.total_amount && invoice.total_amount > 0 ? "Đã thanh toán đầy đủ" : "Không có khoản phải thu"} />
          </Card>
          <Card title={<><ClockCircleOutlined />Lịch sử hoạt động</>} className="invoice-card invoice-detail-activity">
            <Timeline items={timelineItems} />
          </Card>
          <Card title={<><PaperClipOutlined />Tài liệu & ghi chú</>} className="invoice-card invoice-detail-notes">
            <Tabs size="small" items={[
              { key: "files", label: "Tài liệu đính kèm", children: <div className="invoice-detail-empty"><Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có dữ liệu tài liệu đính kèm" /></div> },
              { key: "notes", label: "Ghi chú", children: invoice.note ? <p className="invoice-detail-note">{invoice.note}</p> : <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có ghi chú" /> },
            ]} />
          </Card>
        </aside>
      </div>
    </div>
  );
};
