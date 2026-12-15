import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from '../customer-web/node_modules/jsdom/lib/api.js';
import { numeric, money, normalizeCartItem, quote, cartRow, summary, draftPayload, repriceCart } from '../extension-src/popup/model.js';
import { replay1688Capture } from './replay-1688-capture.mjs';

test('legacy cart keeps unknown prices nullable and preserves identity, notes and quantity',()=>{
 const old={id:23,title:'旧产品',price:'',img:'https://img.alicdn.com/a.jpg?x=1',url:'https://item.taobao.com/item.htm?id=123',quantity:2,note:'Giữ nguyên',color:'红色'};
 const migrated=normalizeCartItem(old);
 assert.equal(migrated.price_cny,null);assert.equal(migrated.id,23);assert.equal(migrated.note,old.note);assert.equal(migrated.selected_sku_id,undefined);assert.equal(migrated.needs_review,true);
 assert.equal(money(migrated.price_cny),'Chưa xác định');assert.equal(numeric('bad'),null);assert.equal(numeric('0'),0);
 assert.equal(summary([migrated]).total,null);assert.throws(()=>draftPayload([migrated],'1'),/chưa xác định/);
});
test('different SKU prices never inherit the offer minimum or previous SKU price',()=>{
 const p={title:'test',has_variants:true,sku_extraction_complete:true,price_cny:1.81,min_price_cny:1.81,normalized_url:'https://item.taobao.com/item.htm?id=123&skuId=old&token=remove'};
 assert.equal(quote(p,{sku_id:'a',price_cny:1.81},2).price,1.81);
 assert.equal(quote(p,{sku_id:'b',price_cny:null},2).price,null);
 assert.equal(quote(p,null,2).price,null);
 const a=cartRow(p,{sku_id:'a',price_cny:1.81},2),b=cartRow(p,{sku_id:'b',price_cny:2.5},1);
 assert.notEqual(a.id,b.id);assert.equal(summary([a,b]).total,6.12);assert.equal(new URL(b.source_url).searchParams.get('skuId'),'b');assert.equal(new URL(b.source_url).searchParams.has('token'),false);
 b.selected=false;assert.deepEqual(summary([a,b]),{count:1,quantity:2,total:3.62});
});
test('1688 tier scope, MOQ and stock are validated without assigning an unverified offer price',()=>{
 const p={platform:'1688',has_variants:true,minimum_quantity:2,moq_scope:'offer',quantity_price_tiers:[{minimum_quantity:1,price_cny:9},{minimum_quantity:10,price_cny:7}]};
 const sku={sku_id:'a',stock:30,price_cny:null};
 assert.equal(quote(p,sku,5).price,null);
 p.quantity_price_policy={verification_status:'verified',applies_to_all_skus:true,quantity_basis:'offer',mixed_sku_allowed:true};
 assert.equal(quote(p,sku,5,10).price,7);assert.match(quote(p,sku,31).error,/tồn kho/);assert.match(quote(p,sku,1).error,/tối thiểu/);
 assert.match(quote(p,sku,1.5).error,/số nguyên/);
 p.quantity_price_policy.mixed_sku_allowed=false;assert.equal(quote(p,sku,5,10).price,9);
});
test('actual captured 1688 price survives parser → Admin cart → draft without priceAmount conversion',()=>{
 const capture=JSON.parse(readFileSync(new URL('./fixtures/1688-sku-current-price-20261212.json',import.meta.url)));
 for(const record of capture.records){
  const dom=new JSDOM('<html><body></body></html>');const {product}=replay1688Capture(record,dom.window.document);
  const row=cartRow(product,product.skus[0],2,'Kiểm hàng');
  assert.equal(row.price_cny,5.01);assert.equal(summary([row]).total,10.02);
  const draft=draftPayload([row],'qa-customer');
  assert.equal(draft.items[0].selected_sku_id,'6319060087741');assert.equal(draft.items[0].quantity,2);assert.equal(draft.items[0].note,'Kiểm hàng');assert.equal(draft.items[0].skus,undefined);assert.equal(draft.items[0].diagnostics,undefined);
  dom.window.close();
 }
});
test('offer-wide discounts count only selected cart lines and recalculate after deselection',()=>{
 const p={platform:'1688',product_id:'123',has_variants:true,normalized_url:'https://detail.1688.com/offer/123.html',quantity_price_policy:{verification_status:'verified',applies_to_all_skus:true,quantity_basis:'offer',mixed_sku_allowed:true},quantity_price_tiers:[{minimum_quantity:1,price_cny:10},{minimum_quantity:10,price_cny:8}],skus:[{sku_id:'a',price_cny:10},{sku_id:'b',price_cny:10}]};
 const a=cartRow(p,p.skus[0],5),b=cartRow(p,p.skus[1],5);repriceCart([a,b]);assert.equal(a.price_cny,8);assert.equal(summary([a,b]).total,80);
 b.selected=false;repriceCart([a,b]);assert.equal(a.price_cny,10);assert.equal(summary([a,b]).total,50);
});
test('Admin origin boundary rejects Customer port, foreign origin, subdomain and credentials',async()=>{
 const event={addListener(){}};globalThis.chrome={runtime:{onInstalled:event,onStartup:event,onMessage:event,onMessageExternal:event},storage:{onChanged:event}};
 const {staffOriginAllowed}=await import('../extension-src/background/background.js');
 assert.equal(staffOriginAllowed('http://127.0.0.1:5174'),true);
 for(const origin of ['http://127.0.0.1:5173','http://localhost:8000','http://localhost.evil.test:5174','https://evil.test','http://user:pass@localhost:5174'])assert.equal(staffOriginAllowed(origin),false);
 delete globalThis.chrome;
});
