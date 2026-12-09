// Requested QA context lives only in this JS session. The backend validates every request.
let context = '';
const listeners = new Set<() => void>();
export const getQaContext = () => context;
export const subscribeQaContext = (listener: () => void) => { listeners.add(listener); return () => { listeners.delete(listener); }; };
export function setQaContext(value: string) { if (context !== value) { context = value; listeners.forEach(listener => listener()); } }
export const supportQaHeaders = (): Record<string, string> => context ? { 'X-Support-QA-Context': context } : {};
