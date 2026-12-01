import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  Alert, Button, Card, Col, Collapse, ConfigProvider, DatePicker, Input,
  Modal, Progress, Row, Select, Space, Tag, Tooltip, Typography,
} from "antd";
import { CloseOutlined, DeleteOutlined, PlusOutlined, ShoppingCartOutlined } from "@ant-design/icons";
import dayjs from "dayjs";
import { useGetIdentity } from "@refinedev/core";
import type { Order, OrderItem, User } from "../../../shared/types";
import { hasPermission } from "../../../shared/auth/permissions";
import { feeInput, purchaseDraftCost, purchaseDraftTotals, purchaseShippingChange, type DraftEvidence, type DraftShipping, type ShippingStatus } from "./taobaoPurchaseDraft";
import "./taobao-purchase-confirmation-modal.css";
import { ChinaPurchaseEvidencePanel, type ChinaPurchaseCostSummary } from "./ChinaPurchaseEvidencePanel";
import { ChinaPurchaseDraftCosts } from "./ChinaPurchaseDraftCosts";
import { PurchaseShopField } from "./PurchaseShopField";
import { loadShopSources } from "../../../providers/shopSources";
import { PurchaseProductPicker, PurchaseProductThumb } from "./PurchaseProductPicker";
import { productVariant as itemSku } from "./purchaseProductSelection";
import { initializePurchaseCards, itemPlatform, itemShopId, purchaseItemSelectionError, syncPurchaseSourceShop, validatePurchaseFields, shopGroupKey, shopItemName, purchaseSourceSummary, type PurchaseFieldErrors, type PendingPurchaseCards } from "./taobaoPurchaseShop";

const { Text, Title } = Typography;

export type TaobaoPurchaseLine = { id?: string; order_item_id: string; quantity: number; order_item?: OrderItem };
export type TaobaoPurchase = {
  id?: string;
  platform?: string;
  external_order_code: string;
  shop_id?: string | null;
  shop_name?: string | null;
  purchased_at?: string | null;
  note?: string | null;
  shop_exception_reason?: string | null;
  status?: string;
  domestic_receipt_remaining?: number | null;
  domestic_tracking_quota?: { sku_count: number; tracking_count: number; remaining: number; over_limit: boolean };
  trackings?: Array<{ id: string; tracking_number: string }>;
  items: TaobaoPurchaseLine[];
  china_shipping_status?: ShippingStatus | null;
  china_shipping_cny?: string | null;
  china_shipping_refund_cny?: string | null;
  china_shipping_version?: string | null;
  evidence_count?: number;
  draftKey?: string;
  shopSelectionSource?: "product" | "staff";
  platformSelectionSource?: "product" | "staff";
  draftShipping?: DraftShipping;
  draftImages?: DraftEvidence[];
};
export type TaobaoPurchaseProgress = { order_id: string; order_status: string; ordered_quantity: number; purchased_quantity: number; remaining_quantity: number; purchase_order_count: number; is_complete: boolean; china_purchase_shipping_available: boolean; china_purchase_upload_limit?: number | null; purchases: TaobaoPurchase[] };

type Props = {
  open: boolean;
  order: Order;
  progress: TaobaoPurchaseProgress | null;
  loading: boolean;
  onClose: () => void;
  onSubmit: (purchases: TaobaoPurchase[], confirm: boolean, requestId: string, confirmPurchaseCode?: string) => Promise<void>;
};

type ShopOption = { value: string; label: string; shopId: string; shopName: string; platform: string };

const newPurchase = (): TaobaoPurchase => ({ draftKey: crypto.randomUUID(), external_order_code: "", purchased_at: dayjs().format("YYYY-MM-DD HH:mm:ss"), items: [] });
const clonePurchases = (purchases: TaobaoPurchase[]) => purchases.map((purchase) => ({ ...purchase, items: purchase.items.map((line) => ({ ...line })) }));
const fingerprint = (purchases: TaobaoPurchase[]) => JSON.stringify(purchases.map((purchase) => ({
  id: purchase.id ?? null,
  platform: purchase.platform ?? "taobao",
  external_order_code: purchase.external_order_code,
  shop_id: purchase.shop_id ?? null,
  shop_name: purchase.shop_name ?? null,
  purchased_at: purchase.purchased_at ?? null,
  note: purchase.note ?? null,
  shop_exception_reason: purchase.shop_exception_reason ?? null,
  shipping: purchase.draftShipping,
  images: purchase.draftImages?.map(({ key, type }) => [key, type]),
  items: purchase.items.map((line) => ({ order_item_id: String(line.order_item_id), quantity: Number(line.quantity) }))
    .sort((a, b) => a.order_item_id.localeCompare(b.order_item_id)),
})));
const itemShopName = shopItemName;
const sumCny = (amounts: string[]) => (amounts.reduce((sum, value) => sum + Math.round(Number(value) * 100), 0) / 100).toFixed(2);

export function TaobaoPurchaseConfirmationModal({ open, order, progress, loading, onClose, onSubmit }: Props) {
  const { data: identity } = useGetIdentity<User>();
  const [sourceSyncing, setSourceSyncing] = useState(false);
  const [sourceSyncError, setSourceSyncError] = useState("");
  const sourceSyncRequest = useRef<AbortController | undefined>(undefined);
  const [verifiedSources, setVerifiedSources] = useState<Record<string, Partial<OrderItem>>>({});
  const sourceItems = useMemo(() => order.items.map((item) => ({ ...item, ...verifiedSources[String(item.id)] })), [order.items, verifiedSources]);
  const [purchases, setPurchases] = useState<TaobaoPurchase[]>([]);
  const [activeKeys, setActiveKeys] = useState<string[]>([]);
  const [submitting, setSubmitting] = useState(false);
  const [fieldErrors, setFieldErrors] = useState<Record<string, PurchaseFieldErrors>>({});
  const [pickerSession, setPickerSession] = useState<{ key: string; index: number; purchase: TaobaoPurchase; readOnly: boolean }>();
  const [pickerOpen, setPickerOpen] = useState(false);
  const [costs, setCosts] = useState<Record<string, ChinaPurchaseCostSummary>>({});
  const initialFingerprint = useRef("[]");
  const submitLock = useRef(false);
  const previousRequest = useRef<{ signature: string; id: string }>(undefined);
  const pendingDrafts = useRef<PendingPurchaseCards | undefined>(undefined);
  const initializedOrder = useRef<string | undefined>(undefined);

  useEffect(() => {
    if (!open) {
      initializedOrder.current = undefined;
      pendingDrafts.current = undefined;
      return;
    }
    if (loading || !progress || String(progress.order_id) !== String(order.id)) return;
    // Initialize once per opening, including StrictMode and API reloads. Only a
    // successful explicit submission may replace cards during the same session.
    if (initializedOrder.current === String(order.id) && !pendingDrafts.current) return;
    const initial = clonePurchases(progress.purchases);
    const restoring = Boolean(pendingDrafts.current);
    const drafts = initializePurchaseCards(initial, newPurchase, pendingDrafts.current);
    pendingDrafts.current = undefined;
    initializedOrder.current = String(order.id);
    setPurchases(drafts);
    const nextIndex = drafts.findIndex((purchase) => purchase.status !== "confirmed");
    setActiveKeys(nextIndex < 0 ? [] : [String(nextIndex)]);
    setCosts({});
    setVerifiedSources({});
    setSourceSyncError("");
    initialFingerprint.current = fingerprint(restoring ? initial : drafts);
    previousRequest.current = undefined;
    setFieldErrors({});
    setPickerOpen(false);
    setPickerSession(undefined);
    // Do not erase local edits on a parent rerender or a repeated progress response.
  }, [open, loading, progress, order.id]);

  const totals = useMemo(() => purchaseDraftTotals(sourceItems, purchases), [sourceItems, purchases]);
  const dirty = fingerprint(purchases) !== initialFingerprint.current;
  const editable = hasPermission(identity, "orders.update") && (progress?.order_status ?? order.status) === "purchasing";
  const shippingAvailable = progress?.china_purchase_shipping_available === true;
  const remainingUploadSlots = Math.max(0, (progress?.china_purchase_upload_limit ?? Infinity) -
    purchases.reduce((sum, purchase) => sum + (purchase.draftImages?.length ?? 0), 0));
  const itemsById = useMemo(() => new Map(sourceItems.map((item) => [String(item.id), item])), [sourceItems]);
  const draftCosts = purchases.map((purchase) => purchaseDraftCost(purchase, itemsById));
  const onCostSummary = useCallback((purchaseId: string, summary: ChinaPurchaseCostSummary) => {
    setCosts((current) => ({ ...current, [purchaseId]: summary }));
  }, []);
  const purchaseCosts = purchases.flatMap((purchase) => purchase.id && costs[purchase.id] ? [costs[purchase.id]] : []);
  const costSummaryReady = purchases.length > 0 && purchaseCosts.length === purchases.length && !dirty;
  const unknownFees = purchaseCosts.filter((cost) => cost.net_shipping_cny === null).length;

  const shopOptions = useMemo<ShopOption[]>(() => {
    const values = new Map<string, ShopOption>();
    sourceItems.forEach((item) => {
      const shopId = itemShopId(item);
      const platform = itemPlatform(item);
      if (!shopId || !platform) return;
      const shopName = itemShopName(item);
      const value = shopGroupKey(item);
      values.set(value, { value, label: `${platform === "1688" ? "1688" : "Taobao"} · ${shopName} · ${shopId}`, shopId, shopName, platform });
    });
    return [...values.values()];
  }, [sourceItems]);

  const syncShopSources = useCallback(async (items: OrderItem[], refresh = false, extension = false) => {
    if (!items.length) return;
    sourceSyncRequest.current?.abort();
    const request = new AbortController(); sourceSyncRequest.current = request;
    setSourceSyncing(true); setSourceSyncError("");
    try {
      const result = await loadShopSources(String(order.id), items, { refresh, extension, signal: request.signal });
      if (request.signal.aborted) return;
      const patch = Object.fromEntries(result.map((item) => [String(item.id),item]));
      setVerifiedSources((current) => ({...current,...patch}));
      const fresh = order.items.map((item) => ({...item,...patch[String(item.id)]}));
      setPurchases((current) => current.map((card) => syncPurchaseSourceShop(card,fresh)));
    } catch (error) {
      if (!request.signal.aborted) setSourceSyncError(error instanceof Error ? error.message : "Chưa lấy được thông tin shop từ nguồn sản phẩm.");
    } finally { if (!request.signal.aborted) setSourceSyncing(false); }
  }, [order.id,order.items]);

  useEffect(() => {
    if (open && !loading && editable) void syncShopSources(order.items);
    return () => { sourceSyncRequest.current?.abort(); };
  }, [open, loading, editable, order.items, syncShopSources]);

  const cardKey = (index: number) => String(purchases[index]?.id ?? purchases[index]?.draftKey ?? index);
  const clearErrors = (index: number) => {
    const key = cardKey(index);
    setFieldErrors((current) => ({ ...current, [key]: {} }));
  };
  const updatePurchase = (index: number, patch: Partial<TaobaoPurchase>) => {
    clearErrors(index);
    setPurchases((current) => current.map((purchase, currentIndex) => currentIndex === index ? { ...purchase, ...patch } : purchase));
  };

  const requestClose = () => {
    if (pickerOpen) return;
    if (!dirty || submitting) {
      if (!submitting) onClose();
      return;
    }
    Modal.confirm({
      title: "Bỏ các thay đổi chưa lưu?",
      content: "Thông tin đơn mua, phí và ảnh đã chọn chưa lưu sẽ bị bỏ.",
      okText: "Bỏ thay đổi",
      cancelText: "Tiếp tục chỉnh sửa",
      okButtonProps: { danger: true },
      onOk: onClose,
    });
  };

  const addPurchase = () => {
    if (!editable) return;
    setPurchases((current) => {
      const next = [...current, newPurchase()];
      setActiveKeys([String(next.length - 1)]);
      return next;
    });
  };

  const openProductPicker = (index: number, readOnly: boolean) => {
    if (submitting) return;
    setPickerSession({ key: crypto.randomUUID(), index, purchase: clonePurchases([purchases[index]])[0], readOnly });
    setPickerOpen(true);
  };

  const submit = async (purchaseIndex: number) => {
    if (submitLock.current || !progress || !editable) return;
    const target = purchases[purchaseIndex];
    const key = cardKey(purchaseIndex);
    const errors = validatePurchaseFields(target, purchases, sourceItems);
    if (shippingAvailable) {
      const fee = feeInput(target);
      if (fee.status === "confirmed" && purchaseDraftCost(target, itemsById).net === null) errors.shipping = "Nhập phí CNY dương, tối đa hai chữ số thập phân và không thấp hơn khoản đã hoàn.";
      if (purchaseShippingChange(target) && target.id && !fee.reason.trim()) errors.shipping = "Nhập lý do thay đổi phí nội địa.";
      if ((!target.id || target.china_shipping_status != null || purchaseShippingChange(target)) && !(target.evidence_count || target.draftImages?.length)) errors.evidence = "Chọn ít nhất một ảnh minh chứng cho đơn mua này.";
    }
    setFieldErrors((current) => ({ ...current, [key]: errors }));
    if (Object.keys(errors).length) return;
    const rows = [...clonePurchases(progress.purchases).filter((saved) => saved.id !== target.id), target];
    const signature = JSON.stringify([String(order.id), true, target.external_order_code.trim(), fingerprint(rows)]);
    if (previousRequest.current?.signature !== signature) previousRequest.current = { signature, id: crypto.randomUUID() };
    submitLock.current = true;
    setSubmitting(true);
    try {
      pendingDrafts.current = {
        cards: clonePurchases(purchases.filter((_, index) => index !== purchaseIndex)),
        removedIds: progress.purchases.filter((saved) => !purchases.some((local) => local.id === saved.id)).map((saved) => String(saved.id)),
      };
      await onSubmit(rows, true, previousRequest.current.id, target.external_order_code.trim());
    } catch (error) {
      pendingDrafts.current = undefined;
      setFieldErrors((current) => ({ ...current, [key]: { server: error instanceof Error ? error.message : "Không thể ghi nhận đơn mua." } }));
    } finally {
      submitLock.current = false;
      setSubmitting(false);
    }
  };

  const confirmedQuantity = progress?.purchased_quantity ?? 0;
  const statItems = [["Tổng SKU", sourceItems.length], ["Khách đặt", totals.ordered], ["Đã mua", confirmedQuantity], ["Còn thiếu", Math.max(0, totals.ordered - confirmedQuantity)], ["Đơn Taobao/1688", progress?.purchase_order_count ?? 0]] as const;

  const confirmedByItem = new Map<string, number>();
  for (const purchase of progress?.purchases ?? []) {
    if (purchase.status !== "confirmed") continue;
    for (const line of purchase.items) confirmedByItem.set(String(line.order_item_id), (confirmedByItem.get(String(line.order_item_id)) ?? 0) + line.quantity);
  }
  const showError = (message?: string) => message ? <Text type="danger" role="alert" className="taobao-field-error">{message}</Text> : null;

  return (
    <>
    <Modal open={open} onCancel={requestClose} width={1180} centered destroyOnHidden title={null} footer={null} closable={false} keyboard={!pickerOpen} mask={{ closable: false }} zIndex={1000} className="taobao-purchase-modal" styles={{ body: { padding: 0 } }}>
      <div className="taobao-purchase-shell">
        <header className="taobao-purchase-header">
          <div className="taobao-purchase-heading"><span className="taobao-purchase-heading__icon"><ShoppingCartOutlined /></span><div><Title level={3}>Ghi nhận mua hàng Taobao / 1688</Title><Text className="taobao-purchase-header__subtitle">Đơn VietTrung {order.order_code} · {order.customer?.name ?? "-"}</Text></div></div>
          <Button className="taobao-purchase-close" type="text" icon={<CloseOutlined />} aria-label="Đóng ghi nhận mua hàng" disabled={pickerOpen || submitting} onClick={requestClose} />
        </header>
        <main className={`taobao-purchase-body${pickerOpen ? " is-picker-open" : ""}`}>
          <ConfigProvider componentDisabled={submitting}>
            <Row gutter={[10, 10]} className="taobao-purchase-stats">
              {statItems.map(([label, value]) => <Col xs={12} sm={8} md={label === "Đơn Taobao/1688" ? 8 : 4} key={label}><Card size="small" className="taobao-purchase-stat"><Text type="secondary">{label}</Text><Title level={3} style={{ margin: 0, color: label === "Còn thiếu" && Number(value) > 0 ? "#b66b19" : label === "Đã mua" && Number(value) > 0 ? "#28825c" : "#102B50" }}>{value}</Title></Card></Col>)}
            </Row>
            <Progress size="small" style={{ marginTop: 10 }} percent={totals.ordered ? Math.min(100, Math.round(confirmedQuantity / totals.ordered * 100)) : 0} strokeColor="#1755AD" />
            {!loading && !progress && <Alert type="error" showIcon message="Không tải được đơn mua đã lưu. Hãy đóng và mở lại cửa sổ." />}
            {shippingAvailable && purchases.length > 0 && <Card size="small" title="Tổng chi phí mua hàng" style={{ margin: "10px 0 14px" }}>
              {editable ? <Space wrap>
                <Text>Tiền hàng {(draftCosts.reduce((sum, cost) => sum + cost.goods, 0) / 100).toFixed(2)} CNY</Text>
                {draftCosts.some((cost) => cost.net === null) ? <Text type="secondary">Phí nội địa: chưa xác định</Text> : <Text strong>Tổng {(draftCosts.reduce((sum, cost) => sum + cost.goods + (cost.net ?? 0), 0) / 100).toFixed(2)} CNY</Text>}
              </Space> : costSummaryReady ? <Space wrap>
                <Text>Tiền hàng {sumCny(purchaseCosts.map((cost) => cost.goods_cny))} CNY</Text>
                <Text>Phí sau hoàn {sumCny(purchaseCosts.flatMap((cost) => cost.net_shipping_cny === null ? [] : [cost.net_shipping_cny]))} CNY</Text>
                {unknownFees ? <Text type="secondary">{unknownFees} đơn chưa xác định phí</Text> : <Text strong>Tổng {sumCny(purchaseCosts.map((cost) => cost.purchase_total_cny ?? "0"))} CNY</Text>}
              </Space> : <Text type="secondary">Đang tải chi phí đã ghi nhận…</Text>}
            </Card>}
            {loading ? <Card loading /> : purchases.map((purchase, purchaseIndex) => {
              const key = cardKey(purchaseIndex);
              const errors = fieldErrors[key] ?? {};
              const locked = purchase.status === "confirmed" || Boolean(purchase.trackings?.length);
              const quantity = purchase.items.reduce((sum, line) => sum + line.quantity, 0);
              const sourceSummary = purchaseSourceSummary(purchase, sourceItems);
              const title = `Đơn mua ${purchaseIndex + 1}${purchase.shop_name ? ` — ${purchase.shop_name}` : sourceSummary.suggestion ? ` — Shop nguồn: ${sourceSummary.suggestion}` : ""}`;
              const selectShop = (value?: string) => {
                const option = shopOptions.find((shop) => shop.value === value);
                const patch: Partial<TaobaoPurchase> = { shopSelectionSource: "staff", platformSelectionSource: "staff", shop_id: option?.shopId ?? null, shop_name: option?.shopName ?? null, platform: option?.platform ?? purchase.platform };
                const changed = { ...purchase, ...patch };
                const reason = sourceItems.filter((item) => purchase.items.some((line) => String(line.order_item_id) === String(item.id))).map((item) => purchaseItemSelectionError(changed, item, sourceItems)).find(Boolean);
                if (reason) { setFieldErrors((current) => ({ ...current, [key]: { shop: reason } })); return; }
                updatePurchase(purchaseIndex, patch);
              };
              return <Collapse key={purchase.id ?? purchase.draftKey} className="taobao-purchase-card" activeKey={activeKeys.includes(String(purchaseIndex)) ? [String(purchaseIndex)] : []} onChange={(keys) => setActiveKeys(Array.isArray(keys) && keys.length > 0 ? [String(purchaseIndex)] : [])} items={[{
                key: String(purchaseIndex),
                label: <div className="taobao-purchase-card-title"><span className="taobao-purchase-card-title__number">{purchaseIndex + 1}</span><Tooltip title={title}><Text strong className="taobao-purchase-card-title__shop">{title}</Text></Tooltip><Tag>{purchase.items.length} SKU · {quantity} sản phẩm</Tag><Tag color={purchase.status === "confirmed" ? "success" : "default"}>{purchase.status === "confirmed" ? "Đã xác nhận" : "Chưa xác nhận"}</Tag></div>,
                extra: editable && !locked ? <Tooltip title="Xóa card chưa xác nhận"><Button aria-label={`Xóa đơn mua ${purchaseIndex + 1}`} danger type="text" icon={<DeleteOutlined />} onClick={(event) => { event.stopPropagation(); Modal.confirm({ title: "Xóa đơn mua này?", content: purchase.id ? "Dữ liệu đã ghi nhận được backend bảo vệ; không tự xóa chứng từ hoặc liên kết đã phát sinh." : "Thông tin chưa gửi của card này sẽ được bỏ.", onOk: () => setPurchases((current) => current.filter((_, index) => index !== purchaseIndex)) }); }} /></Tooltip> : null,
                children: <Space orientation="vertical" size={14} style={{ width: "100%" }}>
                  {!editable ? <>
                    <Text>{purchase.external_order_code} · {purchase.platform === "1688" ? "1688" : "Taobao"} · {purchase.purchased_at || "Chưa rõ ngày mua"}</Text>
                  </> : <ConfigProvider componentDisabled={locked || submitting}>
                    <Row gutter={[12, 12]}>
                      <Col xs={24} md={12} lg={6}><Text>Nền tảng</Text><Select aria-label={`Nền tảng đơn mua ${purchaseIndex + 1}`} style={{ width: "100%" }} status={errors.platform ? "error" : undefined} value={purchase.platform} onChange={(platform) => {
                        const reason = purchase.items.map((line) => itemsById.get(String(line.order_item_id))).find((item) => item && itemPlatform(item) && itemPlatform(item) !== platform);
                        if (reason) { setFieldErrors((current) => ({ ...current, [key]: { platform: "Sản phẩm đã chọn thuộc nền tảng khác." } })); return; }
                        updatePurchase(purchaseIndex, { platform, platformSelectionSource: "staff" });
                      }} options={[{ value: "taobao", label: "Taobao" }, { value: "1688", label: "1688" }]} />{showError(errors.platform)}</Col>
                      <Col xs={24} md={12} lg={6}><Text>Mã đơn Taobao/1688 *</Text><Input aria-label={`Mã đơn mua ${purchaseIndex + 1}`} status={errors.code ? "error" : undefined} value={purchase.external_order_code} maxLength={191} onChange={(event) => updatePurchase(purchaseIndex, { external_order_code: event.target.value })} placeholder="Nhập mã đơn mua" />{showError(errors.code)}</Col>
                      <Col xs={24} md={12} lg={6}><PurchaseShopField purchase={purchase} sources={sourceSummary.sources} editable={editable && !locked} error={errors.shop} options={shopOptions} onSelect={selectShop} syncing={sourceSyncing} syncError={sourceSyncError} onRetry={() => { clearErrors(purchaseIndex); void syncShopSources(sourceSummary.sources,true); }} onExtension={() => { clearErrors(purchaseIndex); void syncShopSources(sourceSummary.sources,true,true); }} /></Col>
                      <Col xs={24} md={12} lg={6}><Text>Thời điểm đặt mua *</Text><DatePicker aria-label={`Thời điểm đơn mua ${purchaseIndex + 1}`} showTime style={{ width: "100%" }} status={errors.purchasedAt ? "error" : undefined} value={purchase.purchased_at ? dayjs(purchase.purchased_at) : null} onChange={(value) => updatePurchase(purchaseIndex, { purchased_at: value?.format("YYYY-MM-DD HH:mm:ss") ?? null })} />{showError(errors.purchasedAt)}</Col>

                      <Col xs={24}><Text>Ghi chú</Text><Input aria-label={`Ghi chú đơn mua ${purchaseIndex + 1}`} value={purchase.note ?? ""} onChange={(event) => updatePurchase(purchaseIndex, { note: event.target.value })} placeholder="Không bắt buộc" /></Col>
                    </Row>
                    {!locked && purchase.items.length > 0 && sourceSummary.unverified.length === 0 && (purchase.shop_exception_reason != null ? <Card size="small" title="Xác minh shop thay thế">
                      <Space orientation="vertical" style={{ width: "100%" }}><Input aria-label="Mã shop thay thế thực tế" value={purchase.shop_id ?? ""} onChange={(event) => updatePurchase(purchaseIndex, { shop_id: event.target.value, shopSelectionSource: "staff" })} /><Input aria-label="Tên shop thay thế" value={purchase.shop_name ?? ""} onChange={(event) => updatePurchase(purchaseIndex, { shop_name: event.target.value })} /><Input.TextArea aria-label="Lý do mua tại shop thay thế" value={purchase.shop_exception_reason} onChange={(event) => updatePurchase(purchaseIndex, { shop_exception_reason: event.target.value })} /></Space>
                    </Card> : <Button type="link" onClick={() => updatePurchase(purchaseIndex, { shop_exception_reason: "" })}>Ghi nhận mua tại shop thay thế</Button>)}
                  </ConfigProvider>}
                  <section className="taobao-purchase-products-summary">
                    <div className="taobao-purchase-products-summary__heading"><div><Text strong>Sản phẩm trong đơn mua</Text><Text type="secondary">{purchase.items.length ? `${purchase.items.length} SKU · Tổng số lượng ${quantity}` : "Chưa chọn sản phẩm"}</Text></div><Button icon={<PlusOutlined />} onClick={() => openProductPicker(purchaseIndex, !editable || locked)}>{!editable || locked ? "Xem sản phẩm" : purchase.items.length ? "Chọn / chỉnh sửa sản phẩm" : "Chọn sản phẩm"}</Button></div>
                    {showError(errors.items)}
                    {purchase.items.length > 0 && <div className="taobao-purchase-selected-preview">{purchase.items.slice(0, 3).map((line) => {
                      const item = itemsById.get(String(line.order_item_id)) ?? line.order_item;
                      const name = item?.product_name ?? `Sản phẩm #${line.order_item_id}`;
                      return <div key={line.order_item_id}><PurchaseProductThumb src={item?.product_image} name={name} /><div><Tooltip title={name}><Text strong>{name}</Text></Tooltip><Text type="secondary">{item ? itemSku(item) : ""}</Text></div><Text strong>× {line.quantity}</Text></div>;
                    })}{purchase.items.length > 3 && <Text type="secondary" className="taobao-purchase-more-products">+ {purchase.items.length - 3} sản phẩm khác</Text>}</div>}
                  </section>
                  {shippingAvailable && editable && <section className="taobao-purchase-costs"><ChinaPurchaseDraftCosts value={feeInput(purchase)} saved={Boolean(purchase.id)} requireReason={Boolean(purchase.id && purchaseShippingChange(purchase))} goodsCents={draftCosts[purchaseIndex].goods} feeCents={draftCosts[purchaseIndex].net} files={purchase.draftImages ?? []} savedEvidenceCount={purchase.evidence_count ?? 0} remainingUploadSlots={remainingUploadSlots} disabled={submitting} onChange={(draftShipping) => updatePurchase(purchaseIndex, { draftShipping })} onFiles={(draftImages) => updatePurchase(purchaseIndex, { draftImages })} />{showError(errors.shipping)}{showError(errors.evidence)}</section>}
                  {shippingAvailable && !editable && purchase.id && <ChinaPurchaseEvidencePanel purchaseId={String(purchase.id)} onSummary={onCostSummary} />}
                  {shippingAvailable && editable && purchase.id && Boolean(purchase.evidence_count) && <ChinaPurchaseEvidencePanel key={`${purchase.id}-${purchase.evidence_count}`} purchaseId={String(purchase.id)} onSummary={onCostSummary} evidenceOnly />}
                  {showError(errors.server)}
                  {editable && !locked && <Button type="primary" loading={submitting} onClick={() => void submit(purchaseIndex)}>Xác nhận đơn mua này</Button>}
                </Space>,
              }]} />;
            })}
            {!loading && editable && <Button className="taobao-add-purchase" block type="dashed" icon={<PlusOutlined />} onClick={addPurchase}>Thêm đơn mua</Button>}
          </ConfigProvider>
        </main>
        <footer className="taobao-purchase-footer"><Button disabled={pickerOpen || submitting} onClick={requestClose}>Đóng</Button></footer>
      </div>
    </Modal>
    {pickerSession && <PurchaseProductPicker key={pickerSession.key} open={pickerOpen} purchase={pickerSession.purchase} cards={purchases} cardIndex={pickerSession.index} items={sourceItems} confirmedByItem={confirmedByItem} readOnly={pickerSession.readOnly}
      onCancel={() => setPickerOpen(false)} afterClose={() => setPickerSession((current) => current?.key === pickerSession.key ? undefined : current)}
      onApply={(selection) => {
        updatePurchase(pickerSession.index, { items: selection.items, shop_id: selection.shop_id, shop_name: selection.shop_name, platform: selection.platform, shopSelectionSource: selection.shopSelectionSource, platformSelectionSource: selection.platformSelectionSource });
        setPickerOpen(false);
      }} />}
    </>
  );
}
