import { Fragment, useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Box, CheckCircle2, ChevronDown, ChevronUp, Image, ShieldCheck, X } from 'lucide-react';
import { getOrderValueAddedServices, valueAddedEvidenceUrl } from '../../api/customerPortal.js';
import ValueAddedParcelConsent from '../../components/customer/ValueAddedParcelConsent.jsx';
import ValueAddedAdditionalRequest from '../../components/customer/ValueAddedAdditionalRequest.jsx';
import css from './OrderValueAddedResults.module.css';

const labels = { waiting: 'Chờ thực hiện', in_progress: 'Đang thực hiện', completed: 'Đã thực hiện', cancelled: 'Đã hủy', incident: 'Chờ xử lý sự cố' };
const money = value => value == null || value === '' || !Number.isFinite(Number(value)) ? '—' : Number(value).toLocaleString('vi-VN') + ' đ';
const stamp = value => {
  if (!value) return null;
  const date = new Date(value);
  return Number.isNaN(date.valueOf()) ? null : date.toLocaleString('vi-VN', {timeZone:'Asia/Ho_Chi_Minh', dateStyle:'short', timeStyle:'short'});
};

function ServiceIcon({ name }) {
  if (/chống sốc/i.test(name)) return <ShieldCheck size={23}/>;
  if (/đóng gỗ/i.test(name)) return <svg viewBox="0 0 24 24" width="23" height="23" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinejoin="round" aria-hidden="true">
    <path d="M2 4h20v16H2zM5 4v16M19 4v16M5 7h14M5 17h14M5 17l9-10M10 17l9-10"/>
  </svg>;
  return <Box size={22}/>;
}

function Status({ task, service }) {
  const status = task?.status || service.status;
  const confirmed = status === 'in_progress' && task?.calculation_snapshot?.work_confirmed_at;
  const done = confirmed || status === 'completed';
  const label = !task && status !== 'cancelled' ? 'Chờ gắn kiện thực nhận'
    : confirmed ? 'Đã thực hiện' : labels[status] || 'Đang cập nhật';
  return <span className={css.badge} data-state={done ? 'done' : status}>{done && <CheckCircle2 size={15}/>}{label}</span>;
}

function Evidence({ row, close }) {
  const ref = useRef(null);
  useEffect(() => {
    const dialog = ref.current;
    dialog.showModal();
    return () => dialog.close();
  }, []);
  const { service, task, parcel, urls, snapshot } = row;
  const stages = {initial:'Nhập kho',before_service:'Trước gia cố',after_shock:'Sau bọc chống sốc',after_wood:'Sau đóng gỗ',final:'Cân cuối'};
  const records = [...row.records];
  if (snapshot.measurement_input && !records.some(m=>m.id && m.id===snapshot.measurement_id)) {
    records.push({...snapshot.measurement_input, stage:snapshot.measurement_stage});
  }
  const at = stamp(task.completed_at || snapshot.work_confirmed_at);
  return <dialog className={css.modal} aria-label="Kết quả dịch vụ" ref={ref} onCancel={close}
    onClick={e=>{if(e.target===ref.current) close()}}>
    <div>
      <header><h2>{service.name} · {parcel}</h2><button type="button" aria-label="Đóng" onClick={close}><X size={21}/></button></header>
      <div className={css.body}>
        <Status service={service} task={task}/>
        {at && <p>Thời gian thực hiện · {at} (giờ Việt Nam)</p>}
        {task.note && <p>Ghi chú · {task.note}</p>}
        {task.actual_quantity != null && <p>Số lượng · {task.actual_quantity}</p>}
        {records.map((input,i)=><p key={i}>
          <strong>{stages[input.stage] || 'Cân đo'}</strong>
          {input.measured_at && ' · '+stamp(input.measured_at)}
          {input.weight_kg!=null && ' · '+Number(input.weight_kg)+' kg'}
          {[input.length_cm,input.width_cm,input.height_cm].every(v=>v!=null) && ' · '+[input.length_cm,input.width_cm,input.height_cm].map(Number).join(' × ')+' cm'}
          {input.volume_m3!=null && ' · '+Number(input.volume_m3)+' m³'}
          {input.chargeable_kg!=null && ' · Tính cước '+Number(input.chargeable_kg)+' kg'}
        </p>)}
        {snapshot.rules?.pricing_policy==='wood_max_kg_m3_v1' && <p>Đóng gỗ lấy mức cao hơn, không cộng · {snapshot.components?.map(v=>(v.basis_unit==='m3'?'m³':'kg')+' '+money(v.amount_vnd)).join(' · ')}</p>}
        {urls.map((url,i)=><a key={url} href={url} target="_blank" rel="noopener noreferrer">
          <img src={url} alt={'Ảnh kết quả '+(i+1)} />Mở ảnh {i+1} trong thẻ mới
        </a>)}
      </div>
    </div>
  </dialog>;
}

export function ServiceCard({ services, packages, assembly, measurements, onAccepted, children }) {
  const [expanded, toggle] = useState(true);
  const [selected, select] = useState(null);
  if (!services?.length) return null;
  const rows = services.flatMap(service => (service.tasks?.length ? service.tasks : [null]).map(task => {
    const id = task?.cn_package_id;
    const parcel = packages?.find(p=>String(p.package_id)===String(id))?.tracking_number
      || task?.parcel_scope_offer?.tracking || (id ? 'Kiện #'+id : '—');
    const urls = (task?.evidence_urls || []).map(url=>valueAddedEvidenceUrl(url)).filter(Boolean);
    const snapshot = task?.calculation_snapshot || {};
    const records = (measurements || []).filter(m=>id && m.cn_package_id===id);
    const intake = assembly?.packages?.find(p=>p.id===id)?.intake;
    if (intake?.weight_kg && !records.some(m=>m.stage==='initial')) records.unshift({...intake,stage:'initial'});
    return { service, task, parcel, urls, snapshot, records };
  }));
  return <section className={css.card} aria-label="Dịch vụ gia tăng">
    <header className={css.header}>
      <h2><Box size={23}/>Dịch vụ gia tăng <span>{services.length}</span></h2>
      <button type="button" aria-expanded={expanded} onClick={()=>toggle(!expanded)}>
        {expanded ? <>Thu gọn <ChevronUp size={17}/></> : <>Mở rộng <ChevronDown size={17}/></>}
      </button>
    </header>
    <div hidden={!expanded}>
      <table className={css.table}>
        <thead><tr><th>Dịch vụ</th><th>Mã kiện</th><th>Trạng thái</th><th>Chi phí</th><th>Kết quả</th></tr></thead>
        <tbody>{rows.map(row=>{
          const {task,service,parcel,urls,snapshot}=row;
          const pending = snapshot.warehouse_only_finance_pending;
          const confirmed = task?.status==='in_progress' && snapshot.work_confirmed_at;
          const details = task && (urls.length || row.records.length || task.note || task.completed_at || snapshot.work_confirmed_at || snapshot.measurement_input || snapshot.components || task.actual_quantity!=null);
          return <Fragment key={service.id+'-'+task?.id}>
            <tr>
              <td><div className={css.name}><ServiceIcon name={service.name}/>{service.name}</div></td>
              <td data-label="Mã kiện">{parcel}</td>
              <td data-label="Trạng thái"><Status task={task} service={service}/></td>
              <td data-label="Chi phí">{money(pending ? null : task?.amount_vnd)}</td>
              <td data-label="Kết quả">{details ? <button type="button" onClick={()=>select(row)}>
                {urls.length ? <><Image size={18}/>Xem ảnh</> : 'Chi tiết'}
              </button> : '—'}</td>
            </tr>
            {(pending || confirmed || task?.parcel_scope_offer || (task?.amount_vnd==null && task?.pricing?.reasons?.length>0)) && <tr className={css.notes}><td colSpan={5}>
              {pending ? <p>Đã thực hiện — Chưa đủ điều kiện tính phí</p> : confirmed && <p>Đã thực hiện, chờ cân cuối để chốt phí</p>}
              {pending && assembly?.packages?.some(p=>p.id===task.cn_package_id && p.has_final_measurement===false) && <p>Chờ cân đo cuối.</p>}
              {task?.amount_vnd==null && task?.pricing?.reasons?.map(reason=><p key={reason}>{reason}</p>)}
              {task?.parcel_scope_offer && <ValueAddedParcelConsent key={task.parcel_scope_offer.hash} taskId={task.id} offer={task.parcel_scope_offer} onAccepted={updated=>onAccepted(service.id,updated)}/>}
            </td></tr>}
          </Fragment>;
        })}</tbody>
      </table>
      {children}
    </div>
    {selected && <Evidence row={selected} close={()=>select(null)}/>}
  </section>;
}

export function Registration({ options, orderId, onRegistered }) {
  return options?.services?.length ? <details className={css.register}>
    <summary>Đăng ký thêm dịch vụ</summary>
    <ValueAddedAdditionalRequest orderId={orderId} options={options} onRegistered={onRegistered}/>
  </details> : null;
}

export default function OrderValueAddedResults(props) {
  return <OrderServiceResults key={props.orderId} {...props}/>;
}

function OrderServiceResults({orderId, packages, actions}) {
  const [result, setResult] = useState(null);
  const [error, setError] = useState('');
  const [revision, setRevision] = useState(0);
  const reload = () => { setError(''); setRevision(n=>n+1); };
  useEffect(()=>{
    let active = true;
    getOrderValueAddedServices(orderId).then(data=>{
      if (!Array.isArray(data?.services)) throw new Error('Chưa tải được kết quả dịch vụ.');
      if(active) setResult(data);
    }).catch(reason=>{if(active) setError(reason.message || 'Chưa tải được kết quả dịch vụ.');});
    return ()=>{active=false};
  },[orderId,revision]);
  if (error) return <p role="alert">{error} <button type="button" onClick={reload}>Thử lại</button></p>;
  if (!result) return null;
  const registration = <Registration options={result.value_added_options} orderId={orderId} onRegistered={reload}/>;
  if (!result.services.length) return actions?.current ? createPortal(registration, actions.current) : registration;
  return <ServiceCard services={result.services} packages={packages}
    onAccepted={(id,updated)=>setResult(current=>({...current,services:current.services.map(row=>row.id===id ?
      {...row,tasks:row.tasks.map(t=>t.id===updated.id?updated:t)}:row)}))}>
    {registration}
  </ServiceCard>;
}
