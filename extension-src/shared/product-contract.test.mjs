import assert from "node:assert/strict";
import test from "node:test";
import "./product-contract.js";

const contract = globalThis.VietTrungProductContract;

test('verified same-offer frames fill absent SKU fields even when combinations were already complete', () => {
  const url = 'https://detail.1688.com/offer/123456.html';
  const normalize = (skus) => contract.normalizeProduct({ url, skus, has_variants: true, sku_extraction_complete: true });
  const primary = normalize([{ sku_id: '1111111', label: 'A', stock: 0, price_cny: null }, { sku_id: '2222222', label: 'B', price_cny: 8 }]);
  const extra = normalize([{ sku_id: '1111111', label: 'A', price_cny: 12.5, stock: 9 }, { sku_id: '2222222', label: 'B', price_cny: null }, { sku_id: '3333333', label: 'C', price_cny: 1 }]);
  const merged = contract.mergeSameOffer(primary, extra, { url, frameUrl: 'https://air.1688.com/app/upkg-solution/od-panel/sku-panel.html', frameId: 1 });
  assert.deepEqual(merged.skus.map((sku) => [sku.sku_id, sku.price_cny, sku.stock]), [['1111111', 12.5, 0], ['2222222', 8, undefined]]);
  assert.equal(merged.diagnostics.data_checkpoints.normalized.priced_skus, 2);
});

test("detects and normalizes supported marketplace URLs", () => {
  assert.equal(contract.platformForUrl("https://detail.1688.com/offer/123.html"), "1688");
  assert.equal(contract.normalizeUrl("https://item.taobao.com/item.htm?id=123&utm_source=test#detail"), "https://item.taobao.com/item.htm?id=123");
  assert.throws(() => contract.normalizeUrl("http://127.0.0.1/internal"), /UNSUPPORTED_PRODUCT_URL/);
});

test("normalizes nullable prices and structured SKU combinations without fabricating values", () => {
  const product = contract.normalizeProduct({
    url: "https://detail.tmall.com/item.htm?id=456",
    title: "Áo thử nghiệm",
    images: ["//img.example.test/a.jpg"],
    skus: [{ id: "red-l", label: "Đỏ / L", color: "Đỏ", size: "L", price: "88.50", availability: true }],
  }, { requestId: "request123" });
  assert.equal(product.request_id, "request123");
  assert.equal(product.price_cny, null);
  assert.deepEqual(product.skus[0], { sku_id: "red-l", combination_id: null, label: "Đỏ / L", attributes: [], color: "Đỏ", size: "L", price_cny: 88.5, image: null, availability: true, minimum_quantity: null, quantity_price_tiers: [] });
});

test("does not mark a verified simple product partial merely because skus are empty", () => {
  const product = contract.normalizeProduct({
    url: "https://detail.tmall.com/item.htm?id=789", title: "Sản phẩm đơn giản", image: "https://img.test/simple.jpg", price: "9.89",
    has_variants: false, sku_extraction_complete: true, skus: [], attribute_groups: [],
  });
  assert.equal(product.extraction_status, "success");
  assert.equal(product.missing_fields.includes("skus"), false);
});

test("keeps partial status when variant groups exist but combinations are incomplete", () => {
  const product = contract.normalizeProduct({
    url: "https://item.taobao.com/item.htm?id=999", title: "Sản phẩm có biến thể", image: "https://img.test/a.jpg", price: "10",
    has_variants: true, sku_extraction_complete: false, skus: [], attribute_groups: [{ name: "型号", values: [{ label: "A" }] }],
  });
  assert.equal(product.extraction_status, "partial");
  assert.deepEqual(product.missing_fields, ["skus"]);
  assert.equal(product.skus.length, 0);
});

test("shop names exclude ratings/delivery text while original text and URL remain separate", () => {
 const raw="亨迅纸品企业店4.3好评率62%平均20小时发货平均4小时退款";
 const result=contract.normalizeProduct({url:"https://item.taobao.com/item.htm?id=123",seller:raw,sellerUrl:"https://shop123.taobao.com/"});
 assert.equal(result.seller_name,"亨迅纸品企业店");assert.equal(result.seller_name_original,raw);assert.equal(result.seller_url,"https://shop123.taobao.com/");
 assert.equal(contract.normalizeProduct({url:"https://item.taobao.com/item.htm?id=123",seller:"3.5旗舰店"}).seller_name,"3.5旗舰店");
});

test("captures shop provenance for the exact product and keeps Seller ID separate",()=>{
 const urls=["https://shop229132718.world.taobao.com/category.htm?spm=a&topIds=891431366210","https://shop229132718.world.taobao.com/category.htm?spm=b&topIds=1000990203581"];
 for(const [index,url] of urls.entries()){
  const source=contract.normalizeProduct({url:`https://item.taobao.com/item.htm?id=${['891431366210','1000990203581'][index]}`,sellerUrl:url,seller:'Shop A',seller_id:'2214077963099'}).shop_source;
  assert.equal(source.shop_id,'229132718');assert.equal(source.shop_url,'https://shop229132718.world.taobao.com/');assert.equal(source.seller_id,'2214077963099');assert.equal(source.collection_source,'customer_extension');assert.ok(source.collected_at);assert.equal(source.verification_status,'identified');
 }
 const direct=contract.normalizeShopSource({shop_id:'123',shop_id_source:'shop_block_attribute',seller:'Shop A'},'https://item.taobao.com/item.htm?id=987');assert.equal(direct.shop_id,'123');
 const sellerOnly=contract.normalizeShopSource({seller_id:'123'},'https://item.taobao.com/item.htm?id=987');assert.equal(sellerOnly.shop_id,null);
 const vendor=contract.normalizeShopSource({sellerUrl:'https://vendor.1688.com/page/offerlist.htm',seller_id:'other'},'https://detail.1688.com/offer/987.html');assert.equal(vendor.shop_id,'url:vendor.1688.com');assert.equal(vendor.platform,'1688');
 const unknown=contract.normalizeShopSource({sellerUrl:'https://login.1688.com/',seller_id:'987'},'https://detail.1688.com/offer/987.html');assert.equal(unknown.shop_id,null);
});
