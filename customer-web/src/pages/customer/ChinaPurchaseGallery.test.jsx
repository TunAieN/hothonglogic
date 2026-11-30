import { fireEvent, render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { expect, it, vi } from "vitest";
import { ChinaPurchaseGallery } from "./ChinaPurchaseGallery.jsx";

const purchase = {
  id: 3, platform: "taobao", external_order_code: "QA-TB01", shop_name: "Shop QA",
  purchased_at: "2026-11-29T10:00:00+07:00", items: [{ id: 1, name: "Sản phẩm QA", quantity: 2 }],
  goods_cny: "200.00", evidence: [],
};

it("distinguishes pending fees from free shipping without displaying private proof", () => {
  render(<ChinaPurchaseGallery orderId={20} purchases={[
    { ...purchase, china_shipping_status: "pending", net_shipping_cny: null, purchase_total_cny: null },
    { ...purchase, id: 4, external_order_code: "QA-TB02", china_shipping_status: "free", net_shipping_cny: "0.00", purchase_total_cny: "200.00", purchase_total_vnd: 720000 },
  ]} />);
  expect(screen.getByText("Chờ xác nhận")).toBeInTheDocument();
  expect(screen.getByText("Shop miễn phí")).toBeInTheDocument();
  expect(screen.getAllByText("Nhân viên chưa cập nhật ảnh.")).toHaveLength(2);
  expect(screen.queryByRole("img")).not.toBeInTheDocument();
});

it.each([
  [401, /Phiên đăng nhập đã hết hạn/],
  [403, /Bạn không có quyền xem ảnh/],
  [404, /Ảnh minh chứng hiện không tải được/],
])("explains a failed approved image with status %s", async (status, expected) => {
  const fetchImage = vi.spyOn(globalThis, "fetch").mockResolvedValue({ status });
  render(<ChinaPurchaseGallery orderId={20} purchases={[{
    ...purchase, evidence: [{ id: 31, evidence_type: "tracking" }],
  }]} />);
  fireEvent.error(screen.getByRole("img"));
  expect(await screen.findByText(expected)).toBeInTheDocument();
  expect(fetchImage).toHaveBeenCalledWith(expect.stringContaining("/orders/20/purchase-evidence/31"), expect.objectContaining({
    credentials: "include",
  }));
});

it("shows saved evidence for a draft purchase without displaying draft costs", () => {
  render(<ChinaPurchaseGallery orderId={20} purchases={[
    { id: 3, status: "recorded", platform: "taobao", evidence: [{ id: 31, evidence_type: "shipping_fee" }] },
  ]} />);
  expect(screen.getByRole("img")).toHaveAttribute("src", expect.stringContaining("/orders/20/purchase-evidence/31"));
  expect(screen.getByText("Phí ship")).toBeInTheDocument();
  expect(screen.queryByText("Tổng chi phí mua")).not.toBeInTheDocument();
});

it("opens approved evidence and switches photos using URLs tied to the order", async () => {
  const user = userEvent.setup();
  render(<ChinaPurchaseGallery orderId={20} purchases={[{
    ...purchase, china_shipping_status: "confirmed", net_shipping_cny: "8.00", net_shipping_vnd: 28800,
    purchase_total_cny: "208.00", purchase_total_vnd: 748800,
    evidence: [
      { id: 31, evidence_type: "purchase_confirmation", is_demo: true, created_at: "2026-11-29T10:00:00+07:00" },
      { id: 32, evidence_type: "shipping_fee", created_at: "2026-11-29T10:00:00+07:00" },
    ],
  }]} />);
  expect(screen.getByText("Ảnh minh họa phục vụ demo")).toBeInTheDocument();
  await user.click(screen.getByRole("button", { name: "Xem Xác nhận đơn mua 1" }));
  const viewer = screen.getByRole("dialog");
  expect(within(viewer).getByText("Ảnh minh họa phục vụ demo")).toBeInTheDocument();
  expect(within(viewer).getByRole("img")).toHaveAttribute("src", expect.stringContaining("/orders/20/purchase-evidence/31"));
  await user.click(within(viewer).getByRole("button", { name: "Ảnh tiếp" }));
  expect(within(viewer).queryByText("Ảnh minh họa phục vụ demo")).not.toBeInTheDocument();
  expect(within(viewer).getByRole("img")).toHaveAttribute("src", expect.stringContaining("/orders/20/purchase-evidence/32"));
  await user.click(within(viewer).getByRole("button", { name: "Đóng hộp thoại" }));
  expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
  await user.click(screen.getByRole("button", { name: "Xem tất cả (2)" }));
  expect(within(screen.getByRole("dialog")).getByRole("img")).toHaveAttribute("src", expect.stringContaining("/orders/20/purchase-evidence/31"));
});
