import test from 'node:test';
import assert from 'node:assert/strict';
import { extractAdminProduct } from '../extension-src/background/extraction.js';
import { BUILD_INFO } from '../extension-src/config/build-info.js';

test('Admin coalesces repeated reads per tab, verifies product identity and never installs Customer listeners',async()=>{
 const original=globalThis.chrome;
 let url='https://item.taobao.com/item.htm?id=123&skuId=1',calls=0,move=false;
 const installed=[];
 globalThis.chrome={tabs:{async get(){return {id:1,url};}},scripting:{async executeScript(options){
  if(options.files){installed.push(...options.files);if(move)url='https://item.taobao.com/item.htm?id=456';return [];}
  if(options.func.name==='captureIsolatedExtraction'){calls++;return[{frameId:0,result:JSON.stringify({protocol:'isolated-extraction-v1',ok:true,build:BUILD_INFO,data:{product_id:'123',platform:'Taobao',normalized_url:url,title:'Fixture',extraction_status:'success',skus:[],missing_fields:[]}})}];}
  return [];
 }}};
 try{
  const a=extractAdminProduct(1,'request-one'),b=extractAdminProduct(1,'request-two');
  assert.strictEqual(a,b);assert.equal((await a).product_id,'123');assert.equal(calls,1);
  assert.equal(installed.includes('content/content.js'),false);assert.equal(installed.includes('admin-content/observer.js'),true);
  move=true;await assert.rejects(extractAdminProduct(1,'request-three'),/CURRENT_TAB_PRODUCT_CHANGED/);
 }finally{globalThis.chrome=original;}
});
