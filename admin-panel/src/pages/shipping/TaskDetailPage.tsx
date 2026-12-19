import { formatCalendarDate, formatVietnamDateTime } from "../../../../config/vietnam-time.mjs";
import { PickupTaskDetail } from "./PickupTaskDetail";
import { ghnModeLabel, ghnStatusLabel } from "../../shared/ghn";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import dayjs from "dayjs";
import { useGetIdentity } from "@refinedev/core";
import {
  AppstoreOutlined, ArrowLeftOutlined, CalendarOutlined, CarOutlined, CheckCircleOutlined,
  ColumnHeightOutlined, CopyOutlined, DollarCircleOutlined, EnvironmentOutlined,
  FileTextOutlined, HistoryOutlined, MoreOutlined, PrinterOutlined, RocketOutlined,
  SwapOutlined, UnorderedListOutlined, UserOutlined, WalletOutlined,
} from "@ant-design/icons";
import {
  Alert, Breadcrumb, Button, Card, Checkbox, Collapse, Descriptions, Dropdown, Empty, Input, Modal, Select, Skeleton, Space, Table, Tag, Timeline,
  Tooltip, Typography, message,
} from "antd";
import type { MenuProps, TableColumnsType } from "antd";
import { Link, useLocation, useNavigate, useParams } from "react-router";
import { fetchExportSlip, fetchShippingTask, shippingErrorMessage, updateShippingTaskPackages, updateShippingTaskStatus } from "./api";
import { downloadExportSlip } from "./exportSlipDocument";
import { formatWeight, taskStatusLabels } from "./helpers";
import { GhnStagingPanel } from "./GhnStagingPanel";
import { GhnTaskLabelPanel, type GhnDetailMetrics } from "./GhnTaskLabelPanel";
import { DetailMetric } from "../../components/admin-detail/DetailMetric";
import type { ExportSlip, ShippingPackage, ShippingTask } from "./types";
import type { User } from "../../shared/types";
import { hasPermission } from "../../shared/auth/permissions";
import "./shipping.css";

type TaskOrder = ShippingTask["orders"][number];
type TaskOrderRow = TaskOrder & { trackingNumbers: string[]; customerPhone?: string | null };

const serviceLabels: Record<string, string> = { standard: "Tiêu chuẩn", express: "Nhanh", same_day: "Hỏa tốc" };
const deliveryLabels: Record<string, string> = { door_delivery: "Giao tận nơi", warehouse_pickup: "Nhận tại kho", transshipment: "Trung chuyển" };
const detailStatusLabels: Record<string, string> = { ...taskStatusLabels, created: "Chờ xử lý", in_transit: "Đang giao hàng" };
const transitionLabels: Record<string, string> = { preparing: "Bắt đầu chuẩn bị", in_transit: "Xác nhận bàn giao", start_delivery: "Bắt đầu giao hàng", completed: "Xác nhận giao hoàn thành" };
const packageActions = { failure: "Báo giao thất bại", retry: "Giao lại", delivered: "Xác nhận đã giao", receive_return: "Xác nhận hoàn kho" };
type PackageAction = keyof typeof packageActions;
const cancellationReasons: Record<string, string> = {
  created_by_mistake: "Tạo nhầm nhiệm vụ",
  incorrect_delivery_details: "Sai thông tin giao hàng",
  change_delivery_method: "Khách yêu cầu đổi phương thức giao",
  change_carrier: "Thay đổi đơn vị vận chuyển",
  postpone_delivery: "Khách yêu cầu hoãn giao hàng",
  other: "Lý do khác",
};
const formatDetailVnd = (value?: number | null) => value == null ? "—" : `${new Intl.NumberFormat("vi-VN", { maximumFractionDigits: 0 }).format(value)} đ`;
const TaskDetailStatusTag = ({ status }: { status: string }) => <Tag bordered={false} className={`shipping-status-pill shipping-status-pill--${status}`}>{detailStatusLabels[status] || status}</Tag>;

const DetailLine = ({ icon, label, children }: { icon: React.ReactNode; label: string; children: React.ReactNode }) => <div className="shipping-task-detail-line">
  <span className="shipping-task-detail-line__icon">{icon}</span><span>{label}</span><strong>{children}</strong>
</div>;

export const ShippingTaskDetailPage = () => {
  const { id = "" } = useParams();
  const navigate = useNavigate();
  const location = useLocation();
  const { data: identity } = useGetIdentity<User>();
  const [task, setTask] = useState<ShippingTask>();
  const [slip, setSlip] = useState<ExportSlip | null>(null);
  const [loading, setLoading] = useState(true);
  const [updating, setUpdating] = useState(false);
  const [packageChange, setPackageChange] = useState<{ action: PackageAction; row: ShippingPackage }>();
  const [evidence, setEvidence] = useState("");
  const [inspected, setInspected] = useState(false);
  const [cancelReview, setCancelReview] = useState(false);
  const [cancelReason, setCancelReason] = useState<string>();
  const [cancelNote, setCancelNote] = useState("");
  const [warehouseConfirmed, setWarehouseConfirmed] = useState(false);
  const [cancelError, setCancelError] = useState("");
  const statusLock = useRef(false);
  const [ghnMetrics, setGhnMetrics] = useState<{ taskId: string; label: GhnDetailMetrics }>();

  const permissions = identity?.role?.permissions ?? [];
  const canUpdate = hasPermission(identity, "shipping_tasks.update") || permissions.some((item) => ["exports.update", "export.update"].includes(item));
  const canComplete = permissions.some((item) => ["exports.update", "export.update"].includes(item))
    || hasPermission(identity, "shipping_tasks.complete");
  const canCancel = canUpdate || permissions.some((item) => ["exports.cancel", "export.cancel"].includes(item));
  const updateGhnMetrics = useCallback((label: GhnDetailMetrics) => setGhnMetrics({ taskId: id, label }), [id]);

  const load = useCallback(async (showLoading = true) => {
    if (!id) return;
    if (showLoading) setLoading(true);
    try {
      const taskResult = await fetchShippingTask(id);
      setTask(taskResult);
      setSlip(taskResult.export_slip_id ? await fetchExportSlip(taskResult.export_slip_id) : null);
    } catch (error) { message.error(shippingErrorMessage(error)); }
    finally { if (showLoading) setLoading(false); }
  }, [id]);

  useEffect(() => { void load(); }, [load]);

  const orderRows = useMemo<TaskOrderRow[]>(() => (task?.orders || []).map((order) => {
    const packages = (slip?.packages || []).filter((item) => String(item.order_id) === String(order.id) || (!!item.order_code && item.order_code === order.order_code));
    return {
      ...order,
      trackingNumbers: Array.from(new Set(packages.map((item) => item.tracking_number).filter((value): value is string => !!value))),
      customerPhone: packages.find((item) => item.customer_phone)?.customer_phone,
    };
  }), [slip, task]);

  const history = useMemo(() => [...(slip?.history || [])].sort((a, b) => dayjs(a.created_at).valueOf() - dayjs(b.created_at).valueOf()), [slip]);
  const lastUpdated = history.at(-1)?.created_at || task?.created_at;
  const label = ghnMetrics?.taskId === task?.id ? ghnMetrics?.label : undefined;
  const ghnCode = label?.order_code ?? task?.shipment?.tracking_number ?? task?.shipment?.carrier_order_id;
  const carrierManaged = Boolean(ghnCode || task?.cod_amount);
  const pickup = task?.delivery_method === "warehouse_pickup";
  const phase = task?.dispatch_phase || task?.status;
  const nextStatus = !task || (pickup && task.carrier_code === "pickup") ? null
    : task.status === "created" && pickup ? "preparing"
    : ["created", "preparing"].includes(task.status) && !task.cod_amount ? "in_transit"
    : task.status === "in_transit" && !carrierManaged ? phase === "handed_over" ? "start_delivery" : "completed"
    : null;
  const canAdvance = nextStatus && (nextStatus === "completed" ? canComplete : canUpdate)
    && !(nextStatus === "completed" && slip?.packages?.some((row) => row.dispatch_status === "delivery_failed"));
  const legacyCancellation = task?.status === "cancelled" && slip?.packages?.some((row) => row.dispatch_status === "export_cancelled");
  const canCancelCurrent = !!task && (["created", "preparing", "ready_for_pickup"].includes(task.status) || legacyCancellation) && canCancel;

  const confirmCancel = useCallback(() => {
    setCancelReason(undefined);
    setCancelNote("");
    setWarehouseConfirmed(false);
    setCancelError("");
    setCancelReview(true);
  }, []);

  useEffect(() => {
    if (location.state?.openCancellation && canCancelCurrent) {
      confirmCancel();
      navigate(location.pathname, { replace: true, state: null });
    }
  }, [canCancelCurrent, confirmCancel, location.pathname, location.state, navigate]);

  const canSubmitCancellation = !!cancelReason && warehouseConfirmed && (cancelReason !== "other" || !!cancelNote.trim());
  const changeStatus = async (status: string, acknowledgedHandover = false) => {
    if (!task || updating || statusLock.current || (status === "cancelled" && (!canSubmitCancellation || !cancelReason))) return;
    statusLock.current = true;
    setUpdating(true);
    setCancelError("");
    try {
      const updatedTask = await updateShippingTaskStatus(task.id, status, status === "cancelled" && cancelReason
        ? { reason: cancelReason, note: cancelNote.trim() || undefined, warehouseConfirmed }
        : acknowledgedHandover ? { warehouseConfirmed: true } : undefined);
      setCancelReview(false);
      if (status === "cancelled") {
        setTask(current => current ? { ...current, ...updatedTask } : updatedTask);
        const ready = updatedTask.dispatch_outcome?.filter(item => item.status === "ready").length ?? 0;
        const blocked = updatedTask.dispatch_outcome?.filter(item => item.status === "blocked" || item.status === "held").length ?? 0;
        message.success(`Đã hủy nhiệm vụ. ${ready} kiện sẵn sàng xuất${blocked ? `, ${blocked} kiện cần xử lý` : ""}.`);
        window.dispatchEvent(new Event("shipping-queue-changed"));
      } else {
        message.success(acknowledgedHandover ? "Đã ghi nhận bàn giao cho đơn vị vận chuyển." : "Đã cập nhật nhiệm vụ.");
      }
      await load(false);
      return true;
    }
    catch (error) {
      if (status === "cancelled") {
        setCancelError(`Chưa xác nhận được kết quả hủy. ${shippingErrorMessage(error)}`);
        await load(false);
      }
      else {
        message.error(shippingErrorMessage(error));
        if (status === "ready_for_pickup") await load(false);
      }
    }
    finally { statusLock.current = false; setUpdating(false); }
  };

  const advance = () => {
    if (!nextStatus) return;
    if (nextStatus === "in_transit" && !pickup) {
      Modal.confirm({ title: "Xác nhận bàn giao", content: "Xác nhận các kiện đã được bàn giao thực tế cho đơn vị vận chuyển.",
        okText: "Xác nhận bàn giao", cancelText: "Đóng", onOk: () => changeStatus(nextStatus, true) });
    } else {
      void changeStatus(nextStatus);
    }
  };

  const savePackage = async () => {
    if (!task || !packageChange || updating) return;
    setUpdating(true);
    try {
      await updateShippingTaskPackages(task.id, packageChange.action, [packageChange.row.id], evidence.trim(), inspected);
      setPackageChange(undefined);
      message.success("Đã cập nhật kiện hàng.");
      await load();
    } catch (error) { message.error(shippingErrorMessage(error)); }
    finally { setUpdating(false); }
  };

  const copyCode = async (value: string) => {
    try { await navigator.clipboard.writeText(value); message.success("Đã sao chép mã"); }
    catch { message.warning("Không thể sao chép mã tự động"); }
  };

  const statusMenuItems: MenuProps["items"] = [];
  if (nextStatus && canAdvance) statusMenuItems.push({ key: nextStatus, label: transitionLabels[nextStatus], onClick: advance });
  if (canCancelCurrent) statusMenuItems.push({ key: "cancel", danger: true, label: legacyCancellation ? "Đối chiếu kiện còn giữ" : "Hủy nhiệm vụ", onClick: confirmCancel });

  const actionItems: MenuProps["items"] = [];
  if (task?.export_slip_id) {
    actionItems.push(
      { key: "slip", label: "Xem phiếu xuất", onClick: () => navigate(`/shipping/slips/${task.export_slip_id}`) },
      { key: "print-slip", label: "In phiếu xuất", onClick: () => navigate(`/shipping/slips/${task.export_slip_id}?print=1`) },
    );
    if (slip) actionItems.push({ key: "download", label: "Tải phiếu xuất", onClick: () => downloadExportSlip(slip) });
  }
  actionItems.push({ key: "print-orders", label: "In danh sách đơn", onClick: () => window.print() });
  if (statusMenuItems.length) actionItems.push({ type: "divider" }, ...statusMenuItems);

  const columns: TableColumnsType<TaskOrderRow> = [
    { title: "STT", width: 40, align: "center", render: (_, __, index) => index + 1 },
    { title: "Mã vận đơn", dataIndex: "trackingNumbers", width: 101, render: (values: string[]) => values.length ? <div className="shipping-tracking-list">{values.map((value) => <Typography.Text key={value} copyable={{ tooltips: ["Sao chép mã vận đơn", "Đã sao chép"] }}>{value}</Typography.Text>)}</div> : "—" },
    { title: "Mã đơn hàng", dataIndex: "order_code", width: 144, render: (value, row) => <Link className="shipping-table__order-link" to={`/orders/show/${row.id}`}>{value || "—"}</Link> },
    { title: "Khách hàng", width: 122, render: (_, row) => <div><strong>{row.customer_name || "—"}</strong>{row.customerPhone && <small className="shipping-table__subtext">{row.customerPhone}</small>}</div> },
    { title: "Số kiện", dataIndex: "package_count", align: "center", width: 53 },
    { title: "Khối lượng", dataIndex: "total_weight", align: "right", width: 75, render: (value) => formatWeight(value) },
    { title: "Giá trị trên phiếu", dataIndex: "settled_total", align: "right", width: 112, render: (value) => formatDetailVnd(value) },
  ];

  if (loading) return <div className="shipping-page"><Skeleton active paragraph={{ rows: 14 }} /></div>;
  if (!task) return <div className="shipping-page"><Card className="shipping-panel"><Empty description="Không tìm thấy nhiệm vụ xuất hàng"><Button onClick={() => navigate("/shipping/tasks")}>Quay lại danh sách</Button></Empty></Card></div>;

  const financials = slip?.financials ?? task.financials;
  const ghnStatus = label?.carrier_status ?? task.shipment?.status;
  const scheduledDate = task.scheduled_delivery_date ? formatCalendarDate(task.scheduled_delivery_date) : "—";
  const codAmount = financials?.cod_amount ?? task.cod_amount;
  const settledTotal = financials?.settled_total;
  const paymentPaid = financials?.status === "paid" && financials.remaining_amount <= 0;
  const codOutstanding = (codAmount ?? 0) > 0 && (financials?.remaining_amount ?? 0) > 0;
  const paymentTitle = paymentPaid ? "Đã thanh toán" : codOutstanding ? "COD chưa tất toán" : financials ? "Thanh toán chưa hoàn tất" : "Chưa có thông tin thanh toán";

  const progressSteps = [
    { status: pickup ? "created" : "awaiting_handover", label: pickup ? "Chờ xử lý" : "Chờ bàn giao", time: task.created_at },
    { status: pickup ? "preparing" : "handed_over", label: pickup ? "Đang chuẩn bị" : "Đã bàn giao",
      time: pickup ? undefined : history.find((item) => item.to_status === "in_transit")?.created_at },
    { status: "in_transit", label: "Đang giao hàng", time: undefined as string | null | undefined },
    { status: "completed", label: "Hoàn thành", time: undefined as string | null | undefined },
    { status: "cancelled", label: "Đã hủy", time: undefined as string | null | undefined },
  ].map((step) => ({ ...step, time: step.time || history.find((item) => item.to_status === step.status)?.created_at }));
  const currentIndex = progressSteps.findIndex(step => step.status === phase);

  const historyText = (action: string, toStatus?: string | null) => {
    if (action === "create_shipping_task") return { title: "Tạo nhiệm vụ xuất hàng", description: "Nhiệm vụ xuất hàng đã được tạo" };
    const packageAction = action.replace("shipping_packages_", "") as PackageAction;
    if (packageActions[packageAction]) return { title: packageActions[packageAction], description: "Đã cập nhật kiện hàng" };
    const status = toStatus || "created";
    return { title: status === "completed" ? "Hoàn thành nhiệm vụ" : status === "cancelled" ? "Hủy nhiệm vụ" : `Chuyển sang ${detailStatusLabels[status] || status}`, description: "Trạng thái nhiệm vụ đã được cập nhật" };
  };

  const isPickup = pickup && task.carrier_code === "pickup";
  const cancelDialog = (
    <Modal open={cancelReview} title="Hủy nhiệm vụ xuất hàng" width={550}
      okText="Hủy nhiệm vụ" cancelText="Đóng" closable={!updating} keyboard={!updating}
      confirmLoading={updating} okButtonProps={{ disabled: updating || !canSubmitCancellation }}
      cancelButtonProps={{ disabled: updating }}
      onCancel={() => { if (!updating) setCancelReview(false); }} onOk={() => changeStatus("cancelled")}>
      <Space orientation="vertical" size="middle" style={{ width: "100%" }}>
        <Descriptions size="small" bordered column={2} items={[
          { key: "task", label: "Mã nhiệm vụ", children: task.task_code },
          { key: "packages", label: "Kiện dự kiến giải phóng", children: slip?.packages
            ? slip.packages.filter((row) => ["export_task_created", "export_preparing", "export_cancelled"].includes(row.dispatch_status || "")).length
            : "Đang tải" },
          ...(isPickup ? [] : [{ key: "ghn", label: "Mã vận đơn GHN", children: ghnCode || "Chưa có mã" },
          { key: "status", label: "Trạng thái vận đơn", children: ghnCode
            ? <Tag color="blue">{ghnStatusLabel(ghnStatus) || "Chưa xác minh"}</Tag> : "Chưa cấp vận đơn" }]),
        ]} />
        <div><Typography.Text strong>Lý do hủy <Typography.Text type="danger">*</Typography.Text></Typography.Text>
          <Select aria-label="Lý do hủy" value={cancelReason} onChange={setCancelReason} disabled={updating}
            placeholder="Chọn lý do hủy" style={{ width: "100%", marginTop: 4 }}
            options={Object.entries(cancellationReasons).filter(([key]) => !isPickup || key !== "change_carrier").map(([value, label]) => ({ value, label }))} />
        </div>
        <div><Typography.Text strong>Ghi chú {cancelReason === "other" && <Typography.Text type="danger">*</Typography.Text>}</Typography.Text>
          <Input.TextArea aria-label="Ghi chú" value={cancelNote} maxLength={500} rows={2} disabled={updating}
            placeholder={cancelReason === "other" ? "Nhập lý do cụ thể" : "Ghi chú thêm (không bắt buộc)"}
            onChange={(event) => setCancelNote(event.target.value)} style={{ marginTop: 4 }} />
        </div>
        <Checkbox checked={warehouseConfirmed} disabled={updating} onChange={(event) => setWarehouseConfirmed(event.target.checked)}>
          Tôi xác nhận các kiện vẫn còn tại kho và chưa bàn giao.
        </Checkbox>
        <Alert showIcon type="info" title={isPickup ? "Kiện sẽ được giải phóng để kiểm tra lại điều kiện xuất." : legacyCancellation
          ? "Hệ thống sẽ xác minh GHN đã hủy trước khi đưa kiện đủ điều kiện về chờ xuất."
          : "Nếu có vận đơn GHN, hệ thống sẽ hủy và xác minh kết quả trước khi đưa kiện đủ điều kiện về chờ xuất."} />
        {cancelError && <Alert showIcon type="error" title={cancelError} />}
      </Space>
    </Modal>
  );
  if (isPickup) return <PickupTaskDetail onSync={setTask} key={task.id} task={task} slip={slip?.id === task.export_slip_id ? slip : null} updating={updating}
    menu={actionItems} canUpdate={canUpdate} onReady={() => changeStatus("ready_for_pickup")}
    cancelDialog={cancelDialog}/>;

  return <div className="shipping-page shipping-task-detail admin-detail">
    <Breadcrumb className="shipping-detail-breadcrumb" items={[{ title: <Link to="/shipping/queue">Xuất hàng</Link> }, { title: <Link to="/shipping/tasks">Nhiệm vụ xuất hàng</Link> }, { title: "Chi tiết nhiệm vụ" }]} />
    <div className="shipping-page__header shipping-print-hidden">
      <div className="shipping-task-detail__heading"><div className="shipping-detail-title"><Typography.Title level={2} className="shipping-page__title">Chi tiết nhiệm vụ xuất hàng</Typography.Title><TaskDetailStatusTag status={phase || task.status} /></div><span className="shipping-page__subtitle"><HistoryOutlined /> Cập nhật lần cuối: {formatVietnamDateTime(lastUpdated)}</span></div>
      <Space wrap>
        <Tooltip title={task.export_slip_id ? "In phiếu xuất hàng" : "Nhiệm vụ chưa có phiếu xuất"}><Button icon={<PrinterOutlined />} disabled={!task.export_slip_id} onClick={() => task.export_slip_id && navigate(`/shipping/slips/${task.export_slip_id}?print=1`)}>In phiếu xuất</Button></Tooltip>
        <Button icon={<UnorderedListOutlined />} onClick={() => window.print()}>In danh sách</Button>
        <Dropdown menu={{ items: actionItems }} trigger={["click"]}><Button icon={<MoreOutlined />}>Thao tác</Button></Dropdown>
      </Space>
    </div>

    <div className="detail-metrics detail-metrics--six">
      <DetailMetric icon={<CarOutlined />} label="Mã vận đơn GHN" value={ghnCode ? <Typography.Text copyable>{ghnCode}</Typography.Text> : "Chưa có mã"} />
      <DetailMetric icon={<RocketOutlined />} label="Trạng thái GHN" value={ghnStatus ? <Tag color="processing">{ghnStatusLabel(ghnStatus)}</Tag> : "—"} />
      <DetailMetric icon={<AppstoreOutlined />} label="Tổng kiện" value={task.total_packages} />
      <DetailMetric icon={<ColumnHeightOutlined />} label="Tổng khối lượng" value={formatWeight(task.total_weight)} tone="purple" />
      <DetailMetric icon={<WalletOutlined />} label="COD đã duyệt" value={formatDetailVnd(codAmount)} tone="orange" />
      <DetailMetric icon={<CalendarOutlined />} label="Dự kiến giao" value={scheduledDate} />
    </div>

    {pickup && task.status === "preparing" && <Alert type="info" showIcon title="Nhận tại kho · Đang chuẩn bị. Chưa bàn giao cho khách." />}
    {!!task.cod_amount && <GhnStagingPanel key={task.id} taskId={task.id} onMetrics={updateGhnMetrics}
      canUpdate={canUpdate || hasPermission(identity, "shipping_tasks.update")}
      canSimulate={hasPermission(identity, "ghn_staging.simulate")}
      canReceiveReturn={hasPermission(identity, "payment_collection.receive_return")}
      onDispatchChanged={() => void load(false)} />}
    {!task.cod_amount && task.carrier_code === "ghn" && <GhnTaskLabelPanel key={task.id} taskId={task.id} onMetrics={updateGhnMetrics} onSynced={() => void load(false)}
      canSend={(canUpdate || hasPermission(identity, "shipping_tasks.update")) && hasPermission(identity, "ghn_staging.simulate")} />}

    {task.status === "cancelled" && !!task.dispatch_outcome?.length && <Card title="Tình trạng kiện sau khi hủy" className="shipping-panel">
      <Space orientation="vertical" style={{ width: "100%" }}>
        {task.dispatch_outcome.map((item) => <Alert key={item.id} showIcon
          type={item.status === "ready" ? "success" : item.status === "reassigned" ? "info" : "warning"}
          title={item.tracking_number || `Kiện #${item.id}`}
          description={<>{item.reason} {item.tracking_number && ["ready", "blocked"].includes(item.status) &&
            <Link to={`/shipping/queue?search=${encodeURIComponent(item.tracking_number)}`}>
              Xem danh sách chờ xuất
            </Link>}</>} />)}
      </Space>
    </Card>}
    {!!slip?.packages?.length && <Card title="Kết quả giao từng kiện" className="shipping-panel">
      <Table<ShippingPackage> size="small" rowKey="id" pagination={false} dataSource={slip.packages} columns={[
        { title: "Kiện hàng", render: (_, row) => row.tracking_number || `#${row.id}` },
        { title: "Đơn hàng", dataIndex: "order_code" },
        { title: "Trạng thái", render: (_, row) => <TaskDetailStatusTag status={row.dispatch_status || task.status} /> },
        { title: "Thao tác", render: (_, row) => {
          const actions: PackageAction[] = [];
          if (!task.cod_amount && task.delivery_method !== "warehouse_pickup" && ["in_transit", "delivery_failed", "returned"].includes(task.status)) {
            if (!carrierManaged && row.dispatch_status === "in_delivery" && hasPermission(identity, "payment_collection.report_delivery")) actions.push("failure");
            if (!carrierManaged && row.dispatch_status === "in_delivery" && canComplete) actions.push("delivered");
            if (!carrierManaged && row.dispatch_status === "delivery_failed" && canUpdate) actions.push("retry");
            if (["delivery_failed", "returned"].includes(row.dispatch_status || "") && hasPermission(identity, "payment_collection.receive_return")) actions.push("receive_return");
          }
          return actions.length ? <Dropdown trigger={["click"]} menu={{ items: actions.map((action) => ({
            key: action, label: packageActions[action], onClick: () => {
              setEvidence(""); setInspected(false); setPackageChange({ action, row });
            },
          })) }}><Button size="small">Thao tác</Button></Dropdown> : "—";
        } },
      ]} />
    </Card>}
    {cancelDialog}
    <Modal open={!!packageChange} title={packageChange && packageActions[packageChange.action]} okText="Xác nhận" cancelText="Đóng"
      onCancel={() => setPackageChange(undefined)} onOk={savePackage} confirmLoading={updating}
      okButtonProps={{ disabled: packageChange?.action === "receive_return" ? !inspected || !evidence.trim()
        : packageChange?.action === "failure" && !evidence.trim() }}>
      {packageChange && <Space direction="vertical" style={{ width: "100%" }}>
        <Typography.Text>{packageChange.row.tracking_number || `Kiện #${packageChange.row.id}`}</Typography.Text>
        {packageChange.action === "receive_return" && <Checkbox checked={inspected} onChange={(event) => setInspected(event.target.checked)}>
          Tôi đã nhận lại kiện tại kho và kiểm tra đạt.
        </Checkbox>}
        {["failure", "receive_return"].includes(packageChange.action) && <Input.TextArea value={evidence} maxLength={500}
          aria-label="Lý do hoặc bằng chứng" placeholder="Nhập lý do hoặc mã bằng chứng" onChange={(event) => setEvidence(event.target.value)} />}
      </Space>}
    </Modal>

    <div className="shipping-task-detail-main-grid">
      <Card title={<><FileTextOutlined />Danh sách đơn hàng ({task.order_count})</>} className="shipping-panel shipping-task-orders-card">
        <Table<TaskOrderRow> size="small" rowKey="id" columns={columns} dataSource={orderRows} pagination={false} scroll={{ x: 650 }} locale={{ emptyText: "Nhiệm vụ chưa có đơn hàng." }} summary={() => <Table.Summary.Row className="shipping-detail-table__summary"><Table.Summary.Cell index={0} colSpan={4}>Tổng cộng</Table.Summary.Cell><Table.Summary.Cell index={4} align="center">{task.total_packages}</Table.Summary.Cell><Table.Summary.Cell index={5} align="right">{formatWeight(task.total_weight)}</Table.Summary.Cell><Table.Summary.Cell index={6} align="right">{formatDetailVnd(settledTotal)}</Table.Summary.Cell></Table.Summary.Row>} />
      </Card>
      <Card title={<><ColumnHeightOutlined />Tổng quan</>} className="shipping-panel shipping-task-overview-card"><div className="shipping-task-overview-metrics">
        <DetailMetric icon={<FileTextOutlined />} label="Số đơn hàng" value={task.order_count} />
        <DetailMetric icon={<AppstoreOutlined />} label="Tổng kiện" value={task.total_packages} tone="green" />
        <DetailMetric icon={<ColumnHeightOutlined />} label="Tổng khối lượng" value={formatWeight(task.total_weight)} tone="purple" />
        <DetailMetric icon={<DollarCircleOutlined />} label="Tổng giá trị trên phiếu" value={formatDetailVnd(settledTotal)} tone="orange" />
      </div></Card>
    </div>

    <div className="shipping-task-detail-bottom-grid">
      {!pickup && <Card title={<><CarOutlined />Thông tin xuất hàng &amp; GHN</>} className="shipping-panel shipping-task-delivery-card">
        <div>
        <DetailLine icon={<UserOutlined />} label="Nhân viên phụ trách xuất hàng">{task.delivery_staff_name ? `${task.delivery_staff_name}${task.delivery_staff_phone ? ` - ${task.delivery_staff_phone}` : ""}` : "—"}</DetailLine>
        <DetailLine icon={<EnvironmentOutlined />} label="Kho xuất hàng">{task.warehouse_name || "—"}</DetailLine>
        <DetailLine icon={<CarOutlined />} label="Đơn vị vận chuyển">{task.carrier_code === "ghn" ? "Giao Hàng Nhanh (GHN)" : task.carrier_name || "—"}</DetailLine>
        <DetailLine icon={<RocketOutlined />} label="Dịch vụ GHN">{task.ghn?.service_name || (task.service_type ? serviceLabels[task.service_type] || task.service_type : "—")}</DetailLine>
        <DetailLine icon={<SwapOutlined />} label="Hình thức giao">{task.delivery_method ? deliveryLabels[task.delivery_method] || task.delivery_method : "—"}</DetailLine>
        <DetailLine icon={<CalendarOutlined />} label="Dự kiến giao">{scheduledDate}</DetailLine>
        </div>
        <div>
        <DetailLine icon={<DollarCircleOutlined />} label="Cước GHN trên phiếu">{formatDetailVnd(task.ghn?.collected_fee)}</DetailLine>
        <DetailLine icon={<DollarCircleOutlined />} label="Cước GHN lúc tạo mã">{formatDetailVnd(label?.create_fee_vnd)}</DetailLine>
        <DetailLine icon={<SwapOutlined />} label="Chênh lệch">{formatDetailVnd(task.ghn?.fee_difference)}</DetailLine>
        <DetailLine icon={<WalletOutlined />} label="COD">{formatDetailVnd(codAmount)}</DetailLine>
        <DetailLine icon={<RocketOutlined />} label="Chế độ GHN">{label?.order_code ? <Tag color="processing">GHN thử nghiệm</Tag> : task.ghn?.mode ? <Tag color="processing">{"GHN · " + ghnModeLabel(task.ghn.mode)}</Tag> : "—"}</DetailLine>
        <DetailLine icon={<CarOutlined />} label="Vận đơn GHN">{ghnCode ? <Typography.Text copyable>{ghnCode}</Typography.Text> : "Chưa có mã"}</DetailLine>
        </div>
        {(task.transport_note || task.note) && <div className="shipping-task-detail-note">
          <DetailLine icon={<FileTextOutlined />} label="Ghi chú giao hàng">{task.transport_note || task.note}</DetailLine>
        </div>}
      </Card>}
      <Card title={<><WalletOutlined />Thông tin tài chính</>} className="shipping-panel shipping-task-payment-card">
        <FinancialLine label="Tiền hàng" value={formatDetailVnd(financials?.product_total)} />
        <FinancialLine label="Phí mua hộ" value={formatDetailVnd(financials?.purchase_fee_total)} />
        <FinancialLine label="Cước TQ → VN" value={formatDetailVnd(financials?.weight_shipping_total)} />
        <FinancialLine label="Cước nội địa trên phiếu" value={formatDetailVnd(financials?.domestic_shipping_total)} />
        <FinancialLine label="Phụ phí" value={formatDetailVnd(financials?.surcharge_total)} />
        <div className="shipping-task-payment-card__total"><span>Tổng giá trị trên phiếu</span><strong>{formatDetailVnd(settledTotal)}</strong></div>
        <FinancialLine label="Đã thanh toán trên phiếu" value={formatDetailVnd(slip?.financials?.paid_amount)} />
        <FinancialLine label="COD đã duyệt" value={formatDetailVnd(codAmount)} />
        <FinancialLine label="Còn phải trả" value={formatDetailVnd(financials?.remaining_amount)} />
        <Alert className="shipping-task-payment-card__alert" type={paymentPaid ? "success" : codOutstanding ? "warning" : "info"} showIcon title={paymentTitle} />
      </Card>
      <Card title={<><EnvironmentOutlined />Địa chỉ giao hàng</>} className="shipping-panel shipping-task-address-card">
        {!task.delivery_address && <Typography.Text type="secondary">Không có địa chỉ giao hàng đã lưu cho nhiệm vụ này.</Typography.Text>}
        {task.delivery_address && <>
        <DetailLine icon={<UserOutlined />} label="Người nhận">{task.delivery_address?.receiver_name || "—"}</DetailLine>
        <DetailLine icon={<UserOutlined />} label="Số điện thoại">{task.delivery_address?.receiver_phone || "—"}</DetailLine>
        <DetailLine icon={<EnvironmentOutlined />} label="Địa chỉ">{task.delivery_address?.full_address || [task.delivery_address?.address_line, task.delivery_address?.ward_name, task.delivery_address?.district_name, task.delivery_address?.province_name].filter(Boolean).join(", ") || "—"}</DetailLine>
        <DetailLine icon={<EnvironmentOutlined />} label="GHN District ID">{task.delivery_address?.district_code || "—"}</DetailLine>
        <DetailLine icon={<EnvironmentOutlined />} label="GHN Ward Code">{task.delivery_address?.ward_code || "—"}</DetailLine>
        </>}
      </Card>
      <Card title={<span><HistoryOutlined /> Lịch sử xử lý</span>} className="shipping-panel shipping-task-history-card">
        {history.length ? <Timeline items={history.map((item) => {
          const text = historyText(item.action, item.to_status);
          const affected = slip?.packages?.filter((row) => item.package_ids?.includes(row.id));
          return { color: item.to_status === "cancelled" ? "red" : "blue", children: <div className="shipping-history-item">
            <strong>{text.title}</strong><p>{formatVietnamDateTime(item.created_at)}</p>
            <span>{item.actor_name ? `Người thực hiện: ${item.actor_name}` : text.description}</span>
            {!!affected?.length && <p>{affected.map((row) => row.tracking_number || `#${row.id}`).join(", ")}</p>}
            {item.evidence && <p>{item.evidence}</p>}
            {item.reason && <p>{cancellationReasons[item.reason] || item.reason}</p>}
            {item.note && <p>{item.note}</p>}
          </div> };
        })} /> : <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có lịch sử xử lý" />}
      </Card>
    </div>

    <Collapse ghost size="small" items={[{ key: "progress", label: "Thông tin nhiệm vụ và tiến trình", children: <div className="shipping-task-detail-hero-grid">
      <Card className="shipping-panel shipping-task-identity">
        <div className="shipping-task-identity__group"><Meta label="Mã nhiệm vụ"><span className="shipping-task-identity__code">{task.task_code}</span><Button type="text" size="small" icon={<CopyOutlined />} aria-label="Sao chép mã nhiệm vụ" onClick={() => void copyCode(task.task_code)} /></Meta><Meta label="Mã phiếu xuất">{task.export_slip_id && task.export_code ? <><Link to={`/shipping/slips/${task.export_slip_id}`}>{task.export_code}</Link><Button type="text" size="small" icon={<CopyOutlined />} aria-label="Sao chép mã phiếu xuất" onClick={() => void copyCode(task.export_code!)} /></> : "—"}</Meta></div>
        <div className="shipping-task-identity__group"><Meta icon={<CalendarOutlined />} label="Ngày tạo">{formatVietnamDateTime(task.created_at)}</Meta><Meta icon={<UserOutlined />} label="Người tạo">{slip?.creator_name || "—"}</Meta></div>
        <div className="shipping-task-identity__group"><Meta icon={<EnvironmentOutlined />} label="Kho xuất hàng">{task.warehouse_name || "—"}</Meta><Meta icon={<EnvironmentOutlined />} label="Giao hàng từ">{task.warehouse_name || "—"}</Meta></div>
        <div className="shipping-task-identity__group"><Meta label="Trạng thái"><TaskDetailStatusTag status={phase || task.status} /></Meta><Meta icon={<CalendarOutlined />} label="Dự kiến giao ngày">{scheduledDate}</Meta></div>
      </Card>
      <Card title="Tiến trình xử lý" className="shipping-panel shipping-task-progress">
        <div className="shipping-task-progress__list">{progressSteps.map((step, index) => {
          const isCancelled = step.status === "cancelled";
          const active = phase === step.status;
          const complete = !isCancelled && (task.status === "cancelled" ? !!step.time : index < currentIndex);
          return <div className={`shipping-task-progress__step${active ? " is-active" : ""}${complete ? " is-complete" : ""}${isCancelled && active ? " is-cancelled" : ""}`} key={step.status}><span>{complete ? <CheckCircleOutlined /> : index + 1}</span><strong>{step.label}</strong><small>{formatVietnamDateTime(step.time)}</small></div>;
        })}</div>
      </Card>
    </div> }]} />

    <div className="shipping-task-detail-footer shipping-print-hidden">
      <Button icon={<ArrowLeftOutlined />} onClick={() => navigate("/shipping/tasks")}>Quay lại danh sách</Button>
      {canCancelCurrent && <Button danger disabled={updating} onClick={confirmCancel}>{legacyCancellation ? "Đối chiếu kiện còn giữ" : "Hủy nhiệm vụ"}</Button>}
      {nextStatus && canAdvance && <Button type="primary" loading={updating} onClick={advance}>{transitionLabels[nextStatus]}</Button>}
    </div>
  </div>;
};

const Meta = ({ icon, label, children }: { icon?: React.ReactNode; label: string; children: React.ReactNode }) => <div className="shipping-task-meta"><span>{icon}{label}</span><strong>{children}</strong></div>;
const FinancialLine = ({ label, value }: { label: string; value: string }) => <div className="shipping-task-payment-line"><span>{label}</span><strong>{value}</strong></div>;
