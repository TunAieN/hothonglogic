import { BACKEND_API_URL, getGraphqlAuthHeaders } from '../../providers/graphqlClient';

export const statuses: Record<string, string> = { open: 'Mới tiếp nhận', assigned: 'Đã phân công', verifying: 'Đang xác minh', waiting_customer: 'Chờ khách bổ sung', pending_approval: 'Chờ phê duyệt', in_progress: 'Đang thực hiện', resolved: 'Đã có kết quả', closed: 'Đã đóng', rejected: 'Từ chối' };
export const types: Record<string, string> = { support: 'Hỗ trợ', cancel: 'Hủy đơn', cn_warehouse: 'Kho Trung Quốc', vn_warehouse: 'Kho Việt Nam', refund: 'Hoàn tiền' };
export const departments: Record<string, string> = { customer_service: 'Chăm sóc khách hàng', china_warehouse: 'Kho Trung Quốc', vietnam_warehouse: 'Kho Việt Nam', sales: 'Mua hộ / kinh doanh', accounting: 'Kế toán' };
export const colors: Record<string, string> = { open: 'gold', assigned: 'blue', verifying: 'blue', waiting_customer: 'orange', pending_approval: 'purple', in_progress: 'cyan', resolved: 'green', closed: 'default', rejected: 'red' };
export const date = (value?: string | null) => value ? new Date(value).toLocaleString('vi-VN') : '—';
export const money = (value: number | string) => `${Number(value).toLocaleString('vi-VN')} ₫`;
export type Attachment = { id: number; name: string; mime: string; size: number; internal: boolean };
export type Refund = { id: number; amount_vnd: number; deduction_vnd: number; reason: string; status: string; proposed_by: number; reviewed_by?: number; approved_by?: number; executed_by?: number; payment_transaction_id: number; payment_reference?: string; review_note?: string };
export type CaseRow = { id: number; code: string; type: string; category: string; title: string; status: string; priority: string; department: string; version: number; created_at: string; updated_at: string; due_at?: string; order?: { id: number; order_code: string; status?: string }; order_snapshot?: { id: number; order_code: string; status: string; captured_at: string } | null; customer?: { id: number; name: string }; assignee?: { id: number; name: string } };
export type CaseDetail = CaseRow & { vn_receipt?: { id: number; cn_batch_id: number; status: string; total_expected_packages: number; total_received_packages: number; total_missing_packages: number }; description: string; result?: string; transitions: string[]; messages: { id: number; body: string; internal: boolean; author: string; created_at: string }[]; attachments: Attachment[]; actions: { id: number; author?: string; action: string; data: Record<string, unknown>; created_at: string }[]; refunds: Refund[]; assignees: { id: number; name: string; department: string }[]; cancellation?: { can_request: boolean; can_cancel: boolean; reason: string }; cn_package?: { id: number; tracking_number: string; status: string; note?: string; weight?: number }; vn_package?: { id: number; cn_batch_id: number; tracking_number_snapshot: string; inspection_status: string; physical_condition?: string; item_inspection_status: string; error_resolution_status: string; exception_reason?: string; actual_weight?: number; cn_weight_snapshot?: number; resolution_result?: string; inspectedItems?: Record<string, unknown>[] }; transactions: { id: number; transaction_code: string; amount: string; payment_method: string; refunded_vnd?: number; reserved_vnd?: number; available_vnd?: number }[] };
export type Workspace = { customers?: { id: number; code: string; name: string }[]; data: CaseRow[]; stats: Record<string, number>; permissions: string[]; notifications?: { id: number; support_case_id: number; created_at: string }[]; orders: { id: number; order_code: string }[]; meta: { total: number; last_page: number; current_page: number } };
export async function caseRequest<T>(path = '', body?: unknown): Promise<T> {
  const form = body instanceof FormData;
  const response = await fetch(`${BACKEND_API_URL}/api/support-cases${path}`, { method: body ? 'POST' : 'GET', cache: 'no-store', headers: { ...getGraphqlAuthHeaders(), Accept: 'application/json', ...(!form ? { 'Content-Type': 'application/json' } : {}) }, ...(body ? { body: form ? body : JSON.stringify(body) } : {}) });
  const result = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(result.errors ? Object.values(result.errors).flat().join(' ') : result.message || 'Không thể kết nối trung tâm hỗ trợ.');
  return result;
}
export async function downloadAttachment(caseId: number, file: Attachment) {
  const response = await fetch(`${BACKEND_API_URL}/api/support-cases/${caseId}/attachments/${file.id}`, { headers: getGraphqlAuthHeaders() });
  if (!response.ok) throw new Error('Không thể tải bằng chứng hoặc không có quyền truy cập.');
  const url = URL.createObjectURL(await response.blob());
  const link = document.createElement('a'); link.href = url; link.download = file.name; link.click(); setTimeout(() => URL.revokeObjectURL(url), 10000);
}
