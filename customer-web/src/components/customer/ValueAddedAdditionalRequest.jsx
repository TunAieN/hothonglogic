import { useId, useState } from 'react';
import { requestOrderValueAddedService } from '../../api/customerPortal.js';
import ServicePriceSummary from './ServicePriceSummary.jsx';
import ValueAddedItemScope from './ValueAddedItemScope.jsx';
import css from '../../pages/customer/ConsignmentWorkspace.module.css';

export default function ValueAddedAdditionalRequest({ orderId, options, onRegistered }) {
  const [serviceId, setServiceId] = useState('');
  const [positions, setPositions] = useState(null);
  const [acceptedScope, setAcceptedScope] = useState(null);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');
  const serviceGroup = useId();

  const service = options?.services.find(row => String(row.service_id) === serviceId);
  const scopedItems = positions == null ? options?.items : positions.map(index => options?.items[index]);
  const scope = service && scopedItems?.length && scopedItems.every(Boolean)
    ? JSON.stringify([service.rate_card_id, positions == null, scopedItems])
    : null;
  const ready = Boolean(scope && acceptedScope === scope);
  if (!options?.services.length) return null;

  async function submit() {
    if (!ready || busy) return;
    setBusy(true);
    setError('');
    setMessage('');
    try {
      await requestOrderValueAddedService(orderId, {
        service_id: service.service_id,
        rate_card_id: service.rate_card_id,
        scope: positions == null ? 'order' : 'items',
        item_ids: positions == null ? [] : scopedItems.map(item => item.id),
        consent_evidence: `Khách xác nhận ${service.name} theo bảng giá phiên bản ${service.version} tại chi tiết đơn.`,
      });
      setMessage('Đã đăng ký dịch vụ.');
      setServiceId('');
      setPositions(null);
      setAcceptedScope(null);
      onRegistered();
    } catch (reason) {
      setError(reason.message || 'Chưa đăng ký được dịch vụ.');
    } finally {
      setBusy(false);
    }
  }

  return <fieldset disabled={busy}>
    <legend>Đăng ký thêm dịch vụ</legend>
    <div className={css.serviceChoices} role="group" aria-label="Chọn dịch vụ">
      {options.services.map(row => <label key={row.service_id}>
        <input type="radio" name={serviceGroup} checked={serviceId === String(row.service_id)} onChange={() => {
          setServiceId(String(row.service_id));
          setAcceptedScope(null);
          setPositions(null);
          setError('');
          setMessage('');
        }} />
        <strong>{row.name}</strong>
      </label>)}
    </div>
    {service && <>
      <details><summary>Xem biểu phí · Phiên bản {service.version}</summary><ServicePriceSummary service={service} /></details>
      <ValueAddedItemScope name={service.name} items={options.items.map(item => item.product_name)} positions={positions}
        onChange={next => { setPositions(next); setAcceptedScope(null); }} />
      <label><input type="checkbox" checked={ready} onChange={event => setAcceptedScope(event.target.checked ? scope : null)} />
        Tôi đồng ý phạm vi dịch vụ và bảng giá này.
      </label>
      <button type="button" disabled={!ready || busy} onClick={submit}>{busy ? 'Đang đăng ký…' : 'Đăng ký dịch vụ'}</button>
    </>}
    {error && <p role="alert">{error}</p>}
    {message && <p role="status">{message}</p>}
  </fieldset>;
}
