import { useEffect, useMemo, useState } from "react";
import { Alert, Button, Card, Checkbox, Col, Descriptions, Form, Image, Input, InputNumber, Modal, Popconfirm, Progress, Row, Select, Space, Table, Tag, Tooltip, Typography, message } from "antd";
import {
  BarcodeOutlined, CameraOutlined, CheckCircleOutlined, CloseOutlined, DeleteOutlined, ExclamationCircleOutlined,
  InboxOutlined, OrderedListOutlined, PictureOutlined, ReloadOutlined, SaveOutlined, ScanOutlined, SwapOutlined,
} from "@ant-design/icons";
import type { ColumnsType } from "antd/es/table";
import type { UploadFile } from "antd/es/upload/interface";
import type { ExpectedBatchPackage, PackageEvidence, PackageItemDetail, ReceivePackageFormValues, ReceivedPackageDraft, VietnamWarehouseBatch, VietnamWarehouseReceiptSummary } from "../types";
import { PackageEvidenceUpload } from "./PackageEvidenceUpload";
import { MEDIA_IMAGE_FALLBACK } from "../../../shared/utils/mediaUrl";

import "./receive-batch-modal.css";
import "./item-inspection-modal.css";

const { Text, Title } = Typography;
type Props = {
  open: boolean; batch: VietnamWarehouseBatch; expectedPackages: ExpectedBatchPackage[];
  receivedPackages: ReceivedPackageDraft[]; summary: VietnamWarehouseReceiptSummary; loading?: boolean;
  onCancel: () => void; onRefresh: () => Promise<void> | void; onAddPackage: (values: ReceivePackageFormValues, evidenceFiles: File[]) => Promise<void>;
  onRemovePackage: (record: ReceivedPackageDraft) => Promise<void>; onInspectItems: (record: ReceivedPackageDraft, items: PackageItemDetail[]) => Promise<void>;
  onAddEvidence: (record: ReceivedPackageDraft, files: File[]) => Promise<void>;
  onDeleteEvidence: (record: ReceivedPackageDraft, evidence: PackageEvidence) => Promise<void>;
  onResolveBatchDiscrepancy: (resolutionNote: string) => Promise<void>;
  onResolvePackageDiscrepancy: (record: ReceivedPackageDraft, resolutionNote: string) => Promise<void>;
  onMoveToErrorQueue: () => Promise<void>;
  onConfirm: () => Promise<void>;
  onCorrectWarehouse?: () => void;
};
const conditionOptions = [
  { label: "Nguyên vẹn", value: "normal" }, { label: "Móp méo", value: "dented" }, { label: "Rách", value: "torn" },
  { label: "Ướt", value: "wet" }, { label: "Vỡ/hỏng", value: "broken" }, { label: "Đã mở", value: "opened" }, { label: "Khác", value: "other" },
];
const conditionLabel: Record<string, string> = { normal: "Nguyên vẹn", dented: "Móp", torn: "Rách", wet: "Ướt", broken: "Vỡ/hỏng", opened: "Đã mở", other: "Khác" };
const evidenceRules = { requiredPhysicalConditions: new Set<string>() };

const statusTag = (record: ReceivedPackageDraft) => {
  if (record.status === "missing") return <Tag color="orange">Chưa quét</Tag>;
  if (record.status === "extra") return <Tag color="red">Ngoài lô</Tag>;
  if (record.status === "damaged") return <Tag color="volcano">Hư hỏng</Tag>;
  if (record.status === "mismatched") return <Tag color="gold">Sai lệch</Tag>;
  if (record.requiresItemInspection) return <Tag color="purple">Chờ kiểm item</Tag>;
  return <Tag color="green">Đã khớp</Tag>;
};

export const ReceiveBatchModal = ({ open, batch, expectedPackages, receivedPackages, summary, loading, onCancel, onRefresh, onAddPackage, onRemovePackage, onInspectItems, onAddEvidence, onDeleteEvidence, onResolveBatchDiscrepancy, onResolvePackageDiscrepancy, onMoveToErrorQueue, onConfirm, onCorrectWarehouse }: Props) => {
  const [form] = Form.useForm<ReceivePackageFormValues>();
  const [itemForm] = Form.useForm<{ items: PackageItemDetail[] }>();
  const [inspectionRecord, setInspectionRecord] = useState<ReceivedPackageDraft | null>(null);
  const [resolutionOpen, setResolutionOpen] = useState(false);
  const [resolutionNote, setResolutionNote] = useState("");
  const [packageResolutionRecord, setPackageResolutionRecord] = useState<ReceivedPackageDraft | null>(null);
  const [packageResolutionNote, setPackageResolutionNote] = useState("");
  const [evidenceFiles, setEvidenceFiles] = useState<UploadFile[]>([]);
  const [evidenceRecord, setEvidenceRecord] = useState<ReceivedPackageDraft | null>(null);
  const [additionalEvidenceFiles, setAdditionalEvidenceFiles] = useState<UploadFile[]>([]);
  const trackingCode = Form.useWatch("trackingCode", form)?.trim().toUpperCase() ?? "";
  const physicalCondition = Form.useWatch("physicalCondition", form) ?? "normal";
  const requiresItemInspection = Form.useWatch("requiresItemInspection", form);
  const actualWeight = Form.useWatch("weight", form);
  const matchedExpected = useMemo(() => expectedPackages.find((item) => item.trackingCode.toUpperCase() === trackingCode), [expectedPackages, trackingCode]);
  const scannedCodes = useMemo(() => new Set(receivedPackages.map((item) => item.trackingCode.toUpperCase())), [receivedPackages]);
  const progress = summary.expectedCount ? Math.min(100, Math.round((summary.receivedCount / summary.expectedCount) * 100)) : 0;
  const weightTolerance = matchedExpected?.cnWeight ? Math.max(0.5, matchedExpected.cnWeight * 0.02) : Number.POSITIVE_INFINITY;
  const hasWeightMismatch = Boolean(matchedExpected && actualWeight && Math.abs(actualWeight - matchedExpected.cnWeight) > weightTolerance);
  const showEvidence = physicalCondition !== "normal" || Boolean(requiresItemInspection) || hasWeightMismatch;

  useEffect(() => {
    if (open) form.setFieldsValue({ trackingCode: "", weight: undefined, length: undefined, width: undefined, height: undefined, physicalCondition: "normal", requiresItemInspection: false, exceptionReason: "", note: "" });
  }, [form, open]);

  useEffect(() => {
    if (!matchedExpected) return;
    form.setFieldsValue({
      weight: matchedExpected.cnWeight || undefined,
      length: matchedExpected.length || undefined,
      width: matchedExpected.width || undefined,
      height: matchedExpected.height || undefined,
    });
  }, [form, matchedExpected]);

  const activeEvidenceRecord = evidenceRecord?.receiptPackageId
    ? receivedPackages.find((record) => record.receiptPackageId === evidenceRecord.receiptPackageId) ?? evidenceRecord
    : evidenceRecord;

  const missingRows = useMemo<ReceivedPackageDraft[]>(() => expectedPackages.filter((item) => !scannedCodes.has(item.trackingCode.toUpperCase())).map((item) => ({
    id: `missing-${item.id}`, trackingCode: item.trackingCode, orderCode: item.orderCode, customerName: item.customerName,
    volumetricWeight: 0, status: "missing", weight: 0, cnWeight: item.cnWeight, weightDifference: 0,
    length: item.length, width: item.width, height: item.height, physicalCondition: "normal", requiresItemInspection: false,
    itemInspectionStatus: "not_required", items: item.items, evidences: [],
  })), [expectedPackages, scannedCodes]);
  const tableData = [...receivedPackages, ...missingRows];

  const handleScan = async () => {
    const values = await form.validateFields();
    if (evidenceRules.requiredPhysicalConditions.has(values.physicalCondition) && evidenceFiles.length === 0) {
      message.error("Vui lòng thêm ít nhất 1 ảnh minh chứng.");
      return;
    }
    const files = evidenceFiles.map((file) => file.originFileObj).filter((file): file is NonNullable<typeof file> => Boolean(file));
    await onAddPackage({ ...values, trackingCode: values.trackingCode.trim().toUpperCase() }, files);
    form.resetFields();
    form.setFieldsValue({ physicalCondition: "normal", requiresItemInspection: false });
    setEvidenceFiles([]);
    message.success(matchedExpected ? "Đã quét và đối chiếu kiện trong lô." : "Đã ghi nhận kiện ngoài lô để xử lý.");
  };

  const openItemInspection = (record: ReceivedPackageDraft) => {
    setInspectionRecord(record);
    itemForm.setFieldsValue({ items: record.items.map((item) => ({ ...item, receivedQuantity: item.receivedQuantity ?? item.expectedQuantity, conditionStatus: item.conditionStatus ?? "normal" })) });
  };

  const submitItemInspection = async () => {
    if (!inspectionRecord) return;
    const values = await itemForm.validateFields();
    await onInspectItems(inspectionRecord, values.items);
    setInspectionRecord(null);
    message.success("Đã lưu kết quả kiểm chi tiết item.");
  };

  const saveAdditionalEvidence = async () => {
    if (!activeEvidenceRecord) return;
    const files = additionalEvidenceFiles.map((file) => file.originFileObj).filter((file): file is NonNullable<typeof file> => Boolean(file));
    if (files.length) await onAddEvidence(activeEvidenceRecord, files);
    setAdditionalEvidenceFiles([]);
    setEvidenceRecord(null);
    message.success("Đã cập nhật ảnh minh chứng.");
  };

  const columns: ColumnsType<ReceivedPackageDraft> = [
    { title: "Mã vận đơn", dataIndex: "trackingCode", width: 190, fixed: "left", render: (value, record) => (
      <div className="vn-reconcile-tracking"><Text strong title={value}>{value}</Text><Text type="secondary" title={record.orderCode}>{record.orderCode}</Text></div>
    ) },
    { title: "Khách hàng", dataIndex: "customerName", width: 142, ellipsis: true },
    { title: "KL kho TQ", dataIndex: "cnWeight", width: 100, align: "right", render: (value) => `${Number(value).toFixed(2)} kg` },
    { title: "KL kho VN", dataIndex: "weight", width: 100, align: "right", render: (value, record) => record.status === "missing" ? "—" : `${Number(value).toFixed(2)} kg` },
    { title: "Chênh lệch", dataIndex: "weightDifference", width: 100, align: "right", render: (value, record) => record.status === "missing" ? "—" : <Text type={Math.abs(Number(value)) > 0.5 ? "danger" : undefined}>{Number(value) > 0 ? "+" : ""}{Number(value).toFixed(2)} kg</Text> },
    { title: "Tình trạng ngoài", dataIndex: "physicalCondition", width: 125, ellipsis: true, render: (value) => conditionLabel[value] ?? value },
    { title: "Kiểm item", width: 115, render: (_, record) => record.items.length ? <Button size="small" icon={<OrderedListOutlined />} disabled={record.status === "missing" || !record.receiptPackageId} onClick={() => openItemInspection(record)}>{record.itemInspectionStatus === "completed" ? "Xem/Sửa" : "Kiểm item"}</Button> : <Text type="secondary">Chưa có item</Text> },
    { title: "Đối soát", width: 140, render: (_, record) => <Space orientation="vertical" size={4}>{statusTag(record)}{record.status !== "missing" ? <Button size="small" type="text" icon={<CameraOutlined />} onClick={() => { setEvidenceRecord(record); setAdditionalEvidenceFiles([]); }}>Ảnh {record.evidences.length ? `(${record.evidences.length})` : ""}</Button> : null}{["mismatched", "damaged"].includes(record.status) && !record.requiresItemInspection ? <Button size="small" type="link" onClick={() => setPackageResolutionRecord(record)}>Ghi nhận xử lý</Button> : null}</Space> },
    { title: "", width: 55, fixed: "right", render: (_, record) => <Popconfirm title="Xóa lượt quét kiện này?" onConfirm={() => onRemovePackage(record)} disabled={record.status === "missing"}><Button type="text" danger icon={<DeleteOutlined />} disabled={record.status === "missing" || !record.receiptPackageId} /></Popconfirm> },
  ];

  const hasIssues = summary.hasIssues;
  const closeReceiveModal = () => { setEvidenceFiles([]); setEvidenceRecord(null); setAdditionalEvidenceFiles([]); onCancel(); };
  return (
    <>
      <Modal
        title={<div className="vn-reconcile-heading">
          <span className="vn-reconcile-heading__icon"><InboxOutlined aria-hidden /></span>
          <div className="vn-reconcile-heading__text">
            <div className="vn-reconcile-heading__title" title={`Đối soát lô ${batch.batchCode}`}>Đối soát lô {batch.batchCode}</div>
            <div className="vn-reconcile-heading__subtitle">Bước 2/2 · Quét từng kiện và kiểm item khi có bất thường</div>
          </div>
        </div>}
        open={open} onCancel={closeReceiveModal} width="min(1160px, 92vw)" centered className="vn-reconcile-modal" destroyOnClose
        footer={<Space wrap className="vn-reconcile-actions"><Button icon={<CloseOutlined />} onClick={closeReceiveModal}>Đóng</Button><Button icon={<ReloadOutlined />} loading={loading} onClick={() => void onRefresh()}>Làm mới</Button>{summary.errorCount > 0 ? <Button danger loading={loading} onClick={() => void onMoveToErrorQueue()}>Chuyển {summary.errorCount} kiện sang xử lý lỗi</Button> : null}<Button type="primary" icon={<CheckCircleOutlined />} disabled={summary.receivableCount === 0 || summary.batchResolutionPending} loading={loading} onClick={() => void onConfirm()}>Xác nhận {summary.receivableCount} kiện hợp lệ</Button></Space>}
      >
        <div className="vn-reconcile-content">
          {onCorrectWarehouse && <Alert type="warning" showIcon message="Phiếu đã nhập kho còn thiếu liên kết kho thực nhận"
            action={<Button onClick={onCorrectWarehouse}>Hiệu chỉnh kho thực nhận</Button>} />}
          <section className="vn-reconcile-stats" aria-label="Tiến độ quét kiện">
            <div className="vn-reconcile-progress">
              <span className="vn-reconcile-stat-icon"><BarcodeOutlined aria-hidden /></span>
              <div className="vn-reconcile-progress__body">
                <Text strong>Tiến độ quét kiện</Text>
                <Progress percent={progress} status={hasIssues ? "exception" : "active"} format={() => `${summary.receivedCount}/${summary.expectedCount} kiện`} />
              </div>
            </div>
            <dl className="vn-reconcile-counts">
              {[
                { label: "Thiếu", value: summary.missingCount, icon: <InboxOutlined />, tone: "orange" },
                { label: "Ngoài lô", value: summary.extraCount, icon: <InboxOutlined />, tone: "blue" },
                { label: "Hư hỏng", value: summary.damagedCount, icon: <ExclamationCircleOutlined />, tone: "red" },
                { label: "Sai lệch", value: summary.mismatchCount, icon: <SwapOutlined />, tone: "violet" },
                { label: "Chờ kiểm item", value: summary.itemInspectionPendingCount, icon: <OrderedListOutlined />, tone: "blue" },
              ].map(({ label, value, icon, tone }) => (
                <div key={label} className="vn-reconcile-count" data-tone={tone}>
                  <dt><span className="vn-reconcile-stat-icon" aria-hidden>{icon}</span>{label}</dt>
                  <dd>{value}</dd>
                </div>
              ))}
            </dl>
          </section>

          {summary.batchWeightMismatch || summary.containerMismatch ? <Alert type={summary.batchResolutionPending ? "warning" : "success"} showIcon message={summary.batchResolutionPending ? "Lô có chênh lệch ở bước tiếp nhận" : "Chênh lệch lô đã được xử lý"} description={<Space wrap><span>{summary.batchWeightMismatch ? "Khối lượng lô không khớp. " : ""}{summary.containerMismatch ? "Số bao/thùng không khớp. " : ""}</span>{summary.batchResolutionPending ? <Button size="small" type="primary" ghost onClick={() => setResolutionOpen(true)}>Ghi nhận kết quả xử lý</Button> : null}</Space>} /> : null}

          <Card size="small" className="vn-reconcile-scan" title={<Space><ScanOutlined /> Quét mã vận đơn</Space>}>
            <Form<ReceivePackageFormValues> name="vnPackageScan" form={form} layout="vertical">
              <Row gutter={[14, 10]}>
                <Col xs={24} sm={24} md={8} xl={8}><Form.Item label="Mã vận đơn" name="trackingCode" rules={[{ required: true, message: "Quét hoặc nhập mã vận đơn." }]}><Input autoFocus size="large" suffix={<BarcodeOutlined className="vn-reconcile-scan__barcode" aria-hidden />} placeholder="Quét barcode / nhập mã rồi Enter" onPressEnter={() => void handleScan()} /></Form.Item></Col>
                <Col xs={24} sm={12} md={8} xl={4}><Form.Item label="Khối lượng VN" name="weight" rules={[{ required: true, message: "Nhập khối lượng." }]}><InputNumber min={0.01} precision={2} addonAfter="kg" rootClassName="vn-reconcile-number" style={{ width: "100%" }} /></Form.Item></Col>
                <Col xs={24} sm={12} md={8} xl={4}><Form.Item label="Dài" name="length" rules={[{ required: true }]}><InputNumber min={0.01} addonAfter="cm" rootClassName="vn-reconcile-number" style={{ width: "100%" }} /></Form.Item></Col>
                <Col xs={24} sm={12} md={8} xl={4}><Form.Item label="Rộng" name="width" rules={[{ required: true }]}><InputNumber min={0.01} addonAfter="cm" rootClassName="vn-reconcile-number" style={{ width: "100%" }} /></Form.Item></Col>
                <Col xs={24} sm={12} md={8} xl={4}><Form.Item label="Cao" name="height" rules={[{ required: true }]}><InputNumber min={0.01} addonAfter="cm" rootClassName="vn-reconcile-number" style={{ width: "100%" }} /></Form.Item></Col>
              </Row>
              <Row gutter={[14, 10]}>
                <Col xs={24} md={8}><Form.Item label="Tình trạng bên ngoài" name="physicalCondition" rules={[{ required: true }]}><Select options={conditionOptions} /></Form.Item></Col>
                <Col xs={24} md={8}><Form.Item label="Kiểm chi tiết item" name="requiresItemInspection" valuePropName="checked"><Checkbox>Bắt buộc kiểm item trong kiện</Checkbox></Form.Item></Col>
                <Col xs={24} md={8}><Form.Item label="Lý do bất thường" name="exceptionReason" rules={[{ validator: (_, value) => (physicalCondition !== "normal" || requiresItemInspection) && !String(value ?? "").trim() ? Promise.reject(new Error("Nhập lý do cần kiểm.")) : Promise.resolve() }]}><Input placeholder="Móp, lệch cân, nghi thiếu..." /></Form.Item></Col>
                {showEvidence ? <Col span={24}><Form.Item label="Ảnh minh chứng" extra="JPG, PNG hoặc WEBP · tối đa 5 ảnh · 5 MB/ảnh"><PackageEvidenceUpload files={evidenceFiles} onChange={setEvidenceFiles} disabled={loading} /></Form.Item></Col> : null}
              </Row>
              <Row gutter={[14, 10]}>
                <Col xs={24} md={17} lg={18}><Form.Item label="Ghi chú kho VN" name="note" style={{ marginBottom: 0 }}><Input placeholder="Ghi chú bổ sung" /></Form.Item></Col>
                <Col xs={24} md={7} lg={6} className="vn-reconcile-submit"><Button type="primary" block size="large" icon={<ScanOutlined />} loading={loading} onClick={() => void handleScan()}>Ghi nhận kiện</Button></Col>
              </Row>
            </Form>
            {trackingCode ? <div style={{ marginTop: 12, padding: 12, borderRadius: 8, background: matchedExpected ? "#f6ffed" : "#fff2f0" }}>
              {matchedExpected ? <Descriptions size="small" column={{ xs: 1, sm: 2, lg: 4 }}><Descriptions.Item label="Kết quả"><Tag color="green">Có trong lô TQ</Tag></Descriptions.Item><Descriptions.Item label="Đơn hàng">{matchedExpected.orderCode}</Descriptions.Item><Descriptions.Item label="Khách hàng">{matchedExpected.customerName}</Descriptions.Item><Descriptions.Item label="Item">{matchedExpected.items.length} dòng / {matchedExpected.items.reduce((sum, item) => sum + item.expectedQuantity, 0)} sản phẩm</Descriptions.Item></Descriptions> : <Text type="danger">Mã này không thuộc lô {batch.batchCode}; nếu ghi nhận sẽ được đánh dấu “ngoài lô”.</Text>}
            </div> : null}
          </Card>

          {summary.receivableCount > 0 ? <Alert type="success" showIcon message={`Có ${summary.receivableCount} kiện hợp lệ có thể nhập kho`} description={summary.errorCount ? `${summary.errorCount} kiện lỗi sẽ được giữ lại ở Chờ xử lý lỗi.` : "Tất cả kiện đã đối soát đều hợp lệ."} /> : <Alert type="info" showIcon message="Không có kiện hợp lệ mới để xác nhận" description="Các kiện lỗi vẫn được xử lý độc lập và không ảnh hưởng kiện đã nhập kho." />}

          <section className="vn-reconcile-list" aria-labelledby="vn-reconcile-list-title">
            <Title id="vn-reconcile-list-title" level={5}><OrderedListOutlined aria-hidden /> Danh sách đối soát kiện</Title>
            <Table rowKey="id" columns={columns} dataSource={tableData} pagination={false}
              scroll={{ x: 1080, y: tableData.length > 4 ? "min(300px, 36dvh)" : undefined }} size="small" loading={loading} />
          </section>
        </div>
      </Modal>
      <Modal title={`Ảnh minh chứng · ${activeEvidenceRecord?.trackingCode ?? ""}`} open={Boolean(activeEvidenceRecord)} onCancel={() => { setEvidenceRecord(null); setAdditionalEvidenceFiles([]); }} okText="Lưu ảnh" cancelText="Đóng" confirmLoading={loading} okButtonProps={{ disabled: additionalEvidenceFiles.length === 0 }} onOk={() => void saveAdditionalEvidence()}>
        {activeEvidenceRecord?.evidences.length ? <Image.PreviewGroup><Space wrap size={12} style={{ marginBottom: 16 }}>{activeEvidenceRecord.evidences.map((evidence) => <div key={evidence.id} style={{ position: "relative" }}><Image src={evidence.thumbnailUrl || evidence.url} fallback={MEDIA_IMAGE_FALLBACK} preview={{ src: evidence.url }} width={96} height={82} style={{ objectFit: "cover", borderRadius: 6 }} /><Popconfirm title="Xóa ảnh minh chứng này?" onConfirm={() => void onDeleteEvidence(activeEvidenceRecord, evidence)}><Button danger size="small" shape="circle" icon={<DeleteOutlined />} style={{ position: "absolute", right: -7, top: -7 }} /></Popconfirm></div>)}</Space></Image.PreviewGroup> : <Text type="secondary">Chưa có ảnh minh chứng.</Text>}
        <div style={{ marginTop: 12 }}><PackageEvidenceUpload files={additionalEvidenceFiles} onChange={setAdditionalEvidenceFiles} existingCount={activeEvidenceRecord?.evidences.length ?? 0} disabled={loading} /></div>
      </Modal>

      <Modal
        title={<div className="vn-item-inspection-heading">
          <span className="vn-item-inspection-heading__icon"><InboxOutlined aria-hidden /></span>
          <span className="vn-item-inspection-heading__title" title={inspectionRecord?.trackingCode}>
            Kiểm chi tiết item · {inspectionRecord?.trackingCode}
          </span>
        </div>}
        open={Boolean(inspectionRecord)} onCancel={() => setInspectionRecord(null)}
        width="min(1040px, 90vw)" centered className="vn-item-inspection-modal"
        footer={<Space wrap className="vn-item-inspection-actions">
          <Button icon={<CloseOutlined />} onClick={() => setInspectionRecord(null)}>Hủy</Button>
          <Button type="primary" icon={<SaveOutlined />} loading={loading} onClick={() => void submitItemInspection()}>Lưu kết quả kiểm</Button>
        </Space>}
      >
        <Alert className="vn-item-inspection-guide" type="info" showIcon message="Đối chiếu từng item theo danh sách kho Trung Quốc"
          description="Nhân viên phải nhập số lượng thực nhận và tình trạng cho tất cả item. Hệ thống tự phát hiện thiếu/thừa hoặc hư hỏng." />
        <Form name="vnPackageItemInspection" form={itemForm} component={false}>
          <Form.List name="items">{(fields) => <Table className="vn-item-inspection-table" pagination={false} rowKey="key"
            dataSource={fields} tableLayout="fixed" scroll={{ x: 1320 }} size="small" columns={[
            {
              title: "Sản phẩm", width: 306, render: (_, field) => {
                const name = inspectionRecord?.items[field.name]?.productName;
                return <>
                  <Form.Item hidden name={[field.name, "productName"]}><Input readOnly /></Form.Item>
                  <Form.Item noStyle name={[field.name, "orderItemId"]}><Input type="hidden" /></Form.Item>
                  <div className="vn-item-inspection-product">
                    <span className="vn-item-inspection-product__placeholder"><PictureOutlined aria-hidden /></span>
                    <Tooltip title={name} trigger={["hover", "focus"]}>
                      <span className="vn-item-inspection-product__name" tabIndex={name ? 0 : undefined}>{name || "—"}</span>
                    </Tooltip>
                  </div>
                </>;
              },
            },
            {
              title: "Phân loại", width: 124, render: (_, field) => {
                const variant = inspectionRecord?.items[field.name]?.variant;
                return <>
                  <Form.Item hidden name={[field.name, "variant"]}><Input readOnly /></Form.Item>
                  <Tooltip title={variant} trigger={["hover", "focus"]}>
                    <span className="vn-item-inspection-variant" tabIndex={variant ? 0 : undefined}>{variant || "—"}</span>
                  </Tooltip>
                </>;
              },
            },
            {
              title: "SL dự kiến", width: 100, align: "center", render: (_, field) => <>
                <Form.Item hidden name={[field.name, "expectedQuantity"]}><InputNumber readOnly /></Form.Item>
                {inspectionRecord?.items[field.name]?.expectedQuantity ?? "—"}
              </>,
            },
            { title: "SL thực nhận", width: 126, render: (_, field) => <Form.Item name={[field.name, "receivedQuantity"]} rules={[{ required: true }]}><InputNumber min={0} precision={0} aria-label={`Số lượng thực nhận, dòng ${field.name + 1}`} /></Form.Item> },
            { title: "SL hỏng", width: 105, render: (_, field) => <Form.Item name={[field.name, "damagedQuantity"]}><InputNumber min={0} precision={0} aria-label={`Số lượng hỏng, dòng ${field.name + 1}`} placeholder="Chưa xác minh" /></Form.Item> },
            { title: "Loại sai lệch / hàng thực nhận", width: 240, render: (_, field) => <>
              <Form.Item name={[field.name, "discrepancyType"]}><Select allowClear placeholder="Theo số lượng và tình trạng" aria-label={`Loại sai lệch, dòng ${field.name + 1}`} options={[{ value: 'none', label: 'Theo số lượng / tình trạng' }, { value: 'missing', label: 'Thiếu sản phẩm' }, { value: 'excess', label: 'Thừa sản phẩm' }, { value: 'wrong_color', label: 'Sai màu' }, { value: 'wrong_size', label: 'Sai kích cỡ' }, { value: 'wrong_sku', label: 'Sai SKU' }, { value: 'damaged', label: 'Hỏng sản phẩm' }]} /></Form.Item>
              <Form.Item noStyle shouldUpdate>{({ getFieldValue }) => {
                const type = getFieldValue(['items', field.name, 'discrepancyType']);
                return type === 'wrong_sku' ? <Form.Item name={[field.name, 'receivedSku']} rules={[{ required: true, message: 'Nhập SKU thực nhận' }]}><Input placeholder="SKU thực nhận" aria-label={`SKU thực nhận, dòng ${field.name + 1}`} /></Form.Item> : ['wrong_color', 'wrong_size'].includes(type) ? <Form.Item name={[field.name, 'receivedVariant']} rules={[{ required: true, message: 'Nhập màu / cỡ thực nhận' }]}><Input placeholder="Màu / cỡ thực nhận" aria-label={`Màu hoặc cỡ thực nhận, dòng ${field.name + 1}`} /></Form.Item> : null;
              }}</Form.Item>
            </> },
            { title: "Tình trạng", width: 176, render: (_, field) => <Form.Item name={[field.name, "conditionStatus"]} rules={[{ required: true }]}><Select options={conditionOptions} aria-label={`Tình trạng, dòng ${field.name + 1}`} /></Form.Item> },
            { title: "Ghi chú", width: 152, render: (_, field) => <Form.Item name={[field.name, "note"]}><Input aria-label={`Ghi chú, dòng ${field.name + 1}`} /></Form.Item> },
          ]} />}</Form.List>
        </Form>
      </Modal>
      <Modal title="Ghi nhận xử lý chênh lệch lô" open={resolutionOpen} onCancel={() => setResolutionOpen(false)} okText="Xác nhận đã xử lý" cancelText="Hủy" confirmLoading={loading} okButtonProps={{ disabled: !resolutionNote.trim() }} onOk={() => void onResolveBatchDiscrepancy(resolutionNote).then(() => { setResolutionOpen(false); setResolutionNote(""); message.success("Đã ghi nhận kết quả xử lý chênh lệch lô."); })}>
        <Alert type="warning" showIcon message="Thao tác này xác nhận nhân viên đã kiểm tra chứng từ/biên bản và chấp nhận kết quả thực nhận." style={{ marginBottom: 16 }} />
        <Input.TextArea rows={4} maxLength={500} showCount value={resolutionNote} onChange={(event) => setResolutionNote(event.target.value)} placeholder="Nêu nguyên nhân chênh lệch và cách xử lý..." />
      </Modal>
      <Modal title={`Xử lý sai lệch kiện · ${packageResolutionRecord?.trackingCode ?? ""}`} open={Boolean(packageResolutionRecord)} onCancel={() => setPackageResolutionRecord(null)} okText="Xác nhận đã xử lý" cancelText="Hủy" confirmLoading={loading} okButtonProps={{ disabled: !packageResolutionNote.trim() }} onOk={() => packageResolutionRecord && void onResolvePackageDiscrepancy(packageResolutionRecord, packageResolutionNote).then(() => { setPackageResolutionRecord(null); setPackageResolutionNote(""); message.success("Đã ghi nhận xử lý sai lệch kiện."); })}>
        <Alert type="warning" showIcon message="Chỉ xác nhận sau khi đã cân/kiểm tra thực tế hoặc có biên bản xử lý." style={{ marginBottom: 16 }} />
        <Input.TextArea rows={4} maxLength={500} showCount value={packageResolutionNote} onChange={(event) => setPackageResolutionNote(event.target.value)} placeholder="Nguyên nhân sai lệch và kết quả xử lý..." />
      </Modal>
    </>
  );
};
