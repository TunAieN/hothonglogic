import { Button, Col, DatePicker, Form, Input, Row, Select, Space } from "antd";
import { ManagementFilterPanel } from "../../../shared/components/ManagementFilterPanel";
import { ReloadOutlined, SearchOutlined } from "@ant-design/icons";
import type { VietnamWarehouseFilterValues, VietnamWarehouseStatus } from "../types";

type Props = {
  form: ReturnType<typeof Form.useForm<VietnamWarehouseFilterValues>>[0];
  customerOptions: string[];
  receiverOptions: string[];
  activeTab: string;
  activeFilterCount: number;
  onSearch: (values: VietnamWarehouseFilterValues) => void;
  onReset: () => void;
};

const STATUS_OPTIONS: Array<{ label: string; value: VietnamWarehouseStatus }> = [
  { label: "Chờ đối soát", value: "pending_check" },
  { label: "Đã kiểm", value: "checked" },
  { label: "Thiếu kiện", value: "missing" },
  { label: "Thừa kiện", value: "extra" },
  { label: "Đã nhập kho Việt Nam", value: "arrived_vn" },
];

export const VietnamWarehouseFilters = ({
  form,
  customerOptions,
  receiverOptions,
  activeTab,
  activeFilterCount,
  onSearch,
  onReset,
}: Props) => {
  return (
    <ManagementFilterPanel activeFilterCount={activeFilterCount}>
      <Form<VietnamWarehouseFilterValues> name="vnWarehouseFilters" form={form} layout="vertical" onFinish={onSearch}>
        <Row gutter={[16, 0]}>
          <Col xs={24} md={12} xl={8}>
            <Form.Item label="Mã lô hàng" name="batchCode">
              <Input placeholder="Nhập mã lô hàng" />
            </Form.Item>
          </Col>
          <Col xs={24} md={12} xl={8}>
            <Form.Item label="Kho nhận" name="warehouseName">
              <Input placeholder="Nhập tên kho Việt Nam" />
            </Form.Item>
          </Col>
          {activeTab === "errors" ? <>
            <Col xs={24} md={12} xl={8}>
              <Form.Item label="Loại lỗi" name="errorType">
                <Select allowClear placeholder="Tất cả" options={[{ label: "Hư hỏng", value: "damaged" }, { label: "Sai lệch", value: "mismatched" }, { label: "Kiện ngoài lô", value: "extra" }, { label: "Chờ kiểm item", value: "item_inspection" }]} />
              </Form.Item>
            </Col>
            <Col xs={24} md={12} xl={8}>
              <Form.Item label="Trạng thái xử lý" name="resolutionStatus">
                <Select allowClear placeholder="Tất cả" options={[{ label: "Chờ xử lý", value: "pending" }, { label: "Đã xử lý", value: "resolved" }]} />
              </Form.Item>
            </Col>
          </> : null}
          {activeTab === "checking" ? (
            <Col xs={24} md={12} xl={8}>
              <Form.Item label="Trạng thái" name="status">
                <Select allowClear placeholder="Tất cả" options={STATUS_OPTIONS} />
              </Form.Item>
            </Col>
          ) : null}
          <Col xs={24} md={12} xl={8}>
            <Form.Item label="Mã vận đơn" name="trackingCode">
              <Input placeholder="Nhập mã vận đơn" />
            </Form.Item>
          </Col>
          <Col xs={24} md={12} xl={8}>
            <Form.Item label="Khách hàng" name="customerName">
              <Select
                allowClear
                placeholder="Tất cả"
                options={customerOptions.map((item) => ({ label: item, value: item }))}
              />
            </Form.Item>
          </Col>
          <Col xs={24} md={12} xl={8}>
            <Form.Item label="Nhận từ ngày" name="receivedFrom">
              <DatePicker format="DD/MM/YYYY" style={{ width: "100%" }} placeholder="Chọn ngày" />
            </Form.Item>
          </Col>
          <Col xs={24} md={12} xl={8}>
            <Form.Item label="Đến ngày" name="receivedTo">
              <DatePicker format="DD/MM/YYYY" style={{ width: "100%" }} placeholder="Chọn ngày" />
            </Form.Item>
          </Col>
          <Col xs={24} md={12} xl={8}>
            <Form.Item label="Người nhận" name="receiverName">
              <Select
                allowClear
                placeholder="Tất cả"
                options={receiverOptions.map((item) => ({ label: item, value: item }))}
              />
            </Form.Item>
          </Col>
        </Row>

        <Space wrap>
          <Button type="primary" htmlType="submit" icon={<SearchOutlined />}>
            Tìm kiếm
          </Button>
          <Button icon={<ReloadOutlined />} onClick={onReset}>
            Reset
          </Button>
        </Space>
      </Form>
    </ManagementFilterPanel>
  );
};
