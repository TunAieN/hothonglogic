import { BACKEND_API_URL, getGraphqlAuthHeaders } from '../../providers/graphqlClient';

export type Band = { id?: number; min_weight: number | string; max_weight: number | string | null; price: number | string; price_type: 'fixed' | 'per_kg'; description?: string | null };
export type Rate = {
  id: number; kind: 'retail' | 'partner' | 'legacy'; name: string; status: string; display_status: string;
  service_id: number | null; service_name: string | null; route_id: number | null; route_name: string | null;
  partner_id: number | null; offering_id: number | null; partner_name: string | null; currency: string;
  pricing_basis: string | null; calculation_method: string; customer_type: string | null; warehouse_id: number | null; warehouse_name?: string | null;
  effective_from: string | null; effective_to: string | null; note: string | null; updated_at: string | null;
  editable: boolean; used: boolean; details: Band[]; is_demo?: boolean;
};
export type Workspace = {
  retail: Rate[]; partner: Rate[]; can_cost: boolean; can_write: boolean;
  services: { id: number; name: string; code: string; is_demo?: boolean }[];
  routes: { id: number; name: string; code: string; vn_warehouse_id: number; is_demo?: boolean }[];
  offerings: { id: number; partner_id: number; service_id: number; route_id: number; partner: { name: string; code: string } }[];
  customer_groups: string[];
};
export type Quote = { comparison?: { cost: string; difference: string; percent: string } | null; rate_name: string; total: number; snapshot: {
  chargeable_weight: string; calculation_method: string; unit_price: string; currency: string;
  charged_tiers?: { min_exclusive: string; max_inclusive: string | null; charged_weight: string; unit_price: string; amount_before_rounding: string }[];
} };
export type DraftPreview = Quote & { draft: true; write_performed: false; eligible_catalogue: boolean; activation_warnings: string[]; lines: {code:string;label:string;amount_vnd:number}[]; known_total_vnd:number; total_vnd:null; missing_charges:string[]; configuration:unknown; notice:string };
export type CommercialReadiness = {
  can_write?:boolean;
  cn_warehouses:{id:number;name:string}[]; partners:{id:number;name:string;code:string}[];
  public_options: unknown[];
  unpriced_options?:unknown[];
  domestic: {ready:boolean;reason:string|null;source:string;customer_fee_policy:string;address_notice:string};
  warehouses:{id:number;name:string;address:string;pickup_mapping_configured:boolean}[];
  catalogues:{services:{id:number;name:string;code:string;is_demo:boolean}[];routes:{id:number;name:string;is_demo:boolean;cn_warehouse_id:number;vn_warehouse_id:number}[];offerings:{id:number;service_id:number;route_id:number;commercial:boolean}[]};
  purchase_fee:{notice:string}; accounting:string;
};
export async function workspaceRequest<T>(path = '', body?: unknown): Promise<T> {
  const response = await fetch(`${BACKEND_API_URL}/api/shipping-rate-workspace${path ? `/${path}` : ''}`, {
    method: body ? 'POST' : 'GET', headers: { ...getGraphqlAuthHeaders(), Accept: 'application/json', 'Content-Type': 'application/json' },
    ...(body ? { body: JSON.stringify(body) } : {}),
  });
  const result = await response.json();
  if (!response.ok) throw new Error(result.errors ? Object.values(result.errors).flat().join(' ') : result.message || 'Không thể tải dữ liệu bảng giá.');
  return result;
}
