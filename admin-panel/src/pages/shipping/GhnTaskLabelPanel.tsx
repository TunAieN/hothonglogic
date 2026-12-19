import { useEffect, useRef, useState } from "react";
import { Alert, Button, Card, Collapse, Descriptions, Modal, Skeleton, Space, Tag, Timeline } from "antd";
import { CarOutlined, PrinterOutlined, SyncOutlined } from "@ant-design/icons";
import { client, syncGraphqlAuthToken } from "../../providers/graphqlClient";
import { shippingErrorMessage } from "./api";
import { ghnStatusLabel } from "./helpers";
import { Link } from "react-router";

export type GhnDetailMetrics = {
  order_code?: string | null;
  carrier_status?: string | null;
  cod_vnd?: number | null;
  create_fee_vnd?: number | null;
  expected_delivery_at?: string | null;
};

type Label = GhnDetailMetrics & {
  enabled: boolean; attempted: boolean; order_code?: string; carrier_status?: string;
  created_at?: string; expected_delivery_at?: string; print_url?: string;
  fee_difference_vnd?: number;
  quoted_fee_vnd?: number; cod_vnd?: number; create_fee_vnd?: number; soc_fee_vnd?: number;
  district_id?: number; ward_code?: string; weight?: number; length?: number; width?: number; height?: number;
  timeline: { status: string; time?: string }[];
};

const fields = "enabled attempted order_code carrier_status created_at expected_delivery_at print_url quoted_fee_vnd fee_difference_vnd cod_vnd create_fee_vnd soc_fee_vnd district_id ward_code weight length width height timeline { status time }";
const money = (value?: number | null) => value == null ? "—" : `${value.toLocaleString("vi-VN")} đ`;
const date = (value?: string) => value ? new Date(value).toLocaleString("vi-VN") : "—";

export function GhnTaskLabelPanel({ taskId, canSend, management = false, onMetrics, onSynced }: {
  taskId: string; canSend: boolean; management?: boolean; onMetrics?: (data: GhnDetailMetrics) => void; onSynced?: () => void;
}) {
  const [data, setData] = useState<Label>();
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const pending = useRef(false);
  useEffect(() => {
    let active = true;
    syncGraphqlAuthToken();
    void client.request<{ ghnTaskStagingLabel: Label }>(
      `query TaskLabel($id: ID!) { ghnTaskStagingLabel(task_id: $id) { ${fields} } }`, { id: taskId },
    ).then((result) => { if (active) setData(result.ghnTaskStagingLabel); })
      .catch((failure) => { if (active) setError(shippingErrorMessage(failure)); });
    return () => { active = false; };
  }, [taskId]);
  useEffect(() => { if (data) onMetrics?.(data); }, [data, onMetrics]);

  const run = async (action: "quote" | "create" | "sync" | "print", companyPaysDifference = false) => {
    if (pending.current) return;
    pending.current = true;
    setBusy(true);
    setError("");
    try {
      syncGraphqlAuthToken();
      const recovery = action === "quote" || action === "create";
      if (recovery && !management) return;
      const operation = recovery ? "recoverLegacyDispatchLabel" : "manageGhnTaskStagingLabel";
      const result = await client.request<Record<string, Label>>(
        `mutation ManageTaskLabel($id: ID!, $action: String!, $confirmed: Boolean!, $companyPays: Boolean!) {
          ${operation}(task_id: $id, action: $action, confirmed: $confirmed, company_pays_difference: $companyPays) { ${fields} }
        }`, { id: taskId, action, confirmed: action === "create", companyPays: companyPaysDifference },
      );
      setData(result[operation]);
      if (action === "sync") onSynced?.();
    } catch (failure) {
      setError(shippingErrorMessage(failure));
    } finally {
      pending.current = false;
      setBusy(false);
    }
  };

  if (data && !data.enabled && !data.order_code) return null;
  return <Card className="shipping-panel shipping-ghn-detail" title={<><CarOutlined />Vận đơn GHN</>} extra={<Tag color="blue">GHN thử nghiệm</Tag>}>
      {error && <Alert type="error" showIcon title={error} />}
      {!data && !error && <Skeleton active title={false} paragraph={{ rows: 2 }} />}
      <div className="shipping-ghn-detail__body">
      {data && (data.quoted_fee_vnd != null || data.order_code) ? <Descriptions size="small" column={{ xs: 1, sm: 2, xl: 3 }} items={[
        { key: "destination", label: "Mã địa bàn giao hàng", children: data.district_id && data.ward_code ? `${data.district_id} / ${data.ward_code}` : "—" },
        { key: "code", label: "Mã GHN thử nghiệm", children: data.order_code || "Chưa cấp mã" },
        { key: "cod", label: "COD của vận đơn", children: money(data.cod_vnd) },
        { key: "fee", label: "Báo giá", children: money(data.quoted_fee_vnd) },
        { key: "socFee", label: "Cước đối soát GHN", children: money(data.soc_fee_vnd) },
        { key: "status", label: "Trạng thái GHN", children: ghnStatusLabel(data.carrier_status) || "—" },
        { key: "creationFee", label: "Cước lúc tạo", children: money(data.create_fee_vnd) },
        { key: "created", label: "Thời điểm tạo", children: date(data.created_at) },
        { key: "expected", label: "Dự kiến giao", children: date(data.expected_delivery_at) },
        { key: "parcel", label: "Thông số kiện", children: data.weight != null && data.length != null && data.width != null && data.height != null ? `${data.weight} g · ${data.length} × ${data.width} × ${data.height} cm` : "—" },
      ]} /> : data && <span>Chưa có mã vận đơn GHN</span>}
      {canSend && data?.enabled && <Space orientation={data.order_code ? "vertical" : "horizontal"} wrap={!data.order_code} className="shipping-ghn-detail__actions">
        {data.order_code
          ? <>
            <Button block type="primary" icon={<SyncOutlined />} loading={busy} onClick={() => void run("sync")}>Đồng bộ hành trình</Button>
            <Button block icon={<PrinterOutlined />} loading={busy} onClick={() => void run("print")}>Lấy nhãn in GHN</Button>
            {data.print_url && <Button href={data.print_url} target="_blank" rel="noopener noreferrer">Mở nhãn in A5</Button>}
          </>
          : management ? <>
            <Button loading={busy} onClick={() => void run("quote")}>Báo giá theo địa chỉ đã chốt</Button>
            <Button type="primary" loading={busy} disabled={data.quoted_fee_vnd == null} onClick={() => Modal.confirm({
              title: "Xác nhận tạo nhãn GHN thử nghiệm",
              content: `GHN thử nghiệm sẽ nhận địa chỉ đã chốt và COD ${money(data.cod_vnd)}.${(data.fee_difference_vnd ?? 0) > 0 ? ` Doanh nghiệp chịu chênh lệch ${money(data.fee_difference_vnd)}. Nếu khách chịu phần chênh lệch, hãy quay lại xử lý phiếu trước.` : ""}`,
              okText: (data.fee_difference_vnd ?? 0) > 0 ? "Chấp nhận chênh lệch và gửi" : "Gửi đến GHN thử nghiệm",
              cancelText: "Quay lại", onOk: () => run("create", (data.fee_difference_vnd ?? 0) > 0),
            })}>{data.attempted ? "Đối chiếu yêu cầu thử nghiệm" : "Tạo vận đơn GHN thử nghiệm"}</Button>
          </> : <Link to={`/shipping/create?task=${taskId}`}>Mở quản lý vận đơn GHN</Link>}
      </Space>}
      </div>
      {!!data?.timeline.length && <Collapse ghost size="small" items={[{ key: "tracking", label: "Lịch sử vận đơn GHN", children: <Timeline items={data.timeline.map((event) => ({
        content: `${ghnStatusLabel(event.status)}${event.time ? " · " + new Date(event.time).toLocaleString("vi-VN") : ""}`,
      }))} /> }]} />}
  </Card>;
}
