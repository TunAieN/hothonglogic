import { ghnStatusLabel } from "../../shared/ghn";
import { useCallback, useEffect, useState } from "react";
import { Alert, Button, Card, Form, Input, InputNumber, Modal, Space, Table, Tag } from "antd";
import { client, syncGraphqlAuthToken } from "../../providers/graphqlClient";
import { Can } from "../../shared/auth/Can";
import { getPaymentErrorMessage } from "./api";

type Batch = {
  id: string;
  statement_reference: string;
  period_from: string;
  period_to: string;
  expected_vnd: number;
  received_vnd?: number;
  bank_reference?: string;
  statement_evidence: string;
  bank_evidence?: string;
  reviewed_by?: string;
  review_reason?: string;
  status: string;
  lines?: { dispatch_id: string; gross_vnd: number; fee_vnd: number; adjustment_vnd: number; adjustment_reason?: string; net_vnd: number; payment_transaction_id?: string }[];
};
type Dispatch = { id: string; order_code: string; carrier_status?: string; carrier_cod_state?: string; cod_vnd: number; settlement_status?: string };
type Hold = { id: string; voucher_code: string; approved_vnd: number; shipping_task_id?: string };
type Overview = { enabled: boolean; can_post_payments: boolean; batches: Batch[]; dispatches: Dispatch[]; held: Hold[] };
type Action = { type: "statement" } | { type: "bank" | "approve"; batch: Batch };

const labels: Record<string, string> = {
  pending: "Chờ thu",
  collected: "Đã thu · chờ GHN chuyển", transferred: "GHN báo đã chuyển",
  awaiting_bank: "Chờ chứng từ ngân hàng", awaiting_review: "Đã ghi tiền về · chờ duyệt",
  disputed: "Có chênh lệch", reconciled: "Đối soát QA cũ · chưa tất toán", settled: "Đã tất toán QA",
};
const label = (value?: string) => value ? labels[value] ?? "Chưa cập nhật" : "—";
const money = (value?: number) => value == null ? "—" : `${value.toLocaleString("vi-VN")} đ`;

export function GhnCodQaPanel() {
  const [data, setData] = useState<Overview>();
  const [action, setAction] = useState<Action | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [form] = Form.useForm();
  const load = useCallback(async () => {
    syncGraphqlAuthToken();
    try {
      const { ghnCodQaReconciliation } = await client.request<{ ghnCodQaReconciliation: Overview }>(`{
        ghnCodQaReconciliation {
          enabled can_post_payments
          batches { id statement_reference period_from period_to expected_vnd received_vnd bank_reference status statement_evidence
            bank_evidence reviewed_by review_reason lines { dispatch_id gross_vnd fee_vnd adjustment_vnd adjustment_reason net_vnd payment_transaction_id } }
          dispatches { id order_code carrier_status carrier_cod_state cod_vnd settlement_status }
          held { id voucher_code approved_vnd shipping_task_id }
        }
      }`);
      setData(ghnCodQaReconciliation);
    } catch (failure) { setError(getPaymentErrorMessage(failure)); }
  }, []);
  useEffect(() => { void load(); }, [load]);

  const save = async (values: Record<string, unknown>) => {
    if (!action || busy) return;
    setBusy(true);
    setError("");
    try {
      syncGraphqlAuthToken();
      if (action.type === "statement") {
        const { lines, ...input } = values;
        let entries: unknown;
        try { entries = JSON.parse(String(lines)); }
        catch { throw new Error("Chi tiết bảng kê phải là JSON hợp lệ."); }
        if (!Array.isArray(entries)) throw new Error("Chi tiết bảng kê phải là mảng vận đơn.");
        await client.request("mutation ($input: GhnCodQaStatementInput!) { recordGhnCodQaStatement(input: $input) { id } }",
          { input: { ...input, lines: entries } });
      } else if (action.type === "bank") {
        await client.request("mutation ($id: ID!, $input: GhnCodQaBankInput!) { recordGhnCodQaBank(id: $id, input: $input) { id } }",
          { id: action.batch.id, input: values });
      } else {
        await client.request("mutation ($id: ID!, $reason: String!) { approveGhnCodQaSettlement(id: $id, reason: $reason) { id } }",
          { id: action.batch.id, reason: values.reason });
      }
      setAction(null);
      await load();
    } catch (failure) { setError(getPaymentErrorMessage(failure)); }
    finally { setBusy(false); }
  };

  if (!data?.enabled) return error ? <Alert type="error" title={error} /> : null;
  const open = (next: Action) => { form.resetFields(); setError(""); setAction(next); };
  const required = [{ required: true }];

  return <Card title="Đối soát GHN COD · QA" style={{ marginBlock: 16 }}
    extra={<Can permission="payments.confirm"><Button onClick={() => open({ type: "statement" })}>Nhập bảng kê</Button></Can>}>
    <Space orientation="vertical" style={{ width: "100%" }}>
      <Alert type="warning" showIcon title="Chỉ dùng trên MySQL QA. Phê duyệt ghi thanh toán thử vào phiếu và giải phóng hạn mức trong cùng giao dịch." />
      {!data.can_post_payments && <Alert type="info" title="Tất toán chưa được bật trên môi trường kiểm thử." />}
      {error && !action && <Alert type="error" title={error} />}
      <Table<Batch> rowKey="id" size="small" dataSource={data.batches} scroll={{ x: 850 }} pagination={{ pageSize: 8 }}
        expandable={{ expandedRowRender: (batch) => <div>
          <p>Chứng từ GHN {batch.statement_evidence} · Ngân hàng {batch.bank_evidence ?? "chưa có"}</p>
          {batch.reviewed_by && <p>Người duyệt #{batch.reviewed_by} · {batch.review_reason}</p>}
          <ul>{batch.lines?.map((line) => <li key={line.dispatch_id}>
            #{line.dispatch_id} · COD {money(line.gross_vnd)} · Phí {money(line.fee_vnd)} · Điều chỉnh {money(line.adjustment_vnd)}
            {line.adjustment_reason ? ` (${line.adjustment_reason})` : ""} · Thực nhận {money(line.net_vnd)}
            {line.payment_transaction_id && ` · Giao dịch QA #${line.payment_transaction_id}`}
          </li>)}</ul>
        </div> }} columns={[
        { title: "Bảng kê", dataIndex: "statement_reference" },
        { title: "Kỳ", render: (_, row) => `${row.period_from} – ${row.period_to}` },
        { title: "Thực nhận dự kiến", dataIndex: "expected_vnd", render: money },
        { title: "Ngân hàng ghi nhận", dataIndex: "received_vnd", render: money },
        { title: "Chênh lệch", render: (_, row) => row.received_vnd == null ? "—" : money(row.received_vnd - row.expected_vnd) },
        { title: "Trạng thái", dataIndex: "status",
          filters: ["disputed", "awaiting_bank", "awaiting_review", "settled", "reconciled"].map((value) => ({ text: label(value), value })),
          onFilter: (value, row) => row.status === value,
          render: (value) => <Tag color={value === "disputed" ? "red" : value === "settled" ? "green" : "gold"}>{label(value)}</Tag> },
        { title: "Thao tác", render: (_, row) => <Can permission="payments.confirm"><Space>
          {!["reconciled", "settled"].includes(row.status) && <Button size="small" onClick={() => open({ type: "bank", batch: row })}>Ghi tiền về</Button>}
          {row.status === "awaiting_review" && <Button size="small" type="primary" disabled={!data.can_post_payments}
            onClick={() => open({ type: "approve", batch: row })}>Duyệt và tất toán</Button>}
        </Space></Can> },
      ]} />
      <Table<Dispatch> rowKey="id" size="small" dataSource={data.dispatches} pagination={{ pageSize: 8 }} columns={[
        { title: "mã đối soát", dataIndex: "id" },
        { title: "Vận đơn", dataIndex: "order_code" },
        { title: "Giao nhận", dataIndex: "carrier_status", render: (value?: string) => ghnStatusLabel(value) ?? "—" },
        { title: "Thu hộ", render: (_, row) => row.carrier_cod_state ? label(row.carrier_cod_state) : "Chưa thu" },
        { title: "COD", dataIndex: "cod_vnd", render: money },
        { title: "Đối soát", dataIndex: "settlement_status", render: label },
      ]} />
      <Table<Hold> title={() => "Phiếu đang giữ hạn mức COD"} rowKey="id" size="small" dataSource={data.held} pagination={{ pageSize: 8 }} columns={[
        { title: "Phiếu", dataIndex: "voucher_code" },
        { title: "Đang giữ", dataIndex: "approved_vnd", render: money },
        { title: "Nhiệm vụ", render: (_, row) => row.shipping_task_id ? `#${row.shipping_task_id}` : "Chưa tạo nhiệm vụ" },
      ]} />
    </Space>
    <Modal open={!!action} title={action?.type === "statement" ? "Nhập bảng kê GHN QA" : action?.type === "bank" ? "Ghi chứng từ ngân hàng QA" : "Duyệt đối soát QA"}
      onCancel={() => { if (!busy) setAction(null); }} onOk={() => form.submit()} confirmLoading={busy} okText="Xác nhận">
      {error && <Alert type="error" title={error} />}
      <Form form={form} layout="vertical" onFinish={save} disabled={busy} preserve={false}>
        {action?.type === "statement" && <>
          <Form.Item name="shop_id" label="Mã cửa hàng" rules={required}><InputNumber min={1} precision={0} /></Form.Item>
          <Form.Item name="statement_reference" label="Mã bảng kê" rules={required}><Input maxLength={100} /></Form.Item>
          <Form.Item name="period_from" label="Từ ngày" rules={required}><Input type="date" /></Form.Item>
          <Form.Item name="period_to" label="Đến ngày" rules={required}><Input type="date" /></Form.Item>
          <Form.Item name="statement_evidence" label="Mã tham chiếu chứng từ GHN" rules={required}><Input maxLength={250} /></Form.Item>
          <Form.Item name="lines" label="Dòng vận đơn (JSON)" rules={required} extra="Dùng mã đối soát từ bảng vận đơn. Điều chỉnh khác 0 cần ghi adjustment_reason.">
            <Input.TextArea rows={4} placeholder={'[{"dispatch_id":1,"gross_vnd":120000,"fee_vnd":20000,"adjustment_vnd":0}]'} />
          </Form.Item>
        </>}
        {action?.type === "bank" && <>
          <Form.Item name="bank_reference" label="Mã giao dịch trên sao kê" rules={required} initialValue={action.batch.bank_reference}><Input maxLength={150} /></Form.Item>
          <Form.Item name="bank_evidence" label="Mã tham chiếu chứng từ ngân hàng" rules={required}><Input maxLength={250} /></Form.Item>
          <Form.Item name="bank_received_at" label="Thời điểm nhận (ISO 8601 có múi giờ)" rules={required}><Input placeholder="2026-11-29T14:00:00+07:00" /></Form.Item>
          <Form.Item name="received_vnd" label="Tiền thực nhận (đ)" rules={required}><InputNumber min={1} max={2_000_000_000} precision={0} /></Form.Item>
        </>}
        {action?.type === "approve" && <Form.Item name="reason" label="Căn cứ sau khi kiểm tra độc lập" rules={[{ required: true, min: 10 }]}>
          <Input.TextArea maxLength={500} rows={3} />
        </Form.Item>}
      </Form>
    </Modal>
  </Card>;
}
