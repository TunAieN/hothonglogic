import { useEffect, useRef, useState } from "react";
import { Alert, Card, Col, Dropdown, Image, Input, Row, Select, Space, Typography } from "antd";
import { CloseOutlined, CloudUploadOutlined, PlusOutlined, ZoomInOutlined } from "@ant-design/icons";
import { evidenceTypes, imageTypes, validateDraftEvidence, type DraftEvidence, type DraftShipping } from "./taobaoPurchaseDraft";

const evidenceBadges: Record<string, string> = {
  purchase_confirmation: "Đơn mua",
  shipping_fee: "Phí ship",
  payment_confirmation: "Thanh toán",
  tracking: "Vận đơn",
};
const evidenceMenu = evidenceTypes.map(({ value, label }) => ({ key: value, label }));

function DraftThumbnail({ file, number }: { file: File; number: number }) {
  const [url, setUrl] = useState("");
  useEffect(() => {
    const previewUrl = URL.createObjectURL(file);
    let active = true;
    queueMicrotask(() => { if (active) setUrl(previewUrl); });
    return () => {
      active = false;
      URL.revokeObjectURL(previewUrl);
    };
  }, [file]);
  return url ? <Image src={url} alt={`Ảnh minh chứng ${number}`} aria-label={`Xem trước ảnh ${number}`}
    classNames={{ root: "taobao-evidence-tile__preview", image: "taobao-evidence-tile__image" }}
    preview={{ cover: <ZoomInOutlined aria-hidden="true" /> }} /> : null;
}

export function ChinaPurchaseDraftCosts({ value, saved, requireReason, goodsCents, feeCents, files, savedEvidenceCount, remainingUploadSlots, disabled, onChange, onFiles }: {
  value: DraftShipping;
  saved: boolean;
  requireReason: boolean;
  goodsCents: number;
  feeCents: number | null;
  files: DraftEvidence[];
  savedEvidenceCount: number;
  remainingUploadSlots: number;
  disabled: boolean;
  onChange: (value: DraftShipping) => void;
  onFiles: (files: DraftEvidence[]) => void;
}) {
  const [fileError, setFileError] = useState("");
  const [dragging, setDragging] = useState(false);
  const dragDepth = useRef(0);
  const fileInput = useRef<HTMLInputElement>(null);
  const totalEvidence = savedEvidenceCount + files.length;
  const full = totalEvidence >= 12;
  const uploadDisabled = disabled || full || remainingUploadSlots === 0;
  const openPicker = () => fileInput.current?.click();

  const addFiles = (selection: FileList | null) => {
    if (uploadDisabled || !selection?.length) return;
    const selected = Array.from(selection);
    const error = validateDraftEvidence(selected, savedEvidenceCount + files.length, remainingUploadSlots);
    setFileError(error ?? "");
    if (error) return;
    onFiles([...files, ...selected.map((file) => ({ key: crypto.randomUUID(), file, type: evidenceTypes[0].value }))]);
  };
  const display = (cents: number) => `${(cents / 100).toFixed(2)} CNY`;

  return <Card size="small" title="Phí nội địa Trung Quốc và ảnh minh chứng">
    <Space direction="vertical" size="middle" style={{ width: "100%" }}>
      <Row gutter={[12, 12]}>
        <Col xs={24} sm={12}>
          <Typography.Text>Trạng thái phí ship</Typography.Text>
          <Select aria-label="Trạng thái phí ship" style={{ width: "100%" }} value={value.status} onChange={(status) => onChange({ ...value, status })} options={[
            { value: "pending", label: "Chưa xác định" }, { value: "free", label: "Shop miễn phí" }, { value: "confirmed", label: "Có phí vận chuyển" },
          ]} />
        </Col>
        {value.status === "confirmed" && <Col xs={24} sm={12}>
          <Typography.Text>Phí nội địa Trung Quốc (CNY)</Typography.Text>
          <Input aria-label="Phí nội địa Trung Quốc (CNY)" maxLength={13} inputMode="decimal" value={value.amount}
            onChange={(event) => onChange({ ...value, amount: event.target.value })} placeholder="Ví dụ 8.00" />
        </Col>}
        {saved && value.status === "confirmed" && <Col xs={24} sm={12}>
          <Typography.Text>Tổng đã hoàn (CNY)</Typography.Text>
          <Input aria-label="Tổng đã hoàn (CNY)" maxLength={13} inputMode="decimal" value={value.refund ?? ""}
            onChange={(event) => onChange({ ...value, refund: event.target.value })} />
        </Col>}
        {requireReason && <Col xs={24} sm={12}>
          <Typography.Text>Lý do khi thay đổi phí đã lưu</Typography.Text>
          <Input aria-label="Lý do thay đổi phí" maxLength={500} value={value.reason} onChange={(event) => onChange({ ...value, reason: event.target.value })} />
        </Col>}
      </Row>
      <Space wrap size="middle" className="taobao-draft-costs__total">
        <Typography.Text>Tiền hàng {display(goodsCents)}</Typography.Text>
        <Typography.Text>Phí nội địa {feeCents === null ? "Chưa xác định" : display(feeCents)}</Typography.Text>
        <Typography.Text strong>Tổng đơn mua {feeCents === null ? "Chưa chốt" : display(goodsCents + feeCents)}</Typography.Text>
      </Space>
      <section className="taobao-evidence-gallery" aria-label="Ảnh minh chứng" data-dragging={dragging && !uploadDisabled}
        onDragEnter={(event) => {
          event.preventDefault();
          if (uploadDisabled || !event.dataTransfer.types.includes("Files")) return;
          dragDepth.current += 1;
          setDragging(true);
        }}
        onDragOver={(event) => {
          event.preventDefault();
          event.dataTransfer.dropEffect = uploadDisabled || !event.dataTransfer.types.includes("Files") ? "none" : "copy";
        }}
        onDragLeave={() => {
          dragDepth.current = Math.max(0, dragDepth.current - 1);
          if (dragDepth.current === 0) setDragging(false);
        }}
        onDrop={(event) => {
          event.preventDefault();
          dragDepth.current = 0;
          setDragging(false);
          addFiles(event.dataTransfer.files);
        }}
      >
        <input ref={fileInput} hidden type="file" multiple accept={imageTypes} disabled={uploadDisabled}
          onChange={(event) => { addFiles(event.target.files); event.target.value = ""; }} />
        <div className="taobao-evidence-gallery__header">
          <button type="button" className="taobao-evidence-gallery__heading" disabled={uploadDisabled} onClick={openPicker}>
            <span className="taobao-evidence-gallery__icon" aria-hidden="true"><CloudUploadOutlined /></span>
            <span>
              <strong>Ảnh minh chứng</strong>
              <span className="taobao-evidence-gallery__hint">
                {full ? "Đã đủ 12 ảnh cho đơn mua này." : "Kéo thả hoặc nhấn để thêm ảnh · JPG, JPEG, PNG, WEBP · Tối đa 10 MB/ảnh"}
              </span>
            </span>
          </button>
          <span className="taobao-evidence-gallery__count" role="status">
            {savedEvidenceCount > 0 ? `${totalEvidence} / 12 ảnh` : `Đã chọn ${totalEvidence} / 12`}
          </span>
        </div>
        <Alert showIcon type="info" message="Khách xem được ảnh ngay khi lưu. Hãy che mật khẩu, số tài khoản, dữ liệu nội bộ và thông tin cá nhân của người khác trước khi tải." />
        {files.length > 0 && <div className="taobao-evidence-gallery__grid" aria-label="Ảnh minh chứng đã chọn">
          <Image.PreviewGroup>
            {files.map((row, index) => <div className="taobao-evidence-tile" key={row.key}>
              <DraftThumbnail file={row.file} number={index + 1} />
              <Dropdown trigger={["click"]} disabled={disabled} getPopupContainer={() => document.body} menu={{
                items: evidenceMenu,
                selectable: true,
                selectedKeys: [row.type],
                onClick: ({ key }) => onFiles(files.map((item) => item.key === row.key ? { ...item, type: key } : item)),
              }}>
                <button type="button" className="taobao-evidence-tile__type" disabled={disabled}
                  aria-haspopup="menu" aria-label={`Loại ảnh ${index + 1}: ${evidenceBadges[row.type] ?? "Minh chứng"}`}>
                  {evidenceBadges[row.type] ?? "Minh chứng"}
                </button>
              </Dropdown>
              <button type="button" className="taobao-evidence-tile__remove" disabled={disabled} aria-label={`Bỏ ảnh ${index + 1}`}
                onClick={() => { setFileError(""); onFiles(files.filter((item) => item.key !== row.key)); }}>
                <CloseOutlined aria-hidden="true" />
              </button>
            </div>)}
          </Image.PreviewGroup>
          {!full && <button type="button" className="taobao-evidence-tile taobao-evidence-tile--add" disabled={uploadDisabled} onClick={openPicker}>
            <span aria-hidden="true"><PlusOutlined /></span>
            Thêm ảnh
          </button>}
        </div>}
        {!full && remainingUploadSlots === 0 && <Typography.Text type="secondary">Đã đủ ảnh cho lần gửi này. Có thể lưu bản nháp để gửi thêm.</Typography.Text>}
        {fileError && <Alert type="error" showIcon message={fileError} />}
      </section>
    </Space>
  </Card>;
}
