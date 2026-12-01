// Presentation only. Validation and capacity calculations stay in trackingPurchaseLimit.
export function trackingQuotaCopy(declared: number, maximum: number, received = false) {
  const additional = received ? 0 : Math.max(0, maximum - declared);
  return {
    declared: declared ? `Đã khai ${declared} mã` : "Chưa khai mã vận đơn",
    maximum: `Tối đa ${maximum} mã`,
    additional: `Có thể thêm ${additional} mã`,
    status: received ? "Đã nhận đủ hàng" : declared > maximum ? "Cần rà soát" : additional === 0
      ? `Đã đạt tối đa ${maximum} mã` : `Có thể thêm ${additional} mã`,
    note: "Không bắt buộc khai đủ số mã tối đa.",
  };
}
