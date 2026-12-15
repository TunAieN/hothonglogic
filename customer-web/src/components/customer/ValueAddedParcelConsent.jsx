import { useState } from 'react';
import { acceptValueAddedParcelScope } from '../../api/customerPortal.js';
import ServicePriceSummary from './ServicePriceSummary.jsx';

export default function ValueAddedParcelConsent({ taskId, offer, onAccepted }) {
  const [accepted, setAccepted] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function confirm() {
    if (!accepted || busy) return;
    setBusy(true);
    setError('');
    try {
      const { task } = await acceptValueAddedParcelScope(taskId, offer.hash);
      onAccepted(task);
    } catch (reason) {
      setAccepted(false);
      setError(reason.message || 'Chưa lưu được xác nhận. Vui lòng tải lại chi tiết kiện.');
    } finally {
      setBusy(false);
    }
  }

  return <fieldset disabled={busy}>
    <legend>Xác nhận {offer.price.name} cho toàn kiện {offer.tracking || ''}</legend>
    <ul>{offer.items.map(item => <li key={item.id}>
      {item.name} × {item.quantity}{item.selected ? '' : ' (ngoài phạm vi ban đầu)'}
    </li>)}</ul>
    <details>
      <summary>Bảng giá phiên bản {offer.price.version}</summary>
      <ServicePriceSummary service={offer.price} />
    </details>
    <label><input type="checkbox" checked={accepted} onChange={event => setAccepted(event.target.checked)} />
      Tôi đồng ý gia cố toàn kiện và thanh toán theo bảng giá trên.
    </label>
    <button type="button" disabled={!accepted || busy} onClick={confirm}>{busy ? 'Đang xác nhận…' : 'Xác nhận gia cố toàn kiện'}</button>
    {error && <p role="alert">{error}</p>}
  </fieldset>;
}
