import { useEffect } from 'react';
import type { MessageContextHint } from './context';

export function useMessageContext(context?: MessageContextHint | null) {
  const kind = context?.kind;
  const id = context?.id;
  useEffect(() => {
    if (!kind || !id) return;
    const handler = (event: Event) => { (event as CustomEvent<{ context?: MessageContextHint }>).detail.context = { kind, id }; };
    window.addEventListener('customer-notification:context', handler);
    return () => window.removeEventListener('customer-notification:context', handler);
  }, [kind, id]);
}
