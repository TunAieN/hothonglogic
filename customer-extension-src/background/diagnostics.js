export const DIAGNOSTIC_KEY = 'productExtractionDiagnosticsV1';
export const TERMINAL_RUN_STATES = ['completed', 'failed', 'timed_out'];
export function runStatus(record) {
  if (['queued', 'running', ...TERMINAL_RUN_STATES].includes(record.run_status)) return record.run_status;
  if (record.phase === 'completed') return 'completed';
  if (record.outcome === 'failed') return 'failed';
  return 'running';
}
export function exportSummary(records) {
  const incomplete_runs = records.filter((record) => !TERMINAL_RUN_STATES.includes(runStatus(record)))
    .map((record) => ({ request_id: record.request_id, offer_id: record.offer_id, requested_sku_id: record.requested_sku_id, run_status: runStatus(record), phase: record.phase }));
  return { complete: incomplete_runs.length === 0, incomplete_runs,
    warning: incomplete_runs.length ? 'INCOMPLETE_RUNS_NOT_PRODUCT_FAILURES' : null };
}
export function safeProductUrl(value) {
  try {
    const input = new URL(value);
    const output = new URL(input.origin + input.pathname);
    for (const key of ['id', 'offerId', 'skuId', 'eSkuId', 'hotSaleSkuId']) {
      const id = input.searchParams.get(key);
      if (id && /^\d+$/.test(id)) output.searchParams.set(key, id);
    }
    return output.href;
  } catch { return null; }
}
let writes = Promise.resolve();
export function saveDiagnostic(record) {
  const operation = writes.then(async () => {
  const entries = (await chrome.storage.local.get(DIAGNOSTIC_KEY))[DIAGNOSTIC_KEY] || [];
  const previous = entries.find((entry) => entry.request_id === record.request_id);
  if (previous && TERMINAL_RUN_STATES.includes(runStatus(previous))) return;
  const next = entries.filter((entry) => entry.request_id !== record.request_id);
  const normalized = { ...previous, ...record, run_status: runStatus(record) };
  next.push(normalized);
  const bounded = next.slice(-20);
  while (bounded.length > 1 && new TextEncoder().encode(JSON.stringify(bounded)).byteLength > 6_000_000) bounded.shift();
  try { await chrome.storage.local.set({ [DIAGNOSTIC_KEY]: bounded }); }
  catch { console.info('[viettrung-product-extraction]', { request_id: record.request_id, error_code: 'DIAGNOSTIC_STORAGE_FAILED' }); }
  console.info('[viettrung-product-extraction]', normalized);
  });
  writes = operation.catch(() => {});
  return operation;
}
