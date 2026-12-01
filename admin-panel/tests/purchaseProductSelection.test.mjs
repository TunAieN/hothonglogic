import test from 'node:test';
import assert from 'node:assert/strict';
import { clonePickerPurchase, filterPickerProducts, togglePickerProduct, validatePickerSelection, pickerPageSize, productSourceReference, productVariant } from '../src/pages/orders/components/purchaseProductSelection.ts';
const product=(id,shop_id='A')=>({id:String(id),product_name:`Giấy đóng gói 中文 SKU ${id}`,shop_id,shop_name:'Cửa hàng giấy',quantity:3,product_link:`https://item.taobao.com/item.htm?id=${id}`,color:`Blue ${id}`});
const empty=()=>({platform:'taobao',shop_id:null,items:[]});
test('source metadata is not shown as a SKU variant',()=>{
 const item={...product(1),color:null,note:'Shop URL nguồn: https://shop229132718.taobao.com/category.htm?topIds=1000990203581\nPhân loại: 商品规格: 超级补贴：2包\nSKU nguồn: 5990439272889'};
 assert.equal(productVariant(item),'商品规格: 超级补贴：2包');
 assert.equal(productVariant({...item,note:'Shop URL nguồn: https://shop229132718.taobao.com/\nSKU nguồn: 5990439272889'}),'Chưa có phân loại');
 assert.equal(productVariant({...item,note:'Ghi chú cũ'}),'Ghi chú cũ');
 assert.equal(productVariant({...item,color:'Blue'}),'Blue');
});
for(const size of [2,10,20,50])test(`${size} SKU: pagination/search/filter preserve temporary selection`,()=>{
 const items=Array.from({length:size},(_,i)=>product(i+1)); const original=empty(); const cards=[original];
 let selected=togglePickerProduct(clonePickerPurchase(original),original,items[0],true,items,cards,0).selection;
 selected=togglePickerProduct(selected,original,items.at(-1),true,items,cards,0).selection;
 assert.equal(filterPickerProducts(items,selected,cards,0,'中文','all').length,size);
 assert.equal(filterPickerProducts(items,selected,cards,0,'giay dong goi','all').length,size);
 assert.equal(filterPickerProducts(items,selected,cards,0,'Blue '+size,'all').some(i=>i.id===String(size)),true);
 assert.equal(filterPickerProducts(items,selected,cards,0,'','available').length,size);
 assert.equal(filterPickerProducts(items,selected,cards,0,'','exhausted').length,0);
 assert.equal(filterPickerProducts(items,selected,cards,0,'','all').slice(0,pickerPageSize).length,Math.min(10,size));
 assert.equal(selected.items.length,2); assert.equal(original.items.length,0); assert.deepEqual(validatePickerSelection(selected,items,cards,0),{});
});
test('cancelled edits cannot mutate original card or another card',()=>{
 const original={...empty(),items:[{order_item_id:'1',quantity:1}]};const other={...empty(),items:[{order_item_id:'2',quantity:2}]};
 const temporary=clonePickerPurchase(original); temporary.items[0].quantity=3;temporary.items.push({order_item_id:'3',quantity:1});
 assert.equal(original.items[0].quantity,1);assert.equal(original.items.length,1);assert.equal(other.items[0].quantity,2);
});
test('known foreign shop and platform rejected, missing identity remains visible without inventing shop',()=>{
 const a=product(1),b=product(2,'B'),unknown=product(3,undefined);unknown.shop_id=null;
 const original=empty(),items=[a,b,unknown];let selection=togglePickerProduct(original,original,a,true,items,[original],0).selection;
 const rejected=togglePickerProduct(selection,original,b,true,items,[original],0);assert.match(rejected.error,/shop khác/);assert.equal(rejected.selection.items.length,1);
 assert.equal(filterPickerProducts(items,selection,[original],0,'','all').length,3);
 const pending=togglePickerProduct(original,original,unknown,true,items,[original],0).selection;assert.equal(pending.shop_id,null);
 const cross={...a,id:'4',product_link:'https://detail.1688.com/offer/4.html'};assert.ok(togglePickerProduct(selection,original,cross,true,[...items,cross],[original],0).error);
});
test('current card allocation excluded once; other cards and changed source checked again on apply',()=>{
 const item=product(1);const current={...empty(),shop_id:'A',items:[{order_item_id:'1',quantity:2}]};const other={...empty(),items:[{order_item_id:'1',quantity:1}]};
 assert.deepEqual(validatePickerSelection(current,[item],[current,other],0),{});
 assert.ok(validatePickerSelection({...current,items:[{order_item_id:'1',quantity:3}]},[item],[current,other],0)['1']);
 assert.ok(validatePickerSelection(current,[{...item,quantity:1}],[current,other],0)['1']);
 for(const quantity of [0,-1,1.5,4])assert.ok(validatePickerSelection({...current,items:[{order_item_id:'1',quantity}]},[item],[current],0)['1']);
 assert.ok(validatePickerSelection(current,[],[current],0)['1']);
});

test('first verified product fills platform/shop immediately and same-shop SKU preserves it',()=>{
 const original={external_order_code:'STAFF-CODE',purchased_at:'2026-12-01 18:00:00',items:[]}; const a=product(1),b=product(2);
 let selection=togglePickerProduct(original,original,a,true,[a,b],[original],0).selection;
 assert.equal(selection.shop_id,'A');assert.equal(selection.shop_name,'Cửa hàng giấy');assert.equal(selection.platform,'taobao');
 assert.equal(selection.shopSelectionSource,'product');assert.equal(selection.platformSelectionSource,'product');
 selection=togglePickerProduct(selection,original,b,true,[a,b],[original],0).selection;
 assert.equal(selection.items.length,2);assert.equal(selection.shop_id,'A');assert.equal(selection.external_order_code,'STAFF-CODE');
});
test('clear automatic unsaved selection resets only automatic shop/platform; another shop can then be chosen',()=>{
 const original={external_order_code:'KEEP',items:[]};const a=product(1),b=product(2,'B');
 const added=togglePickerProduct(original,original,a,true,[a,b],[original],0).selection;
 const removed=togglePickerProduct(added,added,a,false,[a,b],[added],0).selection;
 assert.equal(removed.shop_id,null);assert.equal(removed.platform,undefined);assert.equal(removed.external_order_code,'KEEP');
 const switched=togglePickerProduct(removed,added,b,true,[a,b],[added],0).selection;assert.equal(switched.shop_id,'B');
});
test('manual preselected shop blocks foreign product and survives clearing items',()=>{
 const a=product(1),b=product(2,'B');const original={...empty(),shop_id:'A',shop_name:'Manual shop',shopSelectionSource:'staff',platformSelectionSource:'staff'};
 assert.ok(togglePickerProduct(original,original,b,true,[a,b],[original],0).error);
 const added=togglePickerProduct(original,original,a,true,[a,b],[original],0).selection;
 assert.equal(added.shop_name,'Manual shop');
 const removed=togglePickerProduct(added,added,a,false,[a,b],[added],0).selection;assert.equal(removed.shop_id,'A');assert.equal(removed.platform,'taobao');
});
test('saved, confirmed and alternative shop identity is never cleared by deselection',()=>{
 const a=product(1);
 for(const extra of [{id:'9'},{status:'confirmed'},{shop_exception_reason:'Audited alternative'}]){
  const original={...empty(),...extra,shop_id:'ACTUAL',platform:'taobao',shopSelectionSource:'product',platformSelectionSource:'product',items:[{order_item_id:'1',quantity:1}]};
  const removed=togglePickerProduct(original,original,a,false,[a],[original],0).selection;assert.equal(removed.shop_id,'ACTUAL');assert.equal(removed.platform,'taobao');
 }
 const alt={...empty(),shop_id:'ACTUAL',shop_name:'Actual seller',shop_exception_reason:'Audited',items:[]};
 const selected=togglePickerProduct(alt,alt,a,true,[a],[alt],0).selection;assert.equal(selected.shop_id,'ACTUAL');assert.equal(selected.shop_name,'Actual seller');
});
test('recognized shop URL normalizes to the same identity and 1688 platform autofills',()=>{
 const original={external_order_code:'',items:[]};const source={...product(1),shop_id:null,seller:'https://shop123.taobao.com/?x=1'};
 assert.equal(togglePickerProduct(original,original,source,true,[source],[original],0).selection.shop_id,'123');
 const alibaba={...product(2),product_link:'https://detail.1688.com/offer/123456.html'};
 const selected=togglePickerProduct(original,original,alibaba,true,[alibaba],[original],0).selection;assert.equal(selected.platform,'1688');
 assert.equal(productSourceReference(alibaba).productId,'123456');
 assert.deepEqual(productSourceReference({...source,product_link:'https://item.taobao.com/item.htm?id=123&skuId=456'}),{productId:'123',sku:'456'});
});

test('the two supplied world.taobao URLs fill one shop and reject a genuinely different shop',()=>{
 const urls=[
 'https://shop229132718.world.taobao.com/category.htm?spm=pc_detail.30350276.shop_block.dshopinfo.3964113dkCZvoc&topIds=891431366210',
 'https://shop229132718.world.taobao.com/category.htm?spm=pc_detail.30350276.shop_block.dshopinfo.32cb7dd6jWaV7N&topIds=1000990203581'];
 const items=urls.map((seller,index)=>({...product(index+1),shop_id:null,seller,product_link:`https://item.taobao.com/item.htm?id=${['891431366210','1000990203581'][index]}`}));
 const original={external_order_code:'KEEP',items:[]};
 let selection=togglePickerProduct(original,original,items[0],true,items,[original],0).selection;
 selection=togglePickerProduct(selection,original,items[1],true,items,[original],0).selection;
 assert.equal(selection.shop_id,'229132718');assert.equal(selection.platform,'taobao');assert.equal(selection.items.length,2);
 assert.deepEqual(validatePickerSelection(selection,items,[original],0),{});assert.equal(original.items.length,0);assert.equal(selection.external_order_code,'KEEP');
 const foreign={...items[1],id:'3',seller:urls[1].replace('shop229132718.','shop229132719.')};
 const result=togglePickerProduct(selection,original,foreign,true,[...items,foreign],[original],0);
 assert.equal(result.error,'Sản phẩm thuộc shop khác. Vui lòng tạo đơn mua riêng.');assert.equal(result.selection.items.length,2);
});
