import { useEffect, useState } from 'react';
import { Alert, Button, Card, Descriptions, Form, Input, InputNumber, Modal, Select, Space, Tag } from 'antd';
import { caseRequest, money, type CaseDetail } from './api';
import { ActionEvidencePicker } from './ActionEvidencePicker';
import { financialActionIntent as intention, completeFinancialIntention } from './financialActionIntent';

export type FinancialDocument = { id: number; adjustment_code: string; adjustment_type: 'credit' | 'debit'; policy_reason: string; total_amount_vnd: number; status: string; version: number; approved_by?: number; created_by: number; reversal_of_id?: number; reason: string; items: { id: number; order_id: number; component_type: string; amount_vnd: number }[] };
export type FinancialCase = CaseDetail & { financial_adjustment_available?: boolean; financial_adjustments?: FinancialDocument[] };
type Position = { remaining_vnd: number; excess_vnd: number; net_obligation_vnd: number };
type Workspace = { installed: boolean; documents: FinancialDocument[]; order?: { id: number; order_code: string }; items: { id: number; product_name: string; quantity: number; subtotal_vnd: number }[]; position?: Position & { trusted: boolean }; logistics_components?: { voucher_id: number; voucher_code: string; component_key: string; description: string; amount_vnd: number }[] };
type Preview = { total_amount_vnd: number; goods_reduction_vnd: number; fee_reduction_vnd: number; positions: Record<string, { before: Position; after: Position }>; notice: string };
const reasons = { before_purchase_cancel: 'Khách hủy trước khi mua', customer_cancel: 'Khách hủy sau khi đã mua', shop_cancel: 'Shop đồng ý hủy', shop_out_of_stock: 'Shop hết hàng', shop_missing: 'Shop giao thiếu', shop_wrong: 'Shop giao sai', staff_wrong: 'Nhân viên mua sai', customer_exchange: 'Khách đổi ý / đổi trả sau mua đúng', special_fee_waiver: 'Miễn giảm riêng phí mua hộ có phê duyệt', logistics_fee_reduction: 'Giảm cước hoặc dịch vụ theo phương án được duyệt' };
const states: Record<string, string> = { draft: 'Bản nháp', pending_approval: 'Chờ duyệt', approved: 'Đã duyệt', posted: 'Đã ghi sổ', rejected: 'Từ chối', cancelled: 'Đã hủy' };

export function FinancialAdjustmentPanel({ value: c, permissions, actorId, busy, run }: { value: FinancialCase; permissions: string[]; actorId?: number; busy: boolean; run: (work: () => Promise<unknown>) => Promise<void> }) {
  const [workspace, setWorkspace] = useState<Workspace>();
  const [error, setError] = useState('');
  const [preview, setPreview] = useState<Preview>();
  const [notes, setNotes] = useState<Record<number, string>>({});
  const [proofs, setProofs] = useState<Record<number, number>>({});
  useEffect(() => {
    if (c.wallet_cancellation) setNotes(Object.fromEntries((c.financial_adjustments || []).map(document => [document.id, document.reason])));
  }, [c.wallet_cancellation, c.financial_adjustments]);
  const [form] = Form.useForm();
  const [confirmation, confirmationContext] = Modal.useModal();
  const policy = Form.useWatch('policy_reason', form) || 'shop_missing';
  useEffect(() => {
    let active = true;
    caseRequest<Workspace>(`/${c.id}/financial-adjustments`).then(data => { if (active) { setWorkspace(data); setError(''); } }).catch(e => { if (active) setError(e.message); });
    return () => { active = false; };
  }, [c.id, c.version, c.financial_adjustments]);
  const reload = async () => setWorkspace(await caseRequest<Workspace>(`/${c.id}/financial-adjustments`));
  const payload = async () => {
    const values = await form.validateFields();
    const logistics = policy === 'logistics_fee_reduction' ? (values.logistics || []).map((line: { source: string; amount_vnd: number }) => {
      const [voucher_id, component_key] = JSON.parse(line.source);
      return { voucher_id, component_key, amount_vnd: line.amount_vnd };
    }) : [];
    return { ...values, logistics, order_id: workspace?.order?.id, goods: ['special_fee_waiver', 'logistics_fee_reduction'].includes(policy) ? [] : values.goods || [], special_fee_reduction_vnd: policy === 'special_fee_waiver' ? values.special_fee_reduction_vnd : 0 };
  };
  const act = (doc: FinancialDocument, action: string) => {
    const commit=()=>run(async () => {
    const body = { action, version: doc.version, note: notes[doc.id] };
    await caseRequest(`/${c.id}/financial-adjustments/${doc.id}/action`, intention(c.id, `${doc.id}:${doc.version}:${action}`, body));
    await reload();
    });
    if(action==='approve' && doc.created_by===actorId){
      confirmation.confirm({title:'Xác nhận tự duyệt khoản điều chỉnh theo quyền Super Admin',content:`Chứng từ ${doc.adjustment_code} · ${money(doc.total_amount_vnd)}. Căn cứ: ${notes[doc.id]}. Ngoại lệ tự duyệt và người thực hiện sẽ được lưu; ${c.wallet_cancellation_single_actor && !doc.reversal_of_id ? 'Super Admin có thể ghi sổ. Thao tác được lưu trong nhật ký.' : 'Người ghi sổ vẫn phải độc lập.'}`,okText:'Xác nhận duyệt khoản điều chỉnh',cancelText:'Quay lại',onOk:commit});
      return;
    }
    return commit();
  };
  const terminal = ['resolved', 'closed', 'rejected'].includes(c.status);
  return <Card title="Điều chỉnh nghĩa vụ tài chính" size="small">{confirmationContext}
    <Alert type="info" showIcon title="Giảm công nợ trước, chỉ hoàn tiền thừa thực tế" description="Chứng từ gốc được giữ nguyên. Miễn giảm phí, hoàn tiền hàng và hoàn phí có căn cứ riêng; khoản giảm đã ghi sổ chưa phải khoản tiền đã hoàn." />
    {error && <Alert type="error" title={error} />}
    {workspace?.position?.trusted && <Descriptions size="small" column={{ xs: 1, sm: 3 }} items={[
      { key: 'net', label: 'Nghĩa vụ sau điều chỉnh', children: money(workspace.position.net_obligation_vnd) },
      { key: 'debt', label: 'Còn phải thanh toán', children: money(workspace.position.remaining_vnd) },
      { key: 'excess', label: 'Tiền thừa xét hoàn', children: money(workspace.position.excess_vnd) }]} />}
    {(workspace?.documents || c.financial_adjustments || []).map(doc => <Card key={doc.id} size="small" style={{ marginTop: 12 }} title={`${doc.adjustment_code} · ${doc.adjustment_type === 'credit' ? 'Giảm nghĩa vụ' : 'Đảo khoản giảm'} · ${money(doc.total_amount_vnd)}`} extra={<Tag>{states[doc.status] || doc.status}</Tag>}>
      <p>{doc.reason}</p>{doc.reversal_of_id && <p>Đảo chứng từ #{doc.reversal_of_id}</p>}
      <Space wrap>{doc.items.map(line => <Tag key={line.id}>{({ purchase_fee: 'Phí mua hộ', order_amount: 'Tiền hàng', vas_fee: 'Dịch vụ gia tăng', international_freight: 'Cước quốc tế' } as Record<string, string>)[line.component_type] || line.component_type}: {money(line.amount_vnd)}</Tag>)}</Space>
      {!terminal && (!c.wallet_cancellation || ['draft', 'pending_approval', 'approved'].includes(doc.status)) && <><Input.TextArea hidden={c.wallet_cancellation} aria-label={`Căn cứ chứng từ ${doc.adjustment_code}`} placeholder="Căn cứ xử lý (tối thiểu 10 ký tự)" value={notes[doc.id] || ''} onChange={e => setNotes(v => ({ ...v, [doc.id]: e.target.value }))} />
        <Space wrap style={{ marginTop: 8 }}>
          {(doc.reversal_of_id ? ['draft', 'rejected', 'cancelled'] : ['draft', 'rejected']).includes(doc.status) && permissions.includes('refund.propose') && <Button loading={busy} disabled={(notes[doc.id] || '').trim().length < 10} onClick={() => act(doc, 'submit')}>Gửi duyệt chứng từ</Button>}
          {doc.status === 'pending_approval' && permissions.includes('refund.approve') && (doc.created_by !== actorId || c.can_self_approve_refund || (c.wallet_cancellation_single_actor && !doc.reversal_of_id)) && <Button loading={busy} disabled={(notes[doc.id] || '').trim().length < 10} onClick={() => act(doc, 'approve')}>Duyệt khoản điều chỉnh</Button>}
          {doc.status === 'approved' && permissions.includes('refund.execute') && (doc.approved_by !== actorId || (c.wallet_cancellation_single_actor && !doc.reversal_of_id)) && <Button type="primary" loading={busy} disabled={(notes[doc.id] || '').trim().length < 10} onClick={() => act(doc, 'post')}>Ghi sổ chứng từ đã duyệt</Button>}
          {['draft', 'pending_approval', 'approved'].includes(doc.status) && permissions.includes('refund.reject') && <Button danger loading={busy} disabled={(notes[doc.id] || '').trim().length < 10} onClick={() => act(doc, 'cancel')}>Hủy chứng từ chưa ghi sổ</Button>}
        </Space>
        {doc.status === 'posted' && doc.adjustment_type === 'credit' && permissions.includes('refund.propose') && <div style={{ marginTop: 12 }}>
          <ActionEvidencePicker caseValue={c} financial sharing="internal" value={proofs[doc.id]} onChange={id => setProofs(v => ({ ...v, [doc.id]: id || 0 }))} busy={busy} run={run} category="payment" />
          <Button danger loading={busy} disabled={!proofs[doc.id] || (notes[doc.id] || '').trim().length < 10} onClick={() => run(async () => {
            await caseRequest(`/${c.id}/financial-adjustments/${doc.id}/reversal`, intention(c.id, `reverse:${doc.id}`, { reason: notes[doc.id], evidence_attachment_id: proofs[doc.id] })); await reload();
          })}>Lập đề xuất đảo có liên kết</Button>
        </div>}
      </>}
    </Card>)}
    {!c.wallet_cancellation && !terminal && workspace?.installed && workspace.order && permissions.includes('refund.propose') && <Form name={`financial-adjustment-${c.id}`} form={form} layout="vertical" initialValues={{ policy_reason: 'shop_missing', goods: [{}] }} disabled={busy} onValuesChange={() => setPreview(undefined)} style={{ marginTop: 16 }}>
      <Form.Item name="policy_reason" label="Căn cứ chính sách" rules={[{ required: true }]}><Select options={Object.entries(reasons).map(([value, label]) => ({ value, label }))} /></Form.Item>
      {policy === 'logistics_fee_reduction' ? <Form.List name="logistics">{(fields, { add, remove }) => <>
        {fields.map(field => <Card key={field.key} size="small" style={{ marginBottom: 8 }}>
          <Form.Item name={[field.name, 'source']} label="Phiếu và cấu phần gốc" rules={[{ required: true }]}><Select options={(workspace.logistics_components || []).map(line => ({ value: JSON.stringify([line.voucher_id, line.component_key]), label: `${line.voucher_code} · ${line.description} · còn ${money(line.amount_vnd)}` }))} /></Form.Item>
          <Form.Item name={[field.name, 'amount_vnd']} label="Số tiền đề nghị giảm (VND)" rules={[{ required: true }]}><InputNumber min={1} max={999999999999} precision={0} style={{ width: '100%' }} /></Form.Item>
          <Button onClick={() => remove(field.name)}>Bỏ dòng</Button>
        </Card>)}<Button onClick={() => add()}>Thêm cấu phần logistics</Button>
      </>}</Form.List> : policy === 'special_fee_waiver' ? <Form.Item name="special_fee_reduction_vnd" label="Phí mua hộ đề xuất miễn giảm (VND)" rules={[{ required: true }]}><InputNumber min={1} max={999999999999} precision={0} style={{ width: '100%' }} /></Form.Item> : <Form.List name="goods">{(fields, { add, remove }) => <>
        {fields.map(field => <Card key={field.key} size="small" style={{ marginBottom: 8 }}>
          <Form.Item name={[field.name, 'order_item_id']} label="Sản phẩm bị ảnh hưởng" rules={[{ required: true }]}><Select options={workspace.items.map(item => ({ value: item.id, label: `${item.product_name} · ${item.quantity} sản phẩm · ${money(item.subtotal_vnd)}` }))} /></Form.Item>
          <Form.Item name={[field.name, 'amount_vnd']} label="Tiền hàng shop chấp thuận giảm / hoàn (VND)" rules={[{ required: true }]}><InputNumber min={1} max={999999999999} precision={0} style={{ width: '100%' }} /></Form.Item>
          <Form.Item name={[field.name, 'affected_quantity']} label="Số lượng bị ảnh hưởng (0 nếu chỉ hoàn chênh lệch tiền)" initialValue={0} rules={[{ required: true }]}><InputNumber min={0} precision={0} /></Form.Item>
          <Button onClick={() => remove(field.name)}>Bỏ dòng</Button>
        </Card>)}<Button onClick={() => add({ affected_quantity: 0 })}>Thêm sản phẩm cần điều chỉnh</Button>
      </>}</Form.List>}
      <Form.Item name="evidence_attachment_id" label="Chứng cứ nội bộ làm căn cứ" rules={[{ required: true }]}><ActionEvidencePicker caseValue={c} busy={busy} run={run} financial sharing="internal" category="payment" /></Form.Item>
      <Form.Item name="reason" label="Lý do và kết quả xác minh" rules={[{ required: true, min: 10 }]}><Input.TextArea rows={3} maxLength={2000} /></Form.Item>
      <Space wrap><Button loading={busy} onClick={() => run(async () => setPreview(await caseRequest<Preview>(`/${c.id}/financial-adjustments/preview`, await payload())))}>Tính phương án</Button>
        <Button type="primary" loading={busy} disabled={!preview} onClick={() => run(async () => {
          await caseRequest(`/${c.id}/financial-adjustments`, intention(c.id, 'propose', await payload())); await reload(); completeFinancialIntention(c.id,'propose'); form.resetFields(); setPreview(undefined);
        })}>Lưu đề xuất điều chỉnh</Button></Space>
      {preview && <Alert style={{ marginTop: 12 }} type="info" title={`Giảm tiền hàng ${money(preview.goods_reduction_vnd)} · Giảm phí ${money(preview.fee_reduction_vnd)}`} description={<>{preview.notice}{Object.entries(preview.positions).map(([id, value]) => <p key={id}>Phiếu #{id}: công nợ sau điều chỉnh {money(value.after.remaining_vnd)} · tiền thừa {money(value.after.excess_vnd)}</p>)}</>} />}
    </Form>}
  </Card>;
}
