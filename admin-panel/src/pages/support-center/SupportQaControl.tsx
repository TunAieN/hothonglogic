import { useCallback, useEffect, useState } from 'react';
import { Alert, Button, Form, Input, Select, Space, Tag } from 'antd';
import { caseRequest } from './api';
import { useWorkContext } from './useWorkContext';

export function SupportQaControl() {
  const { capabilities: c, context, setContext } = useWorkContext();
  if (!c?.qa_enabled || !c.is_super_admin) return null;
  return <div className="support-qa-control"><Tag color={context ? 'orange' : 'default'}>{context ? 'Đang kiểm thử · QA cô lập' : 'Kiểm thử quy trình · QA'}</Tag><Select aria-label="Kiểm thử với vai trò" value={context} onChange={setContext} style={{ minWidth: 190 }} options={[{ value: '', label: 'Quyền Admin thực tế' }, ...Object.entries(c.contexts).map(([value, label]) => ({ value, label }))]} /><small>Actor #{c.actor_user_id} · giữ nguyên tài khoản và phòng ban thật</small></div>;
}

type Simulation = { fingerprint: string; actual_status: string; stage: string | null; events: { id: number; actor?: string; data: { decision: string; reason: string; fingerprint: string }; created_at: string }[] };
const stages: Record<string, string> = { approve: 'Đã mô phỏng duyệt', reject: 'Đã mô phỏng từ chối', execute: 'Đã mô phỏng thực hiện', conclude: 'Đã mô phỏng kết luận' };
export function SupportQaSimulation({ caseId, revision }: { caseId: number; revision?: string }) {
  const { capabilities: c, context } = useWorkContext();
  const [value, setValue] = useState<Simulation>(), [error, setError] = useState(''), [busy, setBusy] = useState(false);
  const [refreshing, setRefreshing] = useState(false);
  const [form] = Form.useForm();
  const load = useCallback(async () => { setRefreshing(true); try { setValue(await caseRequest<Simulation>(`/${caseId}/qa-simulation`)); setError(''); } finally { setRefreshing(false); } }, [caseId]);
  useEffect(() => { if (c?.qa_enabled) void load().catch(e => setError(e.message)); }, [c?.qa_enabled, load, revision]);
  if (!c?.qa_enabled) return null;
  const act = async (decision: string) => {
    const data = await form.validateFields();
    if (!value || busy || refreshing) return;
    setBusy(true); setError('');
    try { await caseRequest(`/${caseId}/qa-simulation`, { decision, reason: data.reason, fingerprint: value.fingerprint, idempotency_key: crypto.randomUUID() }); await load(); }
    catch (e) { setError(e instanceof Error ? e.message : 'Không mô phỏng được.'); }
    finally { setBusy(false); }
  };
  return <section className="support-qa-simulation"><h3>Kiểm thử quyết định và kết luận (mô phỏng)</h3><Alert type="warning" showIcon title="Chỉ ghi sự kiện mô phỏng QA" description="Không duyệt phương án thật, không hủy đơn, không đổi trạng thái hồ sơ thật và không ghi bút toán ví. Quy tắc người duyệt độc lập vẫn giữ nguyên ở luồng thực tế." />{error && <Alert type="error" title={error} />}<p>Trạng thái thật: {value?.actual_status || 'Đang tải'} · Mô phỏng: {value?.stage ? stages[value.stage] : 'Chưa quyết định'}</p><Form form={form} layout="vertical" disabled={busy || refreshing || !context}><Form.Item name="reason" label="Căn cứ mô phỏng QA" rules={[{ required: true, min: 10 }]}><Input.TextArea rows={2} /></Form.Item><Space wrap>{!value?.stage && <><Button disabled={!context || busy || refreshing || !value} onClick={() => void act('approve').catch(() => {})}>Mô phỏng phê duyệt QA</Button><Button disabled={!context || busy || refreshing || !value} onClick={() => void act('reject').catch(() => {})}>Mô phỏng từ chối QA</Button></>}{value?.stage === 'approve' && <Button disabled={!context || busy || refreshing} onClick={() => void act('execute').catch(() => {})}>Mô phỏng thực hiện QA</Button>}{['execute', 'reject'].includes(value?.stage || '') && <Button type="primary" disabled={!context || busy || refreshing} onClick={() => void act('conclude').catch(() => {})}>Mô phỏng kết luận QA</Button>}<Button disabled={busy || refreshing} onClick={() => void load().catch(e => setError(e.message))}>Tải lại mô phỏng</Button></Space></Form>{value?.events.map(e => <p key={e.id}><Tag color="orange">QA mô phỏng</Tag>{e.actor} · {stages[e.data.decision]} · {e.data.reason}{e.data.fingerprint !== value.fingerprint && <small> (phiên dữ liệu cũ)</small>}</p>)}</section>;
}
