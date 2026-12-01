import { useMemo, useState } from "react";
import { Button, Checkbox, Input, InputNumber, Modal, Pagination, Segmented, Select, Tooltip, Typography } from "antd";
import { CheckOutlined, CloseOutlined, InboxOutlined, SearchOutlined, ShoppingOutlined, ShoppingCartOutlined, UserOutlined, ProfileOutlined, AppstoreOutlined } from "@ant-design/icons";
import type { OrderItem } from "../../../shared/types";
import type { TaobaoPurchase } from "./TaobaoPurchaseConfirmationModal";
import { allocationOutsidePurchase, availableQuantity } from "./taobaoPurchaseDraft";
import { itemPlatform, itemShopId, shopItemName, purchaseItemSelectionError } from "./taobaoPurchaseShop";
import { clonePickerPurchase, filterPickerProducts, pickerPageSize, productSourceReference, productVariant, togglePickerProduct, validatePickerSelection, type PickerFilter } from "./purchaseProductSelection";
import "./purchase-product-picker.css";

const { Text } = Typography;

export function PurchaseProductThumb({ src, name }: { src?: string | null; name: string }) {
  const [failedSrc, setFailedSrc] = useState<string>();
  return <span className="purchase-product-thumb">{src && failedSrc !== src
    ? <img src={src} alt={name} onError={() => setFailedSrc(src)} />
    : <span role="img" aria-label="Chưa có ảnh sản phẩm"><InboxOutlined /></span>}</span>;
}

type Props = {
  open: boolean;
  purchase: TaobaoPurchase;
  cards: TaobaoPurchase[];
  cardIndex: number;
  items: OrderItem[];
  confirmedByItem: ReadonlyMap<string, number>;
  readOnly?: boolean;
  onCancel: () => void;
  afterClose: () => void;
  onApply: (selection: TaobaoPurchase) => void;
};

export function PurchaseProductPicker({ open, purchase, cards, cardIndex, items, confirmedByItem, readOnly = false, onCancel, afterClose, onApply }: Props) {
  const [selection, setSelection] = useState(() => clonePickerPurchase(purchase));
  const [query, setQuery] = useState("");
  const [filter, setFilter] = useState<PickerFilter>("all");
  const [platform, setPlatform] = useState("all");
  const [page, setPage] = useState(1);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [formError, setFormError] = useState("");
  const filtered = useMemo(() => filterPickerProducts(items, selection, cards, cardIndex, query, filter, platform), [items, selection, cards, cardIndex, query, filter, platform]);
  const currentPage = Math.min(page, Math.max(1, Math.ceil(filtered.length / pickerPageSize)));
  const visible = filtered.slice((currentPage - 1) * pickerPageSize, currentPage * pickerPageSize);
  const totalQuantity = selection.items.reduce((sum, line) => sum + line.quantity, 0);

  const toggle = (item: OrderItem, checked: boolean) => {
    const result = togglePickerProduct(selection, purchase, item, checked, items, cards, cardIndex);
    setErrors((current) => { const next = { ...current }; if (result.error) next[String(item.id)] = result.error; else delete next[String(item.id)]; return next; });
    if (!result.error) { setSelection(result.selection); setFormError(""); }
  };
  const changeQuantity = (item: OrderItem, quantity: number | null) => {
    const max = availableQuantity(item, cards, cardIndex);
    if (quantity === null || !Number.isInteger(quantity) || quantity < 1 || quantity > max) {
      setErrors((current) => ({ ...current, [String(item.id)]: `Số lượng mua phải từ 1 đến ${max}.` }));
      return;
    }
    setSelection((current) => ({ ...current, items: current.items.map((line) => String(line.order_item_id) === String(item.id) ? { ...line, quantity } : line) }));
    setErrors((current) => { const next = { ...current }; delete next[String(item.id)]; return next; });
  };
  const apply = () => {
    const invalid = validatePickerSelection(selection, items, cards, cardIndex);
    for (const line of selection.items) if (errors[String(line.order_item_id)]) invalid[String(line.order_item_id)] = errors[String(line.order_item_id)];
    setErrors(invalid);
    const firstId = Object.keys(invalid)[0];
    if (firstId) {
      const index = items.findIndex((item) => String(item.id) === firstId);
      setQuery(""); setFilter("all"); setPlatform("all");
      if (index >= 0) setPage(Math.floor(index / pickerPageSize) + 1);
      else setFormError(invalid[firstId]);
      return;
    }
    onApply(clonePickerPurchase(selection));
  };

  return <Modal open={open} onCancel={onCancel} afterClose={afterClose} footer={null} title={null} closable={false} keyboard mask={{ closable: false }} focusable={{ focusTriggerAfterClose: true }} width={1080} centered zIndex={1100} className="purchase-product-picker" styles={{ body: { padding: 0 } }}>
    <div className="purchase-picker-shell">
      <header className="purchase-picker-header">
        <div className="purchase-picker-heading"><span className="purchase-picker-heading__icon"><ShoppingOutlined /></span><div><h2>Chọn sản phẩm cho đơn mua {cardIndex + 1}</h2><p>Tìm kiếm và lựa chọn sản phẩm để thêm vào đơn mua.</p></div></div>
        <Button className="purchase-picker-close" type="text" icon={<CloseOutlined />} aria-label="Đóng chọn sản phẩm" onClick={onCancel} />
      </header>
      <div className="purchase-picker-toolbar">
        <Input prefix={<SearchOutlined />} allowClear aria-label="Tìm sản phẩm trong picker" placeholder="Tìm theo tên sản phẩm, SKU hoặc shop..." value={query} onChange={(event) => { setQuery(event.target.value); setPage(1); }} />
        <div className="purchase-picker-filters"><Segmented aria-label="Lọc khả dụng" value={filter} onChange={(value) => { setFilter(value as PickerFilter); setPage(1); }} options={[{ value: "all", label: "Tất cả" }, { value: "available", label: "Có thể chọn" }, { value: "exhausted", label: "Đã mua đủ" }]} /><Select aria-label="Lọc nền tảng" value={platform} onChange={(value) => { setPlatform(value); setPage(1); }} options={[{ value: "all", label: "Tất cả nền tảng" }, { value: "taobao", label: "Taobao" }, { value: "1688", label: "1688" }]} /><Text className="purchase-picker-selected-count">Đã chọn: {selection.items.length} sản phẩm</Text></div>
      </div>
      <div className="purchase-picker-list" role="region" aria-label="Danh sách sản phẩm có thể lựa chọn">
        {visible.length === 0 ? <div className="purchase-picker-no-results"><InboxOutlined /><Text type="secondary">Không có sản phẩm khớp bộ lọc.</Text></div> : visible.map((item) => {
          const id = String(item.id);
          const line = selection.items.find((entry) => String(entry.order_item_id) === id);
          const max = availableQuantity(item, cards, cardIndex);
          const itemSource = itemPlatform(item);
          const reference = productSourceReference(item);
          const unavailableReason = max === 0 ? "Đã phân bổ hết số lượng" : !line ? purchaseItemSelectionError(selection, item, items) : null;
          return <article key={id} className={`purchase-picker-product${line ? " is-selected" : ""}${max === 0 ? " is-exhausted" : ""}`}>
            <Checkbox aria-label={`Chọn ${item.product_name}`} checked={Boolean(line)} disabled={readOnly || (!line && Boolean(unavailableReason))} onChange={(event) => toggle(item, event.target.checked)} />
            <PurchaseProductThumb src={item.product_image} name={item.product_name} />
            <div className="purchase-picker-product__info"><Tooltip title={item.product_name}><span className="purchase-picker-product__name">{item.product_name}</span></Tooltip><Text type="secondary" className="purchase-picker-product__variant">{productVariant(item)} · {reference.sku ? `SKU ${reference.sku}` : `#${id}`}</Text><div className="purchase-picker-product__source"><span>{itemSource === "1688" ? "1688" : itemSource === "taobao" ? "Taobao" : "Chưa rõ nền tảng"}</span><Tooltip title={shopItemName(item)}><span>{shopItemName(item)}</span></Tooltip></div><Text type="secondary" className="purchase-picker-product__identity">{itemShopId(item) ? `ID shop: ${itemShopId(item)}` : "Chưa có định danh shop đã xác minh"}</Text>{errors[id] && <Text type="danger" role="alert" className="purchase-picker-product__error">{errors[id]}</Text>}</div>
            <dl className="purchase-picker-product__stats" aria-label={`Thống kê ${item.product_name}`}>
              <div><dt><UserOutlined aria-hidden />Khách đặt</dt><dd>{item.quantity}</dd></div>
              <div><dt><ShoppingCartOutlined aria-hidden />Đã mua</dt><dd>{confirmedByItem.get(id) ?? 0}</dd></div>
              <div><dt><ProfileOutlined aria-hidden />Đơn khác</dt><dd>{allocationOutsidePurchase(cards, cardIndex, id)}</dd></div>
              <div className="is-available"><dt><InboxOutlined aria-hidden />Còn phân bổ</dt><dd>{max}</dd></div>
            </dl>
            <label className="purchase-picker-product__quantity"><span>Số lượng mua</span><InputNumber aria-label={`Số lượng mua ${item.product_name}`} min={1} max={max} precision={0} disabled={readOnly || !line} status={line && errors[id] ? "error" : undefined} value={line?.quantity ?? 1} onChange={(value) => changeQuantity(item, value)} /><span className={`purchase-picker-availability${unavailableReason ? " is-unavailable" : ""}`}>{readOnly ? "Chỉ xem" : unavailableReason ?? "\u00a0"}</span></label>
          </article>;
        })}
      </div>
      <div className={`purchase-picker-pagination${filtered.length <= pickerPageSize ? " is-single-page" : ""}`}><Text type="secondary">{filtered.length} SKU phù hợp</Text><Pagination current={currentPage} pageSize={pickerPageSize} total={filtered.length} showSizeChanger={false} onChange={setPage} size="small" /></div>
      <footer className="purchase-picker-footer"><div className="purchase-picker-footer__summary"><span className="purchase-picker-footer__icon"><AppstoreOutlined /></span><div><Text strong>Đã chọn {selection.items.length} SKU</Text><Text type="secondary"> · Tổng số lượng {totalQuantity}</Text>{formError && <Text type="danger" role="alert">{formError}</Text>}</div></div><div className="purchase-picker-footer__actions"><Button onClick={onCancel}>{readOnly ? "Đóng" : "Hủy"}</Button>{!readOnly && <Button type="primary" icon={<CheckOutlined />} onClick={apply}>Xác nhận lựa chọn</Button>}</div></footer>
    </div>
  </Modal>;
}
