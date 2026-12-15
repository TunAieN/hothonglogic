export class GraphQLRequestError extends Error {
  constructor(message, errors = [], status = null, code = null) {
    super(message);
    this.name = "GraphQLRequestError";
    this.errors = errors;
    this.status = status;
    this.code = code;
  }
}

export async function graphqlRequest({ endpoint, query, variables, token }) {
  const headers = { "Content-Type": "application/json" };

  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }

  let response;
  try {
    response = await fetch(endpoint, {
    method: "POST",
    headers,
    body: JSON.stringify({ query, variables }),
    signal: AbortSignal.timeout(12000),
    });
  } catch (error) {
    const code = ['TimeoutError', 'AbortError'].includes(error?.name) ? 'REQUEST_TIMEOUT'
      : globalThis.navigator?.onLine === false ? 'NETWORK_OFFLINE' : 'BACKEND_UNREACHABLE';
    throw new GraphQLRequestError('Request could not complete', [], null, code);
  }
  let payload;
  try {
    payload = await response.json();
  } catch {
    throw new GraphQLRequestError('Invalid API response', [], response.status, response.ok ? 'INVALID_RESPONSE' : 'HTTP_ERROR');
  }
  if (!payload || typeof payload !== 'object' || Array.isArray(payload))
    throw new GraphQLRequestError('Invalid API response', [], response.status, 'INVALID_RESPONSE');
  if (payload.errors != null && (!Array.isArray(payload.errors) || payload.errors.some(e => !e || typeof e.message !== 'string')))
    throw new GraphQLRequestError('Invalid GraphQL errors', [], response.status, 'INVALID_RESPONSE');

  if (!response.ok || payload.errors?.length) {
    throw new GraphQLRequestError(
      payload.errors?.[0]?.message || `GraphQL request failed (${response.status})`,
      payload.errors || [],
      response.status,
      payload.code === 'RUNTIME_ADMISSION_PAUSED' ? payload.code : null,
    );
  }

  if (!Object.hasOwn(payload, 'data'))
    throw new GraphQLRequestError('Missing GraphQL data', [], response.status, 'INVALID_RESPONSE');

  return payload.data;
}
