import { client, getGraphqlAuthHeaders, syncGraphqlAuthToken } from '../../providers/graphqlClient';

export type TrackingFilter = {kind: 'cn'|'vn'; order_kind?: 'purchase'|'consignment'; search?:string;status?:string;carrier?:string;platform?:string;warehouse_id?:string;reconciliation?:string;has_issue?:boolean;created_from?:string;created_to?:string};
export type Allocation = {id:string;order_item_id:string;name:string;image?:string;sku?:string;variant?:string;ordered?:number;purchased?:number;quantity:number;purchase_codes?:string};
export type Tracking = {id:string;kind:'cn'|'vn';code:string;carrier?:string;status?:string;order_id?:string;order_code?:string;order_kind?:'purchase'|'consignment';receiving_blocked?:boolean;customer?:string;purchases:{id:string;code:string;platform?:string}[];quantity?:number;warehouse?:string;created_at:string;updated_at:string;revision?:string;note?:string;capabilities?:{can_edit:boolean;can_delete:boolean;edit_reason?:string;delete_reason?:string};allocations?:Allocation[];facts?:{label:string;value:string}[];events?:{title:string;time:string;source:string;actor?:string}[];links?:{code:string;route:string}[]};
export type TrackingResult = {items:Tracking[];total:number;page:number;statistics:{status:string;total:number}[];milestones?:{status:string;total:number}[]};
const fields = 'id kind code carrier status order_id order_code order_kind receiving_blocked customer purchases{id code platform} quantity warehouse created_at updated_at capabilities{can_edit can_delete edit_reason delete_reason}';
async function request<T>(document:string,variables:Record<string,unknown>,signal?:AbortSignal) {
  syncGraphqlAuthToken();
  return client.request<T>({document,variables,requestHeaders:getGraphqlAuthHeaders(),signal});
}
export async function listTracking(filter:TrackingFilter,page:number,first:number,sort:string,signal:AbortSignal) {
  return (await request<{trackingWorkspace:TrackingResult}>(`query($filter:TrackingWorkspaceFilter,$page:Int,$first:Int,$sort:String){trackingWorkspace(filter:$filter,page:$page,first:$first,sort:$sort){items{${fields}} total page statistics{status total} milestones{status total}}}`,{filter,page,first,sort},signal)).trackingWorkspace;
}
export async function trackingOptions(signal:AbortSignal) {
  return (await request<{trackingWorkspaceOptions:{warehouses:{id:string;name:string}[]}}>('query{trackingWorkspaceOptions{warehouses{id name}}}',{},signal)).trackingWorkspaceOptions;
}
export async function detailTracking(id:string,kind:string,signal?:AbortSignal) {
  return (await request<{trackingWorkspaceDetail:Tracking}>(`query($id:ID!,$kind:String){trackingWorkspaceDetail(id:$id,kind:$kind){${fields} revision note allocations{id order_item_id name image sku variant ordered purchased quantity purchase_codes} facts{label value} events{title time source actor} links{code route}}}`,{id,kind},signal)).trackingWorkspaceDetail;
}
export async function saveTracking(row:Tracking,input?:{tracking_number:string;carrier?:string;note?:string;tracking_items?:{order_item_id:string;quantity:number}[]},deleting=false) {
  await request('mutation($id:ID!,$revision:String!,$input:TrackingWorkspaceUpdate,$delete:Boolean){manageWorkspaceTracking(id:$id,revision:$revision,input:$input,delete:$delete)}',{id:row.id,revision:row.revision,input,delete:deleting});
}
export function trackingError(error:unknown):string {
  const errors=(error as {response?:{errors?:{message?:string;extensions?:{validation?:Record<string,string[]>}}[]}})?.response?.errors;
  const validation=errors?.flatMap(e=>Object.values(e.extensions?.validation??{}).flat())[0];
  if(validation && !/SQL|exception|stack/i.test(validation)) return validation;
  const message=errors?.[0]?.message;
  if(message && /^(Vận đơn|Bạn |Không thể|Không lặp|Trạng thái|Mã |Loại |Xử lý|Đơn mua|Phân bổ|Sản phẩm|Item |Tracking item|Assigned tracking|Selected tracking|Tracking number)/.test(message) && !/SQL|exception|stack/i.test(message)) return message;
  return 'Chưa thể thực hiện thao tác. Vui lòng tải lại và thử lại.';
}
export const statusLabels:Record<string,string>={pending:'Chờ kho TQ tiếp nhận',declared:'Đã khai báo',matched:'Đã đối chiếu',received:'Đã nhận kho TQ',unmatched:'Chưa đối chiếu',created:'Đã tạo vận đơn',cancelled:'Đã hủy',exporting:'Đang vận chuyển',arrived_vn:'Đã về Việt Nam',completed:'Hoàn tất',waiting_cn:'Chờ kho TQ tiếp nhận',received_cn:'Đã tiếp nhận tại TQ',transit:'Trong lô đang vận chuyển',received_vn:'Đã tiếp nhận tại VN'};
