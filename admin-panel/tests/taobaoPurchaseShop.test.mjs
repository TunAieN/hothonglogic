import test from 'node:test';
import assert from 'node:assert/strict';
import { initializePurchaseCards, syncPurchaseSourceShop, cleanShopName, restorePurchaseCards, differentShopMessage, itemPlatform, itemShopId, purchaseMatchesItem, purchaseShopError, purchaseSourceMatchesItem, purchaseItemSelectionError, purchaseSourceSummary, validatePurchaseFields } from '../src/pages/orders/components/taobaoPurchaseShop.ts';
import { purchaseDraftTotals } from '../src/pages/orders/components/taobaoPurchaseDraft.ts';
const product = (id, shop_id, platform = 'taobao') => ({ id, shop_id, shop_name: 'Same display name', quantity: 1,
  product_link: platform === '1688' ? `https://detail.1688.com/offer/${id}.html` : `https://item.taobao.com/item.htm?id=${id}` });

test('an empty backend result opens one local card without selecting products or affecting totals', () => {
  const saved = [];
  const sources = [product('1', 'A'), product('2', 'B')];
  const cards = initializePurchaseCards(saved, () => ({ draftKey: 'local', external_order_code: '', items: [] }));
  assert.equal(cards.length, 1);
  assert.equal(cards[0].id, undefined);
  assert.equal(cards[0].status, undefined);
  assert.equal(cards[0].external_order_code, '');
  assert.equal(cards[0].shop_id, undefined);
  assert.equal(cards[0].platform, undefined);
  assert.deepEqual(cards[0].items, []);
  assert.deepEqual(saved, []);
  assert.deepEqual(purchaseDraftTotals(sources, cards), { ordered: 2, bought: 0, remaining: 2, purchasedByItem: new Map() });
});

test('saved confirmed purchases retain data and do not invoke the empty-card factory', () => {
  const saved = [{ id: '10', status: 'confirmed', external_order_code: 'KEEP', shop_id: 'A',
    items: [{ order_item_id: '1', quantity: 1 }], trackings: [{ id: '20', tracking_number: 'TRACK' }] }];
  const cards = initializePurchaseCards(saved, () => { assert.fail('must not create an extra card'); });
  assert.deepEqual(cards, saved);
  cards[0].items[0].quantity = 2;
  assert.equal(saved[0].items[0].quantity, 1);
});

test('restoring pending cards after confirmation does not insert an additional empty card', () => {
  const manual = { draftKey: 'manual', external_order_code: 'STAFF', items: [] };
  const unexpected = () => { assert.fail('must not create an extra card'); };
  assert.deepEqual(initializePurchaseCards([], unexpected, { cards: [manual], removedIds: [] }), [manual]);
  const saved = [{ id: '10', status: 'confirmed', external_order_code: 'ONE', items: [] }];
  assert.deepEqual(initializePurchaseCards(saved, unexpected, { cards: [manual], removedIds: [] }), [...saved, manual]);
});

test('restoring backend data alone never generates purchases', () => {
  assert.deepEqual(restorePurchaseCards([]),[]);
  const saved = [{id:'10',shop_id:'A',platform:'taobao',items:[{order_item_id:'1',quantity:1}]}];
  const restored = restorePurchaseCards(saved);
  assert.deepEqual(restored,saved);
  assert.notEqual(restored[0].items,saved[0].items);
  assert.equal(purchaseSourceMatchesItem(saved[0],product('2','B'),[product('1','A'),product('2','B')]),false);
});
test('a manually created purchase accepts multiple same-shop SKUs without adding them automatically', () => {
  const first = product('1','A'); const second = { ...product('2','A'),shop_name:'New name' };
  const purchase = {shop_id:'A',platform:'taobao',items:[]};
  assert.equal(purchaseMatchesItem(purchase,first),true);
  assert.equal(purchaseMatchesItem(purchase,second),true);
  assert.equal(purchase.items.length,0);
  purchase.items.push({order_item_id:'1',quantity:1},{order_item_id:'2',quantity:1});
  assert.equal(purchaseShopError(purchase,[first,second]),null);
});
test('platform separates identities even when shop IDs match', () => {
  assert.equal(purchaseMatchesItem({shop_id:'A',platform:'taobao'},product('2','A','1688')),false);
});
test('unknown identities remain separate and cannot be inferred from seller names', () => {
  const a = { ...product('1',undefined),seller:'Same seller' }; const b = { ...a,id:'2' };
  assert.equal(itemShopId(a),undefined);
  assert.notEqual(itemShopId(a),'Same seller');
  assert.equal(itemShopId(b),undefined);
  assert.equal(purchaseMatchesItem({shop_id:'Same seller',platform:'taobao'},a),false);
  assert.equal(itemPlatform({...a,product_link:'https://taobao.com.evil.test/item'}),undefined);
});
test('recognized shop URLs are normalized and product URLs are not shop identity', () => {
  assert.equal(itemShopId({...product('1',undefined),seller:'https://shop123.taobao.com/?x=1'}),'123');
  assert.equal(itemShopId({...product('1',undefined),shop_name:'https://vendor.1688.com/page/offerlist.htm'}),'url:vendor.1688.com');
  assert.equal(itemShopId({...product('1',undefined),seller:'https://detail.1688.com/offer/1.html'}),undefined);
});
test('restoring preserves two saved purchases of the same shop without generating remainder cards', () => {
  const saved = [{id:'10',shop_id:'A',external_order_code:'ONE',items:[{order_item_id:'1',quantity:1}]},
    {id:'11',shop_id:'A',external_order_code:'TWO',items:[{order_item_id:'2',quantity:1}]}];
  assert.deepEqual(restorePurchaseCards(saved),saved);
});
test('saving one card preserves other manual drafts, files and pending removals', () => {
  const file = new File(['proof'],'proof.png');
  const saved = [{id:'10',status:'confirmed',items:[{order_item_id:'1',quantity:1}]},{id:'11',items:[]}];
  const unsent = {draftKey:'manual',note:'Keep this note',draftImages:[{key:'image',file,type:'purchase_confirmation'}],items:[]};
  const restored = restorePurchaseCards(saved,{cards:[unsent],removedIds:['11']});
  assert.equal(restored.length,2);
  assert.equal(restored[0].status,'confirmed');
  assert.equal(restored[1].note,'Keep this note');
  assert.equal(restored[1].draftImages[0].file,file);
  assert.equal(restorePurchaseCards(saved).some(row=>!row.id),false);
});
test('mixed-shop error uses the requested business message', () => {
  const items = [product('1','A'),product('2','B')];
  assert.equal(purchaseShopError({platform:'taobao',shop_id:'A',items:items.map(item=>({order_item_id:item.id,quantity:1}))},items),differentShopMessage);
});
test('audited alternative seller applies to a single verified source group and never permits mixed shops', () => {
  const items = [product('1','A'),product('2','B')];
  const purchase = {platform:'taobao',shop_id:'ACTUAL',shop_exception_reason:'Source unavailable; verified actual seller',items:[{order_item_id:'1',quantity:1}]};
  assert.equal(purchaseShopError(purchase,items),null);
  assert.equal(purchaseSourceMatchesItem(purchase,items[1],items),false);
  assert.match(purchaseShopError({...purchase,items:[...purchase.items,{order_item_id:'2',quantity:1}]},items),/shop khác/);
  assert.match(purchaseShopError({...purchase,shop_exception_reason:''},items),/lý do/);
});

test('missing shop identity does not hide or block selection, but still blocks confirmation', () => {
  const source = product('1',undefined);
  const card = {external_order_code:'ONE',platform:'taobao',purchased_at:'2026-12-01 10:00:00',items:[]};
  assert.equal(purchaseItemSelectionError(card,source,[source]),null);
  card.items.push({order_item_id:'1',quantity:1});
  assert.match(validatePurchaseFields(card,[card],[source]).shop,/định danh/);
  assert.equal(purchaseShopError(card,[source]).includes('xác minh'),true);
});
test('selection rejects a known foreign shop, including when an unknown item was selected first', () => {
  const sources = [product('0',undefined),product('1','A'),product('2','B')];
  const card = {platform:'taobao',shop_id:'A',items:[{order_item_id:'0',quantity:1},{order_item_id:'1',quantity:1}]};
  assert.equal(purchaseItemSelectionError(card,sources[2],sources),differentShopMessage);
});
test('required-field errors are returned by submit validation at their own fields', () => {
  const card = {external_order_code:'',items:[]};
  const errors = validatePurchaseFields(card,[card],[]);
  assert.ok(errors.code); assert.ok(errors.shop); assert.ok(errors.platform); assert.ok(errors.items); assert.ok(errors.purchasedAt);
  assert.equal(errors.server,undefined);
});
test('two selected same-shop SKUs pass required-field checks as one purchase', () => {
  const items = [product('1','A'),product('2','A')];
  const card = {platform:'taobao',shop_id:'A',external_order_code:'ONE-CODE',purchased_at:'2026-12-01 10:00:00',items:items.map(item=>({order_item_id:item.id,quantity:1}))};
  assert.deepEqual(validatePurchaseFields(card,[card],items),{});
  const competing = {...card,external_order_code:'SECOND-CODE',items:[{order_item_id:'1',quantity:1}]};
  assert.match(validatePurchaseFields(card,[card,competing],items).items,/Số lượng/);
});

test('unknown source names are visible suggestions, never a merged identity',()=>{
 const sources=[{...product('1',undefined),shop_name:'Same name'},{...product('2',undefined),shop_name:'Same name'}];
 const card={items:sources.map(item=>({order_item_id:item.id,quantity:1}))};
 const summary=purchaseSourceSummary(card,sources);assert.equal(summary.suggestion,'Same name');assert.equal(summary.unverified.length,2);
 assert.match(purchaseShopError(card,sources),/xác minh/);assert.equal(card.shop_id,undefined);
});

test('cleaning a display name never establishes identity; verification errors belong at the shop field',()=>{
 assert.equal(cleanShopName('亨迅纸品企业店4.3好评率62%平均20小时发货平均4小时退款'),'亨迅纸品企业店');
 assert.equal(cleanShopName('3.5旗舰店'),'3.5旗舰店');
 const sources=[{...product('1',undefined),shop_name:'Shop A'}];
 const card={platform:'taobao',shop_id:'123',external_order_code:'ONE',purchased_at:'2026-12-01 10:00:00',items:[{order_item_id:'1',quantity:1}]};
 const errors=validatePurchaseFields(card,[card],sources);assert.match(errors.shop,/xác minh/);assert.equal(errors.items,undefined);
});

test('automatic synchronization fills only a compatible existing card and preserves manual/alternative choices',()=>{
 const sources=[product('1','A'),product('2','A')];const card={external_order_code:'KEEP',items:[{order_item_id:'1',quantity:1},{order_item_id:'2',quantity:1}]};
 const synced=syncPurchaseSourceShop(card,sources);assert.equal(synced.shop_id,'A');assert.equal(synced.platform,'taobao');assert.equal(synced.external_order_code,'KEEP');assert.equal(synced.items.length,2);
 assert.equal(syncPurchaseSourceShop({...card,shop_id:'MANUAL'},sources).shop_id,'MANUAL');assert.equal(syncPurchaseSourceShop({...card,shop_id:'ALT',shop_exception_reason:'Audited'},sources).shop_id,'ALT');
 const empty={external_order_code:'',items:[]};assert.equal(syncPurchaseSourceShop(empty,sources),empty);
 const conflict={...sources[0],shop_source:{shop_id:'B',verification_status:'identified'}};assert.equal(itemShopId(conflict),undefined);
});
