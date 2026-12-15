import { type EditLine, type EditorMeta, payload } from '../orders/orderEditDraft';
import type { ExternalOrderDraftItem } from './externalOrderDraft';
export const toEditLines=(items:ExternalOrderDraftItem[]):EditLine[]=>items.map((item,index)=>({
 key:String(item.source_item_id || `manual-${index}`),product_name:item.product_name,product_link:item.product_link,product_image:item.product_image,
 price_cny:item.price_cny ?? Number.NaN,quantity:item.quantity,note:item.note || '',seller:item.seller,shop_id:item.shop_id,shop_name:item.shop_name,color:item.color,size:item.size,
 editor:item.editor || {sku_id:item.selected_sku_id,attributes:item.selected_attributes,reference_price:item.price_cny},
}));
export function fromEditLines(lines:EditLine[],previous:ExternalOrderDraftItem[]):ExternalOrderDraftItem[]{return lines.map(line=>{
 const origin=previous.find(item=>String(item.source_item_id)===line.key);
 return {...origin,...payload(line),source_item_id:origin?.source_item_id,product_name:line.product_name,product_link:line.product_link || '',product_image:line.product_image || undefined,
 price_cny:Number.isFinite(line.price_cny)?line.price_cny:null,quantity:line.quantity,note:line.note || undefined,seller:line.seller || undefined,shop_id:line.shop_id || undefined,shop_name:line.shop_name || undefined,size:line.size || undefined,color:line.color || undefined,selected_sku_id:line.editor.sku_id,selected_attributes:line.editor.attributes,editor:line.editor as EditorMeta};
});}
