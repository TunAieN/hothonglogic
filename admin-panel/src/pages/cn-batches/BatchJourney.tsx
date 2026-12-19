import { useEffect, useRef, useState } from "react";
import { Alert, Button, DatePicker, Form, Input, Modal, Select, Spin, Tag, Upload, message } from "antd";
import { CheckOutlined, ClockCircleOutlined, DownloadOutlined, FileTextOutlined, InboxOutlined, PaperClipOutlined, TruckOutlined } from "@ant-design/icons";
import type { UploadFile } from "antd";
import dayjs from "dayjs";
import utc from "dayjs/plugin/utc";
import timezone from "dayjs/plugin/timezone";
import { BACKEND_API_URL, getGraphqlAuthHeaders } from "../../providers/graphqlClient";
import { crossBorderRequest } from "../../providers/crossBorderTransport";
import type { BatchViewModel } from "./types";
import { journeySteps } from "./journeySteps";
import "./batch-journey.css";

dayjs.extend(utc);
dayjs.extend(timezone);

const VIETNAM_ZONE = "Asia/Ho_Chi_Minh";
const TIME_FORMAT = "DD/MM/YYYY HH:mm:ss";
const fromVietnamTime = (value: dayjs.Dayjs) =>
  dayjs.tz(value.format("YYYY-MM-DD HH:mm:ss"), VIETNAM_ZONE).toISOString();

export const JOURNEY_LABELS: Record<string, string> = {
  departed: "Đã xuất kho Trung Quốc",
  export_customs_processing: "Đang làm thủ tục xuất khẩu",
  export_customs_cleared: "Đã thông quan xuất khẩu",
  international_in_transit: "Đang vận chuyển quốc tế",
  import_customs_processing: "Đang thông quan nhập khẩu",
  import_customs_cleared: "Đã thông quan nhập khẩu",
  vn_warehouse_in_transit: "Đang về kho Việt Nam",
  arrived_vn: "Đã đến kho Việt Nam",
  customs_held: "Hàng đang bị giữ",
  customs_missing_documents: "Thiếu hồ sơ thông quan",
  customs_awaiting_partner: "Chờ đối tác bổ sung chứng từ",
  customs_partial: "Lô chưa thông quan toàn bộ",
  customs_documents_added: "Đã bổ sung hồ sơ thông quan",
};
const SOURCES = [
  { value: "partner_notification", label: "Thông báo từ đối tác vận chuyển" },
  { value: "partner_tracking", label: "Tra cứu hệ thống đối tác" },
  { value: "customs_document", label: "Chứng từ hoặc thông báo hải quan" },
  { value: "other", label: "Nguồn khác có ghi chú giải thích" },
];
export const formatJourneyTime = (value?: string | null) =>
  value ? dayjs.utc(value).tz(VIETNAM_ZONE).format(TIME_FORMAT) : "Chưa ghi nhận";
const sourceName = (value: string) => SOURCES.find(s => s.value === value)?.label ?? value;
export type JourneyEvent = {
  id: number | string; status: string; occurred_at: string | null; recorded_at: string | null;
  effective_at?: string; time_source?: "event" | "recorded"; actor?: string; kind: string;
  source: string; location?: string; note?: string;
  customs: { id: number; direction: string; reference?: string; procedure_provider?: string }[];
  documents: { id: number; name: string; mime: string; size: number }[];
};
export type Journey = { choices: {status: string; mode: "advance" | "history" | "exception" | "documents"}[]; can_record_return: boolean; status: string; journey_status?: string | null; legacy: boolean; tax_confirmation_required: boolean; next_status?: string | null; can_receive: boolean; events: JourneyEvent[] };
export function JourneyBadge({ status }: { status?: string | null }) {
  if (!status || !JOURNEY_LABELS[status]) return null;
  return <Tag color={status.includes("processing") ? "orange" : status.includes("cleared") ? "green" : "blue"}>{JOURNEY_LABELS[status]}</Tag>;
}
export function useJourney(id: string, allowed: boolean) {
  const [data, setData] = useState<Journey>();
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(false);
  const [revision, setRevision] = useState(0);
  useEffect(() => {
    if (!allowed) return;
    const abort = new AbortController();
    setLoading(true);
    void crossBorderRequest<Journey>(`cn-batches/${encodeURIComponent(id)}/journey`, "GET", undefined, abort.signal)
      .then(result => { if (!abort.signal.aborted) { setData(result); setError(""); } })
      .catch(e => { if (!abort.signal.aborted) setError(e instanceof Error ? e.message : "Không tải được hành trình."); })
      .finally(() => { if (!abort.signal.aborted) setLoading(false); });
    return () => abort.abort();
  }, [id, allowed, revision]);
  return { data, error, loading, reload: () => setRevision(value => value + 1) };
}
const milestoneIcons = {
  departed: <InboxOutlined />,
  international_in_transit: <TruckOutlined />,
  import_customs_processing: <FileTextOutlined />,
  import_customs_cleared: <FileTextOutlined />,
  arrived_vn: <InboxOutlined />,
};

export function JourneyStepper({ batch, data }: { batch: BatchViewModel; data?: Journey }) {
  return <section className="cn-detail-journey" aria-label="Tiến trình vận chuyển">
    <ol className="cn-journey-steps">{journeySteps(batch, data).map(step =>
      <li key={step.key} className={step.selected ? "is-current" : step.completed ? "is-done" : undefined} aria-current={step.selected ? "step" : undefined}>
        <span className="cn-journey-dot" aria-hidden="true">{step.completed ? <CheckOutlined /> : milestoneIcons[step.key]}</span>
        <strong>{JOURNEY_LABELS[step.key]}</strong>
        {step.status !== step.key && <small className="cn-detail-returning">{JOURNEY_LABELS[step.status]}</small>}
        <small>{formatJourneyTime(step.time)}</small>
        {step.recordedTime && <small>Giờ hệ thống ghi nhận</small>}
      </li>
    )}</ol>
  </section>;
}

async function download(batchId: string, document: JourneyEvent["documents"][number]) {
  try {
    const response = await fetch(`${BACKEND_API_URL}/api/cn-batches/${batchId}/journey/documents/${document.id}`, { headers: { ...getGraphqlAuthHeaders(), Accept: document.mime } });
    if (!response.ok) throw new Error("Không thể truy cập chứng từ hoặc bạn không có quyền.");
    const url = URL.createObjectURL(await response.blob());
    const a = window.document.createElement("a"); a.href = url; a.download = document.name; a.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  } catch (e) { message.error(e instanceof Error ? e.message : "Không tải được chứng từ."); }
}
export function Documents({ batchId, event }: { batchId: string; event: JourneyEvent }) {
  return event.documents.length ? <div className="cn-journey-documents"><strong><PaperClipOutlined /> Chứng từ ({event.documents.length})</strong>
    {event.documents.map(d => <Button key={d.id} type="link" icon={<DownloadOutlined />} onClick={() => void download(batchId, d)}>{d.name} ({Math.ceil(d.size / 1024)} KB)</Button>)}
  </div> : <span>Chứng từ: Chưa được cung cấp hoặc bạn chưa được cấp quyền xem.</span>;
}
export function JourneyTimeline({ batch, data }: { batch: BatchViewModel; data?: Journey }) {
  return <section className="cn-journey-section"><h3>Lịch sử hành trình vận chuyển</h3>
    {!data?.events.length ? <p className="cn-detail-missing">Chưa có sự kiện vận chuyển.</p> : <ol className="cn-journey-timeline">{data.events.map(e => <li key={e.id}>
      <article><h4>{JOURNEY_LABELS[e.status] ?? e.status} <Tag color={e.id === data.events[0].id ? "blue" : "default"}>{e.kind === "staff" ? "Nhân viên ghi nhận" : e.kind === "business" ? "Nghiệp vụ kho" : "Sự kiện đối tác"}</Tag></h4>
        <div className="cn-journey-event-grid"><div>Thời gian sự kiện: {e.time_source === "recorded" ? "Chưa được cung cấp" : formatJourneyTime(e.occurred_at)}
          {e.recorded_at && <p>Thời gian ghi nhận: {formatJourneyTime(e.recorded_at)}</p>}
          <p>Người cập nhật: {e.actor ?? "Hệ thống / chưa ghi nhận"}</p><p>Địa điểm: {e.location || "Chưa được cung cấp"}</p></div>
          <div>Nguồn: {sourceName(e.source)}<p>Ghi chú: {e.note || "Không có"}</p></div>
          <Documents batchId={batch.id} event={e} /></div>
      </article></li>)}</ol>}
  </section>;
}
export function CustomsTab({ batch, data }: { batch: BatchViewModel; data?: Journey }) {
  return <div className="cn-customs-grid">{["export", "import"].map(direction => {
    const entries = data?.events.flatMap(e => e.customs.filter(c => c.direction === direction).map(c => ({ c, e }))) ?? [];
    const processing = data?.events.some(e => e.status === `${direction}_customs_processing`);
    return <section className="cn-journey-section" key={direction}>
      <h4>{direction === "export" ? "Xuất khẩu · Trung Quốc" : "Nhập khẩu · Việt Nam"}</h4>
      <Tag color={entries.length ? "green" : processing ? "orange" : "default"}>{entries.length ? "Đã thông quan" : processing ? "Đang làm thủ tục" : "Chưa ghi nhận thông quan"}</Tag>
      {entries.length ? entries.map(({ c, e }) => <div key={c.id} className="cn-customs-record"><dl>
        <dt>Mã tham chiếu / số tờ khai</dt><dd>{c.reference || "Chưa được cung cấp"}</dd>
        <dt>{direction === "export" ? "Địa điểm thông quan" : "Cửa khẩu"}</dt><dd>{e.location || "Chưa được cung cấp"}</dd>
        {e.time_source === "recorded"
          ? <><dt>Thời gian ghi nhận kết quả</dt><dd>{formatJourneyTime(e.recorded_at)} · Chưa có giờ thông quan thực tế</dd></>
          : <><dt>Thời gian thông quan</dt><dd>{formatJourneyTime(e.occurred_at)}</dd></>}
        <dt>{direction === "export" ? "Đối tác phụ trách" : "Đơn vị thực hiện"}</dt><dd>{direction === "export" ? batch.crossBorder?.partner || batch.carrierName || "Chưa được cung cấp" : c.procedure_provider || "Chưa được cung cấp"}</dd>
        <dt>Nguồn thông tin</dt><dd>{sourceName(e.source)}</dd><dt>Người xác nhận</dt><dd>{e.actor || "Chưa ghi nhận"}</dd>
        <dt>Ghi chú</dt><dd>{e.note || "Không có"}</dd></dl><Documents batchId={batch.id} event={e} /></div>) : <p className="cn-detail-missing">{processing ? "Chờ kết quả thông quan." : "Chưa có hồ sơ thông quan."}</p>}
    </section>;
  })}</div>;
}
export function JourneyLoading({ loading, error, reload }: { loading: boolean; error: string; reload: () => void }) {
  return <>{loading && <Spin size="small" />}{error && <Alert type="error" showIcon title={error} action={<Button onClick={reload}>Tải lại hành trình</Button>} />}</>;
}

type Fields = {
  status: string; occurred_at: dayjs.Dayjs; returning_at?: dayjs.Dayjs; source: string;
  location?: string; note?: string; reference?: string; procedure_provider?: string; customs_record_id?: number;
};
export function JourneyConfirmModal({ batch, data, actor, onCancel, onSuccess }: {
  batch: BatchViewModel; data: Journey; actor: string; onCancel: () => void; onSuccess: () => void;
}) {
  const [form] = Form.useForm<Fields>();
  const [files, setFiles] = useState<UploadFile[]>([]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [openedAt] = useState(() => dayjs().tz(VIETNAM_ZONE));
  const pending = useRef<{ fingerprint: string; key: string } | undefined>(undefined);
  const lock = useRef(false);
  const status = Form.useWatch("status", form);
  const recordId = Form.useWatch("customs_record_id", form);
  const mode = data.choices.find(choice => choice.status === status)?.mode;
  const records = data.events.flatMap(event => event.customs);
  const record = records.find(row => row.id === recordId);
  const customs = status?.endsWith("_cleared") || mode === "documents";
  const returning = status === "import_customs_cleared" && mode === "advance" && data.can_record_return;
  const submit = async () => {
    if (lock.current) return;
    const fields = await form.validateFields().catch(() => null);
    if (!fields || lock.current) return;
    lock.current = true;
    setBusy(true);
    setError("");
    try {
      const payload = {
        expected_status: data.journey_status ?? "", next_status: fields.status, source: fields.source,
        occurred_at: fromVietnamTime(fields.occurred_at),
        location: fields.location?.trim() || "", note: fields.note?.trim() || "",
        ...(customs ? { reference: record?.reference ? "" : fields.reference?.trim() || "",
          procedure_provider: record?.procedure_provider ? "" : fields.procedure_provider?.trim() || "" } : {}),
        ...(mode === "documents" && record ? { customs_record_id: String(record.id) } : {}),
        ...(returning && fields.returning_at ? { return_occurred_at: fromVietnamTime(fields.returning_at) } : {}),
      };
      const fingerprint = JSON.stringify([payload, files.map(file => file.uid)]);
      if (pending.current?.fingerprint !== fingerprint) pending.current = { fingerprint, key: crypto.randomUUID() };
      const body = new FormData();
      Object.entries({ ...payload, request_key: pending.current.key }).forEach(([key, value]) => body.append(key, value));
      if (customs) files.forEach(file => { if (file.originFileObj) body.append("documents[]", file.originFileObj); });
      const response = await fetch(BACKEND_API_URL + "/api/cn-batches/" + batch.id + "/journey", {
        method: "POST", headers: { Accept: "application/json", ...getGraphqlAuthHeaders() }, body,
      });
      const result = await response.json();
      if (!response.ok) throw new Error(Object.values(result.errors ?? {}).flat().join(" ") || result.message || "Không thể cập nhật hành trình.");
      message.success("Đã ghi nhận cập nhật hành trình."); onSuccess();
    } catch (reason) { setError(reason instanceof Error ? reason.message : "Không thể cập nhật hành trình."); }
    finally { lock.current = false; setBusy(false); }
  };
  return <Modal open centered width={650} rootClassName="cn-batch-workspace cn-journey-confirm"
    title={<><strong>Cập nhật hành trình</strong><small>{batch.batchCode}{batch.crossBorder?.partner && " · " + batch.crossBorder.partner}</small></>}
    mask={{ closable: !busy }} closable={!busy} keyboard={!busy} onCancel={() => { if (!busy) onCancel(); }}
    footer={<><Button disabled={busy} onClick={onCancel}>Hủy bỏ</Button><Button type="primary" icon={<CheckOutlined />} loading={busy} onClick={() => void submit()}>Lưu cập nhật</Button></>}>
    {error && <Alert type="error" showIcon title={error} />}
    <Form form={form} layout="vertical" disabled={busy} initialValues={{ occurred_at: openedAt }} onValuesChange={changed => {
      if ("status" in changed) {
        setFiles([]);
        form.resetFields(["reference", "procedure_provider", "customs_record_id", "returning_at"]);
      }
    }}>
      <div className="cn-detail-journey-facts">
        <span>{batch.crossBorder?.route || batch.routeName || "Chưa cập nhật tuyến"} · {batch.totalPackages} kiện · {batch.totalWeight.toLocaleString("vi-VN")} kg</span>
        {actor && <span>Người ghi nhận · {actor}</span>}
        <span>{batch.originWarehouseName} → {batch.receivingWarehouseName || "Chưa cập nhật kho đến"}</span>
      </div>
      <dl className="cn-detail-journey-transition"><div><dt>Trạng thái hiện tại</dt><dd>{JOURNEY_LABELS[data.journey_status ?? "departed"]}</dd></div></dl>
      <Form.Item name="status" label="Thông tin mới từ đối tác" rules={[{ required: true, message: "Cần chọn thông tin cập nhật." }]}>
        <Select options={data.choices.map(choice => ({ value: choice.status, label: (choice.mode === "history" ? "Bổ sung mốc · " : "") + JOURNEY_LABELS[choice.status] }))} />
      </Form.Item>
      <div className="cn-confirm-grid">
        <Form.Item name="occurred_at" label="Thời gian sự kiện thực tế" extra="Giờ Việt Nam (UTC+7)."
          rules={[{ required: true, message: "Vui lòng nhập thời gian thực tế." }]}>
          <DatePicker showTime format={TIME_FORMAT} style={{ width: "100%" }} />
        </Form.Item>
        <Form.Item name="source" label="Nguồn thông tin" rules={[{ required: true, message: "Cần chọn nguồn thông tin." }]}>
          <Select options={status === "import_customs_cleared" ? SOURCES.filter(source => source.value !== "other") : SOURCES} />
        </Form.Item>
      </div>
      {returning && <Form.Item name="returning_at" label="Giờ bắt đầu về kho Việt Nam" extra="Chỉ điền khi đối tác đã xác nhận mốc này. Dùng giờ Việt Nam (UTC+7)." preserve={false}>
        <DatePicker showTime format={TIME_FORMAT} style={{ width: "100%" }} />
      </Form.Item>}
      {mode === "documents" && <Form.Item name="customs_record_id" label="Hồ sơ thông quan" rules={[{ required: true }]}>
        <Select options={records.map(item => ({ value: item.id, label: (item.direction === "import" ? "Nhập khẩu Việt Nam" : "Xuất khẩu Trung Quốc") + (item.reference ? " · " + item.reference : "") }))} />
      </Form.Item>}
      {(customs || mode === "exception") && <Form.Item name="note" label={mode === "documents" ? "Ghi chú bổ sung" : "Căn cứ xác nhận / lý do"}><Input.TextArea maxLength={4000} rows={2} /></Form.Item>}
      <details className="cn-detail-journey-extra">
        <summary>Địa điểm, ghi chú và chứng từ</summary>
        <Form.Item label={customs ? "Địa điểm thông quan / cửa khẩu" : "Địa điểm"} name="location"><Input maxLength={255} /></Form.Item>
        {!customs && mode !== "exception" && <Form.Item label="Ghi chú" name="note"><Input.TextArea maxLength={4000} rows={2} /></Form.Item>}
        {customs && <>
          {record?.reference ? <p>Mã tham chiếu hiện có · {record.reference}</p> : <Form.Item label="Số tờ khai / mã tham chiếu" name="reference"><Input maxLength={150} /></Form.Item>}
          {record?.procedure_provider ? <p>Đơn vị thực hiện · {record.procedure_provider}</p> : <Form.Item label="Đơn vị thực hiện thủ tục" name="procedure_provider"><Input maxLength={255} /></Form.Item>}
          <Form.Item label="Chứng từ" extra="PDF, JPG, JPEG, PNG · tối đa 5 file, 10 MB/file.">
            <Upload fileList={files} accept=".pdf,.jpg,.jpeg,.png" maxCount={5} beforeUpload={file => {
              if (!/\.(pdf|jpe?g|png)$/i.test(file.name) || file.size > 10 * 1024 * 1024) { message.error("Chỉ nhận PDF/ảnh tối đa 10 MB."); return Upload.LIST_IGNORE; }
              return false;
            }} onChange={({ fileList }) => setFiles(fileList)}><Button icon={<PaperClipOutlined />}>Đính kèm chứng từ</Button></Upload>
          </Form.Item>
        </>}
      </details>
      {status === "import_customs_cleared" && <Alert type="info" showIcon title="Thuế nhập khẩu được xác nhận riêng tại tab Thông quan & thuế." />}
    </Form>
  </Modal>;
}
export { ClockCircleOutlined };
