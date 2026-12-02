import { Steps, Typography } from "antd";
import type { BatchDispatchProgress, BatchViewModel } from "./types";
import { formatWeight, getBatchStatusTag } from "./helpers";

export function DispatchWizardHeader({ batch }: { batch: BatchViewModel }) {
  return <div className="cn-dispatch-heading">
    <strong>Xuất kho Trung Quốc</strong>
    <div><Typography.Text copyable={{ text: batch.batchCode }}>Lô {batch.batchCode}</Typography.Text>
      <span aria-hidden>·</span>{getBatchStatusTag(batch.status)}</div>
  </div>;
}

export function DispatchWizardSteps({ step, progress }: { step: number; progress?: BatchDispatchProgress | null }) {
  return <Steps current={step} size="small" responsive={false} items={["Kiểm tra lô", "Đóng gói", "Vận chuyển", "Bàn giao"].map((title, index) => ({
    title, status: index === step ? "process" : index < (progress?.completed_through ?? 0) ? "finish" : "wait",
    content: index === step ? "Đang thực hiện" : index < (progress?.completed_through ?? 0) ? "Đã hoàn thành"
      : progress?.needs_review && index < 2 ? "Cần kiểm tra lại" : progress?.last_step === index + 1 ? "Đã lưu nháp" : "Chưa thực hiện",
  }))} />;
}

export function DispatchBatchSummary({ batch }: { batch: BatchViewModel }) {
  const facts = [
    ["Tuyến", batch.crossBorder?.route || batch.routeName || [batch.originWarehouseName, batch.receivingWarehouseName].filter(Boolean).join(" → ") || "Chưa cập nhật"],
    ["Số kiện", `${batch.totalPackages} kiện`],
    ["Tổng cân hàng", batch.totalWeight > 0 || batch.packages.some((pkg) => pkg.weight != null) ? formatWeight(batch.totalWeight) : "Chưa cập nhật"],
    ["Dịch vụ", batch.shippingType === "fast" ? "Nhanh" : "Tiêu chuẩn"],
    ["Đối tác", batch.crossBorder?.partner || "Chưa cập nhật"],
  ];
  return <dl className="cn-dispatch-summary">{facts.map(([label, value]) => <div key={label}>
    <dt>{label}</dt><dd title={value}>{value}</dd>
  </div>)}</dl>;
}
