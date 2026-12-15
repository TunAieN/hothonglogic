import { beforeEach, describe, expect, it, vi } from 'vitest';

beforeEach(() => { localStorage.clear(); vi.resetModules(); vi.unstubAllGlobals(); });
const deferred = <T,>() => { let resolve!: (value: T) => void; const promise = new Promise<T>(r => { resolve = r; }); return { promise, resolve }; };

describe('in-flight reads', () => {
  it('does not share explicit different Authorization headers inside one browser session', async () => {
    localStorage.setItem('token', 'qa-active');
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{}')));
    const { graphqlReadFetch, scopedReadFetch } = await import('../src/shared/data/readRequests');
    await Promise.all(['qa-active', 'qa-other'].map(token => graphqlReadFetch('/graphql', {
      method: 'POST', body: '{"query":"{me{id}}"}', headers: { Authorization: `Bearer ${token}` },
    })));
    await Promise.all(['qa-active', 'qa-other'].map(token => scopedReadFetch('/work-context', { headers: { Authorization: `Bearer ${token}` } })));
    expect(fetch).toHaveBeenCalledTimes(4);
  });
  it('shares the same query with independent response bodies, refetching after settlement', async () => {
    const d = deferred<Response>(); const fetcher = vi.fn().mockReturnValueOnce(d.promise).mockResolvedValue(new Response('{"data":{"id":1}}'));
    vi.stubGlobal('fetch', fetcher);
    const { graphqlReadFetch } = await import('../src/shared/data/readRequests');
    const init = { method: 'POST', body: JSON.stringify({ query: 'query Q($page:Int){orders(page:$page){id}}', variables: { page: 1 } }) };
    const a = graphqlReadFetch('/graphql', init), b = graphqlReadFetch('/graphql', init);
    await Promise.resolve(); expect(fetcher).toHaveBeenCalledTimes(1);
    d.resolve(new Response('{"data":{"id":1}}'));
    const [ra, rb] = await Promise.all([a, b]); expect(await ra.json()).toEqual(await rb.json());
    await graphqlReadFetch('/graphql', init); expect(fetcher).toHaveBeenCalledTimes(2);
  });

  it('keeps variables, endpoint, QA header and every mutation separate', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{}')));
    const { graphqlReadFetch, scopedReadFetch, isGraphqlRead } = await import('../src/shared/data/readRequests');
    expect(isGraphqlRead('{ me { id } }')).toBe(true);
    expect(isGraphqlRead('query A{me{id}} mutation B{logout}', 'B')).toBe(false);
    expect(isGraphqlRead('query A{me{id}} query B{me{id}}')).toBe(false);
    expect(isGraphqlRead('invalid')).toBe(false);
    await Promise.all([1, 2].map(page => graphqlReadFetch('/graphql', { method: 'POST', body: JSON.stringify({ query: 'query($page:Int){orders(page:$page){id}}', variables: { page } }) })));
    await Promise.all(['a', 'b'].map(context => scopedReadFetch('/workspace?page=1', { headers: { 'X-Support-QA-Context': context } })));
    await Promise.all([1, 2].map(() => graphqlReadFetch('/graphql', { method: 'POST', body: '{"query":"mutation{logout}"}' })));
    expect(fetch).toHaveBeenCalledTimes(6);
    // Request inputs may carry POST/body/auth outside init; never infer GET or merge them.
    const request = new Request('http://localhost/workspace', { method: 'POST', body: '{"change":1}' });
    await Promise.all([scopedReadFetch(request), scopedReadFetch(request.clone())]);
    const queryRequest = new Request('http://localhost/graphql', { method: 'POST', body: '{"query":"{me{id}}"}' });
    await Promise.all([graphqlReadFetch(queryRequest), graphqlReadFetch(queryRequest.clone())]);
    expect(fetch).toHaveBeenCalledTimes(10);
    expect(vi.mocked(fetch).mock.calls[6][0]).toBe(request);
  });

  it('cancels one consumer without cancelling the remaining consumer', async () => {
    const { sharedRead } = await import('../src/shared/data/readRequests'); const d = deferred<number>(); let networkSignal!: AbortSignal;
    const fetcher = vi.fn((s: AbortSignal) => { networkSignal = s; return d.promise; }); const a = new AbortController();
    const first = sharedRead('same', fetcher, a.signal); const second = sharedRead('same', fetcher);
    a.abort(); await expect(first).rejects.toMatchObject({ name: 'AbortError' }); expect(networkSignal.aborted).toBe(false);
    d.resolve(5); await expect(second).resolves.toBe(5); expect(fetcher).toHaveBeenCalledTimes(1);
  });

  it('aborts the network after all consumers leave and allows StrictMode reattachment', async () => {
    const { sharedRead } = await import('../src/shared/data/readRequests'); const d = deferred<number>(); let networkSignal!: AbortSignal;
    const fetcher = vi.fn((s: AbortSignal) => { networkSignal = s; return d.promise; }); const a = new AbortController();
    const first = sharedRead('remount', fetcher, a.signal); a.abort(); await expect(first).rejects.toMatchObject({ name: 'AbortError' });
    const b = new AbortController(); const next = sharedRead('remount', fetcher, b.signal);
    await new Promise(r => setTimeout(r, 5)); expect(networkSignal.aborted).toBe(false);
    b.abort(); await expect(next).rejects.toMatchObject({ name: 'AbortError' });
    await new Promise(r => setTimeout(r, 5)); expect(networkSignal.aborted).toBe(true); d.resolve(3);
  });

  it('rejects old-session results and never includes the credential in a read scope', async () => {
    localStorage.setItem('token', 'old-secret');
    const { sharedRead } = await import('../src/shared/data/readRequests'); const session = await import('../src/shared/data/authSession');
    const before = session.getAuthReadScope(); const d = deferred<number>(); const first = sharedRead('list', () => d.promise);
    localStorage.setItem('token', 'new-secret'); session.publishAuthSession(); d.resolve(1);
    await expect(first).rejects.toMatchObject({ name: 'AbortError' });
    expect(session.getAuthReadScope()).not.toBe(before); expect(session.getAuthReadScope()).not.toContain('secret');
    await expect(sharedRead('list', async () => 2)).resolves.toBe(2);
  });
});
