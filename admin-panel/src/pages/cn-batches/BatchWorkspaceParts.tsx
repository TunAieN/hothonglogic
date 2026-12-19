import { Alert, Button, Empty, Table, Tag, Typography } from "antd";
import { ApartmentOutlined, CalendarOutlined, DropboxOutlined, EyeOutlined, InboxOutlined, SendOutlined, TeamOutlined } from "@ant-design/icons";
import type { ColumnsType } from "antd/es/table";
import type { ReactNode } from "react";
import type { CnPackage } from "../../shared/types";
import { batchTime, formatVolume, formatWeight, getBatchStatusTag, getPackageVolume } from "./helpers";
import type { BatchDispatchReview, BatchViewModel } from "./types";

export const BatchHeading = ({ title, code, dispatch = false, status, badge }: { badge?: ReactNode; title: string; code: string; dispatch?: boolean; status?: BatchViewModel["status"] }) =>
  <div className="cn-workspace-heading">
    <div className="cn-workspace-logo">{dispatch ? <SendOutlined /> : <DropboxOutlined />}</div>
    <div className="cn-workspace-heading-text">
      <div className="cn-workspace-title-line"><strong>{title}</strong>{badge ?? (status && getBatchStatusTag(status))}</div>
      <Typography.Text className="cn-workspace-code" copyable={{ text: code }}>Mã lô: {code}</Typography.Text>
      {dispatch && <div className="cn-workspace-subtitle">Kiểm tra điều kiện, thông tin lô và xác nhận xuất kho.</div>}
    </div>
  </div>;

const Ellipsis = ({ value, copy = false }: { value: string; copy?: boolean }) =>
  <Typography.Text className="cn-workspace-ellipsis" ellipsis={{ tooltip: value }} copyable={copy ? { text: value } : false}>{value}</Typography.Text>;

const Fact = ({ label, icon, value }: { label: string; icon: ReactNode; value: ReactNode }) =>
  <div className="cn-workspace-fact"><span className="cn-workspace-fact-icon">{icon}</span><div>
    <span>{label}</span><strong>{typeof value === "string" ? <Ellipsis value={value} /> : value}</strong>
  </div></div>;

export function BatchFacts({ batch, review }: { batch: BatchViewModel; review?: BatchDispatchReview }) {
  const missing = "Chưa cập nhật";
  const confirmation = !review?.progress?.needs_review && review?.progress?.completed_through != null && review.progress.completed_through >= 2 ? review.progress.packing_confirmation : null;
  const packing = confirmation ? `${confirmation.actor_type === "internal" ? (confirmation.reason ? "VietTrung xác nhận thay" : "VietTrung xác nhận") : "Đối tác xác nhận"} · #${confirmation.user_id} · ${batchTime(confirmation.confirmed_at)}`
    : batch.crossBorder?.packingBy ? `Đã xác nhận (dữ liệu cũ) · #${batch.crossBorder.packingBy}`
    : review?.progress && review.progress.completed_through >= 2 && !review.progress.needs_review ? "Đã lưu bước đóng gói" : "Chưa xác nhận";
  const operations = [
    ["Người tạo", batch.crossBorder?.creator ? `#${batch.crossBorder.creator}` : missing],
    ["Xác nhận đóng gói", packing],
    ...(confirmation?.reason ? [["Lý do xác nhận thay", confirmation.reason]] : []),
    ["Xác nhận bàn giao", batch.handedOverAt ? `${batchTime(batch.handedOverAt)}${batch.crossBorder?.handoverBy ? ` · #${batch.crossBorder.handoverBy}` : ""}` : "Chưa xác nhận"],
    ["Tổng thể tích kiện", batch.packages.length && batch.packages.every((pkg) => getPackageVolume(pkg) !== undefined) ? formatVolume(batch.totalVolume) : missing],
    ["Đơn vị vận chuyển", batch.carrierName || missing],
    ["Mã chuyến", batch.transportCode || missing],
    ["Số bao/thùng", batch.transportContainerCount ?? missing],
    ["Khối lượng lô lúc xuất", batch.actualBatchWeight == null ? missing : formatWeight(batch.actualBatchWeight)],
    ["Ngày xuất kho", batch.departedAt ? batchTime(batch.departedAt) : missing],
    ["Dự kiến đến", batch.expectedArrivalAt ? batchTime(batch.expectedArrivalAt) : missing],
    ["Ngày đến", batch.arrivedAt ? batchTime(batch.arrivedAt) : missing],
  ];
  return <>
    <div className="cn-workspace-facts">
      <Fact label="Kho xuất" icon={<ApartmentOutlined />} value={batch.originWarehouseName || missing} />
      <Fact label="Kho nhận" icon={<ApartmentOutlined />} value={batch.receivingWarehouseName || missing} />
      <Fact label="Số kiện" icon={<InboxOutlined />} value={`${batch.totalPackages} kiện`} />
      <Fact label="Dịch vụ vận chuyển" icon={<SendOutlined />} value={batch.shippingType === "fast" ? "Nhanh" : "Tiêu chuẩn"} />
    </div>
    <div className="cn-workspace-facts cn-workspace-secondary">
      <Fact label="Tuyến" icon={<ApartmentOutlined />} value={batch.crossBorder?.route || batch.routeName || missing} />
      <Fact label="Đối tác xử lý" icon={<TeamOutlined />} value={batch.crossBorder?.partner || missing} />
      <Fact label="Tổng cân nặng" icon={<DropboxOutlined />} value={batch.totalWeight > 0 || batch.packages.some((pkg) => pkg.weight != null) ? formatWeight(batch.totalWeight) : missing} />
      <Fact label="Ngày gom lô" icon={<CalendarOutlined />} value={batch.createdAt ? batchTime(batch.createdAt) : missing} />
    </div>
    <details className="cn-workspace-operations">
      <summary><strong>Thông tin vận hành</strong><span className="cn-workspace-expand">Xem chi tiết</span><span className="cn-workspace-collapse">Thu gọn</span></summary>
      <dl>{operations.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}</dl>
      {batch.note && <p><strong>Ghi chú: </strong>{batch.note}</p>}
      {batch.dispatchNote && <p><strong>Ghi chú bàn giao: </strong>{batch.dispatchNote}</p>}
    </details>
  </>;
}

export const BatchReviewAlerts = ({ review, extraIssues = [], context, compact = false }: { review: BatchDispatchReview; extraIssues?: string[]; context?: ReactNode; compact?: boolean }) => {
  const blocked = review.packages.filter((pkg) => pkg.issues.length);
  const warnings = review.packages.flatMap((pkg) => pkg.warnings);
  const reasons = [...new Set([...review.issues, ...extraIssues, ...blocked.flatMap((pkg) => pkg.issues.map((issue) => `Kiện #${pkg.id}: ${issue}`)), ...warnings])];
  const hasIssues = review.issues.length > 0 || blocked.length > 0 || extraIssues.length > 0;
  return <Alert className="cn-workspace-readiness" type={hasIssues || warnings.length ? "warning" : "success"} showIcon
    title={hasIssues ? "Chưa đủ điều kiện xuất kho" : warnings.length ? "Điều kiện dữ liệu: Cần lưu ý" : "Điều kiện dữ liệu: Đạt"}
    description={<>
      {!compact && <div>{blocked.length > 0 && `${blocked.length} kiện có dữ liệu chưa đạt. `}Cần hoàn tất rà soát, đóng gói và xác nhận bàn giao trong luồng xuất kho.</div>}
      {context}
      {reasons.length > 0 && <details><summary>Xem {reasons.length} lý do / lưu ý</summary><ul>{reasons.map((reason) => <li key={reason}>{reason}</li>)}</ul></details>}
    </>} />;
};

export function BatchPackagesTable({ packages, review, onView, reviewed, detail = false, partner = false }: {
  packages: CnPackage[];
  review: BatchDispatchReview;
  onView: (pkg: CnPackage) => void;
  reviewed?: string[];
  detail?: boolean;
  partner?: boolean;
}) {
  const reviews = new Map(review.packages.map((pkg) => [pkg.id, pkg]));
  const columns: ColumnsType<CnPackage> = [
    { title: "Mã vận đơn", key: "tracking", className: "cn-workspace-tracking-cell", width: "16%", render: (_, pkg) => <>
      <Ellipsis value={pkg.tracking_number || "Chưa có"} copy />
      <div className="cn-workspace-mobile-meta">
        {!partner && <><span>Đơn: {pkg.order?.order_code || "Chưa liên kết"}</span><span>Tiếp nhận: {pkg.receiver_name || "Chưa cập nhật"}</span></>}
        <span>{pkg.weight == null ? "Chưa cập nhật cân nặng" : formatWeight(pkg.weight)} · {pkg.status === "matched" ? "Đã khớp tracking" : "Tracking chưa khớp"}</span>
      </div>
    </> },
    ...(!partner ? [{ title: "Đơn VietTrung", key: "order", responsive: ["md"] as ["md"], render: (_: unknown, pkg: CnPackage) => <Ellipsis value={pkg.order?.order_code || "Chưa liên kết"} /> }] : []),
    ...(detail ? [{ title: "Loại đơn", key: "order-kind", width: "10%", render: (_: unknown, pkg: CnPackage) => {
      const kind = (pkg as CnPackage & { recorded_order_kind?: string | null }).recorded_order_kind;
      if (kind === "consignment") return <Tag color="blue">Ký gửi</Tag>;
      if (kind === "purchase") return <Tag>Mua hộ</Tag>;
      return "—";
    } }] : []),
    { title: "Cân nặng", key: "weight", width: "9%", align: "right", responsive: ["sm"], render: (_, pkg) => pkg.weight == null ? "Chưa cập nhật" : formatWeight(pkg.weight) },
    { title: "Tracking", key: "status", width: "11%", responsive: ["md"], render: (_, pkg) => <Tag color={pkg.status === "matched" ? "blue" : "warning"}>{pkg.status === "matched" ? "Đã khớp" : "Chưa khớp"}</Tag> },
    { title: detail ? "Kiểm hàng" : "Kiểm item", key: "items", className: "cn-workspace-item-cell", width: "12%", render: (_, pkg) => {
      if (partner) return `${pkg.package_items_count ?? 0} dòng đã kiểm`;
      const items = (pkg.package_items ?? []).filter((item) => item.quantity > 0);
      return items.length ? <span>{items.length} dòng · {items.reduce((qty, item) => qty + item.quantity, 0)} SP</span> : <Tag color="warning">Chưa kiểm</Tag>;
    } },
    { title: "Điều kiện", key: "eligibility", className: "cn-workspace-eligibility-cell", width: "14%", render: (_, pkg) => {
      const row = reviews.get(pkg.id);
      if (!row) return "Chưa xác định";
      if (row.issues.length) return <div className="cn-workspace-issues">{row.issues.join(" · ")}</div>;
      return <Tag color={row.warnings.length ? "warning" : "success"}>{row.warnings.length ? "Cần lưu ý" : "Dữ liệu đạt"}</Tag>;
    } },
    { title: "Thao tác", key: "action", className: "cn-workspace-action-cell", width: "16%", render: (_, pkg) => <Button type={reviewed?.includes(pkg.id) ? "text" : "link"} size="small"
      icon={<EyeOutlined />} aria-label={`Xem chi tiết kiện ${pkg.tracking_number || pkg.id}`}
      onClick={() => onView(pkg)} className="cn-workspace-view">
      <span>{reviewed?.includes(pkg.id) ? "Đã rà soát" : "Xem chi tiết"}</span>
    </Button> },
  ];
  return <Table rowKey="id" className="cn-workspace-table" size="small" columns={detail ? columns.map((column) => ({ ...column, responsive: undefined, ...(column.key === "action" ? { fixed: "right" as const } : {}) })) : columns}
    scroll={detail ? { x: 850 } : undefined}
    dataSource={packages} tableLayout="fixed" pagination={packages.length > 6 ? { pageSize: 6, showSizeChanger: false, size: "small" } : false}
    locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={detail ? "Chưa có kiện hàng trong lô." : "Lô chưa có kiện"} /> }} />;
}

export function BatchPackageItems({ pkg, warnings, onClose, onReview, partner = false }: {
  pkg: CnPackage; warnings: string[]; onClose: () => void; onReview?: () => void; partner?: boolean;
}) {
  return <section className="cn-workspace-panel cn-workspace-stack" aria-label={`Chi tiết kiện ${pkg.tracking_number}`}>
    <div className="cn-workspace-inline-title"><strong>Kiện {pkg.tracking_number}</strong><Button onClick={onClose} size="small">Đóng chi tiết kiện</Button></div>
    {partner
      ? <div>{pkg.package_items_count ?? 0} dòng đã kiểm · {formatWeight(pkg.weight)}</div>
      : <div>Đơn VietTrung {pkg.order?.order_code || "Chưa liên kết"} · Người tiếp nhận {pkg.receiver_name || "Chưa rõ"}</div>}
    {warnings.map((warning) => <Alert type="warning" showIcon title={warning} key={warning} />)}
    {!partner && <Table rowKey="id" className="cn-workspace-table" size="small" pagination={false} tableLayout="fixed" dataSource={pkg.package_items ?? []}
      columns={[
        { title: "Sản phẩm", key: "name", render: (_, item) => <Ellipsis value={item.order_item?.product_name || `Item #${item.order_item_id}`} /> },
        { title: "Phân loại", key: "variant", width: "26%", render: (_, item) => <Ellipsis value={[item.order_item?.color, item.order_item?.size].filter(Boolean).join(" / ") || "—"} /> },
        { title: "SL trong kiện", dataIndex: "quantity", width: "20%" },
      ]} locale={{ emptyText: "Kiện chưa có kết quả kiểm item." }} />}
    {onReview && <div className="cn-workspace-review-button"><Button type="primary" onClick={onReview}>Xác nhận đã rà soát kiện</Button></div>}
  </section>;
}
