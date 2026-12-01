import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import Header from "../layout/Header.jsx";
import CustomerSessionProvider from "./CustomerSessionProvider.jsx";

const account = { id: 1, customer_id: 7, name: "Trịnh Hải Yến" };
const json = (body, status = 200) => new Response(JSON.stringify(body), { status });
const actions = () => within(screen.getAllByRole("button", { name: "Tài khoản của Trịnh Hải Yến" })[0].parentElement);
const renderHeader = () => render(<CustomerSessionProvider><Header /></CustomerSessionProvider>);

describe("customer session in the public header", () => {
  it("waits for backend verification and restores the same account after a page load", async () => {
    const fetchMock = vi.spyOn(globalThis, "fetch").mockImplementation(async () => json({ account }));
    const first = renderHeader();
    expect(screen.queryAllByRole("link", { name: "Đăng nhập" })).toHaveLength(0);
    await screen.findAllByRole("button", { name: "Tài khoản của Trịnh Hải Yến" });
    fireEvent.click(actions().getByRole("button"));
    expect(actions().getByRole("link", { name: "Tài khoản của tôi" })).toHaveAttribute("href", "/tai-khoan");
    expect(actions().getByRole("link", { name: "Tạo yêu cầu mua hộ" })).toHaveAttribute("href", "/tai-khoan/tao-don");
    first.unmount();
    renderHeader();
    await screen.findAllByRole("button", { name: "Tài khoản của Trịnh Hải Yến" });
    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(fetchMock).toHaveBeenLastCalledWith("/customer-auth/me", expect.objectContaining({ credentials: "include", cache: "no-store" }));
  });

  it("logs out on the server before switching to guest", async () => {
    const fetchMock = vi.spyOn(globalThis, "fetch")
      .mockResolvedValueOnce(json({ account }))
      .mockResolvedValueOnce(json({}))
      .mockResolvedValueOnce(json({ message: "Đã đăng xuất." }));
    renderHeader();
    await screen.findAllByRole("button", { name: "Tài khoản của Trịnh Hải Yến" });
    fireEvent.click(actions().getByRole("button"));
    fireEvent.click(actions().getByRole("button", { name: "Đăng xuất" }));
    await screen.findAllByRole("link", { name: "Đăng nhập" });
    expect(screen.queryByText("Trịnh Hải Yến")).not.toBeInTheDocument();
    expect(fetchMock).toHaveBeenLastCalledWith("/customer-auth/logout", expect.objectContaining({ method: "POST", credentials: "include" }));
  });

  it.each([{}, { code: "SESSION_REVOKED" }])("shows a guest after the server rejects the session with 401", async (body) => {
    vi.spyOn(globalThis, "fetch").mockResolvedValue(json(body, 401));
    renderHeader();
    expect(await screen.findAllByRole("link", { name: "Đăng nhập" })).not.toHaveLength(0);
    expect(screen.queryByText("Trịnh Hải Yến")).not.toBeInTheDocument();
  });

  it.each(["403", "network", "timeout"])("offers a retry after %s while verifying the session", async (failure) => {
    const fetchMock = vi.spyOn(globalThis, "fetch")
      .mockImplementationOnce(async () => {
        if (failure === "403") return json({}, 403);
        throw new DOMException("", failure === "timeout" ? "AbortError" : "NetworkError");
      }).mockResolvedValueOnce(json({ account }));
    renderHeader();
    const [retry] = await screen.findAllByRole("button", { name: "Kiểm tra lại phiên" });
    expect(screen.queryAllByRole("link", { name: "Đăng nhập" })).toHaveLength(0);
    fireEvent.click(retry);
    await screen.findAllByRole("button", { name: "Tài khoản của Trịnh Hải Yến" });
    expect(fetchMock.mock.calls.every(([url]) => url === "/customer-auth/me")).toBe(true);
  });

  it("hides the previous account and verifies the cookie again after a change in another tab", async () => {
    vi.spyOn(globalThis, "fetch")
      .mockResolvedValueOnce(json({ account }))
      .mockResolvedValueOnce(json({}, 401));
    renderHeader();
    await screen.findAllByRole("button", { name: "Tài khoản của Trịnh Hải Yến" });
    fireEvent(window, new StorageEvent("storage", { key: "viettrung:customer-session-change", newValue: "changed" }));
    await waitFor(() => expect(screen.queryByText("Trịnh Hải Yến")).not.toBeInTheDocument());
    await screen.findAllByRole("link", { name: "Đăng nhập" });
  });

  it("removes account data before a page is cached and verifies it before showing it after Back", async () => {
    let verifyRestoredPage;
    vi.spyOn(globalThis, "fetch")
      .mockResolvedValueOnce(json({ account }))
      .mockImplementationOnce(() => new Promise((resolve) => { verifyRestoredPage = resolve; }));
    renderHeader();
    await screen.findAllByRole("button", { name: "Tài khoản của Trịnh Hải Yến" });

    fireEvent(window, new PageTransitionEvent("pagehide", { persisted: true }));
    expect(screen.queryByText("Trịnh Hải Yến")).not.toBeInTheDocument();
    fireEvent(window, new PageTransitionEvent("pageshow", { persisted: true }));
    expect(screen.queryAllByRole("link", { name: "Đăng nhập" })).toHaveLength(0);
    expect(screen.queryByText("Trịnh Hải Yến")).not.toBeInTheDocument();

    verifyRestoredPage(json({}, 401));
    await screen.findAllByRole("link", { name: "Đăng nhập" });
    expect(screen.queryByText("Trịnh Hải Yến")).not.toBeInTheDocument();
  });

  it("ignores a late account response from before logout", async () => {
    let finishOldVerification;
    const fetchMock = vi.spyOn(globalThis, "fetch")
      .mockResolvedValueOnce(json({ account }))
      .mockImplementationOnce(() => new Promise((resolve) => { finishOldVerification = resolve; }))
      .mockResolvedValueOnce(json({}))
      .mockResolvedValueOnce(json({ message: "Đã đăng xuất." }));
    renderHeader();
    await screen.findAllByRole("button", { name: "Tài khoản của Trịnh Hải Yến" });
    fireEvent.focus(window);
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
    fireEvent.click(actions().getByRole("button"));
    fireEvent.click(actions().getByRole("button", { name: "Đăng xuất" }));
    await screen.findAllByRole("link", { name: "Đăng nhập" });

    await act(async () => { finishOldVerification(json({ account })); });
    expect(screen.queryByText("Trịnh Hải Yến")).not.toBeInTheDocument();
    expect(fetchMock.mock.calls[1][1].signal.aborted).toBe(true);
  });

  it("keeps the account and offers retry when server logout fails", async () => {
    vi.spyOn(globalThis, "fetch")
      .mockResolvedValueOnce(json({ account }))
      .mockResolvedValueOnce(json({}))
      .mockResolvedValueOnce(json({ message: "Server unavailable" }, 503))
      .mockResolvedValueOnce(json({}))
      .mockResolvedValueOnce(json({ message: "Đã đăng xuất." }));
    renderHeader();
    await screen.findAllByRole("button", { name: "Tài khoản của Trịnh Hải Yến" });
    fireEvent.click(actions().getByRole("button"));
    fireEvent.click(actions().getByRole("button", { name: "Đăng xuất" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Không thể đăng xuất");
    expect(actions().getByRole("button", { name: "Đăng xuất" })).toBeEnabled();

    fireEvent.click(actions().getByRole("button", { name: "Đăng xuất" }));
    await screen.findAllByRole("link", { name: "Đăng nhập" });
  });
});
