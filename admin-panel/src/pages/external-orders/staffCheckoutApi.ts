import { client, syncGraphqlAuthToken } from '../../providers/graphqlClient';
export type ValueAddedRequest = { service_id: number; rate_card_id: number; scope: 'order' | 'items'; item_ids: number[]; item_positions?: number[]; consent_evidence: string };
export type ValueAddedOption = { service_id: number; rate_card_id: number; name: string; version: number; rules: { minimum_fee_vnd: string; combination: string; components: { basis_unit: string; method: string; bands: { from: string; to: string | null; unit_price_vnd: string }[] }[] } };
export type CheckoutChoice = {delivery_method:string;collection_method:string;customer_address_id?:string;vn_warehouse_id?:string;warehouse_confirmed?:boolean;cross_border_service_id?:string;cross_border_route_id?:string;account_manager_id?:string;services?:ValueAddedRequest[]};
export type CheckoutOptions = {
 value_added_services?: ValueAddedOption[];
 customer:{id:string;code:string;name:string;phone:string;vip_name?:string};
 addresses:Array<{id:string;label?:string;is_default:boolean;receiver_name:string;receiver_phone:string;full_address:string}>;
 ready:boolean;warehouses:Array<{id:string;name:string;address:string}>;cod_available:boolean;cod_unavailable_reason?:string;pickup_collection_available:boolean;
 vip_cod?:{tier:string;available_vnd:number;max_cod_vnd:number};vip_cod_reference_rate?:number;
 cross_border_enabled:boolean;services:Array<{id:string;route_id:string;name:string;description?:string;eta_min_days?:number;eta_max_days?:number;route_name:string;vn_warehouse_id:string}>;
 quote:{exchange_rate?:number;product_total_cny?:number;product_total_vnd?:number;purchase_fee:{status:string;final_amount_vnd?:number;message?:string}};
};
export type StaffReceipt = {used:boolean;order_id?:string;order_code?:string;actor_id?:string;cart_id?:string;draft_id?:string;replayed?:boolean};
export async function getStaffCheckout(customerId:string,items:unknown[]):Promise<CheckoutOptions>{
 syncGraphqlAuthToken();const data=await client.request<{staffOrderCheckout:string}>(`query($customer:ID!,$items:String!){staffOrderCheckout(customer_id:$customer,items_json:$items)}`,{customer:customerId,items:JSON.stringify(items)});return JSON.parse(data.staffOrderCheckout);
}
export async function getStaffReceipt(draftId:string):Promise<StaffReceipt>{syncGraphqlAuthToken();const data=await client.request<{staffOrderReceipt:string}>(`query($id:String!){staffOrderReceipt(draft_id:$id)}`,{id:draftId});return JSON.parse(data.staffOrderReceipt);}
export async function createStaffOrder(input:unknown):Promise<StaffReceipt>{syncGraphqlAuthToken();const data=await client.request<{createStaffOrder:string}>(`mutation($input:String!){createStaffOrder(input_json:$input)}`,{input:JSON.stringify(input)});return JSON.parse(data.createStaffOrder);}

export function staffCartAction(type:'STAFF_CART_SYNC'|'STAFF_OPEN_CART',draftId?:string,actorId?:string):Promise<{status:string;actor_id?:string}>{
 const runtime=(globalThis as unknown as {chrome?:{runtime?:{lastError?:unknown;sendMessage:(id:string,message:unknown,cb:(r?:{ok:boolean;data?:{status:string;actor_id?:string};error?:{code?:string}})=>void)=>void}}}).chrome?.runtime;
 return new Promise((resolve,reject)=>{
  if(!runtime?.sendMessage || !/^[a-p]{32}$/.test(import.meta.env.VITE_STAFF_EXTENSION_ID || ''))return reject(new Error('Staff Extension chưa kết nối. Mở tiện ích để đồng bộ lại giỏ hàng.'));
  const timer=window.setTimeout(()=>reject(new Error('Chưa nhận xác nhận đồng bộ. Đơn đã tạo được giữ nguyên; thử đồng bộ lại.')),15000);
  try{runtime.sendMessage(import.meta.env.VITE_STAFF_EXTENSION_ID,{type,protocol_version:'1.0',draft_id:draftId,actor_id:actorId},response=>{window.clearTimeout(timer);if(runtime.lastError || !response?.ok || !response.data){const errors:Record<string,string>={INVALID_EXTERNAL_REQUEST:'Staff Extension cần được tải lại để cập nhật luồng tạo đơn.',STAFF_IDENTITY_MISMATCH:'Staff Extension và Admin đang đăng nhập khác nhân viên. Giỏ hàng được giữ nguyên.',STAFF_LOGIN_REQUIRED:'Đăng nhập nhân viên trong Staff Extension để đồng bộ giỏ hàng.'};return reject(new Error(errors[response?.error?.code || ''] || 'Chưa đồng bộ giỏ hàng. Mở Staff Extension đã cập nhật, đăng nhập cùng nhân viên và thử lại.'));}resolve(response.data);});}catch{window.clearTimeout(timer);reject(new Error('Staff Extension chưa kết nối.'));}
 });
}
