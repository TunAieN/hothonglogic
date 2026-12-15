import { client, getGraphqlAuthHeaders, syncGraphqlAuthToken } from '../../providers/graphqlClient';

export type Recipient = { id: string; code: string; name: string };
export type Context = { kind: string; id: string; code: string; customers: Recipient[] };
export type Catalog = { types: { key: string; label: string }[]; templates: { id: string; type: string; title: string; body: string }[] };
export type Draft = { customer_ids: number[]; type: string; title: string; body: string; priority: string; context_kind?: string; context_id?: number };
export type Preview = { token: string; recipients: Recipient[]; title: string; body: string; type: string; priority: string; action_url?: string; context?: Context };
export type HistoryRow = { id: string; title: string; body: string; type: string; status: string; customer?: Recipient; sender: string; source: string; priority: string; sent_at?: string; read_at?: string; action_url?: string; context_kind?: string; context_id?: string };
export type History = { total: number; stats: { total: number; sent: number; read: number; unread: number; failed: number }; rows: HistoryRow[] };
export type Filters = { page?: number; search?: string; type?: string; source?: string; priority?: string; read?: string; sender_id?: number; customer_id?: number; from?: string; to?: string };

async function request<T>(document: string, variables = {}): Promise<T> {
  syncGraphqlAuthToken();
  return client.request<T>({ document, variables, requestHeaders: getGraphqlAuthHeaders() });
}
export const api = {
  audience: async (filters: { all?: boolean; status?: string; vip_tier_id?: number }) => (await request<{ customerMessagingAudience: Recipient[] }>('query($filters:MessagingAudience!){customerMessagingAudience(filters:$filters){id code name}}', { filters })).customerMessagingAudience,
  saveTemplate: async (input: { id?: number; type: string; title: string; body: string }) => (await request<{ saveCustomerMessageTemplate: Catalog['templates'][number] }>('mutation($input:MessagingTemplateInput!){saveCustomerMessageTemplate(input:$input){id type title body}}', { input })).saveCustomerMessageTemplate,
  catalog: async () => (await request<{ customerMessagingCatalog: Catalog }>('query {customerMessagingCatalog {types{key label} templates{id type title body}}}')).customerMessagingCatalog,
  customers: async (term: string) => (await request<{ customerMessagingCustomers: Recipient[] }>('query($term:String!){customerMessagingCustomers(term:$term){id code name}}', { term })).customerMessagingCustomers,
  context: async (kind: string, id: string) => (await request<{ customerMessagingContext: Context }>('query($kind:String!,$id:ID!){customerMessagingContext(kind:$kind,id:$id){kind id code customers{id code name}}}', { kind, id })).customerMessagingContext,
  preview: async (input: Draft) => (await request<{ previewCustomerMessage: Preview }>('mutation($input:MessagingInput!){previewCustomerMessage(input:$input){token title body type priority action_url recipients{id code name} context{kind id code}}}', { input })).previewCustomerMessage,
  send: async (token: string, key: string, offset = 0) => (await request<{ sendCustomerMessage: { customer_id: string; id?: string; status: string; error?: string }[] }>('mutation($token:String!,$key:String!,$offset:Int!){sendCustomerMessage(token:$token,key:$key,offset:$offset){customer_id id status error}}', { token, key, offset })).sendCustomerMessage,
  history: async (filters: Filters) => (await request<{ customerMessagingHistory: History }>('query($filters:MessagingFilters){customerMessagingHistory(filters:$filters){total stats{total sent read unread failed} rows{id title body type status customer{id code name} sender source priority sent_at read_at action_url context_kind context_id}}}', { filters })).customerMessagingHistory,
};
export function errorMessage(error: unknown): string {
  const response = (error as { response?: { errors?: { message?: string; extensions?: { validation?: Record<string, string[]> } }[] } })?.response;
  const validation = response?.errors?.flatMap(e => Object.values(e.extensions?.validation ?? {}).flat());
  return validation?.length ? validation.join(' ') : response?.errors?.[0]?.message || (error instanceof Error ? error.message : 'Không thể thực hiện. Vui lòng thử lại.');
}
export const priorityLabels: Record<string, string> = { normal: 'Thông thường', important: 'Quan trọng', urgent: 'Khẩn cấp' };
export const typeLabels: Record<string, string> = { order: 'Đơn hàng', purchase: 'Mua hàng', deposit: 'Đặt cọc', payment: 'Thanh toán', cn_warehouse: 'Kho Trung Quốc', vn_warehouse: 'Kho Việt Nam', delivery: 'Giao nhận', information: 'Bổ sung thông tin', support: 'Hỗ trợ', general: 'Thông báo chung', deposit_requested: 'Yêu cầu đặt cọc', deposit_paid: 'Đã xác nhận đặt cọc', deposit_reminder: 'Nhắc đặt cọc', deposit_reconciliation: 'Đối soát đặt cọc', voucher_payment_requested: 'Yêu cầu thanh toán', voucher_paid: 'Đã xác nhận thanh toán', voucher_reconciliation: 'Đối soát thanh toán', checkout_voucher_issued: 'Phát hành phiếu', pickup_warehouse_confirmation: 'Xác nhận kho nhận', support_case_updated: 'Cập nhật hỗ trợ' };

export function pageContext(pathname: string, search: string): { kind: string; id: string } | undefined {
  const patterns: [RegExp, string][] = [
    [/^\/customers\/show\/(\d+)\/?$/, 'customers'], [/^\/orders\/(?:show|edit)\/(\d+)\/?$/, 'orders'],
    [/^\/payment-vouchers\/(?:show\/)?(\d+)\/?$/, 'vouchers'], [/^\/shipping\/tasks\/(\d+)\/?$/, 'tasks'],
    [/^\/shipping\/slips\/(\d+)\/?$/, 'slips'],
  ];
  for (const [pattern, kind] of patterns) { const match = pathname.match(pattern); if (match) return { kind, id: match[1] }; }
  const params = new URLSearchParams(search);
  const support = params.get('case');
  if (support && /^\d+$/.test(support) && /^\/(customer-support|incident-management)/.test(pathname)) return { kind: 'support', id: support };
  return undefined;
}
