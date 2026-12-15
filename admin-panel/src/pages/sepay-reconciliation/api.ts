import { client, syncGraphqlAuthToken } from "../../providers/graphqlClient";

export type SepayEvent = {
  id: string;
  provider_transaction_id: string;
  payment_intent_id?: string | null;
  transfer_type?: string | null;
  bank_code?: string | null;
  account_number?: string | null;
  amount_vnd?: number | null;
  reference?: string | null;
  status: string;
  reconciliation_reason?: string | null;
  attempt_count: number;
  last_attempt_at?: string | null;
  next_retry_at?: string | null;
  last_error_code?: string | null;
  last_error_message?: string | null;
  processing_history_json: string;
  occurred_at?: string | null;
  processed_at?: string | null;
  created_at: string;
  context: { transaction_type: string; customer_id?: string | null; customer_name?: string | null; voucher_id?: string | null; voucher_code?: string | null; masked_account?: string | null };
  intent?: { id: string; customer_id: string; payment_voucher_id?: string | null; reference: string; status: string; type: string; amount_vnd: number } | null;
};

export type SepaySummary = { total_count: number; total_amount: string; processed_count: number; processed_amount: string; review_count: number; received_count: number; processing_count: number; failed_count: number; retryable_count: number };
const fields = `id provider_transaction_id payment_intent_id transfer_type bank_code amount_vnd reference status reconciliation_reason attempt_count last_attempt_at next_retry_at last_error_code last_error_message processing_history_json occurred_at processed_at created_at context { transaction_type customer_id customer_name voucher_id voucher_code masked_account } intent { id customer_id payment_voucher_id reference status type amount_vnd }`;

export async function fetchSepayEvents(filter: Record<string, string>, page = 1) {
  syncGraphqlAuthToken();
  const query = `query SepayEvents($page: Int!, $first: Int!, $filter: SepayWebhookEventFilterInput) { sepayWebhookEvents(page: $page, first: $first, filter: $filter) { data { ${fields} } paginatorInfo { currentPage lastPage total } } sepayReconciliationSummary(filter: $filter) { total_count total_amount processed_count processed_amount review_count received_count processing_count failed_count retryable_count } }`;
  const result = await client.request<{ sepayWebhookEvents: { data: SepayEvent[]; paginatorInfo: { currentPage: number; lastPage: number; total: number } }; sepayReconciliationSummary: SepaySummary }>(query, { page, first: 20, filter });
  return { ...result.sepayWebhookEvents, summary: result.sepayReconciliationSummary };
}

export async function retrySepayEvent(id: string) {
  syncGraphqlAuthToken();
  const mutation = `mutation RetrySepayEvent($id: ID!) { retrySepayWebhookEvent(id: $id) { ${fields} } }`;
  const result = await client.request<{ retrySepayWebhookEvent: SepayEvent }>(mutation, { id });
  return result.retrySepayWebhookEvent;
}

/** Exact read-only navigation; native reconciliation filters and processing stay unchanged. */
export async function fetchLookupSepayEvent(id: string) {
  syncGraphqlAuthToken();
  const result = await client.request<{operationsLookupEvent: SepayEvent | null}>(
    `query LookupSepayEvent($id: ID!) { operationsLookupEvent(id: $id) { ${fields} } }`, {id},
  );
  return result.operationsLookupEvent;
}
