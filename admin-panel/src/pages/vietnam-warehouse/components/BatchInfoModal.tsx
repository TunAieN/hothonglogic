import { useEffect } from "react";
import { Alert, Button, Checkbox, DatePicker, Form, Input, InputNumber, Modal, Select, Space, Tag } from "antd";
import {
  BarcodeOutlined, CalendarOutlined, CarOutlined, CloseOutlined, ColumnWidthOutlined, DashboardOutlined,
  EnvironmentOutlined, InboxOutlined, ScanOutlined, TruckOutlined,
} from "@ant-design/icons";
import type { BatchInfoFormValues, VietnamWarehouseBatch } from "../types";

import "./batch-info-modal.css";

type Props = { open: boolean; batch: VietnamWarehouseBatch; initialValues: BatchInfoFormValues; loading?: boolean; onCancel: () => void; onStart: (values: BatchInfoFormValues) => Promise<void> | void };
const conditionOptions = [
  { label: "Nguyên vẹn", value: "normal" }, { label: "Móp méo", value: "dented" },
  { label: "Rách bao/thùng", value: "torn" }, { label: "Ướt", value: "wet" },
  { label: "Vỡ/hỏng", value: "broken" }, { label: "Có dấu hiệu đã mở", value: "opened" },
  { label: "Khác", value: "other" },
];

export const BatchInfoModal = ({ batch, open, initialValues, loading, onCancel, onStart }: Props) => {
  const [form] = Form.useForm<BatchInfoFormValues>();
  const actualWeight = Form.useWatch("actualBatchWeight", form) ?? 0;
  const actualContainers = Form.useWatch("actualContainerCount", form) ?? 0;
  const outerCondition = Form.useWatch("outerCondition", form) ?? "normal";
  const remeasureDimensions = Form.useWatch("remeasureDimensions", form);
  const weightDifference = actualWeight - batch.dispatchWeight;
  const hasWeightIssue = batch.dispatchWeight > 0 && Math.abs(weightDifference) > Math.max(0.5, batch.dispatchWeight * 0.02);
  const hasContainerIssue = batch.transportContainerCount > 0 && actualContainers !== batch.transportContainerCount;

  useEffect(() => { if (open) form.setFieldsValue(initialValues); }, [form, initialValues, open]);

  const dispatchGroups = [
    [
      { label: "Hành trình", icon: <EnvironmentOutlined />, value: [batch.originWarehouseName, batch.destinationWarehouseName].filter(Boolean).join(" → ") },
      { label: "Khối lượng xuất", icon: <DashboardOutlined />, value: batch.dispatchWeight ? `${batch.dispatchWeight.toFixed(2)} kg` : undefined },
      { label: "Đơn vị vận chuyển", icon: <CarOutlined />, value: batch.carrierName },
    ],
    [
      { label: "Số kiện", icon: <InboxOutlined />, value: `${batch.totalPackages} kiện` },
      { label: "Đóng gói", icon: <InboxOutlined />, value: batch.packagingType },
      { label: "Kích thước lô", icon: <ColumnWidthOutlined />, value: batch.dispatchLength && batch.dispatchWidth && batch.dispatchHeight
        ? `${batch.dispatchLength} × ${batch.dispatchWidth} × ${batch.dispatchHeight} cm` : "Không đo ở kho TQ" },
    ],
    [
      { label: "Số bao/thùng", icon: <InboxOutlined />, value: batch.transportContainerCount || undefined },
      { label: "Mã chuyến", icon: <BarcodeOutlined />, value: batch.transportCode },
      { label: "Dự kiến đến", icon: <CalendarOutlined />, value: batch.expectedArrivalAt ? new Date(batch.expectedArrivalAt).toLocaleString("vi-VN") : undefined },
    ],
  ];

  return (
    <Modal
      title={
        <div className="vn-batch-info-heading">
          <span className="vn-batch-info-heading__icon"><InboxOutlined aria-hidden /></span>
          <div>
            <div className="vn-batch-info-heading__title">Tiếp nhận lô hàng tại kho Việt Nam</div>
            <div className="vn-batch-info-heading__subtitle">Bước 1/2 · Đối chiếu tình trạng ngoài và thông tin bàn giao</div>
          </div>
        </div>
      }
      open={open} onCancel={onCancel} width="min(94vw, 1080px)" centered className="vn-batch-info-modal" destroyOnClose
      footer={<Space wrap className="vn-batch-info-actions"><Button icon={<CloseOutlined />} onClick={onCancel}>Hủy</Button><Button type="primary" icon={<ScanOutlined />} loading={loading} onClick={() => void form.validateFields().then(onStart)}>Lưu và quét kiện</Button></Space>}
    >
      <div className="vn-batch-info-content">
        <section className="vn-batch-info-dispatch" aria-labelledby="vn-batch-dispatch-title">
          <div className="vn-batch-info-dispatch__heading">
            <span><TruckOutlined aria-hidden /></span>
            <h3 id="vn-batch-dispatch-title">Thông tin xuất kho Trung Quốc</h3>
            <Tag color="blue" title={batch.batchCode}>{batch.batchCode || "—"}</Tag>
          </div>
          <div className="vn-batch-info-dispatch__groups">
            {dispatchGroups.map((group) => (
              <dl key={group[0].label}>
                {group.map(({ label, icon, value }) => (
                  <div key={label}>
                    <dt><span aria-hidden>{icon}</span>{label}</dt>
                    <dd title={value == null ? undefined : String(value)}>{value || "—"}</dd>
                  </div>
                ))}
              </dl>
            ))}
          </div>
        </section>

        <Form<BatchInfoFormValues> name="vnBatchReceipt" form={form} layout="vertical" requiredMark className="vn-batch-info-form">
          <Form.Item className="vn-batch-info-code" label="Mã lô hàng" name="batchCode"><Input readOnly /></Form.Item>
          <Form.Item name="warehouseId" hidden><Input /></Form.Item>
          <Form.Item name="confirmWarehouse" valuePropName="checked" rules={[{ validator: (_, confirmed) =>
            confirmed && initialValues.warehouseId ? Promise.resolve() : Promise.reject(new Error("Xác nhận đúng kho thực nhận trước khi tiếp tục.")) }]}>
            <Checkbox disabled={!initialValues.warehouseId}>
              {initialValues.warehouseId
                ? `Xác nhận kho thực nhận #${initialValues.warehouseId}${initialValues.warehouseId === batch.destinationWarehouseId ? ` · ${batch.destinationWarehouseName}` : ""}`
                : "Lô chưa có kho nhận Việt Nam. Kiểm tra thông tin lô trước khi tiếp nhận."}
            </Checkbox>
          </Form.Item>
          <Form.Item className="vn-batch-info-date" label="Thời gian nhận thực tế" name="receivedAt" rules={[{ required: true, message: "Chọn thời gian nhận lô." }]}>
            <DatePicker showTime format="DD/MM/YYYY HH:mm" style={{ width: "100%" }} classNames={{ popup: { root: "vn-batch-info-date-popup" } }} />
          </Form.Item>
          <Form.Item className="vn-batch-info-count" label="Số bao/thùng thực nhận" name="actualContainerCount" rules={[{ required: true, message: "Nhập số bao/thùng." }]}>
            <InputNumber min={1} precision={0} style={{ width: "100%" }} rootClassName="vn-batch-info-number" addonAfter="bao/thùng" />
          </Form.Item>
          <Form.Item className="vn-batch-info-weight" label="Khối lượng cân thực tế" name="actualBatchWeight" rules={[{ required: true, message: "Nhập khối lượng thực tế." }]}>
            <InputNumber min={0.01} precision={2} style={{ width: "100%" }} rootClassName="vn-batch-info-number" addonAfter="kg" />
          </Form.Item>
          <Form.Item className="vn-batch-info-condition" label="Tình trạng bên ngoài" name="outerCondition" rules={[{ required: true, message: "Chọn tình trạng lô." }]}>
            <Select options={conditionOptions} />
          </Form.Item>
          <div className="vn-batch-info-measure">
            <Form.Item name="remeasureDimensions" valuePropName="checked">
              <Checkbox>Thực hiện đo lại tại kho VN</Checkbox>
            </Form.Item>
            {remeasureDimensions ? (
              <section className="vn-batch-info-measure__card" aria-labelledby="vn-batch-measure-title">
                <h3 id="vn-batch-measure-title"><ColumnWidthOutlined aria-hidden /> Đo lại kích thước lô</h3>
                <div className="vn-batch-info-measure__fields">
                  {(["length", "width", "height"] as const).map((field, index) => (
                    <Form.Item key={field} label={["Dài", "Rộng", "Cao"][index]} name={field} rules={[{ required: true, message: "Không được để trống." }]}>
                      <InputNumber min={0.01} precision={1} style={{ width: "100%" }} rootClassName="vn-batch-info-number" addonAfter="cm" />
                    </Form.Item>
                  ))}
                </div>
              </section>
            ) : null}
          </div>
          <Form.Item className="vn-batch-info-note" label="Ghi chú tiếp nhận" name="note" rules={[{ validator: (_, value) => outerCondition !== "normal" && !String(value ?? "").trim() ? Promise.reject(new Error("Cần mô tả khi lô hàng không nguyên vẹn.")) : Promise.resolve() }]}>
            <Input.TextArea rows={3} maxLength={500} showCount placeholder="Mô tả tình trạng bàn giao, ảnh biên bản hoặc lưu ý xử lý..." />
          </Form.Item>
        </Form>

        {hasWeightIssue || hasContainerIssue || outerCondition !== "normal" ? <Alert type="warning" showIcon message="Phát hiện chênh lệch khi tiếp nhận" description={[hasWeightIssue ? `Khối lượng lệch ${weightDifference > 0 ? "+" : ""}${weightDifference.toFixed(2)} kg.` : "", hasContainerIssue ? `Số bao/thùng: TQ ${batch.transportContainerCount}, VN ${actualContainers}.` : "", outerCondition !== "normal" ? "Tình trạng bên ngoài không nguyên vẹn." : ""].filter(Boolean).join(" ") + " Lô vẫn có thể quét kiện nhưng chưa được xác nhận nhập kho cho tới khi xử lý."} /> : <Alert type="success" showIcon message="Thông tin bàn giao ban đầu khớp với dữ liệu xuất kho Trung Quốc." />}
      </div>
    </Modal>
  );
};
