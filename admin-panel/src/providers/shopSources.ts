import type { OrderItem } from "../shared/types";
import { BACKEND_API_URL, getGraphqlAuthHeaders } from "./graphqlClient";
import { extractProductWithExtension } from "../../../customer-web/src/services/customerExtension.js";

export async function loadShopSources(orderId: string, items: OrderItem[], options: { refresh?: boolean; extension?: boolean; signal?: AbortSignal } = {}): Promise<Array<Partial<OrderItem> & { id: string }>> {
  const extension_sources=[];
  if (options.extension) {
    for (const item of items.slice(0,2)) {
      if (!item.product_link) continue;
      const response=await extractProductWithExtension(item.product_link,{signal:options.signal});
      if (!response.product?.shop_source) throw new Error(response.status === "needs_user_action" ? "Nguồn yêu cầu đăng nhập hoặc CAPTCHA. Hãy xử lý trên trang sản phẩm rồi thử lại." : "Chưa kết nối Customer Extension trên Admin hoặc nguồn chưa trả dữ liệu shop.");
      extension_sources.push({item_id:item.id,shop_source:response.product.shop_source});
    }
  }
  const response=await fetch(`${BACKEND_API_URL}/api/orders/${orderId}/china-purchases/shop-sources`,{
    method:"POST",signal:options.signal,headers:{...getGraphqlAuthHeaders(),Accept:"application/json","Content-Type":"application/json"},
    body:JSON.stringify({item_ids:items.map((item)=>item.id),refresh:Boolean(options.refresh),...(extension_sources.length?{extension_sources}:{})}),
  });
  const body=await response.json();
  if(!response.ok)throw new Error(body.message||"Chưa lấy được thông tin shop từ nguồn sản phẩm.");
  return body.items;
}
