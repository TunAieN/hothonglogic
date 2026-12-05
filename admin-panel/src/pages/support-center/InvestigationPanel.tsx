import { Alert, Button, Collapse, Empty, Modal, Space, Spin, Steps, Tag } from 'antd';
import { useState } from 'react';
import { Link } from 'react-router';
import { caseRequest, sourceStatus, date, departments, money, statuses, type CaseDetail, type WorkItem } from './api';

export type ProcedureStep = { key: string; title: string; department?: string; kind?: string; instruction: string; evidence: string; completion: string; done: boolean; unlocked: boolean; can_act: boolean; work: WorkItem[] };
export type Procedure = { key: string; title: string; steps: ProcedureStep[]; current: string; manager?: {id: number; name: string}; intake_owner: string; can_manage: boolean; verification_complete: boolean; closed: boolean };

export type Source = { table: string; id: number; updated_at?: string; url: string; verification: string };
type Row = { id: number; source: Source; updated_at?: string };
export type Guidance = {
  stage: string; certainty: string; severity: string; plan: string; reason: string; met: string[]; missing: string[]; departments: string[];
  workflow_step: number; waiting_for: string[]; evidence_needed: string[];
  suggested_work: { kind: string; department: string; title: string; existing_work_id?: number }[];
  allowed_actions: { key: string; label: string; reason: string }[]; blocked_actions: { key: string; label: string; reason: string }[];
};
export type Finance = {
  confirmed_vnd: number; wallet_applied_vnd: number; deposit_confirmed_vnd: number; deposit_required_vnd?: number; product_total_vnd?: number;
  exchange_rate?: string; voucher_due_vnd: number; outstanding_vnd: number; refunded_vnd: number; proposed_refund_vnd: number;
  approved_refund_vnd: number; credited_refund_vnd: number; reversed_vnd: number; compensation_proposed_vnd: number; compensation_credited_vnd: number;
  reserved_vnd: number; deductions_vnd: number; available_vnd: number; wallet_balance_vnd: number; formula: string;
  vouchers: (Row & { voucher_code: string; status: string; voucher_type: string; total_amount: number; paid_amount: number; remaining_vnd: number;
    items: { id: number; item_type: string; description: string; amount: number }[];
    transactions: { id: number; transaction_code: string; amount: number; payment_method: string; status: string; received_at?: string }[] })[];
};
export type Investigation = {
  procedure?: Procedure;
  observed_at: string; conflicts: string[]; guidance: Guidance; finance?: Finance | null;
  order?: Row & { order_code: string; status: string; created_at?: string; submitted_at?: string };
  items: (Row & { product_name: string; color?: string; size?: string; quantity: number; purchased_quantity?: number; declared_quantity?: number | null; received_quantity?: number })[];
  purchases: (Row & { platform: string; external_order_code: string; shop_name?: string; shop_id?: string; status: string; purchased_at?: string; confirmed_at?: string; confirmed_by?: number })[];
  trackings: (Row & { tracking_number: string; carrier?: string; status: string; dispatched_at?: string; items: { order_item_id: number; quantity: number }[] })[];
  cn_packages: (Row & { tracking_number: string; status: string; warehouse?: string; received_at?: string; scanned_by?: string; receiver_name?: string;
    batches: { id: number; batch_code: string; status: string; departed_at?: string; arrived_at?: string; carrier_name?: string; transport_code?: string }[] })[];
  vn_packages: (Row & { tracking_number_snapshot: string; warehouse?: string; scanned_at?: string; received_at?: string; inspection_status: string; item_inspection_status: string; physical_condition: string; error_resolution_status: string; delivery_status?: string;
    items: { order_item_id: number; expected_quantity?: number; received_quantity?: number; missing_quantity?: number; damaged_quantity?: number; good_quantity?: number; discrepancy_type?: string }[] })[];
  receipts: (Row & { batch_code: string; status: string; expected: number; received: number; warehouse?: string; missing: { id: number; tracking_number: string; state: string }[] })[];
  deliveries: (Row & { status: string; shipments: { id: number; carrier_code: string; tracking_number: string; status: string; events: { id: number; carrier_status: string; description?: string; location?: string; occurred_at?: string }[] }[] })[];
  source_evidence: { id: number; package_id: number; name: string; category: string; mime: string; source: Source }[];
  related_cases: { id: number; code: string; title: string; status: string }[];
  candidates: { order_id: number; order_code: string; tracking_number: string; verification: string; reason: string; url: string }[];
};
const stageLabels: Record<string, string> = { operational_incident: 'Điều tra sự cố mua hàng / vận chuyển', china_warehouse: 'Đã nhận tại kho Trung Quốc', last_mile: 'Đang giao nội địa / phát hàng', order_change: 'Kiểm tra thay đổi đơn', delivery_change: 'Kiểm tra giao nhận', payment_issue: 'Kiểm tra thanh toán', fee_dispute: 'Đối chiếu phí', delivery_delay: 'Tra cứu hành trình', not_received: 'Tra soát chưa nhận hàng', consultation: 'Tư vấn và hướng dẫn', account_service: 'Dịch vụ và tài khoản', unknown: 'Chưa đủ dữ liệu để xác định', before_purchase: 'Chưa ghi nhận mua hàng', purchased: 'Đã xác nhận mua', purchase_unconfirmed: 'Đang xác minh mua hàng', dispatched: 'Đã có vận đơn / kiện', international: 'Có mốc vận chuyển quốc tế', vietnam_warehouse: 'Có mốc nhận tại kho Việt Nam', delivered: 'Đã ghi nhận giao khách', cn_unmatched: 'Chưa xác minh chủ kiện', cn_linked: 'Đã liên kết đơn nguồn', package_reconciliation: 'Đối chiếu kiện trong lô', damage_inspection: 'Kiểm hư hỏng', item_reconciliation: 'Đối chiếu sản phẩm', financial_review: 'Đối soát tài chính' };
const plans: Record<string, string> = { investigate: 'Tiếp tục xác minh', cancel: 'Xem xét hủy sau quyết toán', return: 'Xác minh phương án trả hàng', refund: 'Xem xét hoàn phần đủ điều kiện' };
function Origin({ value }: { value: Source }) { return <small className="sc-origin"><Link to={value.url}>Nguồn {value.table} #{value.id} ↗</Link> · {date(value.updated_at)} · Bản ghi nguồn, cần xác minh nghiệp vụ</small>; }
const number = (value?: number | null) => value == null ? 'Chưa xác minh' : value.toLocaleString('vi-VN');

export function FinanceSummary({ value: f }: { value?: Finance | null }) {
  if (!f) return <Alert type="info" title="Chưa có dữ liệu tài chính được phép xem hoặc chưa liên kết đơn." />;
  const metrics = [['Đã thu xác nhận', f.confirmed_vnd], ['Số dư đã áp dụng riêng', f.wallet_applied_vnd], ['Cọc thực nhận', f.deposit_confirmed_vnd], ['Còn phải thanh toán', f.outstanding_vnd], ['Đã hoàn (mọi phương thức)', f.refunded_vnd], ['Còn có thể xem xét', f.available_vnd], ['Đề xuất hoàn còn hiệu lực', f.proposed_refund_vnd], ['Hoàn đã được duyệt', f.approved_refund_vnd], ['Đã ghi có ví từ hoàn', f.credited_refund_vnd], ['Đang giữ chỗ (gồm phí)', f.reserved_vnd], ['Khấu trừ đã đề xuất', f.deductions_vnd], ['Bồi thường đề xuất riêng', f.compensation_proposed_vnd], ['Bồi thường đã ghi có', f.compensation_credited_vnd], ['Đã đảo ghi có', f.reversed_vnd], ['Số dư ví hiện tại', f.wallet_balance_vnd]] as const;
  return <section className="sc-investigation"><h3>Tài chính từ chứng từ thực tế</h3><div className="sc-observation-grid">{metrics.map(([label, value]) => <div key={label}><small>{label}</small><strong>{money(value)}</strong></div>)}</div><p>Tiền hàng theo đơn đã chốt: {f.product_total_vnd == null ? 'Chưa xác minh' : money(f.product_total_vnd)} · Tỷ giá khóa: {f.exchange_rate || 'Chưa có khóa nguồn'} · Cọc yêu cầu: {f.deposit_required_vnd == null ? 'Chưa có dữ liệu' : money(f.deposit_required_vnd)}</p><p className="sc-formula">{f.formula}</p><Collapse size="small" items={[{ key: 'vouchers', label: `Phiếu và giao dịch nguồn (${f.vouchers.length})`, children: <div className="sc-observation-list">{f.vouchers.map(v => <article key={v.id}><strong>{v.voucher_code} · {v.status}</strong><p>Phải trả {money(v.total_amount)} · Đã ghi trên phiếu {money(v.paid_amount)} · Còn {money(v.remaining_vnd)}</p>{v.items.map(i => <p key={i.id}>{i.description} ({i.item_type}): {money(i.amount)}</p>)}{v.transactions.map(t => <p key={t.id}>{t.transaction_code} · {t.payment_method} · {t.status} · {money(t.amount)} · {date(t.received_at)}</p>)}<Origin value={v.source} /></article>)}</div> }]} /></section>;
}

function InvestigationDetails({ value: c, section }: { value: CaseDetail; section: string }) {
  const d = c.investigation;
  if (!d) return <Alert type="info" title="Chưa tải được dữ liệu tổng hợp. Mở lại hồ sơ để lấy dữ liệu nguồn mới nhất." />;
  return <section className="sc-investigation"><header><h3>Dữ liệu hệ thống tự động xác minh</h3><small>Đọc lúc {date(d.observed_at)}</small></header>
    {!!d.conflicts.length && <Alert type="warning" showIcon title="Cần xác minh dữ liệu mâu thuẫn" description={<ul>{d.conflicts.map(text => <li key={text}>{text}</li>)}</ul>} />}
    <p><Tag color="blue">{stageLabels[d.guidance.stage] || d.guidance.stage}</Tag><Tag>{d.guidance.certainty === 'source_observed' ? 'Có mốc nguồn' : 'Cần xác minh thêm'}</Tag></p>
    {d.order ? <><p><Link to={d.order.source.url}>{d.order.order_code} ↗</Link> · {d.order.status} · Tạo {date(d.order.created_at)}</p><Origin value={d.order.source} /></> : <p>Chưa có đơn liên kết đủ điều kiện đối chiếu.</p>}
    <Collapse size="small" defaultActiveKey={[section === 'order' ? 'purchase' : section === 'warehouse' ? 'receipt' : section === 'history' ? 'delivery' : section]} items={[
      { key: 'purchase', label: `Mua hàng & sản phẩm (${d.items.length} SKU · ${d.purchases.length} đơn nguồn)`, children: <div className="sc-observation-list">{d.purchases.map(p => <article key={p.id}><strong>{p.platform} · {p.external_order_code}</strong><p>{p.shop_name || 'Chưa có shop'} · {p.shop_id || 'Chưa có mã shop'} · {sourceStatus(p.status)}</p><p>Mua {date(p.purchased_at)} · Xác nhận {date(p.confirmed_at)} · Nhân viên #{p.confirmed_by || '—'}</p><Origin value={p.source} /></article>)}{d.items.map(i => <article key={i.id}><strong>#{i.id} · {i.product_name} · {i.color} / {i.size}</strong><p>Đặt {number(i.quantity)} · Mua xác nhận {number(i.purchased_quantity)} · Khai tại kiện CN {number(i.declared_quantity)} · Kiểm VN {number(i.received_quantity)}</p><Origin value={i.source} /></article>)}</div> },
      { key: 'tracking', label: `Vận đơn & kiện (${d.trackings.length} vận đơn · ${d.cn_packages.length} CN · ${d.vn_packages.length} VN)`, children: <div className="sc-observation-list">{d.trackings.map(t => <article key={`t${t.id}`}><strong>{t.tracking_number} · {t.carrier || 'Chưa có hãng'}</strong><p>{t.status} · Shop phát {date(t.dispatched_at)}</p><Origin value={t.source} /></article>)}{d.cn_packages.map(p => <article key={`c${p.id}`}><strong>CN #{p.id} · {p.tracking_number}</strong><p>{sourceStatus(p.status)} · {p.warehouse} · Nhận {date(p.received_at)} · {p.scanned_by || 'Chưa có người quét'}</p>{p.batches.map(b => <p key={b.id}>Lô {b.batch_code} · {b.status} · Xuất {date(b.departed_at)} · Đến VN {date(b.arrived_at)} · {b.carrier_name} {b.transport_code}</p>)}<Origin value={p.source} /></article>)}{d.vn_packages.map(p => <article key={`v${p.id}`}><strong>VN #{p.id} · {p.tracking_number_snapshot}</strong><p>{p.warehouse} · Quét {date(p.scanned_at)} · Nhập chính thức {date(p.received_at)}</p><p>Kiểm {sourceStatus(p.inspection_status)} · {sourceStatus(p.item_inspection_status)} · {sourceStatus(p.physical_condition)} · Lỗi {sourceStatus(p.error_resolution_status)} · Giao {p.delivery_status || 'Chưa xác minh'}</p>{p.items.map((i, ix) => <p key={ix}>SKU #{i.order_item_id}: dự kiến {number(i.expected_quantity)}, nhận {number(i.received_quantity)}, thiếu {number(i.missing_quantity)}, hỏng {number(i.damaged_quantity)}, nguyên vẹn {number(i.good_quantity)} · {i.discrepancy_type}</p>)}<Origin value={p.source} /></article>)}</div> },
      { key: 'receipt', label: `Đối chiếu lô (${d.receipts.length})`, children: d.receipts.length ? <div className="sc-observation-list">{d.receipts.map(r => <article key={r.id}><strong>{r.batch_code} · {r.warehouse} · {sourceStatus(r.status)}</strong><p>Dự kiến {r.expected} · Quét nhận {r.received} · Chưa nhận {r.missing.length}</p>{r.missing.map(p => <p key={p.id}><Link to={`/china-warehouse?package=${p.id}`}>{p.tracking_number} ↗</Link> · {p.state}</p>)}<Origin value={r.source} /></article>)}</div> : <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có phiếu nhận liên quan" /> },
      { key: 'delivery', label: `Giao nhận cuối & lịch sử (${d.deliveries.length})`, children: <div className="sc-observation-list">{d.deliveries.map(r => <article key={r.id}><strong>Yêu cầu giao #{r.id} · {sourceStatus(r.status)}</strong>{r.shipments.map(s => <div key={s.id}><p>{s.carrier_code} · {s.tracking_number} · {sourceStatus(s.status)}</p>{s.events.map(e => <p key={e.id}>{date(e.occurred_at)} · {e.location} · {sourceStatus(e.carrier_status)} · {e.description}</p>)}</div>)}<Origin value={r.source} /></article>)}</div> },
      { key: 'related', label: `Hồ sơ liên quan (${d.related_cases.length})`, children: d.related_cases.map(r => <p key={r.id}><Link to={`/support-center?case=${r.id}`}>{r.code} ↗</Link> · {r.title} · {statuses[r.status] || r.status}</p>) },
    ]} />
    {!!d.candidates.length && <Alert type="info" title="Gợi ý đối khớp; chưa xác nhận chủ kiện" description={d.candidates.map((candidate, i) => <p key={i}><Link to={candidate.url}>{candidate.order_code} ↗</Link> · {candidate.tracking_number} · {candidate.reason}</p>)} />}
    {section === 'finance' && <FinanceSummary value={d.finance} />}
  </section>;
}

export function InvestigationPanel({ value: c }: { value: CaseDetail }) {
  const [section, setSection] = useState<string>();
  const [live, setLive] = useState<CaseDetail>();
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const d = c.investigation;
  if (!d) return <Alert type="info" title="Mở lại hồ sơ để tải dữ liệu nguồn." />;
  const titles: Record<string, string> = { order: 'Chi tiết đơn hàng', tracking: 'Chi tiết vận đơn và kiện hàng', warehouse: 'Chi tiết kiểm kho', finance: 'Chi tiết chứng từ và giao dịch', history: 'Lịch sử nguồn' };
  const open = (key: string) => { setSection(key); setLive(undefined); setLoading(true); setError(''); void caseRequest<{ case: CaseDetail }>(`/${c.id}`).then(result => setLive(result.case)).catch(e => setError(e.message)).finally(() => setLoading(false)); };
  return <section className="sc-source-overview"><h3>Thông tin để quyết định</h3><p>{d.trackings.length} vận đơn · {d.cn_packages.length} kiện CN · {d.vn_packages.length} kiện VN · {stageLabels[d.guidance.stage] || 'Cần xác minh nguồn'}</p>
    {!!d.conflicts.length && <Alert type="warning" title="Dữ liệu cần đối chiếu" description={d.conflicts.join(' ')} />}
    {d.finance && <p>Đã thu xác nhận <strong>{money(d.finance.confirmed_vnd)}</strong> · Trần có thể xem xét <strong>{money(d.finance.available_vnd)}</strong> · Chưa phải khoản được duyệt hoàn.</p>}
    <Space wrap>{Object.entries(titles).filter(([key]) => key !== 'finance' || d.finance).map(([key, title]) => <Button key={key} onClick={() => open(key)}>{title}</Button>)}</Space>
    <Modal title={section ? titles[section] : ''} open={!!section} onCancel={() => setSection(undefined)} footer={<Button onClick={() => setSection(undefined)}>Đóng chi tiết nguồn</Button>} centered width={960} destroyOnHidden className="sc-source-modal">{error ? <Alert type="error" title={error} /> : loading ? <Spin /> : section && <InvestigationDetails key={section} value={live || c} section={section} />}</Modal>
  </section>;
}

export function GuidancePanel({ value: c, onAction, onWork }: { value: CaseDetail; onAction: (tab: string) => void; onWork: (work: Guidance['suggested_work'][number]) => void }) {
  const g = c.investigation?.guidance;
  if (!g) return null;
  const allowed = (key: string) => g.allowed_actions.some(a => a.key === key);
  return <section className="sc-guidance"><Steps size="small" current={g.workflow_step} items={['Kiểm tra dữ liệu', 'Xác minh', 'Chọn phương án', 'Gửi phê duyệt', 'Thực hiện', 'Hoàn tất'].map(title => ({ title }))} />
    <h3>Hệ thống đề xuất xử lý</h3><p><Tag color={g.certainty === 'needs_verification' ? 'orange' : 'blue'}>{stageLabels[g.stage] || g.stage}</Tag><strong>{plans[g.plan] || g.plan}</strong></p><p>{g.reason}</p><p>Bộ phận phối hợp: {g.departments.map(d => departments[d] || (d === 'operations' ? 'Vận hành' : d)).join(' · ')}</p>
    {!!g.waiting_for.length && <Alert type="warning" title="Hồ sơ đang chờ" description={g.waiting_for.join(' · ')} />}
    <Space wrap>{g.suggested_work.map((w, i) => <Button key={i} disabled={!allowed('create_work') || !!w.existing_work_id} onClick={() => onWork(w)}>{w.existing_work_id ? `Đang có công việc #${w.existing_work_id}` : w.kind === 'shop_verification' ? 'Giao việc xác minh với shop' : w.title}</Button>)}<Button onClick={() => onAction('info')}>Kiểm tra dữ liệu nguồn</Button>{allowed('propose_refund') && <Button onClick={() => onAction('refunds')}>Xem căn cứ tài chính</Button>}</Space>
    <Collapse size="small" items={[{ key: 'conditions', label: `Điều kiện & chứng cứ (${g.missing.length} cần bổ sung)`, children: <><strong>Đã đáp ứng</strong><ul>{g.met.map(t => <li key={t}>{t}</li>)}</ul><strong>Cần bổ sung</strong><ul>{g.missing.map(t => <li key={t}>{t}</li>)}</ul><strong>Chứng cứ cần kiểm</strong><ul>{g.evidence_needed.map(t => <li key={t}>{t}</li>)}</ul><strong>Chưa được phép</strong><ul>{g.blocked_actions.map(t => <li key={t.key}>{t.label}: {t.reason}</li>)}</ul></> }]} />
  </section>;
}
