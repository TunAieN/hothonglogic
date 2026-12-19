import { BACKEND_API_URL, client, getGraphqlAuthHeaders } from '../../providers/graphqlClient';
import { supportQaHeaders } from '../support-center/qaContextState';

export async function consignmentApi<T>(path: string, data?: unknown): Promise<T> {
  const canonicalPath = path.replace(/^\/(?=\?|$)/, '');
  const response = await fetch(`${BACKEND_API_URL}/api/consignment-operations${canonicalPath}`, { method: data === undefined ? 'GET' : 'POST',
    headers: { Accept: 'application/json', ...getGraphqlAuthHeaders(), ...supportQaHeaders(), ...(data instanceof FormData ? {} : { 'Content-Type': 'application/json' }) },
    ...(data === undefined ? {} : { body: data instanceof FormData ? data : JSON.stringify(data) }) });
  const result = await response.json();
  if (!response.ok) throw new Error(result.message || 'Chưa thể xử lý nghiệp vụ ký gửi.');
  return result;
}

export type Package = { id: number; tracking_number: string; warehouse_id: number; package_items: { order_item_id: number; quantity: number }[] };
export type FeeConsent = {
  status: 'draft' | 'pending' | 'accepted' | 'rejected';
  old_basis: string; new_basis: string; reason: string; measurement: Measurements;
  amount_vnd: number; total_vnd: number; staff?: string; sent_at?: string; response_reason?: string;
  fingerprint?: string; support_case_id?: number; support_case_code?: string;
};
export type FeeConsentEvent = {
  id: number; status: 'sent' | 'accepted' | 'rejected'; at: string; staff?: string;
  basis?: string; amount_vnd?: number | null; response_reason?: string;
};
export type Task = { fee_consent?: FeeConsent | null; fee_consent_history?: FeeConsentEvent[]; id: number; cn_package_id: number; status: string; amount_vnd?: number; actual_quantity?: string; note?: string; evidence?: string[]; pending_evidence?: string[]; performer?: string; completed_at?: string; pricing?: { status: string; reasons: string[] }; calculation_snapshot?: { work_confirmed_at?: string; warehouse_only_finance_pending?: boolean; measurement_stage?: string; measurement_input?: Measurements | null;
    price?: { rules?: { measurement_basis?: string } }; rules?: { pricing_policy?: string; combination?: string }; components?: { basis_unit: string; amount_vnd: string }[] } };
export type Measurements = Partial<Record<'weight_kg' | 'length_cm' | 'width_cm' | 'height_cm' | 'volume_m3' | 'volumetric_kg' | 'chargeable_kg', string | number | null>>;
export type AssemblyPackage = {
  id: number; tracking_id: number | null; code: string; status: 'incident' | 'verify' | 'service' | 'measure' | 'finish' | 'intake_missing' | 'done';
  expected: Record<number, number>; actual: Record<number, number>; verified: Record<number, number>;
  verification?: { verified_at: string; evidence: string }; received_at: string; receiver?: string;
  intake: Measurements; final?: Measurements; needs_measurement: boolean; completed_at?: string; wood_waits_for_shock?: boolean;
  uses_receiving_measurements?: boolean; wood_task_id?: number | null; after_wood?: Measurements | null; freight_stage?: string;
};
export type ConsignmentAssembly = {
  trackings: { id: number; code: string; expected: number; verified: number; short: number; complete: boolean; products: string[]; package_ids: number[] }[];
  tracking_total: number; tracking_complete: number; package_total: number; package_complete: number;
  declared_quantity: number; verified_quantity: number; processed: boolean; incident: boolean;
  status: 'incident' | 'done' | 'received' | 'assembling' | 'waiting'; packages: AssemblyPackage[];
};
export type StorageRow = { cn_package_id: number; vn_package_id: number | null; site: string; received_at: string; storage_days: number; free_until: string | null; state: string; fee_vnd: number | null; fee_notice: string };
export type ProposalOption = { service_id: number; rate_card_id: number; name: string; version: number };
export type Detail = { deposit_required?: boolean; order: { id: number; order_code: string; service_order_kind: 'purchase' | 'consignment'; status: string; created_at: string; items: { id: number; product_name: string; quantity: number; product_link?: string; seller?: string; color?: string; size?: string }[]; cn_packages: Package[]; customer: { name: string; code: string } }; storage?: StorageRow[]; service_proposal_options?: ProposalOption[]; readiness: { assembly?: ConsignmentAssembly; received_all: boolean; ready_for_dispatch?: boolean; ready_for_deposit: boolean; reasons: string[]; items: { id: number; name: string; expected: number; verified: number }[] }; services: { id: number; status: string; scope: 'order' | 'items'; item_ids: number[]; price_snapshot: { name: string; code: string; rules?: { measurement_basis?: string } }; tasks: Task[] }[]; measurements: { id: number; cn_package_id: number; stage: string; service_task_id?: number; weight_kg: string; volume_m3: string; chargeable_kg: string; measured_at: string }[] };
export type DepositQuote = { route_name: string; transport_service_name: string; cn_warehouse_name: string; vn_warehouse_name: string; order_code: string; customer_name: string; customer_code: string; scope_hash: string; quote_hash: string; shipping_total_vnd: number; deposit_amount_vnd: number; remaining_shipping_vnd: number; policy: { vip_name: string; percent: string }; packages: { cn_package_id: number; tracking_number: string; actual_kg: string; volumetric_kg: string; chargeable_kg: string; unit_price_vnd: string; shipping_fee_vnd: number }[] };
export type Warehouse = { id: number; name: string; consignment_enabled: boolean; consignment_address_fields: Record<string, string> | null };

export type ConsignmentItemDetails = {
  delivery_address?: NonNullable<import('../../shared/types').Order['deliveryRequest']>['address'];
  batch_block_reason?: string | null;
  has_paid_shipping_advance?: boolean;
  declared_items?: { order_item_id: number; category?: string; sku?: string; has_image?: boolean; declared_value?: string | null; declared_currency?: string | null; unit_cny?: string | null; unit_vnd?: string | null; total_cny?: string | null; total_vnd?: string | null; declared_trackings?: { code: string; quantity: number }[] }[];
  trackings?: ConsignmentTrackingRow[];
  declared_totals?: { amount: string; currency: string }[];
  freight_preview?: { status: string; reason?: string; notice?: string; quote?: { shipping_total_vnd: number; packages: { cn_package_id: number; measurement_stage: string; chargeable_kg: string; shipping_fee_vnd: number }[] } };
  finance_hold?: boolean;
  pilot_warehouse_work_packages?: number[];
  can_confirm_service_cost?: boolean;
  archive_notice?: string;
  can_edit_trackings?: boolean;
  tracking_revision?: string;
  shipping?: { cn?: string; vn?: string; route?: string; service?: string; departed: boolean; arrived_vn: boolean };
  financial?: { shipping_total_vnd: number | null; zero_deposit: boolean; vouchers: Array<{ id: number; voucher_code: string; voucher_type: string; status: string; total_amount: number; paid_amount: number; cancelled_at?: string }> };
  history?: { id: number; action: string; at: string; actor?: string; reason?: string }[];
};

export type ConsignmentTrackingRow = {
  id: number;
  tracking_number: string;
  carrier?: string;
  status?: string;
  created_at?: string;
  note?: string;
  tracking_items?: Array<{order_item_id: number; quantity: number}>;
};

export type ConsignmentTrackingInput = {
  id?: number;
  tracking_number: string;
  carrier?: string;
  items: Array<{order_item_id: number; quantity: number}>;
};

export async function replaceConsignmentTrackings(orderId: number, revision: string, reason: string, trackings: ConsignmentTrackingInput[]) {
  await client.request(
    'mutation ($order: ID!, $input: ConsignmentTrackingReplaceInput!) { replaceConsignmentTrackings(order_id: $order, input: $input) }',
    { order: orderId, input: { revision, reason, trackings } },
    { ...getGraphqlAuthHeaders(), ...supportQaHeaders() },
  );
}

export async function consignmentProductImage(order: number, item: number): Promise<string> {
  const response = await fetch(`${BACKEND_API_URL}/api/consignment-operations/orders/${order}?image_item=${item}`, {
    headers: { ...getGraphqlAuthHeaders(), ...supportQaHeaders() }, cache: 'no-store',
  });
  if (!response.ok) throw new Error('Không thể mở ảnh chính của sản phẩm.');
  return URL.createObjectURL(await response.blob());
}

export async function consignmentEvidence(task: number, index: number): Promise<string> {
  const response = await fetch(`${BACKEND_API_URL}/api/consignment-operations/tasks/${task}/evidence/${index}`, {
    headers: { ...getGraphqlAuthHeaders(), ...supportQaHeaders() }, cache: 'no-store',
  });
  if (!response.ok) throw new Error('Không thể mở ảnh bằng chứng.');
  return URL.createObjectURL(await response.blob());
}
