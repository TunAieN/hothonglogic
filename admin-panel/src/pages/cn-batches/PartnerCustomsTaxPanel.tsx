import { useEffect, useRef, useState } from 'react';
import { Alert, Button, Card, Form, Input, InputNumber, Select, Space, Statistic, Table } from 'antd';
import { crossBorderRequest } from '../../providers/crossBorderTransport';
import { businessDate } from '../revenue-report/presentation';

type Kind = 'advance' | 'settlement';
type Entry = { id: number; kind: Kind; amount_vnd: number; occurred_at: string; created_at: string; reference: string; actor: string; note?: string };
type View = { partner?: string; official?: { record_id: number; reference?: string; confirmed_at: string; duty_vnd: string; vat_vnd: string; total_vnd: string };
  advanced_vnd: number; settled_vnd: number; payable_vnd: number;
  status: 'unconfirmed' | 'no_advance' | 'outstanding' | 'partial' | 'settled'; can_record: boolean; history: Entry[] };
type Fields = { kind: Kind; amount_vnd: string; occurred_at: string; reference: string; note?: string };
const vnd = (value: number | string) => `${BigInt(value).toLocaleString('vi-VN')} ₫`;
const states = { unconfirmed: 'Chưa xác nhận thuế', no_advance: 'Chưa ghi nhận khoản ứng', outstanding: 'Chờ quyết toán',
  partial: 'Đã quyết toán một phần', settled: 'Đã quyết toán đủ' };
const verbs = { advance: 'Ghi nhận đối tác ứng thuế', settlement: 'Ghi nhận đã quyết toán' };

export function PartnerCustomsTaxPanel({ batchId, refresh }: { batchId: string; refresh: number }) {
  const path = `cn-batches/${encodeURIComponent(batchId)}/partner-customs-tax`;
  const [form] = Form.useForm<Fields>();
  const [data, setData] = useState<View>();
  const [error, setError] = useState('');
  const [success, setSuccess] = useState('');
  const [busy, setBusy] = useState(false);
  const [retry, setRetry] = useState(0);
  const pending = useRef<{ signature: string; key: string } | null>(null);
  useEffect(() => {
    const controller = new AbortController();
    crossBorderRequest<View>(path, 'GET', undefined, controller.signal)
      .then(result => { if (!controller.signal.aborted) { setData(result); setError(''); } })
      .catch((reason: Error) => { if (!controller.signal.aborted) setError(reason.message); });
    return () => controller.abort();
  }, [path, refresh, retry]);
  const save = async (fields: Fields) => {
    if (busy) return;
    const occurred_at = new Date(`${fields.occurred_at}:00+07:00`).toISOString();
    const payload = { ...fields, reference: fields.reference.trim(), occurred_at };
    const signature = JSON.stringify(payload);
    if (pending.current?.signature !== signature) pending.current = { signature, key: crypto.randomUUID() };
    setBusy(true);
    setError('');
    setSuccess('');
    try {
      setData(await crossBorderRequest<View>(path, 'POST', { ...payload, request_key: pending.current.key }));
      setSuccess('Đã ghi nhận chứng từ đối soát thuế.');
      form.resetFields();
      pending.current = null;
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Không thể ghi nhận chứng từ.');
    } finally {
      setBusy(false);
    }
  };
  return <Card size="small" title="Đối soát thuế với đối tác" style={{ marginBlock: 16 }}>
    {error && <Alert type="error" showIcon title={error} action={<Button size="small" onClick={() => setRetry(value => value + 1)}>Tải lại</Button>} />}
    {success && <Alert type="success" showIcon title={success} />}
    {data && <>
      <p>{data.partner || 'Chưa gắn đối tác'} · {states[data.status]}</p>
      {data.official && <p>Hồ sơ #{data.official.record_id}{data.official.reference && ` · ${data.official.reference}`} · {businessDate(data.official.confirmed_at, true)}
        {' · '}Thuế nhập khẩu {vnd(data.official.duty_vnd)} · VAT {vnd(data.official.vat_vnd)} · Tổng {vnd(data.official.total_vnd)}</p>}
      <Space wrap size="large">
        <Statistic title="Đối tác đã ứng" value={vnd(data.advanced_vnd)} />
        <Statistic title="Đã quyết toán" value={vnd(data.settled_vnd)} />
        <Statistic title="Còn phải trả" value={vnd(data.payable_vnd)} />
      </Space>
      {data.official && data.partner && data.can_record && <Form<Fields> form={form} layout="vertical" style={{ marginTop: 12 }}
        initialValues={{ kind: 'advance' }} disabled={busy} onFinish={save}>
        <Space wrap align="start">
          <Form.Item name="kind" label="Nghiệp vụ" rules={[{ required: true }]}><Select style={{ width: 225 }}
            options={Object.entries(verbs).map(([value, label]) => ({ value, label }))} /></Form.Item>
          <Form.Item name="amount_vnd" label="Số tiền VND" rules={[{ required: true }]}><InputNumber stringMode min={1} max={9999999999999} precision={0} style={{ width: 155 }} /></Form.Item>
          <Form.Item name="occurred_at" label="Ngày chứng từ (UTC+7)" rules={[{ required: true }]}><Input type="datetime-local" /></Form.Item>
          <Form.Item name="reference" label="Mã chứng từ ứng / quyết toán" rules={[{ required: true, whitespace: true }]}><Input maxLength={120} /></Form.Item>
        </Space>
        <Form.Item name="note" label="Ghi chú"><Input.TextArea maxLength={1000} autoSize /></Form.Item>
        <Button type="primary" htmlType="submit" loading={busy}>Xác nhận ghi nhận chứng từ</Button>
      </Form>}
      {data.history.length > 0 && <Table<Entry> rowKey="id" size="small" dataSource={data.history} style={{ marginTop: 14 }} scroll={{ x: 720 }}
        pagination={{ pageSize: 5, showSizeChanger: false }} columns={[
          { title: 'Nghiệp vụ', dataIndex: 'kind', render: (value: Kind) => verbs[value] },
          { title: 'Số tiền', dataIndex: 'amount_vnd', render: vnd },
          { title: 'Chứng từ', dataIndex: 'reference' }, { title: 'Ngày chứng từ', dataIndex: 'occurred_at', render: value => businessDate(value, true) },
          { title: 'Người ghi nhận', dataIndex: 'actor' }, { title: 'Ngày ghi nhận', dataIndex: 'created_at', render: value => businessDate(value, true) },
          { title: 'Ghi chú', dataIndex: 'note' },
        ]} />}
    </>}
  </Card>;
}
