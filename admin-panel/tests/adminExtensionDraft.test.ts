import { beforeEach, expect, it } from 'vitest';
import { addExternalOrderDraft, loadExternalOrderDrafts, parseExternalOrderDraft, type ExternalOrderDraft } from '../src/pages/external-orders/externalOrderDraft';
beforeEach(()=>localStorage.clear());
it('retains source SKU/shop/price provenance and nullable price through Admin draft storage',()=>{
  const draft: ExternalOrderDraft={draft_id:'ADMIN-QA',customer_id:'qa',created_at:new Date().toISOString(),items:[{source_item_id:'sku-a',product_name:'商品',product_link:'https://item.taobao.com/item.htm?id=123&skuId=a',quantity:2,price_cny:null,selected_sku_id:'a',shop_id:'shop-1',shop_name:'店铺',shop_source:{shop_id:'shop-1',shop_url:'https://shop123.taobao.com/'},price_context:{source:'sku_current_price'},variant:'颜色: 红色'}]};
  const parsed=parseExternalOrderDraft(JSON.stringify(draft));expect(parsed?.items[0].price_cny).toBeNull();addExternalOrderDraft(parsed!);
  expect(loadExternalOrderDrafts()[0].items[0]).toMatchObject(draft.items[0]);
  addExternalOrderDraft(draft);expect(loadExternalOrderDrafts()).toHaveLength(1);
  const next={...draft,draft_id:'ADMIN-QA-OTHER',items:[{...draft.items[0],source_item_id:'sku-b',selected_sku_id:'b'}]};
  addExternalOrderDraft(next);expect(loadExternalOrderDrafts()).toHaveLength(2);
});
