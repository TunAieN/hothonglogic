import type { Procedure } from './InvestigationPanel';

/** Navigation only. API can_act/unlocked remain the authority for every mutation. */
export function currentCustomerStep(procedure: Procedure | undefined): string | undefined {
  if (!procedure?.steps.length) return undefined;
  const pending = procedure.steps.filter(step => !isCustomerStepComplete(step));
  const intake = procedure.steps.find(step => step.key === 'intake');
  if (!procedure.closed && intake && !intake.done) return intake.key;
  const declared = procedure.steps.find(step => step.key === procedure.current);
  if (procedure.closed) return procedure.steps.find(step => step.key === 'conclusion' && step.done)?.key || declared?.key || procedure.steps.at(-1)?.key;
  if (declared && !isCustomerStepComplete(declared) && declared.unlocked) return declared.key;
  return pending.find(step => step.unlocked)?.key || pending[0]?.key || declared?.key || procedure.steps[0].key;
}

export function stepState(step: Procedure['steps'][number], current?: string): string {
  if (step.work.some(work => work.required && !['completed', 'rejected'].includes(work.status))) return 'Chờ bộ phận';
  if (step.done) return 'Đã hoàn thành';
  if (!step.unlocked) return 'Chờ đủ điều kiện';
  return step.key === current ? 'Đang cần xử lý' : 'Có thể thực hiện';
}


export const stageLabels: Record<string, string> = { operational_incident: 'Điều tra sự cố mua hàng / vận chuyển', china_warehouse: 'Đã nhận tại kho Trung Quốc', last_mile: 'Đang giao nội địa / phát hàng', order_change: 'Kiểm tra thay đổi đơn', delivery_change: 'Kiểm tra giao nhận', payment_issue: 'Kiểm tra thanh toán', fee_dispute: 'Đối chiếu phí', delivery_delay: 'Tra cứu hành trình', not_received: 'Tra soát chưa nhận hàng', consultation: 'Tư vấn và hướng dẫn', account_service: 'Dịch vụ và tài khoản', unknown: 'Chưa đủ dữ liệu để xác định', before_purchase: 'Chưa ghi nhận mua hàng', purchased: 'Đã xác nhận mua', purchase_unconfirmed: 'Đang xác minh mua hàng', dispatched: 'Đã có vận đơn / kiện', international: 'Có mốc vận chuyển quốc tế', vietnam_warehouse: 'Có mốc nhận tại kho Việt Nam', delivered: 'Đã ghi nhận giao khách', cn_unmatched: 'Chưa xác minh chủ kiện', cn_linked: 'Đã liên kết đơn nguồn', package_reconciliation: 'Đối chiếu kiện trong lô', damage_inspection: 'Kiểm hư hỏng', item_reconciliation: 'Đối chiếu sản phẩm', financial_review: 'Đối soát tài chính' };

export function isCustomerStepComplete(step: Procedure['steps'][number]) { return step.done && !step.work.some(work => work.required && !['completed', 'rejected'].includes(work.status)); }
