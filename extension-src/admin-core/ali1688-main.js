// Serialized by chrome.scripting into MAIN. No extension globals or page code are executed.
// Return only product fields and schema/count diagnostics, never an entire runtime root.
export function read1688PageState(expectedOfferId, options = {}) {
  const frameAllowed = options.allowSkuPanel === true && location.origin === 'https://air.1688.com' && location.pathname === '/app/upkg-solution/od-panel/sku-panel.html';
  const canonical = frameAllowed ? document.querySelector('link[rel="canonical"]')?.href : null;
  const offerId = location.pathname.match(/\/offer\/(\d+)/)?.[1] || new URL(location.href).searchParams.get('offerId') || (canonical ? new URL(canonical, location.href).pathname.match(/\/offer\/(\d+)/)?.[1] : null);
  if (!/(^|\.)1688\.com$/.test(location.hostname) || offerId !== expectedOfferId) return { error: 'MAIN_OFFER_ID_MISMATCH', states: [] };
  // offer_details was observed in the real Chrome export (2026-12-03), not guessed.
  const roots = ['__INIT_DATA', '__INIT_DATA__', '__GLOBAL_DATA', '__GLOBAL_DATA__', '__ICE_APP_CONTEXT__', '__INITIAL_STATE__', '__NEXT_DATA__', 'offer_details'];
  const scalarKeys = new Set(['offerId', 'offerID', 'productId', 'subject', 'offerSubject', 'offerTitle', 'productTitle', 'title', 'companyName', 'sellerName', 'shopUrl', 'sellerUrl', 'salePrice', 'offerPrice', 'beginAmount', 'minOrderQuantity', 'minimumOrderQuantity', 'unit', 'unitName', 'currency', 'priceCurrency', 'currencyCode', 'hasSku', 'hasVariants', 'skuPriceMode', 'priceRangeMode']);
  const nestedKeys = new Set(['skuModel', 'skuBase', 'skuCore', 'skuInfoMap', 'sku2info', 'skuMap', 'skuProps', 'props', 'skus', 'skuList', 'imageList', 'images', 'priceModel', 'skuRangePrices', 'rangePrices', 'priceRanges', 'currentPrices', 'quantity_price_policy', 'serviceOptions', 'customizationOptions']);
  const productKeys = new Set([...scalarKeys, ...nestedKeys, 'pid', 'propId', 'prop', 'id', 'name', 'vid', 'valueId', 'value', 'label', 'values', 'propValues', 'valueList', 'children', 'image', 'imageUrl', 'imgUrl', 'originalImageURI', 'fullPath', 'skuId', 'sku_id', 'specId', 'specAttrs', 'propPath', 'properties', 'price', 'priceText', 'priceValue', 'quantity', 'stock', 'amountOnSale', 'canBookCount', 'inventory', 'available', 'availability', 'disabled', 'soldOut', 'minimumQuantity', 'quantityPriceTiers', 'startQuantity', 'startAmount', 'minQuantity', 'minimum_quantity', 'price_cny']);
  const mapKeys = new Set(['skuInfoMap', 'sku2info', 'skuMap']);
  nestedKeys.add('productAttributes'); productKeys.add('productAttributes');
  nestedKeys.add('detailImages'); productKeys.add('detailImages');
  nestedKeys.add('offerPriceModel'); productKeys.add('offerPriceModel');
  scalarKeys.add('moq_scope');
  for (const key of ['moq_scope', 'verification_status', 'quantity_basis', 'mixed_sku_allowed', 'applies_to_all_skus', 'source', 'propName', 'picture', 'imageUrlOriginal', 'maximum_quantity', 'maxQuantity', 'endQuantity', 'eligibility']) productKeys.add(key);
  for (const key of ['attrName', 'attrValue', 'valueName', 'nameValue', 'skuName', 'specName', 'skuImage', 'specImage', 'skuAttributes', 'attributes', 'color', 'size', 'prop_path']) productKeys.add(key);
  // Observed in the user's 1.0.9 skuMap/dataList, not guessed API fields.
  const priceFields = ['priceAmount', 'price', 'discountPrice', 'currentPrice', 'priceNum', 'promotionSku', 'isPromotionSku', 'currency', 'priceCurrency', 'currencyCode', 'priceUnit'];
  for (const key of [...priceFields, 'currentLabelProps', 'valueKey']) productKeys.add(key);
  const own = (object, key) => { try { return Object.getOwnPropertyDescriptor(object, key)?.value; } catch { return undefined; } };
  const projectedUrl = (value) => {
    try {
      const url = new URL(value, location.href);
      if (!['https:', 'http:'].includes(url.protocol) || url.username || url.password) return undefined;
      if (/(^|\.)alicdn\.com$/.test(url.hostname) && /\/(?:imgextra|bao\/uploaded|img\/ibank)\//.test(url.pathname)) {
        // Keep asset transformations/query parameters. Private parameters never
        // leave MAIN; diagnostic exports continue to redact all URL queries.
        for (const name of [...url.searchParams.keys()]) if (/token|cookie|secret|password|auth|session|credential/i.test(name)) url.searchParams.delete(name);
        url.hash = '';
        return url.href;
      }
      return url.origin + url.pathname;
    } catch { return undefined; }
  };
  let projected = 0;
  const project = (value, key = '', depth = 0) => {
    if (++projected > 30000 || depth > 12) return undefined;
    if (key === 'props' && !Array.isArray(value)) return undefined;
    if (['serviceOptions', 'customizationOptions'].includes(key)) {
      // Product option labels only, never customer-entered personalization values.
      if (!Array.isArray(value)) return undefined;
      const label = (option) => { const name = own(option, 'name') || own(option, 'label'); return typeof name === 'string' ? name.slice(0, 160) : ''; };
      return value.slice(0, 50).map((option) => ({ name: label(option),
        values: (Array.isArray(own(option, 'values')) ? own(option, 'values') : []).slice(0, 50).map((entry) => ({ name: label(entry) })).filter((entry) => entry.name) })).filter((option) => option.name);
    }
    if (typeof value === 'string') {
      if (value.length > 1000) return undefined;
      if (/^(?:https?:)?\/\//.test(value)) {
        return projectedUrl(value);
      }
      return value;
    }
    if (typeof value === 'number') return Number.isFinite(value) ? value : undefined;
    if (typeof value === 'boolean' || value === null) return value;
    if (!value || typeof value !== 'object') return undefined;
    const observedId = own(value, 'offerId') ?? own(value, 'offerID') ?? own(value, 'productId');
    if (observedId != null && String(observedId) !== expectedOfferId) return undefined;
    if (Array.isArray(value)) return value.slice(0, 1000).map((entry) => project(entry, '', depth + 1)).filter((entry) => entry !== undefined);
    const output = {};
    let keys; try { keys = Object.keys(value).slice(0, 2000); } catch { return output; }
    for (const field of keys) {
      if (!mapKeys.has(key) && !productKeys.has(field)) continue;
      if (mapKeys.has(key) && (field.length > 200 || /token|cookie|secret|password|auth/i.test(field))) continue;
      const child = project(own(value, field), field, depth + 1);
      if (child !== undefined) Object.defineProperty(output, field, { value: child, enumerable: true });
    }
    return Object.keys(output).length ? output : undefined;
  };
  const states = [], runtimeRoots = [], schemaSamples = [], skuSchemas = [], rejectedOfferIds = new Set();
  const skuEvidence = [], componentRows = [], pricingEvidence = [];
  const priceSample = (value, depth = 0) => {
    if (value === null || typeof value === 'boolean' || (typeof value === 'number' && Number.isFinite(value))) return value;
    if (typeof value === 'string') return /^(?:[¥￥]?\s*\d+(?:\.\d{1,6})?(?:\s*[-~～–]\s*\d+(?:\.\d{1,6})?)?\s*(?:CNY|RMB|元|分|起)?|CNY|RMB|人民币|fen|cent|元|分|台|件|双|个|套|箱|包)$/i.test(value.trim()) ? value.trim() : undefined;
    if (!value || typeof value !== 'object' || depth >= 2 || Array.isArray(value)) return undefined;
    const output = {};
    for (const key of ['amount', 'value', 'price', 'priceText', 'currency', 'unit', 'priceUnit']) {
      const sample = priceSample(own(value, key), depth + 1);
      if (sample !== undefined) output[key] = sample;
    }
    return Object.keys(output).length ? output : undefined;
  };
  const safeField = (key) => /^[A-Za-z_$][\w$-]{0,79}$/.test(key) && !/token|cookie|secret|password|auth|session|user|account|contact|phone|email/i.test(key);
  let visited = 0;
  const seen = new WeakSet();
  const visit = (value, inheritedId, depth, path) => {
    if (!value || typeof value !== 'object' || depth > 16 || ++visited > 12000 || seen.has(value)) return;
    seen.add(value);
    const id = own(value, 'offerId') ?? own(value, 'offerID') ?? own(value, 'productId') ?? inheritedId;
    if (id != null && String(id) !== expectedOfferId) { if (/^\d+$/.test(String(id))) rejectedOfferIds.add(String(id)); return; }
    if (String(id) === expectedOfferId && pricingEvidence.length < 30) {
      const context = {};
      for (const field of ['unitName', 'unit', 'currency', 'priceCurrency', 'currencyCode', 'priceUnit', 'beginAmount', 'skuPriceMode', 'priceRangeMode']) {
        const sample = priceSample(own(value, field));
        if (sample !== undefined) context[field] = sample;
      }
      const tables = {};
      for (const key of ['priceRanges', 'rangePrices', 'skuRangePrices', 'currentPrices']) {
        const rows = own(value, key);
        if (!Array.isArray(rows)) continue;
        tables[key] = rows.slice(0, 50).map((row) => {
          const output = {};
          for (const field of ['startQuantity', 'startAmount', 'beginAmount', 'minQuantity', 'minimum_quantity', 'endQuantity', 'maximum_quantity', ...priceFields]) {
            const sample = priceSample(own(row, field));
            if (sample !== undefined) output[field] = sample;
          }
          return output;
        });
      }
      if (Object.keys(context).length || Object.keys(tables).length) pricingEvidence.push({ source: path, context, tables });
    }
    const skuId = own(value, 'skuId') ?? own(value, 'sku_id');
    if (String(id) === expectedOfferId && /^\d+$/.test(String(skuId || '')) && skuEvidence.length < 300) {
      const projectedRow = { ...(project(value) || {}) };
      const fields = {};
      for (const field of priceFields) {
        const descriptor = Object.getOwnPropertyDescriptor(value, field);
        if (!descriptor) continue;
        const raw = own(value, field), sample = priceSample(raw);
        fields[field] = { type: descriptor.get ? 'accessor_skipped' : raw === null ? 'null' : typeof raw,
          ...(sample !== undefined ? { value: sample } : {}), value_redacted: sample === undefined,
          projected: Object.hasOwn(projectedRow, field) };
      }
      const labelProps = own(value, 'currentLabelProps');
      const images = {};
      for (const [field, src] of [['image', own(value, 'image')], ['imageUrl', own(value, 'imageUrl')], ['currentLabelProps.imageUrl', own(labelProps, 'imageUrl')]]) {
        if (typeof src !== 'string') continue;
        try { const url = new URL(src, location.href); if (/(^|\.)alicdn\.com$/.test(url.hostname) && /\/(?:imgextra|bao\/uploaded|img\/ibank)\//.test(url.pathname)) images[field] = projectedUrl(src); } catch {}
      }
      skuEvidence.push({ offer_id: expectedOfferId, sku_id: String(skuId), spec_id: typeof own(value, 'specId') === 'string' && /^[\w-]{1,100}$/.test(own(value, 'specId')) ? own(value, 'specId') : null,
        source: path, fields, image_fields: images, stock: typeof own(value, 'canBookCount') === 'number' ? own(value, 'canBookCount') : null });
      if (/^sku_component\./.test(path) && /\.(?:dataList|skuItems)\./.test(path) && componentRows.length < 300) {
        // Currency is resolved in the purchase adapter from the matched offer,
        // not guessed here or required to live directly on every SKU object.
        projectedRow.__1688_component = true;
        projectedRow.__1688_source = path;
        componentRows.push(projectedRow);
      }
      for (const [field, evidence] of Object.entries(fields)) {
        evidence.projected = Object.hasOwn(projectedRow, field);
        const after = priceSample(own(projectedRow, field));
        if (after !== undefined) evidence.after_projection = after;
      }
    }
    if (schemaSamples.length < 80 && (depth <= 4 || String(id) === expectedOfferId)) {
      try { schemaSamples.push({ path, field_names: Object.keys(value).filter(safeField).slice(0, 40), matched_offer: String(id) === expectedOfferId }); } catch {}
    }
    if (String(id) === expectedOfferId && skuSchemas.length < 30) {
      for (const key of ['skuProps', 'skuInfoMap', 'skuMap', 'skuList']) {
        const payload = own(value, key);
        if (!payload || typeof payload !== 'object') continue;
        const entries = Object.keys(payload).slice(0, 3).map((entry) => own(payload, entry)).filter((entry) => entry && typeof entry === 'object');
        skuSchemas.push({ field: key, container_type: Array.isArray(payload) ? 'array' : 'object', count: Object.keys(payload).length,
          entries: entries.map((entry) => ({ field_names: Object.keys(entry).filter(safeField).slice(0, 50),
            price_field_types: Object.fromEntries(Object.keys(entry).filter((field) => safeField(field) && /price|discount|promotion|amount|stock/i.test(field)).slice(0, 30).map((field) => {
              const value = own(entry, field);
              return [field, { type: value === null ? 'null' : Array.isArray(value) ? 'array' : typeof value,
                ...(value && typeof value === 'object' ? { field_names: Object.keys(value).filter(safeField).slice(0, 20) } : {}) }];
            })),
            spec_attr_field_names: (Array.isArray(own(entry, 'specAttrs')) ? own(entry, 'specAttrs') : []).slice(0, 2).filter((attr) => attr && typeof attr === 'object').map((attr) => Object.keys(attr).filter(safeField).slice(0, 20)) })) });
      }
    }
    if (String(id) === expectedOfferId && states.length < 80) {
      const entry = { offerId: expectedOfferId };
      for (const key of [...scalarKeys, ...nestedKeys]) {
        const child = project(own(value, key), key);
        if (child !== undefined) entry[key === 'productTitle' ? 'subject' : key] = child;
      }
      // Generic title is accepted only inside a matched product node, never from document.title.
      const directId = own(value, 'offerId') ?? own(value, 'offerID') ?? own(value, 'productId');
      if (String(directId) === expectedOfferId && !entry.subject && !entry.offerSubject && !entry.offerTitle && entry.title && entry.title !== entry.companyName) entry.subject = entry.title;
      delete entry.title;
      if (Object.keys(entry).length > 1) states.push(entry);
    }
    let keys; try { keys = Object.keys(value).slice(0, 300); } catch { return; }
    for (const key of keys) {
      if (/cart|order|recommend|related|buyer|user|account|token|cookie|auth|password|session|address|receiver|recipient|contact|phone|email|profile/i.test(key)) continue;
      visit(own(value, key), id, depth + 1, safeField(key) ? `${path}.${key}` : `${path}.[entry]`);
    }
  };
  for (const name of roots) {
    let root = own(window, name);
    let contentDecode = null;
    if (name === 'offer_details' && root && typeof root === 'object') {
      const content = own(root, 'content');
      contentDecode = { type: typeof content, length: typeof content === 'string' ? content.length : null, json_decoded: false };
      const contentOfferId = own(root, 'offerId') ?? own(root, 'offerID') ?? own(root, 'productId');
      if (typeof content === 'string' && content.length <= 8_000_000 && (contentOfferId == null || String(contentOfferId) === expectedOfferId)) {
        try {
          let parsed = JSON.parse(content);
          if (typeof parsed === 'string' && parsed.length <= 8_000_000) parsed = JSON.parse(parsed);
          if (parsed && typeof parsed === 'object') { root = parsed; contentDecode.json_decoded = true; }
        } catch {
          contentDecode.reason = 'CONTENT_IS_NOT_JSON_NO_CODE_EVALUATED';
          if (/^\s*</.test(content) && typeof DOMParser !== 'undefined') {
            const inert = new DOMParser().parseFromString(content, 'text/html');
            const detailImages = [...inert.querySelectorAll('img')].slice(0, 250).map((img) => img.getAttribute('data-original') || img.getAttribute('data-src') || img.getAttribute('src')).map((src) => {
              try { const asset = new URL(src, location.href); return /(^|\.)alicdn\.com$/.test(asset.hostname) && /\/(?:imgextra|bao\/uploaded|img\/ibank)\//.test(asset.pathname) ? projectedUrl(src) : null; } catch { return null; }
            }).filter(Boolean);
            if (detailImages.length) { states.push({ offerId: expectedOfferId, detailImages }); contentDecode.detail_image_count = detailImages.length; }
          }
        }
      }
    }
    const before = states.length;
    let fields = [];
    if (root && typeof root === 'object') {
      try { fields = Object.keys(root).filter(safeField).slice(0, 40); } catch {}
      visit(root, null, 0, name);
    }
    runtimeRoots.push({ name, content_decode: contentDecode, present: Boolean(Object.getOwnPropertyDescriptor(window, name)), accessor_skipped: Boolean(Object.getOwnPropertyDescriptor(window, name)?.get), type: typeof root, field_names: fields, matched_product_nodes: states.length - before });
  }
  let runtimeCandidateNames = [];
  try { runtimeCandidateNames = Object.getOwnPropertyNames(window).filter((name) => safeField(name) && /(?:init.*data|global.*data|offer.*detail|sku|product.*data|page.*data|ice.*context)/i.test(name) && !/cart|order|recommend|related/i.test(name)).slice(0, 40); } catch {}
  if (frameAllowed) {
    // These names are discovered in this verified product frame, not guessed API endpoints.
    // Only own data properties are read, and projection still requires an offer identity.
    for (const name of runtimeCandidateNames.filter((name) => !roots.includes(name))) {
      const candidate = own(window, name);
      if (!candidate || typeof candidate !== 'object') continue;
      const before = states.length;
      let fields = []; try { fields = Object.keys(candidate).filter(safeField).slice(0, 40); } catch {}
      const directSkuContainer = ['skuModel', 'skuInfoMap', 'skuMap', 'skuBase', 'skuCore'].some((key) => own(candidate, key) && typeof own(candidate, key) === 'object');
      visit(candidate, directSkuContainer ? expectedOfferId : null, 0, name);
      runtimeRoots.push({ name, discovered_in_verified_sku_frame: true, type: typeof candidate, present: true, field_names: fields, matched_product_nodes: states.length - before });
    }
  }
  // The real exports contain .module-od-sku-selection but no window state.
  // Inspect only runtime data attached to that product DOM subtree. Framework
  // property names are discovered on actual nodes; never execute getters/page code.
  const componentReaders = [];
  const domRoots = [document];
  let domCount = 0;
  for (let index = 0; index < domRoots.length && index < 100 && domCount < 20000; index++) {
    for (const node of domRoots[index].querySelectorAll?.('*') || []) {
      if (++domCount > 20000) break;
      if (node.shadowRoot) domRoots.push(node.shadowRoot);
    }
  }
  const fiberSeen = new WeakSet();
  let fiberCount = 0;
  const inspectFiber = (fiber, depth = 0) => {
    if (!fiber || typeof fiber !== 'object' || fiberSeen.has(fiber) || depth > 50 || ++fiberCount > 1500) return;
    fiberSeen.add(fiber);
    visit(own(fiber, 'memoizedProps'), expectedOfferId, 0, 'sku_component.props');
    visit(own(fiber, 'memoizedState'), expectedOfferId, 0, 'sku_component.state');
    // return/parent are deliberately excluded: they can lead into account/cart state.
    let child = own(fiber, 'child');
    const siblings = new Set();
    while (child && !siblings.has(child) && siblings.size < 1000) {
      siblings.add(child); inspectFiber(child, depth + 1); child = own(child, 'sibling');
    }
  };
  for (const root of domRoots.slice(0, 100)) {
    for (const scope of root.querySelectorAll?.('.module-od-sku-selection') || []) {
      if (scope.closest?.('[class*="recommend"], [class*="related"]')) continue;
      const scopeId = scope.closest?.('[data-offer-id]')?.getAttribute('data-offer-id');
      if (scopeId && scopeId !== expectedOfferId) continue;
      const nodes = [scope, ...scope.querySelectorAll('*')].slice(0, 1500);
      const before = states.length;
      const fields = new Set();
      for (const node of nodes) {
        let names = []; try { names = Object.getOwnPropertyNames(node); } catch {}
        for (const name of names) {
          if (/^__reactFiber\$/.test(name)) {
            fields.add('__reactFiber$'); const fiber = own(node, name); inspectFiber(fiber);
            // Host DOM fibers can hold only rendered children; SKU data lives in
            // the immediate component owner. Inspect at most three owners of the
            // SKU scope itself, and only direct, product-shaped data properties.
            if (node === scope) {
              let parent = own(fiber, 'return');
              for (let level = 0; parent && level < 3; level++, parent = own(parent, 'return')) {
                for (const candidate of [own(parent, 'memoizedProps'), own(own(parent, 'memoizedState'), 'memoizedState')]) {
                  if (!candidate || typeof candidate !== 'object') continue;
                  const parentId = own(candidate, 'offerId') ?? own(candidate, 'offerID') ?? own(candidate, 'productId');
                  const productShape = ['skuProps', 'skuModel', 'skuBase', 'skuInfoMap', 'skuMap'].some((key) => own(candidate, key) && typeof own(candidate, key) === 'object');
                  if (productShape && (parentId == null || String(parentId) === expectedOfferId)) {
                    fields.add('bounded_product_owner'); visit(candidate, expectedOfferId, 0, 'sku_component.product_owner');
                  }
                }
              }
            }
          }
          else if (name === '__vueParentComponent') {
            fields.add(name); const component = own(node, name);
            for (const key of ['props', 'setupState', 'data']) visit(own(component, key), expectedOfferId, 0, `sku_component.${key}`);
          } else if (/sku|product|offer/i.test(name) && safeField(name)) {
            fields.add(name); visit(own(node, name), expectedOfferId, 0, `sku_component.${name}`);
          }
        }
      }
      componentReaders.push({ source: 'observed_sku_component', visible: scope.getClientRects().length > 0, node_count: nodes.length, runtime_field_names: [...fields].slice(0, 40), matched_product_nodes: states.length - before });
    }
  }
  if (componentRows.length) states.push({ offerId: expectedOfferId, skuInfoMap: componentRows });
  return { states, sku_evidence: skuEvidence, pricing_evidence: pricingEvidence, projection_checkpoints: { source_sku_records: skuEvidence.length,
    source_price_fields: skuEvidence.reduce((sum, row) => sum + Object.keys(row.fields).length, 0),
    projected_price_fields: skuEvidence.reduce((sum, row) => sum + Object.values(row.fields).filter((field) => field.projected).length, 0),
    component_rows: componentRows.length, component_image_rows: componentRows.filter((row) => row.currentLabelProps?.imageUrl).length },
    component_readers: componentReaders, sku_schemas: skuSchemas, schema_samples: schemaSamples, runtime_candidate_names: runtimeCandidateNames, rejected_offer_ids: [...rejectedOfferIds].slice(0, 20), runtime_roots: runtimeRoots, visited_nodes: visited, returned_product_nodes: states.length, offer_id: offerId, ready_state: document.readyState };
}
