// UI labels for older cached list responses; current runtime returns this catalog from the API.
export const fallbackSupportGroups = Object.fromEntries([
  ['consultation', 'Tư vấn và hướng dẫn', 'support'], ['cancel', 'Hủy đơn hàng', 'cancel'], ['order_change', 'Thay đổi thông tin đơn', 'support'],
  ['delivery_change', 'Thay đổi giao nhận', 'support'], ['payment_issue', 'Thanh toán bất thường', 'support'], ['refund', 'Yêu cầu hoàn tiền', 'refund'],
  ['fee_dispute', 'Khiếu nại phí', 'support'], ['delivery_delay', 'Giao hàng chậm', 'support'], ['not_received', 'Chưa nhận được hàng', 'support'],
  ['item_claim', 'Sai, thiếu hoặc hỏng hàng', 'support'], ['return_exchange', 'Đổi hoặc trả hàng', 'support'], ['account_service', 'Dịch vụ và tài khoản', 'support'],
].map(([key, label, type]) => [key, { label, type, order_required: !['consultation', 'payment_issue', 'refund', 'account_service'].includes(key) }]));
