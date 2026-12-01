import type { ReactNode } from "react";
import { Button, Col, Collapse, DatePicker, Empty, Input, Popover, Row, Select, Tag, Tooltip, Typography } from "antd";
import { AppstoreOutlined, InfoCircleOutlined, RightOutlined, ShoppingOutlined, TruckOutlined } from "@ant-design/icons";
import dayjs from "dayjs";
import type { OrderItem } from "../../../shared/types";
import type { TaobaoPurchase } from "./TaobaoPurchaseConfirmationModal";
import { canAddTracking, purchaseTrackingRemaining, type TrackingDraft } from "./trackingPurchaseLimit";
import { trackingQuotaCopy } from "./trackingQuotaCopy";

const { Text } = Typography;
type Props = {
  purchases: TaobaoPurchase[]; drafts: TrackingDraft[]; items: OrderItem[]; editable: boolean; loading: boolean;
  activeKey?: string; onActiveKey: (key?: string) => void; received: (id?: string) => boolean;
  onAdd: () => void; onRemove: (index: number) => void;
  onChange: (index: number, field: keyof Omit<TrackingDraft, "local_id" | "id">, value: string | string[] | null | undefined) => void;
  carrierOptions: Array<{ value: string; label: string }>;
  renderProduct: (item: OrderItem) => ReactNode;
};
const purchaseCopy = (purchase: TaobaoPurchase) => trackingQuotaCopy(
  purchase.domestic_tracking_quota?.tracking_count ?? 0,
  purchase.domestic_tracking_quota?.sku_count ?? 0,
  purchase.domestic_receipt_remaining === 0,
);
const platformName = (purchase: TaobaoPurchase) => purchase.platform === "1688" ? "1688" : "Taobao";

export function TrackingManagerWorkspace({ purchases, drafts, items, editable, loading, activeKey, onActiveKey, received, onAdd, onRemove, onChange, carrierOptions, renderProduct }: Props) {
  const confirmed = purchases.filter((purchase) => purchase.status === "confirmed");
  const addAllowed = editable && !loading && canAddTracking(confirmed, drafts);
  const activeTracking = drafts.find((draft) => draft.local_id === activeKey);
  const activePurchaseId = activeTracking?.taobao_purchase_order_ids?.length === 1 ? activeTracking.taobao_purchase_order_ids[0] : undefined;
  const allAtMaximum = confirmed.length > 0 && confirmed.every((purchase) =>
    (purchase.domestic_tracking_quota?.tracking_count ?? 0) >= (purchase.domestic_tracking_quota?.sku_count ?? 0));
  const addReason = loading ? "Đang tải đơn mua." : !editable ? "Đơn hàng chỉ xem." : !confirmed.length ? "Chưa có đơn mua đã xác nhận."
    : drafts.some((draft) => !draft.id && !draft.taobao_purchase_order_ids?.length) ? "Hoàn tất mã đang khai báo trước khi thêm mã khác."
    : allAtMaximum ? "Tất cả đơn mua đã đạt giới hạn mã vận đơn." : "Không còn đơn mua có thể khai thêm mã.";
  const productList = (products: OrderItem[]) => <div className="tracking-purchase-products">{products.map((item) =>
    <Popover key={item.id} content={renderProduct(item)} trigger={["hover", "focus", "click"]} placement="right">
      <button type="button" className="tracking-purchase-product" aria-label={`Xem chi tiết ${item.product_name}`}>
        <span className="tracking-product-cell__image">{item.product_image ? <img src={item.product_image} alt="" /> : <ShoppingOutlined />}</span>
        <span>{item.product_name}<small>{[item.size, item.color].filter(Boolean).join(" / ") || "—"} · SL {item.quantity}</small></span>
      </button>
    </Popover>)}</div>;
  return <div className="tracking-manager-modal__columns">
    <section className="tracking-manager-modal__panel">
      <header className="tracking-manager-modal__panel-header"><h3><AppstoreOutlined />1. Đơn mua đã xác nhận ({confirmed.length})</h3></header>
      <div className="tracking-manager-modal__panel-body tracking-purchase-summaries" aria-busy={loading}>
        {loading ? <Text type="secondary">Đang tải đơn mua…</Text> : confirmed.length ? confirmed.map((purchase) => {
          const copy = purchaseCopy(purchase);
          const limit = purchase.domestic_tracking_quota?.sku_count ?? 0;
          const title = `${purchase.external_order_code} · ${purchase.shop_name || "Chưa có tên shop"}`;
          const full = purchase.domestic_receipt_remaining === 0 || (purchase.domestic_tracking_quota?.remaining ?? 0) === 0;
          return <details key={purchase.id} className={`tracking-purchase-summary${String(purchase.id) === activePurchaseId ? " tracking-purchase-summary--selected" : ""}`}>
            <summary>
              <RightOutlined className="tracking-purchase-caret" />
              <div className="tracking-purchase-summary__copy">
                <Tooltip title={title}><strong>{title}</strong></Tooltip>
                <span>{platformName(purchase)} · {limit} SKU · Đã mua {purchase.items.reduce((sum, line) => sum + line.quantity, 0)} sản phẩm</span>
                <small>{copy.declared} · {copy.maximum}</small>
              </div>
              <Tag color={purchase.domestic_tracking_quota?.over_limit ? "orange" : full ? "green" : "gold"}>{copy.status}</Tag>
            </summary>
            {productList(purchase.items.map((line) => line.order_item).filter((item): item is OrderItem => Boolean(item)))}
          </details>;
        }) : <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có đơn mua đã xác nhận." />}
        <details className="tracking-purchase-summary tracking-purchase-summary--customer"><summary><RightOutlined className="tracking-purchase-caret" /><span>Xem sản phẩm khách đặt ({items.length})</span></summary>{productList(items)}</details>
      </div>
    </section>
    <section className="tracking-manager-modal__panel">
      <header className="tracking-manager-modal__panel-header"><h3><TruckOutlined />2. Danh sách mã vận đơn nội địa</h3>
        <Tooltip title={!addAllowed ? addReason : undefined}><span className="tracking-add-button"><Button type="primary" onClick={onAdd} disabled={!addAllowed}>+ Thêm mã vận đơn</Button></span></Tooltip>
      </header>
      <div className="tracking-manager-modal__panel-body">
        {!drafts.length ? <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có mã vận đơn nào." /> :
          <Collapse accordion activeKey={activeKey ?? []} onChange={(key) => onActiveKey(Array.isArray(key) ? key[0] : key)} className="tracking-manager-modal__tracking-accordion" items={drafts.map((tracking, index) => {
            const ambiguous = (tracking.taobao_purchase_order_ids?.length ?? 0) > 1;
            const selected = !ambiguous ? purchases.find((purchase) => String(purchase.id) === tracking.taobao_purchase_order_ids?.[0]) : undefined;
            const locked = received(tracking.id);
            const copy = selected ? purchaseCopy(selected) : null;
            const status = tracking.dirty && tracking.id ? "Chưa lưu thay đổi" : locked ? "Đã nhận kho" : tracking.id ? "Đã lưu" : "Chưa lưu";
            const metadata = [tracking.carrier, ambiguous ? "Nhiều đơn mua — cần rà soát" : selected?.external_order_code, selected?.shop_name].filter(Boolean).join(" · ");
            return { key: tracking.local_id,
              label: <div className="tracking-accordion-label"><strong title={tracking.tracking_number}>{tracking.tracking_number || "Thêm mã vận đơn mới"}</strong>
                <Tooltip title={metadata}><span className="tracking-accordion-label__metadata">{metadata}</span></Tooltip>
                <Tag color={tracking.dirty || !tracking.id ? "gold" : locked ? "green" : "blue"}>{status}</Tag></div>,
              children: <div className="tracking-manager-modal__tracking-card">
                {copy ? <section className="tracking-capacity" aria-label="Giới hạn khai báo">
                  <div className="tracking-capacity__title"><AppstoreOutlined /><strong>Giới hạn khai báo</strong></div>
                  <div className="tracking-capacity__content"><div className="tracking-capacity__values"><span>{copy.declared}</span><span>{copy.maximum}</span><Tag color={copy.status.startsWith("Có thể") ? "green" : "default"}>{copy.status}</Tag></div>
                    <small><InfoCircleOutlined /> {copy.note}</small></div>
                </section> : <p className="tracking-limit-note">Chọn đơn mua để xem giới hạn khai báo.</p>}
                <Row gutter={[14, 10]}>
                  <Col xs={24} sm={12}><label>Mã vận đơn <span>*</span></label><Input aria-label="Mã vận đơn" value={tracking.tracking_number} disabled={!editable || locked} onChange={(event) => onChange(index, "tracking_number", event.target.value.toUpperCase())} placeholder="Nhập mã vận đơn" /></Col>
                  <Col xs={24} sm={12}><label>Đơn vị vận chuyển <span>*</span></label><Select aria-label="Đơn vị vận chuyển" style={{width:"100%"}} value={tracking.carrier ?? undefined} placeholder="Chọn đơn vị vận chuyển" options={carrierOptions} disabled={!editable || locked} onChange={(value) => onChange(index,"carrier",value)} /></Col>
                  <Col xs={24} sm={12}><label>Đơn mua liên quan <span>*</span></label><Select aria-label="Đơn mua liên quan" showSearch optionFilterProp="label" style={{width:"100%"}} loading={loading}
                    value={tracking.taobao_purchase_order_ids?.length === 1 ? tracking.taobao_purchase_order_ids[0] : undefined} disabled={!editable || locked || loading}
                    placeholder="Chọn đơn mua Taobao/1688"
                    options={confirmed.map((purchase) => {
                      const disabled = String(purchase.id) !== tracking.taobao_purchase_order_ids?.[0] && purchaseTrackingRemaining(purchase,drafts,tracking.local_id) === 0;
                      const optionCopy = purchaseCopy(purchase);
                      return {value:String(purchase.id), disabled,
                        label:`${purchase.external_order_code} · ${purchase.shop_name || "Chưa có tên shop"} · ${platformName(purchase)}`,
                        detail:`${purchase.domestic_tracking_quota?.sku_count ?? 0} SKU · ${optionCopy.declared} · ${optionCopy.maximum} · ${optionCopy.status}`,
                        reason: disabled ? purchase.domestic_receipt_remaining === 0 ? "Đơn mua đã nhận đủ hàng." : "Đơn mua này đã đạt số mã vận đơn tối đa." : undefined,
                      };
                    })}
                    optionRender={(option) => <Tooltip title={option.data.reason}><div className="tracking-purchase-option"><strong>{option.data.label}</strong><small>{option.data.detail}</small></div></Tooltip>}
                    onChange={(value) => onChange(index,"taobao_purchase_order_ids",[value])} /></Col>
                  <Col xs={24} sm={12}><label>Ngày phát hàng</label><DatePicker aria-label="Ngày phát hàng" placeholder="Chọn ngày phát hàng" style={{width:"100%"}} format="DD/MM/YYYY" value={tracking.dispatched_at ? dayjs(tracking.dispatched_at) : null} disabled={!editable || locked} onChange={(value) => onChange(index,"dispatched_at",value ? value.startOf("day").format("YYYY-MM-DD HH:mm:ss") : null)} /></Col>
                  <Col xs={24} sm={12}><label>Shop / nền tảng</label><Input aria-label="Shop / nền tảng" readOnly disabled value={selected ? `${selected.shop_name || "Chưa có tên shop"} · ${platformName(selected)}` : ""} title={selected ? `${selected.shop_name} · ${platformName(selected)}` : undefined} /></Col>
                  <Col xs={24} sm={12}><label>Ghi chú</label><Input aria-label="Ghi chú vận đơn" value={tracking.note ?? ""} placeholder="Nhập ghi chú (không bắt buộc)" disabled={!editable} onChange={(event) => onChange(index,"note",event.target.value)} /></Col>
                  {(tracking.taobao_purchase_order_ids?.length ?? 0) > 1 && <Col span={24}><Text type="danger">Liên kết lịch sử có nhiều đơn mua. Cần xử lý có audit riêng.</Text></Col>}
                </Row>
                {editable && !locked && (!tracking.id || !tracking.taobao_purchase_order_ids?.length) && <Button className="tracking-remove-button" danger type="text" onClick={() => onRemove(index)}>Xóa mã này</Button>}
              </div> };
          })} />}
      </div>
    </section>
  </div>;
}
