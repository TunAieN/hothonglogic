import { afterEach, beforeEach, expect, test, vi } from "vitest";
import { act, cleanup, fireEvent, render, renderHook, screen, waitFor } from "@testing-library/react";
import { ConfirmPackageItemsModal } from "../src/pages/china-warehouse/components/ConfirmPackageItemsModal";
import { useTrackingPurchaseVerification } from "../src/pages/china-warehouse/components/useTrackingPurchaseVerification";

const { request } = vi.hoisted(() => ({ request: vi.fn() }));
vi.mock("../src/providers/graphqlClient", () => ({
  client: { request }, getGraphqlAuthHeaders: () => ({}), syncGraphqlAuthToken: () => {},
}));
// Test modal state and effects with simple controls; real Ant Design controls
// are exercised separately in Chrome against the isolated MySQL QA instance.
vi.mock("@ant-design/icons", () => ({ LinkOutlined: () => null }));
vi.mock("antd", () => {
  const Text = ({ children }) => <span>{children}</span>;
  const Input = Object.assign(() => null, { TextArea: (props) => <textarea {...props} /> });
  return {
    Alert: ({ message, action }) => <div>{message}{action}</div>,
    Button: ({ children, onClick, disabled }) => <button onClick={onClick} disabled={disabled}>{children}</button>,
    Checkbox: (props) => <input type="checkbox" {...props} />,
    Grid: { useBreakpoint: () => ({ md: true }) }, Image: () => null,
    Input, InputNumber: ({ onChange, value, ...props }) => <input type="number" {...props} value={value ?? ""} onChange={(event) => onChange(Number(event.target.value))} />,
    Modal: ({ title, children, footer }) => <div role="dialog">{title}{children}{footer}</div>,
    Space: Text, Tag: Text, Tooltip: Text, Spin: () => <span>Loading</span>, Select: () => null,
    Typography: { Text },
    Table: ({ columns, dataSource, loading, locale }) => <table><tbody>
      {dataSource.length ? dataSource.map((row) => <tr key={row.orderItemId}>{columns.map((column) => <td key={column.key}>{column.render(undefined, row)}</td>)}</tr>)
        : <tr><td>{locale?.emptyText ?? (loading ? "Loading" : "No data")}</td></tr>}
    </tbody></table>,
  };
});

const record = {
  id: "qa-1", trackingCode: "QA-VD4545", orderTrackingId: "t1", packageItems: [],
  orderItems: [
    { id: "a", product_name: "SKU A", quantity: 5 },
    { id: "b", product_name: "SKU B", quantity: 1 },
  ],
};
const review = {
  status: "linked", ambiguous: false, purchase_ids: ["p1"], candidates: [], linked_purchases: [],
  quantities: [
    { order_item_id: "a", checked_elsewhere: 0, remaining: 5, purchased_quantity: 5, eligible: true },
    { order_item_id: "b", checked_elsewhere: 0, remaining: 1, purchased_quantity: 1, eligible: true },
  ],
};
const response = (data = review) => ({ cnPackageInspectionReview: data });
const deferred = () => {
  let resolve, reject;
  const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
  return { promise, resolve, reject };
};
const mountModal = (onSubmit = vi.fn().mockResolvedValue(undefined)) => {
  render(<ConfirmPackageItemsModal packageRecord={record} canInspect canVerify canReadOrders
    onCancel={vi.fn()} onVerificationSaved={vi.fn()} onSubmit={onSubmit} />);
  return onSubmit;
};
const choose = (name) => fireEvent.click(screen.getByRole("checkbox", { name: `Chọn SKU ${name}` }));
const saveButton = () => screen.getByRole("button", { name: "Lưu xác nhận item" });
const loaded = async () => waitFor(() => expect(screen.getByRole("checkbox", { name: "Chọn SKU A" }).disabled).toBe(false));

beforeEach(() => {
  request.mockReset().mockResolvedValue(response());
  window.matchMedia = vi.fn().mockImplementation(() => ({ matches: true, addListener() {}, removeListener() {} }));
  globalThis.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
});
afterEach(cleanup);

test("A then B, uncheck A, and change quantity preserve rows without any review/write request", async () => {
  const submit = mountModal();
  await loaded();
  expect(saveButton().disabled).toBe(true);
  choose("A");
  expect(screen.getByRole("checkbox", { name: "Chọn SKU A" }).checked).toBe(true);
  expect(saveButton().disabled).toBe(false);
  choose("B");
  expect(screen.getByRole("checkbox", { name: "Chọn SKU A" }).checked).toBe(true);
  choose("A");
  expect(screen.getByRole("checkbox", { name: "Chọn SKU B" }).checked).toBe(true);
  expect(screen.getByRole("spinbutton", { name: "Số lượng trong kiện của SKU A" }).disabled).toBe(true);
  choose("A");
  fireEvent.change(screen.getByRole("spinbutton", { name: "Số lượng trong kiện của SKU A" }), { target: { value: "3" } });
  expect(screen.getByRole("spinbutton", { name: "Số lượng trong kiện của SKU A" }).value).toBe("3");
  expect(screen.queryByText("No data")).toBeNull();
  expect(request).toHaveBeenCalledTimes(1);
  expect(request.mock.calls[0][0].variables).toEqual({ id: "qa-1", items: null });
  expect(submit).not.toHaveBeenCalled();
});

test.each([false, true])("save sends only selected rows; two SKUs = %s; successful resubmit is disabled", async (both) => {
  const submit = mountModal();
  await loaded(); choose("A"); if (both) choose("B");
  fireEvent.click(saveButton());
  await waitFor(() => expect(screen.getByText("Đã lưu xác nhận item.")).toBeTruthy());
  expect(submit).toHaveBeenCalledWith([
    { order_item_id: "a", quantity: 1 }, ...(both ? [{ order_item_id: "b", quantity: 1 }] : []),
  ], [], undefined);
  expect(saveButton().disabled).toBe(true);
  expect(request).toHaveBeenCalledTimes(2);
});

test("slow/failed reload keeps SKU rows and unsaved quantities, retry restores save", async () => {
  mountModal(); await loaded(); choose("A");
  const pending = deferred(); request.mockReturnValueOnce(pending.promise);
  fireEvent.click(screen.getByRole("button", { name: "Tải lại" }));
  expect(screen.getByRole("checkbox", { name: "Chọn SKU A" }).checked).toBe(true);
  expect(screen.getByRole("checkbox", { name: "Chọn SKU B" })).toBeTruthy();
  expect(saveButton().disabled).toBe(true);
  await act(async () => pending.reject(new Error("offline")));
  expect(screen.getByText("Không thể tải kết quả đối chiếu.")).toBeTruthy();
  expect(screen.queryByText("No data")).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "Thử lại" }));
  await waitFor(() => expect(saveButton().disabled).toBe(false));
  expect(screen.getByRole("checkbox", { name: "Chọn SKU A" }).checked).toBe(true);
});

test("a late response from the previous tracking cannot replace current review", async () => {
  const old = deferred(); request.mockReturnValueOnce(old.promise);
  const { result, rerender } = renderHook(({ value }) => useTrackingPurchaseVerification(value, true), { initialProps: { value: record } });
  rerender({ value: { ...record, id: "qa-2" } });
  await waitFor(() => expect(result.current.data).toEqual(review));
  await act(async () => old.resolve(response({ ...review, status: "conflict" })));
  expect(result.current.data.status).toBe("linked");
  expect(request.mock.calls[0][0].signal.aborted).toBe(true);
});

test("initial review failure offers retry and never renders a false No data", async () => {
  request.mockRejectedValueOnce(new Error("offline")); mountModal();
  await screen.findByText("Không thể tải kết quả đối chiếu.");
  expect(screen.queryByText("No data")).toBeNull();
  expect(saveButton().disabled).toBe(true);
  fireEvent.click(screen.getByRole("button", { name: "Thử lại" })); await loaded();
});

test("SKU fully received elsewhere stays visible but cannot be selected", async () => {
  request.mockResolvedValue(response({ ...review, quantities: review.quantities.map((line) => ({ ...line, remaining: 0 })) }));
  mountModal();
  await screen.findByRole("checkbox", { name: "Chọn SKU A" });
  expect(screen.getByRole("checkbox", { name: "Chọn SKU A" }).disabled).toBe(true);
  expect(saveButton().disabled).toBe(true);
});

test("quantity above remaining blocks save; failed save keeps the draft and does not refresh review", async () => {
  const submit = vi.fn().mockRejectedValue(new Error("QA save rejected"));
  mountModal(submit); await loaded(); choose("A");
  const quantity = screen.getByRole("spinbutton", { name: "Số lượng trong kiện của SKU A" });
  fireEvent.change(quantity, { target: { value: "6" } });
  expect(saveButton().disabled).toBe(true);
  fireEvent.change(quantity, { target: { value: "3" } });
  fireEvent.click(saveButton());
  await screen.findByText("QA save rejected");
  expect(quantity.value).toBe("3");
  expect(screen.getByRole("checkbox", { name: "Chọn SKU A" }).checked).toBe(true);
  expect(request).toHaveBeenCalledTimes(1);
  expect(saveButton().disabled).toBe(false);
});

test("pending save cannot submit a duplicate request", async () => {
  const pending = deferred(); const submit = vi.fn().mockReturnValue(pending.promise);
  mountModal(submit); await loaded(); choose("A");
  fireEvent.click(saveButton()); fireEvent.click(saveButton());
  expect(submit).toHaveBeenCalledTimes(1);
  expect(saveButton().disabled).toBe(true);
  await act(async () => pending.resolve());
});

test("switching the keyed package resets draft selections and fetches the new package", async () => {
  const props = { canInspect: true, canVerify: true, canReadOrders: true, onCancel: vi.fn(), onVerificationSaved: vi.fn(), onSubmit: vi.fn() };
  const { rerender } = render(<ConfirmPackageItemsModal key={record.id} packageRecord={record} {...props} />);
  await loaded(); choose("A");
  const other = { ...record, id: "qa-2", trackingCode: "QA-OTHER" };
  rerender(<ConfirmPackageItemsModal key={other.id} packageRecord={other} {...props} />);
  await loaded();
  expect(screen.getByRole("checkbox", { name: "Chọn SKU A" }).checked).toBe(false);
  expect(request.mock.calls.at(-1)[0].variables.id).toBe("qa-2");
});
