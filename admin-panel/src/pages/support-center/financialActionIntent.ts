/** Keep the exact intention across timeout/reload; credentials are never stored. */
export function financialActionIntent(caseId: number, operation: string, body: object) {
  const slot = `financial-adjustment:${caseId}:${operation}`;
  // A legacy form key is not part of the financial intention. It may change
  // after reload even when the exact business payload is retried.
  const { idempotency_key: ignored, ...payload } = body as Record<string, unknown>;
  void ignored;
  const canonical = (value: unknown): unknown => Array.isArray(value) ? value.map(canonical)
    : value && typeof value === 'object' ? Object.fromEntries(Object.entries(value).sort(([a],[b])=>a.localeCompare(b)).map(([key,value])=>[key,canonical(value)])) : value;
  const hash = JSON.stringify(canonical(payload));
  let prior: { hash: string; key: string } | undefined;
  try { prior = JSON.parse(sessionStorage.getItem(slot) || 'null') || undefined; } catch { /* corrupt UI draft */ }
  const current = prior?.hash === hash ? prior : { hash, key: crypto.randomUUID() };
  sessionStorage.setItem(slot, JSON.stringify(current));
  return { ...body, idempotency_key: current.key };
}

export function completeFinancialIntention(caseId:number,operation:string) {
  sessionStorage.removeItem(`financial-adjustment:${caseId}:${operation}`);
}
