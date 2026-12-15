import { useSyncExternalStore } from 'react';

const KEY = 'logistics-pro:auth-read-scope';
const tokenValue = () => typeof window === 'undefined' ? null : localStorage.getItem('token')?.trim().replace(/^Bearer\s+/i, '') || null;
const identityValue = () => {
  try {
    const user = JSON.parse(localStorage.getItem('user') || 'null');
    return JSON.stringify([user?.id, user?.status, user?.department, user?.role?.id, user?.role?.key, [...(user?.role?.permissions || [])].sort()]);
  } catch { return ''; }
};
const freshScope = () => globalThis.crypto?.randomUUID?.() || `${Date.now()}-${Math.random()}`;
let token = tokenValue();
let identity = typeof window === 'undefined' ? '' : identityValue();
let scope = typeof window === 'undefined' ? freshScope() : localStorage.getItem(KEY) || freshScope();
if (typeof window !== 'undefined') localStorage.setItem(KEY, scope);
const listeners = new Set<() => void>();
const resetListeners = new Set<(reason: 'credential' | 'identity') => void>();
let queued = false;

/** Opaque namespace; never put a bearer token in a query key or diagnostic. */
export const getAuthReadScope = () => scope;
export const getCurrentSessionToken = tokenValue;
export const subscribeAuthReadScope = (listener: () => void) => { listeners.add(listener); return () => { listeners.delete(listener); }; };
export const onAuthSessionReset = (listener: (reason: 'credential' | 'identity') => void) => { resetListeners.add(listener); return () => { resetListeners.delete(listener); }; };
export const useAuthReadScope = () => useSyncExternalStore(subscribeAuthReadScope, getAuthReadScope, getAuthReadScope);

export function publishAuthSession() {
  const next = tokenValue();
  if (next !== token) {
    token = next;
    resetListeners.forEach(listener => listener('credential'));
  } else if (identityValue() === identity) return;
  else resetListeners.forEach(listener => listener('identity'));
  identity = identityValue();
  scope = freshScope();
  localStorage.setItem(KEY, scope);
  // Login writes token and identity together. Publish once after both writes,
  // so consumers never mount between clearing old identity and saving the new one.
  if (!queued) {
    queued = true;
    queueMicrotask(() => { queued = false; listeners.forEach(listener => listener()); });
  }
}

if (typeof window !== 'undefined') window.addEventListener('storage', event => {
  if (event.key === 'token' || event.key === 'user' || event.key === null) publishAuthSession();
  else if (event.key === KEY && event.newValue && event.newValue !== scope) {
    scope = event.newValue;
    listeners.forEach(listener => listener());
  }
});
