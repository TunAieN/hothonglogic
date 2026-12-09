import { useEffect, useRef, useState, type ReactNode } from "react";
import { Alert, Button, Card, DatePicker, Empty, Form, InputNumber, Modal, Select, Skeleton, Steps, Switch, Table, Tabs, Tag, Tooltip, message } from "antd";
import { BankOutlined, CheckCircleOutlined, CheckOutlined, HistoryOutlined, InfoCircleOutlined, PlayCircleOutlined, PlusOutlined, ReloadOutlined, SaveOutlined, SettingOutlined, SwapOutlined, ThunderboltOutlined } from "@ant-design/icons";
import { useGetIdentity } from "@refinedev/core";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import dayjs from "dayjs";
import type { Dayjs } from "dayjs";
import type { User } from "../../shared/types";
import { hasPermission } from "../../shared/auth/permissions";
import { fetchSyncState, rateSyncAction, rateDate, type RatePolicy, type ReferenceRate } from "./api";
import { previewRate } from "./preview";
import { policyWindowMessage } from "./availability";
import "./exchange-rates.css";

type PolicyForm = Omit<RatePolicy, "effective_from" | "effective_to"> & { effective_from: Dayjs | null; effective_to: Dayjs | null };
type Props = { appliedHistory: ReactNode; onCreateManual: () => void; onRefresh: () => void };
const money = (v: number | string) => Number(v).toLocaleString("vi-VN", { maximumFractionDigits: 4 });
const when = (v?: string | null) => v ? rateDate(v).format("DD/MM/YYYY HH:mm") : "Chưa ghi nhận";
const source = (v: string) => v === "vietcombank" ? "Vietcombank" : v === "exchange_rate_api" ? "ExchangeRate-API" : v;
const stale = (o?: ReferenceRate) => !!o && (rateDate(o.provider_updated_at).isBefore(dayjs().subtract(72, "hour")) || rateDate(o.provider_updated_at).isAfter(dayjs().add(5, "minute")));
const statuses: Record<string, string> = { valid: "Hợp lệ", stale: "Dữ liệu cũ", review: "Cần xem xét", failed: "Đồng bộ lỗi" };
const statusTag = (v: string) => <Tag color={v === "valid" ? "green" : v === "failed" ? "red" : "gold"}>{statuses[v] ?? v}</Tag>;
function settingsFrom(v: PolicyForm): RatePolicy { return { ...v, adjustment_value: v.adjustment_value ?? null, max_change_percent: v.max_change_percent ?? null, effective_from: v.effective_from?.toISOString() ?? null, effective_to: v.effective_to?.toISOString() ?? null }; }
function errorMessage(e: unknown) {
  const gql = e as { response?: { errors?: { message: string }[] } };
  return gql.response?.errors?.map((v) => v.message).join("; ") || (e instanceof Error ? e.message : "Không thực hiện được thao tác.");
}

export function SyncPanel({ appliedHistory, onCreateManual, onRefresh }: Props) {
  const [form] = Form.useForm<PolicyForm>();
  const draft = Form.useWatch([], form) as PolicyForm | undefined;
  const [toast, holder] = message.useMessage();
  const [modal, modalHolder] = Modal.useModal();
  const [dirty, setDirty] = useState(false);
  const dirtyRef = useRef(false), submitting = useRef(false);
  const formVersion = useRef<number | null>(null);
  const cache = useQueryClient();
  const { data: identity } = useGetIdentity<User>();
  const canEdit = hasPermission(identity, "exchange_rates.update");
  const state = useQuery({ queryKey: ["exchange-sync"], queryFn: fetchSyncState });
  const data = state.data;
  useEffect(() => {
    if (data && !dirtyRef.current) {
      formVersion.current = data.policy_version;
      const p: RatePolicy = JSON.parse(data.policy);
      form.setFieldsValue({ ...p, effective_from: p.effective_from ? dayjs(p.effective_from) : null, effective_to: p.effective_to ? dayjs(p.effective_to) : null });
    }
  }, [data, form]);
  const action = useMutation({
    mutationFn: ({ kind, vars }: { kind: Parameters<typeof rateSyncAction>[0]; vars?: Record<string, unknown> }) => rateSyncAction(kind, vars),
    onSuccess: async (next, request) => {
      if (request.kind === "save") { dirtyRef.current = false; setDirty(false); }
      cache.setQueryData(["exchange-sync"], next);
      await cache.invalidateQueries({ queryKey: ["exchange-rates"] });
      if (request.kind === "sync") {
        const run = next.runs[0];
        if (!run || run.status !== "valid") toast.warning(run?.error_reason || "Chưa có tham chiếu hợp lệ. Xem lịch sử đồng bộ.");
        else toast.success("Đã kiểm tra dữ liệu tham chiếu; dữ liệu có thể được dùng từ bộ nhớ đệm. Xem thời gian nhận trong lịch sử.");
      } else toast.success(request.kind === "save" ? "Đã lưu chính sách. Cần phê duyệt lại trước khi áp dụng." : request.kind === "apply" ? "Đã duyệt và áp dụng tỷ giá." : "Đã phê duyệt chính sách.");
    },
  });
  async function run(kind: Parameters<typeof rateSyncAction>[0], vars?: Record<string, unknown>) {
    if (!canEdit || submitting.current) return;
    submitting.current = true;
    try { await action.mutateAsync({ kind, vars }); } catch (e) { toast.error(errorMessage(e)); } finally { submitting.current = false; }
  }
  async function save(pause = false) {
    try {
      if (pause) {
        // Pausing uses the saved policy, never incomplete or unsaved form values.
        await run("save", { settings: JSON.stringify({ ...JSON.parse(data!.policy), auto_sync: false, auto_apply: false }), version: data?.policy_version });
        return;
      }
      const v = await form.validateFields();
      if (v.auto_apply && v.manual_approval) { form.setFields([{ name: "auto_apply", errors: ["Tắt duyệt từng lần trước khi lưu tự áp dụng"] }]); return; }
      const s = settingsFrom(v);
      await run("save", { settings: JSON.stringify(s), version: formVersion.current ?? data?.policy_version });
    } catch { /* Validation errors remain at their fields. */ }
  }
  if (state.error) return <Alert type="error" showIcon title="Không tải được dữ liệu tỷ giá" description={errorMessage(state.error)} action={<Button onClick={() => state.refetch()}>Thử lại</Button>} />;
  if (!data) return <Skeleton active paragraph={{ rows: 12 }} />;
  const policy: RatePolicy = JSON.parse(data.policy);
  const bank = data.observations.find((o) => o.provider === "vietcombank" && o.rate_type === "bank_sell");
  const selected = data.observations.find((o) => o.provider === (draft?.provider ?? policy.provider) && o.rate_type === (draft?.rate_type ?? policy.rate_type));
  const proposal = data.observations.find((o) => o.provider === policy.provider && o.rate_type === policy.rate_type);
  const currentRun = data.runs.find((r) => r.provider === policy.provider), bankRun = data.runs.find((r) => r.provider === "vietcombank");
  const linkedActive = data.observations.find((o) => o.exchange_rate_id === data.active?.id);
  const validReference = !!selected && selected.validation_status === "valid" && !stale(selected);
  const preview = validReference && draft ? previewRate(selected.reference_rate, draft) : null;
  const proposalValid = !!proposal && proposal.validation_status === "valid" && !stale(proposal) && proposal.suggested_customer_rate != null;
  const windowMessage = policyWindowMessage(policy);
  const applyBlockReason = !data.ready ? (data.message || 'Chưa sẵn sàng áp dụng tỷ giá.')
    : !canEdit ? 'Cần quyền quản lý tỷ giá để áp dụng.'
    : dirty ? 'Có thay đổi chưa lưu. Lưu và duyệt lại chính sách trước khi áp dụng.'
    : windowMessage || (!data.policy_approved_at ? 'Chính sách chưa được duyệt. Hãy duyệt chính sách đã lưu.'
    : !proposalValid ? 'Chưa có đề xuất hợp lệ, còn mới. Đồng bộ tỷ giá và kiểm tra dữ liệu nguồn.'
    : proposal?.exchange_rate_id ? 'Đề xuất này đã được áp dụng.'
    : proposal?.policy_version !== data.policy_version ? 'Đề xuất khác phiên bản chính sách. Tải lại dữ liệu.' : null);
  const canApply = !applyBlockReason;
  const disabled = !data.ready || !canEdit || action.isPending;
  const hasReference = !!proposal && proposal.validation_status === "valid" && !stale(proposal);
  const step = !hasReference ? 0 : policy.adjustment_value == null || !data.policy_approved_at ? 1 : !proposal?.exchange_rate_id ? 2 : 3;
  function confirmApply(o: ReferenceRate) {
    if (!canApply || action.isPending || o.id !== proposal?.id || !data?.policy_approved_at || o.suggested_customer_rate == null) return;
    const diff = data.active ? o.suggested_customer_rate - data.active.rate : null;
    modal.confirm({ title: "Duyệt và áp dụng tỷ giá?", icon: <SwapOutlined />, okText: "Xác nhận áp dụng", cancelText: "Hủy",
      content: <div className="fx-confirm"><p>Đang áp dụng: <strong>{data.active ? `${money(data.active.rate)} VND/CNY` : "Chưa có"}</strong></p><p>Sắp áp dụng: <strong>{money(o.suggested_customer_rate)} VND/CNY</strong></p><p>Thay đổi: {diff == null ? "—" : `${diff >= 0 ? "+" : ""}${money(diff)} VND/CNY`}</p><p>Hiệu lực: ngay khi backend xác nhận{policy.effective_to ? `, đến ${when(policy.effective_to)}` : ""}.</p><Alert type="warning" showIcon title="Chỉ áp dụng cho đơn chưa chốt tỷ giá. Đơn và chứng từ đã chốt giữ nguyên." /></div>, onOk: () => run("apply", { id: o.id, version: data.policy_version }) });
  }
  function approvePolicy() { modal.confirm({ title: "Phê duyệt chính sách đã lưu?", okText: "Duyệt chính sách", cancelText: "Hủy", content: <p>Phiên bản {data?.policy_version}. {policy.auto_apply ? "Các lần đồng bộ hợp lệ sau có thể tự thay đổi giá khách theo chính sách này." : "Giá khách chỉ thay đổi sau bước duyệt và áp dụng tỷ giá."}</p>, onOk: () => run("approvePolicy", { version: data?.policy_version }) }); }
  return <>{holder}{modalHolder}
    <header className="fx-header"><div><h1>Quản lý tỷ giá CNY/VND</h1><p>Theo dõi tỷ giá tham chiếu, cấu hình chính sách điều chỉnh và phê duyệt tỷ giá áp dụng cho khách hàng.</p></div><Button icon={<ReloadOutlined />} onClick={() => { state.refetch(); onRefresh(); }}>Tải lại</Button></header>
    <Alert className="fx-info" showIcon type="info" title="Tỷ giá API chỉ là nguồn tham chiếu. Tỷ giá khách hàng chỉ thay đổi sau khi đáp ứng chính sách áp dụng." />
    {!data.ready && <Alert showIcon type="warning" title={data.message} />}
    <Steps className="fx-steps" size="small" current={step} items={[
      { title: "Đồng bộ dữ liệu", status: ["failed", "review"].includes(currentRun?.status ?? "") ? "error" : hasReference ? "finish" : "process" },
      { title: "Thiết lập chính sách", status: data.policy_approved_at ? "finish" : step === 1 ? "process" : "wait" },
      { title: "Duyệt đề xuất", status: proposal?.approved_at ? "finish" : step === 2 ? "process" : "wait" },
      { title: "Áp dụng tỷ giá", status: proposal?.exchange_rate_id ? "finish" : "wait" },
    ]} />
    <div className="fx-overview">
      <Card className="fx-metric fx-metric-active"><span className="fx-metric-icon"><SwapOutlined /></span><div className="fx-metric-content"><div className="fx-metric-label">Tỷ giá đang áp dụng{data.active ? <Tag color="green">Đang áp dụng</Tag> : <Tag>Chưa có</Tag>}</div><strong>{data.active ? `1 CNY = ${money(data.active.rate)} VND` : "Chưa có tỷ giá hiệu lực"}</strong><p>Áp dụng cho đơn mới chưa chốt tỷ giá.</p><small>Hiệu lực: {when(data.active?.effective_from)}<br />{linkedActive ? `Cơ sở: ${source(linkedActive.provider)}` : "Cơ sở: bản ghi tỷ giá trong hệ thống"}{data.active?.creator?.name ? ` · ${data.active.creator.name}` : ""}</small></div></Card>
      <Card className="fx-metric"><span className="fx-metric-icon bank"><BankOutlined /></span><div className="fx-metric-content"><div className="fx-metric-label">Tỷ giá Vietcombank mới nhất<Tooltip title="Giá ngân hàng bán CNY, chưa phải giá Việt Trung thu khách."><InfoCircleOutlined /></Tooltip>{bankRun?.status === "failed" ? statusTag("failed") : bank ? statusTag(stale(bank) ? "stale" : bank.validation_status) : <Tag>Chưa có</Tag>}</div><strong>{bank ? `1 CNY = ${money(bank.reference_rate)} VND` : "Chưa nhận dữ liệu"}</strong><p>Ngân hàng cập nhật: {when(bank?.provider_updated_at)}</p><small>Hệ thống nhận: {when(bank?.fetched_at)}{bankRun?.error_reason && <span className="fx-inline-error">{bankRun.error_reason}</span>}</small></div></Card>
      <Card className="fx-metric fx-metric-proposal"><span className="fx-metric-icon proposal"><ThunderboltOutlined /></span><div className="fx-metric-content"><div className="fx-metric-label">Tỷ giá đề xuất<Tag color="gold">{proposal?.exchange_rate_id ? "Đã áp dụng" : !proposalValid ? "Chưa đủ cấu hình" : !data.policy_approved_at ? "Chờ duyệt chính sách" : "Chờ duyệt áp dụng"}</Tag></div><strong>{proposalValid ? `1 CNY = ${money(proposal.suggested_customer_rate!)} VND` : "Chưa có tỷ giá đề xuất"}</strong><p>{proposalValid ? `Điều chỉnh ${policy.adjustment_value! >= 0 ? "+" : ""}${money(policy.adjustment_value!)} ${policy.adjustment_mode === "percent" ? "%" : "VND/CNY"}` : "Cần dữ liệu hợp lệ và mức điều chỉnh đã lưu."}</p><small>Chính sách phiên bản {data.policy_version}. {data.policy_approved_at ? `Đã duyệt ${when(data.policy_approved_at)}` : "Chưa được phê duyệt."}</small></div></Card>
    </div>
    <div className="fx-workspace">
      <Card className="fx-policy" title={<><SettingOutlined /> Chính sách điều chỉnh</>} extra={<Tag>{dirty ? "Có thay đổi chưa lưu" : `Phiên bản ${data.policy_version}`}</Tag>}>
        <Form form={form} layout="vertical" disabled={disabled} onValuesChange={() => { dirtyRef.current = true; setDirty(true); }}>
          <div className="fx-form-grid">
            <Form.Item name="provider" label="Nguồn tham chiếu" rules={[{ required: true, message: "Chọn nguồn tham chiếu" }]}><Select options={[{ value: "vietcombank", label: "Vietcombank · Giá bán CNY" }, { value: "exchange_rate_api", label: "ExchangeRate-API · Thị trường" }]} onChange={(v) => form.setFieldValue("rate_type", v === "vietcombank" ? "bank_sell" : "market_reference")} /></Form.Item>
            <Form.Item name="rate_type" label="Loại tỷ giá" rules={[{ required: true }]}><Select options={(draft?.provider ?? policy.provider) === "vietcombank" ? [{ value: "bank_sell", label: "Giá bán ngân hàng" }] : [{ value: "market_reference", label: "Tham chiếu thị trường" }]} /></Form.Item>
            <Form.Item name="adjustment_mode" label="Cách điều chỉnh" rules={[{ required: true }]}><Select options={[{ value: "fixed", label: "Cộng VND/CNY" }, { value: "percent", label: "Điều chỉnh theo %" }]} /></Form.Item>
          </div>
          <div className="fx-form-grid four">
            <Form.Item name="adjustment_value" label="Mức điều chỉnh" extra={draft?.adjustment_mode === "percent" ? "Ví dụ: 2 = cộng 2%" : "Ví dụ: 50 = cộng 50 VND/CNY"} rules={[{ required: true, message: "Nhập mức điều chỉnh; nhập 0 nếu không cộng thêm" }, { type: "number", min: -10000, max: 10000, message: "Nhập từ -10.000 đến 10.000" }, { validator: (_, v) => v == null || !selected || previewRate(selected.reference_rate, { ...draft, adjustment_value: v }) ? Promise.resolve() : Promise.reject(new Error("Giá sau làm tròn phải lớn hơn 0 và dưới 1.000.000 VND")) }]}><InputNumber controls={false} precision={4} placeholder="Nhập mức" suffix={draft?.adjustment_mode === "percent" ? "%" : "VND"} /></Form.Item>
            <Form.Item name="rounding_step" label="Bước làm tròn" rules={[{ required: true }]}><Select options={[1, 5, 10, 50, 100].map((v) => ({ value: v, label: `${v} VND` }))} /></Form.Item>
            <Form.Item name="rounding_mode" label="Quy tắc làm tròn" rules={[{ required: true }]}><Select options={[{ value: "half_up", label: "Gần nhất" }, { value: "ceil", label: "Lên" }, { value: "floor", label: "Xuống" }]} /></Form.Item>
            <Form.Item name="max_change_percent" label="Ngưỡng biến động" tooltip="Biến động vượt ngưỡng sẽ giữ giá và yêu cầu xem xét theo chính sách." dependencies={["auto_apply"]} rules={[{ type: "number", min: 0.01, max: 100, message: "Nhập từ 0,01 đến 100%" }, { validator: (_, v) => !form.getFieldValue("auto_apply") || v != null ? Promise.resolve() : Promise.reject(new Error("Cần ngưỡng khi tự áp dụng")) }]}><InputNumber controls={false} min={0.01} max={100} placeholder="Chưa cấu hình" suffix="%" /></Form.Item>
          </div>
          <div className="fx-switches">
            <div><Form.Item name="auto_sync" valuePropName="checked" noStyle><Switch aria-label="Tự động đồng bộ dữ liệu API" /></Form.Item><div><b>Tự động đồng bộ</b><small>Chỉ cập nhật dữ liệu tham chiếu.</small></div></div>
            <div><Form.Item name="manual_approval" valuePropName="checked" noStyle><Switch aria-label="Yêu cầu duyệt từng lần áp dụng" /></Form.Item><div><b>Duyệt từng lần áp dụng</b><small>Admin duyệt giá trước khi kích hoạt.</small></div></div>
            <div><Form.Item name="auto_apply" valuePropName="checked" noStyle><Switch aria-label="Tự áp dụng sau khi duyệt chính sách" onChange={(checked) => { if (checked) modal.confirm({ title: "Bật lựa chọn tự áp dụng?", content: "Sau khi lưu và duyệt chính sách, các lần đồng bộ hợp lệ có thể đổi giá khách. Cần tắt duyệt từng lần và nhập ngưỡng biến động. Hiện tại chỉ thay đổi bản nháp.", okText: "Giữ lựa chọn", cancelText: "Hủy", onCancel: () => form.setFieldValue("auto_apply", false) }); }} /></Form.Item><div><b>Tự áp dụng sau phê duyệt</b><small>Chỉ chạy khi chính sách đã duyệt.</small></div></div>
          </div>
          {draft?.auto_apply && draft.manual_approval && <Alert className="fx-toggle-warning" type="warning" showIcon title="Cần tắt duyệt từng lần trước khi lưu chính sách tự áp dụng." />}
          <div className="fx-form-grid dates"><Form.Item name="effective_from" label="Hiệu lực từ"><DatePicker showTime format="DD/MM/YYYY HH:mm" placeholder="Chọn thời gian" /></Form.Item><Form.Item name="effective_to" label="Hiệu lực đến" dependencies={["effective_from"]} rules={[{ validator: (_, v) => !v || v.isAfter(form.getFieldValue("effective_from") ?? dayjs()) ? Promise.resolve() : Promise.reject(new Error("Kết thúc phải sau thời gian bắt đầu")) }]}><DatePicker showTime format="DD/MM/YYYY HH:mm" placeholder="Không giới hạn" /></Form.Item></div>
          <Form.Item name="stale_action" label="Khi dữ liệu tham chiếu cũ" className="fx-stale-field"><Select options={[{ value: "keep_active", label: "Giữ tỷ giá khách đã duyệt" }, { value: "block_new_locks", label: "Chặn chốt đơn mới đến khi nguồn cập nhật" }]} /></Form.Item>
          <div className="fx-policy-foot"><InfoCircleOutlined /><span>Chính sách chuyển tỷ giá tham chiếu thành giá khách. Lưu cấu hình sẽ hủy hiệu lực phê duyệt cũ.</span></div>
        </Form>
      </Card>
      <Card className="fx-actions" title={<><ThunderboltOutlined /> Hành động & Xem trước</>}>
        <div className="fx-preview"><div className="fx-preview-label">Xem trước — chưa áp dụng <Tag color="blue">{dirty ? "Bản nháp" : "Theo cấu hình đã lưu"}</Tag></div>{preview && selected ? <><div className="fx-equation">{money(selected.reference_rate)} {Number(draft?.adjustment_value) >= 0 ? "+" : "−"} {money(Math.abs(Number(draft?.adjustment_value)))}{draft?.adjustment_mode === "percent" ? "%" : ""} = <b>{money(preview.beforeRounding)}</b></div><div className="fx-preview-final"><span>Sau làm tròn</span><strong>{money(preview.rounded)} <small>VND/CNY</small></strong></div><p>{source(selected.provider)} · {draft?.rounding_mode === "ceil" ? "Làm tròn lên" : draft?.rounding_mode === "floor" ? "Làm tròn xuống" : "Làm tròn gần nhất"} · Bước {draft?.rounding_step} VND</p></> : <div className="fx-preview-empty"><strong>Chưa đủ dữ liệu để tính</strong><p>{!validReference ? "Chọn nguồn có dữ liệu hợp lệ, còn mới." : "Nhập mức điều chỉnh và quy tắc làm tròn để xem trước."}</p></div>}</div>
        <div className="fx-apply-note"><InfoCircleOutlined /><span>Tỷ giá mới chỉ ảnh hưởng đơn chưa chốt. Đơn và chứng từ đã chốt giữ nguyên.</span></div>
        <div className="fx-action-grid"><Button type="primary" icon={<SaveOutlined />} disabled={disabled} loading={action.isPending} onClick={() => save()}>Lưu chính sách</Button><Button icon={<CheckCircleOutlined />} disabled={disabled || dirty || !!data.policy_approved_at || policy.adjustment_value == null} onClick={approvePolicy}>Duyệt chính sách</Button><Button icon={<ReloadOutlined />} disabled={disabled} loading={action.isPending} onClick={() => run("sync")}>Đồng bộ tỷ giá ngay</Button><Tooltip title={applyBlockReason || "Duyệt giá đề xuất từ backend"}><span><Button icon={<PlayCircleOutlined />} disabled={disabled || !canApply} onClick={() => proposal && confirmApply(proposal)}>Duyệt & áp dụng tỷ giá</Button></span></Tooltip></div>
        {applyBlockReason && <Alert type="warning" showIcon title="Chưa thể áp dụng tỷ giá" description={applyBlockReason} />}
        <div className="fx-approval-state"><CheckOutlined /><span>{data.policy_approved_at ? `Đã duyệt ${when(data.policy_approved_at)} · Nhân viên #${data.policy_approved_by}` : "Chính sách chưa được phê duyệt. Tỷ giá khách hiện tại được giữ nguyên."}</span></div>
        <div className="fx-secondary-actions"><Button type="text" size="small" disabled={disabled} onClick={() => save(true)}>Tạm dừng tự động</Button><Button type="text" size="small" icon={<PlusOutlined />} disabled={disabled} onClick={onCreateManual}>Tạo tỷ giá thủ công</Button></div>
        {!canEdit && <p className="fx-readonly">Bạn có quyền xem. Cần quyền quản lý tỷ giá để thay đổi chính sách.</p>}
      </Card>
    </div>
    <Card className="fx-history"><Tabs defaultActiveKey="sync" items={[
      { key: "sync", label: <><HistoryOutlined /> Lịch sử đồng bộ</>, children: <Table rowKey="id" size="small" dataSource={data.runs} loading={state.isFetching} locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có lịch sử đồng bộ" /> }} pagination={{ pageSize: 5, showSizeChanger: false }} scroll={{ x: 650 }} columns={[
        { title: "Thời gian", dataIndex: "created_at", render: when, width: 170 }, { title: "Nguồn", dataIndex: "provider", render: source, width: 150 }, { title: "Trạng thái", dataIndex: "status", render: statusTag, width: 130 }, { title: "Thông tin đồng bộ", render: (_, r) => r.error_reason || (r.status === "valid" ? "Dữ liệu nguồn được kiểm tra hợp lệ" : "Xem trạng thái nguồn") },
      ]} /> },
      { key: "proposals", label: <><ThunderboltOutlined /> Tỷ giá đề xuất</>, children: <Table<ReferenceRate> rowKey="id" size="small" dataSource={data.observations} loading={state.isFetching} pagination={{ pageSize: 5, showSizeChanger: false }} scroll={{ x: 1000 }} locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có dữ liệu tham chiếu để lập đề xuất" /> }} columns={[
        { title: "Nguồn cập nhật", dataIndex: "provider_updated_at", render: when, width: 170 }, { title: "Nguồn / tham chiếu", render: (_, o) => <>{source(o.provider)}<br /><b>{money(o.reference_rate)} VND/CNY</b></> },
        { title: "Chính sách", render: (_, o) => `Phiên bản ${o.policy_version}${!o.exchange_rate_id && o.policy_version === data.policy_version ? ` · ${policy.adjustment_value == null ? "Chưa cấu hình" : `${policy.adjustment_value >= 0 ? "+" : ""}${money(policy.adjustment_value)} ${policy.adjustment_mode === "percent" ? "%" : "VND/CNY"}`}` : ""}` },
        { title: "Giá đề xuất", render: (_, o) => o.suggested_customer_rate != null ? `${money(o.suggested_customer_rate)} VND` : "Chưa có" },
        { title: "Trạng thái", render: (_, o) => <Tooltip title={o.error_reason}>{o.exchange_rate_id ? <Tag color="green">Đã áp dụng</Tag> : o.validation_status !== "valid" || stale(o) ? statusTag(stale(o) ? "stale" : o.validation_status) : <Tag color="gold">{o.suggested_customer_rate == null ? "Chờ cấu hình" : "Chờ duyệt"}</Tag>}</Tooltip> },
        { title: "Thao tác", render: (_, o) => canEdit ? <Button size="small" disabled={disabled || !canApply || o.id !== proposal?.id} onClick={() => confirmApply(o)}>Duyệt & áp dụng</Button> : "—" },
      ]} /> },
      { key: "applied", label: <><SwapOutlined /> Tỷ giá đã áp dụng</>, children: appliedHistory },
    ]} /><div className="fx-history-note">Lịch sử ghi từng lượt đồng bộ; tham chiếu và đề xuất ở tab riêng. <a href="https://www.exchangerate-api.com" target="_blank" rel="noreferrer">Rates By Exchange Rate API</a></div></Card>
  </>;
}
