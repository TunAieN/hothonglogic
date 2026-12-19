import { useQueries } from "@tanstack/react-query";
import { ArrowRightOutlined, CheckCircleOutlined, CheckOutlined, CodeSandboxOutlined, DatabaseOutlined, EnvironmentOutlined,
  FileTextOutlined, ShoppingCartOutlined, TeamOutlined, UserOutlined, WarningOutlined } from "@ant-design/icons";
import { hasPermission } from "../../shared/auth/permissions";
import { fetchPaymentVoucher } from "../payment-vouchers/api";
import "./pickup-task-modal.css";
import { useRef, useState } from "react";
import { Alert, Button, Checkbox, Input, Modal, Tooltip } from "antd";
import { useGetIdentity } from "@refinedev/core";
import type { User } from "../../shared/types";
import type { ShippingQueueOrder, ShippingPackage } from "./types";
import { createShippingTask, shippingErrorMessage } from "./api";
import { formatWeight } from "./helpers";

const money = (amount = 0) => amount.toLocaleString("vi-VN") + " đ";
export const plan = (p: ShippingPackage) => p.payment_plan ||
  (p.dispatch_method === "postpaid" ? "Trả sau" : p.dispatch_method === "prepaid" ? "Thanh toán trước" : "COD");
export const finance = (p: ShippingPackage) => p.payment_status === "paid" ? "Đã thanh toán đủ" :
  ((p.paid_vnd || 0) > 0 ? "Đã thu một phần" : "Chưa thanh toán") + " · Còn thu " + money(p.remaining_vnd || 0);

export function PickupWizard({ orders, close }: {orders: ShippingQueueOrder[]; close: (id?: string) => void}) {
  const { data: actor } = useGetIdentity<User>();
  const [step, setStep] = useState(0);
  const [note, setNote] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const inFlight = useRef(false);
  const rows = orders.flatMap(o => o.packages.filter(p => p.receive_method === "pickup" && p.can_dispatch)
    .map(p => ({ ...p, order: o })));
  const [ids, setIds] = useState(() => rows.map(p => p.id));
  const selected = rows.filter(p => ids.includes(p.id));
  const first = selected[0];
  const vouchers = [...new Map(selected.map(p => [p.payment_voucher_id, p])).values()];
  const problem = !first ? "Chọn ít nhất một kiện." :
    selected.some(p => !p.customer_id || p.customer_id !== first.customer_id) ? "Chỉ chọn kiện của cùng một khách hàng." :
    selected.some(p => !p.receive_warehouse_id || p.receive_warehouse_id !== first.receive_warehouse_id) ? "Chỉ chọn một kho nhận hàng." :
    vouchers.some(v => rows.some(p => p.payment_voucher_id === v.payment_voucher_id && !ids.includes(p.id))) ? "Cần chọn đủ các kiện của mỗi phiếu." :
    !actor?.id || actor.status !== "active" ? "Chưa xác định được nhân viên xử lý." : "";
  async function next() {
    if (problem || inFlight.current) return;
    if (step < 2) { setStep(step + 1); return; }
    inFlight.current = true;
    setBusy(true);
    try {
      const result = await createShippingTask({
        delivery_method: "warehouse_pickup", carrier_code: "pickup",
        order_ids: [...new Set(selected.map(p => p.order.id))], package_ids: selected.map(p => p.id),
        vn_warehouse_id: first.receive_warehouse_id!, note: note.trim() || undefined,
      });
      close(result.task.id);
    } catch (e) {
      setError(shippingErrorMessage(e));
      inFlight.current = false;
      setBusy(false);
    }
  }
  const canRead = !!actor && hasPermission(actor, "payment_vouchers.read");
  const details = useQueries({ queries: vouchers.map(p => ({
    queryKey: ["pickup-task-voucher", actor?.id, p.payment_voucher_id],
    queryFn: () => fetchPaymentVoucher(p.payment_voucher_id!),
    enabled: canRead && !!p.payment_voucher_id, retry: false, gcTime: 0, staleTime: Infinity,
    refetchOnWindowFocus: false,
  })) });
  const count = new Set(selected.map(p => p.order.id)).size;
  const weight = formatWeight(selected.reduce((total,p) => total + p.weight, 0));
  const balance = (p: ShippingPackage) => p.remaining_vnd;
  const remaining = vouchers.every(p => balance(p) != null)
    ? vouchers.reduce((total,p) => total + Number(balance(p)), 0) : null;
  const amount = (v?: number | null) => v == null ? "—" : money(Number(v));
  const full = remaining === 0 && !!selected.length;
  const place = details.flatMap(({data}) => [data?.deliveryRequest?.checkout_warehouse,
    ...(data?.packages.map(p => p.vnPackage?.receipt?.warehouse) ?? [])])
    .find(w => w?.address && String(w.id) === String(first?.receive_warehouse_id));
  const code = (v: string) => v.length > 18
    ? <Tooltip title={v}><span tabIndex={0} aria-label={v}>{v.slice(0,8)}...{v.slice(-4)}</span></Tooltip> : v;
  const method = (p: ShippingPackage) => p.payment_plan?.split(" · ")[0] || "—";
  const approval = (p: ShippingPackage) => {
    const status = p.payment_plan?.split(" · ")[1];
    return status ? <span className="pk-ok"><CheckCircleOutlined/>{status}</span> : null;
  };
  const due = (v?: number | null) => <div className={"pk-due" + (v === 0 ? " pk-paid" : "")}>
    <b>Còn phải thu</b><strong>{amount(v)}</strong></div>;
  const phone = first?.order.customer_phone?.replace(/^\+84/, "0").replace(/^(\d{4})\d{2,}(\d{3})$/, "$1 ••• $2");
  const summary = <>{count} đơn · {selected.length} kiện · {weight}</>;
  const titles = ["Chọn đơn hàng", "Thông tin nhận tại kho", "Xác nhận"];
  const table = (edit: boolean) => <table className="pk-table">
    <thead><tr>
      {edit && <th><Checkbox aria-label="Chọn tất cả kiện" checked={!!rows.length && selected.length === rows.length}
        indeterminate={selected.length > 0 && selected.length < rows.length}
        onChange={e => setIds(e.target.checked ? rows.map(p => p.id) : [])}/></th>}
      <th>Mã đơn hàng</th><th>Mã kiện</th>{edit && <th>Khách hàng</th>}<th>Khối lượng</th>{edit && <th>Trạng thái</th>}
    </tr></thead>
    <tbody>{(edit ? rows : selected).map(p => <tr key={p.id}>
      {edit && <td><Checkbox aria-label={"Chọn kiện " + p.tracking_number} checked={ids.includes(p.id)}
        onChange={e => setIds(e.target.checked ? [...ids,p.id] : ids.filter(id => id !== p.id))}/></td>}
      <td>{code(p.order.order_code)}</td><td>{p.tracking_number}</td>
      {edit && <td>{p.order.customer_name}</td>}<td>{formatWeight(p.weight)}</td>
      {edit && <td><span className="pk-ok"><CheckCircleOutlined/>Đủ điều kiện</span></td>}
    </tr>)}</tbody></table>;
  const payment = <section className="pk-card pk-payment">
    {step === 1 && <h3><FileTextOutlined/>Thanh toán</h3>}
    {vouchers.map((p,i) => {
      const v = canRead ? details[i].data : undefined;
      const paid = p.remaining_vnd === 0;
      const adjustment = v?.financial_position?.adjustments_vnd;
      return <div key={p.id} className="pk-voucher">
        {step === 1 ? <>
          <div className="pk-between"><b className="pk-code">{p.voucher_code}</b>
            <span className={paid ? "pk-ok" : "pk-unpaid"}>{paid ? "Đã thanh toán đủ" : Number(p.paid_vnd) > 0 ? "Đã thu một phần" : "Chưa thanh toán"}</span>
          </div>
          <div className="pk-plan">{method(p)} {approval(p)}</div>
        </> : <><div className="pk-between"><h3>{method(p)}</h3>{approval(p)}</div>
          <div className="pk-reference">Phiếu thanh toán <b>{p.voucher_code}</b></div></>}
        <div className="pk-lines">
          {v ? <>
            <div>Tổng trước khấu trừ<b>{amount(v.subtotal)}</b></div>
            <div>Đã khấu trừ cọc<b>{v.deposit_applied > 0 ? "−" : ""}{amount(v.deposit_applied)}</b></div>
            {v.customer_credit_applied > 0 && <div>Tiền dư áp dụng<b>−{amount(v.customer_credit_applied)}</b></div>}
            {!!adjustment && <div>Điều chỉnh nghĩa vụ<b>{amount(adjustment)}</b></div>}
          </> : <small>{canRead && details[i].isLoading ? "Đang tải chi tiết phiếu…" : "Chưa có chi tiết khấu trừ theo quyền hiện tại."}</small>}
          <div>Đã thu thêm<b>{amount(v?.paid_amount ?? p.paid_vnd)}</b></div>
          {vouchers.length > 1 && <div>Còn thu theo phiếu<b>{amount(balance(p))}</b></div>}
        </div>
      </div>;
    })}
    {due(remaining)}
  </section>;
  return <Modal open centered rootClassName="pickup-task-modal" width={1140} closable={!busy}
    maskClosable={false} onCancel={() => !busy && close()} title={<div className="pk-head">
      <div className="pk-logo"><svg width="36" height="36" viewBox="0 0 32 32" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinejoin="round" aria-hidden>
        <path d="M2 13 16 4l14 9M4 12v16h24V12M8 28V15h16v13M16 22v6M12 22v-5h8v5M8 22h16"/></svg></div>
      <div className="pk-name">Tạo nhiệm vụ nhận tại kho</div>
      <ol className="pk-steps">{titles.map((title,i) => <li key={title} className={step > i ? "done" : step === i ? "current" : ""}
        aria-current={step === i ? "step" : undefined}><span>{step > i ? <CheckOutlined/> : i+1}</span>{title}</li>)}</ol>
    </div>} footer={<div className="pk-foot">
      {step === 1 && <b>{summary}</b>}
      <Button disabled={busy} onClick={() => step ? setStep(step - 1) : close()}>{step ? "Quay lại" : "Đóng"}</Button>
      <Button type="primary" loading={busy} disabled={!!problem} onClick={next}>
        {step === 2 ? "Xác nhận tạo nhiệm vụ" : <>Tiếp tục <ArrowRightOutlined/></>}
      </Button>
    </div>}>
    {step === 0 ? <>
      <div className="pk-stats">
        <div><ShoppingCartOutlined/><span>Đơn hàng</span><strong>{count}</strong></div>
        <div><CodeSandboxOutlined/><span>Số kiện</span><strong>{selected.length}</strong></div>
        <div><span className="pk-weight"><svg viewBox="0 0 32 32" width="28" height="28" fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden><circle cx="16" cy="7" r="4"/><path d="M7 11h18l4 17H3Z"/><text x="16" y="23" fontSize="10" fontWeight="bold" textAnchor="middle" stroke="none" fill="currentColor">kg</text></svg></span><span>Khối lượng</span><strong>{weight}</strong></div>
        <div><DatabaseOutlined/><span>Còn phải thu</span><strong>{amount(remaining)}</strong></div>
      </div>
      <section className="pk-card pk-list"><h3>Danh sách kiện đã chọn</h3>{table(true)}</section>
      {vouchers.map(p => <div className="pk-strip" key={p.id}><FileTextOutlined/><strong>{p.voucher_code}</strong>
        <span>{method(p)}</span>{approval(p) ?? (p.remaining_vnd === 0 && <span className="pk-ok">Đã thanh toán đủ</span>)}</div>)}
    </> : first && <>
      {step === 2 && <h2>Kiểm tra trước khi tạo nhiệm vụ</h2>}
      <div className="pk-columns">
        {step === 1 ? <section className="pk-card">
          <h3><UserOutlined/>Thông tin nhận hàng</h3>
          <div className="pk-info">
            <div>Khách hàng<b>{first.order.customer_name}</b></div>
            <div>Điện thoại<b>{phone || "—"}</b></div>
            <div>Người nhận dự kiến<b>{first.order.customer_name}</b></div>
            <div>Nhân viên xử lý<b>{actor?.name}</b></div>
          </div>
          <div className="pk-place"><EnvironmentOutlined/><div><b>{first.dispatch_warehouse}</b>
            <div>{place?.address || "Chưa có địa chỉ kho"}</div></div></div>
          <label className="pk-note">Ghi chú nội bộ<Input.TextArea rows={2} maxLength={250} value={note}
            onChange={e => setNote(e.target.value)} placeholder="Nhập ghi chú cho nhân viên kho…"/></label>
        </section> : <section className="pk-card">
          <div className="pk-check">
            <div><UserOutlined/>Người nhận dự kiến<b>{first.order.customer_name}</b></div>
            <div><EnvironmentOutlined/>Kho nhận<b>{first.dispatch_warehouse}</b></div>
            <div><TeamOutlined/>Nhân viên xử lý<b>{actor?.name}</b></div>
          </div>
          {table(false)}
          {!!note.trim() && <div className="pk-comment"><b>Ghi chú nội bộ</b> {note}</div>}
        </section>}
        {payment}
      </div>
      {step === 2 && <div className={"pk-alert"+(full ? " pk-paid" : "")}>{full
        ? <><CheckCircleOutlined/>Khách hàng đã thanh toán đầy đủ.</>
        : <><WarningOutlined/>Cần thu đủ tiền trước khi bàn giao hàng cho khách.</>}</div>}
    </>}
    {(problem || error) && <Alert showIcon type="warning" title={problem || error}/>}
  </Modal>;
}
