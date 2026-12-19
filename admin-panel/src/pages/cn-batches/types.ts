import type { Dayjs } from "dayjs";
import type { CnBatch, CnBatchStatus, CnBatchUpdateInput, CnPackage } from "../../shared/types";

export type BatchShippingType = "fast" | "normal";

export type BatchViewModel = {
  id: string;
  batchCode: string;
  originWarehouseName: string;
  receivingWarehouseName: string;
  receivingWarehouseId?: string;
  status: CnBatchStatus;
  journeyStatus?: string | null;
  shippingType: BatchShippingType;
  crossBorder?: { route?: string; partner?: string; creator?: string; packingBy?: string; handoverBy?: string };
  totalPackages: number;
  totalWeight: number;
  totalVolume: number;
  packagingType?: "bag" | "carton" | "cardboard" | "wood";
  transportContainerCount?: number;
  actualBatchWeight?: number;
  packageMaterialWeight?: number;
  actualLength?: number;
  actualWidth?: number;
  actualHeight?: number;
  actualVolume?: number;
  carrierName?: string;
  transportCode?: string;
  routeName?: string;
  vehiclePlate?: string;
  driverName?: string;
  driverPhone?: string;
  freightCost?: number;
  handedOverAt?: string;
  createdBy?: string;
  handedOverBy?: string;
  packingConfirmedAt?: string;
  dispatchNote?: string;
  departedAt?: string;
  expectedArrivalAt?: string;
  arrivedAt?: string;
  createdAt?: string;
  note?: string;
  packages: CnPackage[];
};

export type BatchDispatchReview = {
  version: string;
  destination_ready: boolean;
  issues: string[];
  packages: { id: string; issues: string[]; warnings: string[] }[];
  destinations: { id: string; name: string; code: string }[];
  progress?: BatchDispatchProgress | null;
};

export type DispatchFields = {
  destination_warehouse_id: string;
  shipping_type: "fast" | "normal";
  packaging_type: "bag" | "carton" | "cardboard" | "wood";
  transport_container_count: number;
  actual_batch_weight: number;
  package_material_weight: number;
  actual_length: number;
  actual_width: number;
  actual_height: number;
  carrier_name: string;
  transport_code?: string;
  route_name?: string;
  vehicle_plate?: string;
  driver_name?: string;
  driver_phone?: string;
  freight_cost?: number;
  departed_at: string;
  expected_arrival_at: string;
  dispatch_note?: string;
  packing_confirmation_reason?: string;
};

export type BatchDispatchProgress = {
  packing_confirmation?: { actor_type: "partner" | "internal"; user_id: string; confirmed_at: string; reason?: string | null } | null;
  revision: number;
  completed_through: number;
  last_step: number;
  needs_review: boolean;
  reviewed_package_ids: string[];
  review_confirmed: boolean;
  review_checks: ("reviewedList" | "reviewedIssues" | "reviewedRoute")[];
  saved_at: string;
  saved_by: string;
  fields: { [K in keyof DispatchFields]?: DispatchFields[K] | null };
};

export type BatchFilters = {
  batchCode?: string;
  receivingWarehouseName?: string;
  status?: CnBatchStatus;
  journeyStatus?: string;
  shippingType?: BatchShippingType;
  departedFrom?: Dayjs;
  departedTo?: Dayjs;
};

export type BatchEditFormValues = {
  batchCode: string;
  receivingWarehouseName: string;
  status: CnBatchStatus;
  shippingType: BatchShippingType;
  freightCost?: number;
  totalWeight: number;
  totalVolume: number;
  departedAt: Dayjs;
  expectedArrivalAt: Dayjs;
  note?: string;
  packages: BatchPackageRow[];
};

export type BatchPackageRow = {
  key: string;
  id?: string;
  trackingNumber: string;
  weight?: number;
  height?: number;
  length?: number;
  width?: number;
  volume?: number;
};

export type BatchApiRecord = CnBatch & {
  journey_status?: string | null;
  destination_warehouse_id?: string | null;
  destination_warehouse?: { id: string; name: string } | null;
  cross_border_service_id?: string | null;
  cross_border_route?: { name: string } | null;
  logistics_partner?: { name: string } | null;
  created_by?: string | null;
  partner_confirmed_by?: string | null;
  partner_confirmed_at?: string | null;
  handed_over_by?: string | null;
};
export type BatchUpdateInput = CnBatchUpdateInput;
