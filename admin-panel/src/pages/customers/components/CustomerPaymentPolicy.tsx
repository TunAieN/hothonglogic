import { useEffect, useState } from "react";
import { Alert, Button, Card, Collapse, Form, Input, InputNumber, Switch, Tag, Typography } from "antd";
import { CreditCardOutlined } from "@ant-design/icons";
import { client, syncGraphqlAuthToken } from "../../../providers/graphqlClient";
import { getPaymentErrorMessage } from "../../payment-vouchers/api";

type Policy = { cod_allowed: boolean; credit_limit_vnd: number; payment_term_days: number };
type VipCodException = { limit_vnd?: number; until?: string; reason: string };
type PolicyView = { installed: boolean; cod_available: boolean; cod_checkout_reason?: string | null; cod_limit_vnd: number; cod_customer_active: boolean; postpaid_enabled: boolean;
  vip_cod_policy_installed: boolean; vip_cod_carrier_limit_vnd: number;
  vip_cod_exception_history: Array<{ id: string; actor_id?: string; at?: string; limit_vnd?: number; reason?: string }>;
  vip_cod?: { tier?: string; tier_limit_vnd?: number | null; tier_shipment_limit_vnd?: number | null; exposure_vnd: number; available_vnd: number; reason?: string };
  policy: (Policy & { cod_exception_vnd?: number; cod_exception_until?: string }) | null };
const initialPolicy = { cod_allowed: false, credit_limit_vnd: 0, payment_term_days: 0 };
const formatLimit = (value?: number | null) => value == null ? "—" : `${value.toLocaleString("vi-VN")} đ`;

export function CustomerPaymentPolicy({ customerId, scrollToPolicy }: { customerId: string; scrollToPolicy: boolean }) {
  const [view, setView] = useState<PolicyView>();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [saved, setSaved] = useState(false);
  const [policyVersion, setPolicyVersion] = useState(0);

  useEffect(() => {
    let active = true;
    syncGraphqlAuthToken();
    void client.request<{ customerCollectionPolicy: PolicyView }>(`query CustomerPaymentPolicy($id: ID!) {
      customerCollectionPolicy(customer_id: $id) {
        installed cod_available cod_checkout_reason cod_limit_vnd cod_customer_active postpaid_enabled
        vip_cod_policy_installed vip_cod_carrier_limit_vnd
        vip_cod_exception_history { id actor_id at limit_vnd reason }
        vip_cod { tier tier_limit_vnd tier_shipment_limit_vnd exposure_vnd available_vnd reason }
        policy { cod_allowed credit_limit_vnd payment_term_days cod_exception_vnd cod_exception_until }
      }
    }`, { id: customerId }).then((result) => {
      if (active) setView(result.customerCollectionPolicy);
    }).catch((failure) => {
      if (active) setError(getPaymentErrorMessage(failure));
    });
    return () => { active = false; };
  }, [customerId, policyVersion]);

  useEffect(() => {
    if (!scrollToPolicy || !view) return;
    const card = document.getElementById("payment-policy");
    const header = document.querySelector(".admin-shell__header");
    if (card) {
      const headerHeight = header?.getBoundingClientRect().height ?? 0;
      window.scrollTo({ top: window.scrollY + card.getBoundingClientRect().top - headerHeight - 12, left: 0 });
    }
  }, [scrollToPolicy, view]);

  const save = async (values: Policy) => {
    setBusy(true);
    setSaved(false);
    setError("");
    try {
      syncGraphqlAuthToken();
      await client.request(`mutation UpdateCustomerPaymentPolicy($id: ID!, $cod_allowed: Boolean!, $credit_limit_vnd: Float!, $payment_term_days: Int!) {
        setCustomerCollectionPolicy(customer_id: $id, cod_allowed: $cod_allowed, credit_limit_vnd: $credit_limit_vnd, payment_term_days: $payment_term_days)
      }`, { id: customerId, ...values });
      setSaved(true);
      setPolicyVersion((value) => value + 1);
    } catch (failure) {
      setError(getPaymentErrorMessage(failure));
    } finally {
      setBusy(false);
    }
  };

  const saveException = async (values: VipCodException) => {
    setBusy(true); setSaved(false); setError("");
    try {
      syncGraphqlAuthToken();
      await client.request(`mutation SetVipCodException($id: ID!, $limit_vnd: Int, $until: DateTime, $reason: String!) {
        setCustomerVipCodException(customer_id: $id, limit_vnd: $limit_vnd, until: $until, reason: $reason)
      }`, { id: customerId, limit_vnd: values.limit_vnd ?? null, until: values.until || null, reason: values.reason });
      setSaved(true);
      setPolicyVersion((value) => value + 1);
    } catch (failure) { setError(getPaymentErrorMessage(failure)); }
    finally { setBusy(false); }
  };

  return <Card id="payment-policy" title={<><CreditCardOutlined />Chính sách thanh toán</>} size="small" className="customer-detail-card">
    <div className="customer-policy-content">
      {error && <Alert type="error" showIcon title={error} />}
      {saved && <Alert type="success" showIcon title="Đã lưu chính sách thanh toán." />}
      {!view && !error && <Typography.Text type="secondary">Đang tải chính sách…</Typography.Text>}
      {view && !view.installed && <Alert type="info" title="Chính sách thanh toán chưa được cài đặt." />}
      {view?.installed && <>
        <section>
          <h3>Tổng quan chính sách</h3>
          <div className="customer-policy-badges">
            <Tag color={view.cod_available ? "blue" : "default"}>Xuất COD qua hãng · {view.cod_available ? "Khả dụng" : "Chưa khả dụng"}</Tag>
            <Tag color={!view.cod_checkout_reason ? "green" : "default"}>Đăng ký COD trên website · {!view.cod_checkout_reason ? "Khả dụng" : "Bị chặn"}</Tag>
            <Tag color={view.postpaid_enabled ? "blue" : "default"}>Trả sau · {view.postpaid_enabled ? "Đã bật" : "Đang tắt"}</Tag>
            {!view.cod_customer_active && <Tag color="red">Tài khoản không hoạt động</Tag>}
          </div>
          {view.cod_checkout_reason && <p className="customer-policy-context">{view.cod_checkout_reason}</p>}
          {view.vip_cod && <>
            <p className="customer-policy-context">Hạn mức COD nội bộ theo hạng {view.vip_cod.tier ?? "chưa xác định"}</p>
            <dl className="customer-policy-metrics">
              <div><dt>Hạn mức theo hạng</dt><dd>{formatLimit(view.vip_cod.tier_limit_vnd)}</dd></div>
              <div><dt>Đang giữ</dt><dd>{formatLimit(view.vip_cod.exposure_vnd)}</dd></div>
              <div><dt>Còn khả dụng nội bộ</dt><dd>{formatLimit(view.vip_cod.available_vnd)}</dd></div>
              <div><dt>Tối đa mỗi vận đơn</dt><dd>{formatLimit(view.vip_cod.tier_shipment_limit_vnd)}</dd></div>
            </dl>
          </>}
          <p className="customer-policy-context">Hạn mức COD hệ thống khi xuất qua hãng · {formatLimit(view.cod_limit_vnd)}</p>
        </section>
        <section>
          <h3>Cấu hình thu tiền của khách hàng</h3>
          <Form<Policy> className="customer-policy-form-grid" layout="vertical" initialValues={view.policy ?? initialPolicy}
            disabled={busy} onFinish={(values) => void save(values)} onValuesChange={() => setSaved(false)}>
            <Form.Item valuePropName="checked" name="cod_allowed" label="Cho khách yêu cầu COD"><Switch /></Form.Item>
            <Form.Item name="credit_limit_vnd" label="Hạn mức trả sau (đ)" rules={[{ required: true }]}><InputNumber precision={0} min={0} max={9999999999999} /></Form.Item>
            <Form.Item name="payment_term_days" label="Kỳ hạn trả sau (ngày)" rules={[{ required: true }]}><InputNumber precision={0} min={0} max={365} /></Form.Item>
            <Button htmlType="submit" type="primary" loading={busy}>Lưu chính sách</Button>
          </Form>
        </section>
        {(view.vip_cod_policy_installed && view.policy || !!view.vip_cod_exception_history?.length) && <Collapse size="small" items={[{
          key: "exception",
          label: "Ngoại lệ hạn mức COD",
          children: <>
            {view.vip_cod_policy_installed && view.policy && <Form<VipCodException> className="customer-policy-exception-form" layout="vertical" disabled={busy}
              initialValues={{ limit_vnd: view.policy.cod_exception_vnd, until: view.policy.cod_exception_until }}
              onFinish={(values) => void saveException(values)}>
              {view.vip_cod_carrier_limit_vnd === 0 && <Typography.Paragraph type="secondary">Cần xác minh hạn mức hãng vận chuyển trước khi cấp ngoại lệ mới.</Typography.Paragraph>}
              <div className="customer-policy-exception-form__fields">
                <Form.Item name="limit_vnd" label="Hạn mức (đ)"><InputNumber disabled={view.vip_cod_carrier_limit_vnd === 0} min={1} max={view.vip_cod_carrier_limit_vnd || 1} precision={0} /></Form.Item>
                <Form.Item name="until" label="Hết hiệu lực"><Input disabled={view.vip_cod_carrier_limit_vnd === 0} placeholder="YYYY-MM-DD HH:mm:ss" /></Form.Item>
                <Form.Item className="customer-policy-exception-form__reason" name="reason" label="Lý do phê duyệt"
                  rules={[{ required: true, max: 500 }]}><Input maxLength={500} /></Form.Item>
              </div>
              <Typography.Paragraph type="secondary">Để trống hạn mức và ngày hết hiệu lực để gỡ ngoại lệ.</Typography.Paragraph>
              <Button htmlType="submit" loading={busy}>Lưu ngoại lệ COD</Button>
            </Form>}
            {!!view.vip_cod_exception_history?.length && <div>
              <Typography.Title level={5}>Lịch sử ngoại lệ COD</Typography.Title>
              <ul>{view.vip_cod_exception_history.map((event) => <li key={event.id}>
                {event.at} · {event.actor_id ? `Nhân viên #${event.actor_id}` : "Hệ thống"} · {event.limit_vnd == null ? "Gỡ ngoại lệ" : formatLimit(event.limit_vnd)} · {event.reason}
              </li>)}</ul>
            </div>}
          </>,
        }]} />}
      </>}
    </div>
  </Card>;
}
