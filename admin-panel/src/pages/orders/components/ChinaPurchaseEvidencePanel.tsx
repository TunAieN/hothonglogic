import { useCallback, useEffect, useRef, useState } from "react";
import { Alert, App, Button, Card, Image, Input, Modal, Select, Space, Tag, Typography } from "antd";
import { CloudUploadOutlined, PictureOutlined } from "@ant-design/icons";
import { BACKEND_API_URL, getGraphqlAuthHeaders } from "../../../providers/graphqlClient";
import { evidenceTypes, imageTypes, type ShippingStatus } from "./taobaoPurchaseDraft";
type Evidence = { id: number; evidence_type: string; original_filename: string; published_at: string | null; withdrawn: boolean };
export type ChinaPurchaseCostSummary = {
  china_shipping_status: ShippingStatus | null;
  goods_cny: string;
  net_shipping_cny: string | null;
  purchase_total_cny: string | null;
  evidence: Evidence[];
};
type PurchaseInfo = ChinaPurchaseCostSummary & {
  can_withdraw_evidence: boolean;
  shipping_version: string;
  china_shipping_cny: string | null;
  china_shipping_rate: string | null;
  china_shipping_vnd: number | null;
  china_shipping_refund_cny: string | null;
  china_shipping_voucher_id: string | null;
  purchase_total_vnd: number | null;
};

function EvidenceThumbnail({ endpoint, row, disabled, onPreview }: { endpoint: string; row: Evidence; disabled: boolean; onPreview: () => void }) {
  const target = useRef<HTMLButtonElement>(null);
  const [src, setSrc] = useState<string>();
  useEffect(() => {
    const element = target.current;
    if (!element) return;
    let url: string | undefined;
    const controller = new AbortController();
    const observer = new IntersectionObserver(([entry]) => {
      if (!entry.isIntersecting) return;
      observer.disconnect();
      void fetch(`${endpoint}/evidence/${row.id}?thumbnail=1`, { headers: getGraphqlAuthHeaders(), signal: controller.signal })
        .then((response) => response.ok ? response.blob() : null)
        .then((blob) => {
          if (!blob || controller.signal.aborted) return;
          url = URL.createObjectURL(blob);
          setSrc(url);
        }).catch(() => undefined);
    });
    observer.observe(element);
    return () => {
      observer.disconnect();
      controller.abort();
      if (url) URL.revokeObjectURL(url);
    };
  }, [endpoint, row.id]);
  return <button type="button" ref={target} className="taobao-evidence-thumbnail" disabled={disabled}
    aria-label={`Xem ảnh gốc ${row.original_filename}`} onClick={onPreview}>
    {src ? <img className="taobao-evidence-thumbnail__image" src={src} alt="" /> : <PictureOutlined aria-hidden="true" />}
  </button>;
}

export function ChinaPurchaseEvidencePanel({ purchaseId, onSummary, evidenceOnly = false }: {
  purchaseId: string;
  onSummary: (purchaseId: string, summary: ChinaPurchaseCostSummary) => void;
  evidenceOnly?: boolean;
}) {
  const { message } = App.useApp();
  const [info, setInfo] = useState<PurchaseInfo>();
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [status, setStatus] = useState<ShippingStatus>("pending");
  const [amount, setAmount] = useState("");
  const [refund, setRefund] = useState("");
  const [reason, setReason] = useState("");
  const [evidenceType, setEvidenceType] = useState(evidenceTypes[0].value);
  const [original, setOriginal] = useState<File>();
  const [withdrawing, setWithdrawing] = useState<Evidence>();
  const [withdrawReason, setWithdrawReason] = useState("");
  const [preview, setPreview] = useState<string>();
  const originalInput = useRef<HTMLInputElement>(null);
  const endpoint = `${BACKEND_API_URL}/api/china-purchases/${purchaseId}`;

  const request = useCallback(async (path = "", init?: RequestInit) => {
    const response = await fetch(endpoint + path, {
      ...init,
      headers: { Accept: "application/json", ...getGraphqlAuthHeaders(), ...init?.headers },
    });
    if (!response.ok) {
      const body = await response.json().catch(() => null);
      const fieldError = Object.values(body?.errors ?? {}).flat()[0];
      throw new Error(response.status >= 500 && response.status !== 503 ? "Không thể xử lý yêu cầu lưu phí hoặc ảnh." : String(fieldError || body?.message || "Yêu cầu không thành công."));
    }
    return response;
  }, [endpoint]);

  const load = useCallback(async () => {
    const data: PurchaseInfo = await (await request()).json();
    setInfo(data);
    setStatus(data.china_shipping_status ?? "pending");
    setAmount(String(data.china_shipping_cny ?? ""));
    setRefund(String(data.china_shipping_refund_cny ?? ""));
  }, [request]);

  useEffect(() => { void load().catch((cause: Error) => setError(cause.message)); }, [load]);
  useEffect(() => { if (info) onSummary(purchaseId, info); }, [info, onSummary, purchaseId]);
  useEffect(() => () => { if (preview) URL.revokeObjectURL(preview); }, [preview]);
  const run = async (action: () => Promise<void>) => {
    setBusy(true);
    setError("");
    try {
      await action();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Thao tác không thành công.");
    } finally {
      setBusy(false);
    }
  };

  const saveShipping = () => run(async () => {
    if (!info) return;
    await request("/shipping", {
      method: "PUT", headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        status, amount_cny: status === "confirmed" ? amount : null,
        refund_cny: status === "confirmed" ? refund || "0" : "0", reason, version: info.shipping_version,
      }),
    });
    setReason("");
    await load();
    message.success("Đã lưu phí ship nội địa Trung Quốc.");
  });

  const upload = () => run(async () => {
    if (!original) return;
    const data = new FormData();
    data.set("image", original);
    data.set("evidence_type", evidenceType);
    const saved: Evidence = await (await request("/evidence", { method: "POST", body: data })).json();
    if (!saved.published_at) throw new Error("Máy chủ chưa xác nhận bản ảnh dành cho khách. Hãy tải lại để kiểm tra.");
    setOriginal(undefined);
    setInfo((current) => current && ({ ...current, evidence: [...current.evidence, saved] }));
    message.success("Đã lưu ảnh minh chứng. Khách hàng có thể xem trong chi tiết đơn hàng.");
  });

  const withdrawImage = () => run(async () => {
    if (!withdrawing || !info?.can_withdraw_evidence || !withdrawReason.trim()) return;
    const updated: Evidence = await (await request(`/evidence/${withdrawing.id}/withdraw`, {
      method: "POST", headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ reason: withdrawReason }),
    })).json();
    setInfo((current) => current && ({ ...current, evidence: current.evidence.map((row) => row.id === updated.id ? updated : row) }));
    setWithdrawing(undefined);
    message.success("Đã thu hồi ảnh dành cho khách.");
  });

  return (
    <Card size="small" title={evidenceOnly ? "Ảnh minh chứng đã lưu" : "Phí nội địa Trung Quốc và ảnh minh chứng"}>
      {error && <Alert showIcon type="error" message={error} action={<Button size="small" disabled={busy} onClick={() => void run(load)}>Tải lại dữ liệu</Button>} />}
      {info && <Space direction="vertical" size="middle" style={{ width: "100%" }}>
        {!evidenceOnly && <>
        <Space wrap>
          <Typography.Text>Tiền hàng {info.goods_cny} CNY</Typography.Text>
          <Typography.Text>Phí sau hoàn {info.net_shipping_cny === null ? "Chưa xác định" : `${info.net_shipping_cny} CNY`}</Typography.Text>
          {info.purchase_total_cny !== null && <Typography.Text strong>Tổng mua {info.purchase_total_cny} CNY
            {info.purchase_total_vnd !== null && ` · ${Number(info.purchase_total_vnd).toLocaleString("vi-VN")} đ`}
          </Typography.Text>}
        </Space>
        <Space wrap>
          <Tag color={info.china_shipping_status === "pending" ? "orange" : "blue"}>
            {info.china_shipping_status === null ? "Đơn mua cũ" : info.china_shipping_status === "pending" ? "Chưa xác định phí" : info.china_shipping_status === "free" ? "Shop miễn phí" : "Đã xác nhận phí"}
          </Tag>
          {info.china_shipping_vnd !== null && <Typography.Text>{Number(info.china_shipping_vnd).toLocaleString("vi-VN")} đ trước hoàn phí</Typography.Text>}
          {info.china_shipping_rate && <Typography.Text type="secondary">Tỷ giá chốt {info.china_shipping_rate}</Typography.Text>}
        </Space>
        {info.china_shipping_voucher_id
          ? <Typography.Text type="secondary">Khoản phí đã chốt trên phiếu thanh toán.</Typography.Text>
          : <Space wrap>
            <Select aria-label="Trạng thái phí" value={status} onChange={setStatus} options={[
              { value: "pending", label: "Chưa xác định" }, { value: "free", label: "Shop miễn phí" }, { value: "confirmed", label: "Xác nhận có phí" },
            ]} />
            {status === "confirmed" && <>
              <Input aria-label="Phí CNY" placeholder="Phí CNY" inputMode="decimal" value={amount} onChange={(event) => setAmount(event.target.value)} />
              <Input aria-label="Tổng đã hoàn CNY" placeholder="Tổng đã hoàn CNY" inputMode="decimal" value={refund} onChange={(event) => setRefund(event.target.value)} />
            </>}
            <Input aria-label="Lý do cập nhật phí" placeholder="Lý do cập nhật" maxLength={500} value={reason} onChange={(event) => setReason(event.target.value)} />
            <Button loading={busy} disabled={!reason.trim() || (status === "confirmed" && !amount)} onClick={() => void saveShipping()}>Lưu phí</Button>
          </Space>}
        <Alert showIcon type="info" message="Khách xem được ảnh ngay khi lưu. Hãy che mật khẩu, số tài khoản, dữ liệu nội bộ và thông tin cá nhân của người khác trong ảnh trước khi tải." />
        <Space wrap>
          <Select aria-label="Loại minh chứng" value={evidenceType} onChange={setEvidenceType} options={evidenceTypes} />
          <input ref={originalInput} hidden type="file" disabled={busy} accept={imageTypes} onChange={(event) => { setOriginal(event.target.files?.[0]); event.target.value = ""; }} />
          <Button icon={<CloudUploadOutlined />} disabled={busy} onClick={() => originalInput.current?.click()}>Chọn ảnh</Button>
          {original && <Typography.Text>{original.name}</Typography.Text>}
          <Button loading={busy} disabled={!original} onClick={() => void upload()}>Lưu ảnh minh chứng</Button>
        </Space>
        </>}
        {info.evidence.length > 0 &&
        <div className="taobao-evidence-list" aria-label="Ảnh minh chứng đã lưu">
          {info.evidence.map((row) => <div className="taobao-evidence-row" key={row.id}>
            <EvidenceThumbnail endpoint={endpoint} row={row} disabled={busy} onPreview={() => void run(async () => {
            setPreview(URL.createObjectURL(await (await request(`/evidence/${row.id}`)).blob()));
            })} />
            <div className="taobao-evidence-row__details">
              <span className="taobao-evidence-row__name" title={row.original_filename}>{row.original_filename}</span>
              <span className="taobao-evidence-row__meta">{evidenceTypes.find((type) => type.value === row.evidence_type)?.label}</span>
            </div>
            <div className="taobao-evidence-row__actions">
              <Tag color={row.published_at ? "green" : "default"}>{row.withdrawn ? "Đã thu hồi" : row.published_at ? "Đã lưu" : "Chỉ lưu nội bộ"}</Tag>
              {info.can_withdraw_evidence && row.published_at && <Button size="small" disabled={busy} onClick={() => {
                setError("");
                setWithdrawReason("");
                setWithdrawing(row);
              }}>Thu hồi</Button>}
            </div>
          </div>)}
        </div>}
      </Space>}
      <Modal open={Boolean(preview)} title="Ảnh gốc nội bộ" onCancel={() => setPreview(undefined)} footer={null}>
        {preview && <Image src={preview} alt="Minh chứng mua hàng nội bộ" preview={false} />}
      </Modal>
      <Modal open={Boolean(withdrawing)} title="Thu hồi ảnh minh chứng"
        onCancel={() => { if (!busy) setWithdrawing(undefined); }} onOk={() => void withdrawImage()} confirmLoading={busy}
        okText="Xác nhận thu hồi" okButtonProps={{ disabled: !withdrawReason.trim() }}>
        <Space direction="vertical" style={{ width: "100%" }}>
          {error && <Alert showIcon type="error" message={error} />}
          <Input.TextArea aria-label="Lý do thu hồi" placeholder="Lý do thu hồi" value={withdrawReason} maxLength={500}
            onChange={(event) => setWithdrawReason(event.target.value)} />
        </Space>
      </Modal>
    </Card>
  );
}
