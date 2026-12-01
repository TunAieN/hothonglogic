import { useCallback, useEffect, useRef, useState } from "react";
import { flushSync } from "react-dom";
import { getCustomerSession, logoutCustomer } from "../../api/customerAuth.js";
import { CustomerSessionContext, isCustomerSessionChange, notifyCustomerSessionChange } from "./customerSessionContext.js";

const checking = { status: "checking", account: null };
const guest = { status: "guest", account: null };
const unavailable = { status: "unavailable", account: null };
const verificationTimeout = 10000;

export default function CustomerSessionProvider({ children }) {
  const [session, setSession] = useState(checking);
  const request = useRef(null);
  const signOutRequest = useRef(null);

  const refresh = useCallback(async (replacePending = false) => {
    if (signOutRequest.current || (request.current && !replacePending)) return;
    request.current?.abort();
    const controller = new AbortController();
    request.current = controller;

    const timeout = window.setTimeout(() => controller.abort(), verificationTimeout);
    try {
      const { account } = await getCustomerSession(controller.signal);
      if (request.current !== controller) return;
      if (account?.customer_id == null || typeof account.name !== "string" || !account.name.trim()) {
        setSession(unavailable);
        return;
      }
      setSession({ status: "authenticated", account });
    } catch (error) {
      if (request.current !== controller) return;
      if (error.status === 401) setSession(guest);
      else setSession((current) => current.account ? current : unavailable);
    } finally {
      window.clearTimeout(timeout);
      if (request.current === controller) request.current = null;
    }
  }, []);

  const recheck = useCallback(() => {
    if (signOutRequest.current) return;
    setSession(checking);
    void refresh(true);
  }, [refresh]);

  useEffect(() => {
    let active = true;
    const onVisible = () => { if (document.visibilityState === "visible") void refresh(); };
    const onRestore = (event) => { if (event.persisted) recheck(); };
    const onPageHide = () => {
      const pending = request.current;
      request.current = null;
      pending?.abort();
      // Cache the loading screen so Back cannot restore customer data before verification.
      flushSync(() => setSession(checking));
    };
    const onStorage = (event) => { if (isCustomerSessionChange(event)) recheck(); };
    queueMicrotask(() => { if (active) void refresh(); });
    window.addEventListener("pageshow", onRestore);
    window.addEventListener("pagehide", onPageHide);
    window.addEventListener("storage", onStorage);
    window.addEventListener("focus", onVisible);
    document.addEventListener("visibilitychange", onVisible);
    return () => {
      active = false;
      const pending = request.current;
      request.current = null;
      pending?.abort();
      window.removeEventListener("pageshow", onRestore);
      window.removeEventListener("pagehide", onPageHide);
      window.removeEventListener("storage", onStorage);
      window.removeEventListener("focus", onVisible);
      document.removeEventListener("visibilitychange", onVisible);
    };
  }, [refresh, recheck]);

  const signOut = () => {
    if (signOutRequest.current) return signOutRequest.current;
    const pending = request.current;
    request.current = null;
    pending?.abort();
    signOutRequest.current = logoutCustomer().catch((error) => {
      if (error.status !== 401) throw error;
    }).then(() => {
      setSession({ ...guest, signedOut: true });
      notifyCustomerSessionChange();
    }).finally(() => { signOutRequest.current = null; });
    return signOutRequest.current;
  };

  return <CustomerSessionContext.Provider value={{ ...session, recheck, signOut }}>
    {children}
  </CustomerSessionContext.Provider>;
}
