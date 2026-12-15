import { useCallback, useEffect, useRef, useState } from "react";
import { authPaths, getAuthLocation, getAuthMode } from "./authModalLocation.js";

export default function useAuthModal() {
  const [location, setLocation] = useState(getAuthLocation);
  const busy = useRef(false);
  const pendingPop = useRef(false);
  const closing = useRef(false);
  const trigger = useRef(null);

  const syncLocation = useCallback(() => {
    const next = getAuthLocation();
    setLocation((current) => next.mode ? next : { ...next, initialTitle: current.initialTitle });
  }, []);

  useEffect(() => {
    function onPop() {
      closing.current = false;
      if (busy.current) pendingPop.current = true;
      else syncLocation();
    }
    window.addEventListener("popstate", onPop);
    return () => window.removeEventListener("popstate", onPop);
  }, [syncLocation]);

  useEffect(() => {
    document.title = location.mode === "login" ? "Đăng nhập | VietTrung Order"
      : location.mode === "register" ? "Đăng ký tài khoản | VietTrung Order"
        : location.initialTitle;
  }, [location]);

  function updateBusy(value) {
    busy.current = value;
    if (!value && pendingPop.current) {
      pendingPop.current = false;
      syncLocation();
    }
  }

  function openFromLink(event) {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const link = event.target.closest?.("a[href]");
    if (!link || (link.target && link.target !== "_self") || link.hasAttribute("download")) return;
    const url = new URL(link.href);
    if (url.origin !== window.location.origin || !getAuthMode(url.pathname)) return;

    event.preventDefault();
    trigger.current = link;
    window.history.pushState({
      customerAuthBackground: { pathname: location.pathname, title: document.title },
    }, "", url);
    syncLocation();
  }

  function selectMode(mode) {
    if (busy.current || closing.current || mode === location.mode) return;
    window.history.replaceState(window.history.state, "", authPaths[mode] + window.location.search);
    syncLocation();
  }

  function close() {
    if (busy.current || closing.current) return;
    if (location.background) {
      closing.current = true;
      window.history.back();
    } else {
      window.history.replaceState(null, "", "/");
      syncLocation();
    }
  }

  return { ...location, trigger, openFromLink, selectMode, close, updateBusy };
}
