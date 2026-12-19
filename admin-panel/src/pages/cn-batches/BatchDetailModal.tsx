import { useState } from "react";
import { useGetIdentity } from "@refinedev/core";
import { hasPermission } from "../../shared/auth/permissions";
import type { User } from "../../shared/types";
import { Alert, Button, Modal, Spin, Tabs } from "antd";
import { CalculatorOutlined, DatabaseOutlined, InboxOutlined, ProfileOutlined, SendOutlined, UnorderedListOutlined } from "@ant-design/icons";
import type { CnPackage } from "../../shared/types";
import { BatchHeading, BatchPackageItems, BatchPackagesTable } from "./BatchWorkspaceParts";
import { BatchOverview, BatchOperationsTab } from "./BatchDetailParts";
import type { BatchViewModel } from "./types";
import { useBatchWorkspace } from "./useBatchWorkspace";
import { PartnerBatchCostPanel } from "./PartnerBatchCostPanel";
import { useNavigate } from "react-router";
import { JOURNEY_LABELS, JourneyBadge, JourneyStepper, JourneyTimeline, CustomsTab, JourneyConfirmModal, JourneyLoading, ClockCircleOutlined, useJourney } from "./BatchJourney";
import { Documents } from "./BatchJourney";
import { BatchImportTax } from "./BatchImportTax";
import { currentJourneyStatus } from "./journeySteps";
import { PartnerCustomsTaxPanel } from "./PartnerCustomsTaxPanel";
import "./batch-workspace.css";
import "./batch-detail.css";

export function BatchDetailModal({ summary, initialTab, onCancel, onUpdated }: {
  summary: BatchViewModel;
  initialTab?: "customs";
  onUpdated?: () => void;
  canPrepareDispatch: boolean;
  onCancel: () => void;
  onDispatch: (batch: BatchViewModel) => void;
}) {
  const { batch, review, loading, error, reload } = useBatchWorkspace(summary.id, false, true);
  const [packageDetail, setPackageDetail] = useState<CnPackage>();
  const [costOpen, setCostOpen] = useState(false);
  const { data: user } = useGetIdentity<User>();
  const navigate = useNavigate();
  const [confirmOpen, setConfirmOpen] = useState(false);
  const [taxRefresh, setTaxRefresh] = useState(0);
  const closeConfirmation = () => { setConfirmOpen(false); setTaxRefresh(value => value + 1); };
  const canReadTax = hasPermission(user, "cn_batches.tax_read");
  const canJourney = hasPermission(user, "cn_batches.journey_read");
  const journey = useJourney(summary.id, canJourney);
  const journeyStatus = currentJourneyStatus(batch ?? summary, journey.data);
  const canReadCost = hasPermission(user, "cn_batches.read") && hasPermission(user, "payments.read");
  const exception = canJourney && !journey.data?.events.some(event => event.status === "import_customs_cleared")
    ? journey.data?.events.find(event => event.status.startsWith("customs_") && event.status !== "customs_documents_added")
    : undefined;
  return <Modal open centered rootClassName="cn-batch-workspace cn-batch-detail" width="min(calc(100vw - 48px), 1160px)"
    keyboard={!confirmOpen} closable={!confirmOpen} mask={{ closable: !confirmOpen }} onCancel={() => { if (!confirmOpen) onCancel(); }}
    title={<BatchHeading title="Chi tiết lô hàng" code={batch?.batchCode ?? summary.batchCode} status={batch?.status ?? summary.status} badge={journeyStatus ? <JourneyBadge status={journeyStatus} /> : undefined} />}
    footer={<div className="cn-workspace-footer">
      <Button disabled={confirmOpen} onClick={onCancel}>Đóng</Button>
      <div style={{ display: "flex", gap: 10, flexWrap: "wrap" }}>
      {batch?.crossBorder && canReadCost && <Button icon={<DatabaseOutlined />} onClick={() => setCostOpen(true)}>Đối soát giá vốn</Button>}
      {batch && !journey.loading && !journey.error && !!journey.data?.choices?.length && <Button type="primary" icon={<SendOutlined />} style={{ background: "#0b2e59" }} onClick={() => setConfirmOpen(true)}>Cập nhật hành trình</Button>}
      {batch && journey.data?.can_receive && <Button type="primary" style={{ background: "#0b2e59" }} onClick={() => navigate(`/vietnam-warehouse?receive_batch=${encodeURIComponent(batch.batchCode)}`)}>Xác nhận đã đến kho VN</Button>}
      </div>
    </div>}>
    {loading && <div className="cn-workspace-loading"><Spin /></div>}
    {error && <Alert type="error" showIcon title="Không thể tải chi tiết lô." description={error}
      action={<Button onClick={reload} size="small">Tải lại</Button>} />}
    {batch && review && <div className="cn-workspace-stack">
      <BatchOverview batch={batch} />
      <JourneyStepper batch={batch} data={journey.data} />
      {canJourney && <JourneyLoading loading={journey.loading} error={journey.error} reload={journey.reload} />}
      {confirmOpen && !!journey.data?.choices?.length && <JourneyConfirmModal batch={batch} data={journey.data} actor={user?.name ?? ""}
        onCancel={closeConfirmation} onSuccess={() => { closeConfirmation(); journey.reload(); onUpdated?.(); }} /> }
      {costOpen && batch.crossBorder && canReadCost && <Modal open centered width={760} rootClassName="cn-batch-workspace cn-batch-cost-modal"
        title={<><strong>Đối soát giá vốn</strong><small>{batch.batchCode}</small></>} onCancel={() => setCostOpen(false)} footer={<Button onClick={() => setCostOpen(false)}>Đóng đối soát</Button>}>
        <PartnerBatchCostPanel key={batch.id} batch={batch} />
      </Modal>}
      <Tabs className="cn-detail-tabs" defaultActiveKey={initialTab === "customs" && canReadTax && canJourney ? "customs" : "packages"} items={[
        { key: "packages", label: `Danh sách kiện (${batch.packages.length})`, icon: <UnorderedListOutlined />, children:
          <section className="cn-detail-packages">
            <div className="cn-detail-section-title"><h3><InboxOutlined /> Danh sách kiện trong lô</h3><span>Tổng: {batch.packages.length} kiện</span></div>
            <BatchPackagesTable packages={batch.packages} review={review} onView={setPackageDetail} detail />
            {packageDetail && <BatchPackageItems pkg={packageDetail} onClose={() => setPackageDetail(undefined)}
              warnings={review.packages.find((row) => row.id === packageDetail.id)?.warnings ?? []} />}
          </section> },
        { key: "journey", label: "Hành trình", icon: <ClockCircleOutlined />, children: canJourney ? <JourneyTimeline batch={batch} data={journey.data} /> : <Alert type="info" title="Bạn chưa có quyền xem hành trình lô." /> },
        { key: "customs", label: "Thông quan & thuế", icon: <ProfileOutlined />, children: <div className="cn-detail-customs">
          <section className="cn-detail-customs-card"><h3><ProfileOutlined /> Hồ sơ thông quan</h3>
            {exception && <Alert type="warning" showIcon title={JOURNEY_LABELS[exception.status]} description={exception.note} />}
            {canJourney ? <CustomsTab batch={batch} data={journey.data} />
              : <p className="cn-detail-missing">Bạn chưa có quyền xem hồ sơ hành trình.</p>}
          </section>
          <section className="cn-detail-customs-card"><h3><CalculatorOutlined /> Thuế &amp; giá vốn</h3>
            <BatchImportTax batch={batch} journey={journey.data?.journey_status ?? summary.journeyStatus} allowed={canReadTax} refresh={taxRefresh}
              documents={journey.data?.events.filter(event => event.customs.some(record => record.direction === "import"))
                .map(event => <Documents key={event.id} batchId={batch.id} event={event} />)} />
            {canReadCost && batch.crossBorder && <PartnerBatchCostPanel batch={batch} compact onOpen={() => setCostOpen(true)} />}
            {canReadCost && canReadTax && <details className="cn-detail-reconcile"><summary>Đối soát thuế với đối tác</summary>
              <PartnerCustomsTaxPanel key={batch.id} batchId={String(batch.id)} refresh={taxRefresh} />
            </details>}
          </section>
        </div> },
        { key: "operations", label: "Thông tin vận hành", icon: <ProfileOutlined />, children: <BatchOperationsTab batch={batch} review={review}
          actorNames={user?.id && user.name ? { [user.id]: user.name } : undefined} /> },
      ]} />
    </div>}
  </Modal>;
}
