import { useState } from "react";
import { useGetIdentity } from "@refinedev/core";
import { hasPermission } from "../../shared/auth/permissions";
import type { User } from "../../shared/types";
import { Alert, Button, Modal, Spin, Tabs } from "antd";
import { DatabaseOutlined, InboxOutlined, ProfileOutlined, UnorderedListOutlined } from "@ant-design/icons";
import type { CnPackage } from "../../shared/types";
import { BatchHeading, BatchPackageItems, BatchPackagesTable } from "./BatchWorkspaceParts";
import { BatchOverview, BatchOperationsTab } from "./BatchDetailParts";
import type { BatchViewModel } from "./types";
import { useBatchWorkspace } from "./useBatchWorkspace";
import { PartnerBatchCostPanel } from "./PartnerBatchCostPanel";
import "./batch-workspace.css";
import "./batch-detail.css";

export function BatchDetailModal({ summary, onCancel }: {
  summary: BatchViewModel;
  canPrepareDispatch: boolean;
  onCancel: () => void;
  onDispatch: (batch: BatchViewModel) => void;
}) {
  const { batch, review, loading, error, reload } = useBatchWorkspace(summary.id);
  const [packageDetail, setPackageDetail] = useState<CnPackage>();
  const [costOpen, setCostOpen] = useState(false);
  const { data: user } = useGetIdentity<User>();
  const canReadCost = hasPermission(user, "cn_batches.read") && hasPermission(user, "payments.read");
  return <Modal open centered rootClassName="cn-batch-workspace cn-batch-detail" width="min(calc(100vw - 48px), 1100px)" onCancel={onCancel}
    title={<BatchHeading title="Chi tiết lô hàng" code={batch?.batchCode ?? summary.batchCode} status={batch?.status ?? summary.status} />}
    footer={<div className="cn-workspace-footer">
      <Button onClick={onCancel}>Đóng</Button>
      {batch?.crossBorder && canReadCost && <Button icon={<DatabaseOutlined />} onClick={() => setCostOpen(true)}>Đối soát giá vốn</Button>}
    </div>}>
    {loading && <div className="cn-workspace-loading"><Spin /></div>}
    {error && <Alert type="error" showIcon title="Không thể tải chi tiết lô." description={error}
      action={<Button onClick={reload} size="small">Tải lại</Button>} />}
    {batch && review && <div className="cn-workspace-stack">
      <BatchOverview batch={batch} />
      {costOpen && batch.crossBorder && canReadCost && <Modal open centered width={760} rootClassName="cn-batch-workspace cn-batch-cost-modal"
        title={`Đối soát giá vốn · ${batch.batchCode}`} onCancel={() => setCostOpen(false)} footer={<Button onClick={() => setCostOpen(false)}>Đóng đối soát</Button>}>
        <PartnerBatchCostPanel key={batch.id} batch={batch} />
      </Modal>}
      <Tabs className="cn-detail-tabs" defaultActiveKey="packages" items={[
        { key: "packages", label: `Danh sách kiện (${batch.packages.length})`, icon: <UnorderedListOutlined />, children:
          <section className="cn-detail-packages">
            <div className="cn-detail-section-title"><h3><InboxOutlined /> Danh sách kiện trong lô</h3><span>Tổng: {batch.packages.length} kiện</span></div>
            <BatchPackagesTable packages={batch.packages} review={review} onView={setPackageDetail} detail />
            {packageDetail && <BatchPackageItems pkg={packageDetail} onClose={() => setPackageDetail(undefined)}
              warnings={review.packages.find((row) => row.id === packageDetail.id)?.warnings ?? []} />}
          </section> },
        { key: "operations", label: "Thông tin vận hành", icon: <ProfileOutlined />, children: <BatchOperationsTab batch={batch} review={review}
          actorNames={user?.id && user.name ? { [user.id]: user.name } : undefined} /> },
      ]} />
    </div>}
  </Modal>;
}
