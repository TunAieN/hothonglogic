import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { getVoucherCollection, updateVoucherCollection } from "../../api/customerPortal";
import { CustomerPaymentCollection } from "./CustomerPaymentCollection";

vi.mock("../../api/customerPortal", () => ({
  getVoucherCollection: vi.fn(),
  updateVoucherCollection: vi.fn(),
}));

const base = {
  delivery_method: "delivery", payment_status: "partial_paid", remaining_vnd: 60000,
  available_methods: ["postpaid"], postpaid_term_days: 14, authorization: null, history: [],
};

describe("voucher collection choices", () => {
  beforeEach(() => {
    vi.resetAllMocks();
    getVoucherCollection.mockResolvedValue(base);
  });

  it("shows only available methods and sends one request after confirmation", async () => {
    let resolveRequest;
    updateVoucherCollection.mockReturnValue(new Promise((resolve) => { resolveRequest = resolve; }));
    render(<CustomerPaymentCollection voucherId={1} onPrepay={() => {}} />);
    expect(await screen.findByText("Giao tận nơi")).toBeInTheDocument();
    expect(screen.getByText(/14 ngày kể từ khi giao/)).toBeInTheDocument();
    expect(screen.queryByRole("radio", { name: /COD/ })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole("radio", { name: /Nhận hàng trước/ }));
    fireEvent.click(screen.getByRole("button", { name: "Kiểm tra yêu cầu" }));
    expect(updateVoucherCollection).not.toHaveBeenCalled();
    const confirm = screen.getByRole("button", { name: "Xác nhận gửi yêu cầu" });
    fireEvent.click(confirm);
    fireEvent.click(confirm);
    expect(updateVoucherCollection).toHaveBeenCalledTimes(1);
    expect(updateVoucherCollection).toHaveBeenCalledWith(1, "request", "postpaid", "delivery");
    resolveRequest({ ...base, authorization: { method: "postpaid", status: "requested" } });
    expect(await screen.findByText("Chờ duyệt")).toBeInTheDocument();
    expect(screen.queryByRole("radio")).not.toBeInTheDocument();
  });

  it("updates the approved request on refresh without sending another request", async () => {
    getVoucherCollection.mockResolvedValueOnce({ ...base, authorization: { method: "postpaid", status: "requested" } });
    getVoucherCollection.mockResolvedValue({
      ...base,
      authorization: { method: "postpaid", status: "approved", approved_vnd: 60000 },
      history: [{ id: "1", action: "approve", time: "2026-11-29T10:00:00+07:00" }],
    });
    render(<CustomerPaymentCollection voucherId={1} />);
    expect(await screen.findByText("Chờ duyệt")).toBeInTheDocument();
    document.dispatchEvent(new Event("visibilitychange"));
    expect(await screen.findByText("Nhân viên đã duyệt")).toBeInTheDocument();
    expect(screen.getByText("Đã duyệt")).toBeInTheDocument();
    expect(updateVoucherCollection).not.toHaveBeenCalled();
  });

  it("continues to the existing prepaid flow without a collection request", async () => {
    const onPrepay = vi.fn();
    render(<CustomerPaymentCollection voucherId={1} onPrepay={onPrepay} />);
    fireEvent.click(await screen.findByRole("radio", { name: /Thanh toán trước/ }));
    fireEvent.click(screen.getByRole("button", { name: "Tiếp tục thanh toán" }));
    await waitFor(() => expect(onPrepay).toHaveBeenCalledTimes(1));
    expect(updateVoucherCollection).not.toHaveBeenCalled();
  });

  it("shows inherited checkout separately from legacy voucher choices", async () => {
    getVoucherCollection.mockResolvedValue({
      ...base, checkout_method: "pickup", delivery_method: "pickup_at_warehouse",
      pickup_warehouse: { name: "Kho Hà Nội", address: "12 Đường A" },
      authorization: { method: "pickup", status: "approved", pickup_code: "1234567890ABCDEF" },
    });
    render(<CustomerPaymentCollection voucherId={1} onPrepay={vi.fn()} />);
    expect(await screen.findByText("Kho Hà Nội · 12 Đường A")).toBeInTheDocument();
    expect(screen.getByText("1234567890ABCDEF")).toBeInTheDocument();
    expect(screen.queryByRole("radio")).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /gửi yêu cầu/i })).not.toBeInTheDocument();
  });

  it("requires explicit COD cancellation before offering a direct payment", async () => {
    const inherited = { ...base, checkout_method: "cod", authorization: { method: "cod", status: "requested" }, can_cancel_checkout_cod: true };
    getVoucherCollection.mockResolvedValue(inherited);
    updateVoucherCollection.mockResolvedValue({
      ...inherited, authorization: { method: "cod", status: "revoked" },
      can_cancel_checkout_cod: false, can_pay_checkout_cod_directly: true,
    });
    const onPrepay = vi.fn();
    render(<CustomerPaymentCollection voucherId={1} onPrepay={onPrepay} />);
    fireEvent.click(await screen.findByRole("button", { name: "Đổi sang thanh toán trực tiếp" }));
    expect(updateVoucherCollection).not.toHaveBeenCalled();
    expect(screen.queryByRole("button", { name: "Thanh toán trực tiếp", exact: true })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Xác nhận hủy COD" }));
    fireEvent.click(await screen.findByRole("button", { name: "Thanh toán trực tiếp", exact: true }));
    expect(updateVoucherCollection).toHaveBeenCalledTimes(1);
    expect(onPrepay).toHaveBeenCalledTimes(1);
  });

  it("passes the server-calculated COD shortfall to the existing payment flow", async () => {
    getVoucherCollection.mockResolvedValue({
      ...base, checkout_method: "cod", remaining_vnd: 4_000_000, vip_cod_prepayment_vnd: 2_000_000,
      authorization: { method: "cod", status: "requested" },
    });
    const onVipCodPrepay = vi.fn();
    render(<CustomerPaymentCollection voucherId={1} onVipCodPrepay={onVipCodPrepay} />);
    fireEvent.click(await screen.findByRole("button", { name: "Thanh toán phần vượt hạn mức" }));
    expect(onVipCodPrepay).toHaveBeenCalledWith(2_000_000);
    expect(updateVoucherCollection).not.toHaveBeenCalled();
  });
});
