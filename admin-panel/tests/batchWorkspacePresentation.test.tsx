import { afterEach, beforeEach, expect, test, vi } from "vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { BatchFacts, BatchHeading, BatchReviewAlerts } from "../src/pages/cn-batches/BatchWorkspaceParts";
import { BatchDetailModal } from "../src/pages/cn-batches/BatchDetailModal";
import { PartnerBatchCostPanel } from "../src/pages/cn-batches/PartnerBatchCostPanel";

const mocks = vi.hoisted(() => ({ request: vi.fn(), workspace: vi.fn(), allowed: true }));
vi.mock("../src/providers/crossBorderTransport", () => ({ crossBorderRequest: mocks.request }));
vi.mock("../src/pages/cn-batches/useBatchWorkspace", () => ({ useBatchWorkspace: mocks.workspace }));
vi.mock("@refinedev/core", () => ({ useGetIdentity: () => ({ data: { id: "qa" } }) }));
vi.mock("../src/shared/auth/permissions", () => ({ hasPermission: () => mocks.allowed }));
vi.mock("@ant-design/icons", () => ({ ApartmentOutlined: () => null, CalendarOutlined: () => null,
  DatabaseOutlined: () => null, ProfileOutlined: () => null, UnorderedListOutlined: () => null, InfoCircleOutlined: () => null,
  DropboxOutlined: () => null, EyeOutlined: () => null, InboxOutlined: () => null, SendOutlined: () => null, TeamOutlined: () => null }));
// Isolate presentation/permission decisions. Chrome acceptance covers Ant Design.
vi.mock("antd", () => {
  const Text = ({ children, className }) => <span className={className}>{children}</span>;
  const Descriptions = Object.assign(Text, { Item: ({ label, children }) => <div>{label}: {children}</div> });
  return { Typography: { Text, Title: ({ children }) => <h3>{children}</h3> },
    Tag: Text, Empty: Object.assign(() => null, { PRESENTED_IMAGE_SIMPLE: "" }),
    Button: ({ children, onClick }) => <button onClick={onClick}>{children}</button>,
    Alert: ({ message, title, description }) => <div role="alert">{title ?? message}{description}</div>,
    Modal: ({ title, children, footer }) => <div role="dialog">{title}{children}{footer}</div>,
    Spin: () => null, Table: () => null, Descriptions,
    Tabs: ({ items }) => <div>{items.map(({ key, label, children }) => <div key={key}>{label}{children}</div>)}</div>,
    Form: Object.assign(() => <form />, { Item: Text }), Input: Object.assign(() => null, { TextArea: () => null }), InputNumber: () => null, Space: Text,
  };
});

const batch = { id: "qa", batchCode: "QA-BATCH", status: "pending", originWarehouseName: "QA Quảng Châu",
  receivingWarehouseName: "QA Hà Nội", totalPackages: 2, totalWeight: 20, totalVolume: 0, shippingType: "fast",
  packages: [{ id: "1", weight: 10 }, { id: "2", weight: 10 }], crossBorder: { creator: "7", route: "QA Route", partner: "QA Partner" }, note: "QA note" };
const review = { issues: [], packages: [{ id: "1", issues: [], warnings: [] }, { id: "2", issues: [], warnings: [] }], destination_ready: true, destinations: [] };
const cost = { currency: "CNY", estimated_total: "125.50", confirmed_total: null, status: "estimated", chargeable_weight: "20",
  rate_snapshot: { rate_card: { name: "QA rate", code: "QA" }, weights: { goods_kg: "20", packaging_kg: "0", gross_kg: "20", volumetric_kg: "0" } } };
beforeEach(() => {
  mocks.allowed = true; mocks.request.mockReset().mockResolvedValue({ cost: null, can_confirm: true });
  mocks.workspace.mockReturnValue({ batch, review, loading: false });
});
afterEach(cleanup);

test("shared overview keeps eight facts and moves metadata to a closed disclosure without inventing zero volume", () => {
  const { container } = render(<BatchFacts batch={batch} review={review} />);
  expect(container.querySelectorAll(".cn-workspace-fact")).toHaveLength(8);
  expect(screen.getByText("20.0 kg")).toBeTruthy();
  expect(container.querySelector("details").open).toBe(false);
  expect(screen.getByText("#7")).toBeTruthy();
  expect(screen.getByText("QA note")).toBeTruthy();
  expect(screen.queryByText("0.00 m³")).toBeNull();
});

test.each([["pending", "Chờ xuất kho"], ["exporting", "Đang vận chuyển"], ["arrived_vn", "Đã về kho Việt Nam"], ["completed", "Hoàn tất"], ["cancelled", "Đã hủy"]])("header maps supported status %s correctly", (status, label) => {
  render(<BatchHeading title="Xuất kho Trung Quốc" code="QA-BATCH" status={status} dispatch />);
  expect(screen.getByText(label)).toBeTruthy(); expect(screen.getByText("Mã lô: QA-BATCH")).toBeTruthy();
});

test("one condition summary preserves every backend blocker and warning", () => {
  render(<BatchReviewAlerts review={{ ...review, issues: ["QA route blocked"], packages: [{ id: "1", issues: ["QA unchecked"], warnings: ["QA damaged"] }] }} extraIssues={["QA destination missing"]} />);
  expect(screen.getAllByRole("alert")).toHaveLength(1);
  for (const reason of ["QA route blocked", "Kiện #1: QA unchecked", "QA damaged", "QA destination missing"]) expect(screen.getByText(reason)).toBeTruthy();
  expect(screen.queryByText("Điều kiện dữ liệu: Đạt")).toBeNull();
});

test("details footer exposes viewing actions without duplicating dispatch entry or issuing writes", async () => {
  const dispatch = vi.fn(); const close = vi.fn();
  render(<BatchDetailModal summary={batch} canPrepareDispatch onCancel={close} onDispatch={dispatch} />);
  expect(screen.queryByRole("button", { name: /luồng xuất kho/ })).toBeNull();
  expect(screen.getByRole("button", { name: "Đối soát giá vốn" })).toBeTruthy();
  expect(dispatch).not.toHaveBeenCalled();
  expect(mocks.request.mock.calls.every((call) => call[1] === "GET")).toBe(true);
  fireEvent.click(screen.getByRole("button", { name: "Đóng" })); expect(close).toHaveBeenCalledOnce();
});

test.each(["exporting", "arrived_vn", "completed", "cancelled"])("nonpending batch %s has no dispatch action", (status) => {
  mocks.workspace.mockReturnValue({ batch: { ...batch, status }, review, loading: false });
  render(<BatchDetailModal summary={batch} canPrepareDispatch onCancel={vi.fn()} onDispatch={vi.fn()} />);
  expect(screen.queryByRole("button", { name: /luồng xuất kho/ })).toBeNull();
});

test("no payments.read means no cost request and no financial content", () => {
  mocks.allowed = false;
  const { container } = render(<PartnerBatchCostPanel batch={batch} compact />);
  expect(container.textContent).toBe(""); expect(mocks.request).not.toHaveBeenCalled();
});

test.each([false, true])("compact cost shows backend totals and never exposes confirmation form; confirmed=%s", async (confirmed) => {
  mocks.request.mockResolvedValue({ cost: { ...cost, status: confirmed ? "confirmed" : "estimated", confirmed_total: confirmed ? "130.00" : null }, can_confirm: true });
  const { container } = render(<PartnerBatchCostPanel batch={batch} compact />);
  await screen.findByText(confirmed ? "130,00 CNY" : "125,50 CNY", { selector: "strong" });
  expect(container.querySelector("form")).toBeNull();
  expect(container.querySelector("details").open).toBe(false);
});
