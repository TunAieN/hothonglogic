import type { ReactNode } from "react";
import { Tag } from "antd";
import { ApartmentOutlined, CalendarOutlined, DropboxOutlined, InboxOutlined, InfoCircleOutlined, SendOutlined, TeamOutlined } from "@ant-design/icons";
import { batchTime, formatVolume, formatWeight, getBatchStatusTag } from "./helpers";
import { BatchReviewAlerts } from "./BatchWorkspaceParts";
import type { BatchDispatchReview, BatchViewModel, DispatchFields } from "./types";

export function BatchOverview({ batch }: { batch: BatchViewModel }) {
  const missing = "Chưa cập nhật";
  const facts: { label: string; value: ReactNode; icon: ReactNode }[] = [
    { label: "Kho xuất", value: batch.originWarehouseName || missing, icon: <ApartmentOutlined /> },
    { label: "Kho nhận", value: batch.receivingWarehouseName || missing, icon: <ApartmentOutlined /> },
    { label: "Số kiện", value: `${batch.totalPackages} kiện`, icon: <InboxOutlined /> },
    { label: "Dịch vụ vận chuyển", value: <Tag color="blue">{batch.shippingType === "fast" ? "Nhanh" : "Tiêu chuẩn"}</Tag>, icon: <SendOutlined /> },
    { label: "Tuyến", value: batch.crossBorder?.route || batch.routeName || missing, icon: <ApartmentOutlined /> },
    { label: "Đối tác xử lý", value: batch.crossBorder?.partner || missing, icon: <TeamOutlined /> },
    { label: "Tổng cân nặng", value: batch.totalWeight > 0 || batch.packages.some((pkg) => pkg.weight != null) ? formatWeight(batch.totalWeight) : missing, icon: <DropboxOutlined /> },
    { label: "Ngày gom lô", value: batch.createdAt ? batchTime(batch.createdAt) : missing, icon: <CalendarOutlined /> },
  ];
  return <section className="cn-detail-overview" aria-labelledby="cn-detail-overview-title">
    <h3 id="cn-detail-overview-title"><InfoCircleOutlined /> Thông tin chung</h3>
    <dl className="cn-detail-facts">{facts.map(({ label, value, icon }) => <div key={label}>
      <span className="cn-detail-fact-icon" aria-hidden>{icon}</span><div><dt>{label}</dt><dd>{value}</dd></div>
    </div>)}</dl>
  </section>;
}

type Fact = [string, ReactNode];
function OperationsGroup({ title, facts }: { title: string; facts: Fact[] }) {
  const available = facts.filter(([, value]) => value != null && value !== "");
  return <section className="cn-detail-operation-group"><h3>{title}</h3>
    {available.length ? <dl>{available.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}</dl>
      : <p className="cn-detail-missing">Chưa cập nhật thông tin {title.toLowerCase()}.</p>}
  </section>;
}

const kg = (value?: number | null) => value == null ? undefined : formatWeight(value);
const cm = (value?: number | null) => value == null ? undefined : `${value} cm`;
const time = (value?: string | null, utc = false) => !value ? undefined : batchTime(utc ? `${value.replace(" ", "T")}Z` : value);
const actor = (id?: string | null, names?: Record<string, string>) => id ? names?.[id] || `Tài khoản #${id}` : undefined;

export function BatchOperationsTab({ batch, review, actorNames }: { batch: BatchViewModel; review: BatchDispatchReview; actorNames?: Record<string, string> }) {
  const progress = review.progress;
  const draft = batch.status === "pending" ? progress?.fields : undefined;
  const prepared = <K extends keyof DispatchFields>(key: K, recorded?: DispatchFields[K]) => draft && Object.hasOwn(draft, key) ? draft[key] : recorded;
  const confirmation = progress && !progress.needs_review && progress.completed_through >= 2 ? progress.packing_confirmation : null;
  const packaging = prepared("packaging_type", batch.packagingType);
  const packingLabels = { bag: "Bao tải", carton: "Thùng carton", cardboard: "Nẹp bìa", wood: "Đóng gỗ" };
  const packingActor = confirmation ? `${confirmation.actor_type === "partner" ? "Đối tác" : "VietTrung"} · ${actor(confirmation.user_id, actorNames)}`
    : actor(batch.crossBorder?.packingBy, actorNames);
  return <div className="cn-detail-operations">
    {draft && <p className="cn-detail-draft">Số liệu chuẩn bị đã lưu · Chưa bàn giao{progress?.needs_review ? " · Cần rà soát lại" : ""}</p>}
    <OperationsGroup title="Đóng gói" facts={[
      ["Hình thức đóng gói", packaging ? packingLabels[packaging] : undefined],
      ["Số bao/thùng", prepared("transport_container_count", batch.transportContainerCount)],
      ["Khối lượng thực tế của lô", kg(prepared("actual_batch_weight", batch.actualBatchWeight))],
      ["Khối lượng vật liệu", kg(prepared("package_material_weight", batch.packageMaterialWeight))],
      ["Chiều dài", cm(prepared("actual_length", batch.actualLength))],
      ["Chiều rộng", cm(prepared("actual_width", batch.actualWidth))],
      ["Chiều cao", cm(prepared("actual_height", batch.actualHeight))],
      ["Thể tích lô", batch.actualVolume == null ? undefined : formatVolume(batch.actualVolume)],
    ]} />
    <OperationsGroup title="Vận chuyển" facts={[
      ["Đơn vị vận chuyển", prepared("carrier_name", batch.carrierName)],
      ["Mã chuyến", prepared("transport_code", batch.transportCode)],
      ["Tuyến/cửa khẩu", prepared("route_name", batch.routeName)],
      ["Biển số xe", prepared("vehicle_plate", batch.vehiclePlate)],
      ["Tài xế/người nhận bàn giao", prepared("driver_name", batch.driverName)],
      ["Số điện thoại", prepared("driver_phone", batch.driverPhone)],
      ["Thời gian xuất kho", time(prepared("departed_at", batch.departedAt), Boolean(draft && Object.hasOwn(draft, "departed_at")))],
      ["Ngày đến dự kiến", time(prepared("expected_arrival_at", batch.expectedArrivalAt), Boolean(draft && Object.hasOwn(draft, "expected_arrival_at")))],
      ["Ngày đến thực tế", time(batch.arrivedAt)],
    ]} />
    <OperationsGroup title="Xác nhận và bàn giao" facts={[
      ["Người tạo lô", actor(batch.createdBy ?? batch.crossBorder?.creator, actorNames)],
      ["Người xác nhận đóng gói", packingActor],
      ["Thời điểm xác nhận đóng gói", confirmation ? time(confirmation.confirmed_at, true) : time(batch.packingConfirmedAt)],
      ["Lý do xác nhận thay đã lưu", confirmation?.reason],
      ["Người xác nhận bàn giao", actor(batch.handedOverBy ?? batch.crossBorder?.handoverBy, actorNames)],
      ["Thời điểm bàn giao", time(batch.handedOverAt)],
      ["Trạng thái vận hành", getBatchStatusTag(batch.status)],
      ["Tiến độ chuẩn bị", progress ? `${progress.completed_through}/4 bước · ${time(progress.saved_at, true)}` : undefined],
      ["Ghi chú", batch.note], ["Ghi chú bàn giao", prepared("dispatch_note", batch.dispatchNote)],
    ]} />
    {batch.status === "pending" && <BatchReviewAlerts review={review} compact extraIssues={[
      ...(!review.destination_ready && !draft?.destination_warehouse_id ? ["Cần chọn kho nhận Việt Nam đang hoạt động khi mở luồng xuất kho."] : []),
      ...(progress?.needs_review ? ["Dữ liệu lô đã thay đổi. Cần rà soát lại tiến độ."] : []),
    ]} />}
  </div>;
}
