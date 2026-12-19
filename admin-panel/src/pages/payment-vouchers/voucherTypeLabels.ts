const orderPaymentLabel = "Thanh toán đơn hàng";

const labels: Readonly<Record<string, string>> = {
  deposit: "Đặt cọc",
  shipping_deposit: "Đặt cọc vận chuyển ký gửi",
  shipping: orderPaymentLabel,
  shipment: orderPaymentLabel,
  shipment_payment: orderPaymentLabel,
  order: orderPaymentLabel,
  order_payment: orderPaymentLabel,
  financial_settlement: "Quyết toán tài chính khi hủy đơn",
};

export const getVoucherTypeLabel = (type?: string | null) => (type && labels[type]) || "Khác";
