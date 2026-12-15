import { useEffect, useSyncExternalStore } from 'react';
import { useQuery } from '@tanstack/react-query';
import { caseRequest } from './api';
import { getQaContext, setQaContext, subscribeQaContext } from './qaContextState';
import { onAuthSessionReset, useAuthReadScope } from '../../shared/data/authSession';

export type WorkContext = { actor_user_id: number; is_super_admin: boolean; can_manage_all: boolean; can_assign: boolean; department?: string; qa_enabled: boolean; contexts: Record<string, string> };
let contextActor: number | undefined;
onAuthSessionReset(() => { contextActor = undefined;setQaContext(''); });

export function useWorkContext() {
  const session = useAuthReadScope();
  const context = useSyncExternalStore(subscribeQaContext, getQaContext);
  const query = useQuery({
    // /work-context identifies the real actor; QA department is deliberately absent.
    queryKey: ['support-work-context', session],
    queryFn: ({ signal }) => caseRequest<WorkContext>('/work-context', undefined, { signal }),
    staleTime: 0,
    retry: false,
    refetchOnWindowFocus: true,
  });
  const capabilities = query.isError || query.isFetching ? undefined : query.data;
  useEffect(() => {
    if (query.isError) { setQaContext('');return; }
    if (!capabilities) return;
    if (contextActor !== capabilities.actor_user_id || !capabilities.qa_enabled) setQaContext('');
    contextActor = capabilities.actor_user_id;
  }, [capabilities, query.isError]);
  return { capabilities, context, setContext: setQaContext, isLoading: query.isPending || query.isFetching, error: query.error, refetch: query.refetch };
}
