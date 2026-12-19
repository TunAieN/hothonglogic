import { useCallback, useEffect, useRef, useState } from 'react';
import { Alert, Button, Card, Form, Input, Select, Table, Tag, Tabs, Upload, message } from 'antd';
import type { UploadFile } from 'antd';
import { PaperClipOutlined, PlusOutlined, RightOutlined } from '@ant-design/icons';
import { useGetIdentity } from '@refinedev/core';
import { BACKEND_API_URL, getGraphqlAuthHeaders } from '../../providers/graphqlClient';
import { caseRequest, money, date, type CaseDetail, type Workspace } from './api';
import { RefundDialog, RefundRow, WalletRefundDetail, labels, phase } from './WalletRefundDialog';
import './wallet-refunds.css';

type Row = {
  type: string; id: number; code: string; created_at: string; status: string; requested_vnd?: number; description?: string;
  customer?: { name: string; code: string }; order?: { order_code: string; status: string };
  refunds: { amount_vnd: number; status: string }[];
};
type OrderOption = {
  id: number; order_code: string; status: string; product_total_vnd: number | null; received_deposit_vnd: number;
  customer?: { name: string; code: string };
};

async function walletRequest<T>(path = '', body?: object, signal?: AbortSignal): Promise<T> {
  const response = await fetch(`${BACKEND_API_URL}/api/wallet-cancellations${path}`, {
    method: body ? 'POST' : 'GET',
    headers: { ...getGraphqlAuthHeaders(), Accept: 'application/json', 'Content-Type': 'application/json' },
    ...(body ? { body: JSON.stringify(body) } : {}), cache: 'no-store', signal,
  });
  const result = await response.json();
  if (!response.ok) throw new Error(result.message || 'Không thể xử lý yêu cầu hoàn tiền.');
  return result;
}

const filters = [
  ['all', 'Tất cả'], ['proposed', 'Chờ duyệt'], ['approved', 'Chờ hoàn'], ['executed', 'Chờ đối soát'],
  ['reconciled', 'Chờ hoàn tất hủy'], ['completed', 'Hoàn thành'], ['rejected', 'Từ chối'],
];
const rowActions = { proposed: 'Duyệt yêu cầu', reviewed: 'Duyệt yêu cầu', approved: 'Hoàn vào ví', executed: 'Đối soát', reconciled: 'Xem kết quả', completed: 'Chi tiết', rejected: 'Chi tiết' };

export function WalletRefundPage() {
  const [counts, setCounts] = useState<Record<string, number>>({});
  const [rows, setRows] = useState<Row[]>([]);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [query, setQuery] = useState('');
  const [tab, setTab] = useState('all');
  const [loading, setLoading] = useState(false);
  const [working, setWorking] = useState(false);
  const [listError, setListError] = useState('');
  const [dialogError, setDialogError] = useState('');
  const [creating, setCreating] = useState(false);
  const [options, setOptions] = useState<OrderOption[]>([]);
  const [selected, setSelected] = useState<OrderOption>();
  const [detail, setDetail] = useState<CaseDetail>();
  const [permissions, setPermissions] = useState<string[]>([]);
  const [proofs, setProofs] = useState<UploadFile[]>([]);
  const [form] = Form.useForm<{ order_id: number; reason: string }>();
  const { data: identity } = useGetIdentity<{ id: string | number }>();
  const orderSearch = useRef<AbortController>(null);
  const inFlight = useRef(false);
  const createKey = useRef<{ input: string; key: string }>(null);

  const load = useCallback(async (signal?: AbortSignal) => {
    const [list, workspace] = await Promise.all([
      walletRequest<{ data: Row[]; total: number; counts: Record<string, number> }>(`?page=${page}&q=${encodeURIComponent(query)}&state=${tab}`, undefined, signal),
      caseRequest<Workspace>('?type=cancel', undefined, { signal }),
    ]);
    if (signal?.aborted) return;
    setRows(list.data);
    setTotal(list.total);
    setCounts(list.counts);
    setPermissions(workspace.permissions);
  }, [page, query, tab]);

  useEffect(() => {
    const controller = new AbortController();
    setLoading(true);
    setListError('');
    void load(controller.signal)
      .catch((err: Error) => { if (!controller.signal.aborted) setListError(err.message); })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [load]);
  useEffect(() => () => orderSearch.current?.abort(), []);

  async function run(work: () => Promise<unknown>, onError = setDialogError) {
    if (inFlight.current) return;
    inFlight.current = true;
    setWorking(true);
    onError('');
    try { await work(); }
    catch (err) { onError(err instanceof Error ? err.message : 'Không thể xử lý yêu cầu.'); }
    finally { setWorking(false); inFlight.current = false; }
  }

  async function refreshDetail(id: number) {
    setDetail((await caseRequest<{ case: CaseDetail }>(`/${id}`)).case);
  }

  const open = (id: number) => void run(async () => {
    setDialogError('');
    await refreshDetail(id);
  }, setListError);

  const refreshList = () => void load().catch((err: Error) => setListError(err.message));
  const closeCreate = () => {
    orderSearch.current?.abort();
    setCreating(false);
    setSelected(undefined);
    setProofs([]);
    form.resetFields();
  };

  async function searchOrders(value: string) {
    orderSearch.current?.abort();
    const controller = new AbortController();
    orderSearch.current = controller;
    try { setOptions(await walletRequest<OrderOption[]>(`/orders?q=${encodeURIComponent(value)}`, undefined, controller.signal)); }
    catch (err) {
      if (!controller.signal.aborted) setDialogError(err instanceof Error ? err.message : 'Không tải được đơn hàng.');
    }
  }

  return <div className="rw-page">
    <div className="rw-heading">
      <div><h1>Hoàn tiền</h1><p>Theo dõi yêu cầu và giao dịch hoàn vào ví khách hàng.</p></div>
      {permissions.includes('refund.propose') && <Button type="primary" icon={<PlusOutlined />} onClick={() => {
        setDialogError(''); setOptions([]); setCreating(true); void searchOrders('');
      }}>Tạo yêu cầu hoàn tiền</Button>}
    </div>
    {listError && <Alert type="error" showIcon title={listError} closable onClose={() => setListError('')} />}
    <Card className="rw-list">
      <Tabs activeKey={tab} onChange={value => { setTab(value); setPage(1); }}
        items={filters.map(([key, label]) => ({ key, label: <>{label} <span className="rw-count">{counts[key] ?? 0}</span></> }))} />
      <Input.Search allowClear maxLength={100} placeholder="Tìm mã hoàn, mã đơn hoặc khách hàng" onSearch={value => { setPage(1); setQuery(value); }} className="rw-search" />
      <Table<Row> rowKey="id" loading={loading} dataSource={rows} scroll={{ x: 840 }}
        pagination={{ current: page, pageSize: 20, showSizeChanger: false, total, onChange: setPage }} columns={[
          { title: 'Mã hoàn', dataIndex: 'code', width: 280, render: (code, row) => <><Button type="link" onClick={() => open(row.id)}>{code}</Button><small>{date(row.created_at)}</small></> },
          { title: 'Khách hàng / Mã đơn', render: (_, row) => <><strong>{row.customer?.name ?? '—'}</strong><small>{row.order?.order_code}</small></> },
          { title: 'Lý do', dataIndex: 'description', ellipsis: true, render: value => value || '—' },
          { title: 'Số tiền', align: 'right', render: (_, row) => {
            const refunds = row.refunds.filter(item => item.status !== 'rejected');
            return refunds.length ? <strong>{money(refunds.reduce((sum, item) => sum + Number(item.amount_vnd), 0))}</strong>
              : phase(row) !== 'rejected' && row.requested_vnd != null ? <><strong>{money(row.requested_vnd)}</strong><small>Cọc thực thu</small></> : '—';
          } },
          { title: 'Trạng thái', render: (_, row) => <Tag color={phase(row) === 'completed' ? 'green' : phase(row) === 'rejected' ? 'red' : phase(row) === 'approved' ? 'blue' : 'gold'}>{labels[phase(row)]}</Tag> },
          { title: 'Thao tác', render: (_, row) => <Button type="link" onClick={() => open(row.id)}>{rowActions[phase(row)]}<RightOutlined /></Button> },
        ]} />
    </Card>
    {creating && <RefundDialog title="Tạo yêu cầu hoàn tiền" subtitle="Hỗ trợ khách hàng / Hoàn vào ví" step={0}
      busy={working} onClose={closeCreate} footer={<>
        <span className="rw-footer-note">Gửi yêu cầu chưa làm thay đổi số dư ví.</span>
        <Button disabled={working} onClick={closeCreate}>Hủy bỏ</Button>
        <Button type="primary" loading={working} onClick={() => form.submit()}>Gửi duyệt</Button>
      </>}>
      {dialogError && <Alert type="error" showIcon title={dialogError} />}
      <div className="rw-columns">
        <Form form={form} layout="vertical" disabled={working} onFinish={values => void run(async () => {
          const input = JSON.stringify(values);
          if (createKey.current?.input !== input) createKey.current = { input, key: crypto.randomUUID() };
          const created = await walletRequest<{ id: number }>('', { ...values, idempotency_key: createKey.current.key });
          if (proofs.length) {
            const data = new FormData();
            proofs.forEach(file => { if (file.originFileObj) data.append('files[]', file.originFileObj); });
            data.append('internal', '1');
            data.append('evidence_category', 'shop');
            try { await caseRequest(`/${created.id}/attachments`, data); }
            catch { message.warning('Đã tạo hồ sơ. Minh chứng chưa tải lên, có thể bổ sung tại hồ sơ hỗ trợ.'); }
          }
          createKey.current = null;
          closeCreate();
          message.success('Đã gửi yêu cầu hoàn tiền.');
          refreshList();
          await refreshDetail(created.id);
        }, error => { setDialogError(error); setListError(error); })}>
          <h3>Thông tin yêu cầu</h3>
          <Form.Item name="order_id" label="Đơn hàng" rules={[{ required: true, message: 'Chọn đơn hàng cần hoàn.' }]}>
            <Select showSearch filterOption={false} onSearch={value => void searchOrders(value)}
              placeholder="Tìm theo mã đơn" onChange={id => setSelected(options.find(order => order.id === id))}
              options={options.map(order => ({ value: order.id, label: `${order.order_code} · ${order.customer?.name ?? '—'}` }))} />
          </Form.Item>
          {selected && <div className="rw-customer"><div><strong>{selected.customer?.name ?? '—'}</strong><small>{[selected.customer?.code, selected.order_code].filter(Boolean).join(' · ')}</small></div></div>}
          <Form.Item name="reason" label="Lý do hoàn tiền và nội dung đã thống nhất"
            rules={[{ required: true, whitespace: true, message: 'Nhập lý do hoàn tiền.' }, { min: 10, message: 'Nhập ít nhất 10 ký tự.' }]}>
            <Input.TextArea rows={3} maxLength={4000} placeholder="Nhập nội dung đã thống nhất với khách hàng" />
          </Form.Item>
          <Form.Item label="Minh chứng Zalo · Tùy chọn">
            <Upload accept="image/png,image/jpeg,image/webp,application/pdf" multiple maxCount={5}
              beforeUpload={() => false} fileList={proofs} onChange={({ fileList }) => setProofs(fileList)}>
              <Button icon={<PaperClipOutlined />}>Đính kèm minh chứng</Button>
            </Upload>
          </Form.Item>
        </Form>
        <aside>
          <h3>Đối chiếu khoản hoàn</h3>
          <RefundRow label="Giá trị đơn hàng">{selected?.product_total_vnd != null ? money(selected.product_total_vnd) : '—'}</RefundRow>
          <RefundRow label="Cọc đã thực thu">{selected ? money(selected.received_deposit_vnd) : '—'}</RefundRow>
          <RefundRow highlight label="Khoản đề nghị hoàn">{selected ? money(selected.received_deposit_vnd) : '—'}</RefundRow>
          <RefundRow label="Ví nhận tiền">{selected?.customer?.name ?? '—'}</RefundRow>
          <p className="rw-explainer">Hệ thống kiểm tra nguồn thu và hạn mức khi xử lý. Chỉ khoản đủ điều kiện mới được hoàn vào ví.</p>
        </aside>
      </div>
    </RefundDialog>}
    {detail && <WalletRefundDetail key={`${detail.id}:${detail.version}:${detail.resolution?.version}`}
      detail={detail} permissions={permissions} actorId={Number(identity?.id)} busy={working} error={dialogError}
      onClose={() => { setDetail(undefined); setDialogError(''); }}
      run={work => void run(async () => {
        await work();
        await refreshDetail(detail.id);
        refreshList();
      })} walletRequest={walletRequest} />}
  </div>;
}
