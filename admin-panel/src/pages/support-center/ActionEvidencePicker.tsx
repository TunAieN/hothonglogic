import { Alert, Checkbox, Select, Space } from 'antd';
import { useRef, useState } from 'react';
import { caseRequest, type Attachment, type CaseDetail } from './api';

export function ActionEvidencePicker({ value, onChange, id, label = 'Chứng cứ hành động', caseValue: c, busy, disabled, run, category = 'document', financial = false, sharing }: {
  value?: number; onChange?: (value?: number) => void; id?: string; label?: string; caseValue: CaseDetail; busy: boolean; disabled?: boolean;
  run: (work: () => Promise<unknown>) => Promise<void>; category?: string; financial?: boolean; sharing?: 'public' | 'internal';
}) {
  const [added, setAdded] = useState<Attachment[]>([]);
  const [shared, setShared] = useState(false);
  const [error, setError] = useState('');
  const input = useRef<HTMLInputElement>(null);
  const options = [...new Map([...c.attachments, ...added].map(a => [a.id, a])).values()].filter(a => !sharing || (sharing === 'internal' ? a.internal : !a.internal));
  return <Space orientation="vertical" style={{ width: '100%' }}>
    <Select id={id} aria-label={label} value={value} allowClear disabled={busy || disabled} onChange={onChange} style={{ width: '100%' }} placeholder="Dùng lại chứng cứ đã có hoặc tải ngay bên dưới" options={options.map(a => ({ value: a.id, label: `${a.name} · ${a.internal ? 'Nội bộ' : 'Khách được xem'}` }))} />
    {!disabled && <><label className="sc-inline-upload">Tải chứng cứ cho bước này<input ref={input} aria-label={`Tải ${label}`} type="file" multiple disabled={busy} accept="image/jpeg,image/png,image/webp,application/pdf" onChange={event => {
      const files = Array.from(event.target.files || []); event.target.value = '';
      if (!files.length) return;
      if (files.length > 5 || files.some(f => f.size > 5 * 1024 * 1024 || !['image/jpeg', 'image/png', 'image/webp', 'application/pdf'].includes(f.type))) { setError('Chọn tối đa 5 ảnh/PDF, mỗi tệp không quá 5 MB.'); return; }
      setError('');
      void run(async () => { const data = new FormData(); files.forEach(f => data.append('files[]', f)); data.append('internal', financial || sharing === 'internal' || (sharing !== 'public' && !shared) ? '1' : '0'); data.append('evidence_category', financial ? 'payment' : category); const response = await caseRequest<{ attachments: Attachment[] }>(`/${c.id}/attachments`, data); setAdded(previous => [...previous, ...response.attachments]); if (response.attachments[0]) onChange?.(response.attachments[0].id); });
    }} /></label>{!financial && !sharing && <Checkbox checked={shared} disabled={busy} onChange={e => setShared(e.target.checked)}>Chia sẻ tệp mới với khách (mặc định nội bộ)</Checkbox>}</>}
    {error && <Alert type="error" title={error} />}
  </Space>;
}
