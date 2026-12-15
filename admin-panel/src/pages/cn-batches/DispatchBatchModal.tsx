import { useRef, useState } from "react";
import { Alert, Button, Checkbox, Col, DatePicker, Form, Input, InputNumber, Modal, Row, Select, Space, Spin, Tag, Typography } from "antd";
import {
  AuditOutlined, CheckOutlined, CheckSquareFilled, ClockCircleOutlined, EditOutlined, HomeOutlined,
  InboxOutlined, LockOutlined, ProfileOutlined, SafetyCertificateOutlined, SendOutlined, TruckOutlined,
} from "@ant-design/icons";
import dayjs, { type Dayjs } from "dayjs";
import type { CnPackage } from "../../shared/types";
import { BatchPackageItems, BatchPackagesTable, BatchReviewAlerts } from "./BatchWorkspaceParts";
import type { BatchDispatchReview, BatchViewModel, DispatchFields } from "./types";
import { saveDispatchProgress } from "./dispatchProgress";
import { useBatchWorkspace } from "./useBatchWorkspace";
import { DispatchBatchSummary, DispatchWizardHeader, DispatchWizardSteps } from "./DispatchWizardParts";
import { formatWeight } from "./helpers";
import { packingReference, validatePacking } from './packingValidation';
import "./batch-workspace.css";
import "./dispatch-wizard.css";

export type DispatchBatchInput = { progress_revision: number };

type Values = Omit<DispatchFields, "departed_at" | "expected_arrival_at"> & {
  departedAt?: Dayjs; expectedArrivalAt?: Dayjs;
  reviewedList?: boolean; reviewedIssues?: boolean; reviewedRoute?: boolean;
};

type Props = {
  batch: BatchViewModel; loading?: boolean; canDispatch: boolean;
  partner?: boolean;
  onCancel: () => void; onSubmit: (input: DispatchBatchInput) => Promise<void>;
};
const toUtc = (value?: Dayjs) => value?.isValid() ? value.toISOString().slice(0, 19).replace("T", " ") : null;
const fromUtc = (value?: string | null) => value ? dayjs(value.replace(" ", "T") + "Z") : undefined;
const packaging = [{ value: "bag", label: "Bao tải" }, { value: "carton", label: "Thùng carton" },
  { value: "cardboard", label: "Nẹp bìa" }, { value: "wood", label: "Đóng gỗ" }];
const shipping = [{ value: "normal", label: "Thường" }, { value: "fast", label: "Nhanh" }];
const packingNumbers = [
  { name: "transport_container_count", label: "Số bao/thùng vận chuyển", integer: true, min: 1 },
  { name: "actual_batch_weight", label: "Khối lượng lô thực tế (kg)", min: 0.01 },
  { name: "package_material_weight", label: "Khối lượng vật liệu đóng gói (kg)", min: 0 },
  { name: "actual_length", label: "Chiều dài (cm)", min: 0.01 },
  { name: "actual_width", label: "Chiều rộng (cm)", min: 0.01 },
  { name: "actual_height", label: "Chiều cao (cm)", min: 0.01 },
] as const;
const transportText = [
  { name: "carrier_name", label: "Đơn vị vận chuyển", required: true },
  { name: "transport_code", label: "Mã chuyến/mã vận chuyển" },
  { name: "route_name", label: "Tuyến/cửa khẩu" },
  { name: "vehicle_plate", label: "Biển số xe" },
  { name: "driver_name", label: "Tài xế/người nhận bàn giao" },
  { name: "driver_phone", label: "Số điện thoại" },
] as const;
const checks = [
  { name: "reviewedList", label: "Tôi đã kiểm tra danh sách kiện và mã vận đơn trong lô." },
  { name: "reviewedIssues", label: "Không còn kiện có ngoại lệ chưa xử lý." },
  { name: "reviewedRoute", label: "Thông tin kho nhận và vận chuyển đã chính xác." },
] as const;

export function DispatchBatchModal({ batch: summary, loading, canDispatch, partner, onCancel, onSubmit }: Props) {
  const workspace = useBatchWorkspace(summary.id, partner);
  if (workspace.batch?.status === "pending" && workspace.review) return <DispatchBatchWizard batch={workspace.batch} review={workspace.review}
    loading={loading} canDispatch={canDispatch} partner={partner} onCancel={onCancel} onSubmit={onSubmit} onReload={workspace.reload} />;
  return <Modal open centered width="min(calc(100vw - 48px), 960px)" rootClassName="cn-batch-workspace cn-dispatch-wizard" onCancel={onCancel}
    title={<DispatchWizardHeader batch={{ ...summary, status: workspace.batch?.status ?? summary.status }} />}
    footer={<Button onClick={onCancel}>Đóng</Button>}>
    {workspace.loading && <div className="cn-workspace-loading"><Spin /></div>}
    {workspace.batch && workspace.batch.status !== "pending" && <Alert showIcon type="info" title="Lô đã rời trạng thái chờ xuất. Tiến độ được khóa." />}
    {workspace.error && <Alert showIcon type="error" title="Không thể tải dữ liệu rà soát lô." description={workspace.error}
      action={<Button onClick={workspace.reload} size="small">Tải lại</Button>} />}
  </Modal>;
}

function DispatchBatchWizard({ batch, review, loading, canDispatch, partner, onCancel, onSubmit, onReload }: Props & {
  review: BatchDispatchReview; onReload: () => void;
}) {
  const [form] = Form.useForm<Values>();
  const [progress, setProgress] = useState(review.progress);
  const [step, setStep] = useState(review.progress?.completed_through ?? 0);
  const [dirty, setDirty] = useState(false);
  const [closeWarning, setCloseWarning] = useState(false);
  const [inspected, setInspected] = useState<CnPackage>();
  const [reviewed, setReviewed] = useState<string[]>(review.progress?.reviewed_package_ids ?? []);
  const [error, setError] = useState<string>();
  const lock = useRef(false);
  const [actionInFlight, setActionInFlight] = useState<"draft" | "next" | "dispatch">();
  const destinationId = Form.useWatch("destination_warehouse_id", form);
  const carrier = Form.useWatch("carrier_name", form);
  const checkedList = Form.useWatch("reviewedList", form);
  const checkedIssues = Form.useWatch("reviewedIssues", form);
  const checkedRoute = Form.useWatch("reviewedRoute", form);
  const packingValues = Form.useWatch(values => values, { form, preserve: true }) as Partial<Values> | undefined;
  const packingErrors = validatePacking(packingValues ?? {}, batch.packages, step >= 1);
  const packingInvalid = Object.keys(packingErrors).length > 0;
  const packingDraftInvalid = Object.keys(validatePacking(packingValues ?? {}, batch.packages)).length > 0;
  const referencePacking = packingReference(batch.packages);
  const enteredVolume = [packingValues?.actual_length, packingValues?.actual_width, packingValues?.actual_height].every(v => typeof v === 'number' && Number.isFinite(v) && v > 0)
    ? Number(packingValues?.actual_length) * Number(packingValues?.actual_width) * Number(packingValues?.actual_height) : null;
  const cm3 = (value: number | null) => value == null ? 'Chưa xác định' : `${value.toLocaleString('vi-VN', { maximumFractionDigits: 6 })} cm³`;
  const kg = (value: number | null | undefined) => value == null ? 'Chưa xác định' : `${value.toLocaleString('vi-VN', { maximumFractionDigits: 2 })} kg`;
  const destination = review.destinations.find(({ id }) => id === destinationId);
  const installedDestination = review.destinations.find(({ id }) => id === batch.receivingWarehouseId);
  const blocked = review.issues.length > 0 || review.packages.some(({ issues }) => issues.length > 0);
  const reviewedAll = batch.packages.length > 0 && batch.packages.every(({ id }) => reviewed.includes(id));
  const canContinue = !blocked && reviewedAll && destination && checkedList && checkedIssues && checkedRoute;
  const handoverCountsConfirmed = reviewedAll && Boolean(checkedList);
  const handoverDestinationConfirmed = Boolean(destination && checkedRoute);
  const handoverReviewed = handoverCountsConfirmed && !blocked && Boolean(checkedIssues);
  const handoverCount = `${reviewed.length}/${batch.packages.length} kiện`;
  const inspectedReview = review.packages.find(({ id }) => id === inspected?.id);
  const working = Boolean(actionInFlight || loading);
  const close = () => {
    if (lock.current || working) return;
    if (dirty) setCloseWarning(true);
    else onCancel();
  };

  const savedFields = review.progress?.fields;
  // A changed package can invalidate retained measurements while review resets to step 0.
  // Keep those inputs accessible so the operator can correct them before saving review.
  const [repairPackingOnReview] = useState(() => Object.keys(validatePacking(savedFields ?? {}, batch.packages)).length > 0);
  const showPacking = step === 1 || (step === 0 && repairPackingOnReview);
  const initialValues = savedFields ? {
    ...Object.fromEntries(Object.entries(savedFields).filter(([, value]) => value !== null)),
    destination_warehouse_id: review.destinations.find(({ id }) => id === savedFields.destination_warehouse_id)?.id,
    departedAt: fromUtc(savedFields.departed_at),
    expectedArrivalAt: fromUtc(savedFields.expected_arrival_at),
    ...Object.fromEntries(checks.map(({ name }) => [name, review.progress?.review_checks.includes(name)])),
  } : {
    destination_warehouse_id: installedDestination?.id, shipping_type: batch.shippingType, packaging_type: batch.packagingType ?? "bag",
    transport_container_count: batch.transportContainerCount ?? 1, actual_batch_weight: batch.actualBatchWeight,
    package_material_weight: batch.packageMaterialWeight ?? 0, departedAt: dayjs(),
    expectedArrivalAt: dayjs().add(batch.shippingType === "fast" ? 3 : 7, "day"),
  };

  const persist = async (complete: boolean) => {
    const { departedAt, expectedArrivalAt, reviewedList, reviewedIssues, reviewedRoute, ...fields } = form.getFieldsValue(true);
    delete fields.packing_confirmation_reason;
    if (batch.crossBorder) delete fields.freight_cost;
    const saved = await saveDispatchProgress(batch.id, {
      expected_revision: progress?.revision ?? 0, review_version: review.version, step: step + 1, complete,
      reviewed_package_ids: reviewed, review_checks: checks.filter(({ name }) => ({ reviewedList, reviewedIssues, reviewedRoute })[name]).map(({ name }) => name),
      fields: { ...fields, departed_at: toUtc(departedAt), expected_arrival_at: toUtc(expectedArrivalAt) },
    }, partner);
    setProgress(saved);
    setDirty(false);
    return saved;
  };

  const run = async (action: "draft" | "next" | "dispatch", closeAfter = false) => {
    if (lock.current || working || (action === "next" && step === 0 && !canContinue)) return;
    if (action === "dispatch" && (!canDispatch || progress?.completed_through !== 3)) return;
    lock.current = true;
    setActionInFlight(action);
    setError(undefined);
    try {
      const invalid = validatePacking(form.getFieldsValue(true), batch.packages, (action === "next" && step >= 1) || action === "dispatch");
      if (Object.keys(invalid).length) {
        form.setFields(Object.entries(invalid).map(([name, message]) => ({ name: name as keyof Values, errors: [message!] })));
        setError('Số liệu đóng gói chưa hợp lệ. Hãy kiểm tra các trường được đánh dấu.');
        return;
      }
      if (action === "next" && step === 1) await form.validateFields(["packaging_type", ...packingNumbers.map(({ name }) => name)]);
      if (action === "next" && step === 2) {
        const values = await form.validateFields(["shipping_type", "carrier_name", "departedAt", "expectedArrivalAt"]);
        if (values.expectedArrivalAt && !values.expectedArrivalAt.isAfter(values.departedAt)) {
          form.setFields([{ name: "expectedArrivalAt", errors: ["Ngày đến dự kiến phải sau thời gian xuất kho."] }]);
          return;
        }
      }
      const saved = action === "dispatch" && !dirty ? progress : await persist(action === "next");
      if (action === "dispatch" && saved?.completed_through === 3) await onSubmit({ progress_revision: saved.revision });
      if (action === "next" && saved && saved.completed_through >= step + 1) setStep(step + 1);
      if (closeAfter) onCancel();
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Vui lòng kiểm tra các trường của bước này.");
    } finally {
      lock.current = false;
      setActionInFlight(undefined);
    }
  };

  return <Modal open centered mask={{ closable: false }} width="min(calc(100vw - 48px), 960px)" rootClassName="cn-batch-workspace cn-dispatch-wizard"
    title={<DispatchWizardHeader batch={batch} />} onCancel={close}
    footer={closeWarning ? <Alert type="warning" showIcon className="cn-workspace-close-warning" title="Bạn muốn lưu thay đổi trước khi đóng?"
      description={<Space wrap>
        <Button disabled={working} onClick={() => setCloseWarning(false)}>Tiếp tục chỉnh sửa</Button>
        <Button type="primary" loading={working} onClick={() => void run("draft", true)}>Lưu và đóng</Button>
        <Button disabled={working} danger onClick={onCancel}>Bỏ thay đổi chưa lưu</Button>
      </Space>} /> : <div className={step === 3 ? "cn-workspace-footer cn-handover-footer" : "cn-workspace-footer"}>
      <div className="cn-dispatch-footer-meta"><Button disabled={working} onClick={close}>Đóng</Button>
        {progress && <Typography.Text type="secondary">Đã lưu {fromUtc(progress.saved_at)?.format("DD/MM HH:mm")}</Typography.Text>}</div>
      <Space wrap>{step > 0 && <Button disabled={working} onClick={() => { setError(undefined); setStep(step - 1); }}>Quay lại</Button>}
        <Button loading={actionInFlight === "draft"} disabled={working || packingDraftInvalid} onClick={() => void run("draft")}>Lưu tiến độ</Button>
        {step < 3 ? <Button type="primary" icon={<SendOutlined />} loading={actionInFlight === "next"} disabled={working || packingInvalid || (step === 0 && !canContinue)}
          onClick={() => void run("next")}>Tiếp tục</Button>
          : canDispatch && <Button className="cn-handover-submit" type="primary" icon={<SendOutlined />} loading={actionInFlight === "dispatch" || loading} disabled={working || packingInvalid || progress?.completed_through !== 3}
            onClick={() => void run("dispatch")}>Xác nhận bàn giao và xuất kho</Button>}
      </Space>
    </div>}>
    <Form<Values> form={form} name="cnDispatch" layout="vertical" disabled={working} className="cn-workspace-step-fields"
      initialValues={initialValues} onValuesChange={() => setDirty(true)}>
      <div className="cn-workspace-stack" style={{ marginBottom: 14 }}>
        <DispatchWizardSteps step={step} progress={progress} />
        <DispatchBatchSummary batch={batch} />
        {progress?.needs_review && <Alert showIcon type="warning" title="Dữ liệu lô đã thay đổi. Hãy kiểm tra lại từ bước đầu." />}
        {error && <Alert showIcon type="error" title={error} action={<Button size="small" disabled={working} onClick={onReload}>
          {dirty ? "Bỏ sửa và tải lại" : "Tải lại tiến độ"}
        </Button>} />}
      </div>
      <div className={step === 0 ? "cn-workspace-stack" : undefined} hidden={step !== 0}>
        <div className="cn-workspace-inline-title">
          <Typography.Title level={4}>Kiểm tra danh sách kiện</Typography.Title>
          <span className="cn-dispatch-review-count">Đã rà soát {reviewed.length}/{batch.packages.length} kiện</span>
        </div>
        <BatchReviewAlerts review={review} compact context={!reviewedAll
          ? `Cần rà soát ${batch.packages.filter(({ id }) => !reviewed.includes(id)).length} kiện. Mở chi tiết từng kiện để xác nhận kết quả kiểm item đã lưu.`
          : "Đã xác nhận rà soát tất cả kiện trong lô."} />
        <BatchPackagesTable packages={batch.packages} review={review} onView={setInspected} reviewed={reviewed} partner={partner} />
        {inspected && <BatchPackageItems pkg={inspected} warnings={inspectedReview?.warnings ?? []} partner={partner} onClose={() => setInspected(undefined)}
          onReview={inspectedReview?.issues.length === 0 ? () => {
            setReviewed((ids) => ids.includes(inspected.id) ? ids : [...ids, inspected.id]);
            setDirty(true);
            setInspected(undefined);
          } : undefined} />}
        <section className="cn-dispatch-confirmation">
        <div>
          <Typography.Title level={5}>Xác nhận trước khi tiếp tục</Typography.Title>
          <div className="cn-workspace-checks">
            {checks.map(({ name, label }) => <Form.Item key={name} name={name} valuePropName="checked">
              <Checkbox disabled={blocked}>{label}</Checkbox>
            </Form.Item>)}
          </div>
        </div>
        <Form.Item label="Kho nhận Việt Nam" name="destination_warehouse_id" rules={[{ required: true, message: "Vui lòng chọn kho nhận." }]}
          extra={!installedDestination ? "Chọn kho đang hoạt động để dùng khi xác nhận xuất." : undefined}>
          <Select disabled={Boolean(batch.crossBorder)} showSearch optionFilterProp="label" placeholder="Chọn kho nhận đang hoạt động" notFoundContent="Không có kho nhận đang hoạt động"
            onChange={() => form.setFieldValue("reviewedRoute", false)}
            options={review.destinations.map(({ id, code, name }) => ({ value: id, label: `${code} — ${name}` }))} />
        </Form.Item>
        </section>
        <Typography.Text type="secondary" className="cn-dispatch-hint">
          {canContinue ? "Sẵn sàng nhập số liệu đóng gói. Lô vẫn chờ xuất kho."
            : "Để tiếp tục: xử lý dữ liệu chưa đạt, rà soát từng kiện, chọn kho nhận và hoàn tất 3 xác nhận."}
        </Typography.Text>
      </div>
      <section className={showPacking ? "cn-workspace-panel cn-workspace-stack" : undefined} hidden={!showPacking}>
        <Typography.Title level={4}>Đóng gói và cân nặng</Typography.Title>
        {step === 0 && repairPackingOnReview && <Alert type="warning" showIcon title="Số liệu đóng gói đã lưu không còn hợp lệ. Sửa các trường được đánh dấu rồi tiếp tục rà soát lô." />}
        <Alert type="info" showIcon title={`Tổng cân kiện gốc: ${kg(referencePacking.weight)} · Thể tích tối thiểu: ${cm3(referencePacking.volume)} · Đang nhập: ${cm3(enteredVolume)}`}
          description="Khối lượng lô thực tế là cân tổng đã gồm vật liệu đóng gói. Kích thước hiện tại dùng cho thể tích toàn lô một lần, không nhân số bao. Kiểm tra thể tích và từng kiện là điều kiện cần, không chứng minh xếp vừa toàn bộ các kiện." />
        {Number(packingValues?.transport_container_count) > 1 && <Alert type="warning" showIcon title="Lô nhiều bao: chưa có số đo và phân bổ kiện cho từng bao. Chỉ kiểm được tổng thể tích và khối lượng lô; chưa thể xác minh từng bao chứa vừa kiện." />}
        <details className="cn-dispatch-packages">
          <summary><span>{batch.packages.length} kiện · Tổng cân hàng {formatWeight(batch.totalWeight)} · {blocked ? "Dữ liệu chưa đạt" : review.packages.some(({ warnings }) => warnings.length) ? "Dữ liệu cần lưu ý" : "Dữ liệu kiện hợp lệ"}</span>
            <span className="cn-dispatch-expand">Xem danh sách kiện</span><span className="cn-dispatch-collapse">Thu gọn danh sách</span></summary>
          {batch.packages.map(pkg => <div key={pkg.id}>Kiện {pkg.tracking_number || pkg.id}: {kg(pkg.weight)} · {[pkg.actual_length, pkg.actual_width, pkg.actual_height].map(n => n == null ? "Chưa đo" : `${n} cm`).join(" × ")}</div>)}
          <BatchPackagesTable packages={batch.packages} review={review} onView={setInspected} reviewed={reviewed} partner={partner} />
        </details>
        {inspected && <BatchPackageItems pkg={inspected} warnings={inspectedReview?.warnings ?? []} partner={partner} onClose={() => setInspected(undefined)} />}
        {[{ title: "Quy cách đóng gói", fields: packingNumbers.slice(0, 1), packaging: true },
          { title: "Cân nặng", fields: packingNumbers.slice(1, 3), packaging: false },
          { title: "Kích thước đóng gói", fields: packingNumbers.slice(3), packaging: false }].map((group) => <div className="cn-dispatch-form-group" key={group.title}>
          <Typography.Title level={5}>{group.title}</Typography.Title>
          <Row gutter={16}>
            {group.packaging && <Col xs={24} sm={12}><Form.Item label="Hình thức đóng gói" name="packaging_type" rules={[{ required: true }]}>
              <Select options={packaging} />
            </Form.Item></Col>}
            {group.fields.map(({ name, label, min, ...field }) => <Col key={name} xs={24} sm={group.fields.length === 3 ? 8 : 12}>
              <Form.Item name={name} label={label} validateStatus={packingErrors[name] ? "error" : undefined} help={packingErrors[name]}
                dependencies={packingNumbers.filter(row => row.name !== name).map(row => row.name)} rules={[{ required: min > 0, type: "number", min,
                message: `Vui lòng nhập ${label.toLowerCase()} từ ${min}.` }, { validator: () => {
                  const message = validatePacking(form.getFieldsValue(true), batch.packages, step >= 1)[name];
                  return message ? Promise.reject(new Error(message)) : Promise.resolve();
                } }]}>
                <InputNumber min={0} precision={"integer" in field ? 0 : 2} placeholder={"integer" in field ? "Nhập số bao/thùng" : "Nhập số đo"} style={{ width: "100%" }} />
              </Form.Item>
            </Col>)}
          </Row>
        </div>)}
        <Typography.Text type="secondary" className="cn-dispatch-hint">Nhấn Lưu tiến độ để lưu số liệu đóng gói hiện tại.</Typography.Text>
      </section>
      <section className={step === 2 ? "cn-workspace-panel cn-workspace-stack" : undefined} hidden={step !== 2}>
        <Typography.Title level={4}>Thông tin tuyến vận chuyển</Typography.Title>
        <Row gutter={16}>
          <Col xs={24} md={8}><Form.Item label="Kho nhận tại Việt Nam"><Input value={destination?.name} readOnly /></Form.Item></Col>
          <Col xs={24} md={8}><Form.Item label="Hình thức vận chuyển" name="shipping_type" rules={[{ required: true }]}><Select disabled={Boolean(batch.crossBorder)} options={shipping} /></Form.Item></Col>
          {transportText.slice(0, 3).map(({ name, label, ...field }) => <Col key={name} xs={24} md={8}>
            <Form.Item name={name} label={label} rules={"required" in field ? [{ required: true, whitespace: true }] : undefined}><Input /></Form.Item>
          </Col>)}
        </Row>
        <Typography.Title level={5}>Thông tin bàn giao và thời gian</Typography.Title>
        <Row gutter={16}>
          {transportText.slice(3).map(({ name, label }) => <Col key={name} xs={24} md={8}>
            <Form.Item name={name} label={label}><Input /></Form.Item>
          </Col>)}
          {!partner && !batch.crossBorder && <Col xs={24} md={8}><Form.Item label="Chi phí vận chuyển (RMB)" name="freight_cost"><InputNumber min={0} style={{ width: "100%" }} /></Form.Item></Col>}
          <Col xs={24} md={12}><Form.Item label="Thời gian xuất kho" name="departedAt" rules={[{ required: true }]}>
            <DatePicker showTime format="DD/MM/YYYY HH:mm" style={{ width: "100%" }} />
          </Form.Item></Col>
          <Col xs={24} md={12}><Form.Item label="Ngày đến dự kiến" name="expectedArrivalAt" rules={[{ required: true }]}>
            <DatePicker showTime format="DD/MM/YYYY HH:mm" style={{ width: "100%" }} />
          </Form.Item></Col>
        </Row>
      </section>
      <section className={step === 3 ? "cn-workspace-panel cn-workspace-stack cn-handover" : undefined} hidden={step !== 3} aria-labelledby="cn-handover-title">
        <div className="cn-handover-heading">
          <span aria-hidden className="cn-handover-heading-icon"><InboxOutlined /></span>
          <div>
            <Typography.Title level={4} id="cn-handover-title">Xác nhận bàn giao</Typography.Title>
            <p>Hoàn tất xác nhận bàn giao để xuất kho và chuyển lô sang giai đoạn vận chuyển.</p>
          </div>
        </div>
        <Alert className="cn-handover-warning" type="warning" showIcon
          title="Xác nhận bàn giao sẽ khóa danh sách kiện và chuyển lô sang Đang vận chuyển." />
        {!canDispatch && <Alert showIcon type="info" title="Cần người có quyền xuất lô để xác nhận bàn giao." />}
        <div className="cn-handover-grid">
          <div className="cn-handover-card">
            <Typography.Title level={5} className="cn-handover-card-heading"><ProfileOutlined /> Thông tin lô xuất kho</Typography.Title>
            <dl className="cn-handover-facts">
              {[
                {
                  label: "Trạng thái kiểm", icon: <SafetyCertificateOutlined />,
                  value: handoverReviewed
                    ? <Tag color="success" icon={<CheckOutlined />}>Đã rà soát</Tag>
                    : <Tag color="warning" icon={<ClockCircleOutlined />}>Chưa rà soát đủ</Tag>,
                },
                { label: "Số lượng kiện", icon: <InboxOutlined />, value: handoverCount },
                { label: "Kho nhận", icon: <HomeOutlined />, value: destination?.name ?? "Chưa chọn" },
                { label: "Đơn vị vận chuyển", icon: <TruckOutlined />, value: carrier?.trim() || "Chưa nhập" },
              ].map(({ label, icon, value }) => (
                <div key={label}>
                  <dt><span aria-hidden>{icon}</span>{label}</dt>
                  <dd>{value}</dd>
                </div>
              ))}
            </dl>
          </div>
          <div className="cn-handover-side">
            <div className="cn-handover-card cn-handover-checks">
              <Typography.Title level={5} className="cn-handover-card-heading"><AuditOutlined /> Xác nhận trước khi bàn giao</Typography.Title>
              <ul>
                <li>
                  {handoverCountsConfirmed ? <CheckSquareFilled aria-hidden /> : <ClockCircleOutlined aria-hidden />}
                  <span>{handoverCountsConfirmed ? "Đã đối soát số kiện" : "Chưa đối soát đủ số kiện"} ({handoverCount})</span>
                </li>
                <li>
                  {handoverDestinationConfirmed ? <CheckSquareFilled aria-hidden /> : <ClockCircleOutlined aria-hidden />}
                  <span>{handoverDestinationConfirmed ? "Đã xác nhận kho nhận" : "Chưa xác nhận kho nhận"}{destination && ` (${destination.name})`}</span>
                </li>
                <li><LockOutlined aria-hidden /><span>Danh sách kiện sẽ được khóa sau khi bàn giao.</span></li>
              </ul>
            </div>
            <div className="cn-handover-card cn-handover-note">
              <Typography.Title level={5} className="cn-handover-card-heading" id="cn-handover-note"><EditOutlined /> Ghi chú bàn giao</Typography.Title>
              <Form.Item name="dispatch_note">
                <Input.TextArea rows={3} aria-labelledby="cn-handover-note" placeholder="Nhập ghi chú bàn giao nếu có..."
                  count={{ max: 4000, show: true, strategy: (value) => Array.from(value).length }} />
              </Form.Item>
            </div>
          </div>
        </div>
      </section>
    </Form>
  </Modal>;
}
