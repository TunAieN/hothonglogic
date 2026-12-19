export const ghnStatusLabels: Readonly<Record<string, string>> = {
  ready_to_pick: "Chờ lấy hàng",
  picking: "Đang lấy hàng",
  money_collect_picking: "Đang thu tiền khi lấy hàng",
  pick_fail: "Lấy hàng thất bại",
  picked: "Đã lấy hàng",
  storing: "Đang lưu kho GHN",
  transporting: "Đang vận chuyển",
  sorting: "Đang phân loại",
  delivering: "Đang giao hàng",
  money_collect_delivering: "Đang thu tiền khi giao hàng",
  delivered: "Đã giao hàng",
  delivery_fail: "Giao hàng thất bại",
  waiting_to_return: "Chờ hoàn hàng",
  return: "Đang hoàn hàng",
  returning: "Đang hoàn hàng",
  return_transporting: "Đang vận chuyển hàng hoàn",
  return_sorting: "Đang phân loại hàng hoàn",
  return_storing: "Đang lưu kho hàng hoàn",
  return_fail: "Hoàn hàng thất bại",
  returned: "Đã hoàn hàng",
  delivery_part: "Đã giao một phần",
  delivery_partial: "Đã giao một phần",
  partial_return: "Hoàn hàng một phần",
  partially_returned: "Đã hoàn một phần",
  partially_delivered: "Đã giao một phần",
  exception: "Có sự cố cần xử lý",
  damaged: "Hàng bị hư hỏng",
  damage: "Hàng bị hư hỏng",
  lost: "Thất lạc hàng",
  cancel: "Đã hủy",
  cancelled: "Đã hủy",
  canceled: "Đã hủy",
  created: "Đã tạo vận đơn",
  pending: "Đang chờ xử lý",
  in_transit: "Đang vận chuyển",
  out_for_delivery: "Đang giao hàng",
  delivery_failed: "Giao hàng thất bại",
  completed: "Hoàn thành",
};

export function ghnStatusLabel(status?: string | null) {
  const key = status?.trim().toLowerCase();
  if (!key) return undefined;
  return Object.hasOwn(ghnStatusLabels, key) ? ghnStatusLabels[key] : "Chưa xác định trạng thái";
}

export function ghnModeLabel(mode?: string | null) {
  switch (mode) {
    case "test": case "staging": return "Thử nghiệm";
    case "production": return "Chính thức";
    case "preview": return "Xem trước";
    default: return "Chưa xác định";
  }
}
