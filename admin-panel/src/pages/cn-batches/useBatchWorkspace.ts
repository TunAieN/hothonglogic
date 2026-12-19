import { useEffect, useMemo, useState } from "react";
import { ClientError } from "graphql-request";
import { client, getGraphqlAuthHeaders, syncGraphqlAuthToken } from "../../providers/graphqlClient";
import { mapApiBatchToViewModel } from "./helpers";
import type { BatchApiRecord, BatchDispatchReview } from "./types";
import { dispatchProgressFields } from "./dispatchProgress";
import { crossBorderRequest } from "../../providers/crossBorderTransport";
import type { CnPackage } from "../../shared/types";

const query = `query CnBatchWorkspace($id: ID!, $detail: Boolean!) {
  cnBatch(id: $id) {
    id batch_code warehouse_id status shipping_type created_at note departed_at expected_arrival_at arrived_at
    total_packages total_weight transport_container_count actual_batch_weight handed_over_at carrier_name transport_code dispatch_note
    packaging_type package_material_weight actual_length actual_width actual_height actual_volume
    route_name vehicle_plate driver_name driver_phone partner_confirmed_at
    destination_warehouse_id destination_warehouse_name destination_warehouse { id name }
    cross_border_service_id cross_border_route { name } logistics_partner { name } created_by partner_confirmed_by handed_over_by
    warehouse { id name }
    packages {
      id warehouse_id tracking_number receiver_name weight volume actual_length actual_width actual_height status received_at package_condition
      order { order_code }
      recorded_order_kind @include(if: $detail)
      package_items { id order_item_id quantity order_item { id product_name color size } }
    }
  }
  cnBatchDispatchReview(id: $id) {
    version destination_ready issues packages { id issues warnings } destinations { id code name }
    progress { ${dispatchProgressFields} }
  }
}`;

export type PartnerBatch = {
  id: number; batch_code: string; status: BatchApiRecord["status"]; shipping_type: BatchApiRecord["shipping_type"];
  destination_warehouse_id: number; destination_warehouse_name: string; total_packages: number;
  warehouse_id: number; warehouse_name: string; route_name: string; partner_name: string; cross_border_service_id: number;
  created_by?: number; partner_confirmed_by?: number; handed_over_by?: number;
};

export function partnerBatchRecord(batch: PartnerBatch, packages: CnPackage[] = []): BatchApiRecord {
  const actorId = (id?: number) => id == null ? null : String(id);
  return {
    id: String(batch.id), batch_code: batch.batch_code, status: batch.status, shipping_type: batch.shipping_type,
    warehouse_id: String(batch.warehouse_id), warehouse: { id: String(batch.warehouse_id), name: batch.warehouse_name, code: "" },
    destination_warehouse_id: String(batch.destination_warehouse_id), destination_warehouse_name: batch.destination_warehouse_name,
    total_packages: batch.total_packages, packages, cross_border_service_id: String(batch.cross_border_service_id),
    cross_border_route: { name: batch.route_name }, logistics_partner: { name: batch.partner_name },
    created_by: actorId(batch.created_by), partner_confirmed_by: actorId(batch.partner_confirmed_by), handed_over_by: actorId(batch.handed_over_by),
  };
}

function workspaceError(error: unknown): string {
  if (error instanceof ClientError) {
    const { status, errors } = error.response;
    if (status === 401 || errors?.some(({ message }) => message === "Unauthenticated.")) {
      return "Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.";
    }
    if (status === 403 || errors?.some(({ extensions, message }) =>
      extensions?.status === 403 || message === "Bạn không có quyền thực hiện thao tác này.")) {
      return "Bạn không có quyền xem thông tin lô này.";
    }
    if (status === 429) return "Máy chủ đang giới hạn số yêu cầu. Vui lòng đợi rồi tải lại.";
    return "Máy chủ chưa trả được dữ liệu lô. Vui lòng tải lại.";
  }
  if (error instanceof TypeError) return "Không thể kết nối tới máy chủ. Vui lòng kiểm tra kết nối và tải lại.";
  return "Đã xảy ra lỗi khi tải dữ liệu lô. Vui lòng tải lại.";
}

export function useBatchWorkspace(id: string, partner = false, detail = false) {
  const [generation, setGeneration] = useState(0);
  const [result, setResult] = useState<{
    key: string; batch?: BatchApiRecord; review?: BatchDispatchReview; error?: string;
  }>();
  const key = `${id}:${generation}:${partner}`;
  useEffect(() => {
    const request = new AbortController();
    let timeout: ReturnType<typeof setTimeout> | undefined;
    // Let React clean up the development Strict Mode probe before starting a network request.
    const start = setTimeout(async () => {
      timeout = setTimeout(() => {
        request.abort();
        setResult({ key, error: "Máy chủ phản hồi quá chậm. Vui lòng tải lại." });
      }, 12_000);

      try {
        if (partner) {
          const data = await crossBorderRequest<{ batch: PartnerBatch; review: BatchDispatchReview; packages: CnPackage[] }>(
            `partner-transport/batches/${encodeURIComponent(id)}/review`, "GET", undefined, request.signal,
          );
          if (!request.signal.aborted) {
            const batch = partnerBatchRecord(data.batch, data.packages.map((pkg) => ({ ...pkg, id: String(pkg.id) })));
            const review = {
              ...data.review,
              destinations: data.review.destinations.map((row) => ({ ...row, id: String(row.id) })),
              packages: data.review.packages.map((row) => ({ ...row, id: String(row.id) })),
            };
            setResult({ key, batch, review });
          }
          return;
        }
        syncGraphqlAuthToken();
        const data = await client.request<{ cnBatch: BatchApiRecord | null; cnBatchDispatchReview: BatchDispatchReview | null }>({
          document: query, variables: { id, detail }, requestHeaders: getGraphqlAuthHeaders(),
          signal: request.signal,
        });
        if (request.signal.aborted) return;
        if (data.cnBatch && data.cnBatchDispatchReview) {
          setResult({ key, batch: data.cnBatch, review: data.cnBatchDispatchReview });
        } else {
          setResult({ key, error: data.cnBatch ? "Máy chủ chưa trả được kết quả rà soát lô." : "Không tìm thấy lô hàng." });
        }
      } catch (error) {
        if (!request.signal.aborted) setResult({ key, error: partner && error instanceof Error ? error.message : workspaceError(error) });
      } finally {
        clearTimeout(timeout);
      }
    }, 0);
    return () => {
      clearTimeout(start);
      clearTimeout(timeout);
      request.abort();
    };
  }, [detail, id, key, partner]);
  const latest = result?.key === key ? result : undefined;
  const batch = useMemo(() => latest?.batch && latest.review ? mapApiBatchToViewModel(latest.batch) : undefined, [latest]);
  return { batch, review: latest?.review, loading: !latest, error: latest?.error,
    reload: () => setGeneration((value) => value + 1) };
}
