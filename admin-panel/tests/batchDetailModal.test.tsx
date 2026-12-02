import { afterEach, beforeEach, expect, test, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { BatchDetailModal } from "../src/pages/cn-batches/BatchDetailModal";
import { BatchOperationsTab } from "../src/pages/cn-batches/BatchDetailParts";
import { mapApiBatchToViewModel } from "../src/pages/cn-batches/helpers";

const mocks = vi.hoisted(() => ({ workspace: vi.fn(), request: vi.fn(), user: { status: "active", role: { key: "staff", permissions: ["cn_batches.read", "payments.read"] } } }));
vi.mock("@refinedev/core", () => ({ useGetIdentity: () => ({ data: mocks.user }) }));
vi.mock("../src/pages/cn-batches/useBatchWorkspace", () => ({ useBatchWorkspace: mocks.workspace }));
vi.mock("../src/providers/crossBorderTransport", () => ({ crossBorderRequest: mocks.request }));

const pkg = { id: "1", tracking_number: "VD-QA", receiver_name: "QA Receiver", weight: 10, status: "matched",
  order: { order_code: "REQ-LONG-QA-ORDER" }, package_items: [{ id: "i1", order_item_id: "oi1", quantity: 2, order_item: { product_name: "QA Product" } }] };
const batch = { id: "qa", batchCode: "QA-BATCH", status: "pending", originWarehouseName: "QA Quảng Châu", receivingWarehouseName: "QA Hà Nội",
  shippingType: "fast", totalPackages: 1, totalWeight: 10, packages: [pkg], crossBorder: { creator: "7", route: "QA Route", partner: "QA Partner" } };
const review = { issues: [], destination_ready: true, packages: [{ id: "1", issues: [], warnings: [] }], destinations: [] };
const show = (record = batch) => render(<BatchDetailModal summary={record} canPrepareDispatch onCancel={vi.fn()} onDispatch={vi.fn()} />);
beforeEach(() => {
  Object.defineProperty(window, "matchMedia", { writable: true, value: vi.fn().mockImplementation(() => ({ matches: false, addListener() {}, removeListener() {}, addEventListener() {}, removeEventListener() {} })) });
  globalThis.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
  mocks.user = { status: "active", role: { key: "staff", permissions: ["cn_batches.read", "payments.read"] } };
  mocks.workspace.mockReset().mockReturnValue({ batch, review, loading: false });
  mocks.request.mockReset().mockResolvedValue({ cost: null, can_confirm: false });
});
afterEach(cleanup);

test.each([["pending", "Chờ xuất kho"], ["exporting", "Đang vận chuyển"], ["arrived_vn", "Đã về kho Việt Nam"]])("details uses actual backend status %s and overview", async (status, label) => {
  mocks.workspace.mockReturnValue({ batch: { ...batch, status }, review, loading: false });
  show();
  expect(screen.getByText(label)).toBeTruthy();
  expect(document.querySelectorAll(".cn-detail-facts > div")).toHaveLength(8);
  expect(screen.getByText("QA Receiver")).toBeTruthy();
  expect(screen.getByRole("tab", { name: /Danh sách kiện \(1\)/ }).getAttribute("aria-selected")).toBe("true");
  expect(mocks.request).not.toHaveBeenCalled();
});
test("tab switching retains package detail and does not request cost or refetch data", async () => {
  show();
  fireEvent.click(document.querySelector('button[aria-label="Xem chi tiết kiện VD-QA"]'));
  await screen.findByText("QA Product");
  fireEvent.click(document.querySelector('[role="tab"][id$="-tab-operations"]'));
  await screen.findByRole("heading", { name: "Đóng gói" });
  expect(screen.getByText("Chưa cập nhật thông tin đóng gói.")).toBeTruthy();
  fireEvent.click(document.querySelector('[role="tab"][id$="-tab-packages"]'));
  await screen.findByText("QA Product");
  expect(mocks.request).not.toHaveBeenCalled();
});
test("draft operations are explicitly labeled and preserve zero packaging weight and actor", async () => {
  mocks.workspace.mockReturnValue({ batch, loading: false, review: { ...review, progress: { completed_through: 2, saved_at: "2026-12-01 00:00:00", needs_review: false,
    packing_confirmation: { actor_type: "internal", user_id: "7", confirmed_at: "2026-12-01 00:00:00" },
    fields: { packaging_type: "carton", actual_batch_weight: 12, package_material_weight: 0, actual_length: 20, carrier_name: "QA Carrier" } } } });
  show(); fireEvent.click(screen.getByRole("tab", { name: /Thông tin vận hành/ }));
  await screen.findByText("Số liệu chuẩn bị đã lưu · Chưa bàn giao");
  expect(screen.getByText("0.0 kg")).toBeTruthy();
  expect(screen.getByText("12.0 kg")).toBeTruthy();
  expect(screen.getByText("VietTrung · Tài khoản #7")).toBeTruthy();
  expect(screen.getByText("QA Carrier")).toBeTruthy();
  expect(mocks.request).not.toHaveBeenCalled();
});
test("handed-over batch uses persisted operations instead of old draft values", async () => {
  mocks.workspace.mockReturnValue({ batch: { ...batch, status: "exporting", actualBatchWeight: 15, actualVolume: 0.25, carrierName: "Recorded Carrier" },
    loading: false, review: { ...review, progress: { completed_through: 3, saved_at: "2026-12-01 00:00:00", fields: { actual_batch_weight: 99, carrier_name: "Old draft" } } } });
  show(); fireEvent.click(screen.getByRole("tab", { name: /Thông tin vận hành/ }));
  await screen.findByText("Recorded Carrier");
  expect(screen.getByText("15.0 kg")).toBeTruthy(); expect(screen.getByText("0.25 m³")).toBeTruthy();
  expect(screen.queryByText("Old draft")).toBeNull(); expect(screen.queryByText(/Số liệu chuẩn bị đã lưu/)).toBeNull();
});
test.each(["staff", "china_warehouse_partner"])("no financial access for role %s without allowed permission", (key) => {
  mocks.user = { status: "active", role: { key, permissions: key === "china_warehouse_partner" ? ["all", "cn_batches.read", "payments.read"] : ["cn_batches.read"] } };
  show(); expect(screen.queryByRole("button", { name: /Đối soát giá vốn/ })).toBeNull(); expect(mocks.request).not.toHaveBeenCalled();
});
test("authorized cost action opens existing read-only no-estimate panel", async () => {
  show(); fireEvent.click(screen.getByRole("button", { name: /Đối soát giá vốn/ }));
  await screen.findByText("Chưa có dự toán");
  expect(mocks.request).toHaveBeenCalledTimes(1);
  expect(mocks.request.mock.calls[0][1]).toBe("GET");
  expect(screen.queryByRole("button", { name: "Xác nhận giá vốn" })).toBeNull();
});
test("empty batch has genuine empty state", async () => {
  mocks.workspace.mockReturnValue({ batch: { ...batch, packages: [], totalPackages: 0 }, review: { ...review, packages: [] }, loading: false });
  show(); await screen.findByText("Chưa có kiện hàng trong lô.");
  expect(screen.queryByText("VD-QA")).toBeNull();
});
test("many packages paginate six at a time and preserve detail action on later pages", async () => {
  const packages = Array.from({ length: 8 }, (_, i) => ({ ...pkg, id: String(i + 1), tracking_number: `VD-${i + 1}` }));
  mocks.workspace.mockReturnValue({ batch: { ...batch, packages, totalPackages: 8 }, review: { ...review, packages: packages.map(({ id }) => ({ id, issues: [], warnings: [] })) }, loading: false });
  show(); expect(screen.getByText("VD-1")).toBeTruthy(); expect(screen.queryByText("VD-7")).toBeNull();
  fireEvent.click(screen.getByTitle("2"));
  await waitFor(() => expect(document.querySelector('button[aria-label="Xem chi tiết kiện VD-7"]')).toBeTruthy());
});
test("existing API fields map into persisted operations without invented values", () => {
  const view = mapApiBatchToViewModel({ id: "qa", batch_code: "QA", status: "exporting", shipping_type: "normal", created_by: "9", handed_over_by: "10",
    partner_confirmed_at: "2026-12-01 00:00:00", actual_length: 20, driver_name: "QA Driver", package_material_weight: 0, packages: [] });
  expect(view.createdBy).toBe("9"); expect(view.handedOverBy).toBe("10"); expect(view.actualLength).toBe(20);
  expect(view.driverName).toBe("QA Driver"); expect(view.packageMaterialWeight).toBe(0); expect(view.actualVolume).toBeUndefined();
});

test("known actor name is shown from authenticated backend identity instead of an ID", () => {
  render(<BatchOperationsTab batch={batch} review={review} actorNames={{ "7": "QA Operator" }} />);
  expect(screen.getByText("QA Operator")).toBeTruthy();
  expect(screen.queryByText("Tài khoản #7")).toBeNull();
});

test("explicitly cleared draft fields do not display an older persisted transport value", () => {
  render(<BatchOperationsTab batch={{ ...batch, carrierName: "Outdated Carrier" }} review={{ ...review,
    progress: { fields: { carrier_name: null }, completed_through: 1, saved_at: "2026-12-01 00:00:00" } }} />);
  expect(screen.queryByText("Outdated Carrier")).toBeNull();
});

test("batch code and tracking copy use their actual values", async () => {
  const writeText = vi.fn().mockResolvedValue(undefined);
  Object.defineProperty(navigator, "clipboard", { configurable: true, value: { writeText } });
  show();
  fireEvent.click(document.querySelector('.cn-workspace-code .ant-typography-copy'));
  await waitFor(() => expect(writeText).toHaveBeenCalledWith("QA-BATCH"));
  fireEvent.click(document.querySelector('.cn-workspace-tracking-cell .ant-typography-copy'));
  await waitFor(() => expect(writeText).toHaveBeenCalledWith("VD-QA"));
});
