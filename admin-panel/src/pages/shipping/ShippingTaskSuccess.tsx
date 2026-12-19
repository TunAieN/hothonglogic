import { useState, type ReactNode } from "react";
import { Link, useNavigate } from "react-router";
import { Button, Tag, message } from "antd";
import {
  AppstoreOutlined, BarChartOutlined, CarOutlined, CheckOutlined, ColumnHeightOutlined,
  CopyOutlined, DollarCircleOutlined, EllipsisOutlined, FileDoneOutlined, FileTextOutlined,
  InfoCircleOutlined, PrinterOutlined, WalletOutlined,
} from "@ant-design/icons";
import dayjs from "dayjs";
import { printShippingTaskGhnLabel, shippingErrorMessage, type finishShippingDispatchDraft } from "./api";
import { formatVnd, formatWeight, ghnStatusLabel, taskStatusLabels } from "./helpers";
import "./dispatch-result.css";

type Result = Awaited<ReturnType<typeof finishShippingDispatchDraft>>;

const displayNumber = (value: number | null | undefined, format: (value: number) => string) =>
  value == null ? "—" : format(value);

function ResultCode({ icon, label, value, fallback, tone, href }: {
  icon: ReactNode;
  label: string;
  value?: string | null;
  fallback: string;
  tone: "task" | "ghn" | "slip";
  href?: string;
}) {
  const copy = async () => {
    if (!value) return;
    try { await navigator.clipboard.writeText(value); message.success("Đã sao chép mã"); }
    catch { message.warning("Không thể sao chép mã tự động"); }
  };

  const details = <><small>{label}</small><strong>{value || fallback}</strong></>;
  return <div className="dispatch-result__code" data-tone={tone}>
    <span className="dispatch-result__code-icon" aria-hidden="true">{icon}</span>
    {href && value ? <Link to={href}>{details}</Link> : <div>{details}</div>}
    {value && <Button type="text" size="small" icon={<CopyOutlined />} title={`Sao chép ${label.toLowerCase()}`}
      aria-label={`Sao chép ${label.toLowerCase()}`} onClick={() => void copy()} />}
  </div>;
}

function ResultPanel({ icon, title, children }: { icon: ReactNode; title: string; children: ReactNode }) {
  return <section className="dispatch-result__panel">
    <h3>{icon}{title}</h3>
    {children}
  </section>;
}

export function ShippingTaskSuccess({ result, onCheck }: { result: Result; onCheck: () => Promise<void> }) {
  const { task, ghn_order_code: ghnCode, ghn_error: ghnError, ghn_label: label } = result;
  const navigate = useNavigate();
  const [printUrl, setPrintUrl] = useState<string>();
  const [printing, setPrinting] = useState(false);
  const [checking, setChecking] = useState(false);
  const print = async () => {
    setPrinting(true);
    try { setPrintUrl(await printShippingTaskGhnLabel(task.id)); }
    catch (error) { message.error(shippingErrorMessage(error)); }
    finally { setPrinting(false); }
  };
  const check = async () => {
    setChecking(true);
    try { await onCheck(); } finally { setChecking(false); }
  };

  const taskPath = `/shipping/tasks/${task.id}`;
  const status = taskStatusLabels[task.dispatch_phase || task.status] || task.status;
  const awaitsHandover = task.dispatch_phase === "awaiting_handover";
  const ghnPending = ghnError ? "Cần xác minh kết quả GHN" : "Chưa được cấp mã";
  const stats = [
    { label: "Số đơn hàng", value: task.order_count ?? "—", icon: <FileTextOutlined />, tone: "blue" },
    { label: "Tổng kiện", value: task.total_packages ?? "—", icon: <AppstoreOutlined />, tone: "green" },
    { label: "Tổng khối lượng", value: displayNumber(task.total_weight, formatWeight), icon: <ColumnHeightOutlined />, tone: "purple" },
    { label: "Tổng giá trị đơn hàng", value: displayNumber(task.total_value, formatVnd), icon: <DollarCircleOutlined />, tone: "orange" },
    { label: "Phí vận chuyển dự kiến", value: displayNumber(task.estimated_shipping_fee, formatVnd), icon: <CarOutlined />, tone: "cyan" },
    { label: "Thu hộ (COD)", value: displayNumber(task.cod_amount, formatVnd), icon: <WalletOutlined />, tone: "yellow" },
  ];
  const details = [
    { label: "Kho xuất", value: task.warehouse_name },
    { label: "Người nhận", value: task.delivery_address?.receiver_name },
    { label: "Địa chỉ giao hàng", value: task.delivery_address?.full_address || task.delivery_address?.address_line },
    { label: "Trạng thái GHN", value: <div className="dispatch-result__status">
      {label?.carrier_status ? <Tag color="blue">{ghnStatusLabel(label.carrier_status)}</Tag> : <span>{ghnCode ? "Chờ GHN cập nhật" : ghnPending}</span>}
      {task.ghn?.mode === "test" && <Tag>GHN thử nghiệm</Tag>}
    </div> },
    { label: "Ngày tạo vận đơn", value: label?.created_at && dayjs(label.created_at).isValid() ? dayjs(label.created_at).format("DD/MM/YYYY HH:mm") : undefined },
    { label: "Cước GHN lúc tạo", value: displayNumber(label?.create_fee_vnd, formatVnd) },
    { label: "COD gửi GHN", value: displayNumber(ghnCode ? label?.cod_vnd : null, formatVnd) },
  ];

  return <div className="dispatch-result">
    <div className="dispatch-result__hero">
      <span className="dispatch-result__check" aria-hidden="true"><CheckOutlined /></span>
      <h2>{result.message}</h2>
      <p>{status ? <>Nhiệm vụ đã được tạo. Trạng thái hiện tại là <strong>{status}</strong>.</> : "Nhiệm vụ đã được tạo."}</p>
    </div>

    <div className="dispatch-result__codes">
      <ResultCode icon={<FileDoneOutlined />} label="Mã nhiệm vụ" value={task.task_code} fallback="Chưa có dữ liệu" tone="task" href={taskPath} />
      <ResultCode icon={<CarOutlined />} label="Mã GHN" value={ghnCode} fallback={ghnPending} tone="ghn" />
      <ResultCode icon={<FileTextOutlined />} label="Phiếu xuất hàng" value={task.export_code}
        fallback={task.export_slip_id ? "Chưa có mã phiếu" : "Chưa tạo phiếu"} tone="slip"
        href={task.export_slip_id ? `/shipping/slips/${task.export_slip_id}` : undefined} />
    </div>

    <div className="dispatch-result__layout">
      <div className="dispatch-result__stack">
        <ResultPanel title="Tổng quan nhiệm vụ" icon={<BarChartOutlined />}>
          <dl className="dispatch-result__stats">
            {stats.map((item) => <div className={`dispatch-result__stat shipping-success-stat--${item.tone}`} key={item.label}>
              <span aria-hidden="true">{item.icon}</span><dt>{item.label}</dt><dd>{item.value}</dd>
            </div>)}
          </dl>
        </ResultPanel>
        <ResultPanel title="Chi tiết nhiệm vụ" icon={<FileTextOutlined />}>
          <dl className="dispatch-result__details">
            {details.map(({ label: name, value }) => <div key={name}><dt>{name}</dt><dd>{value || "—"}</dd></div>)}
          </dl>
        </ResultPanel>
      </div>

      <ResultPanel title="Trạng thái & bước tiếp theo" icon={<AppstoreOutlined />}>
        <ol className="dispatch-result__timeline">
          <li data-state="done">
            <span aria-hidden="true"><CheckOutlined /></span>
            <div><strong>{result.recovered ? "Đã xác nhận ở lần gửi trước" : "Tạo nhiệm vụ thành công"}</strong><p>{task.task_code ? `Đã lưu nhiệm vụ xuất hàng ${task.task_code}.` : "Đã lưu nhiệm vụ xuất hàng."}</p></div>
          </li>
          <li data-state={ghnError ? "review" : ghnCode ? "done" : "pending"}>
            <span aria-hidden="true">{ghnError ? <InfoCircleOutlined /> : ghnCode ? <CheckOutlined /> : <EllipsisOutlined />}</span>
            <div>
              <strong>{ghnError ? "Cần xác minh kết quả GHN" : ghnCode ? "Đã cấp mã vận đơn GHN" : "Chưa có mã vận đơn GHN"}</strong>
              {ghnCode && <p>Mã vận đơn {ghnCode}.</p>}
              {ghnError && <p>{ghnError}</p>}
              {(!ghnCode || ghnError) && <Link to={taskPath}>Đối chiếu trên nhiệm vụ</Link>}
            </div>
          </li>
          <li data-state="pending">
            <span aria-hidden="true"><EllipsisOutlined /></span>
            <div><strong>{awaitsHandover ? "Chờ bàn giao" : "Theo dõi nhiệm vụ"}</strong>
              <p>{awaitsHandover ? "Mở chi tiết để xác nhận khi đã bàn giao kiện cho đơn vị vận chuyển." : "Mở chi tiết để xem trạng thái và các thao tác hiện khả dụng."}</p>
            </div>
          </li>
        </ol>
        <div className="dispatch-result__hint"><InfoCircleOutlined /><span>Bạn có thể xem chi tiết để theo dõi vận chuyển hoặc quay về danh sách nhiệm vụ.</span></div>
        <div className="dispatch-result__tools">
          {ghnCode && (printUrl ? <Button href={printUrl} target="_blank" rel="noopener noreferrer">Mở nhãn in A5</Button>
            : <Button icon={<PrinterOutlined />} loading={printing} onClick={() => void print()}>In nhãn GHN</Button>)}
          {!ghnCode && <Button loading={checking} onClick={() => void check()}>Kiểm tra lại kết quả</Button>}
          {task.export_slip_id && <Button icon={<PrinterOutlined />} onClick={() => navigate(`/shipping/slips/${task.export_slip_id}?print=1`)}>In phiếu xuất</Button>}
        </div>
      </ResultPanel>
    </div>
  </div>;
}
