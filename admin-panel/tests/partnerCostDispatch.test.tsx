import { afterEach, beforeEach, expect, test, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { PartnerBatchCostPanel } from "../src/pages/cn-batches/PartnerBatchCostPanel";
import { DispatchBatchModal } from "../src/pages/cn-batches/DispatchBatchModal";

const mocks = vi.hoisted(() => ({ request: vi.fn(), save: vi.fn(), workspace: vi.fn(), permissions: ["cn_batches.read", "payments.read", "payments.confirm"] }));
vi.mock("@refinedev/core", () => ({ useGetIdentity: () => ({ data: { status: "active", role: { permissions: mocks.permissions } } }) }));
vi.mock("../src/providers/crossBorderTransport", () => ({ crossBorderRequest: mocks.request }));
vi.mock("../src/pages/cn-batches/useBatchWorkspace", () => ({ useBatchWorkspace: mocks.workspace }));
vi.mock("../src/pages/cn-batches/dispatchProgress", () => ({ saveDispatchProgress: mocks.save }));
vi.mock("../src/pages/cn-batches/BatchWorkspaceParts", () => ({ BatchFacts: () => null, BatchHeading: ({ title }) => <span>{title}</span>, BatchPackageItems: () => null, BatchPackagesTable: () => null, BatchReviewAlerts: () => null }));
const batch = { id: "qa", batchCode: "QA-BATCH", status: "pending", shippingType: "fast", packages: [{ id: 'pkg', weight: 4.5, actual_length: 10, actual_width: 10, actual_height: 10 }], crossBorder: { route: "QA Route", partner: "QA Partner" } };
const fields = { destination_warehouse_id: "1", shipping_type: "fast", packaging_type: "carton", transport_container_count: 1, actual_batch_weight: 5, package_material_weight: 0.5, actual_length: 20, actual_width: 20, actual_height: 25, carrier_name: "QA Carrier", freight_cost: 66, departed_at: "2026-11-30 00:00:00", expected_arrival_at: "2026-12-05 00:00:00" };
const cost = { currency: "CNY", estimated_total: "1250.50", confirmed_total: null, status: "estimated", chargeable_weight: "20", surcharge_total: "0", rate_snapshot: { applied_on: "2026-12-01", money_scale: 2, rate_card: { name: "QA Contract", code: "QA" }, weights: { goods_kg: "20", packaging_kg: "0", gross_kg: "20", volumetric_kg: "0" } } };
beforeEach(() => {
  Object.defineProperty(window, "matchMedia", { writable: true, value: vi.fn().mockImplementation(() => ({ matches: false, addListener() {}, removeListener() {}, addEventListener() {}, removeEventListener() {} })) });
  globalThis.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
  mocks.permissions = ["cn_batches.read", "payments.read", "payments.confirm"];
  mocks.request.mockReset().mockResolvedValue({ cost, can_confirm: true });
  mocks.save.mockReset().mockImplementation(async (_id, input) => ({ ...input, revision: 4, completed_through: 3, fields: input.fields }));
  mocks.workspace.mockReturnValue({ batch, review: { version: "qa", issues: [], packages: [], destinations: [{ id: "1", name: "QA Hanoi" }], progress: { revision: 3, completed_through: 2, reviewed_package_ids: [], review_checks: [], fields } } });
});
afterEach(cleanup);

test("packing rejects thin box inline, blocks save/next and accepts correction", async () => {
  const workspace = mocks.workspace();
  mocks.workspace.mockReturnValue({ ...workspace, review: { ...workspace.review,
    progress: { ...workspace.review.progress, completed_through: 1,
      fields: {...fields, actual_length:10, actual_width:10, actual_height:10} } } });
  render(<DispatchBatchModal batch={batch} canDispatch onCancel={vi.fn()} onSubmit={vi.fn()} />);
  await waitFor(() => expect(screen.getByRole('button',{name:/Tiếp tục/}).disabled).toBe(false));
  fireEvent.change(screen.getByLabelText('Chiều cao (cm)'), {target:{value:'1'}});
  await screen.findByText(/Bao\/thùng không chứa vừa kiện/);
  expect(screen.getByRole('button',{name:/Tiếp tục/}).disabled).toBe(true);
  expect(screen.getByRole('button',{name:'Lưu tiến độ'}).disabled).toBe(true);
  expect(mocks.save).not.toHaveBeenCalled();
  fireEvent.change(screen.getByLabelText('Chiều cao (cm)'), {target:{value:'10'}});
  await waitFor(() => expect(screen.getByRole('button',{name:/Tiếp tục/}).disabled).toBe(false));
  fireEvent.click(screen.getByRole('button',{name:/Tiếp tục/}));
  await waitFor(() => expect(mocks.save).toHaveBeenCalledOnce());
});

test('reopened invalid packing remains editable when package changes reset review', async () => {
  const workspace = mocks.workspace();
  mocks.workspace.mockReturnValue({...workspace, review:{...workspace.review, progress:{...workspace.review.progress,
    completed_through:0, needs_review:true, fields:{...fields, actual_height:1}}}});
  render(<DispatchBatchModal batch={batch} canDispatch onCancel={vi.fn()} onSubmit={vi.fn()} />);
  expect(screen.getByLabelText('Chiều cao (cm)').closest('section').hidden).toBe(false);
  await screen.findByText(/Bao\/thùng không chứa vừa kiện/);
  expect(screen.getByRole('button',{name:'Lưu tiến độ'}).disabled).toBe(true);
  fireEvent.change(screen.getByLabelText('Chiều cao (cm)'),{target:{value:'25'}});
  await waitFor(() => expect(screen.getByRole('button',{name:'Lưu tiến độ'}).disabled).toBe(false));
  expect(mocks.save).not.toHaveBeenCalled();
});

test("ordinary internal packing continues without a reason and keeps other step values", async () => {
  const workspace = mocks.workspace();
  mocks.workspace.mockReturnValue({ ...workspace, review: { ...workspace.review,
    progress: { ...workspace.review.progress, completed_through: 1 } } });
  render(<DispatchBatchModal batch={batch} canDispatch onCancel={vi.fn()} onSubmit={vi.fn()} />);
  expect(screen.queryByLabelText(/Lý do VietTrung/)).toBeNull();
  const disclosure = document.querySelector(".cn-dispatch-packages");
  expect(disclosure.open).toBe(false);
  fireEvent.click(disclosure.querySelector("summary"));
  expect(disclosure.open).toBe(true);
  await waitFor(() => expect(screen.getByRole("button", { name: /Tiếp tục/ }).disabled).toBe(false));
  fireEvent.click(screen.getByRole("button", { name: /Tiếp tục/ }));
  await waitFor(() => expect(mocks.save).toHaveBeenCalledOnce());
  expect(mocks.save.mock.calls[0][1].step).toBe(2);
  expect(mocks.save.mock.calls[0][1].complete).toBe(true);
  expect(mocks.save.mock.calls[0][1].fields).not.toHaveProperty("packing_confirmation_reason");
  expect(mocks.save.mock.calls[0][1].fields.carrier_name).toBe("QA Carrier");
  await screen.findByRole("heading", { name: "Thông tin tuyến vận chuyển" });
  expect(screen.queryByText("Vui lòng ghi lý do xác nhận nội bộ.")).toBeNull();
});

test.each([["CNY", "1.250,50 CNY"], ["VND", "1.250 VND"]])("renders currency %s with grouping", async (currency, label) => {
  mocks.request.mockResolvedValue({ cost: { ...cost, currency, estimated_total: currency === "VND" ? "1250.00" : "1250.50" }, can_confirm: false });
  render(<PartnerBatchCostPanel batch={batch} />);
  expect(await screen.findAllByText(label)).toHaveLength(2);
  expect(screen.queryByRole("button", { name: "Xác nhận giá vốn" })).toBeNull();
});
test("no estimate cannot bypass a rate card with manual confirmation", async () => {
  mocks.request.mockResolvedValue({ cost: null, can_confirm: true });
  render(<PartnerBatchCostPanel batch={batch} />);
  await screen.findByText("Chưa có dự toán");
  expect(screen.queryByRole("spinbutton")).toBeNull();
});
test("read only staff cannot confirm despite a stale backend flag", async () => {
  mocks.permissions = ["cn_batches.read", "payments.read"];
  render(<PartnerBatchCostPanel batch={batch} />);
  await screen.findByText("Chờ đối soát");
  expect(screen.queryByRole("button", { name: "Xác nhận giá vốn" })).toBeNull();
});
test("no finance permission prevents the request", () => {
  mocks.permissions = ["cn_batches.read"];
  const { container } = render(<PartnerBatchCostPanel batch={batch} />);
  expect(container.textContent).toBe(""); expect(mocks.request).not.toHaveBeenCalled();
});
test("confirmation updates UI to immutable state and shows accountant", async () => {
  mocks.request.mockResolvedValueOnce({ cost, can_confirm: true }).mockResolvedValueOnce({ cost: { ...cost, status: "confirmed", confirmed_total: "1250.50", confirmed_by_name: "QA Accountant", confirmed_at: "2026-12-01 00:00:00" }, can_confirm: false });
  render(<PartnerBatchCostPanel batch={batch} />);
  fireEvent.click(await screen.findByRole("button", { name: "Xác nhận giá vốn" }));
  await screen.findByText("Đã chốt");
  expect(screen.getByText(/QA Accountant/)).toBeTruthy();
  expect(screen.queryByRole("spinbutton")).toBeNull();
  expect(mocks.request.mock.calls[1][1]).toBe("POST");
});
test("confirmation API failure preserves form and permits retry", async () => {
  mocks.request.mockResolvedValueOnce({ cost, can_confirm: true }).mockRejectedValueOnce(new Error("QA conflict"));
  render(<PartnerBatchCostPanel batch={batch} />);
  fireEvent.click(await screen.findByRole("button", { name: "Xác nhận giá vốn" }));
  await screen.findByText("QA conflict");
  expect(screen.getByRole("button", { name: "Xác nhận giá vốn" }).disabled).toBe(false);
});
test.each([false, true])("new batch hides RMB for partner=%s and omits old draft freight on save", async (partner) => {
  render(<DispatchBatchModal batch={batch} partner={partner} canDispatch onCancel={vi.fn()} onSubmit={vi.fn()} />);
  expect(screen.queryByText("Chi phí vận chuyển (RMB)")).toBeNull();
  expect(screen.getByText("Thông tin tuyến vận chuyển")).toBeTruthy();
  expect(screen.getByText("Thông tin bàn giao và thời gian")).toBeTruthy();
  await waitFor(() => expect(screen.getByRole("button", { name: "Lưu tiến độ" }).disabled).toBe(false));
  fireEvent.click(screen.getByRole("button", { name: "Lưu tiến độ" }));
  await waitFor(() => expect(mocks.save).toHaveBeenCalledOnce());
  expect(mocks.save.mock.calls[0][1].fields).not.toHaveProperty("freight_cost");
  expect(mocks.save.mock.calls[0][1].fields.carrier_name).toBe("QA Carrier");
});
test("legacy preserves manual freight when reopening saved draft", async () => {
  mocks.workspace.mockReturnValue({ ...mocks.workspace(), batch: { ...batch, crossBorder: undefined } });
  render(<DispatchBatchModal batch={{ ...batch, crossBorder: undefined }} canDispatch onCancel={vi.fn()} onSubmit={vi.fn()} />);
  expect(screen.getByLabelText("Chi phí vận chuyển (RMB)").value).toBe("66");
  await waitFor(() => expect(screen.getByRole("button", { name: "Lưu tiến độ" }).disabled).toBe(false));
  fireEvent.click(screen.getByRole("button", { name: "Lưu tiến độ" }));
  await waitFor(() => expect(mocks.save).toHaveBeenCalledOnce());
  expect(mocks.save.mock.calls[0][1].fields.freight_cost).toBe(66);
});
