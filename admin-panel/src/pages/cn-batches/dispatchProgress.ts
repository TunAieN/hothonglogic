import { ClientError } from "graphql-request";
import { client, getGraphqlAuthHeaders, syncGraphqlAuthToken } from "../../providers/graphqlClient";
import type { BatchDispatchProgress } from "./types";
import { crossBorderRequest } from "../../providers/crossBorderTransport";

export const dispatchProgressFields = `
  revision completed_through last_step needs_review reviewed_package_ids review_confirmed review_checks saved_at saved_by
  packing_confirmation { actor_type user_id confirmed_at reason }
  fields {
    destination_warehouse_id shipping_type packaging_type transport_container_count actual_batch_weight package_material_weight
    actual_length actual_width actual_height carrier_name transport_code route_name vehicle_plate driver_name driver_phone
    freight_cost departed_at expected_arrival_at dispatch_note packing_confirmation_reason
  }
`;

const saveMutation = `mutation SaveCnBatchDispatchProgress($id: ID!, $input: SaveCnBatchDispatchProgressInput!) {
  saveCnBatchDispatchProgress(id: $id, input: $input) { ${dispatchProgressFields} }
}`;

export async function saveDispatchProgress(id: string, input: {
  expected_revision: number; review_version: string; step: number; complete: boolean; reviewed_package_ids: string[];
  review_checks: BatchDispatchProgress["review_checks"]; fields: BatchDispatchProgress["fields"];
}, partner = false) {
  if (partner) {
    const fields = { ...input.fields };
    delete fields.freight_cost;
    return crossBorderRequest<BatchDispatchProgress>(`partner-transport/batches/${encodeURIComponent(id)}/progress`, "PUT",
      { ...input, fields }, AbortSignal.timeout(15_000));
  }
  try {
    syncGraphqlAuthToken();
    const result = await client.request<{ saveCnBatchDispatchProgress: BatchDispatchProgress }>({
      document: saveMutation, variables: { id, input }, requestHeaders: getGraphqlAuthHeaders(), signal: AbortSignal.timeout(15_000),
    });
    if (result.saveCnBatchDispatchProgress?.revision !== input.expected_revision + 1) {
      throw new Error("Missing saved progress revision");
    }
    return result.saveCnBatchDispatchProgress;
  } catch (failure) {
    const detail = failure instanceof ClientError ? failure.response.errors?.[0] : undefined;
    const code = detail?.extensions?.code;
    if (code === "CN_PACKAGE_INVALID_INPUT" || code === "CN_BATCH_FORBIDDEN" || code === "CN_BATCH_PROGRESS_CONFLICT") {
      throw new Error(detail?.message || "Tiến độ chưa được lưu.");
    }
    if (detail?.message === "Unauthenticated.") throw new Error("Phiên đăng nhập đã hết hạn.");
    throw new Error("Chưa xác nhận được kết quả lưu tiến độ. Hãy tải lại lô trước khi thử lại.");
  }
}
