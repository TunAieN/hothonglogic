import {PickupRecord} from "./PickupDraft";
import { VerifyPass } from "./VerifyPass";
import { PickupCounter } from "./PickupCounter";
import { useState, type ReactNode } from "react";
import { Alert, Button, Dropdown, Modal, Tag, Tooltip, type MenuProps } from "antd";
import { ArrowLeftOutlined, CheckOutlined, CheckCircleOutlined, ClockCircleOutlined, CodeSandboxOutlined,
  EnvironmentOutlined, FileTextOutlined, MoreOutlined, PrinterOutlined, UserOutlined, HistoryOutlined,
  ShopOutlined, WalletOutlined, InboxOutlined } from "@ant-design/icons";
import { Link } from "react-router";
import dayjs from "dayjs";
import utc from "dayjs/plugin/utc";
import timezone from "dayjs/plugin/timezone";
import type { ShippingTask, ExportSlip } from "./types";
import { taskStatusLabels, formatWeight } from "./helpers";
import "./pickup-detail.css";

const money = (n?: number | null) => n == null ? "—" : n.toLocaleString("vi-VN") + " đ";
dayjs.extend(utc);
dayjs.extend(timezone);

const approvals: Record<string,string> = { approved:"Đã duyệt", expired:"Hết hiệu lực", revoked:"Đã thu hồi",
  rejected:"Từ chối", requested:"Chờ duyệt", invalid:"Không còn hợp lệ", cancelled:"Đã hủy", settled:"Đã tất toán" };

type Voucher = NonNullable<ShippingTask["pickup_detail"]>["vouchers"][number];
type Receipt = Voucher["receipts"][number];

// Lighthouse DateTime returns offset-free UTC. Preserve explicit offsets when present.
function vietnamTime(value?: string | null) {
  if (!value) return "—";
  const iso = value.trim().replace(" ", "T");
  const date = dayjs(/(Z|[+-]\d{2}:?\d{2})$/i.test(iso) ? iso : iso + "Z");
  return date.isValid() ? date.tz("Asia/Ho_Chi_Minh").format("HH:mm · DD/MM/YYYY") : "—";
}

function describeReceipt(tx: Receipt) {
  const sepay = /^(sepay|sepay_auto)$/i.test(tx.actor?.trim() || "");
  const wallet = ["wallet", "customer_balance"].includes(tx.method);
  const method = tx.method === "cash" ? "Tiền mặt" : wallet ? "Ví khách hàng"
    : tx.method === "bank_transfer" ? (sepay ? "Chuyển khoản VietQR" : "Chuyển khoản") : "Khác";
  const source = sepay ? "SePay" : wallet ? "Ví nội bộ" : tx.actor || "—";
  return { ...tx, method, source };
}

function PaymentInfo({ voucher: v, taskStatus }: { voucher: Voucher; taskStatus: string }) {
  const paid = v.status === "paid" && v.remaining === 0;
  const cancelled = v.status === "cancelled";
  const partial = v.paid > 0 || v.status === "partial_paid";
  const status = cancelled ? "Đã hủy" : paid ? "Đã thanh toán đủ" : partial ? "Đã thanh toán một phần" : "Chưa thanh toán";
  const receipts = v.receipts.map(describeReceipt);
  const distinct = (key: "method" | "source") => [...new Set(receipts.map(tx => tx[key]))].join(", ") || "—";
  const plan = v.approval === "none" ? "Thanh toán trước" : "Thanh toán tại kho";
  const planState = v.approval !== "none" && v.approval !== "approved" && v.approval !== "settled"
    ? approvals[v.approval] || "Cần kiểm tra" : null;
  const notice = v.bank_review ? "Giao dịch ngân hàng cần kiểm tra trước khi thu thêm."
    : taskStatus === "cancelled" ? "Nhiệm vụ đã hủy." : cancelled ? "Phiếu đã hủy. Kiểm tra lại phương án thanh toán."
    : taskStatus === "completed" ? "Đã bàn giao hàng cho khách."
    : !paid ? "Cần thu đủ tiền trước khi bàn giao hàng."
    : taskStatus === "ready_for_pickup" ? "Chờ khách đến nhận và xác nhận bàn giao." : "Kho đang chuẩn bị hàng.";

  return <section className="pd-payment">
    <h2><WalletOutlined/>Thông tin thanh toán
      <Tag color={paid ? "green" : cancelled ? "default" : "gold"}>{status}</Tag>
    </h2>
    <div className="pd-payment-columns">
      <dl>
        <dt>Mã phiếu</dt><dd><Link to={"/payment-vouchers/" + v.id}>{v.code}</Link></dd>
        <dt>Phương án ban đầu</dt><dd>{plan}{planState && <small> · {planState}</small>}</dd>
        <dt>Phương thức thực tế</dt><dd>{distinct("method")}</dd>
        <dt>Nguồn xác nhận</dt><dd>{distinct("source")}</dd>
      </dl>
      <dl className="pd-breakdown">
        <dt>Tổng nghĩa vụ</dt><dd>{money(v.subtotal)}</dd>
        <dt>Đã khấu trừ cọc</dt><dd>{money(v.deposit)}</dd>
        {!!v.credit && <><dt>Tiền dư áp dụng</dt><dd>{money(v.credit)}</dd></>}
        <dt>Đã thanh toán thêm</dt><dd>{money(v.paid)}</dd>
        <div className={paid ? "pd-settled" : v.remaining > 0 ? "pd-owing" : ""}>
          <dt>Còn phải thu</dt><dd>{money(v.remaining)}</dd>
        </div>
      </dl>
    </div>
    <h3>Lịch sử giao dịch</h3>
    {receipts.length ? <div className="pd-receipts">
      <table aria-label={"Giao dịch của " + v.code}>
        <thead><tr><th>Mã giao dịch</th><th>Thời gian</th><th>Phương thức</th>
          <th>Nguồn xác nhận</th><th>Số tiền</th><th>Trạng thái</th></tr></thead>
        <tbody>{receipts.map(tx => {
          const [clock, date] = vietnamTime(tx.at).split(" · ");
          return <tr key={tx.code}>
            <td><b>{tx.code}</b></td><td>{clock}<small>{date}</small></td>
            <td>{tx.method}</td><td>{tx.source}</td><td>{money(tx.amount)}</td>
            <td><span><CheckCircleOutlined/> Đã xác nhận</span></td>
          </tr>;
        })}</tbody>
      </table>
    </div> : <p className="pd-no-receipt">Chưa có giao dịch được xác nhận.</p>}
    <div className={"pd-notice " + (v.bank_review || !paid ? "pd-owing" : "")}><ClockCircleOutlined/>{notice}</div>
  </section>;
}


export function PickupTaskDetail({ task, slip, menu, updating, canUpdate, onReady, onSync, cancelDialog }: {
  task: ShippingTask; slip: ExportSlip | null; menu: MenuProps["items"]; updating: boolean; canUpdate:boolean;
  onSync: (task:ShippingTask) => void;
  onReady: () => Promise<boolean | undefined>; cancelDialog: ReactNode;
}) {
  const [review,setReview] = useState(false);
  const data = task.pickup_detail;
  const vouchers = data?.vouchers || [];
  const rows = slip?.packages || [];
  const customer = rows[0]?.customer_name || task.orders[0]?.customer_name;
  const phone = rows[0]?.customer_phone || slip?.customers?.[0]?.phone;
  const sum = (key:"subtotal"|"deposit"|"remaining") => vouchers.length ? vouchers.reduce((n,v)=>n+v[key],0) : null;
  const due = sum("remaining");
  const ready = task.status === "ready_for_pickup";
  const preparing = task.status === "preparing";
  const cancelled = task.status === "cancelled";
  const complete = task.status === "completed";
  const valid = !!vouchers.length && vouchers.every(v => v.status === "paid" && v.remaining === 0 || v.remaining > 0 && v.approval === "approved")
    && rows.length > 0 && rows.length === task.total_packages && rows.every(p => p.dispatch_status === "export_preparing");
  const step = complete ? 2 : ready ? 1 : 0;
  const log = slip?.history || [];
  const slipUrl = "/shipping/slips/" + task.export_slip_id;
  const delivered=log.find(l=>l.action==="pickup_handover_completed");
  const label = complete ? "Đã nhận hàng" : taskStatusLabels[task.status] || task.status;
  const packages = <table><thead><tr><th>Mã đơn hàng</th><th>Mã kiện</th><th>Khối lượng</th></tr></thead>
    <tbody>{rows.map(p=><tr key={p.id}><td>{p.order_id ? <Link to={"/orders/show/"+p.order_id}>{p.order_code}</Link> : p.order_code}</td>
      <td><strong>{p.tracking_number || "#" + p.id}</strong></td><td>{formatWeight(p.weight)}</td></tr>)}</tbody></table>;
  return <main className="pickup-detail">
    <header>
      <Link className="pd-back" to="/shipping/tasks"><ArrowLeftOutlined/> Nhiệm vụ xuất hàng</Link>
      <div className="pd-title"><h1>{task.task_code}</h1><Tag color={cancelled ? "red" : ready ? "blue" : complete ? "green" : "gold"}>{label}</Tag>
        <small>{delivered ? <>Bàn giao · {vietnamTime(delivered.created_at)} · {delivered.actor_name}</> : <>Cập nhật {vietnamTime(data?.updated_at)}</>}</small></div>
      <div className="pd-actions">
        {task.export_slip_id && <><Link to={slipUrl}><FileTextOutlined/> {task.export_code}</Link>
          <Tooltip title="In phiếu xuất"><Button href={slipUrl+"?print=1"} aria-label="In phiếu xuất" icon={<PrinterOutlined/>}/></Tooltip></>}
        {complete && data?.warehouse_id && delivered && <PickupRecord task={task.id} warehouse={data.warehouse_id}/>}
        {ready && canUpdate && data?.warehouse_id && !due && vouchers.length > 0 && vouchers.every(v=>v.status==="paid" && !v.bank_review) &&
          <VerifyPass key={task.id} task={task.id} warehouse={data.warehouse_id} location={task.warehouse_name || "—"}
            title={task.task_code} customer={customer || "—"} packages={rows.map(p=>p.tracking_number || "#"+p.id)} weight={formatWeight(task.total_weight)}/>}
        {ready && !!due && <PickupCounter task={task} customer={customer} onSync={onSync}/>}
        {preparing && canUpdate && <Button type="primary" loading={updating} disabled={!valid}
          icon={<CheckCircleOutlined/>} onClick={()=>setReview(true)}>Xác nhận chuẩn bị xong</Button>}
        <Dropdown menu={{items:menu}} trigger={["click"]}><Button disabled={updating} aria-label="Thao tác khác" icon={<MoreOutlined/>}/></Dropdown>
      </div>
    </header>
    {!cancelled && <ol className="pd-steps">{["Đang chuẩn bị","Chờ khách đến nhận","Đã nhận hàng"].map((title,i)=>
      <li key={title} className={i<step || complete ? "done" : i===step ? "current" : ""} aria-current={i===step?"step":undefined}>
        <span>{i<step || complete ? <CheckOutlined/> : i+1}</span>{title}</li>)}</ol>}
    {preparing && !valid && <Alert type="warning" showIcon title="Chưa thể xác nhận. Kiểm tra liên kết kiện, thanh toán và hiệu lực phê duyệt thu tại kho."/>}
    <div className="pd-stats">
      <div><ShopOutlined/>Kho nhận<b>{task.warehouse_name || "—"}</b></div>
      <div><CodeSandboxOutlined/>Tổng kiện<b>{task.total_packages}</b></div>
      <div><InboxOutlined/>Khối lượng<b>{formatWeight(task.total_weight)}</b></div>
      <div><FileTextOutlined/>Tổng giá trị trên phiếu<b>{money(sum("subtotal"))}</b></div>
      <div><WalletOutlined/>Cọc đã khấu trừ<b>{money(sum("deposit"))}</b></div>
      <div className={due ? "pd-due" : due === 0 && vouchers.every(v => v.status === "paid") ? "pd-settled" : ""}><ClockCircleOutlined/>Còn phải thu<b>{money(due)}</b></div>
    </div>
    <div className="pd-grid">
      <div>
        <section><h2><CodeSandboxOutlined/>{cancelled ? "Kiện của nhiệm vụ đã hủy" : "Đơn và kiện cần bàn giao"}
          <small>{task.order_count} đơn · {complete ? "Đã bàn giao" : "Chưa bàn giao"}</small></h2>
          {rows.length ? packages : "Chưa tải được chi tiết kiện."}</section>
        {vouchers.map(v => <PaymentInfo key={v.id} voucher={v} taskStatus={task.status}/>)}
        {!vouchers.length && <Alert type="warning" title="Chưa có dữ liệu phiếu thanh toán."/>}
      </div>
      <div>
        <section><h2><UserOutlined/>Thông tin nhận tại kho</h2>
          <dl><dt>Khách hàng</dt><dd>{customer || "—"}</dd><dt>Điện thoại</dt><dd>{phone || "—"}</dd>
            <dt>Người nhận dự kiến</dt><dd>{customer || "—"}</dd><dt>Nhân viên xử lý</dt><dd>{task.delivery_staff_name || "—"}</dd></dl>
          <div className="pd-address"><EnvironmentOutlined/>{data?.warehouse_address || slip?.warehouse_address || "Chưa có địa chỉ kho"}</div>
          {task.note && <p><b>Ghi chú nội bộ</b> · {task.note}</p>}
        </section>
        <section><h2><HistoryOutlined/>Lịch sử xử lý</h2>
          {log.map(l=><div className="pd-event" key={l.id}><b>{l.action==="create_shipping_task" ? "Tạo nhiệm vụ" :
            l.action==="pickup_verified"?"Đã xác minh mã":l.action==="pickup_draft_created"?"Lập hồ sơ":l.action==="pickup_draft_edited"?"Cập nhật hồ sơ":l.action==="pickup_handover_completed"?"Hoàn tất bàn giao":
            l.to_status==="ready_for_pickup" ? "Xác nhận chuẩn bị xong" : taskStatusLabels[l.to_status || ""] || l.action}</b>
            <small>{l.actor_name || "—"} · {vietnamTime(l.created_at)}</small>{l.note && <p>{l.note}</p>}</div>)}
        </section>
      </div>
    </div>
    <Modal open={review && preparing} centered width={660} rootClassName="pickup-ready-modal"
      title="Xác nhận chuẩn bị xong" okText="Chuyển sang chờ khách đến nhận" cancelText="Quay lại"
      confirmLoading={updating} okButtonProps={{disabled:!valid}} closable={!updating} keyboard={!updating}
      cancelButtonProps={{disabled:updating}} onCancel={()=>!updating && setReview(false)}
      onOk={async()=>{if(!updating && valid && await onReady()) setReview(false)}}>
      <div className="pd-review"><strong>{task.warehouse_name} · {customer}</strong>
        <span>{rows.length} kiện · {formatWeight(task.total_weight)}</span></div>
      {packages}
      <div className="pd-review"><b>Còn phải thu</b><strong>{money(due)}</strong></div>
      <Alert showIcon type="info" title="Kiện vẫn nằm trong kho. Bước này chưa ghi nhận bàn giao hoặc thanh toán."/>
    </Modal>
    {cancelDialog}
  </main>;
}
