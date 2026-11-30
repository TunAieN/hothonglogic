import { fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { CustomerAuthError, loginCustomer, registerCustomer } from "../api/customerAuth.js";
import LoginPage from "./LoginPage.jsx";
import RegisterPage from "./RegisterPage.jsx";

const runtime = vi.hoisted(() => ({ demoEnabled: false }));
vi.mock("../config/customerPortal.js", () => ({
  customerPortalRuntime: runtime,
  customerPortalDemoRoutes: { overview: "/tai-khoan" },
}));
vi.mock("../api/customerAuth.js", async (importOriginal) => ({
  ...(await importOriginal()),
  loginCustomer: vi.fn(),
  registerCustomer: vi.fn(),
}));

function fill(label, value) {
  fireEvent.change(screen.getByLabelText(label, { exact: true, selector: "input" }), { target: { value } });
}

describe("Trạng thái form xác thực", () => {
  beforeEach(() => {
    runtime.demoEnabled = false;
    vi.resetAllMocks();
  });

  it.each([
    ["Đăng nhập", LoginPage, loginCustomer, () => {
      fill("Email", "demo@example.test");
      fill("Mật khẩu", "Password1234");
    }],
    ["Đăng ký tài khoản", RegisterPage, registerCustomer, () => {
      fill("Họ và tên", "Khách kiểm thử");
      fill("Số điện thoại", "0900000000");
      fill("Email", "demo@example.test");
      fill("Mật khẩu", "Password1234");
      fill("Xác nhận mật khẩu", "Password1234");
      fireEvent.click(screen.getByRole("checkbox"));
    }],
  ])("khóa nút %s trong lúc chờ và hiển thị lỗi trả về", async (label, Page, request, fillForm) => {
    let rejectRequest;
    request.mockImplementation(() => new Promise((_, reject) => { rejectRequest = reject; }));
    render(<Page />);
    fillForm();
    fireEvent.click(screen.getByRole("button", { name: label, exact: true }));

    const busyButton = screen.getByRole("button", { name: "Đang kiểm tra..." });
    expect(busyButton.disabled).toBe(true);
    expect(busyButton.closest("form").getAttribute("aria-busy")).toBe("true");
    fireEvent.submit(busyButton.closest("form"));
    expect(request).toHaveBeenCalledTimes(1);

    rejectRequest(new CustomerAuthError("TEST_ERROR", "Phản hồi kiểm thử."));
    expect((await screen.findByRole("alert")).textContent).toBe("Phản hồi kiểm thử.");
    expect(screen.getByRole("button", { name: label, exact: true }).disabled).toBe(false);
  });

  it("giữ trạng thái khóa ô nhập và CTA riêng ở chế độ Demo", () => {
    runtime.demoEnabled = true;
    render(<LoginPage />);
    expect(screen.getByLabelText("Email").disabled).toBe(true);
    expect(screen.getByLabelText("Mật khẩu", { selector: "input" }).disabled).toBe(true);
    expect(screen.getByRole("button", { name: "Vào Dashboard Demo" }).disabled).toBe(false);
    expect(loginCustomer).not.toHaveBeenCalled();
  });
});
