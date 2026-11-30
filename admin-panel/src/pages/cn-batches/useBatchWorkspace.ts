import { useEffect, useMemo, useState } from "react";
import { ClientError } from "graphql-request";
import { client, getGraphqlAuthHeaders, syncGraphqlAuthToken } from "../../providers/graphqlClient";
import { mapApiBatchToViewModel } from "./helpers";
import type { BatchApiRecord, BatchDispatchReview } from "./types";
import { dispatchProgressFields } from "./dispatchProgress";

const query = `query CnBatchWorkspace($id: ID!) {
  cnBatch(id: $id) {
    id batch_code warehouse_id status shipping_type created_at note departed_at expected_arrival_at arrived_at
    total_packages total_weight transport_container_count actual_batch_weight handed_over_at carrier_name transport_code dispatch_note
    destination_warehouse_id destination_warehouse_name destination_warehouse { id name }
    warehouse { id name }
    packages {
      id warehouse_id tracking_number receiver_name weight volume status received_at package_condition
      order { order_code }
      package_items { id order_item_id quantity order_item { id product_name color size } }
    }
  }
  cnBatchDispatchReview(id: $id) {
    version destination_ready issues packages { id issues warnings } destinations { id code name }
    progress { ${dispatchProgressFields} }
  }
}`;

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

export function useBatchWorkspace(id: string) {
  const [generation, setGeneration] = useState(0);
  const [result, setResult] = useState<{
    key: string; batch?: BatchApiRecord; review?: BatchDispatchReview; error?: string;
  }>();
  const key = `${id}:${generation}`;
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
        syncGraphqlAuthToken();
        const data = await client.request<{ cnBatch: BatchApiRecord | null; cnBatchDispatchReview: BatchDispatchReview | null }>({
          document: query, variables: { id }, requestHeaders: getGraphqlAuthHeaders(),
          signal: request.signal,
        });
        if (request.signal.aborted) return;
        if (data.cnBatch && data.cnBatchDispatchReview) {
          setResult({ key, batch: data.cnBatch, review: data.cnBatchDispatchReview });
        } else {
          setResult({ key, error: data.cnBatch ? "Máy chủ chưa trả được kết quả rà soát lô." : "Không tìm thấy lô hàng." });
        }
      } catch (error) {
        if (!request.signal.aborted) setResult({ key, error: workspaceError(error) });
      } finally {
        clearTimeout(timeout);
      }
    }, 0);
    return () => {
      clearTimeout(start);
      clearTimeout(timeout);
      request.abort();
    };
  }, [id, key]);
  const latest = result?.key === key ? result : undefined;
  const batch = useMemo(() => latest?.batch && latest.review ? mapApiBatchToViewModel(latest.batch) : undefined, [latest]);
  return { batch, review: latest?.review, loading: !latest, error: latest?.error,
    reload: () => setGeneration((value) => value + 1) };
}
