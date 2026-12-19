export const PERMISSION_GROUP_LABELS: Record<string, string> = {
  customers: "Khách hàng",
  customer_notifications: "Thông báo khách hàng",
  orders: "Đơn hàng",
  employees: "Nhân viên",
  roles: "Vai trò",
  cn_packages: "Kiện hàng Trung Quốc",
  cn_batches: "Lô hàng Trung Quốc",
  vn_warehouse: "Kho Việt Nam",
  payment_vouchers: "Phiếu thanh toán",
  payments: "Thanh toán",
  invoices: "Hóa đơn",
  shipping_rates: "Bảng giá vận chuyển",
  purchase_fees: "Phí mua hộ",
  exchange_rates: "Tỷ giá",
  revenue_report: "Báo cáo doanh thu",
  shipping_queue: "Hàng chờ xuất",
  shipping_tasks: "Nhiệm vụ xuất hàng",
  export_slips: "Phiếu xuất hàng",
  audit_logs: "Nhật ký hệ thống",
  settings: "Cấu hình",
};

const ACTION_LABELS: Record<string, string> = {
  tax_read: "Xem bản tính thuế",
  tax_calculate: "Ghi bản tính thuế",
  journey_read: "Xem hành trình",
  journey_update: "Cập nhật hành trình",
  customs_export: "Xác nhận thông quan xuất khẩu",
  customs_import: "Xác nhận thông quan nhập khẩu",
  customs_documents: "Xem chứng từ thông quan",
  send: "Gửi",
  read_all: "Xem lịch sử của mọi người gửi",
  send_bulk: "Gửi nhiều khách hàng",
  send_all: "Chọn toàn bộ khách hàng",
  customers_all: "Truy cập mọi khách hàng",
  templates_manage: "Quản lý mẫu",
  send_order: "Gửi về đơn hàng",
  send_purchase: "Gửi về mua hàng",
  send_deposit: "Gửi về đặt cọc",
  send_payment: "Gửi về thanh toán",
  send_cn_warehouse: "Gửi về kho Trung Quốc",
  send_vn_warehouse: "Gửi về kho Việt Nam",
  send_delivery: "Gửi về giao nhận",
  send_information: "Gửi yêu cầu bổ sung thông tin",
  send_support: "Gửi về hỗ trợ",
  send_general: "Gửi thông báo chung",
  read: "Xem",
  publish: "Công bố",
  create: "Thêm",
  update: "Cập nhật",
  delete: "Xóa",
  inspect: "Kiểm tra",
  dispatch: "Xuất lô",
  receive: "Tiếp nhận",
  scan: "Scan",
  resolve_discrepancy: "Xử lý sai lệch",
  confirm: "Xác nhận",
  complete: "Hoàn thành",
};

export const getPermissionLabel = (permission: string): string => {
  if (permission === "all") {
    return "Toàn quyền hệ thống";
  }

  const separator = permission.lastIndexOf(".");
  const group = separator >= 0 ? permission.slice(0, separator) : permission;
  const action = separator >= 0 ? permission.slice(separator + 1) : "";
  const groupLabel = PERMISSION_GROUP_LABELS[group] ?? "Chức năng hệ thống";
  const actionLabel = ACTION_LABELS[action] ?? "Thao tác";

  return `${actionLabel} ${groupLabel.toLocaleLowerCase("vi")}`;
};

export const groupPermissions = (permissions: string[]) => {
  const groups = new Map<string, string[]>();

  permissions.forEach((permission) => {
    const separator = permission.lastIndexOf(".");
    const key = permission === "all" ? "all" : permission.slice(0, separator);
    const current = groups.get(key) ?? [];
    current.push(permission);
    groups.set(key, current);
  });

  return Array.from(groups, ([key, items]) => ({
    key,
    label: key === "all" ? "Quản trị hệ thống" : (PERMISSION_GROUP_LABELS[key] ?? "Khác"),
    permissions: items,
  }));
};
