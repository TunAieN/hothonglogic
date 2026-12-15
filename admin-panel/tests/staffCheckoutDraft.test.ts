import {beforeEach,expect,test} from 'vitest';
import {toEditLines,fromEditLines} from '../src/pages/external-orders/staffCheckoutDraft';
import {addExternalOrderDraft,loadExternalOrderDrafts,updateExternalOrderDraft} from '../src/pages/external-orders/externalOrderDraft';
beforeEach(()=>localStorage.clear());
const item={source_item_id:'cart-a',product_name:'A',product_link:'https://item.taobao.com/item.htm?id=123&skuId=1',selected_sku_id:'1',quantity:4,price_cny:2};
test('editing SKU and quantity retains stable source row while manual additions have no cart claim',()=>{
 const lines=toEditLines([item]);lines[0].quantity=2;lines[0].editor.sku_id='2';
 const next=fromEditLines([...lines,{key:'manual',product_name:'New',product_link:'https://item.taobao.com/item.htm?id=456',quantity:1,price_cny:3,editor:{}}],[item]);
 expect(next[0]).toMatchObject({source_item_id:'cart-a',quantity:2,selected_sku_id:'2'});expect(next[1].source_item_id).toBeUndefined();
});
test('resent payload cannot replace a used or edited draft with the same ID',()=>{
 const draft={draft_id:'ADMIN-stable-id',items:[item]};addExternalOrderDraft(draft);updateExternalOrderDraft(draft.draft_id,{used:true,order_id:'123',order_note:'Retain'});addExternalOrderDraft(draft);
 expect(loadExternalOrderDrafts()).toHaveLength(1);expect(loadExternalOrderDrafts()[0]).toMatchObject({used:true,order_id:'123',order_note:'Retain'});
});
