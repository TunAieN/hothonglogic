import { Alert, Spin } from 'antd';
import { useEffect, useState } from 'react';
import { useNavigate, useLocation } from 'react-router';
import { caseRequest, type CaseDetail } from './api';

export function LegacySupportRedirect() {
  const navigate = useNavigate();
  const location = useLocation();
  const [error, setError] = useState('');
  useEffect(() => {
    let active = true;
    const id = Number(new URLSearchParams(location.search).get('case'));
    if (!id) { void navigate('/customer-support' + location.search + location.hash, { replace: true }); return; }
    void caseRequest<{ case: CaseDetail }>(`/${id}`).then(({ case: c }) => {
      if (active) void navigate((c.module === 'incidents' || ['cn_warehouse', 'vn_warehouse'].includes(c.type) ? '/incident-management' : '/customer-support') + location.search + location.hash, { replace: true });
    }).catch(e => { if (active) setError(e.message); });
    return () => { active = false; };
  }, [navigate, location.search, location.hash]);
  return error ? <Alert type="error" title="Không thể mở liên kết hồ sơ cũ" description={error} /> : <Spin description="Đang mở đúng module cho hồ sơ…"><div style={{ minHeight: 120 }} /></Spin>;
}
