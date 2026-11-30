import { createContext, useContext } from "react";

export const CustomerSessionContext = createContext(null);
export const useCustomerSession = () => useContext(CustomerSessionContext);

const sessionChangeKey = "viettrung:customer-session-change";

export function isCustomerSessionChange(event) {
  return event.key === sessionChangeKey && event.newValue !== null;
}

export function notifyCustomerSessionChange() {
  try {
    // Signal a change without sharing account data or credentials.
    localStorage.setItem(sessionChangeKey, crypto.randomUUID());
  } catch {
    // Pages can still verify the session when they regain focus.
  }
}
