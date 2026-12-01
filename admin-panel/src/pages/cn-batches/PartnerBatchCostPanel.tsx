import { useEffect, useState } from "react";
import { Alert, Button, Descriptions, Form, Input, InputNumber, Space, Typography } from "antd";
import { useGetIdentity } from "@refinedev/core";
import { crossBorderRequest } from "../../providers/crossBorderTransport";
import { hasPermission } from "../../shared/auth/permissions";
import type { User } from "../../shared/types";
import type { BatchViewModel } from "./types";

type Cost = {
  currency: string; chargeable_weight: string; estimated_total: string; confirmed_total: string | null;
  surcharge_total: string; status: string; confirmed_at: string | null;
  rate_snapshot: {
    applied_on: string; money_scale: number; rate_card: { code: string; name: string };
    weights: { goods_kg: string; packaging_kg: string; gross_kg: string; volumetric_kg: string };
    confirmation?: { freight: string; difference: string; reason: string };
  };
};
type Response = { cost: Cost | null; can_confirm: boolean };
type Fields = { freight: string; surcharge: string; reason?: string };

const amount = (value: string | null | undefined, currency: string) => value == null ? "—" : `${value} ${currency}`;

export function PartnerBatchCostPanel({ batch, compact = false }: { batch: BatchViewModel; compact?: boolean }) {
  const { data: user } = useGetIdentity<User>();
  const allowed = hasPermission(user, "payments.read");
  const path = `cn-batches/${encodeURIComponent(batch.id)}/partner-cost`;
  const [result, setResult] = useState<Response>();
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (!allowed) return;
    const request = new AbortController();
    void crossBorderRequest<Response>(path, "GET", undefined, request.signal).then((data) => {
      if (!request.signal.aborted) setResult(data);
    }).catch((reason) => {
      if (!request.signal.aborted) setError(reason.message);
    });
    return () => request.abort();
  }, [allowed, path]);

  if (!allowed) return null;
  const cost = result?.cost;
  const terms = cost?.rate_snapshot;
  const save = async (fields: Fields) => {
    if (busy) return;
    setBusy(true);
    setError("");
    try {
      setResult(await crossBorderRequest<Response>(`${path}/confirm`, "POST", fields));
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Không thể xác nhận giá vốn.");
    } finally {
      setBusy(false);
    }
  };

  return <section className={compact ? "cn-workspace-cost" : "cn-workspace-panel cn-workspace-stack"}>
    {compact ? <strong>Giá vốn đối tác:</strong> : <Typography.Title level={4}>Giá vốn vận chuyển nội bộ</Typography.Title>}
    {error && <Alert type="error" showIcon message={error} />}
    {!result && !error && <Typography.Text type="secondary">Đang tải giá vốn…</Typography.Text>}
    {result && !cost && <Typography.Text type="secondary">Lô chưa có giá vốn dự kiến.</Typography.Text>}
    {cost && terms && <details className="cn-workspace-cost-details" open={compact ? undefined : true}>
      <summary>{cost.status === "confirmed" ? `Đã chốt ${amount(cost.confirmed_total, cost.currency)}` : `Dự kiến ${amount(cost.estimated_total, cost.currency)}`}<span> · Xem chi tiết</span></summary>
      <Descriptions size="small" column={{ xs: 1, sm: 2 }} bordered>
        <Descriptions.Item label="Đối tác">{batch.crossBorder?.partner}</Descriptions.Item>
        <Descriptions.Item label="Tuyến và dịch vụ">{batch.crossBorder?.route} · {batch.shippingType === "fast" ? "Nhanh" : "Tiêu chuẩn"}</Descriptions.Item>
        <Descriptions.Item label="Bảng giá">{terms.rate_card.name} ({terms.rate_card.code})</Descriptions.Item>
        <Descriptions.Item label="Ngày áp dụng">{terms.applied_on}</Descriptions.Item>
        <Descriptions.Item label="Cân hàng / bao bì">{terms.weights.goods_kg} / {terms.weights.packaging_kg} kg</Descriptions.Item>
        <Descriptions.Item label="Cân cả lô / quy đổi">{terms.weights.gross_kg} / {terms.weights.volumetric_kg} kg</Descriptions.Item>
        <Descriptions.Item label="Cân tính phí">{cost.chargeable_weight} kg</Descriptions.Item>
        <Descriptions.Item label="Cước dự kiến">{amount(cost.estimated_total, cost.currency)}</Descriptions.Item>
        <Descriptions.Item label="Cước đối tác xác nhận">{amount(terms.confirmation?.freight, cost.currency)}</Descriptions.Item>
        <Descriptions.Item label="Phụ phí xác nhận">{amount(cost.status === "confirmed" ? cost.surcharge_total : null, cost.currency)}</Descriptions.Item>
        <Descriptions.Item label="Tổng đã chốt">{amount(cost.confirmed_total, cost.currency)}</Descriptions.Item>
        <Descriptions.Item label="Đối soát">{cost.status === "confirmed" ? "Đã chốt" : "Chờ xác nhận"}</Descriptions.Item>
        {terms.confirmation?.reason && <Descriptions.Item label="Lý do chênh lệch" span="filled">{terms.confirmation.reason}</Descriptions.Item>}
      </Descriptions>
      <Typography.Text type="secondary">Thanh toán đối tác chưa được ghi nhận qua luồng này.</Typography.Text>
      {!compact && result?.can_confirm && <Form<Fields> key={cost.estimated_total} layout="vertical"
        initialValues={{ freight: cost.estimated_total ?? undefined, surcharge: "0" }} disabled={busy} onFinish={(fields) => void save(fields)}>
        <Space wrap align="start">
          <Form.Item label="Cước đối tác xác nhận" name="freight" rules={[{ required: true }]}>
            <InputNumber stringMode min={0} precision={terms.money_scale} />
          </Form.Item>
          <Form.Item label="Phụ phí xác nhận" name="surcharge" rules={[{ required: true }]}>
            <InputNumber stringMode min={0} precision={terms.money_scale} />
          </Form.Item>
        </Space>
        <Form.Item label="Lý do nếu có phụ phí hoặc chênh lệch" name="reason"><Input.TextArea maxLength={1000} rows={2} /></Form.Item>
        <Button htmlType="submit" type="primary" loading={busy}>Chốt giá vốn và phân bổ kiện</Button>
      </Form>}
    </details>}
  </section>;
}
