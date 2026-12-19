import { formatDeclarationAmount } from '../consignments/declarationAmount';
import { useEffect, useLayoutEffect, useMemo, useRef, useState } from "react";
import { Alert, Button, Checkbox, Form, Input, Modal, Progress, Select, Space, Spin, Table, Tabs, Tag, message } from "antd";
import type { InputRef, TableColumnsType } from "antd";
import type { ReactNode } from "react";
import { CalculatorOutlined, InboxOutlined, EditOutlined, PaperClipOutlined, RightOutlined, SearchOutlined, TeamOutlined } from "@ant-design/icons";
import { crossBorderRequest } from "../../providers/crossBorderTransport";
import type { BatchViewModel } from "./types";
import { vnd, type TaxInput } from "./taxPreview";
import "./batch-import-tax.css";

type Goods = {
  id: number; package_id: number; product_id: number; product_name: string; tracking_number: string;
  quantity: number; ordered_quantity: number; order_id: number; order_code: string; customer_id: number;
  customer_code: string; customer_name: string; kind: "purchase" | "consignment"; sku?: string; category?: string;
  color?: string; size?: string; product_image?: string; goods_value?: string; unit_price_vnd?: string;
  goods_value_cny?: string; price_cny?: string;
  declared_value?: string; declared_currency?: string; total_cny?: string | null; total_vnd?: string | null;
};
type Saved = TaxInput & AmountInput & { id: number; snapshot: Goods };
type Summary = { customs_value: string | null; duty: string | null; vat: string | null; total: string | null; lines: number; complete: number };
export type TaxWorkspace = {
  entry_method: "direct_vnd" | "legacy_rates" | null; document_reference?: string | null;
  goods: Goods[]; saved: Saved[]; warnings: string[]; cargo_token: string; eligible: boolean; can_edit: boolean; can_confirm?: boolean; customs_record_id?: number | null;
  status: "estimated" | "draft" | "confirmed" | null; version: number; totals: { batch: Summary } | null;
  confirmation_blocker: string | null; signoff_blocker?: string | null;
  confirmation: { actor: string | null; at: string; reference: string | null; record_id: number; tax_obligation: string } | null;
};
type Workspace = TaxWorkspace;
export const TAX_OBLIGATIONS = [
  { value: "fulfilled", label: "Đã hoàn thành nghĩa vụ thuế" },
  { value: "no_tax", label: "Không phát sinh thuế" },
  { value: "other_eligibility", label: "Đủ điều kiện thông quan theo quy định khác" },
];

const describeError = (error: unknown) => error instanceof Error ? error.message : "Không tải được bản tính thuế.";
const queryPath = (id: string) => `cn-batches/${encodeURIComponent(id)}/import-tax`;
const count = (rows: Goods[], key: "customer_id" | "order_id" | "package_id") => new Set(rows.map(row => row[key])).size;
function group(rows: Goods[], key: "customer_id" | "order_id"): Record<string, Goods[]> {
  const result: Record<string, Goods[]> = {};
  for (const row of rows) (result[row[key]] ??= []).push(row);
  return result;
}
const contains = (value: string, query: string) => value.toLocaleLowerCase("vi").includes(query.trim().toLocaleLowerCase("vi"));

export function BatchImportTax({ batch, journey, allowed, documents, refresh = 0 }: {
  batch: BatchViewModel; journey?: string | null; allowed: boolean; documents?: ReactNode; refresh?: number;
}) {
  const [data, setData] = useState<Workspace>();
  const [error, setError] = useState("");
  const [mode, setMode] = useState<"view" | "edit">();
  const [attempt, setAttempt] = useState(0);
  const sectionRef = useRef<HTMLElement>(null);
  useEffect(() => {
    if (!allowed) return;
    const abort = new AbortController();
    crossBorderRequest<Workspace>(queryPath(batch.id), "GET", undefined, abort.signal)
      .then(result => { if (!abort.signal.aborted) { setData(result); setError(""); } })
      .catch(reason => { if (!abort.signal.aborted) setError(describeError(reason)); });
    return () => abort.abort();
  }, [allowed, batch.id, journey, attempt, refresh]);
  if (!allowed) return null;
  const confirmed = data?.status === "confirmed";
  const totals = (confirmed || data?.status === "estimated") ? data?.totals?.batch : null;
  const shownGoods = confirmed ? data.saved.map(item => item.snapshot) : data?.goods ?? [];
  return <section ref={sectionRef} className="cn-import-tax cn-detail-tax-card">
    <div className="cn-tax-title"><h3><CalculatorOutlined /> Thuế nhập khẩu và VAT</h3>
      <Tag color={confirmed || data?.status === "estimated" ? "success" : data?.status === "draft" ? "gold" : "default"}>
        {confirmed ? "Đã xác nhận thuế" : data?.status === "estimated" ? "Đã lưu bản tính dự kiến" : data?.status === "draft" ? "Đang ghi nhận · Bản nháp" : data?.customs_record_id ? "Chờ đối chiếu" : "Chưa ghi nhận"}
      </Tag>
    </div>
    {error && <Alert showIcon type="error" title={error} action={<Button onClick={() => { setData(undefined); setError(""); setAttempt(value => value + 1); }}>Tải lại bản tính</Button>} />}
    {!data && !error && <Spin />}
    {data && <>
      <div className="cn-tax-kpis cn-tax-coverage">
        <Metric label="Khách hàng" value={count(shownGoods, "customer_id")} />
        <Metric label="Đơn hàng" value={count(shownGoods, "order_id")} />
        <Metric label="Dòng sản phẩm" value={shownGoods.length} />
      </div>
      <div className="cn-tax-kpis">
        {data.entry_method === "legacy_rates" && <Metric label="Trị giá hải quan" value={vnd(totals?.customs_value)} />}
        <Metric label="Thuế nhập khẩu" value={vnd(totals?.duty)} />
        <Metric label="VAT nhập khẩu" value={vnd(totals?.vat)} />
        <Metric label={confirmed ? "Tổng tiền thuế chính thức" : "Tổng thuế dự kiến"} value={vnd(totals?.total)} />
      </div>
      {!confirmed && data.warnings.length > 0 && <Alert type="warning" showIcon title={`Thiếu dữ liệu kiểm item: ${data.warnings.join(", ")}`} />}
      {data.customs_record_id && !confirmed && data.confirmation_blocker && <Alert type="warning" showIcon title={data.confirmation_blocker} />}
      {data.confirmation && <dl className="cn-tax-kpis">
        <Metric label="Người xác nhận" value={data.confirmation.actor ?? "—"} />
        <Metric label="Thời gian xác nhận" value={new Date(data.confirmation.at).toLocaleString("vi-VN", { timeZone: "Asia/Ho_Chi_Minh" })} />
        <Metric label="Hồ sơ thông quan" value={data.confirmation.reference || `#${data.confirmation.record_id}`} />
        <Metric label="Nghĩa vụ thuế" value={TAX_OBLIGATIONS.find(item => item.value === data.confirmation?.tax_obligation)?.label ?? "—"} />
      </dl>}
      {data.customs_record_id && !confirmed && data.signoff_blocker && <Alert type="warning" showIcon title={data.signoff_blocker} />}
      <Space wrap>

        {!!data.version && <Button onClick={() => setMode("view")}>Xem chi tiết thuế</Button>}
        {data.can_edit && <Button type="primary" icon={<CalculatorOutlined />} onClick={() => setMode("edit")}>
          Đối chiếu thuế nhập khẩu
        </Button>}
      </Space>
    </>}
    {mode && data && <TaxModal batch={batch} initial={data} documents={documents} editable={mode === "edit" && data.can_edit}
      detailPanel={sectionRef.current?.closest(".ant-modal-container, .ant-modal-content")}
      onClose={() => { setMode(undefined); setAttempt(value => value + 1); }} onSaved={setData} />}
  </section>;
}

function Metric({ label, value }: { label: string; value: string | number }) {
  return <div className="cn-tax-metric"><span>{label}</span><strong>{value}</strong></div>;
}


function TaxSignoff({ batch, data, refresh, close }: { batch: BatchViewModel; data: Workspace; refresh: () => void; close: () => void }) {
  const [form] = Form.useForm<{ tax_reconciled: boolean; tax_obligation: string; note?: string }>();
  const obligation = Form.useWatch("tax_obligation", form);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const lock = useRef(false);
  const request = useRef<{ fingerprint: string; key: string } | undefined>(undefined);
  const submit = async () => {
    if (lock.current) return;
    const fields = await form.validateFields().catch(() => null);
    if (!fields || lock.current) return;
    const fingerprint = JSON.stringify(fields);
    if (request.current?.fingerprint !== fingerprint) request.current = { fingerprint, key: crypto.randomUUID() };
    lock.current = true;
    setBusy(true);
    setError("");
    try {
      await crossBorderRequest(queryPath(batch.id) + "/confirm", "POST", { ...fields,
        customs_record_id: data.customs_record_id, tax_version: data.version, cargo_token: data.cargo_token,
        request_key: request.current.key,
      });
      message.success("Đã xác nhận thuế nhập khẩu."); refresh();
    } catch (reason) { setError(describeError(reason)); }
    finally { lock.current = false; setBusy(false); }
  };
  return <Modal open centered width={570} rootClassName="cn-journey-confirm cn-tax-modal" title="Xác nhận thuế nhập khẩu"
    closable={!busy} keyboard={!busy} mask={{ closable: !busy }} onCancel={() => { if (!busy) close(); }}
    footer={<><Button disabled={busy} onClick={close}>Hủy bỏ</Button><Button type="primary" loading={busy} onClick={() => void submit()}>Xác nhận thuế</Button></>}>
    {error && <Alert type="error" showIcon title={error} />}
    <p>{batch.batchCode} · {count(data.goods, "customer_id")} khách hàng · {count(data.goods, "order_id")} đơn · {count(data.goods, "package_id")} kiện</p>
    <div className="cn-tax-kpis"><Metric label="Thuế NK" value={vnd(data.totals?.batch.duty)} />
      <Metric label="VAT NK" value={vnd(data.totals?.batch.vat)} /><Metric label="Tổng thuế" value={vnd(data.totals?.batch.total)} /></div>
    <p>Chứng từ đối tác · {data.document_reference || "Hồ sơ thông quan #" + data.customs_record_id}</p>
    <Form form={form} layout="vertical" disabled={busy}>
      <Form.Item label="Tình trạng nghĩa vụ thuế" name="tax_obligation" rules={[{ required: true }]}>
        <Select options={TAX_OBLIGATIONS.map(option => ({ ...option, disabled: option.value === "no_tax" && data.totals?.batch.total !== "0" }))} />
      </Form.Item>
      {obligation === "other_eligibility" && <Form.Item label="Căn cứ áp dụng" name="note" rules={[{ required: true, whitespace: true }]}>
        <Input.TextArea maxLength={4000} rows={2} />
      </Form.Item>}
      <Form.Item name="tax_reconciled" valuePropName="checked" rules={[{ validator: (_, value) => value ? Promise.resolve() : Promise.reject(new Error("Cần xác nhận đã đối chiếu chứng từ.")) }]}>
        <Checkbox>Đã đối chiếu số tiền với chứng từ đối tác</Checkbox>
      </Form.Item>
    </Form>
  </Modal>;
}


function TaxModal({ batch, initial, editable, documents, detailPanel, onClose, onSaved }: {
  batch: BatchViewModel; initial: Workspace; editable: boolean; documents: ReactNode;
  detailPanel?: Element | null;
  onClose: () => void; onSaved: (data: Workspace) => void;
}) {
  const [detailSize, setDetailSize] = useState<{ width: number; height: number }>();
  useLayoutEffect(() => {
    if (!(detailPanel instanceof HTMLElement)) return;
    setDetailSize({ width: detailPanel.offsetWidth, height: detailPanel.offsetHeight });
    const observer = new ResizeObserver(([entry]) => {
      const size = entry?.borderBoxSize[0];
      if (size?.inlineSize && size.blockSize) {
        setDetailSize({ width: size.inlineSize, height: size.blockSize });
      }
    });
    observer.observe(detailPanel, { box: "border-box" });
    return () => observer.disconnect();
  }, [detailPanel]);

  const [data, setData] = useState(initial);
  const rows = useMemo(() => editable ? data.goods : data.saved.map(item => item.snapshot), [data, editable]);
  const rowsById = useMemo(() => new Map(rows.map(row => [row.id, row])), [rows]);
  const saved = useMemo(() => new Map(data.saved.map(item => [item.id, item])), [data.saved]);
  const legacy = data.entry_method === "legacy_rates";
  const [values, setValues] = useState<Record<number, AmountInput>>(() => Object.fromEntries(initial.saved.flatMap(item => {
    const row = rowsById.get(item.id);
    if (editable && (legacy || !row || row.quantity !== item.snapshot.quantity || row.order_id !== item.snapshot.order_id
      || row.product_id !== item.snapshot.product_id || row.package_id !== item.snapshot.package_id
      || row.customer_id !== item.snapshot.customer_id)) return [];
    return [[item.id, { duty: item.duty, vat: item.vat }]];
  })));
  const [tab, setTab] = useState("entry");
  const [search, setSearch] = useState("");
  const [customer, setCustomer] = useState<number>();
  const [completion, setCompletion] = useState<"missing" | "ready">();
  const [showDocuments, setShowDocuments] = useState(false);
  const [signoff, setSignoff] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [missingError, setMissingError] = useState(false);
  const lock = useRef(false);
  const retry = useRef<{ key: string; body: string } | undefined>(undefined);
  const fieldRefs = useRef(new Map<string, InputRef>());
  const amount = (id: number) => values[id] ?? emptyAmount;
  const complete = (id: number) => amount(id).duty != null && amount(id).vat != null;
  const summarize = (items: Goods[]) => {
    const result = { duty: 0n, vat: 0n, complete: 0, count: 0 };
    for (const item of items) {
      const { duty, vat } = amount(item.id);
      if (duty !== null) result.duty += BigInt(duty);
      if (vat !== null) result.vat += BigInt(vat);
      if (duty !== null || vat !== null) result.count++;
      if (duty !== null && vat !== null) result.complete++;
    }
    return result;
  };
  const totals = summarize(rows);
  const missing = rows.length - totals.complete;
  const visible = rows.filter(row => (!customer || row.customer_id === customer)
    && (!completion || complete(row.id) === (completion === "ready"))
    && contains([row.customer_name, row.customer_code, row.order_code, row.tracking_number, row.product_name, row.sku].join(" "), search));
  const customers = useMemo(() => Object.values(group(rows, "customer_id")).map(items => ({
    value: items[0]!.customer_id, label: items[0]!.customer_name,
  })), [rows]);
  const fullGroups = useMemo(() => group(rows, "customer_id"), [rows]);
  const summary = Object.keys(group(visible, "customer_id")).map(id => {
    const items = fullGroups[id]!;
    return { id: Number(id), name: items[0]!.customer_name, orders: count(items, "order_id"), packages: count(items, "package_id"),
      lines: items.length, ...summarize(items) };
  });

  function showMissing() {
    setTab("entry");
    setSearch("");
    setCustomer(undefined);
    setCompletion("missing");
  }
  async function save(review = false) {
    if (lock.current) return;
    setError("");
    setMissingError(false);
    if (review && missing) {
      setError("Còn " + missing + " dòng sản phẩm chưa nhập đủ tiền thuế. Vui lòng hoàn thành trước khi xác nhận.");
      setMissingError(true);
      return;
    }
    lock.current = true;
    setBusy(true);
    try {
      let latest = data;
      if (editable) {
        const input = { cargo_token: data.cargo_token, version: data.version, items: rows.map(row => ({ id: row.id, ...amount(row.id) })) };
        const body = JSON.stringify(input);
        if (retry.current?.body !== body) retry.current = { body, key: crypto.randomUUID() };
        await crossBorderRequest(queryPath(batch.id), "POST", { ...input, request_key: retry.current.key });
        latest = await crossBorderRequest<Workspace>(queryPath(batch.id));
        setData(latest);
        onSaved(latest);
      }
      if (review) {
        if (!latest.can_confirm) {
          setError(latest.signoff_blocker ?? latest.confirmation_blocker ?? "Cần hồ sơ thông quan và quyền xác nhận thuế của lô.");
        } else {
          setSignoff(true);
        }
      } else {
        message.success("Đã lưu nháp tiền thuế.");
      }
    } catch (reason) {
      setError(describeError(reason));
    } finally {
      lock.current = false;
      setBusy(false);
    }
  }

  function renderInput(row: Goods, field: keyof AmountInput, label: string) {
    const value = amount(row.id)[field];
    if (!editable) return vnd(value);
    const key = row.id + ":" + field;
    return <Input aria-label={label + " · " + row.product_name + " · " + row.tracking_number}
      inputMode="numeric" placeholder="—" disabled={busy || signoff}
      ref={input => { if (input) fieldRefs.current.set(key, input); else fieldRefs.current.delete(key); }}
      value={value == null ? "" : BigInt(value).toLocaleString("vi-VN")}
      onChange={event => {
        const digits = event.target.value.replaceAll(".", "").trim();
        if (/^[0-9]{0,13}$/.test(digits)) {
          setValues(previous => ({ ...previous, [row.id]: { ...(previous[row.id] ?? emptyAmount),
            [field]: digits ? BigInt(digits).toString() : null } }));
          setMissingError(false);
        }
      }}
      onPressEnter={event => {
        event.preventDefault();
        const next = visible[visible.findIndex(item => item.id === row.id) + 1];
        if (next) fieldRefs.current.get(next.id + ":" + field)?.focus({ cursor: "all", preventScroll: false });
      }} />;
  }

  const columns: TableColumnsType<Goods> = [
    { title: "Sản phẩm / SKU", render: (_, row) => <div className="cn-tax-product">
      {row.product_image && /^https?:\/\//i.test(row.product_image)
        ? <img src={row.product_image} alt="" loading="lazy" /> : <span className="cn-tax-product-icon"><InboxOutlined /></span>}
      <div className="cn-tax-product-text"><strong className="cn-tax-product-name"
        onPointerEnter={({ currentTarget }) => {
          currentTarget.title = currentTarget.scrollHeight > currentTarget.clientHeight ? row.product_name : "";
        }}>{row.product_name}</strong><small title={row.sku}>{row.sku || "—"}</small></div>
    </div> },
    { title: "Khách hàng / Đơn", width: 174, render: (_, row) => <>
      <span className="cn-tax-single-line" title={row.customer_name}>{row.customer_name}</span>
      <small className="cn-tax-secondary cn-tax-single-line" title={row.order_code}>{row.order_code}</small>
    </> },
    { title: "Vận đơn", width: 104, render: (_, row) =>
      <span className="cn-tax-single-line" title={row.tracking_number}>{row.tracking_number}</span> },
    { title: "SL", dataIndex: "quantity", align: "center", width: 48 },
    { title: "Giá trị hàng", align: "right", width: 116, render: (_, row) => <GoodsValue row={row} /> },
    ...(legacy && !editable ? [
      { title: "Trị giá HQ", align: "right" as const, width: 120, render: (_: unknown, row: Goods) => vnd(saved.get(row.id)?.customs_value) },
      { title: "Thuế suất NK", width: 100, render: (_: unknown, row: Goods) => rateLabel(saved.get(row.id)?.duty_rate) },
      { title: "Thuế suất VAT", width: 100, render: (_: unknown, row: Goods) => rateLabel(saved.get(row.id)?.vat_rate) },
    ] : []),
    { title: "Thuế NK (đ)", className: "cn-tax-entry-field", width: 128, align: "right", render: (_, row) => renderInput(row, "duty", "Thuế nhập khẩu") },
    { title: "VAT NK (đ)", className: "cn-tax-entry-field", width: 128, align: "right", render: (_, row) => renderInput(row, "vat", "VAT nhập khẩu") },
    { title: "Tổng thuế", align: "right", width: 125, render: (_, row) => complete(row.id)
      ? <strong>{vnd(BigInt(amount(row.id).duty!) + BigInt(amount(row.id).vat!))}</strong>
      : <Tag color="gold">Chưa đủ</Tag> },
  ];
  const customerColumns: TableColumnsType<(typeof summary)[number]> = [
    { title: "Khách hàng", dataIndex: "name", render: (name: string) => <strong>{name}</strong> },
    { title: "Số đơn", dataIndex: "orders", align: "center" },
    { title: "Số kiện", dataIndex: "packages", align: "center" },
    { title: "Đã nhập đủ", align: "center", render: (_, item) => <Tag color={item.complete === item.lines ? "green" : "gold"}>{item.complete}/{item.lines} dòng</Tag> },
    { title: "Thuế NK", align: "right", render: (_, item) => vnd(item.count ? item.duty : null) },
    { title: "VAT NK", align: "right", render: (_, item) => vnd(item.count ? item.vat : null) },
    { title: data.status === "confirmed" ? "Tổng thuế" : "Tạm tính", align: "right", render: (_, item) => <strong>{vnd(item.count ? item.duty + item.vat : null)}</strong> },
    { title: "Thao tác", align: "right", render: (_, item) => <Button type="link" onClick={() => {
      setCustomer(item.id); setSearch(""); setCompletion(undefined); setTab("entry");
    }}>Xem chi tiết <RightOutlined /></Button> },
  ];

  return <Modal open centered width={detailSize?.width} rootClassName="cn-batch-workspace cn-tax-modal cn-tax-direct"
    styles={{ container: { height: detailSize?.height, maxHeight: detailSize?.height } }}
    title={<div className="cn-tax-entry-heading"><div><CalculatorOutlined /> Đối chiếu thuế nhập khẩu
      <small>{[batch.batchCode, batch.crossBorder?.route || batch.routeName, batch.crossBorder?.partner || batch.carrierName].filter(Boolean).join(" · ")}</small></div>
      <div className="cn-tax-entry-context"><span>{count(rows, "customer_id")} khách hàng · {count(rows, "order_id")} đơn · {count(rows, "package_id")} kiện · {rows.length} dòng</span>
        <Button icon={<PaperClipOutlined />} onClick={() => setShowDocuments(value => !value)}>Chứng từ đối tác</Button></div>
    </div>}
    mask={{ closable: false }} keyboard={!busy} closable={!busy} onCancel={onClose}
    footer={<div className="cn-tax-entry-footer">
      {editable && <span>Nhập số tiền cho cả dòng. Tab chuyển ô, Enter xuống dòng.</span>}
      <Space wrap><Button disabled={busy} onClick={onClose}>Đóng</Button>
        {editable && <Button disabled={busy} onClick={() => void save()}>Lưu nháp</Button>}
        {(editable || data.can_confirm) && <Button type="primary" loading={busy} onClick={() => void save(true)}>Kiểm tra &amp; xác nhận <RightOutlined /></Button>}
      </Space>
    </div>}>
    <div className="cn-tax-entry-tabs">
      <Tabs activeKey={tab} onChange={setTab} items={[{ key: "entry", label: <><EditOutlined /> {editable ? "Nhập tiền thuế" : "Chi tiết tiền thuế"}</> },
        { key: "customers", label: <><TeamOutlined /> Tổng hợp theo khách</> }]} />
      <div className="cn-tax-entry-progress"><Progress percent={rows.length ? Math.round(totals.complete / rows.length * 100) : 0} showInfo={false} size="small" />
        <span>{totals.complete}/{rows.length} dòng đã nhập đủ</span>
        {missing > 0 && <Button type="text" size="small" onClick={showMissing}>Còn thiếu {missing} dòng</Button>}
      </div>
    </div>
    {showDocuments && <div className="cn-tax-document-box">
      <strong>Mã tờ khai / tham chiếu · {data.document_reference || data.confirmation?.reference || "Chưa được cung cấp"}</strong>
      {documents}
    </div>}
    {error && <Alert type="error" showIcon title={error} action={missingError && <Button size="small" onClick={showMissing}>Xem dòng còn thiếu</Button>} />}
    {data.warnings.length > 0 && editable && <Alert type="warning" showIcon title={"Chưa đủ dữ liệu sản phẩm: " + data.warnings.join(", ")} />}
    {legacy && editable && <Alert type="info" showIcon title="Bản nháp theo thuế suất có thể xem ở Chi tiết thuế. Hãy nhập số tiền đối chiếu trước khi lưu." />}
    <div className="cn-tax-entry-filters">
      <Input prefix={<SearchOutlined />} aria-label="Tìm dòng thuế" placeholder="Tìm sản phẩm, SKU, khách hàng, mã đơn, vận đơn"
        allowClear value={search} onChange={event => setSearch(event.target.value)} />
      <Select allowClear aria-label="Lọc khách hàng" placeholder="Tất cả khách hàng" options={customers} value={customer} onChange={setCustomer} />
      <Select allowClear aria-label="Lọc tình trạng" placeholder="Tất cả tình trạng" value={completion} onChange={setCompletion}
        options={[{ value: "missing", label: "Chưa nhập đủ" }, { value: "ready", label: "Đã nhập đủ" }]} />
      <Button type="link" onClick={() => { setSearch(""); setCustomer(undefined); setCompletion(undefined); }}>Xóa lọc</Button>
      <span>{tab === "entry" ? visible.length + "/" + rows.length + " dòng" : summary.length + " khách hàng"} · VND</span>
    </div>
    <div className={legacy && !editable && tab === "entry" ? "cn-tax-entry-scroll cn-tax-entry-legacy" : "cn-tax-entry-scroll"}>
      {tab === "entry" ? <Table<Goods> tableLayout="fixed" pagination={false} size="small" rowKey="id" dataSource={visible} columns={columns}
        locale={{ emptyText: "Không có dòng hàng phù hợp" }}
        expandable={legacy && !editable ? { rowExpandable: row => Boolean(saved.get(row.id)?.note || saved.get(row.id)?.unsupported),
          expandedRowRender: row => <span>{saved.get(row.id)?.unsupported ? "Thuế đặc thù · " : ""}{saved.get(row.id)?.note}</span> } : undefined} />
        : <Table tableLayout="fixed" pagination={false} size="small" rowKey="id" dataSource={summary} columns={customerColumns} />}
    </div>
    <div className="cn-tax-entry-totals"><strong>Toàn lô · {totals.complete}/{rows.length} dòng đủ</strong>
      <span>Thuế NK <strong>{vnd(totals.count ? totals.duty : null)}</strong></span>
      <span>VAT NK <strong>{vnd(totals.count ? totals.vat : null)}</strong></span>
      <span>{data.status === "confirmed" ? "Tổng thuế" : "Tạm tính đã nhập"} <strong>{vnd(totals.count ? totals.duty + totals.vat : null)}</strong></span>
    </div>
    {signoff && <TaxSignoff batch={batch} data={data} close={() => setSignoff(false)}
      refresh={() => { setSignoff(false); onClose(); }} />}
  </Modal>;
}

const emptyAmount = { duty: null, vat: null } satisfies AmountInput;
type AmountInput = { duty: string | null; vat: string | null };
const rateLabel = (rate: string | null | undefined) => rate == null ? "—" : rate + "%";

function GoodsValue({ row }: { row: Goods }) {
  if (row.kind === "consignment") {
    if (row.total_cny !== undefined || row.total_vnd !== undefined) return <div title="Giá trị khai báo theo số lượng thuộc lô">
      <div>{row.total_cny == null ? "Chưa khai CNY" : formatDeclarationAmount(row.total_cny, "CNY")}</div>
      <small>{row.total_vnd == null ? "Chưa khai VND" : formatDeclarationAmount(row.total_vnd, "VND")}</small>
    </div>;
    return row.declared_value != null ? <span title="Giá trị gốc lưu trên hồ sơ">{row.declared_value} {row.declared_currency}</span> : "—";
  }
  return <div>{row.goods_value != null && <div title={"Đơn giá: " + vnd(row.unit_price_vnd)}>{vnd(row.goods_value)}</div>}
    {row.goods_value_cny != null && <small>{row.goods_value_cny} CNY</small>}
    {row.goods_value == null && row.goods_value_cny == null && "—"}</div>;
}
