import { useEffect, useId, useRef, useState } from "react";
import { getVoucherCollection, updateVoucherCollection } from "../../api/customerPortal";
import feature from "../../components/customer/CustomerPortalFeatures.module.css";
import styles from "./CustomerPaymentCollection.module.css";

const methods = {
  prepaid: "Thanh toán trước",
  cod: "Thanh toán khi nhận hàng (COD)",
  deposit_cod: "COD phần còn lại sau đặt cọc",
  postpaid: "Nhận hàng trước, thanh toán sau",
  pickup: "Thanh toán khi đến kho nhận",
};
const statuses = { requested: "Chờ duyệt", approved: "Đã duyệt", rejected: "Đã từ chối", revoked: "Đã thu hồi" };
const deliveryLabels = { delivery: "Giao tận nơi", pickup_at_warehouse: "Nhận tại kho Việt Nam" };
const historyLabels = {
  request: "Đã gửi yêu cầu", approve: "Nhân viên đã duyệt", reject: "Nhân viên từ chối", revoke: "Đã thu hồi",
  customer_cancel: "Bạn đã hủy yêu cầu", dispatch_reserved: "Đã tạo nhiệm vụ xuất kho", dispatch_released: "Nhiệm vụ xuất đã được giải phóng",
  dispatch_handover: "Đã bàn giao vận chuyển", dispatch_delivered: "Đã giao hàng", pickup_handover: "Đã bàn giao tại kho",
  failure: "Giao hàng thất bại", return: "Kho đã nhận hàng hoàn", confirm_receipt: "Bạn đã xác nhận nhận hàng",
};
const currency = (number) => new Intl.NumberFormat("vi-VN").format(number) + " đ";
const carrierLabels = { ready_to_pick: "Chờ GHN lấy hàng", picked: "Đã lấy hàng", transporting: "Đang vận chuyển", delivering: "Đang giao", delivered: "Đã giao", delivery_fail: "Giao thất bại", returned: "Đã hoàn", cancel: "Đã hủy" };
const codLabels = { pending: "Chờ thu", collected: "Đã thu hộ, chờ đối soát", transferred: "GHN báo đã chuyển COD" };
const qaReconciliationLabels = { awaiting_bank: "Chờ chứng từ ngân hàng", awaiting_review: "Đã ghi tiền về QA · chờ duyệt",
  disputed: "Chênh lệch cần đối chiếu", reconciled: "Đã đối soát QA · chưa tất toán", settled: "Đã tất toán COD trên QA" };
const demoLabels = { ready: "Chờ chuẩn bị", prepared: "Đã chuẩn bị", handed_over: "Đã bàn giao", in_transit: "Đang vận chuyển", out_for_delivery: "Đang giao", delivered: "Đã giao", cod_collected: "Đã thu COD", settlement_pending: "Chờ đối soát", settled: "Đã đối soát", completed: "Hoàn tất", delivery_failed: "Giao thất bại", refused: "Khách từ chối", returning: "Đang hoàn", returned: "Đã hoàn", received_back: "Kho đã nhận và kiểm lại" };

export function StagingDeliverySummary({ data }) {
  if (!data) return null;
  return <div>
    <p><strong>DỮ LIỆU THỬ NGHIỆM — KHÔNG PHẢI ĐƠN GIAO THỰC TẾ</strong></p>
    <p>GHN Staging {data.order_code || "· Chờ xác nhận mã vận đơn"} · {carrierLabels[data.carrier_status] || data.carrier_status || "Chưa cập nhật giao nhận"}</p>
    <p>COD {currency(data.cod_vnd)} · {codLabels[data.carrier_cod_state] || "Chờ xác nhận từ hãng"}</p>
    {qaReconciliationLabels[data.reconciliation_state] && <p>{qaReconciliationLabels[data.reconciliation_state]}</p>}
    {data.order_code && data.demo_state && <p>SIMULATED · {demoLabels[data.demo_state] || data.demo_state}</p>}
  </div>;
}

export function CustomerPaymentCollection({ voucherId, onPrepay, onVipCodPrepay }) {
  const [view, setView] = useState(null);
  const [method, setMethod] = useState("");
  const [confirmation, setConfirmation] = useState(null);
  const [confirmCancel, setConfirmCancel] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const submitting = useRef(false);
  const revision = useRef(0);
  const groupId = useId();

  useEffect(() => {
    let alive = true;
    const refresh = () => {
      if (submitting.current || document.visibilityState === "hidden") return;
      const current = ++revision.current;
      void getVoucherCollection(voucherId).then((data) => {
        if (alive && current === revision.current) setView(data);
      }).catch((reason) => {
        if (alive && current === revision.current) setError(reason.message);
      });
    };
    refresh();
    const timer = window.setInterval(refresh, 15000);
    document.addEventListener("visibilitychange", refresh);
    return () => {
      alive = false;
      window.clearInterval(timer);
      document.removeEventListener("visibilitychange", refresh);
    };
  }, [voucherId]);

  const change = async (action) => {
    if (submitting.current) return;
    submitting.current = true;
    ++revision.current;
    setBusy(true);
    setError("");
    try {
      setView(await updateVoucherCollection(voucherId, action, confirmation?.method, confirmation?.deliveryMethod));
      setConfirmation(null);
      setConfirmCancel(false);
      setMethod("");
    } catch (reason) {
      setError(reason.message);
    } finally {
      submitting.current = false;
      setBusy(false);
    }
  };

  if (!view) return error ? <p role="alert">{error}</p> : <p>Đang tải phương án thu tiền…</p>;
  const authorization = view.authorization;
  const active = authorization && ["requested", "approved"].includes(authorization.status);
  const available = [...(onPrepay && view.remaining_vnd > 0 && !view.direct_payment_held ? ["prepaid"] : []), ...(view.available_methods ?? [])];
  const descriptions = {
    prepaid: "Thanh toán bằng phương thức hiện có. Khi đã xác minh đủ tiền, hệ thống tiếp tục xử lý giao nhận.",
    cod: "Thanh toán số tiền còn lại khi giao tận nơi. Kho xử lý xuất hàng sau khi yêu cầu được duyệt.",
    deposit_cod: "Dùng tiền cọc đã áp dụng trên phiếu. Hãng thu số tiền còn lại khi giao, sau khi yêu cầu được duyệt.",
    postpaid: `Nhân viên xét duyệt trước khi xuất kho. Thanh toán trong ${view.postpaid_term_days} ngày kể từ khi giao thành công.`,
    pickup: "Chờ nhân viên duyệt và cấp mã nhận. Thanh toán đủ tại kho Việt Nam trước khi bàn giao.",
  };
  const canConfirm = confirmation && available.includes(confirmation.method) && view.delivery_method === confirmation.deliveryMethod;
  const next = authorization?.status === "requested" ? "Nhân viên sẽ kiểm tra và phản hồi trên phiếu này."
    : authorization?.status === "approved" && !authorization.handed_over_at
      ? authorization.approval_expired
        ? "Phê duyệt đã hết hạn. Liên hệ hỗ trợ để được xét lại."
        : authorization.method === "pickup" ? (view.checkout_method === "prepaid"
          ? "Thanh toán trước, sau đó dùng mã nhận hàng khi đến kho."
          : "Dùng mã nhận hàng khi đến kho và hoàn tất thanh toán trước khi bàn giao.")
        : "Theo dõi tiến độ chuẩn bị xuất kho và giao hàng tại đây."
      : null;

  return <section className={styles.collection}>
    <div className={styles.delivery}>
      <h3>Hình thức nhận hàng</h3>
      <strong>{deliveryLabels[view.delivery_method] ?? "Phiếu chưa có thông tin giao nhận"}</strong>
      {view.delivery_method && <small>{view.checkout_method ? "Kế thừa từ yêu cầu mua hộ." : "Hình thức nhận đã được chốt khi lập phiếu."} Liên hệ hỗ trợ nếu cần đổi.</small>}
      {view.pickup_warehouse && <p>{view.pickup_warehouse.name} · {view.pickup_warehouse.address}</p>}
    </div>
    {view.checkout_method && <div className={styles.request}>
      <h3>{methods[view.checkout_method]}</h3>
      {view.checkout_method === "cod" && view.remaining_vnd > 0 && (
        ["collected", "transferred"].includes(view.ghn_staging?.carrier_cod_state)
          ? <p>GHN Staging xác nhận đã thu hộ {currency(view.ghn_staging.cod_vnd)}.</p>
          : <p>{view.can_pay_checkout_cod_directly ? "COD không còn hiệu lực. Bạn có thể trả trực tiếp"
            : authorization?.status === "approved" && !authorization.approval_expired && authorization.approved_vnd === view.remaining_vnd && !["carrier_unavailable", "method_disabled", "packages_or_request"].includes(view.dispatch_readiness)
              ? "Thu hộ khi giao" : "Thu hộ dự kiến, đang chờ đủ điều kiện"} · {currency(view.remaining_vnd)}</p>
      )}
      {view.payment_status === "paid" && <p>Đã thanh toán</p>}
      {view.vip_cod?.reason && view.remaining_vnd > 0 && <p>{view.vip_cod.reason}</p>}
      {view.checkout_method === "prepaid" && onPrepay && <button className={feature.primary} type="button" onClick={onPrepay}>Thanh toán</button>}
      {view.can_pay_checkout_cod_directly && onPrepay && !view.direct_payment_held && view.remaining_vnd > 0
        && <button className={feature.primary} type="button" onClick={onPrepay}>Thanh toán trực tiếp</button>}
      {view.can_cancel_checkout_cod && !confirmCancel && <button className={feature.secondary} type="button" disabled={busy} onClick={() => setConfirmCancel(true)}>Đổi sang thanh toán trực tiếp</button>}
      {view.can_cancel_checkout_cod && confirmCancel && <div className={feature.actions}>
        <button className={feature.secondary} type="button" disabled={busy} onClick={() => setConfirmCancel(false)}>Quay lại</button>
        <button className={feature.primary} type="button" disabled={busy} onClick={() => void change("cancel")}>Xác nhận hủy COD</button>
      </div>}
    </div>}
    {view.vip_cod_prepayment_vnd > 0 && onVipCodPrepay && !view.direct_payment_held && <div className={styles.request}>
      <p>Cần trả trước {currency(view.vip_cod_prepayment_vnd)}. Phần còn lại sẽ được xét duyệt COD sau khi khoản này được xác nhận.</p>
      <button className={feature.primary} type="button" onClick={() => onVipCodPrepay(view.vip_cod_prepayment_vnd)}>Thanh toán phần vượt hạn mức</button>
    </div>}
    {error && <p role="alert" className={styles.error}>{error}</p>}
    {authorization && <div className={styles.request} aria-live="polite">
      <header><h3>{active ? "Yêu cầu hiện tại" : "Yêu cầu gần nhất"}</h3><strong className={styles.status}>{statuses[authorization.status] ?? authorization.status}</strong></header>
      <dl>
        <div><dt>Phương thức</dt><dd>{methods[authorization.method]}</dd></div>
        <div><dt>{["collected", "transferred"].includes(view.ghn_staging?.carrier_cod_state) ? "GHN xác nhận đã thu" : "Còn phải trả"}</dt><dd>{currency(["collected", "transferred"].includes(view.ghn_staging?.carrier_cod_state) ? view.ghn_staging.cod_vnd : view.remaining_vnd)}</dd></div>
        <div><dt>Giao nhận</dt><dd>{authorization.returned_at ? "Đã hoàn về kho" : authorization.failed_at ? "Giao thất bại" : authorization.delivered_at ? "Đã giao" : authorization.handed_over_at ? "Đang giao" : authorization.shipping_task_id ? "Đang chuẩn bị xuất" : "Chưa bàn giao"}</dd></div>
        {authorization.approved_vnd != null && <div><dt>Số tiền được duyệt</dt><dd>{currency(authorization.approved_vnd)}</dd></div>}
        {authorization.due_at && <div><dt>Hạn trả sau</dt><dd>{new Date(authorization.due_at).toLocaleDateString("vi-VN")}{authorization.overdue && " · Quá hạn"}</dd></div>}
        {!authorization.due_at && !!authorization.payment_term_days && <div><dt>Kỳ hạn</dt><dd>{authorization.payment_term_days} ngày kể từ khi giao</dd></div>}
        {authorization.pickup_code && <div><dt>Mã nhận hàng</dt><dd><strong>{authorization.pickup_code}</strong></dd></div>}
        {authorization.decision_reason && <div><dt>Lý do</dt><dd>{authorization.decision_reason}</dd></div>}
      </dl>
      {next && <p>{next}</p>}
      {!!view.history?.length && <ol className={styles.timeline}>
        {[...view.history].reverse().map((event) => <li key={event.id}><strong>{historyLabels[event.action] ?? event.action}</strong>{event.time && <time dateTime={event.time}>{new Date(event.time).toLocaleString("vi-VN")}</time>}</li>)}
      </ol>}
    </div>}
    <StagingDeliverySummary data={view.ghn_staging} />
    {view.direct_payment_held && <p>Phiếu đang được giữ cho COD GHN Staging. Vui lòng liên hệ hỗ trợ nếu đã chuyển khoản.</p>}
    {!view.checkout_method && !active && available.length > 0 && <fieldset className={styles.methods} disabled={busy || !!confirmation}>
      <legend>Phương thức thanh toán</legend>
      {available.map((value) => <label className={styles.option} key={value}>
        <input type="radio" name={groupId} value={value} checked={method === value} onChange={(event) => setMethod(event.target.value)} />
        <span><strong>{methods[value]}</strong><small>{descriptions[value]}</small></span>
        <b>{currency(view.remaining_vnd)}</b>
      </label>)}
      <button className={feature.primary} type="button" disabled={!available.includes(method)} onClick={() => {
        if (method === "prepaid") onPrepay();
        else setConfirmation({ method, deliveryMethod: view.delivery_method });
      }}>{method === "prepaid" ? "Tiếp tục thanh toán" : "Kiểm tra yêu cầu"}</button>
    </fieldset>}
    {!view.checkout_method && !active && confirmation && <div className={styles.confirmation} role="group" aria-label="Xác nhận yêu cầu thanh toán">
      <strong>{methods[confirmation.method]} · {currency(view.remaining_vnd)}</strong>
      <p>{canConfirm ? "Xác nhận gửi yêu cầu này để nhân viên xét duyệt." : "Phương án vừa thay đổi. Vui lòng chọn lại."}</p>
      <div className={feature.actions}>
        <button className={feature.secondary} type="button" disabled={busy} onClick={() => setConfirmation(null)}>Quay lại</button>
        <button className={feature.primary} type="button" disabled={busy || !canConfirm} onClick={() => void change("request")}>Xác nhận gửi yêu cầu</button>
      </div>
    </div>}
    {!view.checkout_method && !active && !available.length && !view.direct_payment_held && <p>{view.payment_status === "paid" ? "Phiếu đã thanh toán." : "Hiện chưa có phương thức thanh toán khả dụng cho phiếu này."}</p>}
    {active && <div className={feature.actions}>
      {!view.checkout_method && authorization.status === "requested" && <button className={feature.secondary} type="button" disabled={busy} onClick={() => void change("cancel")}>Hủy yêu cầu</button>}
      {authorization.method === "postpaid" && authorization.delivered_at && !authorization.receipt_confirmed_at &&
        <button className={feature.secondary} type="button" disabled={busy} onClick={() => void change("receipt")}>Xác nhận đã nhận hàng</button>}
      {authorization.method === "postpaid" && authorization.delivered_at && onPrepay && !view.direct_payment_held &&
        <button className={feature.primary} type="button" disabled={busy} onClick={onPrepay}>Thanh toán công nợ</button>}
    </div>}
  </section>;
}
