import { useEffect, useState } from 'react';
import { Alert, Button, Drawer, Form, Input, Modal, Switch, Table, Tag } from 'antd';
import { consignmentApi } from '../../consignments/api';
import type { Warehouse } from '../../consignments/api';

const fields = [
  ['recipient', 'Người nhận'], ['phone', 'Điện thoại Trung Quốc'], ['province', 'Tỉnh'],
  ['city', 'Thành phố'], ['district', 'Quận/huyện'], ['address_zh', 'Địa chỉ chi tiết tiếng Trung'],
  ['postal_code', 'Mã bưu chính'], ['instructions', 'Hướng dẫn ghi mã khách hàng'],
];

export function ConsignmentWarehouseAddresses({ editable, onClose }: { editable: boolean; onClose: () => void }) {
  const [rows, setRows] = useState<Warehouse[]>([]);
  const [selected, setSelected] = useState<Warehouse>();
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [retry, setRetry] = useState(0);
  const [form] = Form.useForm();

  useEffect(() => {
    let active = true;
    setError('');
    setLoading(true);
    consignmentApi<Warehouse[]>('/warehouses')
      .then(result => { if (active) setRows(result); })
      .catch(reason => { if (active) setError(reason.message); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [retry]);

  const save = async () => {
    const values = await form.validateFields().catch(() => undefined);
    if (!values || !selected) return;
    setSaving(true);
    setError('');
    try {
      await consignmentApi(`/warehouses/${selected.id}`, values);
      setSelected(undefined);
      setRetry(value => value + 1);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Chưa thể cập nhật địa chỉ kho.');
    } finally {
      setSaving(false);
    }
  };

  return <>
    <Drawer title="Địa chỉ nhận hàng ký gửi" open onClose={onClose} width="min(900px, 96vw)">
      {error && !selected && <Alert type="error" showIcon title={error}
        action={<Button size="small" onClick={() => setRetry(value => value + 1)}>Tải lại</Button>} />}
      <Table<Warehouse> rowKey="id" dataSource={rows} loading={loading} scroll={{ x: 580 }} columns={[
        { title: 'Kho', dataIndex: 'name' },
        { title: 'Tiếp nhận ký gửi', render: (_, row) => <Tag color={row.consignment_enabled ? 'green' : 'default'}>{row.consignment_enabled ? 'Đang tiếp nhận' : 'Tạm ngừng'}</Tag> },
        { title: 'Địa chỉ', render: (_, row) => row.consignment_address_fields?.address_zh || 'Chưa cấu hình' },
        ...(editable ? [{ title: 'Thao tác', render: (_: unknown, row: Warehouse) => <Button onClick={() => {
          form.resetFields();
          form.setFieldsValue({ consignment_enabled: Boolean(row.consignment_enabled), address: row.consignment_address_fields || {} });
          setSelected(row);
        }}>Cập nhật địa chỉ</Button> }] : []),
      ]} />
    </Drawer>
    <Modal title={selected?.name} open={!!selected} confirmLoading={saving} okText="Lưu địa chỉ"
      onCancel={() => { if (!saving) { setSelected(undefined); setError(''); } }} onOk={() => void save()}>
      {error && selected && <Alert type="error" showIcon title={error} />}
      <Form form={form} layout="vertical">
        <Form.Item name="consignment_enabled" label="Tiếp nhận ký gửi" valuePropName="checked"><Switch /></Form.Item>
        {fields.map(([name, label]) => <Form.Item key={name} name={['address', name]} label={label}
          rules={[{ required: ['recipient', 'phone', 'address_zh'].includes(name) }]}><Input /></Form.Item>)}
      </Form>
    </Modal>
  </>;
}
