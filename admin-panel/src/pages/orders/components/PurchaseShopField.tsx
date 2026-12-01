import { Button, Select, Tag, Tooltip, Typography } from "antd";
import { CheckCircleOutlined } from "@ant-design/icons";
import type { OrderItem } from "../../../shared/types";
import type { TaobaoPurchase } from "./TaobaoPurchaseConfirmationModal";
import { cleanShopName, itemPlatform, purchaseShopError, shopItemName } from "./taobaoPurchaseShop";

const { Text } = Typography;
type Props = { purchase: TaobaoPurchase; sources: OrderItem[]; editable: boolean; error?: string; syncing: boolean; syncError?: string;
  options: Array<{value: string; label: string}>; onSelect: (value?: string) => void; onRetry: () => void; onExtension: () => void };

export function PurchaseShopField({purchase,sources,editable,error,syncing,syncError,options,onSelect,onRetry,onExtension}:Props) {
  const valid=sources.length>0&&!purchaseShopError(purchase,sources);
  const name=purchase.shop_name?cleanShopName(purchase.shop_name):sources[0]?shopItemName(sources[0]):"Chưa có tên shop";
  const platform=purchase.platform||(sources[0]&&itemPlatform(sources[0]));
  const proposed=sources.some((item)=>item.shop_sync_status==="approval_required");
  return <div className="purchase-shop-field"><Text>Shop mua hàng</Text>
    {sources.length?<div className="purchase-shop-field__summary"><div className="purchase-shop-field__name"><Tooltip title={name}><Text strong ellipsis>{name}</Text></Tooltip><Text type="secondary">{platform==="1688"?"1688":platform==="taobao"?"Taobao":"Chưa rõ nền tảng"}</Text></div>
      {!error&&<div className="purchase-shop-field__status">{valid?<Tag color="success" icon={<CheckCircleOutlined/>}>Đã nhận diện</Tag>:<Text type="secondary">{syncing?"Đang lấy thông tin shop…":syncError||(proposed?"Đã tìm được nguồn shop, chờ duyệt bổ sung.":"Chưa lấy được thông tin shop từ nguồn sản phẩm.")}</Text>}</div>}
      {!valid&&!syncing&&editable&&<div className="purchase-shop-field__actions"><Button size="small" type="link" onClick={onRetry}>Đồng bộ lại</Button><Button size="small" type="link" onClick={onExtension}>Qua Extension</Button></div>}
    </div>:<Select disabled aria-label="Shop tự nhận diện" style={{width:"100%"}} value={purchase.shop_id?`${purchase.platform}:${purchase.shop_id}`:undefined} options={options} onChange={onSelect} placeholder="Shop tự điền khi chọn sản phẩm"/>}
    {error&&<Text type="danger" role="alert" className="taobao-field-error">{error}</Text>}
  </div>;
}
