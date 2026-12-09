import { Alert, Button, Modal, Space, Tag } from 'antd';
import { useEffect, useRef, useState } from 'react';
import { BACKEND_API_URL, getGraphqlAuthHeaders } from '../../providers/graphqlClient';
import { date, type Attachment } from './api';
import './proposal-evidence.css';

const images = ['image/jpeg', 'image/png', 'image/webp'];
export function EvidenceGallery({ files, caseId, workId, onSelect }: { files: Attachment[]; caseId: number; workId?: number; onSelect?: (id: number) => void }) {
  const [resources, setResources] = useState<Record<number, { url?: string; error?: string }>>({});
  const [index, setIndex] = useState<number>();
  const [zoom, setZoom] = useState(1);
  const [retry, setRetry] = useState(0);
  const fingerprint = files.map(f => `${f.id}:${f.mime}`).join(',');
  useEffect(() => {
    const abort = new AbortController(), urls: string[] = []; let active = true;
    setResources({});
    for (const f of files) {
      if (![...images, 'application/pdf'].includes(f.mime)) continue;
      const path = workId ? `/api/support-cases/my-work/${workId}/evidence?attachment=${f.id}` : `/api/support-cases/${caseId}/attachments/${f.id}`;
      void fetch(BACKEND_API_URL + path, { headers: getGraphqlAuthHeaders(), signal: abort.signal, cache: 'no-store' }).then(async r => {
        if (!r.ok) throw new Error(`Không thể xem chứng cứ (HTTP ${r.status}). Kiểm tra quyền hoặc thử lại.`);
        const blob = await r.blob();
        if (blob.type.split(';')[0] !== f.mime) throw new Error('Định dạng phản hồi không khớp chứng cứ; không mở preview.');
        if (!active) return;
        const url = URL.createObjectURL(blob); urls.push(url); setResources(old => ({ ...old, [f.id]: { url } }));
      }).catch(e => { if (active && e.name !== 'AbortError') setResources(old => ({ ...old, [f.id]: { error: e.message } })); });
    }
    return () => { active = false; abort.abort(); urls.forEach(url => URL.revokeObjectURL(url)); };
    // Only immutable file IDs/MIME and the authorized source define these resources.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [fingerprint, caseId, workId, retry]);
  const current = index === undefined ? undefined : files[index];
  const download = async (file: Attachment) => {
    const path = workId ? `/api/support-cases/my-work/${workId}/evidence?attachment=${file.id}` : `/api/support-cases/${caseId}/attachments/${file.id}`;
    try { const r = await fetch(BACKEND_API_URL + path, { headers: getGraphqlAuthHeaders() }); if (!r.ok) throw new Error('Không có quyền tải chứng cứ.'); const url = URL.createObjectURL(await r.blob()); const a = document.createElement('a'); a.href = url; a.download = file.name; a.click(); setTimeout(() => URL.revokeObjectURL(url), 5000); }
    catch(e) { setResources(old => ({...old, [file.id]: {...old[file.id], error: e instanceof Error ? e.message : 'Không tải được file.'}})); }
  };
  return <div className="evidence-gallery">
    {files.map((f, i) => <article className="evidence-card" key={f.id}>
      {images.includes(f.mime) && resources[f.id]?.url ? <button type="button" className="evidence-thumb" aria-label={`Xem ảnh ${f.name}`} onClick={() => { setIndex(i); setZoom(1); }}><img src={resources[f.id].url} alt={f.name} /></button> : <span className="evidence-file-kind">{f.mime === 'application/pdf' ? 'PDF' : 'Tệp'}</span>}
      <strong>{f.name}</strong><small>{Math.ceil(f.size / 1024)} KB · #{f.id}</small>
      <small>{f.uploaded_by || 'Người tải chưa được ghi nhận'} · {date(f.created_at)}</small>
      <Tag color={f.internal ? 'gold' : 'green'}>{f.internal ? 'Nội bộ' : 'Được chia sẻ với khách'}</Tag><span>Đã lưu vào hồ sơ{workId || f.work_ids?.length ? ' / công việc' : ''}</span>
      {f.work_ids?.length ? <small>Công việc nguồn: {f.work_ids.map(id => `CV-${id}`).join(', ')}</small> : null}
      {f.used_by?.length ? <small>Đang dùng: {f.used_by.join(', ')}</small> : null}
      {resources[f.id]?.error && <Alert type="error" title={resources[f.id].error} action={<Button onClick={() => setRetry(v => v + 1)}>Thử lại</Button>} />}
      <Space wrap>{[...images, 'application/pdf'].includes(f.mime) && <Button disabled={!resources[f.id]?.url} onClick={() => { setIndex(i); setZoom(1); }}>Xem</Button>}<Button onClick={() => void download(f)}>Tải xuống</Button>{onSelect && <Button onClick={() => onSelect(f.id)}>Dùng làm căn cứ</Button>}</Space>
      {![...images, 'application/pdf'].includes(f.mime) && <small>Định dạng này chỉ hỗ trợ tải xuống, không thực thi preview.</small>}
    </article>)}
    <Modal title={current ? `Xem chứng cứ: ${current.name}` : 'Xem chứng cứ'} className="evidence-lightbox" width={1180} centered open={!!current} onCancel={() => setIndex(undefined)} footer={current && <Space wrap><Button onClick={() => void download(current)}>Tải xuống</Button><Button disabled={index === 0} onClick={() => { setIndex(i => (i || 0) - 1); setZoom(1); }}>Ảnh trước</Button><Button disabled={index === files.length - 1} onClick={() => { setIndex(i => (i || 0) + 1); setZoom(1); }}>Ảnh sau</Button><Button onClick={() => setZoom(v => Math.max(.25, v - .25))}>Thu nhỏ</Button><Button onClick={() => setZoom(v => Math.min(4, v + .25))}>Phóng to</Button><Button onClick={() => setZoom(1)}>Vừa màn hình</Button><Button onClick={() => setIndex(undefined)}>Đóng ảnh</Button></Space>} destroyOnHidden>
      {current && (resources[current.id]?.url ? <div className="evidence-viewer">{images.includes(current.mime) ? <img alt={`Chứng cứ ${current.name}`} src={resources[current.id].url} style={{width: `${zoom * 100}%`, maxWidth: zoom === 1 ? '100%' : 'none'}} /> : current.mime === 'application/pdf' ? <><iframe sandbox="" title={`PDF ${current.name}`} src={resources[current.id].url} /><p>Nếu trình duyệt không hỗ trợ xem PDF an toàn, hãy chọn Tải xuống.</p></> : <p>Chỉ hỗ trợ tải xuống.</p>}</div> : <Alert type="warning" title={resources[current.id]?.error || 'Đang tải chứng cứ có kiểm tra quyền…'} />)}
    </Modal>
  </div>;
}

export function EvidenceUpload({ label, uploadPath, internal = true, category = 'document', onUploaded, onLink, disabled, onDirtyChange }: { onDirtyChange?: (dirty:boolean)=>void; label: string; uploadPath: string; internal?: boolean; category?: string; onUploaded?: (files: Attachment[]) => void; onLink?: (file: Attachment) => Promise<void>; disabled?: boolean }) {
  const [files, setFiles] = useState<File[]>([]), [local, setLocal] = useState<string[]>([]), [state, setState] = useState<'selected'|'uploading'|'uploaded'|'saved'|'failed'>('selected'), [progress, setProgress] = useState(0), [error, setError] = useState('');
  const [uploaded, setUploaded] = useState<Attachment[]>([]);
  const inFlight=useRef(false);
  useEffect(() => { const urls=files.map(f => images.includes(f.type)?URL.createObjectURL(f):'');setLocal(urls);return()=>urls.forEach(u=>{if(u)URL.revokeObjectURL(u);}); }, [files]);
  const send = async () => {
    if (!files.length || inFlight.current) return;
    if (files.length > 5 || files.some(f => f.size > 5*1024*1024 || ![...images,'application/pdf'].includes(f.type))) {setError('Tối đa 5 ảnh/PDF, mỗi tệp không quá 5 MB.');setState('failed');return;}
    inFlight.current=true;setError('');setState(uploaded.length?'uploaded':'uploading');setProgress(0);
    try {
      let saved=uploaded;
      if(!saved.length) saved=await new Promise<Attachment[]>((resolve,reject)=>{const x=new XMLHttpRequest();x.open('POST',BACKEND_API_URL+'/api/support-cases'+uploadPath);for(const[k,v]of Object.entries(getGraphqlAuthHeaders()))x.setRequestHeader(k,v);x.setRequestHeader('Accept','application/json');x.upload.onprogress=e=>{if(e.lengthComputable)setProgress(Math.round(e.loaded/e.total*100));};x.onerror=()=>reject(new Error('Mất kết nối khi tải file.'));x.onload=()=>{let data;try{data=JSON.parse(x.responseText);}catch{reject(new Error('Phản hồi upload không hợp lệ.'));return;}if(x.status<200||x.status>=300){reject(new Error(data.message||'Upload thất bại.'));return;}resolve(data.attachments);};const body=new FormData();files.forEach(f=>body.append('files[]',f));body.append('internal',internal?'1':'0');body.append('evidence_category',category);x.send(body);});
      setUploaded(saved);setState('uploaded');onUploaded?.(saved);
      if(onLink&&saved[0])await onLink(saved[0]);
      setState('saved');onDirtyChange?.(false);
    } catch(e){setError(e instanceof Error?e.message:'Upload thất bại.');setState('failed');}finally{inFlight.current=false;}
  };
  const text = state==='selected'?'Đã chọn — Chưa tải lên':state==='uploading'?`Đang tải lên — ${progress}%`:state==='uploaded'?'Đã lưu tệp vào hồ sơ / công việc — Đang lưu chứng cứ chính và tiến độ':state==='saved'?(onLink?'Đã lưu vào công việc/hồ sơ':'Đã lưu vào hồ sơ; chọn Lưu phương án để gắn quyết định'):uploaded.length?'Đã lưu tệp — Chưa lưu kết quả / chứng cứ chính; thử lại':'Tải lên thất bại — Thử lại';
  return <section className="evidence-upload"><label>{label}<input aria-label={label} type="file" multiple accept="image/jpeg,image/png,image/webp,application/pdf" disabled={disabled||state==='uploading'||state==='uploaded'} onChange={e=>{setFiles(Array.from(e.target.files||[]));setUploaded([]);setState('selected');setError('');onDirtyChange?.(!!e.target.files?.length);e.target.value='';}} /></label>
    {!!files.length&&<><div className="evidence-pending">{files.map((f,i)=><article key={f.name+i}>{local[i]&&<img alt={`Đã chọn ${f.name}`} src={local[i]}/>}<span>{f.name} · {Math.ceil(f.size/1024)} KB</span>{state!=='uploading'&&!uploaded.length&&<Button onClick={()=>{setFiles(old=>old.filter((_,j)=>j!==i));if(files.length===1)onDirtyChange?.(false);}}>Bỏ file</Button>}</article>)}</div><p role="status">{text}</p>{state!=='saved'&&<Button disabled={disabled||state==='uploading'} onClick={()=>void send()}>{state==='failed'?'Thử lại tải / lưu liên kết':'Tải và lưu chứng cứ'}</Button>}</>}
    {error&&<Alert type="error" title={error}/>}
  </section>;
}
