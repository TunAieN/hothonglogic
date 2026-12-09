import { useEffect, useState, useSyncExternalStore } from 'react';
import { caseRequest } from './api';
import { getQaContext, setQaContext, subscribeQaContext } from './qaContextState';
export type WorkContext = { actor_user_id: number; is_super_admin: boolean; can_manage_all: boolean; can_assign: boolean; department?: string; qa_enabled: boolean; contexts: Record<string, string> };
let contextActor: number | undefined;
export function useWorkContext() {
  const [capabilities, setCapabilities] = useState<WorkContext>();
  const context = useSyncExternalStore(subscribeQaContext, getQaContext);
  useEffect(() => {
    let active = true;
    void caseRequest<WorkContext>('/work-context').then(value => {
      if (!active) return;
      if (contextActor !== value.actor_user_id || !value.qa_enabled) setQaContext('');
      contextActor = value.actor_user_id;
      setCapabilities(value);
    }).catch(() => { if (active) { setQaContext(''); setCapabilities(undefined); } });
    return () => { active = false; };
  }, []);
  return { capabilities, context, setContext: setQaContext };
}
