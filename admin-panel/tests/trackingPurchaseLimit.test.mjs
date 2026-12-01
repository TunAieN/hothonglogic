import test from "node:test";
import assert from "node:assert/strict";
import { canAddTracking, purchaseTrackingCount, purchaseTrackingRemaining } from "../src/pages/orders/components/trackingPurchaseLimit.ts";

const purchase = (id, limit, receipt = 9) => ({id,status:"confirmed",domestic_receipt_remaining:receipt,domestic_tracking_quota:{sku_count:limit,tracking_count:0,remaining:limit,over_limit:false}});
const draft = (key, id) => ({local_id:key,tracking_number:key,taobao_purchase_order_ids:id ? [id] : []});

test("three confirmed purchase lines permit three tracking, never a fourth", () => {
  const p=purchase("1",3); const rows=[draft("a","1"),draft("b","1"),draft("c","1")];
  assert.equal(purchaseTrackingCount("1",rows),3);
  assert.equal(purchaseTrackingRemaining(p,rows),0);
  assert.equal(canAddTracking([p],rows),false);
});
test("editing excludes the current tracking and keeps the other purchase quota independent", () => {
  const rows=[draft("a","1"),draft("b","1")];
  assert.equal(purchaseTrackingRemaining(purchase("1",2),rows,"a"),1);
  assert.equal(purchaseTrackingRemaining(purchase("2",1),rows),1);
  assert.equal(canAddTracking([purchase("1",2),purchase("2",1)],rows),true);
});
test("fully received purchase cannot create another tracking despite remaining count slots", () => {
  assert.equal(purchaseTrackingRemaining(purchase("1",3,0),[draft("a","1")]),0);
  assert.equal(canAddTracking([purchase("1",3,0)],[draft("a","1")]),false);
});
test("complete one blank card before creating another; unconfirmed purchase has no capacity", () => {
  assert.equal(canAddTracking([purchase("1",3)],[draft("a")]),false);
  assert.equal(canAddTracking([{...purchase("1",3),status:"recorded"}],[]),false);
});
test("one line with any unit quantity uses the backend one-line quota", () => {
  const p={...purchase("1",1),items:[{quantity:5}]};
  assert.equal(canAddTracking([p],[draft("a","1")]),false);
});
