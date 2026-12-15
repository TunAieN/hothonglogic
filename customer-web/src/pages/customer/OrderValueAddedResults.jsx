import { useEffect, useState } from 'react';
import { getOrderValueAddedServices, valueAddedEvidenceUrl } from '../../api/customerPortal.js';
import { formatVnd } from '../../utils/customerFormatters.js';
import ValueAddedParcelConsent from '../../components/customer/ValueAddedParcelConsent.jsx';
import ValueAddedAdditionalRequest from '../../components/customer/ValueAddedAdditionalRequest.jsx';

const statuses = { waiting: 'Chờ thực hiện', in_progress: 'Đang thực hiện', completed: 'Đã hoàn thành', cancelled: 'Đã hủy', incident: 'Chờ xử lý sự cố' };

export default function OrderValueAddedResults({ orderId }) {
  return <OrderServiceResults key={orderId} orderId={orderId} />;
}

function OrderServiceResults({ orderId }) {
  const [result, setResult] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [open, setOpen] = useState(false);
  const [options, setOptions] = useState(null);
  const [revision, setRevision] = useState(0);
  const prepareLoad = () => {
    setBusy(true);
    setError('');
  };
  useEffect(() => {
    if (!open) return;
    let active = true;
    getOrderValueAddedServices(orderId).then(data => {
      if (active) {
        setResult(data.services);
        setOptions(data.value_added_options);
      }
    })
      .catch(reason => { if (active) setError(reason.message || 'Chưa tải được kết quả dịch vụ.'); })
      .finally(() => { if (active) setBusy(false); });
    return () => { active = false; };
  }, [orderId, open, revision]);

  return <section aria-label="Dịch vụ gia tăng"><h2>Dịch vụ gia tăng</h2>
    <button type="button" onClick={() => {
      if (!open) prepareLoad();
      setOpen(!open);
    }} aria-expanded={open}>{open ? 'Thu gọn kết quả dịch vụ' : 'Xem dịch vụ và ảnh kết quả'}</button>
    {open && <div>{busy && <p role="status">Đang tải kết quả dịch vụ…</p>}{error && <p role="alert">{error}</p>}
      <ValueAddedAdditionalRequest orderId={orderId} options={options} onRegistered={() => {
        prepareLoad();
        setRevision(value => value + 1);
      }} />
      {result?.length === 0 && <p>Đơn chưa đăng ký dịch vụ gia tăng.</p>}
      {result?.map(service => <article key={service.id}><h3>{service.name}</h3>{service.tasks.map(task => <div key={task.id}>
        <p>Kiện #{task.cn_package_id} · {task.status === 'in_progress' && task.calculation_snapshot?.work_confirmed_at ? 'Đã thực hiện, chờ cân cuối để chốt phí' : statuses[task.status] || 'Chờ xử lý'}{task.amount_vnd != null ? ` · ${formatVnd(task.amount_vnd)}` : ''}</p>
        {task.note && <p>{task.note}</p>}
        {task.parcel_scope_offer && <ValueAddedParcelConsent key={task.parcel_scope_offer.hash}
          taskId={task.id} offer={task.parcel_scope_offer} onAccepted={updated => setResult(current =>
            current?.map(row => row.id === service.id
              ? { ...row, tasks: row.tasks.map(item => item.id === updated.id ? updated : item) }
              : row) ?? current)} />}
        {(task.evidence_urls || []).filter(url => valueAddedEvidenceUrl(url)).map((url, index) => <a key={url} href={valueAddedEvidenceUrl(url)} target="_blank" rel="noopener noreferrer" style={{ marginRight: 16 }}>Ảnh kết quả {index + 1}</a>)}
      </div>)}</article>)}
    </div>}
  </section>;
}
