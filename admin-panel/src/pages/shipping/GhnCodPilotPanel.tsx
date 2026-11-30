import { useEffect, useRef, useState } from "react";
import { Alert, Button, Card, Checkbox, Collapse, Space, Tag, Timeline } from "antd";
import { client, syncGraphqlAuthToken } from "../../providers/graphqlClient";
import { shippingErrorMessage } from "./api";

type Event = { status: string; time?: string };
type Pilot = {
  id: string; account_id: string; status: string; due_vnd: number; quoted_fee_vnd?: number;
  items: { title: string; quantity: number }[];
  assessment: { tier?: string; tier_limit_vnd: number; exposure_vnd: number; available_vnd: number; max_cod_vnd: number; cod_vnd: number; prepayment_vnd: number };
  parcel?: { weight: number; length: number; width: number; height: number; to_name: string; to_address: string; to_ward_name: string; to_district_name: string; to_province_name: string };
  journey: Event[]; simulation: Event[];
  carrier?: { order_code: string; carrier_status?: string; created_at?: string; expected_delivery_at?: string; create_fee_vnd?: number; soc_fee_vnd?: number; timeline: Event[] };
};

const fields = `id account_id status due_vnd quoted_fee_vnd items { title quantity }
  assessment { tier tier_limit_vnd exposure_vnd available_vnd max_cod_vnd cod_vnd prepayment_vnd }
  journey { status time } simulation { status time }
  parcel { weight length width height to_name to_address to_ward_name to_district_name to_province_name }
  carrier { order_code carrier_status created_at expected_delivery_at create_fee_vnd soc_fee_vnd timeline { status time } }`;
const labels: Record<string, string> = {
  requested: "Chờ duyệt", approved: "Đã duyệt COD thử", prepared: "Đã chuẩn bị nhiệm vụ", carrier_created: "Đã có vận đơn Staging",
  received: "Admin tiếp nhận", purchased: "Xác nhận mua hộ và mô phỏng đặt cọc", cn_warehouse: "Về kho Trung Quốc",
  in_transit_to_vn: "Đang chuyển về Việt Nam", vn_inspected: "Đã kiểm hàng tại kho Việt Nam", voucher_preview: "Chuẩn bị phiếu thử",
  ready_to_pick: "Chờ lấy hàng", picked: "Đã lấy hàng", transporting: "Đang vận chuyển", delivering: "Đang giao", delivered: "Đã giao",
};
const money = (amount?: number | null) => amount == null ? "Chưa có" : `${amount.toLocaleString("vi-VN")} đ`;
const date = (value?: string) => value ? new Date(value).toLocaleString("vi-VN") : "Chưa có";

function PilotTimeline({ title, events }: { title: string; events: Event[] }) {
  return <section><h4>{title}</h4>{events.length
    ? <Timeline items={events.map((event) => ({ content: `${labels[event.status] ?? event.status} · ${date(event.time)}` }))} />
    : <p>Chưa có cập nhật.</p>}</section>;
}

export function GhnCodPilotPanel() {
  const [records, setRecords] = useState<Pilot[]>([]);
  const [version, setVersion] = useState(0);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState("");
  const [confirmed, setConfirmed] = useState<string | null>(null);
  const pending = useRef(false);
  useEffect(() => {
    let active = true;
    syncGraphqlAuthToken();
    void client.request<{ ghnCodPilotRecords: Pilot[] }>(`{ ghnCodPilotRecords { ${fields} } }`)
      .then((data) => { if (active) setRecords(data.ghnCodPilotRecords); })
      .catch((failure) => { if (active) setError(shippingErrorMessage(failure)); });
    return () => { active = false; };
  }, [version]);

  const manage = async (id: string, action: string) => {
    if (pending.current) return;
    pending.current = true;
    setBusy(action);
    setError("");
    try {
      syncGraphqlAuthToken();
      const data = await client.request<{ manageGhnCodPilot: Pilot }>(
        `mutation Pilot($id: ID!, $action: String!, $confirmed: Boolean!) {
          manageGhnCodPilot(id: $id, action: $action, confirmed: $confirmed) { ${fields} }
        }`, { id, action, confirmed: confirmed === id });
      setRecords((current) => current.map((record) => record.id === id ? data.manageGhnCodPilot : record));
    } catch (failure) {
      setError(shippingErrorMessage(failure));
    } finally {
      setConfirmed(null);
      setBusy("");
      pending.current = false;
    }
  };

  return <Card title="Hồ sơ pilot cũ (nội bộ)" extra={<Button disabled={!!busy} onClick={() => { setError(""); setVersion((value) => value + 1); }}>Làm mới</Button>}>
    <Space orientation="vertical" style={{ width: "100%" }}>
      <Alert type="warning" showIcon title="GHN STAGING — KIỂM THỬ GIAO HÀNG, KHÔNG PHẢI ĐƠN GIAO THỰC TẾ" />
      {error && <Alert type="error" showIcon title={error} />}
      {!records.length && <p>Chưa có yêu cầu COD pilot.</p>}
      <Collapse items={records.map((record) => {
        const { assessment, parcel, carrier } = record;
        const action = (key: string, label: string, needsConfirmation = false) =>
          <Button loading={busy === key} disabled={!!busy || (needsConfirmation && confirmed !== record.id)}
            type={key === "create" ? "primary" : "default"} onClick={() => void manage(record.id, key)}>{label}</Button>;
        return { key: record.id, label: <Space wrap>{record.id}<Tag>{labels[record.status]}</Tag></Space>, children:
          <Space orientation="vertical" style={{ width: "100%" }}>
            <div>Tài khoản #{record.account_id} · Hạng {assessment.tier ?? "chưa xác định"}</div>
            <div>Hạn mức nội bộ {money(assessment.tier_limit_vnd)} · Đang giữ {money(assessment.exposure_vnd)} · Còn {money(assessment.available_vnd)} · Tối đa trong Staging {money(assessment.max_cod_vnd)}</div>
            <div>Giá trị tham khảo {money(record.due_vnd)} · COD thử {money(assessment.cod_vnd)} · Trả trước mô phỏng {money(assessment.prepayment_vnd)}</div>
            <ul>{record.items.map((item, index) => <li key={index}>{item.title} × {item.quantity}</li>)}</ul>
            <PilotTimeline title="Mô phỏng mua hộ và kho" events={record.journey} />
            {record.status === "requested" && (record.journey.length < 6 ? action("journey", "Ghi bước mô phỏng tiếp theo") : <>
              {assessment.prepayment_vnd > 0 && <Checkbox checked={confirmed === record.id} onChange={(event) => setConfirmed(event.target.checked ? record.id : null)}>Xác nhận mô phỏng phần trả trước</Checkbox>}
              {action("approve", "Duyệt COD thử", assessment.prepayment_vnd > 0)}
            </>)}
            {record.status === "approved" && action("prepare", "Chuẩn bị nhiệm vụ giao hàng thử")}
            {parcel && <>
              <div>Người nhận thử đã duyệt {parcel.to_name} · {[parcel.to_address, parcel.to_ward_name, parcel.to_district_name, parcel.to_province_name].join(", ")}</div>
              <div>Kiện thử {parcel.weight} g · {parcel.length} × {parcel.width} × {parcel.height} cm</div>
            </>}
            {record.status === "prepared" && action("quote", "Báo giá GHN Staging")}
            {record.quoted_fee_vnd != null && <div>Báo giá {money(record.quoted_fee_vnd)}</div>}
            {record.status === "prepared" && record.quoted_fee_vnd != null && <>
              <Checkbox checked={confirmed === record.id} onChange={(event) => setConfirmed(event.target.checked ? record.id : null)}>Tôi xác nhận gửi vận đơn thử đến GHN Staging</Checkbox>
              {action("create", "Tạo vận đơn GHN Staging", true)}
            </>}
            {carrier && <>
              <div>GHN Staging <strong>{carrier.order_code}</strong> · {labels[carrier.carrier_status ?? ""] ?? carrier.carrier_status}</div>
              <div>Ngày tạo {date(carrier.created_at)} · Dự kiến giao {date(carrier.expected_delivery_at)}</div>
              <div>Cước lúc tạo {money(carrier.create_fee_vnd)} · Cước GHN SOC {money(carrier.soc_fee_vnd)}</div>
              <Space wrap>{action("sync", "Đồng bộ GHN")}{record.simulation.length < 4 && action("simulate", "Mô phỏng bước giao tiếp theo")}</Space>
              <PilotTimeline title="Cập nhật từ GHN Staging" events={carrier.timeline} />
              <PilotTimeline title="Mô phỏng giao hàng" events={record.simulation} />
            </>}
          </Space>,
        };
      })} />
    </Space>
  </Card>;
}
