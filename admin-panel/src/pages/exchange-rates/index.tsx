import { useState } from "react";
import { Alert, Button, DatePicker, Form, InputNumber, Modal, Popconfirm, Space, Table, Tag, Typography, message } from "antd";
import { CheckCircleOutlined, CloseCircleOutlined } from "@ant-design/icons";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import dayjs from "dayjs";
import type { ColumnsType } from "antd/es/table";
import {
  activateExchangeRate,
  createExchangeRate,
  deactivateExchangeRate,
  fetchExchangeRates,
  rateDate,
  type ExchangeRate,
} from "./api";
import { formatExchangeRate } from "../../shared/utils/currency";
import { Can } from "../../shared/auth/Can";
import { SyncPanel } from "./SyncPanel";
import { appliedRateStatus } from "./availability";

const { Text } = Typography;

type FormValues = {
  rate: number;
  effective_from?: dayjs.Dayjs | null;
  effective_to?: dayjs.Dayjs | null;
};

export const ExchangeRatesPage = () => {
  const [form] = Form.useForm<FormValues>();
  const [open, setOpen] = useState(false);
  const [messageApi, contextHolder] = message.useMessage();
  const queryClient = useQueryClient();

  const { data = [], isLoading, refetch } = useQuery({
    queryKey: ["exchange-rates"],
    queryFn: fetchExchangeRates,
  });

  const createMutation = useMutation({
    mutationFn: createExchangeRate,
    onSuccess: async () => {
      messageApi.success("Đã tạo tỷ giá mới");
      setOpen(false);
      form.resetFields();
      await queryClient.invalidateQueries({ queryKey: ["exchange-rates"] });
      await queryClient.invalidateQueries({ queryKey: ["exchange-sync"] });
    },
    onError: (error) => messageApi.error(error instanceof Error ? error.message : "Không tạo được tỷ giá"),
  });

  const activateMutation = useMutation({
    mutationFn: activateExchangeRate,
    onSuccess: async () => {
      messageApi.success("Đã kích hoạt tỷ giá");
      await queryClient.invalidateQueries({ queryKey: ["exchange-rates"] });
      await queryClient.invalidateQueries({ queryKey: ["exchange-sync"] });
    },
    onError: (error) => messageApi.error(error instanceof Error ? error.message : "Không kích hoạt được tỷ giá"),
  });

  const deactivateMutation = useMutation({
    mutationFn: deactivateExchangeRate,
    onSuccess: async () => {
      messageApi.success("Đã ngừng tỷ giá");
      await queryClient.invalidateQueries({ queryKey: ["exchange-rates"] });
      await queryClient.invalidateQueries({ queryKey: ["exchange-sync"] });
    },
    onError: (error) => messageApi.error(error instanceof Error ? error.message : "Không ngừng được tỷ giá"),
  });


  const columns: ColumnsType<ExchangeRate> = [
    { title: "Từ tiền tệ", dataIndex: "from_currency", width: 120 },
    { title: "Đến tiền tệ", dataIndex: "to_currency", width: 120 },
    { title: "Tỷ giá", dataIndex: "rate", render: (value) => <Text strong>{formatExchangeRate(value)}</Text> },
    {
      title: "Hiệu lực từ",
      dataIndex: "effective_from",
      render: (value) => (value ? rateDate(value).format("DD/MM/YYYY HH:mm") : "-"),
    },
    {
      title: "Hiệu lực đến",
      dataIndex: "effective_to",
      render: (value) => (value ? rateDate(value).format("DD/MM/YYYY HH:mm") : "-"),
    },
    {
      title: "Trạng thái",
      dataIndex: "is_active",
      render: (_, record) => { const status = appliedRateStatus(record); return <Tag color={status.color}>{status.label}</Tag>; },
    },
    { title: "Người cập nhật", render: (_, record) => record.creator?.name ?? "-" },
    {
      title: "Thao tác",
      key: "actions",
      align: "right",
      render: (_, record) => (
        <Space>
          {!record.is_active && (
            <Can permission="exchange_rates.update">
            <Popconfirm
              title="Kích hoạt tỷ giá này?"
              description="Tỷ giá active hiện tại sẽ bị ngừng. Các đơn đã chốt trước đó vẫn giữ snapshot cũ."
              okText="Kích hoạt"
              cancelText="Hủy"
              onConfirm={() => activateMutation.mutate(record.id)}
            >
              <Button loading={activateMutation.isPending} disabled={activateMutation.isPending || deactivateMutation.isPending} icon={<CheckCircleOutlined />}>Kích hoạt</Button>
            </Popconfirm>
            </Can>
          )}
          {record.is_active && (
            <Can permission="exchange_rates.update">
            <Popconfirm
              title="Ngừng tỷ giá active?"
              description="Sau khi ngừng, đơn mới sẽ không thể chốt tỷ giá cho đến khi có tỷ giá active khác."
              okText="Ngừng"
              cancelText="Hủy"
              onConfirm={() => deactivateMutation.mutate(record.id)}
            >
              <Button loading={deactivateMutation.isPending} disabled={activateMutation.isPending || deactivateMutation.isPending} icon={<CloseCircleOutlined />}>Ngừng</Button>
            </Popconfirm>
            </Can>
          )}
        </Space>
      ),
    },
  ];

  const handleSubmit = async () => {
    const values = await form.validateFields();
    if (createMutation.isPending) return;
    createMutation.mutate({
      from_currency: "CNY",
      to_currency: "VND",
      rate: values.rate,
      effective_from: values.effective_from?.toISOString() ?? null,
      effective_to: values.effective_to?.toISOString() ?? null,
      is_active: true,
    });
  };

  return (
    <div className="fx-page">
      {contextHolder}
      <SyncPanel onCreateManual={() => setOpen(true)} onRefresh={() => refetch()} appliedHistory={
        <Table rowKey="id" size="small" loading={isLoading} columns={columns} dataSource={data} scroll={{ x: 850 }} pagination={{ pageSize: 5, showSizeChanger: false }} />
      } />

      <Modal title="Tạo tỷ giá mới" open={open} onCancel={() => setOpen(false)} onOk={handleSubmit} confirmLoading={createMutation.isPending} okText="Tạo và kích hoạt" cancelText="Hủy">
        <Form form={form} layout="vertical" initialValues={{ effective_from: dayjs() }}>
          <Alert type="info" showIcon title="Tạo tỷ giá active mới sẽ ngừng tỷ giá active hiện tại. Lịch sử tỷ giá cũ vẫn được giữ." style={{ marginBottom: 16 }} />
          <Form.Item label="1 CNY bằng bao nhiêu VND" name="rate" rules={[{ required: true, message: "Nhập tỷ giá" }, { type: "number", min: 0.0001, message: "Tỷ giá phải lớn hơn 0" }]}>
            <InputNumber style={{ width: "100%" }} min={0} precision={4} controls={false} />
          </Form.Item>
          <Form.Item label="Hiệu lực từ" name="effective_from">
            <DatePicker showTime style={{ width: "100%" }} format="DD/MM/YYYY HH:mm" />
          </Form.Item>
          <Form.Item label="Hiệu lực đến" name="effective_to">
            <DatePicker showTime style={{ width: "100%" }} format="DD/MM/YYYY HH:mm" />
          </Form.Item>
        </Form>
      </Modal>
    </div>
  );
};
