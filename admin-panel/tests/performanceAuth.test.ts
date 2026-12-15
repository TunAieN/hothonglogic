import { beforeEach, expect, it, vi } from 'vitest';
const mocks = vi.hoisted(() => ({ request: vi.fn() }));
vi.mock('graphql-request', () => ({ ClientError: class extends Error {}, GraphQLClient: class {
  request(...args: unknown[]) { return mocks.request(...args); }
  setHeader() { return this; } setHeaders() { return this; }
} }));
beforeEach(() => { vi.resetModules(); localStorage.clear(); mocks.request.mockReset(); });
const user = (id: string, permissions = ['orders.read']) => ({ id, name: `QA ${id}`, status: 'active', role: { id, key: id, permissions } });
const deferred = <T,>() => { let resolve!: (value: T) => void; const promise = new Promise<T>(r => { resolve = r; }); return { promise, resolve }; };

it('does not let an old Me completion clear a newer authenticated account', async () => {
  const { authProvider } = await import('../src/providers/authProvider'); const { setGraphqlAuthToken } = await import('../src/providers/graphqlClient');
  setGraphqlAuthToken('qa-old'); const d = deferred<unknown>(); mocks.request.mockReturnValueOnce(d.promise);
  const oldCheck = authProvider.check();
  mocks.request.mockResolvedValueOnce({ login: { access_token: 'qa-new', user: user('new') } });
  await authProvider.login({ email: 'qa@example.test', password: 'qa' }); d.resolve({ me: user('old', ['all']) });
  expect(await oldCheck).toMatchObject({ authenticated: true });
  expect(localStorage.getItem('token')).toBe('qa-new'); expect(await authProvider.getIdentity?.()).toMatchObject({ id: 'new' });
});

it('reloads in-memory identity after permissions change and isolates option TTL entries', async () => {
  const { authProvider } = await import('../src/providers/authProvider'); const { setGraphqlAuthToken } = await import('../src/providers/graphqlClient');
  const session = await import('../src/shared/data/authSession'); const cache = await import('../src/shared/utils/ttlCache');
  mocks.request.mockResolvedValueOnce({ login: { access_token: 'qa-one', user: user('one', ['all']) } });
  await authProvider.login({ email: 'qa@example.test', password: 'qa' });
  cache.setTtlCache('options', ['private-a'], 60000); expect(await authProvider.getIdentity?.()).toMatchObject({ role: { permissions: ['all'] } });
  localStorage.setItem('user', JSON.stringify(user('one', ['orders.read']))); session.publishAuthSession();
  expect(await authProvider.getIdentity?.()).toMatchObject({ role: { permissions: ['orders.read'] } });
  expect(cache.getTtlCache('options')).toBeNull();
  setGraphqlAuthToken('qa-two'); expect(localStorage.getItem('user')).toBeNull(); expect(cache.getTtlCache('options')).toBeNull();
});

it('an old logout response cannot revoke a newer login', async () => {
  const { authProvider } = await import('../src/providers/authProvider'); const { setGraphqlAuthToken } = await import('../src/providers/graphqlClient');
  setGraphqlAuthToken('qa-old'); const d = deferred<unknown>(); mocks.request.mockReturnValueOnce(d.promise);
  const pending = authProvider.logout({});
  mocks.request.mockResolvedValueOnce({ login: { access_token: 'qa-new', user: user('new') } });
  await authProvider.login({ email: 'qa@example.test', password: 'qa' }); d.resolve({ logout: true }); await pending;
  expect(localStorage.getItem('token')).toBe('qa-new'); expect(await authProvider.getIdentity?.()).toMatchObject({ id: 'new' });
});
