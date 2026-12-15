import test from 'node:test';import assert from 'node:assert/strict';
import {cartFingerprint} from '../extension-src/background/staff-order-sync.js';
test('actual worker rejects foreign origins and wrong staff before changing cart; durable receipt sync is idempotent',async()=>{
 const originalChrome=globalThis.chrome,originalFetch=globalThis.fetch;let external;const store={token:'fixture-only',cart:[{id:'a',source_url:'https://item.taobao.com/item.htm?id=123&skuId=1',product_id:'123',platform:'taobao',selected_sku_id:'1',quantity:4,price_cny:2,title:'A'}],staffCartId:'cart'};
 store.staffOrderHandoffs={'ADMIN-qa-draft':{draft_id:'ADMIN-qa-draft',cart_id:'cart',actor_id:'7',rows:[{id:'a',quantity:4,fingerprint:cartFingerprint(store.cart[0]),identity:JSON.stringify(['taobao','123','1'])}],status:'pending'}};
 const event={addListener(){}};
 globalThis.chrome={runtime:{id:'staff',getURL:path=>'chrome-extension://staff/'+path,onInstalled:event,onStartup:event,onMessage:event,onMessageExternal:{addListener(fn){external=fn;}}},storage:{onChanged:event,local:{async get(keys){return Object.fromEntries((Array.isArray(keys)?keys:[keys]).map(key=>[key,structuredClone(store[key])]));},async set(values){Object.assign(store,structuredClone(values));}}}};
 globalThis.fetch=async(_url,options)=>{const body=JSON.parse(options.body);return {ok:true,json:async()=>({data:body.query.includes('staffOrderReceipt')?{staffOrderReceipt:JSON.stringify({used:true,draft_id:'ADMIN-qa-draft',cart_id:'cart',actor_id:'7',items:[{source_item_id:'a',product_link:store.cart[0].source_url,sku_id:'1',quantity:2}]})}:{me:{id:'7'}}})};};
 try{
  await import('../extension-src/background/background.js');
  const message=(origin,actor)=>new Promise(resolve=>external({type:'STAFF_CART_SYNC',protocol_version:'1.0',draft_id:'ADMIN-qa-draft',actor_id:actor},{url:origin+'/orders/external/create'},resolve));
  assert.equal((await message('http://127.0.0.1:5173','7')).ok,false);assert.equal(store.cart[0].quantity,4);
  assert.equal((await message('http://127.0.0.1:5174','8')).ok,false);assert.equal(store.cart[0].quantity,4);
  assert.equal((await message('http://127.0.0.1:5174','7')).data.status,'synced');assert.equal(store.cart[0].quantity,2);
  assert.equal((await message('http://127.0.0.1:5174','7')).data.status,'synced');assert.equal(store.cart[0].quantity,2);
 }finally{globalThis.chrome=originalChrome;globalThis.fetch=originalFetch;}
});
