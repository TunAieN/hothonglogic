import { Checkbox, Modal, Select, Space } from 'antd';
import { useState } from 'react';
import { type Attachment, type CaseDetail } from './api';
import { EvidenceGallery, EvidenceUpload } from './EvidenceGallery';

export function ActionEvidencePicker({ value, onChange, id, label = 'Chứng cứ hành động', caseValue: c, busy, disabled, run, category = 'document', financial = false, sharing, uploadPath, onPendingDirty }: {
  onPendingDirty?: (dirty:boolean)=>void; value?: number; onChange?: (value?: number) => void; id?: string; label?: string; caseValue: Pick<CaseDetail, 'id' | 'attachments'>; busy: boolean; disabled?: boolean; uploadPath?: string;
  run: (work: () => Promise<unknown>) => Promise<void>; category?: string; financial?: boolean; sharing?: 'public' | 'internal';
}) {
  const [added, setAdded] = useState<Attachment[]>([]),[shared,setShared]=useState(false),[guard,context]=Modal.useModal();
  const options = [...new Map([...c.attachments, ...added].map(a => [a.id, a])).values()].filter(a => !sharing || (sharing === 'internal' ? a.internal : !a.internal));
  return <Space orientation="vertical" style={{width:'100%'}}>{context}
    <Select id={id} aria-label={label} value={value} allowClear disabled={busy||disabled} onChange={onChange} style={{width:'100%'}} placeholder="Dùng lại chứng cứ đã có hoặc tải bổ sung" options={options.map(a=>({value:a.id,label:`${a.name} · ${a.internal?'Nội bộ':'Khách được xem'}`}))}/>
    <EvidenceGallery caseId={c.id} files={options.filter(a=>a.id===value)}/>
    {!disabled&&<><EvidenceUpload onDirtyChange={onPendingDirty} label={`Tải ${label}`} uploadPath={uploadPath||`/${c.id}/attachments`} internal={financial||sharing==='internal'||(sharing!=='public'&&!shared)} category={financial?'payment':category} disabled={busy} onUploaded={files=>{setAdded(old=>[...old,...files]);if(files[0])onChange?.(files[0].id);void run(async()=>{});}}/>
    {!financial&&!sharing&&<Checkbox checked={shared} disabled={busy} onChange={e=>{if(!e.target.checked){setShared(false);return;}guard.confirm({title:'Chia sẻ tệp mới với khách?',content:'Tệp được tải tiếp theo sẽ cho khách sở hữu hồ sơ xem. Chứng cứ nội bộ đã lưu giữ nguyên phạm vi.',okText:'Xác nhận chia sẻ tệp mới',cancelText:'Giữ nội bộ',onOk:()=>setShared(true)});}}>Chia sẻ tệp mới với khách (mặc định nội bộ)</Checkbox>}</>}
  </Space>;
}
