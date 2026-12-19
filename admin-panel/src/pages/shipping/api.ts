import { ClientError } from "graphql-request";
import { client, syncGraphqlAuthToken } from "../../providers/graphqlClient";
import type {
  CreateShippingTaskInput,
  ExportSlip,
  ExportSlipFilter,
  ExportSlipPage,
  ShippingQueueFilter,
  ShippingQueueOrder,
  ShippingQueuePage,
  ShippingTask,
  ShippingTaskFilter,
  ShippingTaskOptions,
  ShippingTaskPage,
  ShippingTaskGhnPreview,
  ShippingTaskContext,
} from "./types";

const PAGINATOR_FIELDS = "currentPage lastPage perPage total firstItem lastItem";
const QUEUE_FIELDS = `
  id order_code tracking_numbers customer_name customer_phone customer_address carrier payment_date
  package_count total_weight settled_value total_value status
  packages { id tracking_number length width height weight payment_status dispatch_method remaining_vnd payment_voucher_id cod_held_vnd can_dispatch dispatch_reason dispatch_warehouse receive_method receive_warehouse_id customer_id voucher_code payment_plan paid_vnd }
`;
const TASK_FIELDS = `
  id task_code export_slip_id export_code delivery_staff_id delivery_staff_name delivery_staff_phone carrier_code carrier_name warehouse_name
  order_count total_packages total_weight total_value created_at scheduled_delivery_date status dispatch_phase
  note service_type delivery_method estimated_shipping_fee cod_amount transport_note
  orders { id order_code customer_name package_count total_weight total_value settled_total }
`;
const TASK_DETAIL_FIELDS = `
  pickup_detail { warehouse_id can_collect can_invoice updated_at warehouse_address vouchers { bank_review receipts { code method amount at actor } id code subtotal deposit credit paid remaining status approval } }
  ${TASK_FIELDS}
  dispatch_outcome { id tracking_number status reason }
  financials { product_total purchase_fee_total weight_shipping_total domestic_shipping_total surcharge_total settled_total cod_amount remaining_amount status }
  delivery_address { receiver_name receiver_phone province_code province_name district_code district_name ward_code ward_name address_line full_address }
  ghn { mode service_name collected_fee current_fee fee_difference fee_status }
  shipment { exists carrier_order_id tracking_number status }
`;
const SLIP_FIELDS = `
  id export_code task_id task_code status created_at scheduled_delivery_date creator_name
  delivery_staff_name delivery_staff_phone carrier_code carrier_name warehouse_name warehouse_address note order_count total_packages total_weight total_value
`;

const request = async <T, V extends Record<string, unknown>>(query: string, variables: V) => {
  syncGraphqlAuthToken();
  return client.request<T>(query, variables as never);
};

export const shippingErrorMessage = (error: unknown) => {
  if (error instanceof ClientError) {
    const graphError = error.response.errors?.[0];
    const validation = graphError?.extensions?.validation as Record<string, string[]> | undefined;
    const firstValidation = validation ? Object.values(validation).flat()[0] : undefined;
    return firstValidation || graphError?.message || "Không thể xử lý yêu cầu xuất hàng.";
  }
  return error instanceof Error ? error.message : "Không thể xử lý yêu cầu xuất hàng.";
};

export const fetchShippingQueue = async (page: number, first: number, filter: ShippingQueueFilter) => {
  const query = `query ShippingQueue($page: Int!, $first: Int!, $filter: ShippingQueueFilterInput) {
    shippingQueueOrders(page: $page, first: $first, filter: $filter) {
      data { ${QUEUE_FIELDS} }
      stats { total_orders total_packages dispatchable_packages total_weight total_value }
      paginatorInfo { ${PAGINATOR_FIELDS} }
    }
  }`;
  const response = await request<{ shippingQueueOrders: ShippingQueuePage }, { page: number; first: number; filter: ShippingQueueFilter }>(query, { page, first, filter });
  return response.shippingQueueOrders;
};

export const fetchShippingQueueOptions = async (orderIds: string[]) => {
  const query = `query ShippingQueueOptions($orderIds: [ID!]!) {
    shippingQueueOrderOptions(order_ids: $orderIds) { ${QUEUE_FIELDS} }
  }`;
  const response = await request<{ shippingQueueOrderOptions: ShippingQueueOrder[] }, { orderIds: string[] }>(query, { orderIds });
  return response.shippingQueueOrderOptions;
};

export const fetchShippingTaskOptions = async () => {
  const query = `query ShippingTaskOptions {
    shippingTaskOptions {
      deliveryStaff { id name phone }
      warehouses { id name address }
      carriers { code name }
    }
  }`;
  const response = await request<{ shippingTaskOptions: ShippingTaskOptions }, Record<string, never>>(query, {});
  return response.shippingTaskOptions;
};

export const fetchShippingTaskContext = async (orderIds: string[]) => {
  const query = `query ShippingTaskContext($ids: [ID!]!) {
    shippingTaskContext(order_ids: $ids) {
      warehouse { id name address }
      warehouse_error shop_id package_count total_weight
      packages { id tracking_number weight length width height }
      payments {
        voucher_code voucher_status method status remaining_vnd approved_cod_vnd paid_vnd held_cod_vnd reason delivery_method domestic_fee_vnd
        address { receiver_name receiver_phone province_code province_name district_code district_name ward_code ward_name address_line full_address }
      }
    }
  }`;
  const response = await request<{ shippingTaskContext: ShippingTaskContext }, { ids: string[] }>(query, { ids: orderIds });
  return response.shippingTaskContext;
};

export const fetchShippingTaskGhnPreview = async (orderIds: string[], serviceId?: number, checkOnly = false) => {
  const query = `query ShippingTaskGhnPreview($input: ShippingTaskGhnPreviewInput!) {
    shippingTaskGhnPreview(input: $input) {
      mode validation_status can_create_ghn_order ghn_blocking_reasons carrier_code carrier_name service_id service_type_id service_name
      services { service_id service_type_id service_name }
      warehouse { id name address }
      delivery_request_id
      address { receiver_name receiver_phone province_code province_name district_code district_name ward_code ward_name address_line full_address }
      package_count total_weight length width height settled_value collected_fee current_fee fee_difference fee_status cod_amount estimated_delivery_at
    }
  }`;
  const input = { order_ids: orderIds, ...(serviceId ? { service_id: serviceId } : {}), check_only: checkOnly };
  const response = await request<{ shippingTaskGhnPreview: ShippingTaskGhnPreview }, { input: typeof input }>(query, { input });
  return response.shippingTaskGhnPreview;
};

type ShippingCreationResult = {
  message: string;
  recovered: boolean;
  task: ShippingTask;
  ghn_order_code: string | null;
  ghn_error: string | null;
  ghn_label: { carrier_status?: string | null; created_at?: string | null; create_fee_vnd?: number | null; cod_vnd?: number | null } | null;
};
const CREATION_FIELDS = `message recovered ghn_order_code ghn_error
  ghn_label { carrier_status created_at create_fee_vnd cod_vnd }
  task { ${TASK_DETAIL_FIELDS} }`;

export type ShippingDispatchDraft = {
  id: string; state: string; task_id?: string; client_order_code: string; order_code?: string; error?: string;
  carrier_status?: string; created_at?: string; create_fee_vnd?: number; soc_fee_vnd?: number; fee_difference_vnd?: number; cod_vnd?: number;
  weight?: number; chargeable_weight_g?: number; length?: number; width?: number; height?: number; expected_delivery_at?: string; input: string;
  shop_id: string; pickup_address?: string; recipient_name?: string; recipient_phone?: string; recipient_address?: string;
  recipient_district?: string; recipient_ward?: string;
};
const DRAFT_FIELDS = "id state task_id client_order_code order_code carrier_status created_at create_fee_vnd soc_fee_vnd fee_difference_vnd cod_vnd weight chargeable_weight_g length width height expected_delivery_at error input shop_id pickup_address recipient_name recipient_phone recipient_address recipient_district recipient_ward";
export const fetchShippingDispatchDraft = async (ids: string[]) =>
  (await request<{ shippingDispatchDraft: ShippingDispatchDraft | null }, { ids: string[] }>(
    `query DispatchDraft($ids: [ID!]!) { shippingDispatchDraft(order_ids: $ids) { ${DRAFT_FIELDS} } }`, { ids },
  )).shippingDispatchDraft;

export const issueShippingDispatchDraft = async (input: CreateShippingTaskInput, retry = false) =>
  (await request<{ issueShippingDispatchDraft: ShippingDispatchDraft }, { input: CreateShippingTaskInput; retry: boolean }>(
    `mutation IssueDispatchDraft($input: CreateShippingTaskInput!, $retry: Boolean!) { issueShippingDispatchDraft(input: $input, retry: $retry) { ${DRAFT_FIELDS} } }`, { input, retry },
  )).issueShippingDispatchDraft;

export const finishShippingDispatchDraft = async (id: string, date?: string) =>
  (await request<{ finishShippingDispatchDraft: ShippingCreationResult }, { id: string; date?: string }>(
    `mutation FinishDispatchDraft($id: ID!, $date: String) { finishShippingDispatchDraft(id: $id, planned_date: $date) { ${CREATION_FIELDS} } }`, { id, date },
  )).finishShippingDispatchDraft;

export const cancelShippingDispatchDraft = async (id: string) =>
  (await request<{ cancelShippingDispatchDraft: ShippingDispatchDraft }, { id: string }>(
    `mutation CancelDispatchDraft($id: ID!) { cancelShippingDispatchDraft(id: $id) { ${DRAFT_FIELDS} } }`, { id },
  )).cancelShippingDispatchDraft;

export const createShippingTask = async (input: CreateShippingTaskInput) => {
  const mutation = `mutation CreateShippingTask($input: CreateShippingTaskInput!) {
    createShippingTask(input: $input) { ${CREATION_FIELDS} }
  }`;
  const response = await request<{ createShippingTask: ShippingCreationResult }, { input: CreateShippingTaskInput }>(mutation, { input });
  return response.createShippingTask;
};

export const fetchShippingTaskCreationResult = async (key: string) => {
  const query = `query ShippingTaskCreationResult($key: String!) {
    shippingTaskCreationResult(confirmation_key: $key) { ${CREATION_FIELDS} }
  }`;
  return (await request<{ shippingTaskCreationResult: ShippingCreationResult | null }, { key: string }>(query, { key })).shippingTaskCreationResult;
};

export const printShippingTaskGhnLabel = async (id: string) => {
  const mutation = `mutation PrintShippingTaskGhnLabel($id: ID!) {
    manageGhnTaskStagingLabel(task_id: $id, action: "print", confirmed: false) { print_url }
  }`;
  return (await request<{ manageGhnTaskStagingLabel: { print_url: string } }, { id: string }>(mutation, { id })).manageGhnTaskStagingLabel.print_url;
};

export const fetchShippingTasks = async (page: number, first: number, filter: ShippingTaskFilter) => {
  const query = `query ShippingTasks($page: Int!, $first: Int!, $filter: ShippingTaskFilterInput) {
    shippingTasks(page: $page, first: $first, filter: $filter) {
      data { ${TASK_FIELDS} }
      stats { total_tasks preparing ready_for_pickup in_transit completed cancelled }
      paginatorInfo { ${PAGINATOR_FIELDS} }
    }
  }`;
  const response = await request<{ shippingTasks: ShippingTaskPage }, { page: number; first: number; filter: ShippingTaskFilter }>(query, { page, first, filter });
  return response.shippingTasks;
};

export const fetchShippingTask = async (id: string) => {
  const query = `query ShippingTask($id: ID!) { shippingTask(id: $id) { ${TASK_DETAIL_FIELDS} } }`;
  const response = await request<{ shippingTask: ShippingTask }, { id: string }>(query, { id });
  return response.shippingTask;
};

export const updateShippingTaskStatus = async (id: string, status: string, details?: { reason?: string; note?: string; warehouseConfirmed: boolean }) => {
  const mutation = `mutation UpdateShippingTaskStatus($id: ID!, $status: String!, $reason: String, $note: String, $warehouseConfirmed: Boolean) {
    updateShippingTaskStatus(id: $id, status: $status, reason: $reason, note: $note, warehouse_confirmed: $warehouseConfirmed) {
      ${TASK_FIELDS} dispatch_outcome { id tracking_number status reason }
    }
  }`;
  const variables = { id, status, ...details };
  const response = await request<{ updateShippingTaskStatus: ShippingTask }, typeof variables>(mutation, variables);
  return response.updateShippingTaskStatus;
};

export const updateShippingTaskPackages = (id: string, action: string, packageIds: string[], evidence: string, inspectionPassed: boolean) => request(
  `mutation UpdateShippingPackages($id: ID!, $action: String!, $packageIds: [ID!]!, $evidence: String, $inspectionPassed: Boolean) {
    updateShippingTaskPackages(id: $id, action: $action, package_ids: $packageIds, evidence: $evidence, inspection_passed: $inspectionPassed) { id status }
  }`, { id, action, packageIds, evidence, inspectionPassed },
);

export const fetchExportSlips = async (page: number, first: number, filter: ExportSlipFilter) => {
  const query = `query ExportSlips($page: Int!, $first: Int!, $filter: ExportSlipFilterInput) {
    exportSlips(page: $page, first: $first, filter: $filter) {
      data { ${SLIP_FIELDS} }
      stats { total_slips total_packages total_weight total_value }
      paginatorInfo { ${PAGINATOR_FIELDS} }
    }
  }`;
  const response = await request<{ exportSlips: ExportSlipPage }, { page: number; first: number; filter: ExportSlipFilter }>(query, { page, first, filter });
  return response.exportSlips;
};

export const fetchExportSlip = async (id: string) => {
  const query = `query ExportSlip($id: ID!) {
    exportSlip(id: $id) {
      ${SLIP_FIELDS}
      customers { order_code name phone address }
      orders { id order_code customer_name package_count total_weight total_value }
      packages { id tracking_number order_id order_code customer_name customer_phone length width height weight value dispatch_status }
      service_type delivery_method transport_note
      payment { status paid_package_count total_package_count paid_at payment_method transaction_code bank_name confirmed_by paid_amount voucher_codes settled_total remaining_amount }
      financials { product_total purchase_fee_total weight_shipping_total domestic_shipping_total surcharge_total settled_total deposit_applied customer_credit_applied payment_after_deposit paid_amount cod_amount remaining_amount status }
      delivery_address { receiver_name receiver_phone province_code province_name district_code district_name ward_code ward_name address_line full_address }
      ghn { mode service_id service_name package_count total_weight length width height collected_fee current_fee fee_difference fee_status }
      shipment { exists carrier_order_id tracking_number status }
      history { id action from_status to_status actor_name created_at package_ids evidence reason note }
    }
  }`;
  const response = await request<{ exportSlip: ExportSlip }, { id: string }>(query, { id });
  return response.exportSlip;
};

export type PickupQr = {
  reference:string; amount_vnd:number; expires_at:string; qr_url:string;
  bank:{name:string; account_number:string; account_holder:string};
};

export async function finalizePickup(task:string,warehouse:string,version:number) {
  const variables={task,warehouse,version:String(version),confirmed:true};
  return (await request<{finalizePickup:string},typeof variables>(
    `mutation FinalizePickup($task:ID!,$warehouse:ID!,$version:ID!,$confirmed:Boolean!){
      finalizePickup(task:$task,warehouse:$warehouse,version:$version,confirmed:$confirmed)
    }`,variables)).finalizePickup;
}

export async function pickupDraft(task:string,warehouse:string,form?:unknown) {
  const variables={task,warehouse,input:form ? JSON.stringify(form) : undefined};
  return (await request<{pickupDraft:string},typeof variables>(
    `mutation PickupDraft($task:ID!,$warehouse:ID!,$input:String){
      pickupDraft(task:$task,warehouse:$warehouse,input:$input)
    }`,variables)).pickupDraft;
}

export async function verifyPass(task:string, warehouse:string, code?:string) {
  const variables={task,warehouse,code};
  return (await request<{verifyPickupPass:{status:string;seconds:number}},typeof variables>(
    `mutation VerifyPass($task:ID!,$warehouse:ID!,$code:String){
       verifyPickupPass(task:$task,warehouse:$warehouse,code:$code){status seconds}
     }`,variables)).verifyPickupPass;
}

export async function collectPickup(input: {
  task:string; warehouse:string; voucher:string; method:"CASH"|"VIETQR"; key:string;
  expected:number; amount:number; note?:string;
}) {
  const mutation = `mutation CollectPickup($input: PickupTenderInput!) {
    collectPickup(input:$input) {
      remaining qr { reference amount_vnd expires_at qr_url bank { name account_number account_holder } }
    }
  }`;
  return (await request<{collectPickup:{remaining:number;qr:PickupQr|null}}, {input:typeof input}>(mutation, {input})).collectPickup;
}
