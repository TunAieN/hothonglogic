// Compatibility for an already-open legacy extension page. Auth lives in Side Panel.
window.location.replace(chrome.runtime.getURL('popup/popup.html'));
