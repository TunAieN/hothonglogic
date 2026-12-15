import { useRef, useState } from "react";
import { Alert, Form, Input, Modal } from "antd";
import { client, getGraphqlAuthHeaders, syncGraphqlAuthToken } from "../../providers/graphqlClient";
import { lookupError } from "../lookups/lookupApi";
import type { BatchViewModel } from "./types";

type MoveFields = { destination_code: string; order_code: string; reason: string };
const moveGroup = `
  mutation MoveConsignmentGroup($from_batch_id: ID!, $destination_code: String!, $order_code: String!, $reason: String!) {
    moveConsignmentBatchGroup(from_batch_id: $from_batch_id, destination_code: $destination_code, order_code: $order_code, reason: $reason) {
      id
      batch_code
    }
  }
`;

export function MoveConsignmentGroupModal({ source, onCancel, onMoved }: {
  source: BatchViewModel;
  onCancel: () => void;
  onMoved: (batchCode: string) => void;
}) {
  const [form] = Form.useForm<MoveFields>();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const active = useRef(false);

  const submit = async (values: MoveFields) => {
    if (active.current) return;
    active.current = true;
    setBusy(true);
    setError("");
    try {
      syncGraphqlAuthToken();
      const result = await client.request<{ moveConsignmentBatchGroup: { batch_code: string } }>(moveGroup, {
        from_batch_id: source.id,
        destination_code: values.destination_code.trim(),
        order_code: values.order_code.trim(),
        reason: values.reason.trim(),
      }, getGraphqlAuthHeaders());
      onMoved(result.moveConsignmentBatchGroup.batch_code);
    } catch (failure) {
      setError(lookupError(failure));
    } finally {
      active.current = false;
      setBusy(false);
    }
  };

  return <Modal open title={`Chuyển nhóm kiện từ lô ${source.batchCode}`} okText="Chuyển toàn bộ kiện" cancelText="Hủy"
    confirmLoading={busy} closable={!busy} keyboard={!busy} mask={{ closable: false }}
    cancelButtonProps={{ disabled: busy }} onCancel={() => { if (!busy) onCancel(); }} onOk={() => form.submit()}>
    <p>Toàn bộ kiện của đơn sẽ được chuyển sang lô chờ xuất cùng kho và cùng tuyến. Cần rà soát lại lô trước khi xuất.</p>
    {error && <Alert type="error" showIcon title={error} />}
    <Form form={form} layout="vertical" disabled={busy} onFinish={submit}>
      <Form.Item name="order_code" label="Mã đơn ký gửi" rules={[{ required: true, whitespace: true, message: "Nhập mã đơn ký gửi." }]}>
        <Input maxLength={100} />
      </Form.Item>
      <Form.Item name="destination_code" label="Mã lô đích" rules={[{ required: true, whitespace: true, message: "Nhập mã lô đích." }]}>
        <Input maxLength={100} />
      </Form.Item>
      <Form.Item name="reason" label="Lý do chuyển" rules={[{ required: true, whitespace: true, min: 10, message: "Nhập lý do chuyển tối thiểu 10 ký tự." }]}>
        <Input.TextArea maxLength={500} rows={3} />
      </Form.Item>
    </Form>
  </Modal>;
}
