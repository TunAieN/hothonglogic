import { ApprovalPanel } from './ApprovalPanel';
import { Alert, Button, Card, Form, Input, InputNumber, Modal, Select, Space, Tag } from 'antd';
import { useEffect, useState, type ReactNode } from 'react';
import { caseRequest, date, departments, money, type CaseDetail, type WorkItem } from './api';
import type { ProcedureStep } from './InvestigationPanel';
import { ProposalWorkspace, VerificationSummary } from './ProposalWorkspace';
import { EvidenceGallery } from './EvidenceGallery';
import { ActionEvidencePicker } from './ActionEvidencePicker';
import { CooperationWorkForm } from './CooperationWorkForm';

type Props = { value: CaseDetail; busy: boolean; permissions: string[]; actorId?: number; run: (work: () => Promise<unknown>) => Promise<void>; onDirtyChange?: (value: boolean) => void; intake: ReactNode; conclusion: ReactNode; publicPlan?: ReactNode; onFinance: () => void; onMessages: () => void };
const dept = (key?: string) => key ? departments[key] || (key === 'operations' ? 'Vận chuyển / vận hành' : key) : 'Người có thẩm quyền';
const states: Record<string, string> = { pending: 'Đã giao, chưa thực hiện', verifying: 'Đang xác minh', waiting_shop: 'Chờ shop', waiting_partner: 'Chờ đối tác', accepted: 'Đã có phản hồi chấp nhận', rejected: 'Từ chối có căn cứ', reshipping: 'Đang gửi bù', received: 'Bổ sung đã nhận', returned: 'Đã bàn giao trả', completed: 'Hoàn tất công việc' };
const plans: Record<string, string> = { explain: 'Giải thích có căn cứ, không điều chỉnh tiền/hàng', source_update: 'Thay đổi tại nghiệp vụ nguồn sau phê duyệt', investigate: 'Tiếp tục xác minh (chưa trình thực hiện)', cancel: 'Hủy khi nguồn đủ điều kiện', return: 'Trả hàng theo điều kiện shop', refund: 'Hoàn phần đủ điều kiện', compensate: 'Bồi thường có ngân sách riêng', exchange: 'Đổi hàng', reship: 'Gửi bổ sung', continue_delivery: 'Tiếp tục giao theo thỏa thuận', reject_claim: 'Từ chối có căn cứ' };
const causes = { unknown: 'Chưa kết luận', customer_request: 'Khách thay đổi nhu cầu', shop_shortage: 'Đã xác minh shop thiếu / sai', packing: 'Đóng gói', cn_inspection: 'Kiểm nhận tại TQ', transport_loss: 'Thất lạc vận chuyển', wrong_receipt: 'Sai thông tin nhận', damage: 'Hư hỏng', shop_cancel_accepted: 'Shop xác nhận đồng ý hủy', shop_cancel_rejected: 'Shop xác nhận từ chối hủy' };
const parties = { unknown: 'Chưa xác định trách nhiệm', shop: 'Shop', china_warehouse: 'Kho TQ', vietnam_warehouse: 'Kho VN', carrier: 'Đơn vị vận chuyển', customer: 'Khách', viettrung: 'VietTrung', domestic_delivery: 'Giao nội địa' };
const opts = (o: Record<string, string>) => Object.entries(o).map(([value, label]) => ({ value, label }));

export function ProcedureSummary({ value: c, onOpen }: { value: CaseDetail; onOpen: () => void }) {
  const p = c.investigation?.procedure;
  if (!p) return null;
  const current = p.steps.find(s => s.key === p.current);
  const next = p.steps[p.steps.findIndex(s => s.key === p.current) + 1];
  const work = current?.work.find(w => !['completed', 'rejected'].includes(w.status));
  const mine = current?.work.length ? current.work.some(w => w.can_act) : current?.can_act;
  return <section className="sc-procedure-summary"><div><strong>{p.title}</strong><p>{c.module === 'incidents' ? 'Người phụ trách' : 'CSKH quản lý'}: {p.manager?.name || 'Chưa phân công'} · {p.steps.filter(s => s.done).length}/{p.steps.length} bước đã xử lý</p></div><div><small>Việc tiếp theo</small><strong>{p.closed ? 'Đã kết thúc; tra cứu kết quả và lịch sử' : current?.title}</strong><p>{dept(current?.department)} · {work?.assignee_name || 'Chưa giao cá nhân'}</p><small>{mine ? 'Bạn có quyền thực hiện bước này.' : 'Bạn theo dõi; chờ người/bộ phận phụ trách.'} Làm xong chuyển: {next?.title || 'Kết thúc hồ sơ'}</small></div><Button onClick={onOpen}>Xem bước cần làm</Button></section>;
}

function WorkForm({ step, work, ...props }: Props & { step: ProcedureStep; work?: WorkItem }) {
  const [form] = Form.useForm();
  const [key, setKey] = useState(() => crypto.randomUUID());
  const { value: c, busy, run } = props;
  const terminal = ['closed', 'resolved', 'rejected'].includes(c.status);
  if (work?.linked_case) return <Card size="small" title={work.title}><Tag>Kết quả từ sự cố liên quan</Tag><p>{work.result || 'Đang chờ bộ phận xác minh'}</p><p>Mở sự cố liên quan ở Tổng quan để xem chứng cứ và cập nhật tại nguồn.</p></Card>;
  const manager = c.investigation?.procedure?.can_manage && props.permissions.includes('assign');
  const editable = !terminal && step.unlocked && (work ? work.can_act && !['completed', 'rejected'].includes(work.status) : manager || step.can_act);
  const allowedStates = opts(states).filter(o => !(['waiting_shop'].includes(o.value) && step.kind !== 'shop_verification') && !(o.value === 'waiting_partner' && step.department !== 'operations') && !(['reshipping', 'received', 'returned'].includes(o.value) && !['return', 'reshipment', 'exchange'].includes(step.kind || '')));
  return <Card size="small" title={work?.title || `Giao việc: ${step.title}`} extra={work && <Tag color={step.done ? 'green' : 'blue'}>{states[work.status] || work.status}</Tag>}>
    <p>{dept(step.department)} · {work?.assignee_name || 'Chưa giao cá nhân'}{work?.due_at ? ` · Hạn ${date(work.due_at)}` : ''}</p>
    {work?.completed_at && <small>Hoàn tất bởi #{work.completed_by || '—'} · {date(work.completed_at)}</small>}
    {(!work || editable) ? <Form name={`procedure-${c.id}-${step.key}-${work?.id || 'new'}`} form={form} layout="vertical" disabled={busy || !editable} initialValues={work || { title: step.title }} onValuesChange={() => props.onDirtyChange?.(true)} onFinish={data => run(async () => {
      if (work) await caseRequest(`/${c.id}/work-items/${work.id}`, { ...data, version: work.version });
      else await caseRequest(`/${c.id}/work-items`, { ...data, due_at: data.due_at ? new Date(data.due_at).toISOString() : null, kind: step.kind, department: step.department, required: true, details: { procedure_step: step.key }, idempotency_key: key });
      props.onDirtyChange?.(false); if (!work) { form.resetFields(); setKey(crypto.randomUUID()); }
    })}>
      {!work && <><Form.Item name="title" label="Công việc cụ thể" rules={[{ required: true, min: 5, message: 'Nhập công việc cần bộ phận xác minh.' }]}><Input /></Form.Item>{props.permissions.includes('assign') && <Form.Item name="assigned_to" label="Giao nhân viên thuộc bộ phận"><Select allowClear options={c.assignees.filter(u => u.department === step.department).map(u => ({ value: u.id, label: u.name }))} placeholder="Chọn người hoặc giao theo bộ phận" /></Form.Item>}<Form.Item name="due_at" label="Hạn xử lý"><Input type="datetime-local" /></Form.Item></>}
      {work && <><Form.Item name="status" label="Tiến độ công việc"><Select options={allowedStates} /></Form.Item><Form.Item name="result" label={step.kind === 'shop_verification' ? 'Kết quả shop đồng ý / từ chối, điều kiện và phí' : step.department === 'operations' ? 'Kết quả điều tra vận chuyển' : 'Kết quả xác minh và căn cứ'}><Input.TextArea rows={3} /></Form.Item>
        {['shop_verification', 'return', 'exchange', 'reshipment', 'partner_claim', 'source_update'].includes(step.kind || '') && <Form.Item name="external_reference" label={step.key === 'goods_execution' ? 'Mã trả / gửi hàng hoặc biên bản bàn giao' : 'Mã xác nhận shop / đối tác'}><Input /></Form.Item>}
        {step.department === 'operations' && <div className="sc-form-grid"><Form.Item name={['details', 'claim_amount_vnd']} label="Yêu cầu đối tác (chưa phải tiền đã nhận)"><InputNumber min={0} precision={0} /></Form.Item><Form.Item name={['details', 'accepted_amount_vnd']} label="Đối tác chấp nhận"><InputNumber min={0} precision={0} /></Form.Item></div>}
        <Form.Item name="evidence_attachment_id" label="Chứng cứ kết quả"><ActionEvidencePicker caseValue={c} busy={busy} run={run} disabled={!editable} category={step.kind === 'shop_verification' ? 'shop' : step.department === 'operations' ? 'transport' : 'inspection'} /></Form.Item></>}
      {editable && <Button type="primary" htmlType="submit" loading={busy}>{work ? 'Lưu kết quả công việc' : 'Giao việc (chưa phải hoàn tất)'}</Button>}
    </Form> : <><p>{work.result || 'Đang chờ nhân viên thực hiện.'}</p><p>Chứng cứ #{work.evidence_attachment_id || 'Chưa bổ sung'}</p>{!step.done && <Alert type="info" title="Bạn theo dõi kết quả; chỉ đúng nhân viên/bộ phận được ghi nhận hoàn tất." />}</>}
    {work && manager && c.module !== 'customer' && !terminal && !step.done && <Form name={`procedure-assign-${work.id}`} layout="inline" initialValues={{ assigned_to: work.assigned_to }} onFinish={data => run(() => caseRequest(`/${c.id}/work-items/${work.id}`, { assigned_to: data.assigned_to ?? null, version: work.version }))}><Form.Item name="assigned_to" label="Phân công"><Select style={{ minWidth: 180 }} allowClear disabled={busy} options={c.assignees.filter(u => u.department === step.department).map(u => ({ value: u.id, label: u.name }))} /></Form.Item><Button disabled={busy} htmlType="submit">Lưu người được giao</Button></Form>}
  </Card>;
}

export function ResolutionForm(props: Props & { step: ProcedureStep; approval?: boolean }) {
  const { value: c, busy, run, step, approval } = props;
  const [evidence, setEvidence] = useState<number>();
  const r = c.resolution;
  const [resolutionForm] = Form.useForm();
  const [draft, setDraft] = useState(false);
  useEffect(() => {
    if (!approval && !draft) resolutionForm.setFieldsValue(r || { root_cause: 'unknown', responsible_party: 'unknown', plan: 'investigate', compensation_limit_vnd: 0 });
  }, [r, draft, resolutionForm, approval]);
  const selectedPlan = Form.useWatch('plan', resolutionForm) || r?.plan;
  const editable = step.can_act && !['resolved', 'closed', 'rejected'].includes(c.status);
  const stage = c.investigation?.guidance.stage;
  const allowedPlans = Object.fromEntries(Object.entries(plans).filter(([key]) => key === 'source_update' ? ['order_change', 'delivery_change', 'payment_issue', 'fee_dispute'].includes(c.group || '') : key === 'explain' ? c.type === 'support' && c.module !== 'incidents' : true).filter(([key]) => key !== 'cancel' || (c.type === 'cancel' && !['dispatched', 'vietnam_warehouse', 'china_warehouse', 'international', 'last_mile', 'delivered'].includes(stage || ''))));
  if(c.module==='customer'&&approval)return <ApprovalPanel value={c} busy={busy} run={run} onDirtyChange={props.onDirtyChange}/>;
  if(c.module==='customer'&&!approval)return <ProposalWorkspace {...props}/>;
  return <Card size="small" title={approval ? 'Kiểm tra và phê duyệt độc lập' : 'Tổng hợp phương án để trình duyệt'}>
    <p>Yêu cầu của khách: {c.description}</p><Alert type="info" title={approval ? 'Phê duyệt chỉ cho phép thực hiện đúng phạm vi; không tự thực hiện hoàn tiền.' : 'Đề xuất không có nghĩa đã giải quyết. Trách nhiệm mặc định chưa xác định.'} />
    {approval && c.module==='customer' && <VerificationSummary value={c}/>}
    {approval && r?.evidence_attachment_id && <EvidenceGallery caseId={c.id} files={c.attachments.filter(a=>a.id===r.evidence_attachment_id)}/>}
    {approval ? <><p>{r?.findings || 'Chưa có phương án.'}</p><p>Phương án: {r ? plans[r.plan] || r.plan : 'Chưa đề xuất'} · Ngân sách bồi thường riêng {money(r?.compensation_limit_vnd || 0)}</p><p>Căn cứ phương án: #{r?.evidence_attachment_id || 'Chưa có'}</p>{editable && r && !r.approved_by && r.proposed_by !== props.actorId && <><ActionEvidencePicker value={evidence || r.evidence_attachment_id} onChange={setEvidence} caseValue={c} busy={busy} run={run} category="resolution" label="Chứng cứ phê duyệt" /><Button type="primary" disabled={busy} onClick={() => run(() => caseRequest(`/${c.id}/resolution`, { action: 'approve', version: r.version, evidence_attachment_id: evidence || r.evidence_attachment_id }))}>Phê duyệt phương án</Button></>}{r?.approved_by && <Tag color="green">Đã được duyệt độc lập</Tag>}</> : <Form form={resolutionForm} name={`procedure-resolution-${c.id}`} layout="vertical" initialValues={r || { root_cause: 'unknown', responsible_party: 'unknown', plan: 'investigate', compensation_limit_vnd: 0 }} disabled={busy || !editable || c.refunds.some(f => f.status !== 'rejected')} onValuesChange={() => { setDraft(true); props.onDirtyChange?.(true); }} onFinish={data => run(async () => { await caseRequest(`/${c.id}/resolution`, { ...data, action: 'propose', version: r?.version || 0 }); setDraft(false); props.onDirtyChange?.(false); })}>
      <div className="sc-form-grid"><Form.Item name="root_cause" label="Nguyên nhân đã xác minh"><Select options={opts(causes)} /></Form.Item><Form.Item name="responsible_party" label="Kết luận trách nhiệm"><Select options={opts(parties)} /></Form.Item></div><Form.Item name="findings" label="CSKH tổng hợp kết quả và căn cứ" rules={[{ required: true, min: 10, message: 'Nhập kết quả tổng hợp và căn cứ, ít nhất 10 ký tự.' }]}><Input.TextArea rows={3} /></Form.Item><Form.Item name="plan" label="Phương án đề xuất"><Select options={opts(allowedPlans)} onChange={plan => { if (plan !== 'compensate') resolutionForm.setFieldValue('compensation_limit_vnd', 0); }} /></Form.Item><Form.Item hidden={selectedPlan !== 'compensate'} name="compensation_limit_vnd" label="Ngân sách bồi thường riêng, nếu có"><InputNumber min={0} precision={0} /></Form.Item><Form.Item name="evidence_attachment_id" label="Chứng cứ phương án" rules={[{ required: true, message: 'Chọn hoặc tải chứng cứ cho phương án.' }]}><ActionEvidencePicker caseValue={c} busy={busy} run={run} disabled={!editable} category="resolution" /></Form.Item><Space><Button type="primary" htmlType="submit" disabled={!editable} loading={busy}>Lưu đề xuất để trình duyệt</Button><Button onClick={props.onMessages}>Trao đổi với khách</Button></Space>
    </Form>}
  </Card>;
}

export function CustomerProcedureStep(props: Props & { step: ProcedureStep }) {
  const { value: c, step, busy, run } = props;
  const [selected, setSelected] = useState<WorkItem>();
  const [dirty, setDirty] = useState(false);
  const [confirm, context] = Modal.useModal();
  const close = () => { if (busy) return; if (dirty) confirm.confirm({ title: 'Bỏ nội dung kết quả chưa lưu?', okText: 'Bỏ bản nháp', cancelText: 'Tiếp tục nhập', onOk: () => { setSelected(undefined); setDirty(false); props.onDirtyChange?.(false); } }); else setSelected(undefined); };
  const manager = c.investigation?.procedure?.can_manage && props.permissions.includes('assign');
  if (step.key === 'intake') return <><Card title="Yêu cầu khách hàng"><p className="csr-customer-request">{c.description}</p><div className="csr-two-fields"><p>Khách hàng<br /><strong>{c.customer?.name || 'Chưa xác định'}</strong></p><p>Đơn liên quan<br /><strong>{c.order?.order_code || 'Chưa liên kết'}</strong></p></div></Card><Card title="Người chịu trách nhiệm chính">{props.intake}</Card></>;
  if (step.key === 'customer_confirmation') return <>{props.publicPlan}<p>Chỉ xác nhận đúng phiên bản đã công bố mới cho phép thực hiện bước tiếp theo.</p></>;
  if (step.kind) return <>{context}<div className="csr-work-instruction"><strong>{dept(step.department)} xác minh và trả kết quả về CSKH</strong><p>{step.instruction}</p></div>
    {step.work.length ? step.work.map(work => <Card key={work.id} title={work.title} extra={<Tag color={['completed', 'rejected'].includes(work.status) ? 'green' : 'gold'}>{states[work.status] || 'Đang chờ bổ sung'}</Tag>}><p>{dept(work.department)} · {work.assignee_name || 'Hàng đợi bộ phận'} · Hạn {date(work.due_at)}</p><p className="csr-work-result">{work.result || 'Đang chờ nhân viên nhận việc và trả kết quả có chứng cứ.'}</p><Space wrap><Button onClick={() => setSelected(work)}>Xem công việc / kết quả</Button>{work.evidence_attachment_id && <span>Đã có chứng cứ kết quả</span>}</Space></Card>) : <Card title="Công việc chuyên môn"><p>Chưa có công việc của bước này. Giao đúng bộ phận để nhân viên nhận và xác minh.</p>{(manager || step.can_act) && <CooperationWorkForm value={c} busy={busy} run={run} step={step} canAssign={!!manager} disabled={!step.unlocked || !hasActiveCase(c)} onDirtyChange={props.onDirtyChange} />}</Card>}
    <details className="csr-criteria"><summary>Điều kiện hoàn thành và chứng cứ</summary><p>{step.evidence}</p><p>{step.completion}</p></details>
    <Modal className="csr-secondary" width={980} centered open={!!selected} title="Công việc chuyên môn và kết quả" onCancel={close} footer={<Button disabled={busy} onClick={close}>Quay lại bước xử lý</Button>} mask={{ closable: !busy }} keyboard={!busy} destroyOnHidden>{selected && <WorkForm {...props} step={step} work={step.work.find(w => w.id === selected.id) || selected} onDirtyChange={value => { setDirty(value); props.onDirtyChange?.(value); }} />}</Modal></>;
  if (step.key === 'proposal' || step.key === 'approval') return <ResolutionForm {...props} step={step} approval={step.key === 'approval'} />;
  if (step.key === 'refund_proposal' && c.module==='customer' && c.type==='refund') return <ProposalWorkspace {...props} financialRoute/>;
  if (step.key === 'finance' || step.key.startsWith('refund_')) return <Card title="Thực hiện và đối soát tài chính"><p>Căn cứ được duyệt, nguồn thu và nghĩa vụ đang chờ được kiểm tra tại quy trình tài chính hiện có.</p><p>Có thể xem xét: {c.investigation?.finance ? money(c.investigation.finance.available_vnd) : 'Theo quyền xem chứng từ'}. Đây chưa phải số phải hoàn.</p><Button type="primary" onClick={props.onFinance}>Mở quy trình phê duyệt và quyết toán</Button></Card>;
  if (step.key === 'order_execution') return <Card title="Thực hiện hủy tại nghiệp vụ nguồn"><Form name={`source-cancel-${c.id}`} layout="vertical" disabled={busy || !step.can_act || !c.cancellation?.can_cancel} onValuesChange={() => props.onDirtyChange?.(true)} onFinish={data => run(async () => { let version = c.version; if (c.status !== 'pending_approval') { const response = await caseRequest<{ case: CaseDetail }>(`/${c.id}/update`, { version, status: 'pending_approval' }); version = response.case.version; } await caseRequest(`/${c.id}/cancel-order`, { version, result: data.result }); props.onDirtyChange?.(false); })}><Form.Item name="result" label="Căn cứ thực hiện hủy" rules={[{ required: true, min: 10 }]}><Input.TextArea rows={4} /></Form.Item><Button danger type="primary" htmlType="submit" loading={busy}>Phê duyệt hủy tại nguồn</Button></Form></Card>;
  return <Card title="Kết luận và thông báo khách hàng">{props.conclusion}</Card>;
}

function hasActiveCase(c: CaseDetail) { return !['closed', 'resolved', 'rejected'].includes(c.status); }

export function ProcedurePanel(props: Props) {
  const p = props.value.investigation?.procedure;
  const [selected, setSelected] = useState<string>();
  const [dirty, setDirty] = useState<Record<string, boolean>>({});
  const anyDirty = Object.values(dirty).some(Boolean);
  const onDirtyChange = props.onDirtyChange;
  useEffect(() => { onDirtyChange?.(anyDirty); }, [anyDirty, onDirtyChange]);
  if (!p) return <Alert title="Mở lại hồ sơ để lấy quy trình từ dữ liệu nguồn." type="info" />;
  const active = selected || p.current;
  return <div className="sc-procedure"><nav aria-label="Các bước xử lý hồ sơ">{p.steps.map((s, i) => <button type="button" key={s.key} className={active === s.key ? 'active' : ''} onClick={() => setSelected(s.key)}><span>{s.done ? '✓' : i + 1}</span><div><strong>{s.title}</strong><small>{dept(s.department)} · {s.done ? 'Có kết quả' : s.unlocked ? 'Cần thực hiện' : 'Chờ bước trước'}</small></div></button>)}</nav><div className="sc-procedure-content">{p.steps.map((s, index) => <section key={s.key} hidden={active !== s.key}>
    <header><small>BƯỚC {index + 1} / {p.steps.length}</small><h3>{s.title}</h3><p>{s.instruction}</p></header>
    <div className="sc-procedure-criteria"><p><strong>Cần có:</strong> {s.evidence}</p><p><strong>Xong khi:</strong> {s.completion}</p><p><strong>Chuyển tiếp:</strong> {p.steps[index + 1]?.title || 'Đóng hồ sơ'}</p></div>
    {!s.unlocked && <Alert type="warning" title="Chỉ xem bước này. Backend yêu cầu hoàn tất bước trước rồi mới được thực hiện." />}
    {s.key === 'intake' ? props.intake : s.key === 'customer_confirmation' ? props.publicPlan : s.kind ? <>{s.work.map(work => <WorkForm key={`${work.id}-${work.version}`} {...props} step={s} work={work} onDirtyChange={v => setDirty(d => ({ ...d, [s.key]: v }))} />)}{!s.work.length && <WorkForm {...props} step={s} onDirtyChange={v => setDirty(d => ({ ...d, [s.key]: v }))} />}</> : s.key === 'proposal' || s.key === 'approval' ? <ResolutionForm {...props} step={s} approval={s.key === 'approval'} onDirtyChange={v => setDirty(d => ({ ...d, [s.key]: v }))} /> : (s.key === 'finance' || s.key.startsWith('refund_')) ? <><p>Khoản có thể xem xét: {props.value.investigation?.finance ? money(props.value.investigation.finance.available_vnd) : 'Theo quyền xem chứng từ'}. Không mặc định phải hoàn.</p><Button onClick={props.onFinance}>Mở phê duyệt & tài chính</Button><p>Chỉ kế toán có quyền thực hiện/đối soát; nghĩa vụ và phê duyệt được kiểm ở backend.</p></> : s.key === 'order_execution' ? <Form name={'source-cancel-' + props.value.id} layout='vertical' disabled={props.busy || !s.can_act || !props.value.cancellation?.can_cancel} onFinish={data => props.run(async () => { let version = props.value.version; if (props.value.status !== 'pending_approval') { const response = await caseRequest<{ case: CaseDetail }>('/' + props.value.id + '/update', { version, status: 'pending_approval' }); version = response.case.version; } await caseRequest('/' + props.value.id + '/cancel-order', { version, result: data.result }); })}><Form.Item name='result' label='Căn cứ thực hiện hủy' rules={[{required:true,min:10,message:'Ghi căn cứ và kết quả quyết toán.'}]}><Input.TextArea /></Form.Item><Button type='primary' danger htmlType='submit'>Phê duyệt hủy tại nguồn</Button></Form> : props.conclusion}
  </section>)}</div></div>;
}
