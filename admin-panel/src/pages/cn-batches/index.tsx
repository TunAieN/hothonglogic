import { useEffect, useMemo, useState } from "react";
import { ManagementFilterPanel } from "../../shared/components/ManagementFilterPanel";
import { countAppliedFilters } from "../../shared/components/filter-count";
import type { Key } from "react";
import { useDataProvider, useDelete, useGetIdentity, useList, useUpdate } from "@refinedev/core";
import { useLocation } from "react-router";
import { lookupError } from "../lookups/lookupApi";
import {
  Alert,
  Button,
  Card,
  Col,
  DatePicker,
  Empty,
  Form,
  Grid,
  Input,
  InputNumber,
  Modal,
  Popconfirm,
  Row,
  Select,
  Space,
  Statistic,
  Table,
  Tooltip,
  Typography,
  message,
} from "antd";
import {
  CheckCircleOutlined,
  ClockCircleOutlined,
  DeleteOutlined,
  EditOutlined,
  SwapOutlined,
  EyeOutlined,
  FileExcelOutlined,
  InboxOutlined,
  PlusOutlined,
  ReloadOutlined,
  SearchOutlined,
  SendOutlined,
} from "@ant-design/icons";
import type { ColumnsType } from "antd/es/table";
import dayjs from "dayjs";
import { client, getGraphqlAuthHeaders, syncGraphqlAuthToken } from "../../providers/graphqlClient";
import type { User } from "../../shared/types";
import { hasPermission } from "../../shared/auth/permissions";
import {
  calculateBatchTotals,
  calculatePackageVolume,
  canCreateVietnamInboundTask,
  canDeleteBatch,
  canEditBatch,
  formatVolume,
  formatVolumeNumber,
  formatWeight,
  getBatchStatusTag,
  getShippingTypeTag,
  mapApiBatchToViewModel,
  mapBatchToEditFormValues,
  mapEditFormValuesToInput,
} from "./helpers";
import type { BatchApiRecord, BatchEditFormValues, BatchFilters, BatchPackageRow, BatchViewModel } from "./types";
import { AdminTableSkeleton, LoadingOverlay, SkeletonStatCard } from "../../shared/components/admin-loading";
import { PageHeader, StatCard, StatsGrid } from "../../shared/components/admin-page-summary";
import { DispatchBatchModal } from "./DispatchBatchModal";
import type { DispatchBatchInput } from "./DispatchBatchModal";
import { EditBatchModal } from "./EditBatchModal";
import { BatchDetailModal } from "./BatchDetailModal";
import { MoveConsignmentGroupModal } from "./MoveConsignmentGroupModal";

import { JourneyBadge, JOURNEY_LABELS } from "./BatchJourney";

const { Text } = Typography;
const CnBatchStatsSkeleton = () => (
  <Row gutter={[12, 12]}>
    <Col xs={12} md={6}>
      <SkeletonStatCard labelWidth={92} valueWidth={42} />
    </Col>
    <Col xs={12} md={6}>
      <SkeletonStatCard labelWidth={112} valueWidth={42} />
    </Col>
    <Col xs={12} md={6}>
      <SkeletonStatCard labelWidth={128} valueWidth={42} />
    </Col>
    <Col xs={12} md={6}>
      <SkeletonStatCard labelWidth={72} valueWidth={42} />
    </Col>
  </Row>
);

const CREATE_VIETNAM_INBOUND_TASK_MUTATION = `
  mutation CreateVietnamInboundTask($input: CreateVietnamInboundTaskInput!) {
    createVietnamInboundTask(input: $input) {
      batch_ids
      total_batches
      total_packages
      total_weight
    }
  }
`;

const DISPATCH_CN_BATCH_MUTATION = `
  mutation DispatchCnBatch($id: ID!, $input: DispatchCnBatchInput!) {
    dispatchCnBatch(id: $id, input: $input) {
      id
      status
      departed_at
      handed_over_at
      carrier_name
    }
  }
`;

const SHIPPING_TYPE_OPTIONS = [
  { label: "Nhanh", value: "fast" },
  { label: "Thường", value: "normal" },
] as const;

const STATUS_OPTIONS = [
  { label: "Chờ xuất kho", value: "pending" },
  { label: "Đang vận chuyển", value: "exporting" },
  { label: "Đã về kho Việt Nam", value: "arrived_vn" },
  { label: "Hoàn tất", value: "completed" },
  { label: "Đã hủy", value: "cancelled" },
] as const;

const filterBatches = (batches: BatchViewModel[], filters: BatchFilters) =>
  batches.filter((batch) => {
    if (filters.batchCode && !batch.batchCode.toLowerCase().includes(filters.batchCode.toLowerCase())) {
      return false;
    }

    if (
      filters.receivingWarehouseName &&
      !batch.receivingWarehouseName.toLowerCase().includes(filters.receivingWarehouseName.toLowerCase())
    ) {
      return false;
    }

    if (filters.status && batch.status !== filters.status) {
      return false;
    }

    if (filters.journeyStatus && (batch.status !== "exporting" || (batch.journeyStatus ?? (batch.departedAt ? "departed" : undefined)) !== filters.journeyStatus)) return false;

    if (filters.shippingType && batch.shippingType !== filters.shippingType) {
      return false;
    }

    const departedAt = batch.departedAt ? dayjs(batch.departedAt) : null;

    if (filters.departedFrom && departedAt && departedAt.isBefore(filters.departedFrom.startOf("day"))) {
      return false;
    }

    if (filters.departedFrom && !departedAt) {
      return false;
    }

    if (filters.departedTo && departedAt && departedAt.isAfter(filters.departedTo.endOf("day"))) {
      return false;
    }

    if (filters.departedTo && !departedAt) {
      return false;
    }

    return true;
  });


const exportBatchesToCsv = (rows: BatchViewModel[]) => {
  const headers = [
    "Ma lo hang",
    "Tổng số kiện",
    "Khoi luong",
    "The tich",
    "Kho nhan",
    "Ngay phat",
    "Ngay nhan",
    "Trang thai",
    "Hinh thuc van chuyen",
  ];

  const csvRows = rows.map((batch) => [
    batch.batchCode,
    batch.totalPackages,
    batch.totalWeight,
    batch.totalVolume,
    batch.receivingWarehouseName,
    batch.departedAt ? dayjs(batch.departedAt).format("DD/MM/YYYY") : "",
    batch.arrivedAt
      ? dayjs(batch.arrivedAt).format("DD/MM/YYYY")
      : batch.expectedArrivalAt
        ? dayjs(batch.expectedArrivalAt).format("DD/MM/YYYY")
        : "",
    batch.status,
    batch.shippingType,
  ]);

  const csvContent = [headers, ...csvRows]
    .map((row) => row.map((cell) => `"${String(cell ?? "").replaceAll("\"", "\"\"")}"`).join(","))
    .join("\n");

  const blob = new Blob(["\uFEFF" + csvContent], { type: "text/csv;charset=utf-8;" });
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = `cn-batches-${dayjs().format("YYYYMMDD-HHmmss")}.csv`;
  link.click();
  URL.revokeObjectURL(url);
};

const emptyPackageRow = (): BatchPackageRow => ({
  key: `tmp-${Date.now()}-${Math.random().toString(16).slice(2)}`,
  trackingNumber: "",
  weight: undefined,
  height: undefined,
  length: undefined,
  width: undefined,
  volume: 0,
});

export const CnBatchesPage = () => {
  const screens = Grid.useBreakpoint();
  const { data: identity } = useGetIdentity<User>();
  const canDispatch = hasPermission(identity, "cn_batches.dispatch");
  const canUpdateBatch = hasPermission(identity, "cn_batches.update");
  const canPrepareDispatch = canDispatch || canUpdateBatch;
  const [filterForm] = Form.useForm<BatchFilters>();
  const [editForm] = Form.useForm<BatchEditFormValues>();
  const watchedEditingPackages = Form.useWatch("packages", editForm);
  const editingPackages = useMemo(() => watchedEditingPackages ?? [], [watchedEditingPackages]);
  const [filters, setFilters] = useState<BatchFilters>({});
  const [selectedRowKeys, setSelectedRowKeys] = useState<Key[]>([]);
  const [selectedRows, setSelectedRows] = useState<BatchViewModel[]>([]);
  const [detailTab, setDetailTab] = useState<"customs">();
  const [detailBatch, setDetailBatch] = useState<BatchViewModel | null>(null);
  const [moveSource, setMoveSource] = useState<BatchViewModel | null>(null);
  const [lookupBatchError, setLookupBatchError] = useState("");
  const getDataProvider = useDataProvider();
  const { search: batchLookupSearch } = useLocation();
  useEffect(() => {
    const params = new URLSearchParams(batchLookupSearch);
    const id = params.get('batch');
    if (!id || !/^\d+$/.test(id)) return;
    let live = true;
    void getDataProvider().getOne<BatchApiRecord>({resource:'cnBatches',id}).then(({data}) => {
      if (live) {
        setDetailTab(params.get("tab") === "customs" ? "customs" : undefined);
        setDetailBatch(mapApiBatchToViewModel(data));
      }
    }).catch(error => { if (live) setLookupBatchError(lookupError(error)); });
    return () => { live = false; };
  }, [getDataProvider, batchLookupSearch]);
  const [editingBatch, setEditingBatch] = useState<BatchViewModel | null>(null);
  const [inboundModalOpen, setInboundModalOpen] = useState(false);
  const [submittingInbound, setSubmittingInbound] = useState(false);
  const [submittingEdit, setSubmittingEdit] = useState(false);
  const [dispatchingBatch, setDispatchingBatch] = useState<BatchViewModel | null>(null);
  const [submittingDispatch, setSubmittingDispatch] = useState(false);

  const {
    result: batchListResponse,
    query: batchListQuery,
  } = useList<BatchApiRecord>({
    resource: "cnBatches",
    pagination: {
      currentPage: 1,
      pageSize: 1000,
    },
  });
  const { mutateAsync: updateBatch } = useUpdate<BatchApiRecord>();
  const { mutateAsync: deleteBatch } = useDelete<BatchApiRecord>();

  const batches = useMemo(
    () => (batchListResponse?.data ?? []).map(mapApiBatchToViewModel),
    [batchListResponse?.data],
  );

  const receivingWarehouseOptions = useMemo(
    () =>
      Array.from(new Set(batches.map((batch) => batch.receivingWarehouseName)))
        .filter(Boolean)
        .map((value) => ({ label: value, value })),
    [batches],
  );

  const filteredBatches = useMemo(() => filterBatches(batches, filters), [batches, filters]);

  const stats = useMemo(
    () => ({
      total: batches.length,
      exporting: batches.filter((batch) => batch.status === "exporting").length,
      arrivedVn: batches.filter((batch) => batch.status === "arrived_vn").length,
      completed: batches.filter((batch) => batch.status === "completed").length,
    }),
    [batches],
  );

  const eligibleInboundRows = useMemo(
    () => selectedRows.filter((batch) => canCreateVietnamInboundTask(batch).allowed),
    [selectedRows],
  );

  const inboundSummary = useMemo(
    () => ({
      totalPackages: eligibleInboundRows.reduce((sum, batch) => sum + batch.totalPackages, 0),
      totalWeight: eligibleInboundRows.reduce((sum, batch) => sum + batch.totalWeight, 0),
    }),
    [eligibleInboundRows],
  );

  const editTotals = useMemo(() => calculateBatchTotals(editingPackages), [editingPackages]);

  useEffect(() => {
    if (!editingBatch) {
      return;
    }

    editForm.setFieldsValue({
      totalWeight: Number(editTotals.totalWeight.toFixed(2)),
      totalVolume: editTotals.totalVolume,
    });
  }, [editForm, editTotals.totalVolume, editTotals.totalWeight, editingBatch]);

  const handleSearch = (values: BatchFilters) => {
    setFilters({
      batchCode: values.batchCode?.trim() || undefined,
      receivingWarehouseName: values.receivingWarehouseName || undefined,
      status: values.status || undefined,
      journeyStatus: values.journeyStatus || undefined,
      shippingType: values.shippingType || undefined,
      departedFrom: values.departedFrom,
      departedTo: values.departedTo,
    });
  };

  const handleReset = () => {
    filterForm.resetFields();
    setFilters({});
  };

  const openEditModal = (batch: BatchViewModel) => {
    const permission = canEditBatch(batch);

    if (!permission.allowed) {
      message.warning(permission.reason);
      return;
    }

    editForm.setFieldsValue(mapBatchToEditFormValues(batch));
    setEditingBatch(batch);
  };

  const closeEditModal = () => {
    setEditingBatch(null);
    editForm.resetFields();
  };

  const handleUpdateBatch = async (submittedValues?: BatchEditFormValues) => {
    if (!editingBatch) {
      return;
    }

    try {
      setSubmittingEdit(true);
      const values = submittedValues ?? await editForm.validateFields();
      await updateBatch({
        resource: "cnBatches",
        id: editingBatch.id,
        values: mapEditFormValuesToInput(values, Boolean(editingBatch.crossBorder)),
      });
      await batchListQuery.refetch();
      closeEditModal();
      message.success("Đã cập nhật lô hàng.");
    } catch (error) {
      console.error(error);
      message.error("Không thể cập nhật lô hàng.");
    } finally {
      setSubmittingEdit(false);
    }
  };

  const handleDeleteBatch = async (batch: BatchViewModel) => {
    const permission = canDeleteBatch(batch);

    if (!permission.allowed) {
      message.warning(permission.reason);
      return;
    }

    try {
      await deleteBatch({
        resource: "cnBatches",
        id: batch.id,
      });
      await batchListQuery.refetch();
      setSelectedRowKeys((current) => current.filter((key) => key !== batch.id));
      setSelectedRows((current) => current.filter((item) => item.id !== batch.id));
      if (detailBatch?.id === batch.id) {
        setDetailBatch(null);
      }
      message.success("Đã xóa lô hàng.");
    } catch (error) {
      console.error(error);
      message.error("Không thể xóa lô hàng.");
    }
  };

  const handleExportExcel = () => {
    const exportRows = selectedRows.length ? selectedRows : filteredBatches;

    if (!exportRows.length) {
      message.info("Không có dữ liệu để xuất.");
      return;
    }

    exportBatchesToCsv(exportRows);
    message.success("Đã xuất dữ liệu lô hàng.");
  };

  const openInboundModal = () => {
    if (!eligibleInboundRows.length) {
      return;
    }

    if (eligibleInboundRows.length < selectedRows.length) {
      message.info("Một số lô không hợp lệ cho nhiệm vụ nhập kho VN và sẽ được bỏ qua.");
    }

    setInboundModalOpen(true);
  };

  const handleCreateInboundTask = async () => {
    if (!eligibleInboundRows.length) {
      return;
    }

    try {
      setSubmittingInbound(true);
      syncGraphqlAuthToken();
      await client.request(
        CREATE_VIETNAM_INBOUND_TASK_MUTATION,
        {
          input: {
            cn_batch_ids: eligibleInboundRows.map((batch) => batch.id),
          },
        },
        getGraphqlAuthHeaders(),
      );
      await batchListQuery.refetch();
      setSelectedRowKeys([]);
      setSelectedRows([]);
      setInboundModalOpen(false);
      message.success("Đã tạo nhiệm vụ nhập kho Việt Nam.");
    } catch (error) {
      console.error(error);
      message.error("Không thể tạo nhiệm vụ nhập kho Việt Nam.");
    } finally {
      setSubmittingInbound(false);
    }
  };

  const handleDispatchBatch = async (input: DispatchBatchInput) => {
    if (!dispatchingBatch || !canDispatch) throw new Error("Bạn không có quyền xuất lô.");
    setSubmittingDispatch(true);
    try {
      syncGraphqlAuthToken();
      const result = await client.request<{ dispatchCnBatch: { id: string; status: BatchViewModel["status"] } }>({
        document: DISPATCH_CN_BATCH_MUTATION, variables: { id: dispatchingBatch.id, input },
        requestHeaders: getGraphqlAuthHeaders(), signal: AbortSignal.timeout(25_000),
      });
      if (!result.dispatchCnBatch?.id || result.dispatchCnBatch.status !== "exporting") {
        throw new Error("Dispatch response did not confirm the new status.");
      }
      setDispatchingBatch(null);
      setDetailBatch({ ...dispatchingBatch, status: result.dispatchCnBatch.status });
      message.success("Đã bàn giao lô và chuyển sang Đang vận chuyển.");
      void batchListQuery.refetch({ throwOnError: true }).catch(() => {
        message.warning("Đã xuất lô. Chưa tải lại được danh sách lô.");
      });
    } catch (error) {
      const response = (error as { response?: { status?: number; errors?: { message?: string; extensions?: { code?: string } }[] } })?.response;
      const detail = response?.errors?.[0];
      if (["CN_PACKAGE_INVALID_INPUT", "CN_BATCH_FORBIDDEN", "CN_BATCH_PROGRESS_CONFLICT"].includes(detail?.extensions?.code ?? "")) {
        throw new Error(detail?.message || "Dữ liệu lô chưa đủ điều kiện xuất.");
      }
      if (response?.status === 403 || detail?.message === "Bạn không có quyền thực hiện thao tác này.") {
        throw new Error("Bạn không có quyền xuất lô.");
      }
      if (response?.status === 401 || detail?.message === "Unauthenticated.") {
        throw new Error("Phiên đăng nhập đã hết hạn.");
      }
      throw new Error("Chưa xác nhận được kết quả xuất kho. Hãy tải lại lô để kiểm tra trạng thái trước khi gửi lại.");
    } finally {
      setSubmittingDispatch(false);
    }
  };

  const columns: ColumnsType<BatchViewModel> = [
    {
      title: "Mã lô hàng",
      dataIndex: "batchCode",
      key: "batchCode",
      width: 170,
      render: (value: string) => (
        <Text strong copyable={{ text: value }}>
          {value}
        </Text>
      ),
    },
    {
      title: "Tổng số kiện",
      dataIndex: "totalPackages",
      key: "totalPackages",
      width: 120,
    },
    {
      title: "Khối lượng thực tế",
      dataIndex: "totalWeight",
      key: "totalWeight",
      width: 150,
      render: (value: number) => formatWeight(value),
    },
    {
      title: "Thể tích",
      dataIndex: "totalVolume",
      key: "totalVolume",
      width: 120,
      render: (value: number) => formatVolume(value),
    },
    {
      title: "Kho nhận",
      dataIndex: "receivingWarehouseName",
      key: "receivingWarehouseName",
      width: 180,
    },
    {
      title: "Ngày phát",
      dataIndex: "departedAt",
      key: "departedAt",
      width: 140,
      render: (value?: string) => (value ? dayjs(value).format("DD/MM/YYYY") : <Text type="secondary">Chưa có</Text>),
    },
    {
      title: "Ngày nhận",
      key: "arrivalDate",
      width: 150,
      render: (_, record) =>
        record.arrivedAt ? (
          dayjs(record.arrivedAt).format("DD/MM/YYYY")
        ) : record.expectedArrivalAt ? (
          <Text type="secondary">{dayjs(record.expectedArrivalAt).format("DD/MM/YYYY")}</Text>
        ) : (
          <Text type="secondary">Chưa có</Text>
        ),
    },
    {
      title: "Trạng thái",
      dataIndex: "status",
      key: "status",
      width: 160,
      render: (value: BatchViewModel["status"], record: BatchViewModel) => value === "exporting" && (record.journeyStatus || record.departedAt) ? <Tooltip title="Trạng thái nghiệp vụ: Đang vận chuyển"><span><JourneyBadge status={record.journeyStatus ?? "departed"} /></span></Tooltip> : getBatchStatusTag(value),
    },
    {
      title: "Hình thức vận chuyển",
      dataIndex: "shippingType",
      key: "shippingType",
      width: 160,
      render: (value: BatchViewModel["shippingType"]) => getShippingTypeTag(value),
    },
    {
      title: "Thao tác",
      key: "actions",
      fixed: "right",
      width: 140,
      render: (_, record) => {
        const editState = canEditBatch(record);
        const deleteState = canDeleteBatch(record);

        return (
          <Space size="small">
            <Tooltip title="Xem chi tiết">
              <Button type="text" aria-label="Xem chi tiết lô" icon={<EyeOutlined />} onClick={() => { setDetailTab(undefined); setDetailBatch(record); }} />
            </Tooltip>

            {canPrepareDispatch && record.status === "pending" ? (
              <Tooltip title="Kiểm tra và xuất kho Trung Quốc">
                <Button type="text" aria-label="Xuất kho Trung Quốc" icon={<SendOutlined />} onClick={() => setDispatchingBatch(record)} />
              </Tooltip>
            ) : null}

            {canUpdateBatch && record.status === "pending" && record.crossBorder && record.totalPackages > 0 && (
              <Tooltip title="Chuyển toàn bộ kiện của đơn ký gửi">
                <Button type="text" aria-label="Chuyển nhóm kiện ký gửi" icon={<SwapOutlined />} onClick={() => setMoveSource(record)} />
              </Tooltip>
            )}

            {canUpdateBatch && (editState.allowed ? (
              <Tooltip title="Sửa lô hàng">
                <Button type="text" icon={<EditOutlined />} onClick={() => openEditModal(record)} />
              </Tooltip>
            ) : (
              <Tooltip title={editState.reason}>
                <span>
                  <Button type="text" icon={<EditOutlined />} disabled />
                </span>
              </Tooltip>
            ))}

            {canUpdateBatch && (deleteState.allowed ? (
              <Popconfirm
                title="Xóa lô hàng?"
                description="Lô hàng sẽ bị xóa vĩnh viễn. Hành động này không thể hoàn tác."
                okText="Xóa"
                cancelText="Hủy"
                okButtonProps={{ danger: true }}
                onConfirm={() => handleDeleteBatch(record)}
              >
                <Tooltip title="Xóa lô hàng">
                  <Button danger type="text" icon={<DeleteOutlined />} />
                </Tooltip>
              </Popconfirm>
            ) : (
              <Tooltip title={deleteState.reason}>
                <span>
                  <Button danger type="text" icon={<DeleteOutlined />} disabled />
                </span>
              </Tooltip>
            ))}
          </Space>
        );
      },
    },
  ];

  const isInitialLoading = batchListQuery.isLoading && !batchListResponse;
  const isRefreshing = Boolean(batchListQuery.isFetching && !isInitialLoading);
  const pageError = batchListQuery.isError
    ? batchListQuery.error instanceof Error
      ? batchListQuery.error.message
      : "Không thể tải dữ liệu lô hàng."
    : null;

  return (
    <Space direction="vertical" size="large" style={{ width: "100%" }}>
      {pageError ? <Alert type="error" message={pageError} showIcon /> : null}
      {lookupBatchError ? <Alert type="error" title={lookupBatchError} showIcon /> : null}

      <PageHeader
        title="Quản lý lô hàng vận chuyển"
        description="Quản lý các lô hàng được gom từ kho Trung Quốc để vận chuyển về Việt Nam."
      />

      {isInitialLoading ? (
        <CnBatchStatsSkeleton />
      ) : (
        <StatsGrid columns={4}>
          <StatCard label="Tổng lô hàng" value={stats.total} unit="lô" icon={<InboxOutlined />} tone="blue" />
          <StatCard label="Đang vận chuyển" value={stats.exporting} unit="lô" icon={<ClockCircleOutlined />} tone="orange" />
          <StatCard label="Đã về kho Việt Nam" value={stats.arrivedVn} unit="lô" icon={<CheckCircleOutlined />} tone="purple" />
          <StatCard label="Hoàn tất" value={stats.completed} unit="lô" icon={<CheckCircleOutlined />} tone="green" />
        </StatsGrid>
      )}
      <ManagementFilterPanel activeFilterCount={countAppliedFilters(filters.batchCode, filters.receivingWarehouseName,
        filters.status, filters.journeyStatus, filters.shippingType, filters.departedFrom ?? filters.departedTo)}>
        <Form<BatchFilters> form={filterForm} layout="vertical" onFinish={handleSearch}>
          <Row gutter={[16, 0]}>
            <Col xs={24} md={12} xl={8}>
              <Form.Item label="Mã lô hàng" name="batchCode">
                <Input placeholder="Nhập mã lô hàng..." />
              </Form.Item>
            </Col>
            <Col xs={24} md={12} xl={8}>
              <Form.Item label="Kho nhận" name="receivingWarehouseName">
                <Select allowClear showSearch options={receivingWarehouseOptions} placeholder="Chọn kho nhận" />
              </Form.Item>
            </Col>
            <Col xs={24} md={12} xl={8}>
              <Form.Item label="Hành trình" name="journeyStatus"><Select allowClear placeholder="Tất cả hành trình" options={Object.entries(JOURNEY_LABELS).filter(([key]) => key !== "arrived_vn").map(([value, label]) => ({ value, label }))} /></Form.Item>
              <Form.Item label="Trạng thái" name="status">
                <Select allowClear options={STATUS_OPTIONS as unknown as { label: string; value: string }[]} placeholder="Chọn trạng thái" />
              </Form.Item>
            </Col>
            <Col xs={24} md={12} xl={8}>
              <Form.Item label="Loại hình vận chuyển" name="shippingType">
                <Select allowClear options={SHIPPING_TYPE_OPTIONS as unknown as { label: string; value: string }[]} placeholder="Chọn hình thức" />
              </Form.Item>
            </Col>
            <Col xs={24} md={12} xl={4}>
              <Form.Item label="Ngày phát từ ngày" name="departedFrom">
                <DatePicker format="DD/MM/YYYY" style={{ width: "100%" }} />
              </Form.Item>
            </Col>
            <Col xs={24} md={12} xl={4}>
              <Form.Item label="Đến ngày" name="departedTo">
                <DatePicker format="DD/MM/YYYY" style={{ width: "100%" }} />
              </Form.Item>
            </Col>
          </Row>
          <Space wrap>
            <Button type="primary" htmlType="submit" icon={<SearchOutlined />}>
              Tìm kiếm
            </Button>
            <Button icon={<ReloadOutlined />} onClick={handleReset}>
              Reset
            </Button>
          </Space>
        </Form>
      </ManagementFilterPanel>

      <Card styles={{ body: { padding: "16px 20px" } }}>
        <Row gutter={[12, 12]} justify="space-between" align="middle">
          <Col xs={24} lg="auto">
            <Text>
              Đã chọn <Text strong>{selectedRowKeys.length}</Text> lô
            </Text>
          </Col>
          <Col xs={24} lg="auto">
            <Space wrap>
              <Button icon={<FileExcelOutlined />} onClick={handleExportExcel}>
                Xuất Excel
              </Button>
              <Tooltip
                title={
                  eligibleInboundRows.length
                    ? selectedRows.length > eligibleInboundRows.length
                      ? "Một số lô không hợp lệ sẽ bị bỏ qua."
                      : "Tạo nhiệm vụ nhập kho VN cho các lô đã chọn."
                    : "Chọn ít nhất 1 lô đã về kho Việt Nam để tạo nhiệm vụ."
                }
              >
                <span>
                  <Button
                    type="primary"
                    icon={<InboxOutlined />}
                    disabled={!eligibleInboundRows.length}
                    onClick={openInboundModal}
                  >
                    Tạo nhiệm vụ nhập kho VN
                  </Button>
                </span>
              </Tooltip>
            </Space>
          </Col>
        </Row>
      </Card>

      <Card>
        {isInitialLoading ? (
          <AdminTableSkeleton columns={columns} scroll={{ x: 1320 }} rowSelection rowCount={10} />
        ) : (
          <LoadingOverlay spinning={isRefreshing}>
            {filteredBatches.length ? (
              <Table<BatchViewModel>
                rowKey="id"
                columns={columns}
                dataSource={filteredBatches}
                scroll={{ x: 1320 }}
                pagination={{ pageSize: 10, showSizeChanger: false }}
                rowSelection={{
                  selectedRowKeys,
                  onChange: (keys, rows) => {
                    setSelectedRowKeys(keys);
                    setSelectedRows(rows);
                  },
                }}
              />
            ) : (
              <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có lô hàng nào phù hợp điều kiện tìm kiếm." />
            )}
          </LoadingOverlay>
        )}
      </Card>

      {moveSource && <MoveConsignmentGroupModal source={moveSource} onCancel={() => setMoveSource(null)} onMoved={(code) => {
        setMoveSource(null);
        setSelectedRows([]);
        setSelectedRowKeys([]);
        void batchListQuery.refetch();
        message.success(`Đã chuyển toàn bộ kiện sang lô ${code}.`);
      }} />}
      {detailBatch && <BatchDetailModal key={`${detailBatch.id}:${detailTab ?? "packages"}`} initialTab={detailTab} summary={detailBatch} onUpdated={() => { void batchListQuery.refetch(); }} canPrepareDispatch={canPrepareDispatch}
        onCancel={() => setDetailBatch(null)} onDispatch={(batch) => {
          setDetailBatch(null);
          setDispatchingBatch(batch);
        }} />}

      <Modal
        title="Sửa thông tin lô hàng vận chuyển"
        open={false}
        onCancel={closeEditModal}
        onOk={() => void handleUpdateBatch()}
        okText="Lưu thay đổi"
        cancelText="Hủy"
        confirmLoading={submittingEdit}
        width={screens.lg ? "90vw" : "96vw"}
        destroyOnClose
        maskClosable={false}
        styles={{
          body: { maxHeight: "72vh", overflowY: "auto", paddingTop: 20 },
        }}
      >
        <Form<BatchEditFormValues> form={editForm} layout="vertical">
          <Row gutter={[16, 0]}>
            <Col xs={24} md={12} xl={8}>
              <Form.Item label="Mã lô hàng" name="batchCode" rules={[{ required: true, message: "Vui lòng nhập mã lô hàng." }]}>
                <Input disabled />
              </Form.Item>
            </Col>
            <Col xs={24} md={12} xl={8}>
              <Form.Item
                label="Kho nhận"
                name="receivingWarehouseName"
                rules={[{ required: true, message: "Vui lòng chọn kho nhận." }]}
              >
                <Select
                  showSearch
                  disabled={Boolean(editingBatch?.crossBorder)}
                  options={receivingWarehouseOptions}
                  placeholder="Chọn kho nhận"
                />
              </Form.Item>
            </Col>
            <Col xs={24} md={12} xl={8}>
              <Form.Item
                label="Trạng thái"
                name="status"
                rules={[{ required: true, message: "Vui lòng chọn trạng thái." }]}
              >
                <Select disabled options={STATUS_OPTIONS as unknown as { label: string; value: string }[]} />
              </Form.Item>
            </Col>

            <Col xs={24} md={12} xl={8}>
              <Form.Item
                label="Ngày phát"
                name="departedAt"
                rules={[{ required: true, message: "Vui lòng chọn ngày phát." }]}
              >
                <DatePicker showTime format="DD/MM/YYYY HH:mm" style={{ width: "100%" }} />
              </Form.Item>
            </Col>
            <Col xs={24} md={12} xl={8}>
              <Form.Item
                label="Loại hình vận chuyển"
                name="shippingType"
                rules={[{ required: true, message: "Vui lòng chọn loại hình vận chuyển." }]}
              >
                <Select disabled={Boolean(editingBatch?.crossBorder)} options={SHIPPING_TYPE_OPTIONS as unknown as { label: string; value: string }[]} />
              </Form.Item>
            </Col>
            <Col xs={24} md={12} xl={8}>
              <Form.Item label="Giá cước" name="freightCost">
                <InputNumber min={0} precision={0} addonAfter="đ" style={{ width: "100%" }} placeholder="Nhập giá cước" />
              </Form.Item>
            </Col>

            <Col xs={24} md={12} xl={8}>
              <Form.Item
                label="Khối lượng lô hàng"
                name="totalWeight"
                rules={[{ required: true, message: "Vui lòng nhập khối lượng lô hàng." }]}
              >
                <InputNumber disabled precision={2} addonAfter="kg" style={{ width: "100%" }} />
              </Form.Item>
            </Col>
            <Col xs={24} md={12} xl={8}>
              <Form.Item
                label="Thể tích"
                name="totalVolume"
                rules={[{ required: true, message: "Vui lòng nhập thể tích." }]}
              >
                <InputNumber disabled formatter={(value) => formatVolumeNumber(Number(value ?? 0))} addonAfter="m³" style={{ width: "100%" }} />
              </Form.Item>
            </Col>
            <Col xs={24} md={12} xl={8}>
              <Form.Item
                label="Ngày nhận dự kiến"
                name="expectedArrivalAt"
                rules={[{ required: true, message: "Vui lòng chọn ngày nhận dự kiến." }]}
              >
                <DatePicker showTime format="DD/MM/YYYY HH:mm" style={{ width: "100%" }} />
              </Form.Item>
            </Col>

            <Col span={24}>
              <Form.Item label="Ghi chú" name="note">
                <Input.TextArea rows={4} placeholder="Nhập ghi chú nếu có..." />
              </Form.Item>
            </Col>
          </Row>

          <Form.List name="packages">
            {(fields, { add, remove }) => {
              const packageColumns: ColumnsType<{ fieldKey: number; row: BatchPackageRow }> = [
                {
                  title: "Mã vận đơn",
                  width: 220,
                  render: (_, item) => (
                    <Form.Item
                      name={[item.fieldKey, "trackingNumber"]}
                      style={{ margin: 0 }}
                      rules={[{ required: true, message: "Nhập mã vận đơn." }]}
                    >
                      <Input placeholder="Nhập mã vận đơn" />
                    </Form.Item>
                  ),
                },
                {
                  title: "Khối lượng (kg)",
                  width: 140,
                  render: (_, item) => (
                    <Form.Item
                      name={[item.fieldKey, "weight"]}
                      style={{ margin: 0 }}
                      rules={[{ required: true, message: "Nhập khối lượng." }]}
                    >
                      <InputNumber min={0} precision={2} style={{ width: "100%" }} />
                    </Form.Item>
                  ),
                },
                {
                  title: "Chiều cao (cm)",
                  width: 140,
                  render: (_, item) => (
                    <Form.Item name={[item.fieldKey, "height"]} style={{ margin: 0 }}>
                      <InputNumber min={0} precision={2} style={{ width: "100%" }} />
                    </Form.Item>
                  ),
                },
                {
                  title: "Chiều dài (cm)",
                  width: 140,
                  render: (_, item) => (
                    <Form.Item name={[item.fieldKey, "length"]} style={{ margin: 0 }}>
                      <InputNumber min={0} precision={2} style={{ width: "100%" }} />
                    </Form.Item>
                  ),
                },
                {
                  title: "Chiều rộng (cm)",
                  width: 140,
                  render: (_, item) => (
                    <Form.Item name={[item.fieldKey, "width"]} style={{ margin: 0 }}>
                      <InputNumber min={0} precision={2} style={{ width: "100%" }} />
                    </Form.Item>
                  ),
                },
                {
                  title: "Thể tích (m³)",
                  width: 140,
                  align: "right",
                  render: (_, item) => {
                    const current = editingPackages[item.fieldKey];
                    return <Text>{formatVolumeNumber(calculatePackageVolume(current ?? {}))}</Text>;
                  },
                },
                {
                  title: "Hành động",
                  width: 90,
                  align: "center",
                  render: (_, item) => (
                    <Button danger type="text" icon={<DeleteOutlined />} onClick={() => remove(item.fieldKey)} />
                  ),
                },
              ];

              const dataSource = fields.map((field, index) => ({
                key: field.key,
                fieldKey: index,
                row: editingPackages[index],
              }));

              return (
                <Card
                  size="small"
                  title="Danh sách vận đơn"
                  extra={
                    <Button type="primary" ghost icon={<PlusOutlined />} onClick={() => add(emptyPackageRow())}>
                      Thêm vận đơn
                    </Button>
                  }
                  styles={{ body: { paddingTop: 8 } }}
                >
                  <Table
                    rowKey="key"
                    bordered
                    size="middle"
                    pagination={false}
                    scroll={{ x: 980 }}
                    dataSource={dataSource}
                    columns={packageColumns}
                    locale={{ emptyText: "Chưa có vận đơn nào trong lô." }}
                    summary={() => (
                      <Table.Summary fixed>
                        <Table.Summary.Row>
                          <Table.Summary.Cell index={0}>
                            <Text strong>Tổng cộng</Text>
                          </Table.Summary.Cell>
                          <Table.Summary.Cell index={1}>
                            <Text strong>{Number(editTotals.totalWeight).toFixed(2)}</Text>
                          </Table.Summary.Cell>
                          <Table.Summary.Cell index={2} />
                          <Table.Summary.Cell index={3} />
                          <Table.Summary.Cell index={4} />
                          <Table.Summary.Cell index={5} align="right">
                            <Text strong>{formatVolumeNumber(editTotals.totalVolume)}</Text>
                          </Table.Summary.Cell>
                          <Table.Summary.Cell index={6} />
                        </Table.Summary.Row>
                      </Table.Summary>
                    )}
                  />
                </Card>
              );
            }}
          </Form.List>
        </Form>
      </Modal>

      <EditBatchModal
        batch={editingBatch}
        receivingWarehouseOptions={receivingWarehouseOptions}
        loading={submittingEdit}
        onCancel={closeEditModal}
        onSubmit={handleUpdateBatch}
      />

      <Modal
        title="Tạo nhiệm vụ nhập kho VN"
        open={inboundModalOpen}
        onCancel={() => setInboundModalOpen(false)}
        onOk={handleCreateInboundTask}
        okText="Tạo nhiệm vụ"
        cancelText="Hủy"
        confirmLoading={submittingInbound}
      >
        <Space direction="vertical" size="middle" style={{ width: "100%" }}>
          <Card size="small">
            <Row gutter={[12, 12]}>
              <Col span={8}>
                <Statistic title="Số lô đã chọn" value={eligibleInboundRows.length} />
              </Col>
              <Col span={8}>
                <Statistic title="Tổng số kiện" value={inboundSummary.totalPackages} />
              </Col>
              <Col span={8}>
                <Statistic title="Tổng khối lượng" value={inboundSummary.totalWeight} precision={1} suffix="kg" />
              </Col>
            </Row>
          </Card>

          <div>
            <Text strong>Danh sách mã lô</Text>
            <div style={{ marginTop: 8 }}>
              <Space wrap>
                {eligibleInboundRows.map((batch) => (
                  <Text key={batch.id} code>
                    {batch.batchCode}
                  </Text>
                ))}
              </Space>
            </div>
          </div>
        </Space>
      </Modal>

      {dispatchingBatch && canPrepareDispatch && <DispatchBatchModal key={dispatchingBatch.id}
        batch={dispatchingBatch} loading={submittingDispatch} canDispatch={canDispatch} onCancel={() => setDispatchingBatch(null)}
        onSubmit={handleDispatchBatch} />}
    </Space>
  );
};
