import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { getCustomerFinanceSummary, payVoucherFromWallet } from "./customerPortal.js";

describe("financial connection failures", () => {
  beforeEach(() => vi.stubGlobal("fetch", vi.fn()));
  afterEach(() => { vi.unstubAllGlobals(); vi.useRealTimers(); });
  it("distinguishes a network failure from a rejected payment without retrying", async () => {
    fetch.mockRejectedValue(new TypeError("Failed to fetch"));
    await expect(getCustomerFinanceSummary()).rejects.toMatchObject({ code: "CONNECTION_UNAVAILABLE", status: 0, outcomeUnknown: false });
    expect(fetch).toHaveBeenCalledOnce();
  });
  it("does not send the financial POST when CSRF readiness fails", async () => {
    fetch.mockResolvedValue({ ok: false, status: 503 });
    await expect(payVoucherFromWallet(1, { idempotency_key: "same-key" })).rejects.toThrow(/chưa được gửi/);
    expect(fetch).toHaveBeenCalledOnce();
  });
  it("retains an unknown commit outcome and never automatically repeats POST", async () => {
    fetch.mockResolvedValueOnce({ ok: true }).mockRejectedValueOnce(new TypeError("connection reset after commit"));
    await expect(payVoucherFromWallet(1, { idempotency_key: "same-key" })).rejects.toMatchObject({ status: 0, outcomeUnknown: true });
    expect(fetch).toHaveBeenCalledTimes(2);
    expect(JSON.parse(fetch.mock.calls[1][1].body).idempotency_key).toBe("same-key");
  });
  it("treats a gateway timeout as an unknown commit outcome", async () => {
    fetch.mockResolvedValueOnce({ ok: true }).mockResolvedValueOnce({ ok: false, status: 504, headers: new Headers(), json: async () => ({}) });
    await expect(payVoucherFromWallet(1, { idempotency_key: "same-key" })).rejects.toMatchObject({ status: 504, outcomeUnknown: true });
    expect(fetch).toHaveBeenCalledTimes(2);
  });
  it("queries status rather than trusting a truncated success response after commit", async () => {
    fetch.mockResolvedValueOnce({ ok: true }).mockResolvedValueOnce({ ok: true, status: 200, json: async () => { throw new SyntaxError("truncated response"); } });
    await expect(payVoucherFromWallet(1, { idempotency_key: "same-key" })).rejects.toMatchObject({ status: 0, outcomeUnknown: true });
    expect(fetch).toHaveBeenCalledTimes(2);
  });
  it("bounds a silent connection so the next status poll can recover", async () => {
    vi.useFakeTimers();
    fetch.mockImplementation((url, options) => new Promise((resolve, reject) => options.signal.addEventListener("abort", () => reject(new DOMException("aborted", "AbortError")))));
    const result = getCustomerFinanceSummary();
    const checked = expect(result).rejects.toMatchObject({ status: 0, code: "CONNECTION_UNAVAILABLE" });
    await vi.advanceTimersByTimeAsync(20000);
    await checked;
    expect(fetch).toHaveBeenCalledOnce();
  });
  it("keeps caller cancellation distinct from connectivity errors", async () => {
    const controller = new AbortController();
    fetch.mockImplementation((url, options) => new Promise((resolve, reject) => options.signal.addEventListener("abort", () => reject(new DOMException("aborted", "AbortError")))));
    const result = getCustomerFinanceSummary({ signal: controller.signal });
    controller.abort();
    await expect(result).rejects.toMatchObject({ name: "AbortError" });
  });
});
