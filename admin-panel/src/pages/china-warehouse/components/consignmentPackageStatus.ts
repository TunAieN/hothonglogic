import type { AssemblyPackage } from '../../consignments/api';

export const packageStatus: Record<AssemblyPackage['status'], string> = {
  verify: 'Chờ xác minh', service: 'Chờ gia cố / xử lý dịch vụ', measure: 'Chờ cân đo cuối',
  finish: 'Chờ xác nhận hoàn tất', done: 'Đã xử lý xong', incident: 'Có sự cố',
  intake_missing: 'Thiếu thông số nhập kho',
};
