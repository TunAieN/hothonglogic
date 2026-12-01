import { useState } from "react";
import { Alert, Button, Modal, Spin, Typography } from "antd";
import { SendOutlined } from "@ant-design/icons";
import type { CnPackage } from "../../shared/types";
import { BatchFacts, BatchHeading, BatchPackageItems, BatchPackagesTable, BatchReviewAlerts } from "./BatchWorkspaceParts";
import { batchTime } from "./helpers";
import type { BatchViewModel } from "./types";
import { useBatchWorkspace } from "./useBatchWorkspace";
import { PartnerBatchCostPanel } from "./PartnerBatchCostPanel";
import "./batch-workspace.css";

export function BatchDetailModal({ summary, canPrepareDispatch, onCancel, onDispatch }: {
  summary: BatchViewModel;
  canPrepareDispatch: boolean;
  onCancel: () => void;
  onDispatch: (batch: BatchViewModel) => void;
}) {
  const { batch, review, loading, error, reload } = useBatchWorkspace(summary.id);
  const [packageDetail, setPackageDetail] = useState<CnPackage>();
  return <Modal open centered rootClassName="cn-batch-workspace cn-batch-detail" width="min(calc(100vw - 32px), 1200px)" onCancel={onCancel}
    title={<BatchHeading title="Chi tiết lô hàng" code={batch?.batchCode ?? summary.batchCode} status={batch?.status ?? summary.status} />}
    footer={<div className="cn-workspace-footer">
      <Button onClick={onCancel}>Đóng</Button>
      {canPrepareDispatch && batch?.status === "pending" && <Button type="primary" icon={<SendOutlined />} onClick={() => onDispatch(batch)}>
        {review?.progress ? "Tiếp tục luồng xuất kho" : "Mở luồng xuất kho"}
      </Button>}
    </div>}>
    {loading && <div className="cn-workspace-loading"><Spin /></div>}
    {error && <Alert type="error" showIcon message="Không thể tải chi tiết lô." description={error}
      action={<Button onClick={reload} size="small">Tải lại</Button>} />}
    {batch && review && <div className="cn-workspace-stack">
      <BatchFacts batch={batch} review={review} />
      {batch.crossBorder && <PartnerBatchCostPanel key={batch.id} batch={batch} compact />}
      <section className="cn-workspace-stack cn-workspace-package-section">
        <div className="cn-workspace-inline-title"><Typography.Title level={4}>Danh sách kiện trong lô</Typography.Title><span>{batch.totalPackages} kiện</span></div>
        <BatchPackagesTable packages={batch.packages} review={review} onView={setPackageDetail} detail />
      </section>
      {packageDetail && <BatchPackageItems pkg={packageDetail} onClose={() => setPackageDetail(undefined)}
        warnings={review.packages.find((row) => row.id === packageDetail.id)?.warnings ?? []} />}
      {batch.status === "pending" && <BatchReviewAlerts review={review} extraIssues={[
        ...(!review.destination_ready && !review.progress?.fields.destination_warehouse_id ? ["Cần chọn kho nhận Việt Nam đang hoạt động khi mở luồng xuất kho."] : []),
        ...(review.progress?.needs_review ? ["Dữ liệu lô đã thay đổi. Cần rà soát lại tiến độ."] : []),
      ]} context={<div className="cn-workspace-readiness-progress">
        Rà soát: {review.progress?.review_confirmed && !review.progress.needs_review ? "Đã lưu" : "Chưa hoàn tất"}
        {" · "}Đóng gói: {batch.crossBorder?.packingBy ? "Đã xác nhận" : review.progress && review.progress.completed_through >= 2 && !review.progress.needs_review ? "Đã lưu bước đóng gói" : "Chưa hoàn tất"}
        {" · "}Bàn giao: {batch.handedOverAt ? "Đã xác nhận" : "Chưa xác nhận"}
        {review.progress && <div>Tiến độ đã lưu: {review.progress.completed_through}/4 bước · {batchTime(review.progress.saved_at)}</div>}
      </div>} />}
    </div>}
  </Modal>;
}
