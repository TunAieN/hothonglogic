import { useCallback, useEffect, useRef, useState, type ReactNode } from "react";
import { Alert, Breadcrumb, Button, Drawer, Form, Input, InputNumber, Progress, Skeleton, Switch, Table, Tabs, Tag, message } from "antd";
import {
  BarChartOutlined, CrownOutlined, EditOutlined, GiftOutlined, HistoryOutlined, ReloadOutlined,
  SafetyCertificateOutlined, SearchOutlined, TeamOutlined, TrophyOutlined, TruckOutlined, WalletOutlined, WarningOutlined,
} from "@ant-design/icons";
import type { TableColumnsType } from "antd";
import { ClientError } from "graphql-request";
import { Link } from "react-router";
import { client, syncGraphqlAuthToken } from "../../providers/graphqlClient";
import "./vip-policies.css";

type VipTier = { id: string; code: string; name: string; priority: number; minimum_spend_vnd: number; base_deposit_percent?: number | null; credit_limit_vnd?: number | null; deposit_policy_enabled: boolean; is_default: boolean; is_active: boolean; customers_count: number; updated_at?: string | null };
type VipCodTier = { cod_enabled: boolean | null; cod_total_limit_vnd: number | null; cod_shipment_limit_vnd: number | null; cod_effective_at: string | null };
type RiskPolicy = { id: string; code: string; name: string; priority: number; minimum_deposit_percent?: number | null; surcharge_percent?: number | null; requires_manager_approval: boolean; is_active: boolean };
type Audit = { id: string; user_id?: string | null; action: string; entity_type: string; entity_id?: string | null; before_data?: string | null; after_data?: string | null; created_at: string };
type Tier = VipTier & VipCodTier;
type Editor = { kind: "tier" | "cod"; row: Tier } | { kind: "risk"; row: RiskPolicy };

const money = (value?: number | null) => value == null ? "—" : `${Number(value).toLocaleString("vi-VN")} ₫`;
const percent = (value?: number | null) => value == null ? "—" : `${Number(value).toLocaleString("vi-VN")}%`;
const actions: Record<string, string> = { update_vip_tier_policy: "Cập nhật hạng VIP", update_vip_cod_policy: "Cập nhật COD", update_risk_deposit_policy: "Cập nhật rủi ro" };
const tierStyles: Record<string, { color: string; icon: ReactNode }> = {
  bronze: { color: "#a95724", icon: <SafetyCertificateOutlined /> },
  silver: { color: "#526883", icon: <TrophyOutlined /> },
  gold: { color: "#94630e", icon: <CrownOutlined /> },
  platinum: { color: "#6946b9", icon: <GiftOutlined /> },
};
const tierStyle = (code: string) => tierStyles[code.toLowerCase()] ?? { color: "#1769e8", icon: <SafetyCertificateOutlined /> };
const activeTag = (active: boolean) => <Tag color={active ? "success" : "default"}>{active ? "Đang hoạt động" : "Ngừng hoạt động"}</Tag>;
const depositTag = (enabled: boolean) => <Tag color={enabled ? "blue" : "default"}>{enabled ? "Áp dụng" : "Không áp dụng"}</Tag>;
const jsonText = (value?: string | null) => {
  if (!value) return "—";
  try { return JSON.stringify(JSON.parse(value), null, 2); } catch { return value; }
};

export const VipPoliciesPage = () => {
  const [tiers, setTiers] = useState<(VipTier & VipCodTier)[]>([]);
  const [risks, setRisks] = useState<RiskPolicy[]>([]);
  const [history, setHistory] = useState<Audit[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState<string | null>(null);
  const [editor, setEditor] = useState<Editor | null>(null);
  const [editorError, setEditorError] = useState<string | null>(null);
  const [selectedId, setSelectedId] = useState<string>();
  const [search, setSearch] = useState("");
  const selectedDetails = useRef<HTMLElement>(null);
  const [messageApi, contextHolder] = message.useMessage();

  const load = useCallback(async () => {
    setLoading(true); syncGraphqlAuthToken();
    try {
      const data = await client.request<{ vipTiers: (VipTier & VipCodTier)[]; riskDepositPolicies: RiskPolicy[]; vipPolicyHistory: Audit[] }>(`query VipPolicyAdmin {
        vipTiers { id code name priority minimum_spend_vnd base_deposit_percent credit_limit_vnd deposit_policy_enabled is_default is_active customers_count updated_at cod_enabled cod_total_limit_vnd cod_shipment_limit_vnd cod_effective_at }
        riskDepositPolicies { id code name priority minimum_deposit_percent surcharge_percent requires_manager_approval is_active }
        vipPolicyHistory { id user_id action entity_type entity_id before_data after_data created_at }
      }`);
      setTiers(data.vipTiers); setRisks(data.riskDepositPolicies); setHistory(data.vipPolicyHistory);
    } catch (error) { messageApi.error(error instanceof Error ? error.message : "Không thể tải chính sách VIP."); }
    finally { setLoading(false); }
  }, [messageApi]);

  useEffect(() => { void load(); }, [load]);
  const reportSaveError = (error: unknown, fallback: string) => {
    const firstError = error instanceof ClientError ? error.response.errors?.[0] : undefined;
    const validation = firstError?.extensions?.validation as Record<string, string[]> | undefined;
    const detail = validation && Object.values(validation).flat()[0];
    const text = detail || firstError?.message || (error instanceof Error ? error.message : fallback);
    setEditorError(text);
    messageApi.error(text);
  };
  const saveTier = async (row: VipTier) => {
    setSaving(`tier-${row.id}`); syncGraphqlAuthToken();
    try {
      await client.request(`mutation UpdateVipTier($id: ID!, $input: VipTierInput!) { updateVipTier(id: $id, input: $input) { id } }`, { id: row.id, input: { code: row.code, name: row.name, priority: row.priority, minimum_spend_vnd: row.minimum_spend_vnd, base_deposit_percent: row.base_deposit_percent, credit_limit_vnd: row.credit_limit_vnd, deposit_policy_enabled: row.deposit_policy_enabled, is_default: row.is_default, is_active: row.is_active } });
      messageApi.success(`Đã lưu hạng ${row.name}.`); await load();
      return true;
    } catch (error) { reportSaveError(error, "Không thể lưu hạng VIP."); }
    finally { setSaving(null); }
  };
  const saveRisk = async (row: RiskPolicy) => {
    setSaving(`risk-${row.id}`); syncGraphqlAuthToken();
    try {
      await client.request(`mutation UpdateRisk($id: ID!, $input: RiskDepositPolicyInput!) { updateRiskDepositPolicy(id: $id, input: $input) { id } }`, { id: row.id, input: { name: row.name, priority: row.priority, minimum_deposit_percent: row.minimum_deposit_percent, surcharge_percent: row.surcharge_percent, requires_manager_approval: row.requires_manager_approval, is_active: row.is_active } });
      messageApi.success(`Đã lưu mức rủi ro ${row.name}.`); await load();
      return true;
    } catch (error) { reportSaveError(error, "Không thể lưu chính sách rủi ro."); }
    finally { setSaving(null); }
  };
  const saveCodTier = async ({ id, cod_enabled, cod_total_limit_vnd, cod_shipment_limit_vnd, cod_effective_at }: VipTier & VipCodTier) => {
    setSaving(`cod-${id}`); syncGraphqlAuthToken();
    try {
      await client.request(`mutation UpdateVipCodTier($id: ID!, $input: VipCodTierInput!) {
        updateVipCodTier(id: $id, input: $input) { id }
      }`, { id, input: { cod_enabled: Boolean(cod_enabled), cod_total_limit_vnd: cod_total_limit_vnd ?? 0,
        cod_shipment_limit_vnd: cod_shipment_limit_vnd ?? 0, cod_effective_at: cod_effective_at || null } });
      messageApi.success("Đã lưu chính sách COD."); await load();
      return true;
    } catch (error) { reportSaveError(error, "Không thể lưu chính sách COD."); }
    finally { setSaving(null); }
  };

  const selected = tiers.find((tier) => tier.id === selectedId) ?? tiers[0];
  const totalCustomers = tiers.reduce((sum, tier) => sum + tier.customers_count, 0);
  const activeCount = tiers.filter((tier) => tier.is_active).length;
  const highestDeposit = tiers.filter((tier) => tier.base_deposit_percent != null)
    .reduce<Tier | undefined>((highest, tier) => !highest || Number(tier.base_deposit_percent) > Number(highest.base_deposit_percent) ? tier : highest, undefined);
  const visibleTiers = tiers.filter((tier) => [tier.code, tier.name].some((value) => value.toLocaleLowerCase("vi-VN").includes(search.trim().toLocaleLowerCase("vi-VN"))));
  const editTier = (row: Tier, kind: "tier" | "cod") => {
    setSelectedId(row.id);
    setEditor({ kind, row });
  };
  const closeEditor = () => {
    setEditor(null);
    setEditorError(null);
  };
  const submit = async () => {
    if (!editor || saving) return;
    setEditorError(null);
    const saved = editor.kind === "risk" ? await saveRisk(editor.row)
      : editor.kind === "cod" ? await saveCodTier(editor.row) : await saveTier(editor.row);
    if (saved) closeEditor();
  };
  const tierName = (tier: Tier) => {
    const { color, icon } = tierStyle(tier.code);
    return <div className="vip-tier-name"><span className="vip-tier-icon" style={{ color }}>{icon}</span><div>
      <strong>{tier.name}</strong>{tier.is_default && <Tag color="purple">Mặc định</Tag>}
      <small>{tier.code} · Thứ tự {tier.priority}</small>
    </div></div>;
  };
  const editButton = (name: string, onClick: () => void, disabled?: boolean) =>
    <Button size="small" icon={<EditOutlined />} aria-label={`Chỉnh sửa ${name}`} onClick={onClick} disabled={disabled}>Sửa</Button>;

  const tierColumns: TableColumnsType<Tier> = [
    { title: "Hạng VIP", width: 146, render: (_, row) => tierName(row) },
    { title: "Ngưỡng chi tiêu", width: 114, render: (_, row) => money(row.minimum_spend_vnd) },
    { title: "Cọc cơ bản", width: 80, render: (_, row) => percent(row.base_deposit_percent) },
    { title: "Hạn mức ứng", width: 86, render: (_, row) => money(row.credit_limit_vnd) },
    { title: "Khách hàng", dataIndex: "customers_count", align: "center", width: 76 },
    { title: "Áp dụng cọc", width: 90, render: (_, row) => depositTag(row.deposit_policy_enabled) },
    { title: "Trạng thái", width: 114, render: (_, row) => activeTag(row.is_active) },
    { title: "Thao tác", width: 68, fixed: "right", render: (_, row) => editButton(row.name, () => editTier(row, "tier")) },
  ];

  const riskColumns: TableColumnsType<RiskPolicy> = [
    { title: "Mức rủi ro", width: 175, render: (_, row) => <div className="vip-record-name"><strong>{row.name}</strong><small>{row.code} · Thứ tự {row.priority}</small></div> },
    { title: "Sàn cọc", width: 110, render: (_, row) => row.minimum_deposit_percent == null ? "Chưa duyệt" : percent(row.minimum_deposit_percent) },
    { title: "Phụ thêm (điểm %)", width: 140, render: (_, row) => row.surcharge_percent == null ? "Chưa cấu hình" : Number(row.surcharge_percent).toLocaleString("vi-VN") },
    { title: "Quản lý duyệt", width: 135, render: (_, row) => row.requires_manager_approval ? <Tag color="gold">Bắt buộc</Tag> : "Không bắt buộc" },
    { title: "Trạng thái", width: 140, render: (_, row) => activeTag(row.is_active) },
    { title: "Thao tác", width: 82, render: (_, row) => editButton(row.name, () => setEditor({ kind: "risk", row })) },
  ];

  const codColumns: TableColumnsType<Tier> = [
    { title: "Hạng VIP", width: 175, render: (_, row) => tierName(row) },
    { title: "Hạn mức tổng theo hạng", width: 150, render: (_, row) => money(row.cod_total_limit_vnd) },
    { title: "Tối đa mỗi vận đơn", width: 150, render: (_, row) => money(row.cod_shipment_limit_vnd) },
    { title: "Hiệu lực từ", width: 165, render: (_, row) => row.cod_effective_at || "—" },
    { title: "Trạng thái COD", width: 125, render: (_, row) => row.cod_enabled == null ? <Tag>Chưa cấu hình</Tag> : <Tag color={row.cod_enabled ? "success" : "default"}>{row.cod_enabled ? "Đã bật" : "Đã tắt"}</Tag> },
    { title: "Thao tác", width: 82, render: (_, row) => editButton(`COD của ${row.name}`, () => editTier(row, "cod"), row.cod_enabled == null) },
  ];

  const historyColumns: TableColumnsType<Audit> = [
    { title: "Thời gian", dataIndex: "created_at", width: 170 },
    { title: "Người thực hiện", width: 145, render: (_, row) => row.user_id ? `ID #${row.user_id}` : "—" },
    { title: "Thao tác", width: 190, render: (_, row) => actions[row.action] ?? row.action },
    { title: "Đối tượng", width: 170, render: (_, row) => `${row.entity_type === "VipTier" ? "Hạng VIP" : row.entity_type === "RiskDepositPolicy" ? "Chính sách rủi ro" : row.entity_type}${row.entity_id ? ` #${row.entity_id}` : ""}` },
  ];
  const metrics = [
    { label: "Tổng số hạng VIP", value: tiers.length, detail: "Hạng thành viên đã cấu hình", icon: <CrownOutlined /> },
    { label: "Hạng đang hoạt động", value: activeCount, detail: `Trên ${tiers.length} hạng VIP`, icon: <SafetyCertificateOutlined /> },
    { label: "Khách hàng theo hạng", value: totalCustomers, detail: "Tổng khách của các hạng", icon: <TeamOutlined /> },
    { label: "Cọc cơ bản cao nhất", value: percent(highestDeposit?.base_deposit_percent), detail: highestDeposit?.name ?? "Chưa cấu hình tỷ lệ cọc", icon: <WalletOutlined /> },
  ];

  return <div className="vip-policy-page">
    {contextHolder}
    <header className="vip-policy-hero">
      <Breadcrumb items={[{ title: <Link to="/">Tổng quan</Link> }, { title: "VIP & chính sách đặt cọc" }]} />
      <div className="vip-policy-heading">
        <span className="vip-policy-emblem"><SafetyCertificateOutlined /></span>
        <div><h1>VIP &amp; chính sách đặt cọc</h1><p>Quản lý hạng thành viên, tỷ lệ cọc và hạn mức thu hộ theo hạng.</p></div>
        <Button icon={<ReloadOutlined />} loading={loading} disabled={Boolean(saving)} onClick={() => void load()}>Làm mới</Button>
      </div>
    </header>

    <section aria-label="Tổng quan VIP" className="vip-policy-metrics">
      {metrics.map((metric) => <div key={metric.label} className="vip-policy-metric">
        <span className="vip-policy-metric-icon">{metric.icon}</span>
        <div><span>{metric.label}</span><strong>{loading && !tiers.length ? "—" : metric.value}</strong><small>{metric.detail}</small></div>
      </div>)}
    </section>

    <Alert type="warning" showIcon title="Chính sách chỉ áp dụng khi hạng VIP được bật"
      description="Phụ thêm là điểm phần trăm cộng vào cọc cơ bản VIP; sàn cọc là mức tối thiểu tuyệt đối. Đơn đã phát hành phiếu giữ nguyên snapshot cũ." />

    <Tabs items={[
      { key: "tiers", label: "Hạng VIP", icon: <CrownOutlined />, children: <div className="vip-policy-tab">
        {loading && !tiers.length ? <Skeleton active paragraph={{ rows: 2 }} /> : Boolean(tiers.length) && <section className="vip-policy-tiers" aria-label="Chọn hạng VIP">
          {tiers.map((tier) => {
            const { color, icon } = tierStyle(tier.code);
            return <button type="button" className="vip-policy-tier" key={tier.id} aria-pressed={selected?.id === tier.id} aria-controls="vip-selected-policy" style={{ color }} onClick={() => {
              setSelectedId(tier.id);
              if (window.matchMedia("(max-width: 1150px)").matches) selectedDetails.current?.scrollIntoView({ block: "nearest" });
            }}>
              <span className="vip-policy-tier-head"><span className="vip-tier-icon">{icon}</span><strong>{tier.name}</strong></span>
              <dl><div><dt>Ngưỡng chi tiêu</dt><dd>{money(tier.minimum_spend_vnd)}</dd></div><div><dt>Cọc cơ bản</dt><dd>{percent(tier.base_deposit_percent)}</dd></div></dl>
              <span className="vip-policy-tier-foot"><span>{tier.customers_count} khách hàng</span><span data-active={tier.is_active}>{tier.is_active ? "Đang hoạt động" : "Ngừng hoạt động"}</span></span>
            </button>;
          })}
        </section>}
        <div className="vip-policy-layout">
          <section className="vip-policy-panel">
            <div className="vip-policy-panel-heading"><h2>Danh sách hạng VIP</h2>
              <Input allowClear prefix={<SearchOutlined />} aria-label="Tìm mã hoặc tên hạng VIP" placeholder="Tìm mã, tên hạng VIP…" value={search} onChange={(event) => setSearch(event.target.value)} />
            </div>
            <Table<Tier> size="small" loading={loading} rowKey="id" scroll={{ x: 774 }} pagination={false} dataSource={visibleTiers} columns={tierColumns}
              rowClassName={(row) => selected?.id === row.id ? "vip-policy-row-selected" : ""}
              summary={() => <Table.Summary.Row><Table.Summary.Cell index={0} colSpan={8}>
                Tổng khách theo hạng <strong>{totalCustomers}</strong> · Tổng hạn mức ứng <strong>{money(tiers.reduce((sum, row) => sum + Number(row.credit_limit_vnd || 0), 0))}</strong>
              </Table.Summary.Cell></Table.Summary.Row>} />
          </section>
          <aside className="vip-policy-aside">
            {selected && <section className="vip-policy-panel vip-policy-side-panel" ref={selectedDetails} id="vip-selected-policy" aria-labelledby="vip-selected-policy-title">
              <h2 id="vip-selected-policy-title">Chính sách hạng đang chọn</h2>
              {tierName(selected)}
              <dl className="vip-policy-details">
                <div><dt>Ngưỡng chi tiêu</dt><dd>{money(selected.minimum_spend_vnd)}</dd></div>
                <div><dt>Cọc cơ bản</dt><dd>{percent(selected.base_deposit_percent)}</dd></div>
                <div><dt>Hạn mức ứng</dt><dd>{money(selected.credit_limit_vnd)}</dd></div>
                <div><dt>Áp dụng cọc</dt><dd>{depositTag(selected.deposit_policy_enabled)}</dd></div>
                <div><dt>Trạng thái</dt><dd>{activeTag(selected.is_active)}</dd></div>
              </dl>
              <Button icon={<EditOutlined />} onClick={() => editTier(selected, "tier")}>Chỉnh sửa hạng</Button>
            </section>}
            <section className="vip-policy-panel vip-policy-side-panel">
              <h2><BarChartOutlined /> Phân bổ khách hàng</h2>
              <p className="vip-policy-muted">{totalCustomers} khách hàng theo hạng</p>
              {tiers.map((tier) => {
                const share = totalCustomers ? (tier.customers_count / totalCustomers) * 100 : 0;
                return <div className="vip-policy-distribution" key={tier.id}>
                  <span>{tier.name}</span><strong>{tier.customers_count} · {share.toLocaleString("vi-VN", { maximumFractionDigits: 1 })}%</strong>
                  <Progress percent={share} size="small" showInfo={false} strokeColor={tierStyle(tier.code).color} />
                </div>;
              })}
            </section>
            <details className="vip-policy-panel vip-policy-guide"><summary>Hướng dẫn cấu hình</summary>
              <p>Chọn thẻ hạng để xem chính sách. Mở Chỉnh sửa hạng để cập nhật tỷ lệ cọc, hạn mức ứng và trạng thái.</p>
              <p>Sàn cọc và phụ thêm nằm ở tab Rủi ro đơn. Hạn mức thu hộ nằm ở tab COD theo hạng.</p>
            </details>
          </aside>
        </div>
      </div> },
      { key: "risk", label: "Rủi ro đơn", icon: <WarningOutlined />, children: <section className="vip-policy-panel">
        <div className="vip-policy-panel-heading"><div><h2>Chính sách theo mức rủi ro</h2><p>Sàn cọc, điểm phần trăm phụ thêm và yêu cầu phê duyệt của từng mức.</p></div></div>
        <Table<RiskPolicy> size="small" loading={loading} rowKey="id" pagination={false} dataSource={risks} columns={riskColumns} scroll={{ x: 782 }} />
      </section> },
      { key: "cod", label: "COD theo hạng", icon: <TruckOutlined />, children: <section className="vip-policy-panel">
        <div className="vip-policy-panel-heading"><div><h2>Hạn mức thu hộ theo hạng VIP</h2><p>Hạn mức nội bộ theo hạng. Hãng vận chuyển áp dụng giới hạn riêng.</p></div></div>
        <Table<Tier> size="small" loading={loading} rowKey="id" pagination={false} dataSource={tiers} columns={codColumns} scroll={{ x: 847 }} />
      </section> },
      { key: "history", label: "Lịch sử thay đổi", icon: <HistoryOutlined />, children: <section className="vip-policy-panel">
        <div className="vip-policy-panel-heading"><div><h2>Lịch sử thay đổi chính sách</h2><p>Mở một dòng để xem dữ liệu trước và sau thay đổi.</p></div></div>
        <Table<Audit> size="small" loading={loading} rowKey="id" dataSource={history} columns={historyColumns} scroll={{ x: 700 }}
          expandable={{ expandedRowRender: (row) => <div className="vip-policy-audit">
            <section><strong>Trước thay đổi</strong><pre>{jsonText(row.before_data)}</pre></section>
            <section><strong>Sau thay đổi</strong><pre>{jsonText(row.after_data)}</pre></section>
          </div> }} />
      </section> },
    ]} />

    <Drawer title={editor ? `${editor.kind === "risk" ? "Chỉnh sửa mức rủi ro" : editor.kind === "cod" ? "Chỉnh sửa chính sách COD" : "Chỉnh sửa hạng VIP"} · ${editor.row.name}` : "Chỉnh sửa chính sách"}
      open={Boolean(editor)} size="min(540px, 100vw)" rootClassName="vip-policy-drawer" onClose={() => { if (!saving) closeEditor(); }}
      closable={!saving} keyboard={!saving} mask={{ closable: !saving }}
      footer={<div className="vip-policy-drawer-actions"><Button disabled={Boolean(saving)} onClick={closeEditor}>Hủy</Button>
        <Button type="primary" loading={Boolean(saving)} disabled={!editor || (editor.kind === "cod" && editor.row.cod_enabled == null)} onClick={() => void submit()}>Lưu thay đổi</Button>
      </div>}>
      {editorError && <Alert className="vip-policy-save-error" type="error" showIcon title={editorError} />}
      {editor && <Form layout="vertical" disabled={Boolean(saving)}>
        {editor.kind === "tier" && <TierFields row={editor.row} onChange={(values) => setEditor({ ...editor, row: { ...editor.row, ...values } })} />}
        {editor.kind === "risk" && <RiskFields row={editor.row} onChange={(values) => setEditor({ ...editor, row: { ...editor.row, ...values } })} />}
        {editor.kind === "cod" && <CodFields row={editor.row} onChange={(values) => setEditor({ ...editor, row: { ...editor.row, ...values } })} />}
      </Form>}
    </Drawer>
  </div>;
};

function NumberField({ id, label, value, onChange, max, unit, integer, placeholder, disabled }: {
  id: string; label: string; value?: number | null; onChange: (value: number | null) => void;
  max?: number; unit?: string; integer?: boolean; placeholder?: string; disabled?: boolean;
}) {
  return <Form.Item label={label} htmlFor={id}>
    <InputNumber id={id} min={0} max={max} value={value} onChange={onChange} suffix={unit} precision={integer ? 0 : undefined}
      placeholder={placeholder} disabled={disabled} controls={false} />
  </Form.Item>;
}

function ToggleField({ id, label, value, onChange, disabled }: {
  id: string; label: string; value: boolean; onChange: (value: boolean) => void; disabled?: boolean;
}) {
  return <div className="vip-policy-toggle"><label htmlFor={id}>{label}</label><Switch id={id} checked={value} onChange={onChange} disabled={disabled} /></div>;
}

function TierFields({ row, onChange }: { row: Tier; onChange: (values: Partial<VipTier>) => void }) {
  return <>
    <fieldset className="vip-policy-fieldset"><legend>Thông tin hạng</legend>
      <div className="vip-policy-form-grid">
        <Form.Item label="Mã hạng" htmlFor="vip-edit-code"><Input id="vip-edit-code" value={row.code} onChange={(event) => onChange({ code: event.target.value })} /></Form.Item>
        <Form.Item label="Tên hạng" htmlFor="vip-edit-name"><Input id="vip-edit-name" value={row.name} onChange={(event) => onChange({ name: event.target.value })} /></Form.Item>
        <NumberField id="vip-edit-priority" label="Thứ tự" value={row.priority} onChange={(value) => onChange({ priority: Number(value) })} />
        <NumberField id="vip-edit-spend" label="Ngưỡng chi tiêu" value={row.minimum_spend_vnd} onChange={(value) => onChange({ minimum_spend_vnd: Number(value) })} unit="₫" />
      </div>
    </fieldset>
    <fieldset className="vip-policy-fieldset"><legend>Chính sách đặt cọc</legend>
      <div className="vip-policy-form-grid">
        <NumberField id="vip-edit-deposit" label="Tỷ lệ cọc cơ bản" value={row.base_deposit_percent} onChange={(value) => onChange({ base_deposit_percent: value })} max={100} unit="%" />
        <NumberField id="vip-edit-credit" label="Hạn mức ứng" value={row.credit_limit_vnd} onChange={(value) => onChange({ credit_limit_vnd: value })} unit="₫" />
      </div>
    </fieldset>
    <fieldset className="vip-policy-fieldset"><legend>Trạng thái chính sách</legend>
      <ToggleField id="vip-edit-default" label="Hạng mặc định" value={row.is_default} onChange={(value) => onChange({ is_default: value })} />
      <ToggleField id="vip-edit-deposit-enabled" label="Áp dụng cọc" value={row.deposit_policy_enabled} onChange={(value) => onChange({ deposit_policy_enabled: value })} />
      <ToggleField id="vip-edit-active" label="Đang hoạt động" value={row.is_active} onChange={(value) => onChange({ is_active: value })} />
    </fieldset>
  </>;
}

function RiskFields({ row, onChange }: { row: RiskPolicy; onChange: (values: Partial<RiskPolicy>) => void }) {
  return <>
    <fieldset className="vip-policy-fieldset"><legend>Thông tin mức rủi ro</legend>
      <Form.Item label="Mã mức rủi ro"><Tag>{row.code}</Tag></Form.Item>
      <div className="vip-policy-form-grid">
        <Form.Item label="Tên mức rủi ro" htmlFor="vip-risk-name"><Input id="vip-risk-name" value={row.name} onChange={(event) => onChange({ name: event.target.value })} /></Form.Item>
        <NumberField id="vip-risk-priority" label="Thứ tự" value={row.priority} onChange={(value) => onChange({ priority: Number(value) })} />
      </div>
    </fieldset>
    <fieldset className="vip-policy-fieldset"><legend>Điều kiện đặt cọc</legend>
      <div className="vip-policy-form-grid">
        <NumberField id="vip-risk-minimum" label="Sàn cọc" value={row.minimum_deposit_percent} onChange={(value) => onChange({ minimum_deposit_percent: value })} max={100} unit="%" placeholder="Chưa duyệt" />
        <NumberField id="vip-risk-surcharge" label="Phụ thêm" value={row.surcharge_percent} onChange={(value) => onChange({ surcharge_percent: value })} max={100} unit="điểm %" placeholder="Chưa cấu hình" />
      </div>
      <ToggleField id="vip-risk-approval" label="Yêu cầu quản lý phê duyệt" value={row.requires_manager_approval} onChange={(value) => onChange({ requires_manager_approval: value })} />
      <ToggleField id="vip-risk-active" label="Đang hoạt động" value={row.is_active} onChange={(value) => onChange({ is_active: value })} />
    </fieldset>
  </>;
}

function CodFields({ row, onChange }: { row: Tier; onChange: (values: Partial<VipCodTier>) => void }) {
  const disabled = row.cod_enabled == null;
  return <fieldset className="vip-policy-fieldset"><legend>Hạn mức và hiệu lực COD</legend>
    <div className="vip-policy-form-grid">
      <NumberField id="vip-cod-total" label="Hạn mức tổng theo hạng" value={row.cod_total_limit_vnd} onChange={(value) => onChange({ cod_total_limit_vnd: value })} max={50_000_000} unit="₫" integer disabled={disabled} />
      <NumberField id="vip-cod-shipment" label="Tối đa mỗi vận đơn" value={row.cod_shipment_limit_vnd} onChange={(value) => onChange({ cod_shipment_limit_vnd: value })} max={50_000_000} unit="₫" integer disabled={disabled} />
    </div>
    <Form.Item label="Hiệu lực từ" htmlFor="vip-cod-effective"><Input id="vip-cod-effective" value={row.cod_effective_at ?? ""} placeholder="YYYY-MM-DD HH:mm:ss" disabled={disabled} onChange={(event) => onChange({ cod_effective_at: event.target.value })} /></Form.Item>
    <ToggleField id="vip-cod-enabled" label="Bật COD" value={Boolean(row.cod_enabled)} onChange={(value) => onChange({ cod_enabled: value })} disabled={disabled} />
  </fieldset>;
}
