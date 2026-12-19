/* eslint-disable react-refresh/only-export-components */
import { Tag } from "antd";

export const formatVnd = (value?: number | null) =>
  `${new Intl.NumberFormat("vi-VN", { maximumFractionDigits: 0 }).format(value ?? 0)} VND`;

export const formatWeight = (value?: number | null) =>
  `${new Intl.NumberFormat("vi-VN", { maximumFractionDigits: 2 }).format(value ?? 0)} kg`;

export { ghnStatusLabel } from "../../shared/ghn";

export const taskStatusLabels: Record<string, string> = {
  created: "Đã tạo",
  preparing: "Đang chuẩn bị",
  ready_for_pickup: "Chờ khách đến nhận",
  awaiting_handover: "Chờ bàn giao",
  handed_over: "Đã bàn giao",
  in_transit: "Đang giao",
  completed: "Hoàn thành",
  cancelled: "Đã hủy",
  pending: "Đã tạo",
  delivered: "Hoàn thành",
  returned: "Hoàn trả",
  returning: "Đang hoàn trả",
  delivery_failed: "Giao thất bại",
  partially_delivered: "Đã giao một phần",
  return_received: "Kho đã nhận hàng hoàn",
  in_delivery: "Đang giao",
  export_task_created: "Chờ bàn giao",
  export_preparing: "Chờ bàn giao",
  export_cancelled: "Đã hủy, chờ đối chiếu",
};

export const ShippingStatusTag = ({ status }: { status: string }) => {
  return <Tag bordered={false} className={`shipping-status-pill shipping-status-pill--${status}`}>
    {taskStatusLabels[status] ?? status}
  </Tag>;
};
