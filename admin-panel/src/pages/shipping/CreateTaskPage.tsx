import { PickupWizard } from "./PickupWizard";
import { ghnModeLabel } from "../../shared/ghn";
import { useEffect, useMemo, useRef, useState } from "react";
import type { ReactNode } from "react";
import dayjs from "dayjs";
import { useGetIdentity } from "@refinedev/core";
import type { User } from "../../shared/types";
import { hasPermission } from "../../shared/auth/permissions";
import {
  Alert, Avatar, Button, Card, Col, DatePicker, Form, Input, Modal, Popover, Radio, Row,
  Select, Skeleton, Table, Tag, Typography, message,
} from "antd";
import type { TableColumnsType } from "antd";
import {
  AppstoreOutlined, ArrowLeftOutlined, ArrowRightOutlined, CarOutlined, CheckOutlined,
  CalendarOutlined, ColumnHeightOutlined, DollarCircleOutlined, ExportOutlined, FileDoneOutlined, FileTextOutlined,
  HomeOutlined, InboxOutlined, InfoCircleOutlined, LockOutlined, RocketOutlined, UnorderedListOutlined, UserOutlined, WalletOutlined,
} from "@ant-design/icons";
import { Link, useNavigate } from "react-router";
import { finishShippingDispatchDraft, issueShippingDispatchDraft, fetchShippingDispatchDraft, cancelShippingDispatchDraft, fetchShippingTaskCreationResult, fetchShippingQueueOptions, fetchShippingTaskContext, fetchShippingTaskGhnPreview, shippingErrorMessage } from "./api";
import type { ShippingDispatchDraft } from "./api";
import { GhnTaskLabelPanel } from "./GhnTaskLabelPanel";
import { formatWeight, ghnStatusLabel } from "./helpers";
import { ShippingTaskSuccess } from "./ShippingTaskSuccess";
import type { CreateShippingTaskInput, ShippingQueueOrder, ShippingTaskContext, ShippingTaskGhnPreview } from "./types";
import "./shipping.css";
import "./dispatch-wizard.css";

type DeliveryForm = Pick<CreateShippingTaskInput, "note" | "transport_note" | "staging_cargo_description"> & { scheduledDate?: dayjs.Dayjs };
type Totals = { orders: number; packages: number; weight: number; settledValue: number };

const formatSettledVnd = (value?: number | null) => `${new Intl.NumberFormat("vi-VN", { maximumFractionDigits: 0 }).format(value ?? 0)} đ`;
const formatSignedVnd = (value: number) => `${value > 0 ? "+" : ""}${formatSettledVnd(value)}`;
const getDispatchModalContainer = () => document.body;

export const ManageShippingTaskLabel = ({ taskId }: { taskId: string }) => (
  <div className="shipping-page">
    <Link to={`/shipping/tasks/${taskId}`}>Quay lại nhiệm vụ xuất hàng</Link>
    <GhnTaskLabelPanel taskId={taskId} canSend management />
  </div>
);

export const ShippingDispatchWizard = ({ requestedIds, selection, onClose }: {
  requestedIds: string[]; selection?: ShippingQueueOrder[]; onClose: (created: boolean) => void;
}) => {
  const { data: identity, isLoading, isError } = useGetIdentity<User>();
  const navigate = useNavigate();
  const [orders, setOrders] = useState<ShippingQueueOrder[]>();
  const [error, setError] = useState("");
  useEffect(() => {
    let active = true;
    setOrders(undefined);
    setError("");
    fetchShippingQueueOptions(requestedIds).then(rows => {
      if (!active) return;
      const chosen = selection?.flatMap(o => o.packages.filter(p => p.can_dispatch));
      const fresh = rows.map(o => ({ ...o, packages: o.packages.filter(p =>
        (!chosen || chosen.some(q => q.id === p.id && q.receive_method === p.receive_method)) && p.can_dispatch
      ) }));
      const packages = fresh.flatMap(o => o.packages);
      if (!requestedIds.length || requestedIds.some(id => !fresh.some(o => o.id === id && o.packages.length))
          || (chosen && chosen.length !== packages.length)) {
        setError(rows.flatMap(o => o.packages).find(p => !p.can_dispatch)?.dispatch_reason || "Điều kiện xuất đã thay đổi. Vui lòng tải lại hàng chờ.");
      } else if (!packages.every(p => p.receive_method === "pickup") && !packages.every(p => p.receive_method === "delivery")) {
        setError("Chọn các kiện có cùng hình thức nhận hàng đã xác minh.");
      } else setOrders(fresh);
    }).catch(e => { if (active) setError(shippingErrorMessage(e)); });
    return () => { active = false; };
  }, [requestedIds, selection, identity?.id]);
  if (!orders) return <Modal open title="Kiểm tra đơn hàng" footer={null} onCancel={() => onClose(false)}>
    {error ? <Alert type="warning" showIcon title={error}/> : <Skeleton active/>}
  </Modal>;
  if (orders[0].packages[0].receive_method === "pickup") {
    return <PickupWizard key={identity?.id} orders={orders} close={id => {
      onClose(!!id);
      if (id) { message.success("Đã tạo nhiệm vụ nhận tại kho"); navigate("/shipping/tasks/" + id); }
    }}/>;
  }
  return <ShippingDispatchWizardContent key={identity?.id ?? "unknown-session"} orders={orders} requestedIds={requestedIds} onClose={onClose}
    identity={identity} identityLoading={isLoading} identityError={isError} />;
};

const ShippingDispatchWizardContent = ({ requestedIds, orders, onClose, identity, identityLoading, identityError }: {
  requestedIds: string[]; orders: ShippingQueueOrder[]; onClose: (created: boolean) => void; identity?: User; identityLoading: boolean; identityError: boolean;
}) => {
  const navigate = useNavigate();
  const actorReady = !identityLoading && !identityError && Boolean(identity?.id) && identity?.status === "active"
    && ["shipping_tasks.create", "exports.create", "export.create"].some(permission => hasPermission(identity, permission));
  const actorMessage = identityLoading ? "Đang xác định tài khoản đăng nhập..." : !identity?.id || identityError
    ? "Không xác định được phiên đăng nhập. Vui lòng đăng nhập lại trước khi tạo nhiệm vụ."
    : identity.status !== "active" ? "Tài khoản không còn hoạt động. Không thể tạo nhiệm vụ xuất hàng."
    : "Tài khoản không có quyền tạo nhiệm vụ xuất hàng.";
  const [form] = Form.useForm<DeliveryForm>();
  const bodyRef = useRef<HTMLDivElement>(null);
  const [step, setStep] = useState(0);
  const [feeChoice, setFeeChoice] = useState<"company" | "customer" | null>(null);
  const [ghnPreview, setGhnPreview] = useState<ShippingTaskGhnPreview | null>(null);
  const [previewLoading, setPreviewLoading] = useState(false);
  const [previewError, setPreviewError] = useState<string | null>(null);
  const [context, setContext] = useState<ShippingTaskContext | null>(null);
  const [contextLoading, setContextLoading] = useState(true);
  const [contextError, setContextError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [dirty, setDirty] = useState(false);
  const [created, setCreated] = useState<Awaited<ReturnType<typeof finishShippingDispatchDraft>> | null>(null);
  const submission = useRef(false);
  const [draft, setDraft] = useState<ShippingDispatchDraft | null>(null);
  const [newPlanDate, setNewPlanDate] = useState<dayjs.Dayjs | null>(null);
  const [checks, setChecks] = useState<ShippingTaskGhnPreview | null>(null);
  const [submitError, setSubmitError] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    setContextLoading(true);
    setContext(null);
    setContextError(null);
    void fetchShippingTaskContext(requestedIds)
      .then((data) => { if (active) setContext(data); })
      .catch((error) => { if (active) setContextError(shippingErrorMessage(error)); })
      .finally(() => { if (active) setContextLoading(false); });
    return () => { active = false; };
  }, [requestedIds]);

  useEffect(() => {
    let active = true;
    if (!requestedIds.length) return;
    void fetchShippingDispatchDraft(requestedIds).then((record) => {
      if (!active || !record || record.task_id || record.state === "confirmed") return;
      setDraft(record);
      const input = JSON.parse(record.input) as CreateShippingTaskInput;
      form.setFieldsValue({ ...input, scheduledDate: dayjs(input.scheduled_delivery_date) });
      setStep(2);
    }).catch((error) => { if (active) setSubmitError(shippingErrorMessage(error)); });
    return () => { active = false; };
  }, [form, requestedIds]);

  useEffect(() => {
    bodyRef.current?.parentElement?.scrollTo(0, 0);
  }, [step, created]);

  useEffect(() => {
    if (!dirty || created) return;
    const warn = (event: BeforeUnloadEvent) => event.preventDefault();
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [created, dirty]);

  const totals = useMemo<Totals>(() => ({
    orders: orders.length,
    packages: orders.reduce((sum, order) => sum + order.package_count, 0),
    weight: orders.reduce((sum, order) => sum + order.total_weight, 0),
    settledValue: orders.reduce((sum, order) => sum + order.settled_value, 0),
  }), [orders]);
  const allOrdersEligible = requestedIds.length > 0 && requestedIds.length === orders.length;
  const pickupAtWarehouse = context?.payments.some((payment) => payment.delivery_method === "pickup_at_warehouse");
  const paymentReady = !!context?.payments.length && context.payments.every((payment) =>
    ["cod_approved", "prepaid_complete", "postpaid_approved"].includes(payment.status));
  const feeIncrease = (ghnPreview?.fee_difference ?? 0) > 0;
  const readyToCreate = actorReady && allOrdersEligible && paymentReady && !pickupAtWarehouse && !previewLoading
    && ghnPreview?.can_create_ghn_order === true && (!feeIncrease || feeChoice === "company");

  const selectedOrderColumns: TableColumnsType<ShippingQueueOrder> = [
    { title: "Mã đơn hàng", dataIndex: "order_code", width: 140, render: (value, row) => <Link to={`/orders/show/${row.id}`} className="shipping-table__order-link">{value}</Link> },
    {
      title: "Mã vận đơn",
      dataIndex: "tracking_numbers",
      width: 115,
      render: (values: string[]) => {
        if (!values.length) return "—";
        if (values.length === 1) return <span className="shipping-tracking-compact">{values[0]}</span>;
        return <Popover title="Danh sách mã vận đơn" content={<div className="shipping-tracking-popover">{values.map((value) => <span key={value}>{value}</span>)}</div>} trigger={["hover", "click"]}>
          <Button type="link" className="shipping-tracking-more">{values[0]} <span>+{values.length - 1}</span></Button>
        </Popover>;
      },
    },
    { title: "Khách hàng", width: 125, render: (_, row) => <div><strong>{row.customer_name}</strong>{row.customer_phone && <small className="shipping-table__subtext">{row.customer_phone}</small>}</div> },
    { title: "Số kiện", dataIndex: "package_count", align: "center", width: 57 },
    { title: "Khối lượng", dataIndex: "total_weight", align: "right", width: 78, render: (value) => formatWeight(value) },
    { title: "Giá trị đã tất toán", dataIndex: "settled_value", align: "right", width: 103, render: (value) => formatSettledVnd(value) },
    { title: "Trạng thái", align: "center", width: 112, render: (_, row) =>
      row.packages.some((parcel) => (parcel.cod_held_vnd ?? 0) > 0)
        ? <Tag color="gold" bordered={false}>Đã duyệt COD</Tag>
        : <Tag color="blue" bordered={false}>Đủ điều kiện xuất</Tag> },
  ];

  const leaveToList = () => {
    if (submission.current) return;
    if (created || (!dirty && !draft)) { onClose(Boolean(created)); return; }
    Modal.confirm({ title: "Đóng cửa sổ tạo nhiệm vụ?", content: draft ? "Hồ sơ GHN đã lưu và có thể mở lại từ cùng danh sách đơn." : "Thông tin chưa lưu sẽ bị mất.", okText: "Đóng", cancelText: "Ở lại", onOk: () => onClose(false) });
  };
  const refreshGhnPreview = async (serviceId?: number, checkOnly = false) => {
    if (!allOrdersEligible || !paymentReady || pickupAtWarehouse || !context?.warehouse || previewLoading) return;
    setPreviewLoading(true);
    setFeeChoice(null);
    setPreviewError(null);
    try {
      const result = await fetchShippingTaskGhnPreview(orders.map((order) => order.id), serviceId, checkOnly);
      setChecks(result);
      setGhnPreview(checkOnly ? null : result);
    } catch (error) {
      setGhnPreview(null);
      setChecks(null);
      setPreviewError(shippingErrorMessage(error));
    } finally {
      setPreviewLoading(false);
    }
  };
  const enterDeliveryStep = () => {
    setGhnPreview(null);
    setPreviewError(null);
    setChecks(null);
    setStep(1);
  };
  const submit = async () => {
    if (!actorReady) { setSubmitError(actorMessage); return; }
    if (submission.current || draft?.order_code || (!draftNeedsReview && (!readyToCreate || !ghnPreview))) return;
    submission.current = true;
    setSubmitError(null);
    setSubmitting(true);
    try {
      if (draft && draftNeedsReview) {
        setDraft(await issueShippingDispatchDraft(JSON.parse(draft.input) as CreateShippingTaskInput, draft.state === "retry_ready"));
        return;
      }
      if (!ghnPreview) return;
      const { scheduledDate, ...values } = await form.validateFields();
      const plannedDate = ghnPreview.estimated_delivery_at ? dayjs(ghnPreview.estimated_delivery_at) : scheduledDate;
      if (!plannedDate) return;
      const input: CreateShippingTaskInput = {
        ...values,
        order_ids: orders.map((order) => order.id),
        carrier_code: "ghn",
        scheduled_delivery_date: plannedDate.format("YYYY-MM-DD"),
        vn_warehouse_id: ghnPreview.warehouse.id,
        service_type: ghnPreview.service_name,
        ghn_service_id: ghnPreview.service_id,
        ghn_service_type_id: ghnPreview.service_type_id,
        delivery_method: "door_delivery",
        estimated_shipping_fee: ghnPreview.current_fee,
        company_pays_ghn_difference: feeChoice === "company",
      };
      setDraft(await issueShippingDispatchDraft(input));
      setDirty(false);
    } catch (error) {
      setSubmitError(shippingErrorMessage(error));
    }
    finally { submission.current = false; setSubmitting(false); }
  };

  const finish = async () => {
    if (!actorReady) { setSubmitError(actorMessage); return; }
    if (!draft || draft.state !== "issued" || submission.current) return;
    submission.current = true;
    setSubmitting(true);
    setSubmitError(null);
    try {
      const result = await finishShippingDispatchDraft(draft.id, newPlanDate?.format("YYYY-MM-DD"));
      showCreationResult(result, draft);
      if (!result.recovered) message.success(result.message);
    } catch (error) {
      try {
        const result = await fetchShippingTaskCreationResult(draft.id);
        if (result) { showCreationResult(result, draft); return; }
      } catch (recoveryError) {
        setSubmitError(shippingErrorMessage(recoveryError));
        return;
      }
      setSubmitError(shippingErrorMessage(error));
    }
    finally { submission.current = false; setSubmitting(false); }
  };

  const cancel = () => {
    if (!draft || submitting) return;
    Modal.confirm({
      title: draft.order_code ? "Yêu cầu GHN hủy vận đơn?" : "Hủy hồ sơ chuẩn bị GHN?",
      content: draft.order_code ?? `Hệ thống sẽ tra cứu mã tham chiếu ${draft.client_order_code} trước khi hủy hồ sơ.`,
      okText: "Yêu cầu hủy",
      onOk: async () => {
        try {
          await cancelShippingDispatchDraft(draft.id);
          setDraft(null);
          setGhnPreview(null);
          setChecks(null);
          setSubmitError(null);
        } catch (error) {
          setDraft(await fetchShippingDispatchDraft(requestedIds).catch(() => draft));
          setSubmitError(shippingErrorMessage(error));
        }
      },
    });
  };

  const showCreationResult = (result: NonNullable<typeof created>, current: ShippingDispatchDraft) => {
    if (result.task.status === "cancelled") {
      throw new Error("Nhiệm vụ của lần xác nhận này đã hủy. Hãy chọn lại kiện từ danh sách chờ xuất.");
    }
    if (result.ghn_order_code !== current.order_code) {
      throw new Error("Mã GHN trong kết quả khác với hồ sơ đang xác nhận. Vui lòng đối chiếu nhiệm vụ.");
    }
    setCreated(result);
    setDirty(false);
  };

  const checkCreationResult = async () => {
    if (!draft) return;
    try {
      const result = await fetchShippingTaskCreationResult(draft.id);
      if (result) showCreationResult(result, draft);
    } catch (error) { message.error(shippingErrorMessage(error)); }
  };

  const preparedInput = draft ? JSON.parse(draft.input) as CreateShippingTaskInput : null;
  const draftNeedsReview = draft?.state === "unknown" || draft?.state === "retry_ready";
  const finalErrors = submitError || draft?.error;

  const canEnterDelivery = allOrdersEligible && paymentReady && !pickupAtWarehouse;
  const hasValidGhnResponse = checks?.validation_status === "valid";
  const paymentSummary = <PaymentContext context={context} loading={contextLoading} error={contextError} />;
  const orderTable = <SelectedOrderTable orders={orders} columns={selectedOrderColumns} totals={totals} />;
  const previousDeliveryStep = () => {
    setGhnPreview(null);
    setStep(0);
  };

  const footer = created ? <div className="dispatch-wizard__actions dispatch-wizard__actions--result">
    <Button icon={<UnorderedListOutlined />} onClick={leaveToList}>Về danh sách chờ xuất</Button>
    <Button type="primary" icon={<ExportOutlined />} onClick={() => navigate(`/shipping/tasks/${created.task.id}`)}>Xem chi tiết nhiệm vụ</Button>
  </div> : <div className="dispatch-wizard__actions">
    {step === 0 && <>
      <Button onClick={leaveToList}>Hủy</Button>
      <Button type="primary" icon={<ArrowRightOutlined />} disabled={!actorReady || !canEnterDelivery} onClick={enterDeliveryStep}>Tiếp tục</Button>
    </>}
    {step === 1 && <>
      <Button icon={<ArrowLeftOutlined />} onClick={previousDeliveryStep}>Quay lại</Button>
      <Button type="primary" icon={<ArrowRightOutlined />} disabled={!actorReady} onClick={() => setStep(2)}>Tiếp tục</Button>
    </>}
    {step === 2 && <>
      <Button icon={<ArrowLeftOutlined />} disabled={submitting} onClick={() => setStep(1)}>Quay lại</Button>
      {draft?.order_code
        ? <Button type="primary" icon={<ArrowRightOutlined />} disabled={!actorReady || draft.state !== "issued"} onClick={() => setStep(3)}>Tiếp tục</Button>
        : <Button type="primary" icon={<CheckOutlined />} loading={submitting}
        disabled={!actorReady || (!readyToCreate && !draftNeedsReview)} onClick={() => void submit()}>
        {draft?.state === "retry_ready" ? "Gửi lại cùng mã tham chiếu" : draftNeedsReview ? "Đối chiếu mã đã gửi" : "Tạo mã vận đơn GHN"}
      </Button>}
    </>}
    {step === 3 && draft && preparedInput && <>
      <Button icon={<ArrowLeftOutlined />} disabled={submitting} onClick={() => { setSubmitError(null); setStep(2); }}>Quay lại</Button>
      <Button type="primary" icon={<ArrowRightOutlined />} loading={submitting}
        disabled={!actorReady || draft.state !== "issued" || (!newPlanDate && dayjs(preparedInput.scheduled_delivery_date).isBefore(dayjs(), "day"))}
        onClick={() => void finish()}>Xác nhận tạo nhiệm vụ</Button>
    </>}
  </div>;

  return <Modal
    open
    centered
    className="dispatch-wizard"
    classNames={{ wrapper: "dispatch-wizard-wrap" }}
    width={1220}
    getContainer={getDispatchModalContainer}
    onCancel={leaveToList}
    closable={!submitting}
    keyboard={!submitting}
    mask={{ closable: false }}
    title={<>
      <div className="dispatch-wizard__heading">
        <span className="dispatch-wizard__heading-icon"><InboxOutlined /></span>
        <div><h2>Tạo nhiệm vụ xuất hàng</h2><p>Thiết lập thông tin và xác nhận vận chuyển</p></div>
      </div>
      {!created && <DispatchStepper step={step} />}
    </>}
    footer={footer}
  >
    <div ref={bodyRef} className="dispatch-wizard__body-content">
      {!actorReady && <Alert showIcon type={identityLoading ? "info" : "error"} message={actorMessage} />}
      {created ? <ShippingTaskSuccess result={created} onCheck={checkCreationResult} />
        : <>
        {!allOrdersEligible && <Alert type="error" showIcon message="Có đơn hàng chưa đủ điều kiện xuất" description="Kiểm tra tình trạng phiếu thanh toán, phê duyệt COD và các kiện đang chờ xuất." />}

        {step === 0 && <>
          <Alert type="info" showIcon message={`Bạn đã chọn ${requestedIds.length} đơn hàng từ danh sách chờ xuất.`} description="Vui lòng kiểm tra lại thông tin đơn hàng trước khi tiếp tục." />
          <Overview totals={totals} remaining={context?.payments.length ? context.payments.reduce((sum, payment) => sum + payment.remaining_vnd, 0) : undefined} />
          <div className="dispatch-wizard__layout">
            <DispatchCard icon={<FileTextOutlined />} title={`Đơn hàng đủ điều kiện đã chọn (${totals.orders})`}>{orderTable}</DispatchCard>
            <DispatchCard icon={<WalletOutlined />} title="Tóm tắt thanh toán">
              {paymentSummary}
              {pickupAtWarehouse && <Alert type="info" showIcon message="Khách nhận tại kho Việt Nam" description={<Link to="/vietnam-warehouse">Mở Kho hàng Việt Nam để xử lý nhận tại kho</Link>} />}
            </DispatchCard>
          </div>
        </>}

        {step > 0 && <div hidden={step === 3}>
          <Form<DeliveryForm> form={form} layout="vertical" disabled={submitting || Boolean(draft?.order_code)} onValuesChange={() => setDirty(true)}>
            <div hidden={step !== 1}>
              <div className="dispatch-wizard__layout dispatch-wizard__layout--details">
                <div className="dispatch-wizard__stack">
                  <DispatchCard icon={<HomeOutlined />} title="Thông tin người phụ trách và kho xuất">
                    <Form.Item label="Nhân viên phụ trách xuất hàng">
                      <div className="dispatch-wizard__current-actor" role="group" aria-label="Nhân viên phụ trách xuất hàng">
                        <Avatar size={44} icon={!identity?.name ? <UserOutlined /> : undefined}>{identity?.name?.trim().charAt(0).toLocaleUpperCase()}</Avatar>
                        <div><strong>{identity?.name || "Chưa xác định tài khoản"}</strong><span>{identity?.role?.name || "Chưa xác định vai trò"}</span>
                          <small><LockOutlined /> Tự động xác định theo tài khoản đăng nhập</small></div>
                      </div>
                    </Form.Item>
                    <div className="dispatch-wizard__rows">
                      <ReadOnlyField label="Kho xuất hàng" value={context?.warehouse?.name ?? "Chưa xác định kho"} subtext={context?.warehouse?.address} loading={contextLoading} />
                      <ReadOnlyField label="Cửa hàng GHN thử nghiệm" value={context?.shop_id ?? "Chưa cấu hình"} />
                      <ReadOnlyField label="Xác minh điểm lấy hàng" value={draft?.order_code ? "Đã cấp mã từ điểm lấy hàng đã lưu" : hasValidGhnResponse && checks?.can_create_ghn_order ? "Đã kiểm tra với GHN" : "Chưa xác minh đầy đủ"} />
                    </div>
                    {context?.warehouse_error && <Alert type="error" showIcon message={context.warehouse_error}
                      description={<Link to="/vietnam-warehouse">Kiểm tra phiếu nhập và cấu hình tại Kho hàng Việt Nam</Link>} />}
                  </DispatchCard>
                  <DispatchCard icon={<UserOutlined />} title="Người nhận và địa chỉ giao hàng">
                    {context?.payments.some((payment) => payment.address) ? context.payments.map((payment) => payment.address && <div className="dispatch-wizard__recipient" key={payment.voucher_code}>
                      <strong>{payment.address.receiver_name}</strong>
                      <span>{payment.address.receiver_phone}</span>
                      <span>{payment.address.full_address || payment.address.address_line}</span>
                      <div><Tag>Tỉnh {payment.address.province_code || "—"}</Tag><Tag>Huyện {payment.address.district_code || "—"}</Tag><Tag>Xã {payment.address.ward_code || "—"}</Tag></div>
                    </div>) : <Typography.Text type="secondary">{contextLoading ? "Đang tải địa chỉ đã chốt..." : "Chưa có địa chỉ giao hàng đã chốt."}</Typography.Text>}
                  </DispatchCard>
                </div>
                <aside className="dispatch-wizard__stack">
                  <DispatchCard icon={<FileDoneOutlined />} title="Tóm tắt đơn hàng">
                    <GhnExportSummary totals={totals} />
                    <PaymentContext context={context} loading={contextLoading} error={contextError} compact />
                  </DispatchCard>
                  <DispatchCard icon={<CheckOutlined />} title="Kiểm tra dữ liệu">
                    <DispatchChecklist rows={[
                      ["Kho xuất đã được xác định", !!context?.warehouse && !context.warehouse_error],
                      ["Có thông tin người nhận đã chốt", !!context?.payments.length && context.payments.every(({ address }) => Boolean(address?.receiver_name && address.receiver_phone))],
                      ["Địa chỉ đã qua kiểm tra GHN", Boolean(draft?.order_code || (hasValidGhnResponse && checks?.can_create_ghn_order))],
                      ["Phiếu thanh toán đủ điều kiện", paymentReady],
                    ]} />
                  </DispatchCard>
                </aside>
              </div>
            </div>

            <div hidden={step !== 2}>
              <div className="dispatch-wizard__layout">
                <div className="dispatch-wizard__stack">
                  <DispatchCard icon={<CarOutlined />} title="Thông số vận chuyển GHN">
                    <div className="dispatch-wizard__quote-actions">
                      <Button icon={<RocketOutlined />} disabled={!context?.warehouse || !paymentReady || submitting || !!draft?.order_code} loading={previewLoading} onClick={() => void refreshGhnPreview(undefined, true)}>Kiểm tra thông tin GHN</Button>
                      <Button disabled={!checks || submitting || !!draft?.order_code} loading={previewLoading} onClick={() => void refreshGhnPreview(checks?.service_id)}>Báo giá GHN</Button>
                    </div>
                    {previewLoading && <Skeleton active paragraph={{ rows: 3 }} />}
                    {!previewLoading && previewError && <Alert type="error" showIcon message="Không thể kiểm tra thông tin GHN" description={previewError} action={<div className="shipping-ghn-error__actions"><Button size="small" onClick={() => void refreshGhnPreview(undefined, true)}>Kiểm tra lại</Button><Link to={/kho|lấy hàng/i.test(previewError) ? "/vietnam-warehouse" : "/payment-vouchers"}>Kiểm tra cấu hình</Link></div>} />}
                    {!previewLoading && ghnPreview ? <GhnPreviewDetails preview={ghnPreview} onServiceChange={(serviceId) => { if (!draft?.order_code) void refreshGhnPreview(serviceId); }} /> : <div className="dispatch-wizard__metrics">
                      <ReadOnlyField label="Đơn vị vận chuyển" value="GHN" />
                      <ReadOnlyField label="Dịch vụ GHN" value={preparedInput?.service_type ?? checks?.service_name} />
                      <ReadOnlyField label="Số kiện" value={`${context?.package_count ?? totals.packages} kiện`} />
                      <ReadOnlyField label="Khối lượng thực tế" value={formatWeight(context?.total_weight ?? totals.weight)} />
                      <ReadOnlyField label="Kích thước gửi GHN" value={formatDraftDimensions(draft)} />
                      <ReadOnlyField label="Dự kiến giao" value={formatGhnDate(draft?.expected_delivery_at)} />
                    </div>}
                    {!previewLoading && ghnPreview && !ghnPreview.estimated_delivery_at && <Form.Item name="scheduledDate" label="Ngày giao dự kiến nội bộ" rules={[{ required: true, message: "Chọn ngày dự kiến vì GHN chưa cung cấp lịch giao." }]}>
                      <DatePicker format="DD/MM/YYYY" disabledDate={(date) => date.isBefore(dayjs(), "day")} />
                    </Form.Item>}
                    {!!context?.packages.length && <ul className="dispatch-wizard__parcels">
                      {context.packages.map((parcel) => <li key={parcel.id}>{parcel.tracking_number ?? parcel.id} · {formatWeight(parcel.weight)} · {parcel.length} × {parcel.width} × {parcel.height} cm</li>)}
                    </ul>}
                  </DispatchCard>
                  <DispatchCard icon={<DollarCircleOutlined />} title="Đối chiếu cước và COD">
                    {ghnPreview ? <FeeComparison preview={ghnPreview} /> : draft?.order_code && preparedInput ? <div className="shipping-ghn-fee-grid">
                      <ReadOnlyField label="Cước GHN đã báo giá" value={formatSettledVnd(preparedInput.estimated_shipping_fee)} />
                      <ReadOnlyField label="Chênh lệch đã ghi nhận" value={draft.fee_difference_vnd == null ? undefined : formatSignedVnd(draft.fee_difference_vnd)} />
                      <ReadOnlyField label="COD đã gửi GHN" value={draft.cod_vnd == null ? undefined : formatSettledVnd(draft.cod_vnd)} />
                      <ReadOnlyField label="Bên chịu cước" value={preparedInput.company_pays_ghn_difference ? "Cửa hàng GHN · Doanh nghiệp chịu chênh lệch" : "Cửa hàng GHN"} />
                    </div> : <Typography.Text type="secondary">Báo giá GHN để đối chiếu với cước trên phiếu.</Typography.Text>}
                    {feeIncrease && <Radio.Group aria-label="Bên chịu chênh lệch cước" value={feeChoice} disabled={submitting} onChange={(event) => setFeeChoice(event.target.value)}>
                      <Radio value="company">Doanh nghiệp chịu chênh lệch {formatSettledVnd(ghnPreview?.fee_difference)}, giữ nguyên COD</Radio>
                      <Radio value="customer">Khách chịu chênh lệch</Radio>
                    </Radio.Group>}
                    {feeIncrease && !feeChoice && <Alert type="warning" showIcon message="Chọn bên chịu chênh lệch cước trước khi gửi." />}
                    {feeIncrease && feeChoice === "customer" && <Alert type="warning" showIcon message="Cần điều chỉnh phiếu và duyệt lại khoản COD trước khi gửi GHN"
                      action={<Link to="/payment-vouchers">Mở phiếu thanh toán</Link>} />}
                  </DispatchCard>
                  <DispatchCard icon={<FileTextOutlined />} title="Ghi chú và mô tả hàng hóa">
                    <Row gutter={16}>
                      <Col xs={24} md={12}><Form.Item name="note" label="Ghi chú giao hàng"><Input.TextArea showCount maxLength={250} rows={2} placeholder="Nhập ghi chú giao hàng nếu có..." /></Form.Item></Col>
                      <Col xs={24} md={12}><Form.Item name="transport_note" label="Ghi chú nội bộ"><Input.TextArea maxLength={1000} rows={2} placeholder="Lưu ý nội bộ cho quá trình xuất hàng..." /></Form.Item></Col>
                      {context?.payments.some((payment) => payment.status === "cod_approved") && <Col xs={24}><Form.Item name="staging_cargo_description" label="Mô tả hàng hóa gửi GHN" rules={[{ required: true, whitespace: true, message: "Nhập nội dung hàng hóa đã kiểm." }]}><Input maxLength={500} /></Form.Item></Col>}
                    </Row>
                  </DispatchCard>
                  {draft?.order_code && <DispatchDraftSummary draft={draft} />}
                </div>
                <aside className="dispatch-wizard__stack">
                  <DispatchCard icon={<InfoCircleOutlined />} title="Tóm tắt vận chuyển">
                    <div className="dispatch-wizard__rows">
                      <ReadOnlyField label="Cửa hàng GHN thử nghiệm" value={draft?.shop_id ?? context?.shop_id} />
                      <ReadOnlyField label="Kho lấy hàng" value={ghnPreview?.warehouse.name ?? context?.warehouse?.name} />
                      {draft?.order_code && <ReadOnlyField label="Mã vận đơn GHN" value={draft.order_code} subtext={ghnStatusLabel(draft.carrier_status)} />}
                      {draftNeedsReview && <ReadOnlyField label="Mã tham chiếu GHN" value={draft?.client_order_code} />}
                    </div>
                    <GhnExportSummary totals={totals} preview={ghnPreview} />
                    {paymentSummary}
                    {(draft?.order_code || draft?.state === "failed") && <div className="dispatch-wizard__quote-actions">
                      <Button danger disabled={submitting} onClick={cancel}>{draft.order_code ? "Yêu cầu hủy vận đơn GHN" : "Hủy hồ sơ chuẩn bị"}</Button>
                    </div>}
                  </DispatchCard>
                  {checks?.ghn_blocking_reasons.map((reason) => <Alert key={reason} type="warning" showIcon message={reason} />)}
                  {!draft?.order_code && readyToCreate && <Alert type="info" showIcon message="Mã GHN sẽ được tạo bằng địa chỉ giao hàng đã chốt." />}
                  {finalErrors && <Alert type="error" showIcon message="Hồ sơ GHN cần xử lý" description={finalErrors} />}
                </aside>
              </div>
            </div>
          </Form>
        </div>}

        {step === 3 && draft?.order_code && preparedInput && <div className="dispatch-wizard__layout">
          <div className="dispatch-wizard__stack">
            <DispatchCard icon={<FileTextOutlined />} title="Tóm tắt đơn hàng">{orderTable}</DispatchCard>
            <DispatchCard icon={<UserOutlined />} title="Kho xuất, người phụ trách và người nhận">
              <div className="dispatch-wizard__rows">
                <ReadOnlyField label="Kho xuất" value={context?.warehouse?.name} subtext={draft.pickup_address ?? context?.warehouse?.address} />
                <ReadOnlyField label="Nhân viên phụ trách" value={identity?.name} />
                <ReadOnlyField label="Người nhận đã gửi GHN" value={draft.recipient_name} />
                <ReadOnlyField label="Số điện thoại" value={draft.recipient_phone} />
                <ReadOnlyField label="Địa chỉ nhận" value={draft.recipient_address} subtext={[draft.recipient_district, draft.recipient_ward].filter(Boolean).join(" / ")} />
                {preparedInput.note && <ReadOnlyField label="Ghi chú giao hàng" value={preparedInput.note} />}
                {preparedInput.transport_note && <ReadOnlyField label="Ghi chú nội bộ" value={preparedInput.transport_note} />}
              </div>
            </DispatchCard>
            <DispatchCard icon={<CarOutlined />} title="Vận chuyển GHN">
              <div className="dispatch-wizard__metrics">
                <ReadOnlyField label="Dịch vụ" value={preparedInput.service_type} />
                <ReadOnlyField label="Cửa hàng GHN thử nghiệm" value={draft.shop_id} />
                <ReadOnlyField label="Kho lấy hàng" value={context?.warehouse?.name} />
                <ReadOnlyField label="Cước báo giá" value={formatSettledVnd(preparedInput.estimated_shipping_fee)} />
                <ReadOnlyField label="COD gửi GHN" value={draft.cod_vnd == null ? undefined : formatSettledVnd(draft.cod_vnd)} />
                <ReadOnlyField label="Dự kiến giao" value={formatGhnDate(draft.expected_delivery_at)} />
              </div>
              <div className="dispatch-wizard__rows">
                <ReadOnlyField label="Bên chịu cước" value={preparedInput.company_pays_ghn_difference ? "Cửa hàng GHN · Doanh nghiệp chịu chênh lệch" : "Cửa hàng GHN"} />
              </div>
            </DispatchCard>
            <DispatchDraftSummary draft={draft} />
          </div>
          <aside className="dispatch-wizard__stack">
            <DispatchCard icon={<WalletOutlined />} title="Tình trạng trước khi lưu nhiệm vụ">
              <div className="dispatch-wizard__rows">
                <ReadOnlyField label="Nhiệm vụ xuất hàng" value="Chưa lưu nhiệm vụ" />
                <ReadOnlyField label="Mã GHN đã cấp" value={draft.order_code} />
                <ReadOnlyField label="Trạng thái GHN" value={ghnStatusLabel(draft.carrier_status) ?? "Chưa có phản hồi trạng thái"} />
              </div>
              {paymentSummary}
            </DispatchCard>
            {dayjs(preparedInput.scheduled_delivery_date).isBefore(dayjs(), "day") && <DispatchCard icon={<CalendarOutlined />} title="Ngày giao nội bộ đã qua">
              <DatePicker value={newPlanDate} onChange={setNewPlanDate} disabledDate={(value) => value.isBefore(dayjs(), "day")}
                placeholder="Chọn ngày giao nội bộ mới" format="DD/MM/YYYY" />
            </DispatchCard>}
            {submitError && <Alert type="error" showIcon message={submitError} />}
            <DispatchCard icon={<CheckOutlined />} title="Kiểm tra trước khi lưu">
              <DispatchChecklist rows={[
                ["Đơn hàng đã chọn", requestedIds.length > 0],
                ["Thông tin vận chuyển đã lưu trong hồ sơ GHN", Boolean(draft.order_code)],
                ["Vận đơn GHN có thể dùng để lưu nhiệm vụ", draft.state === "issued"],
              ]} />
            </DispatchCard>
            <Alert showIcon type="info" message="Xác nhận để lưu nhiệm vụ xuất hàng cùng thông tin GHN đã cấp." />
          </aside>
        </div>}
      </>}
    </div>
  </Modal>;
};

const dispatchSteps = ["Chọn đơn hàng", "Thông tin xuất hàng", "Vận chuyển GHN & cước", "Xác nhận"];

const DispatchStepper = ({ step }: { step: number }) => (
  <ol className="dispatch-wizard__steps" aria-label="Các bước tạo nhiệm vụ xuất hàng">
    {dispatchSteps.map((title, index) => <li key={title} aria-current={index === step ? "step" : undefined} data-complete={index < step}>
      <div><span aria-hidden="true">{index < step ? <CheckOutlined /> : index + 1}</span><strong>{title}</strong></div>
    </li>)}
  </ol>
);

const DispatchCard = ({ title, icon, children }: { title: string; icon: ReactNode; children: ReactNode }) => (
  <Card size="small" className="dispatch-wizard__card" title={<div className="dispatch-wizard__card-title">{icon}<h3>{title}</h3></div>}>{children}</Card>
);

const DispatchChecklist = ({ rows }: { rows: [string, boolean][] }) => (
  <ul className="dispatch-wizard__checklist">
    {rows.map(([label, verified]) => <li key={label} data-verified={verified}>
      <span aria-hidden="true">{verified ? <CheckOutlined /> : <InfoCircleOutlined />}</span>
      <span>{label}</span><small>{verified ? "Đã kiểm tra" : "Chưa xác nhận"}</small>
    </li>)}
  </ul>
);

const formatGhnDate = (value?: string | null) => value ? dayjs(value).format("DD/MM/YYYY HH:mm") : "GHN chưa cung cấp";
const formatDraftDimensions = (draft: ShippingDispatchDraft | null) =>
  draft?.length != null && draft.width != null && draft.height != null ? `${draft.length} × ${draft.width} × ${draft.height} cm` : undefined;

function DispatchDraftSummary({ draft }: { draft: ShippingDispatchDraft }) {
  return <DispatchCard icon={<CarOutlined />} title="Vận đơn GHN đã cấp"><div className="dispatch-wizard__metrics">
    <ReadOnlyField label="Mã vận đơn GHN" value={draft.order_code} />
    <ReadOnlyField label="Mã tham chiếu" value={draft.client_order_code} />
    <ReadOnlyField label="Trạng thái" value={draft.state === "cancellation_pending" ? "Chờ GHN xác nhận hủy" : ghnStatusLabel(draft.carrier_status) ?? "Đã cấp mã"} />
    <ReadOnlyField label="Thời điểm cấp mã" value={draft.created_at ? dayjs(draft.created_at).format("DD/MM/YYYY HH:mm") : undefined} />
    <ReadOnlyField label="Cước tạo vận đơn" value={draft.create_fee_vnd == null ? undefined : formatSettledVnd(draft.create_fee_vnd)} />
    <ReadOnlyField label="Cước đối soát GHN" value={draft.soc_fee_vnd == null ? "GHN chưa cung cấp" : formatSettledVnd(draft.soc_fee_vnd)} />
    <ReadOnlyField label="Chênh lệch báo giá so với cước đã chốt" value={draft.fee_difference_vnd == null ? undefined : formatSettledVnd(draft.fee_difference_vnd)} />
    <ReadOnlyField label="COD gửi GHN" value={draft.cod_vnd == null ? undefined : formatSettledVnd(draft.cod_vnd)} />
    <ReadOnlyField label="Thông số gửi GHN" value={[draft.weight != null ? `${draft.weight} g` : undefined, formatDraftDimensions(draft)].filter(Boolean).join(" · ")} />
    <ReadOnlyField label="Khối lượng tính cước" value={draft.chargeable_weight_g == null ? "GHN chưa cung cấp" : draft.chargeable_weight_g + " g"} />
    <ReadOnlyField label="Dự kiến giao" value={formatGhnDate(draft.expected_delivery_at)} />
  </div></DispatchCard>;
}

const SelectedOrderTable = ({ orders, columns, totals }: { orders: ShippingQueueOrder[]; columns: TableColumnsType<ShippingQueueOrder>; totals: Totals }) => <Table<ShippingQueueOrder> rowKey="id" className="shipping-create-orders" columns={columns} dataSource={orders} size="small" pagination={false} scroll={{ x: 730 }} locale={{ emptyText: "Không có đơn hợp lệ để tạo nhiệm vụ." }} summary={() => <Table.Summary.Row className="shipping-create-orders__total"><Table.Summary.Cell index={0} colSpan={3}>Tổng cộng</Table.Summary.Cell><Table.Summary.Cell index={3} align="center">{totals.packages}</Table.Summary.Cell><Table.Summary.Cell index={4} align="right">{formatWeight(totals.weight)}</Table.Summary.Cell><Table.Summary.Cell index={5} align="right">{formatSettledVnd(totals.settledValue)}</Table.Summary.Cell><Table.Summary.Cell index={6} /></Table.Summary.Row>} />;

const Overview = ({ totals, remaining }: { totals: Totals; remaining?: number }) => <div className="shipping-create-overview">{[
  { label: "Số đơn hàng", value: totals.orders, icon: <FileTextOutlined />, tone: "blue" },
  { label: "Tổng số kiện", value: `${totals.packages} kiện`, icon: <AppstoreOutlined />, tone: "green" },
  { label: "Tổng khối lượng", value: formatWeight(totals.weight), icon: <ColumnHeightOutlined />, tone: "purple" },
  { label: "Còn phải thu", value: remaining == null ? "—" : formatSettledVnd(remaining), icon: <DollarCircleOutlined />, tone: "orange" },
].map((item) => <div className={`shipping-create-overview__item shipping-create-overview__item--${item.tone}`} key={item.label}><span>{item.icon}</span><div><small>{item.label}</small><strong>{item.value}</strong></div></div>)}</div>;

const ReadOnlyField = ({ label, value, subtext, loading }: { label: string; value?: string | null; subtext?: string | null; loading?: boolean }) => <div className="shipping-readonly-field"><small>{label}</small><strong>{loading ? "Đang xác định..." : value || "—"}</strong>{subtext && <span>{subtext}</span>}</div>;

const GhnPreviewDetails = ({ preview, onServiceChange }: { preview: ShippingTaskGhnPreview; onServiceChange: (serviceId: number) => void }) => (
  <div className="dispatch-wizard__metrics">
    <ReadOnlyField label="Đơn vị vận chuyển" value={preview.carrier_name} />
    {preview.services.length > 1 ? <div className="shipping-readonly-field">
      <small>Dịch vụ GHN</small>
      <Select aria-label="Dịch vụ GHN" value={preview.service_id} options={preview.services.map((service) => ({ value: service.service_id, label: service.service_name }))} onChange={onServiceChange} />
    </div> : <ReadOnlyField label="Dịch vụ GHN" value={preview.service_name} subtext={`Service ID: ${preview.service_id}`} />}
    <ReadOnlyField label="Số kiện" value={`${preview.package_count} kiện`} />
    <ReadOnlyField label="Khối lượng thực tế" value={formatWeight(preview.total_weight)} />
    <ReadOnlyField label="Kích thước tính cước" value={`${preview.length} × ${preview.width} × ${preview.height} cm`} />
    <ReadOnlyField label="Thời gian giao dự kiến" value={formatGhnDate(preview.estimated_delivery_at)} />
  </div>
);

const FeeComparison = ({ preview }: { preview: ShippingTaskGhnPreview }) => <>
  <div className="shipping-ghn-fee-grid">
    <ReadOnlyField label="Cước nội địa trên phiếu" value={formatSettledVnd(preview.collected_fee)} />
    <ReadOnlyField label="Cước GHN hiện tại" value={formatSettledVnd(preview.current_fee)} />
    <ReadOnlyField label="Chênh lệch" value={formatSignedVnd(preview.fee_difference)} />
    <ReadOnlyField label="Thu hộ COD" value={formatSettledVnd(preview.cod_amount)} subtext={preview.cod_amount ? "Theo số tiền duyệt trên phiếu" : undefined} />
    <ReadOnlyField label="Bên thanh toán cước hãng" value="Cửa hàng GHN" />
  </div>
  <Alert className="shipping-ghn-fee-status" type={preview.fee_status === "increased" ? "warning" : preview.fee_status === "decreased" ? "info" : "success"} showIcon message={preview.fee_status === "matched" ? "Cước vận chuyển khớp" : preview.fee_status === "increased" ? `Cước GHN tăng ${formatSignedVnd(preview.fee_difference)}` : `Cước GHN giảm ${formatSignedVnd(preview.fee_difference)}`} description="Cước hãng được theo dõi riêng với số tiền trên phiếu và COD đã duyệt." />
</>;

const GhnExportSummary = ({ totals, preview }: { totals: Totals; preview?: ShippingTaskGhnPreview | null }) => <div className="shipping-create-financial">
  <div><span>Số đơn hàng</span><strong>{totals.orders}</strong></div>
  <div><span>Tổng kiện</span><strong>{preview?.package_count ?? totals.packages}</strong></div>
  <div><span>Tổng khối lượng</span><strong>{formatWeight(preview?.total_weight ?? totals.weight)}</strong></div>
  <div><span>Giá trị đã tất toán</span><strong>{formatSettledVnd(preview?.settled_value ?? totals.settledValue)}</strong></div>
  {preview && <>
    <div><span>Cước GHN đã thu</span><strong>{formatSettledVnd(preview.collected_fee)}</strong></div>
    <div><span>Cước GHN hiện tại</span><strong>{formatSettledVnd(preview.current_fee)}</strong></div>
    <div><span>Chênh lệch</span><strong>{formatSignedVnd(preview.fee_difference)}</strong></div>
    <div><span>Trạng thái GHN</span><strong>{`Đã kiểm tra / ${ghnModeLabel(preview.mode)}`}</strong></div>
  </>}
</div>;
const paymentLabels: Record<string, string> = {
  prepaid_complete: "Thanh toán đã hoàn tất",
  cod_pending: "COD chờ duyệt",
  cod_approved: "COD đã duyệt · Chờ thu tiền",
  postpaid_approved: "Trả sau đã duyệt",
  invalid: "Cần kiểm tra dữ liệu thanh toán",
};

function PaymentContext({ context, loading, error, compact }: { context: ShippingTaskContext | null; loading: boolean; error: string | null; compact?: boolean }) {
  if (loading) return <Skeleton active paragraph={{ rows: 2 }} aria-label="Đang tải dữ liệu thanh toán" />;
  if (error) return <Alert type="error" showIcon message="Không tải được thông tin thanh toán" description={error} />;
  if (!context?.payments.length) return <Alert type="warning" showIcon message="Chưa xác minh được phiếu thanh toán" />;
  return <>{context.payments.map((payment) => <div className="shipping-create-financial" key={payment.voucher_code}>
    <div><span>Phiếu thanh toán</span><strong>{payment.voucher_code}</strong></div>
    <div><span>Trạng thái thanh toán</span><strong>{paymentLabels[payment.status] ?? "Chưa xác minh"}</strong></div>
    <div><span>Phương thức thu</span><strong>{payment.method === "cod" ? "COD khi giao tận nơi" : payment.method === "prepaid" ? "Thanh toán trước" : payment.method === "postpaid" ? "Trả sau" : "Chưa xác minh"}</strong></div>
    <div><span>Còn phải thu</span><strong>{formatSettledVnd(payment.remaining_vnd)}</strong></div>
    {!compact && <div><span>Đã thanh toán</span><strong>{formatSettledVnd(payment.paid_vnd)}</strong></div>}
    <div><span>COD đã duyệt</span><strong>{payment.approved_cod_vnd == null ? "Chưa xác nhận" : formatSettledVnd(payment.approved_cod_vnd)}</strong></div>
    {!compact && payment.held_cod_vnd != null && <div><span>Hạn mức COD đang giữ</span><strong>{formatSettledVnd(payment.held_cod_vnd)}</strong></div>}
    {!compact && <div><span>Cước nội địa trên phiếu</span><strong>{formatSettledVnd(payment.domestic_fee_vnd)}</strong></div>}
    {payment.reason && <Alert type="warning" showIcon message={payment.reason} />}
  </div>)}</>;
}
