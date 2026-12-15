import { GraphQLClient } from 'graphql-request';
import { GRAPHQL_API_URL, getGraphqlAuthHeaders } from '../../providers/graphqlClient';
import { graphqlReadFetch } from '../../shared/data/readRequests';

class DepositPolicyLoadError extends Error {}

// Validate only these policy reads; never retry a financial mutation automatically.
export const depositPolicyFetch: typeof fetch = async (input, init) => {
  let response: Response;
  try { response = await graphqlReadFetch(input, init); }
  catch { throw new DepositPolicyLoadError('Không kết nối được backend để tải chính sách đặt cọc. Vui lòng thử lại.'); }
  const context = `HTTP ${response.status}`;
  if (!response.ok) throw new DepositPolicyLoadError(`Không tải được chính sách đặt cọc (${context}). Vui lòng thử lại.`);
  let text: string;
  try { text = await response.clone().text(); }
  catch { throw new DepositPolicyLoadError(`Phản hồi chính sách đặt cọc bị gián đoạn (${context}). Vui lòng thử lại.`); }
  if (!text.trim()) throw new DepositPolicyLoadError(`Backend trả phản hồi rỗng khi tải chính sách đặt cọc (${context}). Vui lòng thử lại.`);
  if (!response.headers.get('content-type')?.toLowerCase().includes('json')) {
    throw new DepositPolicyLoadError(`Backend trả phản hồi không phải JSON khi tải chính sách đặt cọc (${context}). Vui lòng thử lại.`);
  }
  try { JSON.parse(text); }
  catch { throw new DepositPolicyLoadError(`Backend trả JSON không hợp lệ khi tải chính sách đặt cọc (${context}). Vui lòng thử lại.`); }
  return response;
};

export const depositPolicyClient = new GraphQLClient(GRAPHQL_API_URL, { fetch: depositPolicyFetch });
export const depositPolicyHeaders = getGraphqlAuthHeaders;
export const depositPolicyErrorMessage = (error: unknown) => error instanceof DepositPolicyLoadError
  ? error.message : 'Không tải được dữ liệu chính sách đặt cọc từ backend. Vui lòng thử lại.';
