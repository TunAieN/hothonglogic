import { useState } from 'react';
import { Alert, Button } from 'antd';
import { useNavigate } from 'react-router';
import { caseRequest } from './api';

export function WarehouseCaseLink({ type, packageId }: { type: 'cn_warehouse' | 'vn_warehouse'; packageId: number | string }) {
  const navigate = useNavigate();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const open = async () => {
    if (busy) return;
    setBusy(true); setError('');
    try { const result = await caseRequest<{ id: number }>('/warehouse', { type, package_id: Number(packageId) }); navigate(`/incident-management?case=${result.id}`); }
    catch (reason) { setError(reason instanceof Error ? reason.message : 'Không thể liên kết hồ sơ.'); }
    finally { setBusy(false); }
  };
  return <><Button onClick={open} loading={busy}>Mở / liên kết hồ sơ sự cố</Button>{error && <Alert type="error" title={error} />}</>;
}
