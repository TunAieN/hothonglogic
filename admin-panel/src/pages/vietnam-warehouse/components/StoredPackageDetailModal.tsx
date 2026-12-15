import { ContextMessageButton } from '../../customer-notifications/context';
import type { ReactNode } from "react";
import { Button, Modal, Table, Tag, Timeline, Tooltip, Typography } from "antd";
import { Link } from "react-router";
import {
  BarcodeOutlined, CalendarOutlined, CheckSquareOutlined, ClockCircleOutlined, CloseOutlined, DashboardOutlined,
  FileTextOutlined, HomeOutlined, InboxOutlined, InfoCircleOutlined, OrderedListOutlined, SafetyCertificateOutlined,
  SwapOutlined, UserOutlined,
} from "@ant-design/icons";
import dayjs from "dayjs";
import type { PackageItemDetail, VietnamWarehousePackageListItem } from "../types";
import "./stored-package-detail-modal.css";

const { Text } = Typography;
const conditionLabels: Record<string, string> = { normal: "Nguyên vẹn", dented: "Móp", torn: "Rách", wet: "Ướt", broken: "Vỡ/hỏng", opened: "Đã mở", other: "Khác" };
const formatDateTime = (value?: string) => value ? dayjs(value).format("DD/MM/YYYY HH:mm") : "—";

type Props = { open: boolean; loading?: boolean; item: VietnamWarehousePackageListItem | null; onClose: () => void };
type DetailFact = { label: string; icon: ReactNode; value: ReactNode; full?: boolean };

function DetailSection({ title, icon, children }: { title: string; icon: ReactNode; children: ReactNode }) {
  return <section className="vn-stored-package-section">
    <h3><span aria-hidden>{icon}</span>{title}</h3>
    {children}
  </section>;
}

function DetailFacts({ facts }: { facts: DetailFact[] }) {
  return <dl className="vn-stored-package-facts">
    {facts.map(({ label, icon, value, full }) => (
      <div className={full ? "vn-stored-package-fact vn-stored-package-fact--full" : "vn-stored-package-fact"} key={label}>
        <dt><span aria-hidden>{icon}</span>{label}</dt>
        <dd>{value}</dd>
      </div>
    ))}
  </dl>;
}

function DetailValue({ value, multiline = false }: { value?: string; multiline?: boolean }) {
  return <Tooltip title={value} trigger={["hover", "focus"]}>
    <span className={multiline ? "vn-stored-package-value vn-stored-package-value--two-lines" : "vn-stored-package-value"}
      tabIndex={value ? 0 : undefined}>{value || "—"}</span>
  </Tooltip>;
}

export const StoredPackageDetailModal = ({ open, loading, item, onClose }: Props) => (
  <Modal
    title={<div className="vn-stored-package-heading">
      <span aria-hidden><InboxOutlined /></span>
      <div><div className="vn-stored-package-title">Chi tiết kiện đã nhập kho</div>
        <div className="vn-stored-package-subtitle">Thông tin chi tiết và lịch sử xử lý kiện tại kho Việt Nam</div></div>
    </div>}
    open={open} onCancel={onClose} footer={<Button icon={<CloseOutlined />} onClick={onClose}>Đóng</Button>}
    width="min(960px, 92vw)" centered className="vn-stored-package-modal" loading={loading}
  >
    {item ? <div className="vn-stored-package-content">
      <DetailSection title="Thông tin cơ bản" icon={<InfoCircleOutlined />}>
        <ContextMessageButton kind="vn_packages" id={String(item.id)} /><DetailFacts facts={[
          { label: "Mã vận đơn", icon: <BarcodeOutlined />, value: <Text className="vn-stored-package-copy" copyable={{ text: item.trackingCode }}><DetailValue value={item.trackingCode} /></Text> },
          { label: "Mã đơn hàng", icon: <FileTextOutlined />, value: item.consignmentOrderId
            ? <Link to={`/orders/show/${item.consignmentOrderId}`}>{item.orderCode}</Link>
            : <DetailValue value={item.orderCode} /> },
          { label: "Mã lô hàng", icon: <InboxOutlined />, value: <DetailValue value={item.batchCode} /> },
          { label: "Khách hàng", icon: <UserOutlined />, value: <DetailValue value={item.customerName} /> },
          { label: "Kho nhận", icon: <HomeOutlined />, value: <DetailValue value={item.warehouseName} /> },
          { label: "Người xử lý", icon: <UserOutlined />, value: <DetailValue value={item.handlerName} /> },
          { label: "Ngày nhập kho", icon: <CalendarOutlined />, value: formatDateTime(item.receivedAt), full: true },
        ]} />
      </DetailSection>
      <DetailSection title="Đối soát" icon={<SwapOutlined />}>
        <DetailFacts facts={[
          { label: "Khối lượng kho TQ", icon: <InboxOutlined />, value: `${item.cnWeight.toFixed(2)} kg` },
          { label: "Khối lượng kho VN", icon: <DashboardOutlined />, value: `${item.actualWeight.toFixed(2)} kg` },
          { label: "Chênh lệch", icon: <SwapOutlined />, value: `${item.weightDifference > 0 ? "+" : ""}${item.weightDifference.toFixed(2)} kg` },
          { label: "Kích thước", icon: <InboxOutlined />, value: `${item.length} × ${item.width} × ${item.height} cm` },
          { label: "Tình trạng ngoài", icon: <SafetyCertificateOutlined />, value: conditionLabels[item.physicalCondition] ?? item.physicalCondition },
          { label: "Kiểm item", icon: <CheckSquareOutlined />, value: item.itemInspectionStatus === "completed" ? "Đã kiểm" : "Không kiểm" },
          { label: "Kết quả", icon: <SafetyCertificateOutlined />, value: <Tag color="green">Đã khớp · Đã nhập kho</Tag>, full: true },
        ]} />
      </DetailSection>
      {item.items.length ? <DetailSection title="Danh sách item" icon={<OrderedListOutlined />}>
        <Table<PackageItemDetail> className="vn-stored-package-items" size="small" pagination={false} tableLayout="fixed"
          rowKey="orderItemId" dataSource={item.items} scroll={{ x: 700 }} columns={[
            { title: "Sản phẩm", dataIndex: "productName", width: 270, render: (value) => <DetailValue value={value} multiline /> },
            { title: "Phân loại", dataIndex: "variant", width: 115, render: (value) => <DetailValue value={value} /> },
            { title: "SL dự kiến", dataIndex: "expectedQuantity", width: 95, align: "center" },
            { title: "SL thực nhận", dataIndex: "receivedQuantity", width: 105, align: "center", render: (value, row) => value ?? row.expectedQuantity },
            { title: "Tình trạng", dataIndex: "conditionStatus", width: 115, render: (value) => conditionLabels[value] ?? value ?? "Nguyên vẹn" },
          ]} />
      </DetailSection> : null}
      <DetailSection title="Ghi chú" icon={<FileTextOutlined />}>
        <dl className="vn-stored-package-notes">
          <div><dt>Ghi chú kho VN</dt><dd>{item.note || "Không có"}</dd></div>
          <div><dt>Lý do bất thường</dt><dd>{item.exceptionReason || "Không có"}</dd></div>
        </dl>
      </DetailSection>
      <DetailSection title="Lịch sử" icon={<ClockCircleOutlined />}>
        <Timeline className="vn-stored-package-timeline" items={[
          { color: "blue", content: <><strong>Quét kiện</strong><br /><Text type="secondary">{formatDateTime(item.scannedAt)}</Text></> },
          ...(item.itemInspectionStatus === "completed" ? [{ color: "gold", content: <><strong>Đối soát item hoàn tất</strong><br /><Text type="secondary">{formatDateTime(item.errorResolvedAt ?? item.updatedAt)}</Text></> }] : []),
          { color: "green", className: "vn-stored-package-timeline__received", content: <><strong>Xác nhận nhập kho</strong><br /><Text type="secondary">{formatDateTime(item.receivedAt)}</Text></> },
        ]} />
      </DetailSection>
    </div> : null}
  </Modal>
);
