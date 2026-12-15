import { BACKEND_API_URL, getGraphqlAuthHeaders } from '../../providers/graphqlClient';

export async function feeRequest<T>(path = '', data?: unknown): Promise<T> {
  const response = await fetch(`${BACKEND_API_URL}/api/purchase-fees${path ? `/${path}` : ''}`, {
    method: data === undefined ? 'GET' : 'POST', headers: { ...getGraphqlAuthHeaders(), Accept:'application/json', 'Content-Type':'application/json' },
    ...(data === undefined ? {} : {body:JSON.stringify(data)}),
  });
  const body = await response.json();
  if (!response.ok) throw new Error(body.errors ? Object.values(body.errors).flat().join(' ') : body.message || 'Không thể tải phí mua hộ.');
  return body;
}
