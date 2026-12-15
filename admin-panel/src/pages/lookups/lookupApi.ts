import {client,getGraphqlAuthHeaders,syncGraphqlAuthToken} from '../../providers/graphqlClient';
import {hasPermission} from '../../shared/auth/permissions';
import type {User} from '../../shared/types';

export type LookupItem={key:string;kind:string;code:string;title:string;status:string|null;match:'exact'|'prefix'|'partial'|'related';route:string|null;fields:{label:string;value:string}[];links:{kind:string;code:string;route:string}[];links_truncated:boolean;relation_state:'available'|'none'|'restricted'};
export type LookupGroup={key:string;category:string;title:string;status:'idle'|'ready'|'error';total:number|null;page:number;has_more:boolean;reference:string|null;items:LookupItem[]};
export type LookupResult={groups:LookupGroup[];searched:boolean};
export const lookupPermissions=['customers.read','orders.read','cn_packages.read','vn_warehouse.read','cn_batches.read','payment_vouchers.read','payments.read','shipping_tasks.read','export_slips.read','support_cases.read','payments.all','exports.read','export.view'];
export const canLookup=(user:User|null|undefined)=>lookupPermissions.some(p=>hasPermission(user,p));
export const lookupIdentity=(user:User|null|undefined)=>JSON.stringify([user?.id,user?.status,user?.role?.key,user?.role?.permissions]);
const query=`query OperationsLookup($term:String,$group:String!,$page:Int!,$first:Int!){operationsLookup(term:$term,group:$group,page:$page,first:$first){searched groups{key category title status total page has_more reference items{key kind code title status match route links_truncated relation_state fields{label value} links{kind code route}}}}}`;
export async function fetchLookup(term:string,group='all',page=1,first=5,signal?:AbortSignal):Promise<LookupResult>{
 syncGraphqlAuthToken();
 const data=await client.request<{operationsLookup:LookupResult}>({document:query,variables:{term,group,page,first},requestHeaders:getGraphqlAuthHeaders(),signal});
 return data.operationsLookup;
}
export function lookupError(error:unknown):string{
 const response=(error as {response?:{status?:number;errors?:{message?:string}[]}})?.response;
 if(response?.status===401 || response?.errors?.some(e=>/unauthenticated|Phiên đăng nhập/i.test(e.message??'')))return 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.';
 if(response?.status===403 || response?.errors?.some(e=>/quyền tra cứu/.test(e.message??'')))return 'Bạn chưa có quyền tra cứu nhóm dữ liệu này.';
 const validation=response?.errors?.find(e=>/^Nhập từ|^Giới hạn tra cứu/.test(e.message??''));if(validation?.message)return validation.message;
 if(error instanceof TypeError || (error instanceof Error && /Failed to fetch|NetworkError|network request failed/i.test(error.message)))return 'Không thể kết nối máy chủ. Kiểm tra kết nối rồi thử lại.';
 return 'Chưa thể tải kết quả tra cứu. Vui lòng thử lại; nếu lỗi tiếp diễn, liên hệ quản trị.';
}
export const categories=[['all','Tất cả'],['orders','Đơn hàng'],['customers','Khách hàng'],['purchases','Đơn mua'],['tracking','Vận đơn'],['packages','Kiện hàng'],['batches','Lô vận chuyển'],['finance','Tài chính'],['delivery','Giao nhận'],['support','Hỗ trợ']] as const;
export const matchLabels={exact:'Khớp chính xác',prefix:'Khớp tiền tố',partial:'Khớp từ khóa',related:'Dữ liệu liên quan'};
export const matchRank=(item:LookupItem)=>['exact','prefix','partial','related'].indexOf(item.match);
