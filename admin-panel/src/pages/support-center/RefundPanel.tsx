import { useState } from 'react';
import { Alert, Button, Card, Form, Input, InputNumber, Select, Space, Tag } from 'antd';
import { caseRequest, money, type CaseDetail } from './api';

export function RefundPanel({ value: c, permissions, busy, run }: { value: CaseDetail; permissions: string[]; busy: boolean; run: (work: () => Promise<unknown>) => Promise<void> }) {
  const [key, setKey] = useState(() => crypto.randomUUID());
  const [notes, setNotes] = useState<Record<number, string>>({});
  const [references, setReferences] = useState<Record<number, string>>({});
  const [receipts, setReceipts] = useState<Record<number, number>>({});
  const [eligible, setEligible] = useState<Record<number, number>>({});
  const [basis, setBasis] = useState<Record<number, number>>({});
  const [form] = Form.useForm();
  const sourceId = Form.useWatch('payment_transaction_id', form);
  const source = c.transactions.find(t => t.id === sourceId);
  const labels: Record<string, string> = { proposed: 'Đề xuất', reviewed: 'Đã kiểm tra', approved: 'Đã phê duyệt', executed: 'Đã thực hiện', reconciled: 'Đã đối soát', rejected: 'Từ chối' };
  const actions: Record<string, { action: string; label: string }> = { proposed: { action: 'review', label: 'Xác nhận kiểm tra tài chính' }, reviewed: { action: 'approve', label: 'Phê duyệt' }, approved: { action: 'execute', label: 'Ghi nhận hoàn thủ công' }, executed: { action: 'reconcile', label: 'Xác nhận đối soát' } };
  return <><Alert type="info" showIcon title="Hoàn thủ công có chứng từ" description="Đề xuất → Kiểm tra → Phê duyệt → Thực hiện → Đối soát. Hạn mức dựa trên giao dịch thu đã xác nhận và các đề xuất trước. Chứng từ hoàn lưu nội bộ. Tải chứng từ ở tab Bằng chứng trước khi ghi nhận thực hiện." />
    {c.refunds.map(refund => { const next = actions[refund.status]; return <Card key={refund.id} size="small" style={{ marginTop: 16 }} title={`Đề xuất #${refund.id} · ${money(refund.amount_vnd)}`} extra={<Tag>{labels[refund.status]}</Tag>}>
      <p>{refund.reason}</p><p>Giao dịch nguồn #{refund.payment_transaction_id} · Khấu trừ {money(refund.deduction_vnd)}</p>{refund.review_note && <p>Kiểm tra: {refund.review_note}</p>}{refund.payment_reference && <p>Chứng từ: {refund.payment_reference}</p>}
      {next && permissions.includes(`refund.${next.action}`) && <Space direction="vertical" style={{ width: '100%' }}><Input.TextArea aria-label={`Ghi chú đề xuất ${refund.id}`} placeholder="Căn cứ kiểm tra / ghi chú xử lý (ít nhất 10 ký tự)" value={notes[refund.id] || ''} onChange={e => setNotes(v => ({ ...v, [refund.id]: e.target.value }))} />
        {next.action === 'review' && <><InputNumber aria-label="Số tiền đủ điều kiện hoàn" placeholder="Số tiền đủ điều kiện sau khi trừ khoản đã sử dụng" min={1} precision={0} style={{ width: '100%' }} value={eligible[refund.id]} onChange={amount => setEligible(v => ({ ...v, [refund.id]: Number(amount) }))} /><Select style={{ width: '100%' }} placeholder="Chọn bằng chứng làm căn cứ kiểm tra" value={basis[refund.id]} onChange={id => setBasis(v => ({ ...v, [refund.id]: id }))} options={c.attachments.map(a => ({ value: a.id, label: `${a.name} (#${a.id})` }))} /></>}
        {next.action === 'execute' && <><Input aria-label="Mã chứng từ hoàn tiền" placeholder="Mã chứng từ hoàn tiền duy nhất" value={references[refund.id] || ''} onChange={e => setReferences(v => ({ ...v, [refund.id]: e.target.value }))} /><Select style={{ width: '100%' }} placeholder="Chọn chứng từ nội bộ đã tải" value={receipts[refund.id]} onChange={id => setReceipts(v => ({ ...v, [refund.id]: id }))} options={c.attachments.filter(a => a.internal).map(a => ({ value: a.id, label: `${a.name} (#${a.id})` }))} /></>}
        <Button type="primary" loading={busy} disabled={(notes[refund.id] || '').trim().length < 10} onClick={() => run(() => caseRequest(`/${c.id}/refunds/${refund.id}`, { action: next.action, note: notes[refund.id], payment_reference: references[refund.id], receipt_attachment_id: receipts[refund.id], reviewed_eligible_vnd: eligible[refund.id], basis_attachment_id: basis[refund.id] }))}>{next.label}</Button>
      </Space>}
      {['proposed', 'reviewed', 'approved'].includes(refund.status) && permissions.includes('refund.reject') && <><Input.TextArea placeholder="Lý do từ chối" value={notes[refund.id] || ''} onChange={e => setNotes(v => ({ ...v, [refund.id]: e.target.value }))} /><Button danger loading={busy} disabled={(notes[refund.id] || '').trim().length < 10} onClick={() => run(() => caseRequest(`/${c.id}/refunds/${refund.id}`, { action: 'reject', note: notes[refund.id] }))}>Từ chối đề xuất</Button></>}
    </Card>; })}
    {permissions.includes('refund.propose') && !['resolved', 'closed', 'rejected'].includes(c.status) && <Card title="Tạo đề xuất hoàn tiền / bồi thường" style={{ marginTop: 20 }}><Form form={form} layout="vertical" onFinish={data => run(async () => { await caseRequest(`/${c.id}/refunds`, { ...data, idempotency_key: key }); setKey(crypto.randomUUID()); form.resetFields(); })}>
      <Form.Item name="payment_transaction_id" label="Giao dịch thu làm căn cứ" rules={[{ required: true }]}><Select options={c.transactions.map(t => ({ value: t.id, label: `${t.transaction_code} · Thu ${money(t.amount)} · ${t.payment_method}` }))} /></Form.Item>
      {source && <Alert type="info" style={{ marginBottom: 16 }} title={`Đã hoàn: ${money(source.refunded_vnd || 0)} · Đang dành cho đề xuất khác: ${money(source.reserved_vnd || 0)}`} description={`Hạn mức còn lại từ khoản thu: ${money(source.available_vnd ?? source.amount)}. Kế toán vẫn phải xác minh khoản đã sử dụng và bằng chứng để xác định số đủ điều kiện.`} />}
      <Form.Item name="amount_vnd" label="Số tiền đề xuất hoàn (VND)" rules={[{ required: true }]}><InputNumber min={1} precision={0} style={{ width: '100%' }} /></Form.Item>
      <Form.Item name="deduction_vnd" label="Khấu trừ có căn cứ (VND)" initialValue={0}><InputNumber min={0} precision={0} style={{ width: '100%' }} /></Form.Item>
      <Form.Item name="reason" label="Lý do, căn cứ mức hoàn và khấu trừ" rules={[{ required: true, min: 10 }]}><Input.TextArea rows={4} /></Form.Item>
      <Button type="primary" htmlType="submit" loading={busy}>Gửi đề xuất</Button>
    </Form></Card>}
  </>;
}
