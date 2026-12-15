// Admin-only listener. Shared Customer scripts remain byte-for-byte unchanged.
(() => {
    const build = globalThis.VietTrungContentBuild?.build_id || 'manifest';
    if (globalThis.VietTrungAdminObserver?.build === build)
        return;
    globalThis.VietTrungAdminObserver?.dispose();
    let timer, url = location.href;
    const changed = () => { clearTimeout(timer); timer = setTimeout(() => { chrome.runtime.sendMessage({ action: 'ADMIN_SOURCE_CHANGED' }).catch(() => { }); }, 600); };
    const click = event => { if (event.target.closest?.('#skuOptionsArea,[data-sku-id],[class*="sku"],[class*="Sku"],[class*="valueItem"]'))
        changed(); };
    document.addEventListener('change', changed, true);
    document.addEventListener('click', click, true);
    const interval = setInterval(() => { if (location.href !== url) {
        url = location.href;
        changed();
    } }, 1000);
    globalThis.VietTrungAdminObserver = { build, dispose() { clearTimeout(timer); clearInterval(interval); document.removeEventListener('change', changed, true); document.removeEventListener('click', click, true); } };
})();
