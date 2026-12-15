// This function is serialized into ISOLATED by Chrome; keep it self-contained.
// A primitive JSON envelope preserves build/error evidence even if extraction rejects.
export async function captureIsolatedExtraction(options) {
  const marker = globalThis.VietTrungContentBuild;
  const build = marker ? { build_id: marker.build_id, version: marker.version } : null;
  const errorInfo = (error) => {
    const name = ['TypeError', 'ReferenceError', 'SyntaxError', 'RangeError', 'Error', 'DOMException'].includes(error?.name) ? error.name : 'Error';
    const message = String(error?.message || '');
    const safeMessage = /^[A-Z_]+$/.test(message) ? message : name !== 'Error' && /^(?:Cannot |Failed to execute |[A-Za-z_$][\w.$]* is not |.*is not iterable)/.test(message)
      ? message.replace(/https?:\/\/[^\s)]+/g, '[url]').replace(/(?:token|cookie|password|authorization)\s*[:=]\s*[^\s,;]+/gi, '[redacted]').slice(0, 240) : 'EXTRACTION_EXCEPTION_DETAILS_REDACTED';
    const sourceFrames = [...String(error?.stack || '').matchAll(/(?:sku-extractor|product-contract|scraper)\.js:\d+:\d+/g)].map((match) => match[0]).slice(0, 6);
    return { name, message: safeMessage, source_frames: sourceFrames };
  };
  const envelope = { protocol: 'isolated-extraction-v1', ok: false, build, data: null, recovery_data: null, error: null };
  try {
    if (!build?.build_id) throw new Error('CONTENT_BUILD_UNAVAILABLE');
    if (build.build_id !== options.expectedBuildId) throw new Error('CONTENT_BUILD_MISMATCH');
    if (options.requireVisible && document.visibilityState !== 'visible') throw new Error('CURRENT_TAB_BECAME_HIDDEN');
    if (options.expectedUrl) {
      const expected = new URL(options.expectedUrl); const current = new URL(location.href);
      const identity = (url) => url.pathname.match(/offer\/(\d+)/)?.[1] || url.searchParams.get('offerId') || url.searchParams.get('id');
      const canonical = options.frameContext ? document.querySelector('link[rel="canonical"]')?.href : null;
      const frameId = identity(current) || (canonical ? identity(new URL(canonical, location.href)) : null);
      const allowedPanel = options.frameContext === true && current.origin === 'https://air.1688.com' && current.pathname === '/app/upkg-solution/od-panel/sku-panel.html' && frameId === identity(expected);
      if (!allowedPanel && (expected.hostname !== current.hostname || identity(expected) !== identity(current))) throw new Error('CURRENT_TAB_PRODUCT_CHANGED');
      const skuId = expected.searchParams.get('eSkuId') || expected.searchParams.get('skuId') || expected.searchParams.get('hotSaleSkuId');
      const rawCurrentSku = current.searchParams.get('eSkuId') || current.searchParams.get('skuId') || current.searchParams.get('hotSaleSkuId');
      const currentSku = allowedPanel && rawCurrentSku === '0' ? null : rawCurrentSku;
      if (skuId && (!allowedPanel || currentSku) && skuId !== currentSku) throw new Error('CURRENT_TAB_SELECTED_SKU_CHANGED');
    }
    const scraper = globalThis.HothonglogicProductScraper;
    if (!scraper?.extractProductInfoAsync || !scraper?.extractProductInfo) throw new Error('SCRAPER_API_UNAVAILABLE');
    envelope.data = options.skipWait ? scraper.extractProductInfo(options) : await scraper.extractProductInfoAsync(options);
    envelope.ok = true;
    try { return JSON.stringify(envelope); }
    catch (error) { envelope.ok = false; envelope.data = null; envelope.error = { ...errorInfo(error), code: 'ISOLATED_RESULT_SERIALIZATION_FAILED' }; }
  } catch (error) {
    envelope.error = { ...errorInfo(error), code: /^[A-Z_]+$/.test(error?.message || '') ? error.message : 'ISOLATED_EXTRACTION_EXCEPTION' };
    // A failure in optional DOM evidence must not discard independently normalized product fields.
    if (!/BUILD|CURRENT_TAB|SCRAPER_API/.test(envelope.error.code)) {
      try {
        envelope.recovery_data = globalThis.HothonglogicProductScraper.extractProductInfo({ ...options, lightweight: true });
        envelope.recovery_data.extraction_status = 'partial';
        envelope.recovery_data.diagnostics = { ...envelope.recovery_data.diagnostics, extraction_error: envelope.error, evidence_capture_incomplete: true };
        envelope.recovery_data.missing_fields = [...new Set([...(envelope.recovery_data.missing_fields || []), 'extraction_evidence'])];
      } catch (recoveryError) { envelope.recovery_error = errorInfo(recoveryError); }
    }
  }
  try { return JSON.stringify(envelope); }
  catch { return JSON.stringify({ protocol: 'isolated-extraction-v1', ok: false, build, data: null, error: { code: 'ISOLATED_RESULT_SERIALIZATION_FAILED' } }); }
}

export function decodeIsolatedResult(results, expectedBuildId) {
  const frame = results?.find((entry) => entry.frameId === 0) || results?.[0];
  if (typeof frame?.result !== 'string') return { ok: false, build: null, data: null, error: { code: 'ISOLATED_RESULT_MISSING' }, transport: { frame_id: frame?.frameId ?? null, document_id: frame?.documentId ?? null, result_type: typeof frame?.result } };
  let envelope;
  try { envelope = JSON.parse(frame.result); } catch { return { ok: false, error: { code: 'ISOLATED_RESULT_INVALID_JSON' } }; }
  if (envelope?.protocol !== 'isolated-extraction-v1') return { ok: false, error: { code: 'ISOLATED_RESULT_PROTOCOL_MISMATCH' } };
  if (envelope.build?.build_id && envelope.build.build_id !== expectedBuildId) return { ok: false, build: envelope.build, error: { code: 'CONTENT_BUILD_MISMATCH' } };
  return { ...envelope, transport: { frame_id: frame.frameId, document_id: frame.documentId ?? null, result_type: 'json_string' } };
}
