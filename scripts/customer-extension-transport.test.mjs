import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';

// Transport integration only: no product data is simulated or claimed as marketplace evidence.
test('background preserves an extraction exception and still runs MAIN/frame probes', async () => {
  const { BUILD_INFO } = await import('../customer-extension-src/config/build-info.js');
  const stores = { session: {}, local: {} };
  const storage = (area) => ({
    async get(key) { return { [key]: structuredClone(stores[area][key]) }; },
    async set(values) { Object.assign(stores[area], structuredClone(values)); },
    async setAccessLevel() {},
  });
  const url = 'https://detail.1688.com/offer/1047564809125.html?offerId=1047564809125&eSkuId=6073986641828';
  const page = vm.createContext({ URL, location: new URL(url), document: { readyState: 'complete', visibilityState: 'visible' },
    VietTrungContentBuild: BUILD_INFO,
    HothonglogicProductScraper: {
      async extractProductInfoAsync() { throw new TypeError('documentRef.querySelectorAllObserved is not a function'); },
      extractProductInfo() { throw new TypeError('documentRef.querySelectorAllObserved is not a function'); },
    },
  });
  page.window = {}; page.window.top = page.window;
  let internalListener;
  const invoked = [];
  const noopEvent = { addListener() {}, removeListener() {} };
  const originalChrome = globalThis.chrome;
  const originalInfo = console.info;
  console.info = () => {};
  globalThis.chrome = {
    storage: { session: storage('session'), local: storage('local') },
    runtime: { id: 'transport-test', getURL: (path) => `chrome-extension://transport-test/${path}`,
      onMessage: { addListener(listener) { internalListener = listener; } }, onMessageExternal: noopEvent, onInstalled: noopEvent },
    alarms: { create() {}, onAlarm: noopEvent },
    tabs: { async query() { return [{ id: 1, url, active: true, status: 'complete' }]; },
      async get() { return { id: 1, url, active: true, status: 'complete' }; }, onUpdated: noopEvent },
    scripting: { async executeScript({ func, args = [], files }) {
      if (files) return [];
      invoked.push(func.name);
      const result = await vm.runInContext(`(${func.toString()})(...${JSON.stringify(args)})`, page);
      return [{ frameId: 0, documentId: 'same-document', result }];
    } },
  };
  try {
    await import(`../customer-extension-src/background/background.js?transport-test=${Date.now()}`);
    const accepted = await new Promise((resolve) => {
      assert.equal(internalListener({ type: 'RUN_CURRENT_TAB' }, { id: 'transport-test', url: 'chrome-extension://transport-test/diagnostics/popup.html' }, resolve), true);
    });
    assert.equal(accepted.ok, true);
    let record;
    for (let tick = 0; tick < 1000; tick++) {
      await new Promise((resolve) => setTimeout(resolve, 5));
      record = stores.local.productExtractionDiagnosticsV1?.find((entry) => entry.request_id === accepted.request.request_id);
      if (record?.run_status === 'failed') break;
    }
    assert.equal(record.run_status, 'failed');
    assert.equal(record.error_code, 'ISOLATED_EXTRACTION_EXCEPTION');
    assert.equal(record.content_build.build_id, BUILD_INFO.build_id);
    assert.equal(record.isolated_error.name, 'TypeError');
    assert.match(record.isolated_error.message, /querySelectorAllObserved/);
    assert.ok(invoked.includes('read1688PageState'));
    assert.ok(invoked.includes('inspect1688Frame'));
    assert.equal(record.product, undefined);
  } finally {
    globalThis.chrome = originalChrome;
    console.info = originalInfo;
  }
});
