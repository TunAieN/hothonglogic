import { useEffect, useRef, useState } from "react";
import { Alert, Button, Card, Checkbox, Col, Descriptions, Form, Input, InputNumber, Row, Select, Space, Timeline, Typography } from "antd";
import { client, syncGraphqlAuthToken } from "../../providers/graphqlClient";
import { shippingErrorMessage } from "./api";
import { GhnCodPilotPanel } from "./GhnCodPilotPanel";
import "./shipping.css";

type SandboxStatus = {
  configured: boolean;
  shop_id: string;
  create_available: boolean;
  cod_limit_vnd: number;
  fixture_reference?: string;
  recorded_order_code?: string;
  business_dispatch_allowed: boolean;
};

type SandboxOrder = {
  order_code: string;
  carrier_status?: string;
  carrier_updated_at?: string;
  cod_vnd?: number;
  payment_type_id?: number;
  actual_weight_g?: number;
  chargeable_weight_g?: number;
  create_fee_vnd?: number;
  soc_fee_vnd?: number;
  soc_fee_basis?: string;
  created_at?: string;
  cod_collected: boolean;
  cod_transferred: boolean;
  timeline: { status: string; time?: string }[];
};

const statusFields = "configured shop_id create_available cod_limit_vnd fixture_reference recorded_order_code business_dispatch_allowed";
const orderFields = "order_code carrier_status carrier_updated_at created_at cod_vnd cod_collected cod_transferred payment_type_id actual_weight_g chargeable_weight_g create_fee_vnd soc_fee_vnd soc_fee_basis timeline { status time }";
const money = (value?: number | null) => value == null ? "Chưa có" : `${value.toLocaleString("vi-VN")} đ`;
const grams = (value?: number | null) => value == null ? "Chưa có" : `${value.toLocaleString("vi-VN")} g`;
const labels: Record<string, string> = {
  ready_to_pick: "Chờ GHN lấy hàng", picking: "Đang lấy hàng", picked: "Đã lấy hàng",
  storing: "Đang lưu kho hãng", transporting: "Đang vận chuyển", sorting: "Đang phân loại",
  delivering: "Đang giao", delivered: "Đã giao", delivery_fail: "Giao thất bại",
  waiting_to_return: "Chờ hoàn", returning: "Đang hoàn", returned: "Đã hoàn", cancel: "Đã hủy",
};

export function GhnSandboxPage() {
  const [status, setStatus] = useState<SandboxStatus>();
  const [order, setOrder] = useState<SandboxOrder>();
  const [code, setCode] = useState("");
  const [verifiedShop, setVerifiedShop] = useState<{ shop_id: string; pickup_address: string }>();
  const [quote, setQuote] = useState<number>();
  const [parcelQuote, setParcelQuote] = useState<number>();
  const [confirmed, setConfirmed] = useState(false);
  const [validated, setValidated] = useState(false);
  const [createForm] = Form.useForm();
  const requestKey = useRef<string | null>(null);
  const [busy, setBusy] = useState("");
  const [error, setError] = useState("");
  const pending = useRef(false);

  useEffect(() => {
    let alive = true;
    syncGraphqlAuthToken();
    void client.request<{ ghnSandboxStatus: SandboxStatus }>(`{ ghnSandboxStatus { ${statusFields} } }`)
      .then((result) => { if (alive) setStatus(result.ghnSandboxStatus); })
      .catch((failure) => { if (alive) setError(shippingErrorMessage(failure)); });
    return () => { alive = false; };
  }, []);

  const run = async <T,>(action: string, query: string, variables: Record<string, unknown>, onSuccess: (result: T) => void) => {
    if (pending.current) return;
    pending.current = true;
    setBusy(action);
    setError("");
    try {
      syncGraphqlAuthToken();
      const result = await client.request<Record<string, T>>(query, variables);
      onSuccess(Object.values(result)[0]);
    } catch (failure) {
      setError(shippingErrorMessage(failure));
    } finally {
      pending.current = false;
      setBusy("");
    }
  };

  const lookup = (value: string) => void run<SandboxOrder>("lookup",
    `mutation ($code: String!) { lookupGhnSandbox(code: $code) { ${orderFields} } }`, { code: value }, setOrder);
  const disabled = !status?.configured || Boolean(busy);
  const createDisabled = disabled || !status?.create_available;
  const prepare = async (action: "validate" | "quote" | "create") => {
    const values = await createForm.validateFields().catch(() => null);
    if (!values) return;
    requestKey.current ??= sessionStorage.getItem("ghn-sandbox-request") ?? crypto.randomUUID();
    sessionStorage.setItem("ghn-sandbox-request", requestKey.current);
    const input = { ...values, request_key: requestKey.current, service_type_id: 2 };
    if (action === "validate") {
      void run<boolean>(action, "mutation ($input: GhnSandboxCreateInput!) { validateGhnSandboxCreate(input: $input) }",
        { input }, setValidated);
    } else if (action === "quote") {
      setParcelQuote(undefined);
      const { to_district_id, to_ward_code, weight, length, width, height, service_type_id } = input;
      void run<{ quoted_fee_vnd: number }>(action, "mutation ($input: GhnSandboxQuoteInput!) { quoteGhnSandbox(input: $input) { quoted_fee_vnd } }",
        { input: { to_district_id, to_ward_code, weight, length, width, height, service_type_id } }, (result) => setParcelQuote(result.quoted_fee_vnd));
    } else if (confirmed && validated) {
      void run<SandboxOrder>(action, `mutation ($input: GhnSandboxCreateInput!) { createGhnSandbox(confirm_test_data: true, input: $input) { ${orderFields} } }`,
        { input }, (result) => {
          setStatus((current) => current ? { ...current, recorded_order_code: result.order_code } : current);
          setConfirmed(false);
          setValidated(false);
          requestKey.current = null;
          sessionStorage.removeItem("ghn-sandbox-request");
          setOrder(result);
        });
    }
  };
  return <div className="shipping-page">
    <Typography.Title level={2}>GHN Staging</Typography.Title>
    <Alert type="warning" showIcon title="GHN STAGING — KHÔNG PHẢI ĐƠN GIAO THỰC TẾ"
      description={status?.business_dispatch_allowed
        ? "Các thao tác tại đây dùng hồ sơ thử riêng, tách khỏi đơn hàng và Shipment."
        : "Khu vực thử độc lập. Tạo vận đơn từ nhiệm vụ COD thật vẫn bị khóa trên database này."} />
    {error && <Alert type="error" showIcon title={error} />}
    <Row gutter={[16, 16]}>
      <Col xs={24} lg={12}><Card title="Kết nối và tra cứu">
        <Space orientation="vertical" style={{ width: "100%" }}>
          <Typography.Text>Shop {status?.shop_id ?? "—"}</Typography.Text>
          {!status?.configured && <Typography.Text type="secondary">Chờ cấu hình token GHN Staging trên máy chủ.</Typography.Text>}
          <Button disabled={disabled} loading={busy === "verify"} onClick={() => void run<{ shop_id: string; pickup_address: string }>("verify",
            "mutation { verifyGhnSandbox { shop_id pickup_address } }", {}, setVerifiedShop)}>Kiểm tra kết nối</Button>
          {verifiedShop && <Alert type="success" showIcon title={`GHN Staging xác nhận Shop ${verifiedShop.shop_id} hoạt động`} description={verifiedShop.pickup_address} />}
          <Space.Compact style={{ width: "100%" }}>
            <Input aria-label="Mã vận đơn Staging" value={code} onChange={(event) => setCode(event.target.value)} onPressEnter={() => {
              if (code.trim() && !disabled) lookup(code.trim());
            }} placeholder="Mã vận đơn Staging" maxLength={50} />
            <Button disabled={disabled || !code.trim()} loading={busy === "lookup"} onClick={() => lookup(code.trim())}>Tra cứu</Button>
          </Space.Compact>
        </Space>
      </Card></Col>
      <Col xs={24} lg={12}><Card title="Báo giá thử">
        <Form layout="vertical" initialValues={{ service_type_id: 2 }} disabled={disabled} onValuesChange={() => setQuote(undefined)} onFinish={(input) => void run<{ quoted_fee_vnd: number }>("quote",
          "mutation ($input: GhnSandboxQuoteInput!) { quoteGhnSandbox(input: $input) { quoted_fee_vnd } }",
          { input }, (result) => setQuote(result.quoted_fee_vnd))}>
          <Form.Item name="service_type_id" hidden><InputNumber /></Form.Item>
          <Row gutter={12}>
            {(["to_district_id", "weight", "length", "width", "height"] as const).map((field, i) => <Col xs={12} sm={8} key={field}>
              <Form.Item name={field} label={["Mã quận/huyện nhận", "Trọng lượng (g)", "Dài (cm)", "Rộng (cm)", "Cao (cm)"][i]} rules={[{ required: true }]}>
                <InputNumber min={1} precision={0} />
              </Form.Item>
            </Col>)}
            <Col xs={12} sm={8}><Form.Item name="to_ward_code" label="Mã phường/xã nhận" rules={[{ required: true }]}><Input maxLength={24} /></Form.Item></Col>
          </Row>
          <Space wrap><Button htmlType="submit" loading={busy === "quote"}>Báo giá</Button>{quote != null && <Typography.Text strong>{money(quote)}</Typography.Text>}</Space>
        </Form>
      </Card></Col>
      <Col span={24}><Card title="Vận đơn thử độc lập">
        <Space orientation="vertical" style={{ width: "100%" }}>
          <Typography.Text type="secondary">{status?.create_available ? `Bộ dữ liệu thử ${status.fixture_reference}` : "Máy chủ chưa bật tạo thử hoặc chưa cấu hình bộ dữ liệu thử hợp lệ."}</Typography.Text>
          {status?.recorded_order_code && <Button disabled={disabled} onClick={() => lookup(status.recorded_order_code!)}>Đồng bộ {status.recorded_order_code}</Button>}
          <Typography.Text>Hạn mức COD thử {money(status?.cod_limit_vnd)}</Typography.Text>
          <Form form={createForm} layout="vertical" disabled={createDisabled}
            initialValues={{ cod_amount: 0, insurance_value: 0, payment_type_id: 1 }}
            onValuesChange={() => { setValidated(false); setConfirmed(false); setParcelQuote(undefined); }}>
            <Typography.Title level={5}>Người nhận thử đã được phê duyệt</Typography.Title>
            <Row gutter={12}>
              {([
                ["to_name", "Tên người nhận"], ["to_phone", "Số điện thoại"], ["to_address", "Địa chỉ"],
                ["to_province_name", "Tỉnh/thành"], ["to_district_name", "Quận/huyện"], ["to_ward_name", "Phường/xã"], ["to_ward_code", "Mã phường/xã"],
              ] as const).map(([field, label]) => <Col xs={24} sm={12} lg={8} key={field}>
                <Form.Item name={field} label={label} rules={[{ required: true }]}><Input autoComplete="off" /></Form.Item>
              </Col>)}
              <Col xs={24} sm={12} lg={8}><Form.Item name="to_district_id" label="Mã quận/huyện" rules={[{ required: true }]}>
                <InputNumber min={1} precision={0} />
              </Form.Item></Col>
            </Row>
            <Typography.Title level={5}>Kiện hàng thử</Typography.Title>
            <Form.Item name="content" label="Nội dung hàng" rules={[{ required: true }]}><Input maxLength={150} /></Form.Item>
            <Row gutter={12}>
              {([
                ["weight", "Trọng lượng (g)", 1, 19999], ["length", "Dài (cm)", 1, 100],
                ["width", "Rộng (cm)", 1, 100], ["height", "Cao (cm)", 1, 100],
                ["insurance_value", "Khai báo (đ)", 0, 5_000_000], ["cod_amount", "COD thử (đ)", 0, status?.cod_limit_vnd ?? 0],
              ] as const).map(([field, label, min, max]) => <Col xs={12} sm={8} lg={4} key={field}>
                <Form.Item name={field} label={label} rules={[{ required: true }]}><InputNumber min={min} max={max} precision={0} /></Form.Item>
              </Col>)}
            </Row>
            <Form.Item name="payment_type_id" label="Bên chịu cước" rules={[{ required: true }]}>
              <Select options={[{ value: 1, label: "Shop" }, { value: 2, label: "Người nhận" }]} />
            </Form.Item>
            <Space wrap>
              <Button loading={busy === "validate"} onClick={() => void prepare("validate")}>Kiểm tra dữ liệu</Button>
              <Button loading={busy === "quote"} onClick={() => void prepare("quote")}>Báo giá kiện này</Button>
              {parcelQuote != null && <Typography.Text strong>Cước báo giá {money(parcelQuote)}</Typography.Text>}
              {validated && <Typography.Text type="success">Dữ liệu thử hợp lệ</Typography.Text>}
            </Space>
          </Form>
          <Checkbox checked={confirmed} disabled={createDisabled || !validated} onChange={(event) => setConfirmed(event.target.checked)}>Tôi xác nhận dữ liệu và COD chỉ dùng trên GHN Staging</Checkbox>
          <Button type="primary" disabled={createDisabled || !confirmed || !validated} loading={busy === "create"} onClick={() => void prepare("create")}>Tạo vận đơn GHN Staging</Button>
        </Space>
      </Card></Col>
      {order && <Col span={24}><Card title={`Vận đơn Staging ${order.order_code}`} extra={<Button disabled={disabled} onClick={() => lookup(order.order_code)}>Đồng bộ tracking</Button>}>
        <Descriptions size="small" column={{ xs: 1, sm: 2, lg: 3 }} items={[
          { key: "status", label: "Trạng thái hãng", children: order.carrier_status ? labels[order.carrier_status] ?? order.carrier_status : "Chưa có" },
          { key: "updated", label: "Lần cập nhật từ GHN", children: order.carrier_updated_at ? new Date(order.carrier_updated_at).toLocaleString("vi-VN") : "Chưa có" },
          { key: "cod", label: "COD", children: money(order.cod_vnd) },
          { key: "collected", label: "Hãng xác nhận đã thu COD", children: order.cod_collected ? "Có" : "Chưa" },
          { key: "transferred", label: "Hãng xác nhận đã chuyển COD", children: order.cod_transferred ? "Có" : "Chưa" },
          { key: "weight", label: "Cân thực", children: grams(order.actual_weight_g) },
          { key: "charge", label: "Cân tính cước", children: grams(order.chargeable_weight_g) },
          { key: "payer", label: "Bên chịu cước", children: order.payment_type_id === 1 ? "Shop" : order.payment_type_id === 2 ? "Người nhận" : "Chưa có" },
          { key: "create", label: "Cước lúc tạo", children: money(order.create_fee_vnd) },
          { key: "soc", label: "Cước tra cứu SOC", children: order.soc_fee_basis === "components" ? `${money(order.soc_fee_vnd)} (cộng các khoản phí)` : money(order.soc_fee_vnd) },
          { key: "delta", label: "SOC trừ cước lúc tạo", children: money(order.soc_fee_vnd != null && order.create_fee_vnd != null ? order.soc_fee_vnd - order.create_fee_vnd : null) },
        ]} />
        {order.timeline.length > 0 && <Timeline items={order.timeline.map((event, index) => ({
          key: `${event.status}-${event.time}-${index}`,
          content: `${labels[event.status] ?? event.status}${event.time ? " · " + new Date(event.time).toLocaleString("vi-VN") : ""}`,
        }))} />}
      </Card></Col>}
    </Row>
    <GhnCodPilotPanel />
  </div>;
}
