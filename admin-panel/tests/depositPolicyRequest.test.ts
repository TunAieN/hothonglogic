import { beforeEach, expect, it, vi } from 'vitest';
import { depositPolicyFetch } from '../src/pages/orders/depositPolicyRequest';
import { graphqlReadFetch } from '../src/shared/data/readRequests';
vi.mock('../src/providers/graphqlClient', () => ({ GRAPHQL_API_URL: 'http://qa/graphql', getGraphqlAuthHeaders: () => ({}) }));
vi.mock('../src/shared/data/readRequests', () => ({ graphqlReadFetch: vi.fn() }));
beforeEach(() => { vi.mocked(graphqlReadFetch).mockReset(); });
it.each([
  [200, 'application/json', '', /phản hồi rỗng/],
  [200, 'application/json', '{', /JSON không hợp lệ/],
  [200, 'text/html', '<html>Error</html>', /không phải JSON/],
  [401, 'application/json', '{}', /HTTP 401/],
  [503, 'text/html', '', /HTTP 503/],
])('rejects invalid policy responses: %s %s', async (status, type, body, message) => {
  vi.mocked(graphqlReadFetch).mockResolvedValue(new Response(body, { status: Number(status), headers: { 'Content-Type': String(type) } }));
  await expect(depositPolicyFetch('http://qa/graphql', {})).rejects.toThrow(message as RegExp);
});
it('reports network loss without retrying automatically', async () => {
  vi.mocked(graphqlReadFetch).mockRejectedValue(new TypeError('Failed to fetch'));
  await expect(depositPolicyFetch('http://qa/graphql', {})).rejects.toThrow('Không kết nối được backend');
  expect(graphqlReadFetch).toHaveBeenCalledTimes(1);
});
it('leaves valid JSON unread so the GraphQL client can consume it', async () => {
  vi.mocked(graphqlReadFetch).mockResolvedValue(new Response('{"data":{"value":3.01}}', { headers: { 'Content-Type': 'application/graphql-response+json' } }));
  const response=await depositPolicyFetch('http://qa/graphql', {});
  expect(await response.json()).toEqual({data:{value:3.01}});
});
