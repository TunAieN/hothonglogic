import { Boxes, PackageCheck, ShieldCheck } from "lucide-react";

export const pricingConfig = {
  status: "unavailable",
  exchangeRate: {
    fromCurrency: "CNY",
    toCurrency: "VND",
    value: null,
    updatedAt: null,
    source: "customer-api-pending",
  },
  customerTypes: [
    { id: "retail", label: "Khách lẻ / Mua hộ" },
    { id: "wholesale", label: "Khách sỉ / Ký gửi" },
  ],
  purchaseFeeRules: {
    retail: [],
    wholesale: [],
  },
  shippingRates: {
    kg: [],
    m3: [],
  },
  destinations: [],
  shippingMethods: [],
};

export const additionalServices = [
  { id: "wooden", title: "Đóng gỗ", description: "Gia cố kiện hàng bằng khung hoặc thùng gỗ phù hợp.", status: "contact", price: null, icon: Boxes },
  { id: "shock_protection", title: "Bọc chống sốc", description: "Bảo vệ sản phẩm bằng lớp đệm phù hợp.", status: "contact", price: null, icon: ShieldCheck },
];

export const pricingNotes = [
  { id: "weight", title: "Cách tính cân nặng", description: "Quy tắc làm tròn và cân nặng tính cước chưa được cấu hình cho khách hàng.", icon: PackageCheck },
  { id: "bulky", title: "Hàng cồng kềnh", description: "Công thức thể tích hoặc trọng lượng quy đổi cần chính sách hiện hành.", icon: Boxes },
  { id: "claims", title: "Khiếu nại & đền bù", description: "Điều kiện xử lý cần được dẫn chiếu từ chính sách đã xác minh.", icon: ShieldCheck },
];
