import { useEffect, useState, type ReactNode } from 'react';
import { Alert, Button, Checkbox, Input, Modal, Select, Tag } from 'antd';
import { CheckOutlined, FileImageOutlined, WalletOutlined } from '@ant-design/icons';
import { Link } from 'react-router';
import { caseRequest, date, downloadAttachment, money, type CaseDetail } from './api';
import { financialActionIntent, completeFinancialIntention } from './financialActionIntent';
import type { FinancialCase, FinancialDocument } from './FinancialAdjustmentPanel';

export type Phase = 'proposed' | 'reviewed' | 'approved' | 'executed' | 'reconciled' | 'completed' | 'rejected';
export const labels: Record<Phase, string> = {
  proposed: 'Chờ duyệt', reviewed: 'Chờ duyệt', approved: 'Chờ hoàn',
  executed: 'Chờ đối soát', reconciled: 'Chờ hoàn tất hủy', completed: 'Hoàn thành', rejected: 'Từ chối',
};
export function phase(value: { status: string; type: string; order?: { status?: string }; refunds: { status: string }[] }): Phase {
  if (['resolved', 'closed'].includes(value.status) && (value.type !== 'cancel' || value.order?.status === 'cancelled')) return 'completed';
  if (value.status === 'rejected') return 'rejected';
  return (['proposed', 'reviewed', 'approved', 'executed', 'reconciled'] as const)
    .find(status => value.refunds.some(refund => refund.status === status)) ?? 'proposed';
}

export function RefundDialog({ title, subtitle, step, completed, busy, onClose, children, footer }: {
  title: string; subtitle: string; step: number; completed?: boolean; busy?: boolean;
  onClose: () => void; children: ReactNode; footer: ReactNode;
}) {
  return <Modal className="rw-modal" centered open width={1040} maskClosable={false} closable={!busy}
    onCancel={onClose} title={<div className="rw-dialog-header">
      <span className="rw-header-icon"><WalletOutlined /></span>
      <div><h2>{title}</h2><span>{subtitle}</span></div>
    </div>} footer={footer}>
    <ol className="rw-progress" aria-label="Tiến trình hoàn tiền">
      {['Tạo yêu cầu', 'Phê duyệt', 'Hoàn tiền & đối soát'].map((label, index) => {
        const done = completed || index < step;
        return <li key={label} className={done ? 'done' : index === step ? 'current' : ''} aria-current={index === step && !completed ? 'step' : undefined}>
          <span>{done ? <CheckOutlined /> : index + 1}</span>{label}
        </li>;
      })}
    </ol>
    <div className="rw-dialog-content">{children}</div>
  </Modal>;
}

export function RefundRow({ label, children, highlight }: { label: ReactNode; children: ReactNode; highlight?: boolean }) {
  return <div className={highlight ? 'rw-amount-highlight' : 'rw-money-row'}><span>{label}</span><strong>{children}</strong></div>;
}

const documentStates: Record<string, string> = {
  draft: 'Bản nháp', pending_approval: 'Chờ duyệt', approved: 'Đã duyệt, chờ ghi sổ', posted: 'Đã ghi sổ',
};
const stepTitles: Record<Phase, string> = {
  proposed: 'Phê duyệt hoàn tiền', reviewed: 'Phê duyệt hoàn tiền', approved: 'Thực hiện hoàn tiền',
  executed: 'Đối soát khoản hoàn', reconciled: 'Kết quả hoàn tiền', completed: 'Kết quả hoàn tiền', rejected: 'Kết quả yêu cầu',
};
const auditLabels: Record<string, string> = {
  created: 'Tạo yêu cầu', resolution_approve: 'Duyệt phương án', financial_adjustment_posted: 'Ghi sổ chứng từ giảm',
  refund_approve: 'Phê duyệt khoản hoàn', refund_execute: 'Ghi có ví', refund_reconcile: 'Đối soát', order_cancelled: 'Hoàn tất hủy đơn',
};

type CreditDocument = FinancialDocument & { evidence_attachment_id?: number };
type Command = { key: string; label: string; description: string; confirm: string; blocked?: string; execute: () => Promise<unknown> };
type WalletRequest = (path: string, body: object) => Promise<unknown>;

function financialCommand(id: number, operation: string, body: object, request: (payload: object) => Promise<unknown>) {
  return async () => {
    await request(financialActionIntent(id, operation, body));
    completeFinancialIntention(id, operation);
  };
}

function nextCommand(detail: CaseDetail, state: Phase, document: CreditDocument | undefined,
  documents: CreditDocument[], permissions: string[], actorId: number, walletRequest: WalletRequest): Command | undefined {
  const allowed = (permission: string, actorAllowed = true) => {
    if (!permissions.includes(permission)) return 'Cần nhân viên có quyền xử lý bước này.';
    if (!actorId) return 'Chưa xác minh được tài khoản thao tác. Tải lại hồ sơ để tiếp tục.';
    if (!actorAllowed) return 'Cần một nhân viên khác có quyền thực hiện bước này.';
  };
  const singleActor = detail.wallet_cancellation_single_actor === true;
  const resolution = detail.resolution;
  if (!detail.wallet_cancellation || state === 'completed' || state === 'rejected') return;
  if (resolution && !resolution.approved_by) {
    const pendingDocuments = documents.filter(doc => doc.status === 'pending_approval');
    if (permissions.includes('refund.approve') && pendingDocuments.some(doc => doc.adjustment_type !== 'credit' || doc.reversal_of_id)) return;
    const includesDocuments = permissions.includes('refund.approve') && pendingDocuments.length > 0;
    return {
      key: 'approve-plan', label: includesDocuments ? 'Duyệt phương án và chứng từ giảm' : 'Duyệt phương án',
      description: includesDocuments ? 'Phê duyệt phương án hủy và các chứng từ chờ duyệt đang hiển thị. Chứng từ chưa ghi sổ, ví chưa thay đổi.' : 'Phê duyệt phương án hoàn và hủy đơn. Ví chưa thay đổi.',
      confirm: 'Đã kiểm tra nguồn thu và căn cứ hủy đơn.',
      blocked: allowed('approve', singleActor || Number(resolution.proposed_by) !== actorId),
      execute: () => caseRequest(`/${detail.id}/resolution`, {
        action: 'approve', version: resolution.version, source_checked: true,
        decision_note: 'Đã kiểm tra nguồn thu và căn cứ hoàn tiền theo hồ sơ.',
      }),
    };
  }
  if (!resolution?.approved_by) return;
  if (document) {
    const post = document.status === 'approved';
    const submit = document.status === 'draft';
    const action = post ? 'post' : submit ? 'submit' : 'approve';
    return {
      key: `document:${document.id}:${action}`,
      label: post ? 'Ghi sổ chứng từ giảm' : submit ? 'Gửi duyệt chứng từ giảm' : 'Duyệt chứng từ giảm',
      description: post ? 'Ghi nhận số giảm nghĩa vụ bên dưới và chuẩn bị khoản hoàn từ nguồn đủ điều kiện. Ví chưa thay đổi.' : 'Xác nhận chứng từ giảm nghĩa vụ bên dưới. Ví chưa thay đổi.',
      confirm: 'Đã đối chiếu chứng từ giảm và phiếu thu gốc.',
      blocked: allowed(post ? 'refund.execute' : submit ? 'refund.propose' : 'refund.approve',
        submit || singleActor || (post ? Number(document.approved_by) !== actorId : Number(document.created_by) !== actorId || detail.can_self_approve_refund === true)),
      execute: financialCommand(detail.id, `document:${document.id}:${action}`, {
        action, version: document.version, note: 'Đã đối chiếu chứng từ giảm nghĩa vụ và phiếu thu gốc.',
      }, payload => caseRequest(`/${detail.id}/financial-adjustments/${document.id}/action`, payload)),
    };
  }
  const refund = detail.refunds.find(item => item.status === state) as (CaseDetail['refunds'][number] & { financial_adjustment_id?: number }) | undefined;
  if (state === 'reconciled') return {
    key: 'finish', label: 'Hoàn tất hủy đơn',
    description: 'Khoản hoàn đã đối soát. Hoàn tất hủy theo phương án đã duyệt.',
    confirm: 'Đã đối chiếu kết quả hoàn tiền và đơn hàng.',
    blocked: allowed('approve'),
    execute: () => walletRequest(`/${detail.id}/finish`, { version: detail.version }),
  };
  if (!refund || refund.settlement_method !== 'wallet') return;
  const operations = {
    proposed: { action: 'review', label: 'Xác nhận kiểm tra khoản hoàn', confirm: 'Đã kiểm tra nguồn tiền và số tiền đủ điều kiện hoàn.', description: 'Kiểm tra khoản hoàn theo chứng từ giảm đã ghi sổ.' },
    reviewed: { action: 'approve', label: 'Phê duyệt khoản hoàn', confirm: 'Đã đối chiếu nguồn thu và hạn mức hoàn.', description: 'Phê duyệt khoản hoàn vào đúng ví khách hàng. Ví chưa thay đổi.' },
    approved: { action: 'execute', label: `Hoàn ${money(refund.amount_vnd)} vào ví`, confirm: 'Đã kiểm tra đúng ví nhận và số tiền.', description: 'Ghi có số tiền đã duyệt vào ví khách hàng.' },
    executed: { action: 'reconcile', label: 'Xác nhận đối soát', confirm: 'Đã đối chiếu phiếu thu, khoản hoàn và giao dịch ví.', description: 'Xác nhận giao dịch đã ghi có. Hệ thống kiểm tra điều kiện hoàn tất hủy đơn theo phương án đã duyệt.' },
  } as const;
  const op = operations[state];
  const basis = documents.find(doc => doc.status === 'posted' && doc.id === refund.financial_adjustment_id)?.evidence_attachment_id ?? resolution.evidence_attachment_id;
  const independent = singleActor || (
    (op.action !== 'approve' || Number(refund.proposed_by) !== actorId) &&
    (op.action !== 'execute' || Number(refund.approved_by) !== actorId) &&
    (op.action !== 'reconcile' || Number(refund.executed_by) !== actorId)
  );
  return {
    ...op, key: `refund:${refund.id}:${op.action}`,
    blocked: allowed(`refund.${op.action}`, independent) ?? (op.action === 'review' && !basis ? 'Chưa có chứng từ làm căn cứ kiểm tra khoản hoàn.' : undefined),
    execute: financialCommand(detail.id, `wallet-refund:${refund.id}:${op.action}`, {
      action: op.action, version: detail.version, note: op.confirm,
      ...(op.action === 'review' ? { reviewed_eligible_vnd: refund.amount_vnd, basis_attachment_id: basis } : {}),
    }, payload => walletRequest(`/${detail.id}/refunds/${refund.id}`, payload)),
  };
}

export function WalletRefundDetail({ detail, permissions, actorId, busy, error, onClose, run, walletRequest }: {
  detail: CaseDetail; permissions: string[]; actorId: number; busy: boolean; error: string; onClose: () => void;
  run: (fn: () => Promise<unknown>) => void; walletRequest: WalletRequest;
}) {
  const [verified, setVerified] = useState(false);
  const [rejecting, setRejecting] = useState(false);
  const [reason, setReason] = useState('');
  const [proof, setProof] = useState<number>();
  const [previewError, setPreviewError] = useState('');
  const [preview, setPreview] = useState<{ url: string; pdf: boolean }>();
  useEffect(() => () => { if (preview) URL.revokeObjectURL(preview.url); }, [preview]);
  const state = phase(detail);
  const terminal = state === 'completed' || state === 'rejected';
  const later = ['approved', 'executed', 'reconciled', 'completed'].includes(state);
  const documents = ((detail as FinancialCase).financial_adjustments ?? []) as CreditDocument[];
  const creditDocs = documents.filter(doc => doc.adjustment_type === 'credit' && !doc.reversal_of_id && documentStates[doc.status]);
  const pending = creditDocs.find(doc => doc.status !== 'posted');
  const command = nextCommand(detail, state, pending, documents, permissions, actorId, walletRequest);
  const selectedRefund = detail.refunds.find(refund => refund.status === state);
  const vouchers = detail.wallet_cancellation_vouchers ?? [];
  const start = detail.actions.find(action => action.action === 'wallet_cancellation_started');
  const received = start?.data.source_received_vnd;
  const credited = detail.refunds.filter(refund => refund.credited_ledger_id && !refund.reversal_ledger_id);
  const historical = state === 'completed' || state === 'reconciled' ? credited : selectedRefund ? [selectedRefund] : [];
  const evidence = detail.attachments.filter(file => file.mime.startsWith('image/') || file.mime === 'application/pdf');
  const selectedFile = evidence.find(file => file.id === proof) ?? evidence[0];
  const lastEvent = (action: string) => detail.actions.filter(event => event.action === action &&
    (!selectedRefund || !event.data.refund_id || Number(event.data.refund_id) === selectedRefund.id)).at(-1);
  const approvalEvent = selectedRefund && lastEvent('refund_approve');
  const creditEvent = state === 'executed' && lastEvent('refund_execute');
  const supportUrl = `/customer-support?case=${detail.id}&finance=1`;
  const canReject = detail.wallet_cancellation && !terminal && permissions.includes('refund.reject') &&
    !detail.refunds.some(refund => refund.credited_ledger_id) && !creditDocs.some(doc => doc.status === 'posted');
  const missing = !terminal && !command;
  const adjustmentStep = command?.key.startsWith('document:');
  const stageLabel = adjustmentStep && pending ? documentStates[pending.status] : labels[state];
  const finalizationBlocker = state === 'reconciled'
    ? detail.actions.filter(event => event.action === 'wallet_cancellation_needs_finalization').at(-1)?.data.reason
    : undefined;
  const completedAudit = detail.actions.filter(event => auditLabels[event.action])
    .slice().sort((a, b) => a.id - b.id);
  return <><RefundDialog title={command?.key.startsWith('document:') ? 'Phê duyệt hoàn tiền' : stepTitles[state]}
    subtitle={[detail.code, detail.order?.order_code].filter(Boolean).join(' · ')} step={later ? 2 : 1}
    completed={state === 'completed'} busy={busy} onClose={onClose} footer={<>
      <span className="rw-footer-note">{rejecting ? 'Yêu cầu chưa ghi có ví.' : command?.description ?? (state === 'completed' ? 'Hồ sơ đã hoàn thành.' : '')}</span>
      {rejecting ? <>
        <Button disabled={busy} onClick={() => setRejecting(false)}>Quay lại</Button>
        <Button danger type="primary" loading={busy} disabled={reason.trim().length < 10} onClick={() => run(() => walletRequest(`/${detail.id}/reject`, { version: detail.version, reason: reason.trim() }))}>Xác nhận từ chối</Button>
      </> : <>
        {canReject && <Button danger disabled={busy} onClick={() => setRejecting(true)}>Từ chối</Button>}
        <Button disabled={busy} onClick={onClose}>Đóng</Button>
        {command && <Button type="primary" loading={busy} disabled={!verified || !!command.blocked} onClick={() => run(command.execute)}>{command.label}</Button>}
        {missing && <Link to={supportUrl}><Button type="primary">Mở hồ sơ hỗ trợ</Button></Link>}
        {terminal && detail.order && <Link to={`/orders/show/${detail.order.id}`}><Button type="primary">Xem đơn hàng</Button></Link>}
      </>}
    </>}>
    {typeof finalizationBlocker === 'string' && <Alert type="warning" showIcon title={finalizationBlocker} />}
    {(error || previewError) && <Alert type="error" showIcon title={error || previewError} />}
    <div className="rw-columns">
      <section>
        <div className="rw-section-heading"><h3>{state === 'completed' ? 'Kết quả xử lý' : 'Thông tin yêu cầu'}</h3><Tag color={state === 'completed' ? 'green' : state === 'rejected' ? 'red' : 'gold'}>{stageLabel}</Tag></div>
        <div className="rw-customer">
          <span className="rw-avatar">{detail.customer?.name?.split(' ').filter(Boolean).slice(-2).map(word => word[0]).join('') ?? '—'}</span>
          <div><strong>{detail.customer?.name ?? '—'}</strong><small>{detail.order?.order_code ?? '—'}</small></div>
        </div>
        {state === 'completed' ? <ol className="rw-audit">
          {completedAudit.map(event => <li key={event.id}><strong>{auditLabels[event.action]}</strong><small>{[event.author, date(event.created_at)].filter(Boolean).join(' · ')}</small></li>)}
        </ol> : <>
          <RefundRow label="Lý do yêu cầu">{detail.description || '—'}</RefundRow>
          <RefundRow label="Người đề xuất">{detail.actions.find(event => event.action === 'created')?.author ?? '—'}</RefundRow>
          <RefundRow label="Thời gian gửi">{date(detail.created_at)}</RefundRow>
          {approvalEvent?.author && <RefundRow label="Người phê duyệt">{approvalEvent.author}</RefundRow>}
          {creditEvent && creditEvent.author && <RefundRow label="Người ghi có">{creditEvent.author}</RefundRow>}
        </>}
        <div className="rw-evidence"><span><FileImageOutlined /> Minh chứng</span>
          {evidence.length > 1 && <Select aria-label="Chọn minh chứng" size="small" value={selectedFile?.id} onChange={setProof} options={evidence.map((file, index) => ({ value: file.id, label: `Tệp ${index + 1}` }))} />}
          {selectedFile ? <Button type="link" onClick={() => {
            setPreviewError('');
            void downloadAttachment(detail.id, selectedFile, true).then(url => {
              if (url) setPreview({ url, pdf: selectedFile.mime === 'application/pdf' });
            }).catch((err: Error) => setPreviewError(err.message));
          }}>Xem {selectedFile.mime === 'application/pdf' ? 'tệp' : 'ảnh'}</Button> : <strong>Không đính kèm</strong>}
        </div>
        {rejecting ? <label className="rw-reject">Lý do từ chối<Input.TextArea autoSize={{ minRows: 2, maxRows: 3 }} value={reason} maxLength={4000} onChange={event => setReason(event.target.value)} /></label>
          : command?.blocked ? <Alert type="warning" showIcon title={command.blocked} />
          : command && <Checkbox disabled={busy} checked={verified} onChange={event => setVerified(event.target.checked)}>{command.confirm}</Checkbox>}
        {missing && <Alert type="warning" showIcon title={!detail.wallet_cancellation ? 'Hồ sơ thuộc quy trình hỗ trợ chuyên sâu.' : !detail.resolution ? 'Chưa có phương án hủy làm căn cứ.' : 'Chưa có khoản hoàn đủ điều kiện để tiếp tục.'} description="Mở hồ sơ hỗ trợ để kiểm tra và bổ sung căn cứ xử lý." />}
      </section>
      <aside>
        <h3>{state === 'approved' ? 'Xác nhận ghi có' : later ? 'Giao dịch ví' : 'Đối chiếu khoản hoàn'}</h3>
        <RefundRow label="Ví nhận tiền">{detail.customer?.name ?? '—'}</RefundRow>
        {vouchers.map(voucher => <RefundRow key={voucher.id} label={<Link to={`/payment-vouchers/${voucher.id}`}>Phiếu thu {voucher.voucher_code}</Link>}>{money(voucher.paid_amount)}</RefundRow>)}
        {typeof received === 'number' && <RefundRow label="Cọc đã thực thu">{money(received)}</RefundRow>}
        {!later && creditDocs.map(doc => <RefundRow key={doc.id} label={<>Giảm nghĩa vụ<small>{doc.adjustment_code} · {documentStates[doc.status]}</small></>}>{money(doc.total_amount_vnd)}</RefundRow>)}
        {state === 'approved' && detail.balance_vnd != null && <RefundRow label="Số dư hiện tại">{money(detail.balance_vnd)}</RefundRow>}
        {state === 'approved' && detail.balance_vnd != null && selectedRefund && <RefundRow label="Số dư dự kiến">{money(Number(detail.balance_vnd) + Number(selectedRefund.amount_vnd))}</RefundRow>}
        {historical.filter(refund => refund.credited_ledger_id).map(refund => <div key={refund.id} className="rw-transaction">
          <RefundRow label="Mã giao dịch ví">{refund.payment_reference || `#${refund.credited_ledger_id}`}</RefundRow>
          <RefundRow label="Đã ghi có">{money(refund.amount_vnd)}</RefundRow>
          {refund.settlement_snapshot && <>
            <RefundRow label="Số dư trước giao dịch">{money(refund.settlement_snapshot.balance_before_vnd)}</RefundRow>
            <RefundRow label="Số dư sau giao dịch">{money(refund.settlement_snapshot.balance_after_vnd)}</RefundRow>
          </>}
          {refund.executed_at && <RefundRow label="Thời gian ghi có">{date(refund.executed_at)}</RefundRow>}
        </div>)}
        {later && state !== 'approved' ? <RefundRow highlight label={state === 'executed' ? 'Đã ghi có khoản này' : 'Tổng đã hoàn vào ví'}>{money(state === 'executed' ? selectedRefund?.amount_vnd ?? 0 : credited.reduce((total, item) => total + Number(item.amount_vnd), 0))}</RefundRow>
          : <RefundRow highlight label={state === 'rejected' ? 'Kết quả' : state === 'approved' ? 'Số tiền sẽ hoàn' : 'Khoản hoàn'}>
            {state === 'rejected' ? 'Đã từ chối' : selectedRefund ? money(selectedRefund.amount_vnd) : 'Chờ xác định'}
          </RefundRow>}
        {!later && state !== 'rejected' && <p className="rw-explainer">Chứng từ giảm điều chỉnh nghĩa vụ. Số tiền hoàn được xác định từ nguồn thu đủ điều kiện.</p>}
      </aside>
    </div>
  </RefundDialog>
  {preview && <Modal title="Minh chứng" open centered footer={null} onCancel={() => setPreview(undefined)}>
    {preview.pdf ? <iframe title="Minh chứng PDF" src={preview.url} style={{ width: '100%', height: '60vh', border: 0 }} />
      : <img src={preview.url} alt="Ảnh minh chứng" style={{ display: 'block', maxWidth: '100%', maxHeight: '65vh', margin: 'auto' }} />}
  </Modal>}</>;
}
