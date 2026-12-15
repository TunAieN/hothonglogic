import { captureIsolatedExtraction, decodeIsolatedResult } from "./isolated-extraction.js";
import { inspect1688Frame } from "./ali1688-frame-probe.js";
import { read1688PageState } from "./ali1688-main.js";
import { inspect1688Images } from "./ali1688-image-diagnostics.js";
import { DIAGNOSTIC_KEY, safeProductUrl, saveDiagnostic, runStatus, exportSummary, TERMINAL_RUN_STATES } from "./diagnostics.js";
import { BUILD_INFO } from "../config/build-info.js";
import { ALLOWED_WEBSITE_ORIGINS } from "../config/allowed-origins.js";

const PROTOCOL_VERSION = "1.0";
const REQUEST_KEY = "productExtractionRequests";
const REQUEST_TIMEOUT_MS = 60_000;
const QUEUE_TIMEOUT_MS = 180_000;
let extractionQueue = Promise.resolve();
const scheduleExtraction = (requestId) => {
  const operation = extractionQueue.then(() => extract(requestId));
  extractionQueue = operation.catch(() => {});
};
const PAGE_LOAD_TIMEOUT_MS = 25_000;
const MAX_ACTIVE_REQUESTS = 2;
const TYPES = Object.freeze({
  PING: "PRODUCT_EXTRACT_PING",
  REQUEST: "PRODUCT_EXTRACT_REQUEST",
  STATUS: "PRODUCT_EXTRACT_STATUS",
  CANCEL: "PRODUCT_EXTRACT_CANCEL",
});

const originOf = (sender) => {
  try { return new URL(sender.url || sender.origin).origin; } catch { return ""; }
};
const allowedSender = (sender) => ALLOWED_WEBSITE_ORIGINS.includes(originOf(sender));
const requestIdValid = (value) => typeof value === "string" && /^[a-zA-Z0-9_-]{8,80}$/.test(value);
const supportedUrl = (value) => {
  try {
    const url = new URL(value);
    const host = url.hostname.toLowerCase();
    return ["taobao.com", "tmall.com", "1688.com"].some((root) => host === root || host.endsWith(`.${root}`)) && ["http:", "https:"].includes(url.protocol) && !url.username && !url.password;
  } catch { return false; }
};
const diagnosticError = (error, fallback) => {
  const message = String(error?.message || '');
  if (/^[A-Z_]+$/.test(message)) return message;
  if (/cannot access|permission|not allowed/i.test(message)) return 'HOST_ACCESS_DENIED';
  if (/no tab|closed|removed|frame.*not found/i.test(message)) return 'TAB_OR_FRAME_GONE';
  if (/context invalidated/i.test(message)) return 'EXTENSION_CONTEXT_INVALIDATED';
  if (/content security|csp/i.test(message)) return 'PAGE_CSP_RESTRICTION';
  return fallback;
};
const readRequests = async () => (await chrome.storage.session.get(REQUEST_KEY))[REQUEST_KEY] || {};
const writeRequests = (requests) => chrome.storage.session.set({ [REQUEST_KEY]: requests });
let requestWrites = Promise.resolve();
const mutateRequests = (change) => {
  const operation = requestWrites.then(async () => {
    const requests = await readRequests();
    const result = await change(requests);
    await writeRequests(requests);
    return result;
  });
  requestWrites = operation.catch(() => {});
  return operation;
};
const updateRequest = (requestId, patch) => mutateRequests((requests) => {
  if (!requests[requestId] || ['cancelled', 'timed_out'].includes(requests[requestId].status)) return null;
  requests[requestId] = { ...requests[requestId], ...patch, updated_at: Date.now() };
  return requests[requestId];
});
const publicStatus = (request) => request ? ({
  request_id: request.request_id,
  protocol_version: PROTOCOL_VERSION,
  status: request.status,
  result: request.result || null,
  error: request.error || null,
  requires_user_action: request.requires_user_action || null,
  tab_id: request.requires_user_action ? request.tab_id : null,
}) : null;

const offerIdOf = (value) => { try { const url = new URL(value); const id = url.pathname.match(/offer\/(\d+)/)?.[1] || url.searchParams.get("offerId") || url.searchParams.get("id"); return /^\d+$/.test(id || "") ? id : null; } catch { return null; } };
const selectedSkuOf = (value) => { try { const url = new URL(value); const id = url.searchParams.get("eSkuId") || url.searchParams.get("skuId") || url.searchParams.get('hotSaleSkuId'); return /^\d+$/.test(id || "") ? id : null; } catch { return null; } };
async function findExistingTab(productUrl) {
  const target = new URL(productUrl);
  const tabs = await chrome.tabs.query({});
  return tabs.sort((left, right) => Number(right.active) - Number(left.active)).find((tab) => {
    try {
      const current = new URL(tab.url);
      return current.hostname === target.hostname && current.pathname === target.pathname && offerIdOf(current.href) === offerIdOf(target.href) && selectedSkuOf(current.href) === selectedSkuOf(target.href);
    } catch { return false; }
  });
}

async function extract(requestId) {
  const requests = await readRequests();
  const request = requests[requestId];
  if (!request || request.status !== "queued") return;
  const diagnostic = { run_status: "running", diagnostic_mode: request.diagnostic_mode || "website_request", request_id: requestId, started_at: new Date().toISOString(), build: BUILD_INFO,
    extension_id: chrome.runtime.id, requested_url: safeProductUrl(request.product_url),
    offer_id: offerIdOf(request.product_url), requested_sku_id: selectedSkuOf(request.product_url),
    web_client: { origin: request.client_origin || null, revision: request.client_revision || 'unknown_or_old_client' },
    phase: 'finding_tab', cache_result_used: false, storage_product_used: false, product_tab_reload: 'not_forced_fresh_scripts_injected',
  };
  await saveDiagnostic(diagnostic);
  let tab;
  let createdTab = false;
  let deadlineTimer;
  try {
    await updateRequest(requestId, { status: 'loading', execution_started_at: Date.now() });
    deadlineTimer = setTimeout(() => void expireRequests().catch(() => {}), REQUEST_TIMEOUT_MS + 100);
    tab = request.target_tab_id != null ? await chrome.tabs.get(request.target_tab_id)
      : request.fresh_sku && selectedSkuOf(request.product_url) ? null : await findExistingTab(request.product_url);
    if (request.target_tab_id != null && (offerIdOf(tab.url) !== diagnostic.offer_id || selectedSkuOf(tab.url) !== diagnostic.requested_sku_id)) throw new Error('CURRENT_TAB_PRODUCT_CHANGED');
    if (request.visible_only && !tab?.active) throw new Error('CURRENT_TAB_NOT_ACTIVE');
    createdTab = !tab;

    if (!tab) tab = await chrome.tabs.create({ url: request.product_url, active: false });
    await updateRequest(requestId, { status: "loading", tab_id: tab.id, created_tab: createdTab });
    diagnostic.phase = 'waiting_for_tab'; await saveDiagnostic(diagnostic);
    await waitForTab(tab.id, requestId);
    diagnostic.tab_reused = !createdTab;
    diagnostic.phase = 'reading_tab';
    diagnostic.actual_tab_url = safeProductUrl((await chrome.tabs.get(tab.id)).url);
    const stored = (await chrome.storage.local.get('currentProduct')).currentProduct;
    diagnostic.storage_snapshot = { present: Boolean(stored), offer_id: /^\d+$/.test(String(stored?.product_id || '')) ? String(stored.product_id) : offerIdOf(stored?.normalized_url || stored?.url), used_for_result: false };
    const is1688 = new URL(request.product_url).hostname.endsWith('.1688.com');
    let response;
    if (is1688) {
      // Do not ask an old content-script listener for data after Extension Reload.
      // Run the current packaged source in the exact tab and frame on every request.
      diagnostic.phase = 'fresh_isolated_injection'; await saveDiagnostic(diagnostic);
      const [before] = await chrome.scripting.executeScript({ target: { tabId: tab.id }, world: 'ISOLATED', func: () => ({ previous_build_id: globalThis.VietTrungContentBuild?.build_id || null, ready_state: document.readyState, visibility_state: document.visibilityState }) });
      diagnostic.previous_content = before?.result || null;
      diagnostic.environment_limitations = before?.result?.visibility_state !== 'visible' ? ['TAB_HIDDEN_RENDERING_NOT_CONFIRMED'] : [];
      if (request.visible_only && before?.result?.visibility_state !== 'visible') throw new Error('CURRENT_TAB_NOT_VISIBLE');
      await chrome.scripting.executeScript({ target: { tabId: tab.id }, world: 'ISOLATED', files: ['shared/build-info.js', 'shared/1688-rendered-price.js', 'shared/sku-extractor.js', 'shared/product-contract.js', 'content/scraper.js'] });
      diagnostic.phase = 'injected_build_preflight'; await saveDiagnostic(diagnostic);
      const [preflight] = await chrome.scripting.executeScript({ target: { tabId: tab.id }, world: 'ISOLATED', func: () => JSON.stringify({
        build: globalThis.VietTrungContentBuild ? { build_id: globalThis.VietTrungContentBuild.build_id, version: globalThis.VietTrungContentBuild.version } : null,
        scraper_present: typeof globalThis.HothonglogicProductScraper?.extractProductInfoAsync === 'function',
        ready_state: document.readyState, visibility_state: document.visibilityState,
      }) });
      let injected;
      try { injected = JSON.parse(preflight?.result); } catch { throw new Error('INJECTED_PREFLIGHT_RESULT_MISSING'); }
      diagnostic.injection_preflight = { ...injected, document_id: preflight.documentId || null, frame_id: preflight.frameId };
      diagnostic.content_build = injected.build;
      if (!injected.build?.build_id) throw new Error('CONTENT_BUILD_UNAVAILABLE');
      if (injected.build.build_id !== BUILD_INFO.build_id) throw new Error('CONTENT_BUILD_MISMATCH');
      if (!injected.scraper_present) throw new Error('SCRAPER_API_UNAVAILABLE');
      diagnostic.phase = 'isolated_extraction'; await saveDiagnostic(diagnostic);
      const isolatedResults = await chrome.scripting.executeScript({ target: { tabId: tab.id }, world: 'ISOLATED', func: captureIsolatedExtraction,
        args: [{ expectedBuildId: BUILD_INFO.build_id, requireVisible: Boolean(request.visible_only), expectedUrl: request.product_url }] });
      const isolated = decodeIsolatedResult(isolatedResults, BUILD_INFO.build_id);
      diagnostic.isolated_transport = isolated.transport || null;
      diagnostic.result_build = isolated.build || null;
      diagnostic.isolated_error = isolated.error || null;
      diagnostic.isolated_recovery_error = isolated.recovery_error || null;
      diagnostic.isolated_recovery_used = Boolean(isolated.recovery_data);
      response = { success: Boolean(isolated.data || isolated.recovery_data), data: isolated.data || isolated.recovery_data || null };
      diagnostic.isolated_outcome = { status: response.data?.extraction_status || 'not_evaluated', missing_fields: response.data?.missing_fields || [] };
      const [after] = await chrome.scripting.executeScript({ target: { tabId: tab.id }, world: 'ISOLATED', func: () => JSON.stringify({
        build_id: globalThis.VietTrungContentBuild?.build_id || null, visibility_state: document.visibilityState,
        offer_id: location.pathname.match(/offer\/(\d+)/)?.[1] || new URL(location.href).searchParams.get('offerId'),
      }) });
      let afterContext = null; try { afterContext = JSON.parse(after?.result); } catch {}
      diagnostic.post_extraction_context = { ...afterContext, document_id: after?.documentId || null };
      if (preflight.documentId && after?.documentId && preflight.documentId !== after.documentId) {
        diagnostic.isolated_error = { code: 'PAGE_DOCUMENT_REPLACED_DURING_EXTRACTION' }; response = { success: false, data: null };
      }
      if (afterContext?.offer_id && afterContext.offer_id !== diagnostic.offer_id) throw new Error('CURRENT_TAB_PRODUCT_CHANGED');
      if (request.visible_only && afterContext?.visibility_state !== 'visible') throw new Error('CURRENT_TAB_BECAME_HIDDEN');
      if (/BUILD|CURRENT_TAB/.test(isolated.error?.code || '')) throw new Error(isolated.error.code);
      if (['cancelled', 'timed_out'].includes((await readRequests())[requestId]?.status)) return;
      diagnostic.phase = 'main_runtime_probe'; await saveDiagnostic(diagnostic);
      try {
        const [main] = await chrome.scripting.executeScript({ target: { tabId: tab.id }, world: 'MAIN', func: read1688PageState, args: [diagnostic.offer_id] });
        let snapshot = main?.result;
        // MAIN/component readiness is independent of document.readyState and
        // the earlier DOM-only wait. Sample a bounded number of fresh snapshots.
        const samples = [];
        const fingerprint = (value) => JSON.stringify([value?.sku_evidence, value?.pricing_evidence, value?.projection_checkpoints]);
        let signature = fingerprint(snapshot);
        for (let attempt = 0; snapshot && !snapshot.error && attempt < 2; attempt++) {
          samples.push({ component_rows: snapshot.projection_checkpoints?.component_rows || 0, returned_product_nodes: snapshot.returned_product_nodes });
          await new Promise((resolve) => setTimeout(resolve, 350));
          if (['cancelled', 'timed_out'].includes((await readRequests())[requestId]?.status)) return;
          const [next] = await chrome.scripting.executeScript({ target: { tabId: tab.id }, world: 'MAIN', func: read1688PageState, args: [diagnostic.offer_id] });
          if (!next?.result || next.result.error) break;
          const nextSignature = fingerprint(next.result);
          snapshot = next.result;
          if (nextSignature === signature && snapshot.projection_checkpoints?.component_rows) break;
          signature = nextSignature;
        }
        diagnostic.main_sampling = { snapshots: samples.length + 1, bounded_component_samples: samples };
        diagnostic.main_runtime = snapshot ? { runtime_roots: snapshot.runtime_roots, component_readers: snapshot.component_readers, sku_schemas: snapshot.sku_schemas, schema_samples: snapshot.schema_samples, runtime_candidate_names: snapshot.runtime_candidate_names,
          sku_evidence: snapshot.sku_evidence, pricing_evidence: snapshot.pricing_evidence, projection_checkpoints: snapshot.projection_checkpoints,
          rejected_offer_ids: snapshot.rejected_offer_ids, returned_product_nodes: snapshot.returned_product_nodes, ready_state: snapshot.ready_state, error: snapshot.error || null } : { error: 'MAIN_RETURNED_NO_RESULT' };
        if (snapshot?.states?.length && !snapshot.error) {
          const enrichedResults = await chrome.scripting.executeScript({ target: { tabId: tab.id }, world: 'ISOLATED', func: captureIsolatedExtraction,
            args: [{ expectedBuildId: BUILD_INFO.build_id, pageStates: snapshot.states, skipWait: true, expectedUrl: request.product_url, requireVisible: Boolean(request.visible_only) }] });
          const enriched = decodeIsolatedResult(enrichedResults, BUILD_INFO.build_id);
          diagnostic.main_enrichment_error = enriched.error || null;
          if (enriched.data || enriched.recovery_data) {
            const wait = response.data?.diagnostics?.wait;
            response = { success: true, data: enriched.data || enriched.recovery_data };
            if (wait && response.data.diagnostics) response.data.diagnostics.wait = wait;
          }
        }
      } catch (error) { diagnostic.main_runtime = { error: diagnosticError(error, 'MAIN_PROBE_FAILED') }; }
      diagnostic.phase = 'permitted_iframe_probe'; await saveDiagnostic(diagnostic);
      try {
        const frames = await chrome.scripting.executeScript({ target: { tabId: tab.id, allFrames: true }, world: 'ISOLATED', func: inspect1688Frame, args: [diagnostic.offer_id] });
        diagnostic.frame_observations = frames.filter((frame) => frame.result?.frame_kind !== 'top').map((frame) => ({ frame_id: frame.frameId, document_id: frame.documentId || null, ...frame.result }));
      } catch (error) { diagnostic.frame_probe_error = diagnosticError(error, 'IFRAME_INSPECTION_FAILED_NO_NEW_PERMISSION_REQUESTED'); }
      diagnostic.frame_extractions = [];
      for (const frame of diagnostic.frame_observations || []) {
        if (!frame.matches_offer || frame.offer_id !== diagnostic.offer_id || frame.url !== 'https://air.1688.com/app/upkg-solution/od-panel/sku-panel.html') continue;
        diagnostic.phase = 'verified_sku_frame_extraction'; await saveDiagnostic(diagnostic);
        const entry = { frame_id: frame.frame_id, offer_id: frame.offer_id, source_url: frame.url };
        diagnostic.frame_extractions.push(entry);
        try {
          const target = { tabId: tab.id, frameIds: [frame.frame_id] };
          const [mainFrame] = await chrome.scripting.executeScript({ target, world: 'MAIN', func: read1688PageState, args: [diagnostic.offer_id, { allowSkuPanel: true }] });
          const state = mainFrame?.result;
          entry.main_runtime = state ? { runtime_roots: state.runtime_roots, component_readers: state.component_readers, sku_schemas: state.sku_schemas, schema_samples: state.schema_samples, sku_evidence: state.sku_evidence, pricing_evidence: state.pricing_evidence, projection_checkpoints: state.projection_checkpoints, returned_product_nodes: state.returned_product_nodes, error: state.error || null } : { error: 'FRAME_MAIN_RETURNED_NO_RESULT' };
          await chrome.scripting.executeScript({ target, world: 'ISOLATED', files: ['shared/build-info.js', 'shared/1688-rendered-price.js', 'shared/sku-extractor.js', 'shared/product-contract.js', 'content/scraper.js'] });
          const frameResults = await chrome.scripting.executeScript({ target, world: 'ISOLATED', func: captureIsolatedExtraction,
            args: [{ expectedBuildId: BUILD_INFO.build_id, expectedUrl: request.product_url, productUrl: request.product_url, frameContext: true, skipWait: true,
              requireVisible: Boolean(request.visible_only), pageStates: state?.states || [], parentObservedCurrencies: [...new Set((response.data?.observed_prices || []).map((row) => row.currency).filter(Boolean))], parentCurrencyUnverified: (response.data?.observed_prices || []).some((row) => !row.currency_verified) }] });
          const captured = decodeIsolatedResult(frameResults, BUILD_INFO.build_id);
          entry.error = captured.error || null; entry.transport = captured.transport || null;
          const product = captured.data || captured.recovery_data;
          if (!product || product.product_id !== diagnostic.offer_id) continue;
          entry.missing_fields = product.missing_fields; entry.extraction = product.diagnostics;
          entry.fields_read = { images: product.images.length, groups: product.attribute_groups.length, skus: product.skus.length, title: Boolean(product.title), cny_price: product.price_cny };
          const [merged] = await chrome.scripting.executeScript({ target: { tabId: tab.id }, world: 'ISOLATED',
            func: (primary, incoming, context) => globalThis.VietTrungProductContract.mergeSameOffer(primary, incoming, context),
            args: [response.data || null, product, { url: request.product_url, frameUrl: frame.url, frameId: frame.frame_id }] });
          if (merged?.result) { response = { success: true, data: merged.result }; entry.merged = true; }
        } catch (error) { entry.error_code = diagnosticError(error, 'VERIFIED_SKU_FRAME_EXTRACTION_FAILED'); }
      }


    } else {
      // Read the current packaged scraper after Reload, not a listener closing
      // over the previous build. The expected URL also guards SKU changes mid-read.
      await chrome.scripting.executeScript({ target: { tabId: tab.id }, world: 'ISOLATED', files: [
        'shared/build-info.js', 'shared/1688-rendered-price.js', 'shared/sku-extractor.js', 'shared/product-contract.js', 'content/scraper.js',
      ] });
      const results = await chrome.scripting.executeScript({ target: { tabId: tab.id }, world: 'ISOLATED', func: captureIsolatedExtraction,
        args: [{ expectedBuildId: BUILD_INFO.build_id, expectedUrl: request.product_url, skipWait: true }] });
      let captured = decodeIsolatedResult(results, BUILD_INFO.build_id);
      if (captured.data && captured.data.extraction_status !== 'success') {
        // Preserve the existing bounded settling wait for genuinely late data;
        // complete embedded payloads do not depend on timers in a hidden tab.
        const settled = await chrome.scripting.executeScript({ target: { tabId: tab.id }, world: 'ISOLATED', func: captureIsolatedExtraction,
          args: [{ expectedBuildId: BUILD_INFO.build_id, expectedUrl: request.product_url }] });
        const next = decodeIsolatedResult(settled, BUILD_INFO.build_id);
        if (next.data) captured = next;
      }
      diagnostic.result_build = captured.build || null;
      diagnostic.isolated_error = captured.error || null;
      response = { success: Boolean(captured.data), data: captured.data || null };
    }
    if (!response?.success || !response.data) {
      diagnostic.phase = 'extraction_failed_after_independent_probes';
      throw new Error(diagnostic.isolated_error?.code || 'EXTRACTION_UNAVAILABLE');
    }
    if (['cancelled', 'timed_out'].includes((await readRequests())[requestId]?.status)) return;
    const [ending] = await chrome.scripting.executeScript({ target: { tabId: tab.id }, world: 'ISOLATED', func: () => ({ visibility_state: document.visibilityState, url: location.origin + location.pathname, offer_id: location.pathname.match(/offer\/(\d+)/)?.[1] || new URL(location.href).searchParams.get('id'), selected_sku_id: new URL(location.href).searchParams.get('eSkuId') || new URL(location.href).searchParams.get('skuId') || new URL(location.href).searchParams.get('hotSaleSkuId') }) });
    diagnostic.end_observation = ending?.result;
    if (request.visible_only && ending?.result?.visibility_state !== 'visible') throw new Error('CURRENT_TAB_BECAME_HIDDEN');
    if (ending?.result?.offer_id !== diagnostic.offer_id) throw new Error('CURRENT_TAB_PRODUCT_CHANGED');
    if (diagnostic.requested_sku_id && ending?.result?.selected_sku_id !== diagnostic.requested_sku_id) throw new Error('CURRENT_TAB_SELECTED_SKU_CHANGED');
    diagnostic.extraction = response.data.diagnostics || null;
    diagnostic.extracted_url = safeProductUrl(response.data.normalized_url);
    const extractedUrl = new URL(response.data.normalized_url);
    const expectedUrl = new URL(request.product_url);
    const identity = (url) => url.pathname.match(/offer\/(\d+)/)?.[1] || url.searchParams.get("offerId") || url.searchParams.get("id");
    if (identity(extractedUrl) !== identity(expectedUrl) || extractedUrl.hostname !== expectedUrl.hostname) throw new Error("PRODUCT_ID_MISMATCH");
    if (diagnostic.requested_sku_id && selectedSkuOf(extractedUrl.href) !== diagnostic.requested_sku_id) throw new Error('CURRENT_TAB_SELECTED_SKU_CHANGED');
    const lastVisibility = response.data.diagnostics?.visibility_state;
    if (lastVisibility === 'hidden') diagnostic.environment_limitations = [...new Set([...(diagnostic.environment_limitations || []), 'TAB_HIDDEN_RENDERING_NOT_CONFIRMED'])];
    diagnostic.assessment = diagnostic.environment_limitations?.length ? 'inconclusive_environment_limitation' : 'foreground_observation';
    response.data.request_id = requestId;
    response.data.diagnostics = { ...response.data.diagnostics, build: BUILD_INFO, content_build: diagnostic.content_build,
      request_id: requestId, cache_result_used: false, environment_limitations: diagnostic.environment_limitations || [], frame_observations: diagnostic.frame_observations || [], frame_extractions: diagnostic.frame_extractions || [], frame_contents_read: (diagnostic.frame_extractions || []).some((entry) => Boolean(entry.extraction)), frame_inspection_scope: "existing_permissions_verified_sku_panel_only", main_runtime: diagnostic.main_runtime,
      adapters_attempted: [...new Set([...(response.data.diagnostics?.adapters_attempted || []), ...(is1688 ? ["1688_main_runtime"] : [])])] };
    if (response.data.diagnostics?.login_evidence || response.data.diagnostics?.verification_evidence) {
      response.data.extraction_status = response.data.extraction_status === 'success' ? 'success' : 'unavailable';
    }
    if (is1688 && request.visible_only) {
      diagnostic.phase = 'public_image_diagnostics'; await saveDiagnostic(diagnostic);
      try {
        const [checked] = await chrome.scripting.executeScript({ target: { tabId: tab.id }, world: 'ISOLATED', func: inspect1688Images,
          args: [diagnostic.offer_id, { product_id: response.data.product_id, gallery_images: response.data.gallery_images,
            detail_images: response.data.detail_images, skus: response.data.skus.map((sku) => ({ sku_id: sku.sku_id, image: sku.image })) }] });
        diagnostic.image_checks = checked?.result || { error: 'IMAGE_PROBE_NO_RESULT' };
      } catch { diagnostic.image_checks = { error: 'IMAGE_PROBE_UNAVAILABLE' }; }
    }
    diagnostic.phase = 'completed'; diagnostic.run_status = 'completed';
    diagnostic.completed_at = new Date().toISOString();
    diagnostic.elapsed_ms = Date.now() - Date.parse(diagnostic.started_at);
    diagnostic.outcome = response.data.extraction_status;
    diagnostic.extraction = response.data.diagnostics;
    diagnostic.missing_fields = response.data.missing_fields;
    const assetUrl = (value) => { try { const url = new URL(value); return ['http:', 'https:'].includes(url.protocol) ? url.origin + url.pathname : null; } catch { return null; } };
    diagnostic.product = { offer_id: response.data.product_id, title: response.data.title, selected_sku_id: response.data.selected_sku_id, data_quality: response.data.data_quality,
      seller_name: response.data.seller_name, seller_url: assetUrl(response.data.seller_url), sales_unit: response.data.sales_unit,
      moq_scope: response.data.moq_scope, product_attributes: response.data.product_attributes || [],
      images: response.data.images.map(assetUrl).filter(Boolean), gallery_images: (response.data.gallery_images || []).map(assetUrl).filter(Boolean), detail_images: (response.data.detail_images || []).map(assetUrl).filter(Boolean), gallery_source: response.data.gallery_source || null, quantity_price_policy: response.data.quantity_price_policy || null, service_options: response.data.service_options || [], price_cny: response.data.price_cny, min_price_cny: response.data.min_price_cny, max_price_cny: response.data.max_price_cny,
      minimum_quantity: response.data.minimum_quantity, observed_prices: response.data.observed_prices, quantity_price_tiers: response.data.quantity_price_tiers,
      attribute_groups: response.data.attribute_groups.map((group) => ({ group_id: group.group_id, name: group.name, values: group.values.map((value) => ({ value_id: value.value_id, label: value.label, image: assetUrl(value.image) })) })),
      sku_count: response.data.skus.length, sku_payload_truncated: response.data.skus.length > 300,
      skus: response.data.skus.slice(0, 300).map((sku) => ({ sku_id: sku.sku_id, spec_id: sku.spec_id || null, label: sku.label, label_verified: sku.label_verified, specifications: sku.specifications || [], price_source: sku.price_source, attributes: sku.attributes, price_cny: sku.price_cny, stock: sku.stock ?? null, availability: sku.availability, minimum_quantity: sku.minimum_quantity, quantity_price_tiers: sku.quantity_price_tiers, image: assetUrl(sku.image) })) };
    await saveDiagnostic(diagnostic);
    const final = await updateRequest(requestId, { status: response.data.extraction_status === "unavailable" ? "needs_user_action" : "completed", result: response.data, requires_user_action: response.data.extraction_status === "unavailable" ? "open_product_tab" : null });
    if (!request.visible_only && createdTab && final?.status === "completed" && response.data.extraction_status === "success") await chrome.tabs.remove(tab.id).catch(() => {});
  } catch (error) {
    const current = (await readRequests())[requestId];
    if (['cancelled', 'timed_out'].includes(current?.status)) return;
    const code = diagnosticError(error, 'SCRIPT_OR_TAB_ACCESS_FAILED');
    diagnostic.run_status = /TIMEOUT|TIMED_OUT/.test(code) ? 'timed_out' : 'failed';
    diagnostic.completed_at = new Date().toISOString();
    diagnostic.outcome = 'not_evaluated'; diagnostic.error_code = code;
    if (/HIDDEN|NOT_VISIBLE|NOT_ACTIVE/.test(code)) {
      diagnostic.assessment = 'inconclusive_environment_limitation';
      diagnostic.environment_limitations = [...new Set([...(diagnostic.environment_limitations || []), code])];
    }
    await saveDiagnostic(diagnostic);
    await updateRequest(requestId, { status: diagnostic.run_status === "timed_out" ? "timed_out" : "needs_user_action", error: { code, message: `Không đọc được sản phẩm tại bước ${diagnostic.phase} (${code}). Mở Extension → Xuất chẩn đoán để xem nguyên nhân; chưa có bằng chứng trang yêu cầu đăng nhập.` }, requires_user_action: "open_product_tab" });
  } finally { clearTimeout(deadlineTimer); }
}

function waitForTab(tabId, requestId) {
  return new Promise((resolve, reject) => {
    const started = Date.now();
    const listener = (changedId, changeInfo) => {
      if (changedId === tabId && changeInfo.status === "complete") finish(resolve);
    };
    const timer = setInterval(async () => {
      const request = (await readRequests())[requestId];
      if (!request || ["cancelled", "timed_out"].includes(request.status)) finish(() => reject(new Error("REQUEST_CANCELLED")));
      else if (Date.now() - started > PAGE_LOAD_TIMEOUT_MS) finish(() => reject(new Error("PAGE_LOAD_TIMEOUT")));
      else if (/(?:taobao|tmall)\.com$/.test(new URL(request.product_url).hostname)) {
        // Images/tracking can keep the tab loading after its SKU JSON is ready.
        // Read only a readiness boolean; no marketplace requests are issued here.
        try {
          const [probe] = await chrome.scripting.executeScript({ target: { tabId }, world: 'ISOLATED', func: () =>
            document.readyState !== 'loading' && [...document.scripts].some((script) => /"skuCore"\s*:/.test(script.textContent || '')) });
          if (probe?.result === true) finish(resolve);
        } catch { /* navigation may still be committing */ }
      }
    }, 750);
    const finish = (callback) => { clearInterval(timer); chrome.tabs.onUpdated.removeListener(listener); callback(); };
    chrome.tabs.onUpdated.addListener(listener);
    chrome.tabs.get(tabId).then((tab) => { if (tab.status === "complete") finish(resolve); }).catch(() => finish(() => reject(new Error("TAB_CLOSED"))));
  });
}

async function handle(message, sender, internal = false) {
  if (!internal && !allowedSender(sender)) return { ok: false, error: { code: "ORIGIN_NOT_ALLOWED" } };
  if (message?.protocol_version !== PROTOCOL_VERSION) return { ok: false, error: { code: "PROTOCOL_MISMATCH" } };
  if (message.type === TYPES.PING) return { ok: true, protocol_version: PROTOCOL_VERSION, build: BUILD_INFO, extension_id: chrome.runtime.id, capabilities: ["Taobao", "Tmall", "1688", "safe_diagnostics", "1688_main_runtime"] };
  if (!requestIdValid(message.request_id)) return { ok: false, error: { code: "INVALID_REQUEST_ID" } };
  const requests = await readRequests();
  if (message.type === TYPES.STATUS) return { ok: true, request: publicStatus(requests[message.request_id]) };
  if (message.type === TYPES.CANCEL) {
    const request = requests[message.request_id];
    if (request && !["completed", "cancelled"].includes(request.status)) await updateRequest(message.request_id, { status: "cancelled" });
    if (request) await saveDiagnostic({ request_id: message.request_id, run_status: 'failed', phase: 'cancelled', outcome: 'not_evaluated', status_reason: 'REQUEST_CANCELLED_NOT_A_PRODUCT_FAILURE' });
    return { ok: true };
  }
  if (message.type !== TYPES.REQUEST || !supportedUrl(message.product_url)) return { ok: false, error: { code: "INVALID_PRODUCT_URL" } };
  if (requests[message.request_id] && safeProductUrl(requests[message.request_id].product_url) !== safeProductUrl(message.product_url)) return { ok: false, error: { code: "REQUEST_PRODUCT_MISMATCH" } };
  if (requests[message.request_id]) return { ok: true, accepted: true, request: publicStatus(requests[message.request_id]) };
  const accepted = await mutateRequests((current) => {
    const active = Object.values(current).filter((entry) => ["queued", "loading"].includes(entry.status));
    if (active.length >= MAX_ACTIVE_REQUESTS) return { ok: false, error: { code: "TOO_MANY_REQUESTS" } };
    current[message.request_id] = { request_id: message.request_id, product_url: message.product_url, platform: message.platform, target_tab_id: internal ? message.target_tab_id : null, visible_only: internal && message.visible_only === true, diagnostic_mode: internal ? "current_visible_tab" : "website_request", client_origin: internal ? "extension_popup" : originOf(sender), client_revision: ["1688-diagnostics-v1", "1688-diagnostics-v2"].includes(message.client_revision) ? message.client_revision : null, status: "queued", created_at: Date.now(), updated_at: Date.now() };
    current[message.request_id].fresh_sku = message.fresh_sku === true && /(?:taobao|tmall)\.com$/.test(new URL(message.product_url).hostname);
    return { ok: true, accepted: true, request: publicStatus(current[message.request_id]) };
  });
  if (accepted.ok) {
    await saveDiagnostic({ request_id: message.request_id, run_status: 'queued', phase: 'queued', queued_at: new Date().toISOString(),
      started_at: new Date().toISOString(), build: BUILD_INFO, extension_id: chrome.runtime.id, offer_id: offerIdOf(message.product_url),
      requested_sku_id: selectedSkuOf(message.product_url), requested_url: safeProductUrl(message.product_url), outcome: 'not_evaluated' });
    scheduleExtraction(message.request_id);
  }
  return accepted;
}

chrome.runtime.onMessageExternal.addListener((message, sender, sendResponse) => {
  handle(message, sender).then(sendResponse).catch(() => sendResponse({ ok: false, error: { code: "INTERNAL_ERROR" } }));
  return true;
});

chrome.alarms.create("cleanup-product-requests", { periodInMinutes: 5 });
chrome.alarms.onAlarm.addListener(async ({ name }) => {
  if (name !== "cleanup-product-requests") return;
  await expireRequests();
  await mutateRequests((requests) => {
  const cutoff = Date.now() - 15 * 60_000;
  for (const [id, request] of Object.entries(requests)) {
    if (request.updated_at < cutoff) delete requests[id];

  }
  });
});

async function recoverInterruptedRequests() {
  // A worker restart cannot certify that an old native extraction is still running.
  // Never silently restart a foreground check in a now-hidden tab.
  for (const request of Object.values(await readRequests())) {
    if (!['queued', 'loading'].includes(request.status)) continue;
    await updateRequest(request.request_id, { status: 'needs_user_action', error: { code: 'WORKER_RESTART_INTERRUPTED_RUN', message: 'Lượt kiểm tra bị ngắt khi Extension/background khởi động lại. Mở tab sản phẩm đang hiển thị rồi chạy lại; chưa có kết luận dữ liệu sản phẩm.' } });
    await saveDiagnostic({ request_id: request.request_id, run_status: 'failed', phase: 'interrupted', outcome: 'not_evaluated',
      status_reason: 'WORKER_RESTART_INTERRUPTED_RUN_NOT_A_PRODUCT_FAILURE', build: BUILD_INFO, offer_id: offerIdOf(request.product_url), requested_sku_id: selectedSkuOf(request.product_url) });
  }
}

void recoverInterruptedRequests();

chrome.runtime.onInstalled.addListener(() => chrome.storage.session.setAccessLevel({ accessLevel: "TRUSTED_CONTEXTS" }));

// Diagnostic UI is an extension page, not an externally callable data-export API.
chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
  if (sender.id !== chrome.runtime.id || sender.url !== chrome.runtime.getURL('diagnostics/popup.html')) return false;
  if (message?.type === 'GET_DIAGNOSTICS') {
    diagnosticSnapshot().then(sendResponse).catch(() => sendResponse({ ok: false }));
    return true;
  }
  if (message?.type === 'RUN_CURRENT_TAB') {
    (async () => {
      const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
      if (tab?.id == null || !/^https?:\/\/detail\.1688\.com\/offer\/\d+\.html/.test(tab.url || '') || !offerIdOf(tab.url)) return sendResponse({ ok: false, error: { code: 'CURRENT_TAB_NOT_1688_PRODUCT' } });
      const result = await handle({ type: TYPES.REQUEST, protocol_version: PROTOCOL_VERSION,
        request_id: crypto.randomUUID().replaceAll('-', ''), product_url: tab.url, platform: '1688', target_tab_id: tab.id, visible_only: true }, sender, true);
      sendResponse(result);
    })().catch(() => sendResponse({ ok: false, error: { code: 'CURRENT_TAB_ACCESS_FAILED' } }));
    return true;
  }
  if (message?.type === 'RUN_DIAGNOSTICS') {
    sendResponse({ ok: false, error: { code: 'OPEN_PRODUCT_TAB_AND_USE_CURRENT_TAB_CHECK' } });
    return false;
  }
  return false;
});

async function diagnosticSnapshot() {
  await expireRequests();
  const requests = await readRequests();
  const stored = (await chrome.storage.local.get(DIAGNOSTIC_KEY))[DIAGNOSTIC_KEY] || [];
  for (const request of Object.values(requests)) {
    if (['queued', 'loading'].includes(request.status) && !stored.some((record) => record.request_id === request.request_id)) {
      await saveDiagnostic({ request_id: request.request_id, run_status: request.status === 'queued' ? 'queued' : 'running', phase: request.status,
        started_at: new Date(request.execution_started_at || request.created_at).toISOString(), offer_id: offerIdOf(request.product_url), requested_sku_id: selectedSkuOf(request.product_url),
        build: BUILD_INFO, requested_url: safeProductUrl(request.product_url), outcome: 'not_evaluated' });
    }
  }
  for (const record of stored) {
    if (TERMINAL_RUN_STATES.includes(runStatus(record))) continue;
    const request = requests[record.request_id];
    const age = Date.now() - Date.parse(record.started_at || record.queued_at);
    if (request?.status === 'cancelled') await saveDiagnostic({ ...record, run_status: 'failed', outcome: 'not_evaluated', status_reason: 'REQUEST_CANCELLED_NOT_A_PRODUCT_FAILURE' });
    else if (request?.status === 'timed_out' || (!request && age > REQUEST_TIMEOUT_MS)) await saveDiagnostic({ ...record, run_status: 'timed_out', outcome: 'not_evaluated', status_reason: 'INTERRUPTED_OR_TIMED_OUT_RUN_NOT_A_PRODUCT_FAILURE' });
  }
  const records = ((await chrome.storage.local.get(DIAGNOSTIC_KEY))[DIAGNOSTIC_KEY] || []).map((record) => ({ ...record, run_status: runStatus(record),
    environment_limitations: [...new Set([...(record.environment_limitations || []), ...(record.extraction?.visibility_state === 'hidden' ? ['TAB_HIDDEN_RENDERING_NOT_CONFIRMED'] : [])])] }));
  const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
  return { ok: true, build: BUILD_INFO, extension_id: chrome.runtime.id, records,
    export_summary: exportSummary(records), active_tab: { url: safeProductUrl(tab?.url), offer_id: offerIdOf(tab?.url), selected_sku_id: selectedSkuOf(tab?.url), is_1688_product: /^https?:\/\/detail\.1688\.com\/offer\/\d+\.html/.test(tab?.url || '') } };
}
async function expireRequests() {
  const expired = [];
  await mutateRequests((requests) => {
    for (const request of Object.values(requests)) {
      const age = Date.now() - (request.status === "queued" ? request.created_at : request.execution_started_at || request.created_at);
      const limit = request.status === 'queued' ? QUEUE_TIMEOUT_MS : REQUEST_TIMEOUT_MS;
      if (['queued', 'loading'].includes(request.status) && age > limit) {
        request.status = 'timed_out'; request.updated_at = Date.now();
        expired.push(request.request_id);
      }
    }
  });
  for (const request_id of expired) await saveDiagnostic({ request_id, run_status: 'timed_out', phase: 'timed_out', outcome: 'not_evaluated', status_reason: 'RUN_TIME_LIMIT_NOT_A_PRODUCT_FAILURE' });
}
