import React, { StrictMode } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { useWorkContext } from '../src/pages/support-center/useWorkContext';
import { publishAuthSession } from '../src/shared/data/authSession';
import { getQaContext, setQaContext } from '../src/pages/support-center/qaContextState';

vi.mock('../src/providers/graphqlClient', () => ({ BACKEND_API_URL: 'http://qa.test', getGraphqlAuthHeaders: () => ({ Authorization: `Bearer ${localStorage.getItem('token')}` }) }));
function Probe({ name }: { name: string }) { const { capabilities, error } = useWorkContext(); return <output data-testid={name}>{error ? 'denied' : capabilities ? String(capabilities.actor_user_id) : 'waiting'}</output>; }
beforeEach(() => { localStorage.clear(); localStorage.setItem('token', 'qa-a'); publishAuthSession(); setQaContext(''); });
afterEach(() => { cleanup(); vi.unstubAllGlobals(); });
const capabilities = (actor: number, enabled = true) => ({ actor_user_id: actor, qa_enabled: enabled, is_super_admin: true, can_manage_all: true, can_assign: true, contexts: {} });

it('shares one real actor read between consumers and StrictMode without a QA header', async () => {
  const fetcher = vi.fn(async () => new Response(JSON.stringify(capabilities(1)))); vi.stubGlobal('fetch', fetcher);
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  render(<StrictMode><QueryClientProvider client={client}><Probe name="a" /><Probe name="b" /></QueryClientProvider></StrictMode>);
  await waitFor(() => expect(screen.getByTestId('a').textContent).toBe('1'));
  expect(screen.getByTestId('b').textContent).toBe('1'); expect(fetcher).toHaveBeenCalledTimes(1);
  expect(new Headers(fetcher.mock.calls[0]?.[1]?.headers).has('X-Support-QA-Context')).toBe(false);
});

it('changes actor scope, clears QA state and fails closed after a denied refresh', async () => {
  const fetcher = vi.fn().mockImplementationOnce(async () => new Response(JSON.stringify(capabilities(1))))
    .mockImplementationOnce(async () => new Response(JSON.stringify(capabilities(2, false))))
    .mockImplementationOnce(async () => new Response('{"message":"Forbidden"}', { status: 403 })); vi.stubGlobal('fetch', fetcher);
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  render(<QueryClientProvider client={client}><Probe name="a" /></QueryClientProvider>);
  await waitFor(() => expect(screen.getByTestId('a').textContent).toBe('1')); setQaContext('sales');
  localStorage.setItem('token', 'qa-b'); publishAuthSession();
  await waitFor(() => expect(screen.getByTestId('a').textContent).toBe('2')); expect(getQaContext()).toBe('');
  await client.invalidateQueries({ queryKey: ['support-work-context'] });
  await waitFor(() => expect(screen.getByTestId('a').textContent).toBe('denied')); expect(getQaContext()).toBe('');
});
