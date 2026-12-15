import { client, getGraphqlAuthHeaders, syncGraphqlAuthToken } from '../../providers/graphqlClient';
import {ClientError} from 'graphql-request';
import type { OrderItemInput } from '../../shared/types';
import type { EditContext } from './orderEditDraft';
export function orderEditError(error:unknown,fallback:string):string {
    if(error instanceof ClientError){
        const first=error.response.errors?.[0];
        const validation=first?.extensions?.validation;
        if(validation&&typeof validation==='object'){
            const detail=Object.values(validation).flat().find(value=>typeof value==='string');
            if(typeof detail==='string')return detail;
        }
        const detail=first?.message;
        if(detail && !/internal server error|unexpected error/i.test(detail))return detail;
        return fallback;
    }
    if(error instanceof SyntaxError || error instanceof TypeError)return fallback;
    return error instanceof Error?error.message:fallback;
}
export async function fetchEditContext(id: string, items?: OrderItemInput[]): Promise<EditContext> { syncGraphqlAuthToken(); const response = await client.request<{
    order: {
        edit_context: string;
    } | null;
}>(`query OrderEditContext($id: ID!, $items: [OrderItemInput!]) {order(id:$id){edit_context(items:$items)}}`, { id, items }, getGraphqlAuthHeaders()); if (!response.order)
    throw new Error('Không tìm thấy đơn hàng.'); const context = JSON.parse(response.order.edit_context) as EditContext; if (!context.revision)
    throw new Error('Dữ liệu chỉnh sửa chưa đầy đủ.'); return context; }
