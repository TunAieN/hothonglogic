import ServicePriceSummary from './ServicePriceSummary.jsx';
import css from '../../pages/customer/ConsignmentWorkspace.module.css';
import ValueAddedItemScope from './ValueAddedItemScope.jsx';

export default function ValueAddedSelector({ services = [], selected = [], onChange, disabled, items = [], scopes = {}, onScopeChange }) {
  if (!services.length) return null;
  return <fieldset className={css.section} disabled={disabled}>
    <legend>Dịch vụ gia tăng tùy chọn</legend>
    <div className={css.serviceChoices}>
      {services.map(service => <label key={service.service_id}>
        <input type="checkbox" checked={selected.includes(service.service_id)}
          onChange={event => onChange(event.target.checked ? [...selected, service.service_id] : selected.filter(id => id !== service.service_id))} />
        <strong>{service.name}</strong>
      </label>)}
    </div>
    <details><summary>Xem biểu phí</summary>
      {services.map(service => <div className={css.service} key={service.service_id}>
        <strong>{service.name} · Phiên bản {service.version}</strong><ServicePriceSummary service={service} />
      </div>)}
    </details>
    {services.filter(service => selected.includes(service.service_id) && onScopeChange).map(service =>
      <ValueAddedItemScope key={service.service_id} name={service.name} items={items}
        positions={scopes[service.service_id]} onChange={positions => onScopeChange(service.service_id, positions)} />)}
  </fieldset>;
}
