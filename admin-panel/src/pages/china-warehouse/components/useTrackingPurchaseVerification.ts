import { useEffect, useState } from "react";
import { client, getGraphqlAuthHeaders, syncGraphqlAuthToken } from "../../../providers/graphqlClient";
import type { ChinaWarehousePackage } from "../types";

export type Purchase = {
  id: string;
  code: string;
  shop?: string | null;
  items: { order_item_id: string; name?: string | null; variant: string; quantity: number }[];
};

type Review = {
  quantities: { order_item_id: string; checked_elsewhere: number; remaining: number; purchased_quantity: number; eligible: boolean }[];
  status: "no_items" | "linked" | "conflict" | "candidates" | "no_purchase_data" | "unknown";
  ambiguous: boolean;
  purchase_ids: string[];
  candidates: Purchase[];
  linked_purchases: Purchase[];
};

const reviewQuery = `query CnPackageInspectionReview($id: ID!, $items: [OrderPackageItemInput!]) {
  cnPackageInspectionReview(package_id: $id, items: $items) {
    quantities { order_item_id checked_elsewhere remaining purchased_quantity eligible }
    status ambiguous purchase_ids
    candidates { ...InspectionPurchase }
    linked_purchases { ...InspectionPurchase }
  }
}
fragment InspectionPurchase on CnTrackingPurchaseOption {
  id code shop items { order_item_id name variant quantity }
}`;

export const useTrackingPurchaseVerification = (record: ChinaWarehousePackage, canVerify: boolean) => {
  const [result, setResult] = useState<{ recordId: string; request: number; data?: Review; error?: boolean }>();
  const [selected, setSelected] = useState<string[]>([]);
  const [reason, setReason] = useState("");
  const [request, setRequest] = useState(0);
  const recordId = record.id;
  // Draft checkboxes/quantities are local to the modal. Review only persisted
  // inspection data, on open, explicit retry, or after a successful save.
  const currentResult = result?.recordId === recordId ? result : undefined;
  const data = currentResult?.data;
  const loading = currentResult?.request !== request;
  const loadError = !loading && Boolean(currentResult?.error);
  const retry = () => setRequest((value) => value + 1);

  useEffect(() => {
    const controller = new AbortController();
    syncGraphqlAuthToken();
    void client.request<{ cnPackageInspectionReview: Review }>({
      document: reviewQuery, variables: { id: recordId, items: null },
      requestHeaders: getGraphqlAuthHeaders(), signal: controller.signal,
    }).then(({ cnPackageInspectionReview }) => {
      if (!controller.signal.aborted) setResult({ recordId, request, data: cnPackageInspectionReview });
    }).catch(() => {
      if (!controller.signal.aborted) setResult((previous) => ({
        recordId, request, error: true,
        data: previous?.recordId === recordId ? previous.data : undefined,
      }));
    });
    return () => controller.abort();
  }, [recordId, request]);

  const canSave = canVerify && !loading && !loadError && Boolean(data && data.purchase_ids.length === 0 && reason.trim() && selected.length === 1
    && selected.every((id) => data.candidates.some((purchase) => purchase.id === id)));

  const save = async () => {
    if (!canSave || !data) throw new Error("Hãy rà lại đơn mua và căn cứ xác minh.");
    try {
      syncGraphqlAuthToken();
      await client.request(`mutation VerifyCnTrackingPurchases($input: CnTrackingPurchaseVerificationInput!) {
        verifyCnTrackingPurchases(input: $input) { purchase_ids }
      }`, { input: {
        package_id: record.id, tracking_id: record.orderTrackingId, add_only: true,
        purchase_ids: selected, expected_purchase_ids: data.purchase_ids, reason: reason.trim(),
      } }, getGraphqlAuthHeaders());
      setSelected([]);
      setReason("");
      retry();
    } catch (requestError) {
      const message = (requestError as { response?: { errors?: { message?: string }[] } }).response?.errors?.[0]?.message;
      throw new Error(message && message !== "Internal server error" ? message : "Không thể lưu kết quả xác minh.");
    }
  };

  return { data, quantities: data?.quantities, selected, reason, canSave, save, setSelected, setReason, loadError, loading, retry };
};
