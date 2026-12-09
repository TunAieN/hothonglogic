import { useCallback, useEffect, useRef, useState } from 'react';
import { Check, CircleAlert, Info, LoaderCircle, Trash2 } from 'lucide-react';
import { getSelfCancellation, selfCancelOrder } from '../../api/customerPortal.js';
import { Modal, StatusBadge } from '../../components/customer/PortalComponents.jsx';
import ProductThumbnail from '../../components/customer/ProductThumbnail.jsx';
import { orderCny } from './orderMultiplatformPresentation.js';
import SupportRequestComposer from './SupportRequestComposer.jsx';
import s from './OrderListCancellation.module.css';
import './support-center.css';

const cancellationReasons = [
  ['no_longer_needed', 'Không còn nhu cầu mua hàng'],
  ['wrong_order', 'Đặt nhầm sản phẩm, số lượng hoặc phân loại'],
  ['change_product', 'Muốn thay đổi sản phẩm hoặc nhà cung cấp'],
  ['other', 'Lý do khác (vui lòng ghi rõ lý do)'],
];
const uncertainMessage = 'Không thể xác nhận kết quả hủy. Vui lòng kiểm tra lại trạng thái đơn.';

export default function OrderListCancellation({ order, eligibility: initial, supportRequested = false, routes, onClose, onCancelled, onEligibility, onCaseCreated }) {
  const [eligibility, setEligibility] = useState(initial);
  const [support, setSupport] = useState(supportRequested);
  const [reasonCode, setReasonCode] = useState('');
  const [detail, setDetail] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [uncertain, setUncertain] = useState(false);
  const lock = useRef(false);
  const key = useRef(crypto.randomUUID());
  const close = useCallback(() => { if (!lock.current) onClose(); }, [onClose]);
  const reason = reasonCode === 'other' ? detail.trim() : cancellationReasons.find(([code]) => code === reasonCode)?.[1] || '';
  const valid = !!reasonCode && (reasonCode !== 'other' || detail.trim().length >= 5);
  const first = order.items?.[0];
  const quantity = order.quantity ?? order.items?.reduce((sum, item) => sum + Number(item.quantity || 0), 0) ?? 0;
  useEffect(() => {
    const previous = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    return () => { document.body.style.overflow = previous; };
  }, []);
  const assertEligibility = fresh => {
    if (typeof fresh?.can_self_cancel !== 'boolean' || typeof fresh?.can_request !== 'boolean') throw new Error(uncertainMessage);
  };
  const applyEligibility = fresh => { assertEligibility(fresh); setEligibility(fresh); onEligibility(order.id, fresh); };
  const reconcile = async () => {
    const fresh = await getSelfCancellation(order.id, key.current);
    assertEligibility(fresh);
    if (fresh.cancellation_result?.cancelled === true && fresh.cancellation_result.order?.status === 'cancelled') {
      onCancelled(fresh.cancellation_result.order); return;
    }
    applyEligibility(fresh); setUncertain(false);
    setError(fresh.order?.status === 'cancelled' ? 'Đơn hàng đã được hủy. Vui lòng mở Chi tiết để kiểm tra lịch sử.' : fresh.can_self_cancel ? 'Chưa ghi nhận kết quả hủy. Bạn có thể gửi lại cùng yêu cầu.' : 'Trạng thái đơn hàng vừa thay đổi. Bạn có thể gửi yêu cầu hủy để nhân viên hỗ trợ kiểm tra.');
  };
  const verifyOutcome = async () => {
    if (lock.current) return;
    lock.current = true; setBusy(true);
    try { await reconcile(); } catch { setError(uncertainMessage); }
    finally { lock.current = false; setBusy(false); }
  };
  const cancel = async event => {
    event.preventDefault();
    if (lock.current || uncertain || !eligibility.can_self_cancel || !valid) return;
    lock.current = true; setBusy(true); setError('');
    try {
      const result = await selfCancelOrder(order.id, { reason_code: reasonCode, ...(reasonCode === 'other' ? { reason_detail: detail.trim() } : {}), idempotency_key: key.current });
      if (result?.cancelled !== true || result.order?.status !== 'cancelled') throw new Error(uncertainMessage);
      onCancelled(result.order);
    } catch (failure) {
      const unknown = !failure.status || failure.status >= 500;
      setUncertain(unknown);
      setError(unknown ? uncertainMessage : failure.message || 'Không thể tự hủy đơn.');
      try {
        if (unknown) await reconcile();
        else applyEligibility(await getSelfCancellation(order.id));
      } catch { /* The outcome remains unknown until an explicit status check succeeds. */ }
    } finally { lock.current = false; setBusy(false); }
  };
  const changeReason = code => { setReasonCode(code); key.current = crypto.randomUUID(); };
  if (support) return <div className="customer-support"><SupportRequestComposer open onClose={close} orders={[order]}
    prefill={{ order: order.id, type: 'cancel', title: `Yêu cầu hủy đơn ${order.order_code}`, description: reason, eligibility_reason: eligibility.reason }}
    closeHint="Yêu cầu sẽ được CSKH kiểm tra trước khi xử lý." onCreated={onCaseCreated} /></div>;
  return <Modal open title="Xác nhận hủy đơn hàng" description="Bạn đang yêu cầu hủy đơn mua hộ. Vui lòng chọn lý do hủy để chúng tôi ghi nhận." icon={Trash2} onClose={close} className={s.dialog}>
    <form onSubmit={cancel} aria-busy={busy}>
      <div className={s.body}>
        <div className={s.orderCard}>
          <ProductThumbnail src={first?.product_image} alt={first?.product_name || 'Sản phẩm chính'} eager className={s.thumbnail} />
          <div className={s.orderInfo}><strong>{order.order_code}</strong><p>Số lượng: {quantity}{order.item_count > 1 && ` · ${order.item_count} SKU`}<span> · {order.creation_source === 'customer_portal' ? 'Tổng tiền tạm tính' : 'Giá trị ghi nhận'}: {orderCny(order)}</span></p></div>
          <StatusBadge status={eligibility.order?.status || order.status} />
        </div>
        {eligibility.can_self_cancel && !uncertain ? <div className={s.eligible}><Check size={26} /><div><strong>Đủ điều kiện hủy đơn</strong><p>{eligibility.reason || 'Hệ thống đã kiểm tra: đơn chưa bắt đầu mua hàng và chưa có khoản thu cần xử lý.'}</p></div></div>
          : <div className={s.blocked}><CircleAlert size={26} /><div><strong>{uncertain ? 'Đang xác minh kết quả hủy' : 'Không thể tự hủy đơn'}</strong><p>{uncertain ? uncertainMessage : eligibility.reason}</p></div></div>}
        <fieldset className={s.reasons} disabled={busy || uncertain || !eligibility.can_self_cancel}>
          <legend>Lý do hủy đơn <span aria-hidden="true">*</span></legend>
          {cancellationReasons.map(([code, label]) => <label key={code} className={s.reason} data-selected={reasonCode === code || undefined}>
            <input type="radio" name="cancellation-reason" value={code} checked={reasonCode === code} onChange={() => changeReason(code)} required /><span>{label}</span>
          </label>)}
          {reasonCode === 'other' && <label className={s.other}>Chi tiết lý do hủy<textarea autoFocus required minLength={5} maxLength={2000} rows={3} value={detail}
            onChange={event => { setDetail(event.target.value); key.current = crypto.randomUUID(); }} placeholder="Vui lòng nhập lý do hủy đơn..." /><small>Nhập ít nhất 5 ký tự.</small></label>}
        </fieldset>
        <div className={s.notice}><Info size={24} /><div><strong>Lưu ý</strong><ul><li>Sau khi hủy thành công, đơn chuyển sang trạng thái <b>Đã hủy</b> và không thể khôi phục bằng thao tác thông thường.</li><li>Nếu muốn mua lại, bạn có thể tạo yêu cầu mua hộ mới.</li></ul></div></div>
        {error && <p role="alert" className={s.error}>{error}</p>}
      </div>
      <footer className={s.footer}><button type="button" className={s.keep} disabled={busy} onClick={close}>Giữ đơn hàng</button>
        {uncertain ? <button type="button" className={s.keep} disabled={busy} onClick={verifyOutcome}>{busy ? 'Đang kiểm tra…' : 'Kiểm tra trạng thái đơn'}</button>
          : eligibility.can_self_cancel ? <button type="submit" className={s.confirm} disabled={busy || !valid}>{busy ? <LoaderCircle className={s.spin} size={19} /> : <Trash2 size={19} />}{busy ? 'Đang hủy…' : 'Xác nhận hủy'}</button>
            : eligibility.can_request ? eligibility.existing_case ? <a className={s.keep} href={`${routes.support}?case=${eligibility.existing_case.id}`}>Mở hồ sơ {eligibility.existing_case.code}</a> : <button type="button" className={s.keep} onClick={() => setSupport(true)}>Gửi yêu cầu hủy</button>
              : <a className={s.keep} href={routes.support}>Hỗ trợ hậu mãi</a>}
      </footer>
    </form>
  </Modal>;
}
