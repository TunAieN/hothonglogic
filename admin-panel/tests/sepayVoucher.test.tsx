import { afterEach, beforeEach, expect, test, vi } from "vitest";
import { act, cleanup, fireEvent, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router";
import { render } from "./renderWithQuery";
import { PaymentVoucherShow, SepayAutomationCard } from "../src/pages/payment-vouchers/show";
const mocks = vi.hoisted(() => ({ fetch: vi.fn() }));
vi.mock("../src/pages/payment-vouchers/api", () => ({ fetchPaymentVoucher: mocks.fetch, getPaymentErrorMessage: String, confirmPaymentTransaction: vi.fn(), cancelPaymentVoucher: vi.fn() }));
vi.mock("../src/pages/payment-vouchers/PaymentCollectionPanel", () => ({ PaymentCollectionPanel: () => null }));
vi.mock("react-router", () => ({ MemoryRouter: ({ children }) => children, Link: ({ to, children, ...props }) => <a href={to} {...props}>{children}</a>, useParams: () => ({ id: "qa" }), useNavigate: () => vi.fn() }));
const voucher = { id: "qa", voucher_code: "QA-518539", voucher_type: "shipping", status: "waiting_payment", total_amount: 518539, paid_amount: 0, remaining_amount: 518539,
  customer: { id: "qa", name: "QA Customer" }, transactions: [], packages: [], items: [],
  paymentAutomation: { enabled: true, manual_bank_blocked: true,
    intent: { reference: "VT1234567890ABCDEF12345678", amount_vnd: 518539, status: "pending", display_status: "pending", bank_name: "QA Bank", account_number: "QA00001" } } };
beforeEach(() => {
  Object.defineProperty(window, "matchMedia", { writable: true, value: vi.fn().mockImplementation(() => ({ matches: false, addListener() {}, removeListener() {}, addEventListener() {}, removeEventListener() {} })) });
  globalThis.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
  mocks.fetch.mockReset();
});
afterEach(() => { cleanup(); vi.useRealTimers(); });
test("shows the live reference and bank instead of suggesting legacy transfer content", () => {
  const refresh = vi.fn(); render(<MemoryRouter><SepayAutomationCard voucher={{ ...voucher, transfer_content: "TT QA-518539" }} onRefresh={refresh} /></MemoryRouter>);
  expect(screen.getByText("VT1234567890ABCDEF12345678")).toBeTruthy();
  expect(screen.getByText(/QA Bank · QA00001/)).toBeTruthy();
  expect(screen.queryByText("TT QA-518539")).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "Làm mới trạng thái" })); expect(refresh).toHaveBeenCalledOnce();
});
test("shows reconciliation details and never claims automatic confirmation", () => {
  render(<MemoryRouter><SepayAutomationCard voucher={{ ...voucher, paymentAutomation: { ...voucher.paymentAutomation,
    latest_event: { provider_transaction_id: "qa-event", status: "reconciliation_needed", reconciliation_reason: "amount_mismatch", amount_vnd: 518538 } } }} onRefresh={vi.fn()} /></MemoryRouter>);
  expect(screen.getByText("Cần đối soát")).toBeTruthy();
  expect(screen.getByRole("link", { name: /Xem chi tiết đối soát/ }).getAttribute("href")).toBe("/sepay-reconciliation?reference=qa-event");
  expect(screen.getByText("Chưa xác nhận qua SePay")).toBeTruthy();
});
test("refreshes the whole voucher including header and history after backend confirms payment", async () => {
  mocks.fetch.mockResolvedValueOnce(voucher).mockResolvedValue({ ...voucher, status: "paid", paid_amount: 518539, remaining_amount: 0,
    transactions: [{ id: "txn", transaction_code: "GD-QA-ONE", amount: 518539, status: "confirmed", payment_method: "bank_transfer", confirmation_source: "sepay_auto" }] });
  render(<MemoryRouter><PaymentVoucherShow /></MemoryRouter>);
  await screen.findByText("Chờ khách chuyển khoản");
  fireEvent.click(screen.getByRole("button", { name: "Làm mới trạng thái" }));
  await screen.findByText("GD-QA-ONE");
  await waitFor(() => expect(screen.getAllByText("Đã thanh toán").length).toBeGreaterThan(0));
  expect(screen.getAllByText("SePay tự động").length).toBeGreaterThan(0);
});

test("polls the entire voucher every ten seconds and stops when paid", async () => {
  vi.useFakeTimers();
  mocks.fetch.mockResolvedValueOnce(voucher).mockResolvedValue({ ...voucher, status: "paid", paid_amount: 518539, remaining_amount: 0 });
  render(<MemoryRouter><PaymentVoucherShow /></MemoryRouter>);
  await act(async () => {});
  expect(mocks.fetch).toHaveBeenCalledTimes(1);
  await act(() => vi.advanceTimersByTimeAsync(10000));
  expect(mocks.fetch).toHaveBeenCalledTimes(2);
  expect(screen.getAllByText("Đã thanh toán").length).toBeGreaterThan(0);
  await act(() => vi.advanceTimersByTimeAsync(30000));
  expect(mocks.fetch).toHaveBeenCalledTimes(2);
});
