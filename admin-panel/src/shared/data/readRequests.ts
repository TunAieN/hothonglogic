import { getOperationAST, parse } from 'graphql';
import { getAuthReadScope, getCurrentSessionToken, subscribeAuthReadScope } from './authSession';

type Pending<T> = { controller: AbortController; promise: Promise<T>; consumers: number; settled: boolean; abortTimer?: ReturnType<typeof setTimeout> };
const pending = new Map<string, Pending<unknown>>();
let unsharedCredential = 0;
// Explicit per-request credentials may differ from the active browser session.
// Never share those reads, and never put the credential itself in the key.
const credentialScope = (headers: Headers) => {
  const supplied = headers.get('authorization')?.trim().replace(/^Bearer\s+/i, '') || null;
  return supplied === getCurrentSessionToken() ? 'session' : `unshared-${++unsharedCredential}`;
};
const cancelled = () => new DOMException('Read request was cancelled', 'AbortError');
export const isReadCancellation = (error: unknown) => error instanceof Error && (error.name === 'AbortError' || error.name === 'CancelledError');
export const canonical = (value: unknown): string => JSON.stringify(value, (_key, entry) => {
  if (entry && typeof entry === 'object' && !Array.isArray(entry)) return Object.fromEntries(Object.entries(entry).sort(([a], [b]) => a.localeCompare(b)));
  return entry;
});

/** Share only an in-flight read. No fulfilled response, financial or user-data cache. */
export function sharedRead<T>(key: string, fetcher: (signal: AbortSignal) => Promise<T>, signal?: AbortSignal): Promise<T> {
  if (signal?.aborted) return Promise.reject(cancelled());
  const session = getAuthReadScope(), credential = getCurrentSessionToken(), fullKey = canonical([session, key]);
  let entry = pending.get(fullKey) as Pending<T> | undefined;
  if (!entry || entry.controller.signal.aborted) {
    const controller = new AbortController();
    entry = { controller, consumers: 0, settled: false, promise: undefined as unknown as Promise<T> };
    const item = entry;
    item.promise = Promise.resolve().then(() => fetcher(controller.signal)).then(value => {
      if (credential !== getCurrentSessionToken() || session !== getAuthReadScope()) throw cancelled();
      return value;
    }).finally(() => { item.settled = true; if (pending.get(fullKey) === item) pending.delete(fullKey); });
    // A consumer may abort before the network rejects; keep that rejection handled.
    void item.promise.catch(() => undefined);
    pending.set(fullKey, item as Pending<unknown>);
  }
  const item = entry;
  if (item.abortTimer) clearTimeout(item.abortTimer);
  item.consumers++;
  return new Promise<T>((resolve, reject) => {
    let done = false;
    const release = () => {
      if (done) return false;
      done = true;signal?.removeEventListener('abort', abort);item.consumers--;
      if (!item.consumers && !item.settled) {
        // Let StrictMode cleanup/remount reattach before aborting the shared read.
        item.abortTimer = setTimeout(() => { if (!item.consumers && !item.settled) item.controller.abort(); }, 0);
      }
      return true;
    };
    const abort = () => { if (release()) reject(cancelled()); };
    signal?.addEventListener('abort', abort, { once: true });
    item.promise.then(value => { if (release()) resolve(value); }, error => { if (release()) reject(error); });
  });
}

subscribeAuthReadScope(() => { for (const entry of pending.values()) entry.controller.abort();pending.clear(); });

export function isGraphqlRead(query: string, operationName?: string): boolean {
  try { return getOperationAST(parse(query), operationName)?.operation === 'query'; } catch { return false; }
}

export const graphqlReadFetch: typeof fetch = async (input, init) => {
  // A Request object owns method/body/headers that init may not expose. Preserve it intact.
  if (typeof input !== 'string' && !(input instanceof URL)) return fetch(input, init);
  let body: { query?: string; operationName?: string };
  try { body = typeof init?.body === 'string' ? JSON.parse(init.body) : {}; } catch { return fetch(input, init); }
  if (!body.query || !isGraphqlRead(body.query, body.operationName)) return fetch(input, init);
  const headers = new Headers(init?.headers);
  const headerScope = [...headers.entries()].filter(([name]) => name.toLowerCase() !== 'authorization');
  const key = canonical([String(input), init?.method || 'POST', body, headerScope, credentialScope(headers)]);
  const response = await sharedRead(key, signal => fetch(input, { ...init, signal }), init?.signal || undefined);
  return response.clone();
};

/** GET reads share only while pending; POSTs and every mutation remain independent. */
export const scopedReadFetch: typeof fetch = async (input, init) => {
  if (typeof input !== 'string' && !(input instanceof URL)) return fetch(input, init);
  if ((init?.method || 'GET').toUpperCase() !== 'GET') return fetch(input, init);
  const requestHeaders = new Headers(init?.headers);
  const headers = [...requestHeaders.entries()].filter(([name]) => name.toLowerCase() !== 'authorization');
  const key = canonical(['GET', String(input), headers, init?.credentials, init?.cache, credentialScope(requestHeaders)]);
  const response = await sharedRead(key, signal => fetch(input, { ...init, signal }), init?.signal || undefined);
  return response.clone();
};
