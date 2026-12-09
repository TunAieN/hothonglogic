import { Alert, Button, Empty, Modal, Tag } from 'antd';
import { useState } from 'react';
import { caseRequest, date, departments, money, sourceStatus, type CaseDetail } from './api';
import { InvestigationDetails } from './InvestigationPanel';

export function SupportSourceSummary({ value: c, compact = false }: { value: CaseDetail; compact?: boolean }) {
  const [section, setSection] = useState<string>();
  const [live, setLive] = useState<CaseDetail>();
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const d = c.investigation, f = d?.finance;
  const showFinance = !!f && (!compact || ['refund', 'compensate'].includes(c.resolution?.plan || '') || Number(c.resolution?.compensation_limit_vnd || 0) > 0 || c.type === 'refund' || c.refunds.length > 0 || c.transactions.length > 0 || ['payment_issue', 'fee_dispute'].includes(c.group || '') || [f.confirmed_vnd, f.refunded_vnd, f.available_vnd, f.proposed_refund_vnd, f.approved_refund_vnd, f.credited_refund_vnd].some(value => Number(value) > 0));
  const refresh = async () => { setLoading(true); setError(''); try { setLive((await caseRequest<{case:CaseDetail}>(`/${c.id}`)).case); } catch(reason) { setError(reason instanceof Error ? reason.message : 'Không tải được dữ liệu nguồn.'); } finally { setLoading(false); } };
  const titles: Record<string, string> = { order: 'Chi tiết đơn hàng và sản phẩm', tracking: 'Chi tiết vận đơn và kiện hàng', warehouse: 'Chi tiết đối chiếu kho', finance: 'Chi tiết thanh toán và nghĩa vụ', history: 'Chi tiết giao nhận' };
  const fact = (label: string, value: React.ReactNode) => <div className="csr-fact" key={label}><span>{label}</span><strong>{value}</strong></div>;
  const work = (c.work_items || []).filter(w => !['completed', 'rejected'].includes(w.status));
  return <aside className={`csr-source${compact ? ' csf-source-compact' : ''}`} aria-label="Thông tin đối chiếu"><section><header><h3>{compact ? 'Thông tin đơn hàng' : 'Hồ sơ nguồn'}</h3><Button type="link" onClick={() => (setLive(undefined),setSection('order'))}>Chi tiết</Button></header>
    {fact('Đơn liên quan', c.order?.order_code || 'Chưa liên kết')}{compact && fact('Nhân viên mua', c.purchase_assignment?.owner?.name || 'Chưa phân công')}{fact('Trạng thái đơn', sourceStatus(c.order?.status))}
    {fact('Vận đơn', d?.trackings.length ? `${d.trackings[0].tracking_number}${d.trackings.length > 1 ? ` và ${d.trackings.length - 1} vận đơn` : ''}` : d?.vn_packages[0]?.tracking_number_snapshot || d?.cn_packages[0]?.tracking_number || 'Chưa ghi nhận')}
    {fact('Kho có mốc nhận', d?.vn_packages.find(p => p.received_at || p.scanned_at)?.warehouse || d?.cn_packages.find(p => p.received_at)?.warehouse || 'Chưa đủ mốc nguồn')}
    <div className="csr-source-links"><Button onClick={() => (setLive(undefined),setSection('tracking'))}>Vận đơn / kiện</Button><Button onClick={() => (setLive(undefined),setSection('warehouse'))}>Đối chiếu kho</Button><Button onClick={() => (setLive(undefined),setSection('history'))}>Giao nhận</Button>{f && !showFinance && <Button onClick={() => (setLive(undefined),setSection('finance'))}>Thanh toán</Button>}</div></section>
    {f && showFinance && <section><header><h3>Thông tin tài chính</h3><Button type="link" onClick={() => (setLive(undefined),setSection('finance'))}>Chi tiết</Button></header>{fact('Đã thu xác nhận', money(f.confirmed_vnd))}{!compact && fact('Đã dùng số dư', money(f.wallet_applied_vnd))}{fact('Đã hoàn', money(f.refunded_vnd))}{fact('Có thể xem xét', money(f.available_vnd))}{!compact && <>{fact('Đề xuất', money(f.proposed_refund_vnd))}{fact('Được duyệt', money(f.approved_refund_vnd))}{fact('Đã ghi có ví', money(f.credited_refund_vnd))}</>}<p className="csr-hint">Khoản có thể xem xét là hạn mức đối chiếu, chưa phải tiền được duyệt hoàn.</p></section>}
    {!compact && <><section><h3>Người chịu trách nhiệm</h3>{fact('CSKH quản lý', c.assignee?.name || 'Chưa tiếp nhận')}{fact('Người mua chính', c.purchase_assignment?.owner?.name || 'Chưa phân công')}{c.purchase_assignment?.owner && !c.purchase_assignment.available && <Tag color="warning">Cần điều phối người mua</Tag>}{fact('Hạn hồ sơ', date(c.due_at))}</section>
    <section><h3>Công việc liên quan <small>({work.length})</small></h3>{work.length ? work.slice(0, 3).map(w => <div className="csr-side-work" key={w.id}><strong>{w.title}</strong><span>{departments[w.department]} · {w.assignee_name || 'Hàng đợi bộ phận'}</span></div>) : <p className="csr-hint">Chưa có công việc đang chờ.</p>}{work.length > 3 && <p className="csr-hint">Còn {work.length - 3} việc; xem tại bước tương ứng.</p>}</section>
    </>}<Modal className="csr-secondary" centered width={1000} aria-label={titles[section || ''] || 'Chi tiết dữ liệu nguồn'} title={titles[section || '']} open={!!section} onCancel={() => setSection(undefined)} footer={<><Button loading={loading} onClick={() => void refresh()}>Làm mới dữ liệu nguồn</Button><Button type="primary" onClick={() => setSection(undefined)}>Quay lại hồ sơ</Button></>} destroyOnHidden>{error && <Alert type="error" title={error} />}{d ? <>{!!d.conflicts.length && <Alert type="warning" title="Dữ liệu cần đối chiếu" description={d.conflicts.join(' ')} />}<InvestigationDetails value={live || c} friendly section={section || 'order'} /></> : <Empty description="Chưa có dữ liệu nguồn để đối chiếu" />}</Modal>
  </aside>;
}
