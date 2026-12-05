import { gql } from "graphql-request";
import { client } from "../../providers/graphqlClient";
import dayjs from "dayjs";

// Laravel DateTime serializes UTC database timestamps without an offset.
export const rateDate = (value: string) => dayjs(/^\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d$/.test(value) ? `${value.replace(" ", "T")}Z` : value);

export type ExchangeRate = {
  id: string;
  from_currency: string;
  to_currency: string;
  rate: number;
  effective_from?: string | null;
  effective_to?: string | null;
  is_active: boolean;
  created_at?: string | null;
  updated_at?: string | null;
  creator?: { id: string; name: string } | null;
};

export type ExchangeRateInput = {
  from_currency?: string;
  to_currency?: string;
  rate: number;
  effective_from?: string | null;
  effective_to?: string | null;
  is_active?: boolean;
};

const FIELDS = `
  id
  from_currency
  to_currency
  rate
  effective_from
  effective_to
  is_active
  created_at
  updated_at
  creator { id name }
`;

export type RatePolicy = {
  provider: string; rate_type: string; adjustment_mode: string; adjustment_value: number | null;
  rounding_step: number; rounding_mode: string; effective_from: string | null; effective_to: string | null;
  max_change_percent: number | null; auto_sync: boolean; manual_approval: boolean; auto_apply: boolean;
  stale_action: string;
};
export type ReferenceRate = {
  id: string; provider: string; rate_type: string; reference_rate: number; buy_cash?: number; buy_transfer?: number; sell?: number;
  provider_updated_at: string; fetched_at: string; next_update_at?: string; eol_at?: string;
  validation_status: string; error_reason?: string; suggested_customer_rate?: number; policy_version: number;
  approved_at?: string; approved_by?: string; exchange_rate_id?: string;
};
export type SyncState = {
  ready: boolean; message?: string; policy: string; policy_version: number; policy_approved_at?: string; policy_approved_by?: string;
  active?: ExchangeRate; observations: ReferenceRate[]; runs: { id: string; provider: string; status: string; error_reason?: string; created_at: string }[];
};
const SYNC_FIELDS = `ready message policy policy_version policy_approved_at policy_approved_by
  active { ${FIELDS} }
  observations { id provider rate_type reference_rate buy_cash buy_transfer sell provider_updated_at fetched_at next_update_at eol_at
    validation_status error_reason suggested_customer_rate policy_version approved_at approved_by exchange_rate_id }
  runs { id provider status error_reason created_at }`;
export const fetchSyncState = async () => (await client.request<{ exchangeRateSyncState: SyncState }>(`query { exchangeRateSyncState { ${SYNC_FIELDS} } }`)).exchangeRateSyncState;
export async function rateSyncAction(action: "sync" | "save" | "approvePolicy" | "apply", variables: Record<string, unknown> = {}) {
  const operations = {
    sync: [``, `syncExchangeRateReferences`],
    save: [`($settings: String!, $version: Int!)`, `saveExchangeRatePolicy(settings: $settings, version: $version)`],
    approvePolicy: [`($version: Int!)`, `approveExchangeRatePolicy(version: $version)`],
    apply: [`($id: ID!, $version: Int!)`, `approveExchangeRateReference(id: $id, version: $version)`],
  };
  const [args, field] = operations[action];
  const result = await client.request<{ result: SyncState }>(`mutation ${args} { result: ${field} { ${SYNC_FIELDS} } }`, variables);
  return result.result;
}

export const fetchExchangeRates = async () => {
  const query = gql`
    query ExchangeRates {
      exchangeRates(first: 100) { data { ${FIELDS} } }
    }
  `;
  const response = await client.request<{ exchangeRates: { data: ExchangeRate[] } }>(query);
  return response.exchangeRates.data;
};

export const createExchangeRate = async (input: ExchangeRateInput) => {
  const mutation = gql`
    mutation CreateExchangeRate($input: ExchangeRateInput!) {
      createExchangeRate(input: $input) { ${FIELDS} }
    }
  `;
  const response = await client.request<{ createExchangeRate: ExchangeRate }>(mutation, { input });
  return response.createExchangeRate;
};

export const activateExchangeRate = async (id: string) => {
  const mutation = gql`
    mutation ActivateExchangeRate($id: ID!) {
      activateExchangeRate(id: $id) { ${FIELDS} }
    }
  `;
  const response = await client.request<{ activateExchangeRate: ExchangeRate }>(mutation, { id });
  return response.activateExchangeRate;
};

export const deactivateExchangeRate = async (id: string) => {
  const mutation = gql`
    mutation DeactivateExchangeRate($id: ID!) {
      deactivateExchangeRate(id: $id) { ${FIELDS} }
    }
  `;
  const response = await client.request<{ deactivateExchangeRate: ExchangeRate }>(mutation, { id });
  return response.deactivateExchangeRate;
};
