import { loadExtensionSettings } from '../storage/settings.js';
import { graphqlRequest } from '../api/graphqlClient.js';
import { repriceCart } from '../popup/model.js';
export const cartFingerprint = row => JSON.stringify([String(row.id),row.product_id,row.platform,row.source_url,row.selected_sku_id || null,row.selected_attributes || [],row.quantity,row.price_cny,row.title,row.note || '',row.addedAt || '']);
const identity = (url,sku) => {try{const u=new URL(url);const platform=/(^|\.)1688\.com$/.test(u.hostname)?'1688':/(^|\.)(taobao|tmall)\.com$/.test(u.hostname)?'taobao':null;const id=platform==='1688'?/\/offer\/(\d+)\.html/.exec(u.pathname)?.[1]:u.searchParams.get('id');return platform && id?JSON.stringify([platform,id,sku || null]):null;}catch{return null;}};
export function reconcileCart(cart,handoff,receipt){
 if(!receipt.used || receipt.draft_id!==handoff.draft_id || receipt.cart_id!==handoff.cart_id || String(receipt.actor_id)!==String(handoff.actor_id))throw new Error('RECEIPT_MISMATCH');
 const applied={...(handoff.applied || {})};let conflict=false;const deductions=new Map();
 for(const item of receipt.items || []){const id=String(item.source_item_id),source=handoff.rows.find(row=>row.id===id);if(!source){conflict=true;continue;}if(applied[id])continue;
  if(identity(item.product_link,item.sku_id)!==source.identity || !source.identity){conflict=true;continue;}
  deductions.set(id,(deductions.get(id)||0)+item.quantity);
 }
 const next=cart.flatMap(row=>{const id=String(row.id),count=deductions.get(id);if(!count)return[row];const snapshot=handoff.rows.find(item=>item.id===id);
  if(!Number.isSafeInteger(count) || count<1 || count>snapshot.quantity || cartFingerprint(row)!==snapshot.fingerprint || row.quantity<count){conflict=true;return[row];}
  applied[id]=count;return row.quantity===count?[]:[{...row,quantity:row.quantity-count}];
 });
 for(const id of deductions.keys())if(!cart.some(row=>String(row.id)===id) && !applied[id])conflict=true;
 return {cart:next,handoff:{...handoff,applied,status:conflict?'review_required':'synced'}};
}
export async function authenticatedStaff(){const settings=await loadExtensionSettings();if(!settings.token)throw new Error('STAFF_LOGIN_REQUIRED');const data=await graphqlRequest({endpoint:settings.apiEndpoint,token:settings.token,query:'query { me { id name } }'});if(!data.me)throw new Error('STAFF_LOGIN_REQUIRED');return {settings,actor:data.me};}
export async function registerHandoff(payload){
 const {actor}=await authenticatedStaff(),stored=await chrome.storage.local.get(['cart','staffCartId','staffOrderHandoffs']);
 const cartId=stored.staffCartId || crypto.randomUUID(),cart=stored.cart || [],ids=payload.items.map(item=>String(item.source_item_id));
 if(new Set(ids).size!==ids.length)throw new Error('DUPLICATE_CART_LINE');
 const rows=ids.map(id=>{const row=cart.find(item=>String(item.id)===id),item=payload.items.find(item=>String(item.source_item_id)===id);if(!row || row.quantity!==item.quantity || identity(row.source_url,row.selected_sku_id)!==identity(item.product_link,item.selected_sku_id))throw new Error('CART_CHANGED');const key=identity(row.source_url,row.selected_sku_id);return {id,quantity:row.quantity,fingerprint:cartFingerprint(row),identity:key};});
 const handoff={draft_id:payload.draft_id,cart_id:cartId,actor_id:String(actor.id),rows,applied:{},status:'pending'};
 const handoffs=stored.staffOrderHandoffs || {};const existing=handoffs[payload.draft_id];
 if(existing && (existing.actor_id!==String(actor.id) || existing.cart_id!==cartId || JSON.stringify(existing.rows)!==JSON.stringify(rows)))throw new Error('HANDOFF_CHANGED');
 handoffs[payload.draft_id]=existing || handoff;
 await chrome.storage.local.set({staffCartId:cartId,staffOrderHandoffs:handoffs});
 return {...payload,cart_id:cartId,creator_id:String(actor.id),creator_name:actor.name};
}
export async function syncHandoff(id){
 const {settings,actor}=await authenticatedStaff();let stored=await chrome.storage.local.get(['cart','staffCartId','staffOrderHandoffs']);const handoff=stored.staffOrderHandoffs?.[id];
 if(!handoff || handoff.actor_id!==String(actor.id) || handoff.cart_id!==stored.staffCartId)return {status:'review_required',actor_id:String(actor.id)};
 if(handoff.status==='synced')return {status:'synced',actor_id:String(actor.id)};
 const data=await graphqlRequest({endpoint:settings.apiEndpoint,token:settings.token,query:'query($id:String!){staffOrderReceipt(draft_id:$id)}',variables:{id}}),receipt=JSON.parse(data.staffOrderReceipt);
 if(!receipt.used)return {status:'pending',actor_id:String(actor.id)};
 // The caller serializes all cart mutations, including this storage update.
 stored=await chrome.storage.local.get(['cart','staffOrderHandoffs']);
 const result=reconcileCart(stored.cart || [],stored.staffOrderHandoffs[id],receipt);
 await chrome.storage.local.set({cart:repriceCart(result.cart),staffOrderHandoffs:{...stored.staffOrderHandoffs,[id]:result.handoff}});
 return {status:result.handoff.status,actor_id:String(actor.id)};
}
export async function syncPendingHandoffs(){const {actor}=await authenticatedStaff();const stored=await chrome.storage.local.get('staffOrderHandoffs');const results=[];for(const row of Object.values(stored.staffOrderHandoffs || {}))if(row.actor_id===String(actor.id) && row.status!=='synced')results.push(await syncHandoff(row.draft_id));return results;}
