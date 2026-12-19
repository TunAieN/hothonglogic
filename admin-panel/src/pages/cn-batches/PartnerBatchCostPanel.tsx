import { useEffect, useState } from "react";
import { Alert, Button, Form, Input, InputNumber, Space, Typography } from "antd";
import { useGetIdentity } from "@refinedev/core";
import { crossBorderRequest } from "../../providers/crossBorderTransport";
import { hasPermission } from "../../shared/auth/permissions";
import type { User } from "../../shared/types";
import type { BatchViewModel } from "./types";
import { batchTime } from "./helpers";

type Cost = {
  currency: string; chargeable_weight: string; estimated_total: string; confirmed_total: string | null;
  surcharge_total: string; status: string; confirmed_at: string | null; confirmed_by: string | null; confirmed_by_name?: string | null;
  rate_snapshot: {
    applied_on: string; money_scale: number; rate_card: { code: string; name: string };
    weights: { goods_kg: string; packaging_kg: string; gross_kg: string; volumetric_kg: string };
    confirmation?: { freight: string; difference: string; reason: string };
  };
};
type Response = { cost: Cost | null; can_confirm: boolean };
type Fields = { freight: string; surcharge: string; reason?: string };
const amount = (value: string | null | undefined, currency: string) => value == null ? "—"
  : `${new Intl.NumberFormat("vi-VN", { minimumFractionDigits: currency === "CNY" ? 2 : 0, maximumFractionDigits: 2 }).format(Number(value))} ${currency}`;

const kg = (value: string | null | undefined) => value == null ? "—" :
  new Intl.NumberFormat("vi-VN", { maximumFractionDigits: 3 }).format(Number(value)) + " kg";

function ConfirmationForm({ cost, busy, save }: { cost: Cost; busy: boolean; save: (fields: Fields) => Promise<void> }) {
  const [form] = Form.useForm<Fields>();
  const freight = Form.useWatch("freight", form) ?? cost.estimated_total;
  const surcharge = Form.useWatch("surcharge", form) ?? "0";
  return <Form<Fields> form={form} layout="vertical" initialValues={{ freight: cost.estimated_total, surcharge: "0" }}
    disabled={busy} onFinish={(fields) => void save(fields)}>
    <Typography.Title level={5}>Xác nhận giá vốn</Typography.Title>
    <Space wrap align="start">
      <Form.Item label={`Cước vận chuyển thực tế (${cost.currency})`} name="freight" rules={[{ required: true }]}>
        <InputNumber stringMode min={0} precision={cost.rate_snapshot.money_scale} />
      </Form.Item>
      <Form.Item label={`Phụ phí phát sinh (${cost.currency})`} name="surcharge" rules={[{ required: true }]}>
        <InputNumber stringMode min={0} precision={cost.rate_snapshot.money_scale} />
      </Form.Item>
    </Space>
    <Form.Item label="Lý do chênh lệch hoặc phụ phí" name="reason" rules={[{
      validator: (_, value: string | undefined) => (Number(surcharge) > 0 || Number(freight) + Number(surcharge) !== Number(cost.estimated_total)) && !value?.trim()
        ? Promise.reject(new Error("Cần ghi lý do chênh lệch hoặc phụ phí.")) : Promise.resolve(),
    }]}><Input.TextArea maxLength={1000} rows={2} /></Form.Item>
    <dl className="cn-detail-cost-preview">
      <div><dt>Chênh lệch với dự kiến</dt><dd>{amount(String(Number(freight) + Number(surcharge) - Number(cost.estimated_total)), cost.currency)}</dd></div>
      <div><dt>Tổng giá vốn sau đối soát</dt><dd>{amount(String(Number(freight) + Number(surcharge)), cost.currency)}</dd></div>
    </dl>
    <Button htmlType="submit" type="primary" loading={busy}>Xác nhận giá vốn</Button>
  </Form>;
}

export function PartnerBatchCostPanel({ batch, compact = false, onOpen }: { batch: BatchViewModel; compact?: boolean; onOpen?: () => void }) {
  const { data: user } = useGetIdentity<User>();
  const allowed = hasPermission(user, "cn_batches.read") && hasPermission(user, "payments.read");
  const canConfirm = ["payments.confirm", "payment_transactions.confirm", "payments.all"].some((permission) => hasPermission(user, permission));
  const path = `cn-batches/${encodeURIComponent(batch.id)}/partner-cost`;
  const [loaded, setLoaded] = useState<{ path: string; data: Response }>();
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    if (!allowed) return;
    const request = new AbortController();
    void crossBorderRequest<Response>(path, "GET", undefined, request.signal).then((data) => {
      if (!request.signal.aborted) { setLoaded({ path, data }); setError(""); }
    }).catch((reason) => { if (!request.signal.aborted) setError(reason.message); });
    return () => request.abort();
  }, [allowed, path]);
  if (!allowed) return null;
  const result = loaded?.path === path ? loaded.data : undefined;
  const cost = result?.cost?.rate_snapshot && result.cost.estimated_total != null
    && ["estimated", "confirmed"].includes(result.cost.status) ? result.cost : null;
  const terms = cost?.rate_snapshot;
  if (compact) return <div className="cn-detail-cost-compact">
    <div><strong>Giá vốn vận chuyển</strong>
      <p>{error || (!result ? "Đang tải…" : !cost ? "Chưa có dự toán" : cost.status === "confirmed" ? "Đã đối soát" : "Chờ đối soát")}</p>
      {cost && <p>Dự kiến {amount(cost.estimated_total, cost.currency)}{cost.confirmed_total != null && " · Thực tế " + amount(cost.confirmed_total, cost.currency)}</p>}
    </div>
    {onOpen && <Button type="link" onClick={onOpen}>Chi tiết</Button>}
  </div>;
  const save = async (fields: Fields) => {
    if (busy) return;
    setBusy(true); setError("");
    try { setLoaded({ path, data: await crossBorderRequest<Response>(`${path}/confirm`, "POST", fields) }); }
    catch (reason) { setError(reason instanceof Error ? reason.message : "Không thể xác nhận giá vốn."); }
    finally { setBusy(false); }
  };
  return <section className={compact ? "cn-workspace-cost" : "cn-workspace-stack cn-cost-reconciliation"}>
    {error && <Alert type="error" showIcon message={error} />}
    {!result && !error && <Typography.Text type="secondary">Đang tải giá vốn…</Typography.Text>}
    {result && !cost && <Alert type="info" showIcon message="Chưa có dự toán" description="Giá vốn được tính theo bảng giá đối tác khi xuất lô. Chưa thể xác nhận giá vốn." />}
    {cost && terms && <>
      <div className="cn-cost-summary"><span>{cost.status === "confirmed" ? "Đã chốt" : "Chờ đối soát"}</span>
        <strong>{amount(cost.status === "confirmed" ? cost.confirmed_total : cost.estimated_total, cost.currency)}</strong></div>
      <dl className="cn-cost-facts">
        <div><dt>Đối tác vận chuyển</dt><dd>{batch.crossBorder?.partner ?? "—"}</dd></div>
        <div><dt>Tuyến vận chuyển</dt><dd>{batch.crossBorder?.route ?? "—"}</dd></div>
        <div><dt>Dịch vụ</dt><dd>{batch.shippingType === "fast" ? "Nhanh" : "Tiêu chuẩn"}</dd></div>
        <div><dt>Cân tính phí</dt><dd>{kg(cost.chargeable_weight)}</dd></div>
        <div><dt>Giá vốn dự kiến</dt><dd>{amount(cost.estimated_total, cost.currency)}</dd></div>
        <div><dt>Ngày áp dụng</dt><dd>{terms.applied_on}</dd></div>
      </dl>
      <details className="cn-workspace-cost-details"><summary>Chi tiết bảng giá hợp đồng</summary>
        <p>{terms.rate_card.name} ({terms.rate_card.code})</p>
        <p>Cân hàng / vật liệu: {kg(terms.weights.goods_kg)} / {kg(terms.weights.packaging_kg)}</p>
        <p>Cân cả lô / quy đổi: {kg(terms.weights.gross_kg)} / {kg(terms.weights.volumetric_kg)}</p>
      </details>
      {cost.status === "confirmed" && <div>
        <p>Cước vận chuyển thực tế: {amount(terms.confirmation?.freight, cost.currency)}</p>
        <p>Phụ phí: {amount(cost.surcharge_total, cost.currency)}</p>
        <p>Chênh lệch: {amount(terms.confirmation?.difference, cost.currency)}</p>
        {terms.confirmation?.reason && <p>Lý do: {terms.confirmation.reason}</p>}
        <p>Người xác nhận: {cost.confirmed_by_name ?? (cost.confirmed_by ? `#${cost.confirmed_by}` : "—")} · {cost.confirmed_at ? batchTime(cost.confirmed_at) : "—"}</p>
        <Typography.Text type="secondary">Giá vốn đã chốt. Thay đổi cần quy trình điều chỉnh riêng.</Typography.Text>
      </div>}
      {!compact && cost.status === "estimated" && result?.can_confirm && canConfirm &&
        <ConfirmationForm key={`${batch.id}:${cost.estimated_total}`} cost={cost} busy={busy} save={save} />}
    </>}
  </section>;
}
