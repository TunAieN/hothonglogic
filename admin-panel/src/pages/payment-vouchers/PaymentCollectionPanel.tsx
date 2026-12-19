import { useEffect, useRef, useState } from "react";
import { Alert, Button, Card, Checkbox, Descriptions, Form, Input, Select, Space, Table, Tag, Timeline, Typography } from "antd";
import { Link } from "react-router";
import { client, syncGraphqlAuthToken } from "../../providers/graphqlClient";
import { Can } from "../../shared/auth/Can";
import { getPaymentErrorMessage } from "./api";

const labels: Record<string, string> = {
  cod: "Thanh toán khi nhận hàng (COD)",
  deposit_cod: "COD phần còn lại sau đặt cọc",
  postpaid: "Nhận hàng trước, thanh toán sau",
  pickup: "Thanh toán khi đến kho nhận",
};
const statuses: Record<string, string> = { requested: "Chờ duyệt", approved: "Đã duyệt", rejected: "Đã từ chối", revoked: "Đã thu hồi" };
const amount = (value: number) => value.toLocaleString("vi-VN") + " đ";
const displayDate = (value: string) => new Date(value).toLocaleString("vi-VN");
const readiness: Record<string, { title: string; description: string; color: string }> = {
  ready: { title: "Đủ điều kiện chờ xuất", description: "Các kiện của phiếu đã qua kiểm tra điều kiện hàng đợi.", color: "green" },
  waiting_payment: { title: "Chờ thanh toán", description: "Phiếu cần thanh toán đủ hoặc có yêu cầu được phê duyệt.", color: "gold" },
  waiting_approval: { title: "Chờ phê duyệt", description: "Nhân viên có quyền cần xử lý yêu cầu của khách.", color: "gold" },
  cod_blocked: { title: "COD chưa đủ điều kiện", description: "Xử lý điều kiện còn thiếu trước khi giữ hạn mức và xuất kho.", color: "orange" },
  pickup: { title: "Nhận tại kho", description: "Xử lý nhận và bàn giao tại kho Việt Nam.", color: "blue" },
  assigned: { title: "Đã có nhiệm vụ xuất", description: "Theo dõi tiếp trong nhiệm vụ giao hàng.", color: "blue" },
  delivered: { title: "Đã bàn giao", description: "Phiếu đã có kết quả giao nhận.", color: "green" },
  delivery_exception: { title: "Ngoại lệ giao nhận", description: "Theo dõi giao thất bại hoặc hàng hoàn trong nhiệm vụ.", color: "red" },
  expired: { title: "Phê duyệt hết hạn", description: "Kiểm tra lại yêu cầu trước khi xuất.", color: "orange" },
  method_disabled: { title: "Phương án đang tắt", description: "Phương án này chưa thể dùng để xuất kho.", color: "orange" },
  carrier_unavailable: { title: "COD chưa khả dụng", description: "Luồng giao nhận thu hộ của hãng chưa sẵn sàng.", color: "orange" },
  packages_or_request: { title: "Chưa đủ điều kiện xuất", description: "Kiểm tra tình trạng kiện, thông tin giao nhận và dư nợ của phiếu.", color: "orange" },
};
const historyLabels: Record<string, string> = {
  request: "Gửi yêu cầu", approve: "Phê duyệt", reject: "Từ chối", revoke: "Thu hồi",
  customer_cancel: "Khách hủy yêu cầu", dispatch_reserved: "Tạo nhiệm vụ xuất", dispatch_released: "Giải phóng kiện",
  dispatch_handover: "Bàn giao vận chuyển", dispatch_delivered: "Giao thành công", pickup_handover: "Bàn giao tại kho",
  failure: "Ghi nhận giao thất bại", return: "Kho nhận hàng hoàn", confirm_receipt: "Khách xác nhận đã nhận",
};

type ReviewPage = {
  enabled: boolean;
  total: number;
  rows: Array<{ voucher_id: string; voucher_code: string; customer_name?: string; method: string; status: string; remaining_vnd: number; due_at?: string }>;
};

export function PaymentCollectionReviews() {
  const [data, setData] = useState<ReviewPage | null>(null);
  const [page, setPage] = useState(1);
  const [method, setMethod] = useState<string>();
  const [status, setStatus] = useState<string>();
  const [overdue, setOverdue] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;
    syncGraphqlAuthToken();
    void client.request<{ paymentCollectionReviews: ReviewPage }>(
      `query CollectionReviews($page: Int, $method: CollectionMethod, $status: String, $overdue: Boolean) {
        paymentCollectionReviews(page: $page, method: $method, status: $status, overdue: $overdue) {
          enabled total rows { voucher_id voucher_code customer_name method status remaining_vnd due_at }
        }
      }`, { page, method, status, overdue },
    ).then(({ paymentCollectionReviews }) => {
      if (active) { setData(paymentCollectionReviews); setError(""); }
    }).catch((failure) => {
      if (active) setError(getPaymentErrorMessage(failure));
    }).finally(() => {
      if (active) setLoading(false);
    });
    return () => { active = false; };
  }, [page, method, status, overdue]);

  if (!data?.enabled) return null;

  return <Card title="Duyệt phương án thu tiền và theo dõi công nợ" size="small" style={{ marginBlock: 16 }}>
    <Space wrap style={{ marginBottom: 12 }}>
      <Select aria-label="Phương án thu tiền" allowClear placeholder="Tất cả phương án" value={method}
        options={Object.entries(labels).map(([value, label]) => ({ value, label }))}
        onChange={(value) => { setLoading(true); setPage(1); setMethod(value); }} />
      <Select aria-label="Trạng thái phê duyệt" allowClear placeholder="Tất cả trạng thái" value={status}
        options={Object.entries(statuses).map(([value, label]) => ({ value, label }))}
        onChange={(value) => { setLoading(true); setPage(1); setStatus(value); }} />
      <Checkbox checked={overdue} onChange={(event) => { setLoading(true); setPage(1); setOverdue(event.target.checked); }}>Chỉ công nợ quá hạn</Checkbox>
    </Space>
    {error && <Alert type="error" showIcon title={error} />}
    <Table<ReviewPage["rows"][number]> size="small" rowKey="voucher_id" dataSource={data.rows} loading={loading}
      scroll={{ x: 720 }} pagination={{ current: page, total: data.total, pageSize: 20, showSizeChanger: false, onChange: (value) => { setLoading(true); setPage(value); } }}
      columns={[
        { title: "Mã phiếu", dataIndex: "voucher_code", render: (code, row) => <Link to={`/payment-vouchers/${row.voucher_id}`}>{code}</Link> },
        { title: "Khách hàng", dataIndex: "customer_name" },
        { title: "Phương án", dataIndex: "method", render: (value: string) => labels[value] ?? value },
        { title: "Phê duyệt", dataIndex: "status", render: (value: string) => <Tag>{statuses[value] ?? value}</Tag> },
        { title: "Còn phải thu", dataIndex: "remaining_vnd", align: "right", render: amount },
        { title: "Hạn thanh toán", dataIndex: "due_at", render: (value?: string) => value ? displayDate(value) : "—" },
      ]} />
  </Card>;
}

type CollectionView = {
  can_decide: boolean;
  can_handover: boolean;
  can_report_failure: boolean;
  can_receive_return: boolean;
  remaining_vnd: number;
  dispatch_readiness: string;
  checkout_method?: "prepaid" | "cod" | "pickup" | null;
  can_recheck_checkout: boolean;
  cod_block_reason?: string | null;
  cod_block_reasons: string[];
  vip_cod?: { tier?: string; limit_vnd: number; exposure_vnd: number; available_vnd: number; required_prepayment_vnd: number; reason?: string };
  history: Array<{ id: string; action: string; time?: string | null; actor?: string | null }>;
  authorization?: {
    method: string; status: string; requested_vnd: number; approved_vnd?: number | null; decision_reason?: string | null;
    approval_expired: boolean;
    vip_cod_approval?: { tier?: string; limit_vnd: number };
    vip_cod_released_at?: string;
    approved_by?: string | null; approved_at?: string | null; shipping_task_id?: string | null;
    handed_over_at?: string | null; delivered_at?: string | null; failed_at?: string | null; returned_at?: string | null; due_at?: string | null; overdue: boolean;
  } | null;
};
const view = `can_decide can_handover can_report_failure can_receive_return remaining_vnd dispatch_readiness checkout_method can_recheck_checkout cod_block_reason cod_block_reasons
  vip_cod { tier limit_vnd exposure_vnd available_vnd required_prepayment_vnd reason }
  history { id action time actor }
  authorization { method status requested_vnd approved_vnd decision_reason approved_by approved_at approval_expired shipping_task_id handed_over_at delivered_at failed_at returned_at due_at overdue
    vip_cod_released_at vip_cod_approval { tier limit_vnd } }`;

export function PaymentCollectionPanel({ voucherId, customerId, paymentStatus }: { voucherId: string; customerId: string; paymentStatus: string }) {
  const [data, setData] = useState<CollectionView | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [reason, setReason] = useState("");
  const submitting = useRef(false);

  useEffect(() => {
    let alive = true;
    syncGraphqlAuthToken();
    void client.request<{ paymentCollection: CollectionView }>(`query CollectionDetails($id: ID!) { paymentCollection(voucher_id: $id) { ${view} } }`, { id: voucherId })
      .then((result) => { if (alive) setData(result.paymentCollection); })
      .catch((failure) => { if (alive) setError(getPaymentErrorMessage(failure)); });
    return () => { alive = false; };
  }, [voucherId, paymentStatus]);

  const run = async (query: string, variables: Record<string, unknown>) => {
    if (submitting.current) return;
    submitting.current = true;
    setBusy(true);
    setError("");
    try {
      syncGraphqlAuthToken();
      const result = await client.request<Record<string, CollectionView>>(query, { id: voucherId, ...variables });
      setData(Object.values(result)[0]);
      setReason("");
    } catch (failure) {
      setError(getPaymentErrorMessage(failure));
    } finally {
      submitting.current = false;
      setBusy(false);
    }
  };

  if (!data) return error ? <Alert type="error" showIcon title={error} /> : null;
  const request = data.authorization;
  const readinessView = readiness[data.dispatch_readiness] ?? readiness.packages_or_request;
  const active = request && ["requested", "approved"].includes(request.status);
  const checkoutCodRequest = data.checkout_method === "cod" && request?.method === "cod" && request.status === "requested";
  const decide = (action: string) => void run(`mutation DecideCollection($id: ID!, $action: CollectionDecision!, $reason: String!) {
    decidePaymentCollection(voucher_id: $id, action: $action, reason: $reason) { ${view} }
  }`, { action, reason: reason.trim() });
  const exception = request?.handed_over_at && !request.delivered_at && !request.returned_at
    ? request.failed_at && data.can_receive_return ? "return" : !request.failed_at && data.can_report_failure ? "failure" : null
    : null;

  return <Card title="Yêu cầu thanh toán và quyền xuất kho" size="small" style={{ marginBlock: 16 }}
    extra={<Can permission="payment_collection.manage_credit"><Can permission="customers.read">
      <Link to={`/customers/show/${customerId}#payment-policy`}>Xem chính sách khách hàng</Link>
    </Can></Can>}>
    <Space orientation="vertical" style={{ width: "100%" }}>
      {error && <Alert type="error" showIcon title={error} />}
      {data.cod_block_reasons.length > 0 && <Alert type="warning" showIcon title="Điều kiện COD còn thiếu"
        description={<ul>{data.cod_block_reasons.map((item) => <li key={item}>{item}</li>)}</ul>} />}
      <div><Tag color={readinessView.color}>{readinessView.title}</Tag> <Typography.Text type="secondary">{readinessView.description}</Typography.Text></div>
      {data.checkout_method && <div><Tag color="blue">{{ prepaid: "Thanh toán trước", cod: "Thu hộ khi giao (COD)", pickup: "Thanh toán tại kho" }[data.checkout_method]}</Tag><Typography.Text type="secondary">Lựa chọn đã xác nhận trên đơn mua hộ</Typography.Text></div>}
      {data.vip_cod && <Alert type={data.vip_cod.reason || data.vip_cod.required_prepayment_vnd > 0 ? "warning" : "info"}
        title={`COD theo hạng ${data.vip_cod.tier ?? "chưa xác định"}`}
        description={data.vip_cod.reason || `Hạn mức ${amount(data.vip_cod.limit_vnd)} · Đang giữ ở phiếu khác ${amount(data.vip_cod.exposure_vnd)} · Khả dụng ${amount(data.vip_cod.available_vnd)} · Cần trả trước ${amount(data.vip_cod.required_prepayment_vnd)}`} />}
      {request ? <Descriptions size="small" column={{ xs: 1, sm: 2, lg: 3 }} items={[
        { key: "method", label: "Phương án", children: labels[request.method] },
        { key: "approval", label: "Phê duyệt", children: <Tag>{checkoutCodRequest
          ? data.cod_block_reason ? "Chưa đủ điều kiện" : "Có thể kiểm tra lại"
          : request.status === "approved" && request.approval_expired && !request.handed_over_at ? "Đã hết hạn" : statuses[request.status] ?? request.status}</Tag> },
        { key: "remaining", label: "Còn phải thu", children: amount(data.remaining_vnd) },
        { key: "requested", label: "Số tiền yêu cầu", children: amount(request.requested_vnd) },
        { key: "approved", label: "Số tiền duyệt", children: request.approved_vnd == null ? "—" : amount(request.approved_vnd) },
        { key: "review", label: "Người / thời gian duyệt", children: request.approved_at ? `${request.approved_by ? `#${request.approved_by}` : "Hệ thống"} · ${displayDate(request.approved_at)}` : "—" },
        ...(request.vip_cod_approval ? [{ key: "vip_cod_approval", label: "Chính sách lúc duyệt", children: `${request.vip_cod_approval.tier ?? "—"} · ${amount(request.vip_cod_approval.limit_vnd)}` }] : []),
        ...(request.vip_cod_released_at ? [{ key: "vip_cod_released", label: "Giải phóng hạn mức", children: displayDate(request.vip_cod_released_at) }] : []),
        ...(!checkoutCodRequest ? [{ key: "reason", label: "Lý do", children: request.decision_reason || "—" }] : []),
        { key: "delivery", label: "Giao nhận", children: request.returned_at
          ? request.shipping_task_id
            ? <Link to={`/shipping/tasks/${request.shipping_task_id}`}>Hàng hoàn chờ xác nhận kiểm tra</Link>
            : "Kho đã nhận và kiểm tra hàng hoàn"
          : request.failed_at ? "Giao thất bại" : request.delivered_at ? "Đã giao" : request.handed_over_at ? "Đã bàn giao" : request.shipping_task_id ? "Đã có nhiệm vụ" : "Chưa bàn giao" },
        { key: "due", label: "Hạn trả sau", children: request.due_at ? <Tag color={request.overdue ? "red" : "blue"}>{displayDate(request.due_at)}{request.overdue ? " · Quá hạn" : ""}</Tag> : "—" },
      ]} /> : <Typography.Text type="secondary">{data.checkout_method ? "Phiếu hiện không có yêu cầu chờ xét duyệt." : "Khách chưa gửi yêu cầu cần xét duyệt cho phiếu này."}</Typography.Text>}
      {exception && <Space wrap>
        <Input aria-label="Chứng từ giao nhận" placeholder="Chứng từ giao nhận" value={reason} onChange={(event) => setReason(event.target.value)} maxLength={500} />
        <Button disabled={!reason.trim()} loading={busy} onClick={() => void run(
          `mutation CollectionException($id: ID!, $action: CollectionDeliveryException!, $evidence: String!) {
            recordCollectionDeliveryException(voucher_id: $id, action: $action, evidence: $evidence) { ${view} }
          }`, { action: exception, evidence: reason.trim() },
        )}>{exception === "return" ? "Ghi nhận hàng hoàn chờ kiểm tra" : "Ghi nhận giao thất bại"}</Button>
      </Space>}
      {checkoutCodRequest && data.can_recheck_checkout && data.can_decide && <Button loading={busy} onClick={() => void run(
        `mutation RecheckCheckoutCod($id: ID!) {
          recheckCheckoutCod(voucher_id: $id) { ${view} }
        }`, {},
      )}>Kiểm tra lại COD</Button>}
      {request && !checkoutCodRequest && (active || data.can_recheck_checkout) && data.can_decide && !request.shipping_task_id && !request.handed_over_at && <Space wrap>
        <Input aria-label="Lý do quyết định" placeholder="Lý do quyết định" value={reason} onChange={(event) => setReason(event.target.value)} maxLength={500} />
        {request.status === "requested" && <><Button type="primary" disabled={!reason.trim()} loading={busy} onClick={() => decide("approve")}>Phê duyệt</Button>
          <Button danger disabled={!reason.trim()} loading={busy} onClick={() => decide("reject")}>Từ chối</Button></>}
        {request.status === "approved" && <Button danger disabled={!reason.trim()} loading={busy} onClick={() => decide("revoke")}>Thu hồi</Button>}
        {data.can_recheck_checkout && <Button type="primary" disabled={!reason.trim()} loading={busy} onClick={() => decide("approve")}>Kiểm tra lại và duyệt</Button>}
      </Space>}
      {data.can_handover && request?.status === "approved" && !request.approval_expired && !request.handed_over_at && <Form layout="vertical" onFinish={(values) => void run(
        `mutation HandoverPickup($id: ID!, $code: String!, $recipient: String!, $evidence: String!) { handoverCollectionPickup(voucher_id: $id, code: $code, recipient: $recipient, evidence: $evidence) { ${view} } }`, values,
      )}>
        <Space wrap align="start">
          <Form.Item name="code" label="Mã nhận hàng" rules={[{ required: true, len: 16 }]}><Input maxLength={16} /></Form.Item>
          <Form.Item name="recipient" label="Người nhận đã xác minh" rules={[{ required: true }]}><Input maxLength={200} /></Form.Item>
          <Form.Item name="evidence" label="Bằng chứng bàn giao" rules={[{ required: true }]}><Input maxLength={500} /></Form.Item>
        </Space>
        <Button htmlType="submit" type="primary" disabled={paymentStatus !== "paid"} loading={busy}>Xác nhận bàn giao tại kho</Button>
      </Form>}
      {data.history.length > 0 && <>
        <Typography.Text strong>Lịch sử thao tác</Typography.Text>
        <Timeline items={data.history.map((entry) => ({
          key: entry.id,
          children: <>{historyLabels[entry.action] ?? entry.action}{entry.actor ? ` · ${entry.actor}` : ""}{entry.time ? ` · ${displayDate(entry.time)}` : ""}</>,
        }))} />
      </>}
    </Space>
  </Card>;
}
