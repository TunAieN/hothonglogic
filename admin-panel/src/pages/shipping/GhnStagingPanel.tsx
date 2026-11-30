import { useEffect, useRef, useState } from "react";
import { Alert, Button, Card, Descriptions, Input, InputNumber, Space, Tag, Timeline } from "antd";
import { client, syncGraphqlAuthToken } from "../../providers/graphqlClient";
import { shippingErrorMessage } from "./api";
import { GhnTaskLabelPanel, type GhnDetailMetrics } from "./GhnTaskLabelPanel";

type StagingView = {
  enabled: boolean;
  state?: string | null;
  shop_id?: string | null;
  order_code?: string | null;
  client_order_code?: string | null;
  carrier_status?: string | null;
  carrier_cod_state?: string | null;
  reconciliation_state?: string | null;
  cod_vnd?: number | null;
  shipping_fee_vnd?: number | null;
  create_fee_vnd?: number | null;
  soc_fee_vnd?: number | null;
  actual_weight_g?: number | null;
  chargeable_weight_g?: number | null;
  payment_type_id?: number | null;
  demo_state?: string | null;
  demo_next: string[];
  demo_received_vnd?: number | null;
  demo_settlement?: Record<string, number> | null;
  events: Array<{ id: string; source: string; status: string; internal_status?: string | null; time?: string | null }>;
};

const fields = "enabled state shop_id order_code client_order_code carrier_status carrier_cod_state reconciliation_state cod_vnd shipping_fee_vnd create_fee_vnd soc_fee_vnd actual_weight_g chargeable_weight_g payment_type_id demo_state demo_next demo_received_vnd demo_settlement { expected_cod_vnd collected_cod_vnd shipping_fee_vnd deduction_vnd expected_net_vnd received_vnd variance_vnd } events { id source status internal_status time }";
const labels: Record<string, string> = {
  ready: "Chờ chuẩn bị", prepared: "Đã chuẩn bị", handed_over: "Đã bàn giao", in_transit: "Đang vận chuyển",
  out_for_delivery: "Đang giao", delivered: "Giao thành công", delivery_failed: "Giao thất bại", refused: "Khách từ chối",
  returning: "Đang hoàn hàng", returned: "Đã hoàn hàng", received_back: "Kho đã nhận và kiểm hàng hoàn",
  cod_collected: "Đã thu hộ", settlement_pending: "Chờ đối soát", settled: "Đã đối soát", completed: "Hoàn tất",
  sending: "Đang gửi", uncertain: "Chờ kiểm tra kết quả", retryable: "Chưa gửi đến GHN", created: "Đã tạo vận đơn", released: "Đã giải phóng kiện",
  pending: "Chờ thu", collected: "Đã thu", transferred: "GHN báo đã chuyển COD",
  awaiting_collection: "Chờ hãng thu hộ", awaiting_carrier_transfer: "Chờ hãng chuyển tiền", awaiting_bank_reconciliation: "Chờ đối chiếu tiền về",
  awaiting_bank: "Chờ chứng từ ngân hàng", awaiting_review: "Đã ghi tiền về · chờ duyệt", disputed: "Chênh lệch cần xử lý", reconciled: "Đã đối soát QA",
  ready_to_pick: "Chờ GHN lấy hàng", picked: "GHN đã lấy hàng", delivering: "GHN đang giao", cancel: "Đã hủy",
  picking: "GHN đang lấy hàng", transporting: "Đang vận chuyển", sorting: "Đang phân loại", delivery_fail: "Giao thất bại",
  waiting_to_return: "Chờ hoàn hàng",
};
const name = (value?: string | null) => value ? labels[value] ?? value : "—";
const money = (value?: number | null) => value == null ? "—" : `${value.toLocaleString("vi-VN")} đ`;
const grams = (value?: number | null) => value == null ? "—" : `${value.toLocaleString("vi-VN")} g`;
const settlementLabels = {
  expected_cod_vnd: "COD dự kiến", collected_cod_vnd: "COD đã thu", shipping_fee_vnd: "Cước hãng",
  deduction_vnd: "Phí khấu trừ", expected_net_vnd: "Dự kiến nhận", received_vnd: "Đã đối soát", variance_vnd: "Chênh lệch",
};

export function GhnStagingPanel({ taskId, canUpdate, canSimulate, canReceiveReturn, onMetrics }: {
  taskId: string; canUpdate: boolean; canSimulate: boolean; canReceiveReturn: boolean; onMetrics?: (data: GhnDetailMetrics) => void;
}) {
  const [data, setData] = useState<StagingView>();
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState("");
  const [evidence, setEvidence] = useState("");
  const [received, setReceived] = useState<number | null>(null);
  const [deduction, setDeduction] = useState<number | null>(0);
  const lock = useRef(false);

  useEffect(() => {
    let active = true;
    syncGraphqlAuthToken();
    void client.request<{ ghnStagingDispatch: StagingView }>(
      `query StagingDispatch($taskId: ID!) { ghnStagingDispatch(task_id: $taskId) { ${fields} } }`, { taskId },
    ).then((result) => { if (active) setData(result.ghnStagingDispatch); })
      .catch((failure) => { if (active) setError(shippingErrorMessage(failure)); });
    return () => { active = false; };
  }, [taskId]);
  useEffect(() => { if (data?.enabled) onMetrics?.(data); }, [data, onMetrics]);

  const run = async (operation: string, argumentsText = "", variables: Record<string, unknown> = {}) => {
    if (lock.current) return;
    lock.current = true;
    setBusy(true);
    setError("");
    setNotice("");
    const options = operation === "simulateGhnStagingDispatch" ? ", $step: String!, $received: Int, $deduction: Int"
      : operation === "receiveGhnStagingReturn" ? ", $evidence: String!" : "";
    try {
      syncGraphqlAuthToken();
      const result = await client.request<Record<string, StagingView>>(
        `mutation StagingAction($taskId: ID!${options}) { ${operation}(task_id: $taskId${argumentsText}) { ${fields} } }`,
        { taskId, ...variables },
      );
      setData(result[operation]);
      setNotice("Đã cập nhật hồ sơ GHN Staging.");
    } catch (failure) {
      setError(shippingErrorMessage(failure));
    } finally {
      lock.current = false;
      setBusy(false);
    }
  };

  if (data && !data.enabled) return <GhnTaskLabelPanel taskId={taskId} canSend={canUpdate && canSimulate} onMetrics={onMetrics} />;
  return <Card className="shipping-panel shipping-ghn-detail" title="Vận đơn GHN" extra={<Tag color="blue">GHN Staging</Tag>}>
    {error && <Alert type="error" showIcon title={error} />}
    {notice && <Alert type="success" showIcon title={notice} />}
    {!data ? !error && <p>Đang tải hồ sơ GHN Staging…</p> : <>
      <Descriptions size="small" column={{ xs: 1, sm: 2, lg: 3 }} items={[
        { key: "carrier_order", label: "Mã vận đơn GHN", children: data.order_code || "Chưa cấp mã" },
        { key: "shop", label: "Shop", children: data.shop_id || "—" },
        { key: "request", label: "Mã yêu cầu", children: data.client_order_code || "—" },
        { key: "state", label: "Tạo vận đơn", children: name(data.state) },
        { key: "actual_status", label: "Giao nhận GHN Staging", children: name(data.carrier_status) },
        { key: "cod", label: "COD GHN Staging", children: `${money(data.cod_vnd)} · ${name(data.carrier_cod_state)}` },
        { key: "reconciliation", label: "Đối soát COD Staging",
          children: data.reconciliation_state === "settled" ? "Đã tất toán COD trên QA" : name(data.reconciliation_state) },
        { key: "feeCreate", label: "Cước lúc tạo", children: money(data.create_fee_vnd) },
        { key: "feeSoc", label: "Cước tra cứu SOC", children: money(data.soc_fee_vnd) },
        ...(data.create_fee_vnd == null && data.soc_fee_vnd == null && data.shipping_fee_vnd != null
          ? [{ key: "legacyFee", label: "Cước đã lưu", children: money(data.shipping_fee_vnd) }] : []),
        { key: "weight", label: "Trọng lượng thực", children: grams(data.actual_weight_g) },
        { key: "chargeable_weight", label: "Trọng lượng tính cước", children: grams(data.chargeable_weight_g) },
        { key: "fee_payer", label: "Bên chịu cước GHN", children: data.payment_type_id === 1 ? "Shop" : data.payment_type_id === 2 ? "Người nhận" : "—" },
      ]} />
      <Space wrap style={{ marginBlock: 12 }}>
        {canUpdate && data.state === "created" && <Button loading={busy} onClick={() => void run("syncGhnStagingDispatch")}>Đồng bộ trạng thái GHN</Button>}
        {canReceiveReturn && data.state === "created" && ["returned", "cancel"].includes(data.carrier_status ?? "") && <>
          <Input aria-label="Bằng chứng nhận và kiểm hàng hoàn" value={evidence} maxLength={500} onChange={(event) => setEvidence(event.target.value)} placeholder="Bằng chứng nhận và kiểm hàng hoàn" />
          <Button loading={busy} disabled={!evidence.trim()} onClick={() => void run("receiveGhnStagingReturn", ", evidence: $evidence", { evidence: evidence.trim() })}>Xác nhận nhận và kiểm hàng hoàn</Button>
        </>}
      </Space>
      {data.demo_state && data.state === "created" && <Card size="small" title={<><Tag color="purple">SIMULATED</Tag> Mô phỏng hành trình vận đơn</>}>
        <p>Trạng thái demo · {name(data.demo_state)}{data.demo_received_vnd != null && ` · Đã đối soát ${money(data.demo_received_vnd)}`}</p>
        {data.demo_settlement && <Descriptions size="small" column={{ xs: 1, sm: 2, lg: 3 }}
          items={Object.entries(settlementLabels).map(([key, label]) => ({ key, label, children: money(data.demo_settlement?.[key]) }))} />}
        {canSimulate && <Space wrap>
          {data.demo_next.includes("settled") && <>
            <InputNumber aria-label="Phí khấu trừ demo" min={0} max={50_000_000} precision={0} value={deduction} onChange={setDeduction} placeholder="Phí khấu trừ" />
            <InputNumber aria-label="Số tiền đối soát demo" min={0} max={50_000_000} precision={0} value={received} onChange={setReceived} placeholder="Tiền đối soát" />
          </>}
          {data.demo_next.map((step) => <Button key={step} loading={busy} disabled={step === "settled" && (received == null || deduction == null)}
            onClick={() => void run("simulateGhnStagingDispatch", ", step: $step, received_vnd: $received, deduction_vnd: $deduction", { step, received, deduction })}>{name(step)}</Button>)}
        </Space>}
      </Card>}
      {data.events.length > 0 && <Timeline style={{ marginTop: 20 }} items={data.events.map((event) => ({
        key: event.id, content: <>{event.source === "simulated" ? <Tag color="purple">SIMULATED</Tag> : <Tag color="blue">GHN Staging</Tag>} {name(event.status)}{event.time && ` · ${new Date(event.time).toLocaleString("vi-VN")}`}</>,
      }))} />}
    </>}
  </Card>;
}
