import { TruckOutlined, ApartmentOutlined, CalendarOutlined, SafetyCertificateOutlined, UserOutlined, DollarOutlined, CheckCircleFilled, InfoCircleOutlined, ExportOutlined, FileTextOutlined } from "@ant-design/icons";
import "./shipping-tab.css";
import { useEffect, useRef, useState, type ReactNode } from "react";
import { Alert, Button, Form, Input, Select, Timeline, Collapse, Tag, Skeleton } from "antd";
import dayjs from "dayjs";
import { crossBorderRequest } from "../../../providers/crossBorderTransport";

type Service = { id: number; name: string; eta_min_days?: number; eta_max_days?: number };
type Option = Service & { route_id: number; route_name: string };
type Audit = { id: number; action: string; actor?: string; at: string; after: {
  note?: string; version: number; service_name?: string; route_name?: string; customer_account_id?: number; proposal?: { service_name: string; route_name: string };
} };
type Selection = {
  service: Service; status: string; version: number; selected_at: string; confirmed_at?: string;
  confirmed_by?: string; reason?: string; route_id: number; route_name?: string; customer_account_id?: number; proposal?: Option; history: Audit[];
};
type Charge = { voucher_id: number; voucher_code: string; weight: number; rate_id: number; fee: number; method?: string };
type Response = { charges?: Charge[]; selection: Selection | null; can_update: boolean; options: Option[] };
const statuses: Record<string, string> = {
  requested: "Chờ xác nhận", confirmed: "Đã chọn", change_requested: "Chờ khách đồng ý", cancelled: "Đã hủy",
};
const actions: Record<string, string> = {
  cross_border_requested: "Khách chọn dịch vụ",
  cross_border_confirmed: "Lựa chọn có hiệu lực (lịch sử)",
  cross_border_change_proposed: "Nhân viên đề xuất phương án thay thế",
  cross_border_change_accepted: "Khách đồng ý phương án thay thế",
};

export function CrossBorderOrderCard({ orderId, children }: { orderId: string; children?: ReactNode }) {
  const path = `orders/${encodeURIComponent(orderId)}/cross-border`;
  const [data, setData] = useState<Response>();
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [proposing, setProposing] = useState(false);
  const lock = useRef(false);
  const load = (signal?: AbortSignal) => crossBorderRequest<Response>(path, "GET", undefined, signal);
  useEffect(() => {
    const controller = new AbortController();
    void crossBorderRequest<Response>(path, "GET", undefined, controller.signal).then(setData)
      .catch((reason) => { if (!controller.signal.aborted) setError(reason.message); });
    return () => controller.abort();
  }, [path]);

  if (!data?.selection) {
    return <div className="cross-border-shipping">{error ? <Alert type="error" showIcon message={error} action={<Button onClick={() => {
      setError(""); void load().then(setData).catch((reason) => setError(reason.message));
    }}>Tải lại dịch vụ</Button>} /> : !data ? <Skeleton active paragraph={{ rows: 3 }} /> : null}{children}</div>;
  }
  const selection = data.selection;
  const save = async (action: "confirm" | "propose", fields = {}) => {
    if (lock.current) return;
    lock.current = true; setBusy(true); setError("");
    try {
      setData(await crossBorderRequest<Response>(path, "PATCH", { ...fields, action, version: selection.version }));
      setProposing(false);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Không thể lưu dịch vụ.");
    } finally {
      lock.current = false; setBusy(false);
    }
  };
  const alternatives = data.options.filter((option) => option.id !== selection.service.id || option.route_id !== selection.route_id);
  const summary = [
    { icon: <ApartmentOutlined />, label: "Dịch vụ khách chọn", value: selection.service.name },
    { icon: <ApartmentOutlined />, label: "Tuyến", value: selection.route_name || `#${selection.route_id}` },
    { icon: <CalendarOutlined />, label: "Thời gian dự kiến", value: selection.service.eta_min_days != null ? `${selection.service.eta_min_days}–${selection.service.eta_max_days} ngày` : "Chưa có ETA", note: "Kể từ khi xuất lô" },
    { icon: <SafetyCertificateOutlined />, label: "Trạng thái", value: <Tag color={selection.status === "confirmed" ? "success" : "default"}>{statuses[selection.status]}</Tag> },
    { icon: <UserOutlined />, label: "Lựa chọn", value: selection.history.some((entry) => entry.after.customer_account_id) ? "Khách hàng lựa chọn" : "Theo lịch sử lựa chọn", note: dayjs(selection.selected_at).format("DD/MM/YYYY HH:mm") },
    { icon: <DollarOutlined />, label: "Chính sách cước", value: "Lũy tiến theo cân tính phí" },
  ];
  return <div className="cross-border-shipping"><section className="shipping-overview">
    <header className="shipping-banner">
      <div className="shipping-banner__icon"><TruckOutlined /></div>
      <div className="shipping-banner__heading"><h3>Dịch vụ vận chuyển Trung Quốc → Việt Nam</h3><p>Thông tin dịch vụ vận chuyển đã chọn cho đơn hàng này</p></div>
      <svg className="shipping-banner__route" viewBox="0 0 310 120" aria-hidden="true"><ellipse cx="155" cy="116" rx="150" ry="105" fill="#2a81dc" /><path d="M45 64 Q120 0 188 59 T275 43" fill="none" stroke="#b5d6ff" strokeWidth="2" strokeDasharray="5 5" /><circle cx="45" cy="64" r="7" fill="#dbeaff" /><circle cx="275" cy="43" r="7" fill="#dbeaff" /></svg>
      <Tag color={selection.status === "confirmed" ? "success" : "default"} icon={<CheckCircleFilled />}>{statuses[selection.status]}</Tag>
    </header>
    <div className="shipping-overview__body">
      <div className="shipping-summary">{summary.map((item) => <div className="shipping-summary__item" key={item.label}><span className="shipping-summary__icon">{item.icon}</span><div><small>{item.label}</small><strong>{item.value}</strong>{item.note && <em>{item.note}</em>}</div></div>)}</div>
      <div className="shipping-price-note"><InfoCircleOutlined /><div className="shipping-price-note__content">
        {data.charges?.length ? data.charges.map((charge) => <p key={`${charge.voucher_id}-${charge.rate_id}`}><strong>{Number(charge.fee).toLocaleString("vi-VN")} đ</strong> · {charge.weight} kg · Bảng giá #{charge.rate_id} · {charge.method || "Theo snapshot phiếu"} · <a href={`/payment-vouchers?search=${encodeURIComponent(charge.voucher_code)}`}>{charge.voucher_code}</a></p>) : <p><strong>Cước chưa chốt.</strong> Cước được xác định theo cân hợp lệ và bảng giá dịch vụ đã chọn.</p>}
      </div>
      {data.can_update && selection.status !== "cancelled" && alternatives.length > 0 && <Button type="link" icon={<ExportOutlined />} disabled={busy} onClick={() => setProposing(!proposing)}>Xử lý ngoại lệ dịch vụ</Button>}
      </div>
    {selection.reason && <p>{selection.reason}</p>}
    {selection.proposal && <p>Đề xuất: {selection.proposal.name} · {selection.proposal.route_name}</p>}
    {error && <Alert type="error" showIcon message={error} action={<Button size="small" onClick={() => {
      setError(""); void load().then(setData).catch((reason) => setError(reason.message));
    }}>Tải lại</Button>} />}
    {proposing && <Form layout="vertical" disabled={busy} onFinish={(values: { option: string; reason: string }) => {
      const [service_id, route_id] = values.option.split(":").map(Number);
      void save("propose", { service_id, route_id, reason: values.reason });
    }}>
      <Form.Item label="Dịch vụ và tuyến thay thế" name="option" rules={[{ required: true }]}>
        <Select options={alternatives.map((option) => ({ value: `${option.id}:${option.route_id}`, label: `${option.name} · ${option.route_name}` }))} />
      </Form.Item>
      <Form.Item label="Lý do gửi khách" name="reason" rules={[{ required: true, whitespace: true }]}>
        <Input.TextArea maxLength={1000} showCount />
      </Form.Item>
      <Button htmlType="submit" loading={busy}>Gửi đề xuất để khách xác nhận</Button>
    </Form>}
    </div></section>
    {children}
    <Collapse className="shipping-history" expandIconPlacement="end" items={[{ key: "history", label: <><FileTextOutlined /> Lịch sử lựa chọn</>, children: <Timeline items={selection.history.map((entry) => ({
      key: entry.id,
      content: <>{actions[entry.action] || entry.action} · phiên bản {entry.after.version} · {entry.actor || "Khách hàng"} · {dayjs(entry.at).format("DD/MM/YYYY HH:mm")}
        {entry.after.service_name && <div>{entry.after.service_name} · {entry.after.route_name}</div>}
        {entry.after.proposal && <div>Đề xuất: {entry.after.proposal.service_name} · {entry.after.proposal.route_name}</div>}
        {entry.after.note && <div>{entry.after.note}</div>}</>,
    }))} /> }]} />
  </div>;
}
