import { scopedReadFetch } from "../../shared/data/readRequests";
import { supportQaHeaders } from './qaContextState';
import { BACKEND_API_URL, getGraphqlAuthHeaders } from '../../providers/graphqlClient';

export type SupportModule = 'customer' | 'incidents';
export const modulePaths = { customer: '/customer-support', incidents: '/incident-management' };
export async function moduleRequest<T>(module: SupportModule, path = '', body?: unknown, options?: { signal?: AbortSignal }): Promise<T> {
  const response = await scopedReadFetch(`${BACKEND_API_URL}/api${modulePaths[module]}${path}`, {
    signal: body ? undefined : options?.signal, method: body ? 'POST' : 'GET', cache: 'no-store', headers: { ...getGraphqlAuthHeaders(), ...(path === '/work-context' ? {} : supportQaHeaders()), Accept: 'application/json', 'Content-Type': 'application/json' },
    ...(body ? { body: JSON.stringify(body) } : {}),
  });
  const result = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(result.errors ? Object.values(result.errors).flat().join(' ') : result.message || 'Không thể tải module.');
  return result;
}

export const incidentCategories: Record<string, string> = { tracking_mismatch: 'Vận đơn / chủ kiện chưa khớp', missing_package: 'Thiếu kiện trong lô', missing: 'Thiếu sản phẩm trong kiện', wrong_sku: 'Sai SKU / chủng loại', damaged: 'Hư hỏng', transport_loss: 'Thất lạc vận chuyển', shop_shortage: 'Shop gửi thiếu', shop_wrong: 'Shop gửi sai' };
