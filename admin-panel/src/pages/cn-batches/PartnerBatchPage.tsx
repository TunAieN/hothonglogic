import { useEffect, useRef, useState } from "react";
import { useLocation } from "react-router";
import { Alert, Button, Card, Input, Select, Space, Table, Typography } from "antd";
import { useGetIdentity } from "@refinedev/core";
import { crossBorderRequest } from "../../providers/crossBorderTransport";
import { hasPermission } from "../../shared/auth/permissions";
import type { User } from "../../shared/types";
import { DispatchBatchModal } from "./DispatchBatchModal";
import { getBatchStatusTag, mapApiBatchToViewModel } from "./helpers";
import { partnerBatchRecord, type PartnerBatch } from "./useBatchWorkspace";

type Offering = { id: number; service: string; route: string; partner: string };
type Package = { id: number; tracking_number: string; weight: number };
type Workspace = { offerings: Offering[]; packages: Package[]; batches: PartnerBatch[]; can_create: boolean };

export function PartnerBatchPage() {
  const { data: user } = useGetIdentity<User>();
  const {search:lookupSearch}=useLocation();
  const lastLookup=useRef<string|null>(null);
  const [data, setData] = useState<Workspace>();
  const [offering, setOffering] = useState<number>();
  const [tracking, setTracking] = useState("");
  const [selected, setSelected] = useState<number[]>([]);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [revision, setRevision] = useState(0);
  const [reviewBatch, setReviewBatch] = useState<PartnerBatch>();
  const canDispatch = hasPermission(user, "cn_batches.dispatch");
  const canPrepare = canDispatch || hasPermission(user, "cn_batches.update");

  useEffect(() => {
    const abort = new AbortController();
    const query = new URLSearchParams();
    if (offering) query.set("offering_id", String(offering));
    if (tracking.trim()) query.set("tracking", tracking.trim());
    void crossBorderRequest<Workspace>(`partner-transport?${query}`, "GET", undefined, abort.signal).then((result) => {
      if (!abort.signal.aborted) {
        setData(result); setLoading(false);
        const id = new URLSearchParams(lookupSearch).get('batch');
        if (id && id!==lastLookup.current && hasPermission(user, 'cn_batches.read')) {
          const found=result.batches.find(batch => String(batch.id) === id);
          if(found)setReviewBatch(found);else setError('Không tìm thấy lô trong phạm vi được phép xem.');
          lastLookup.current=id;
        }
      }
    }).catch((reason) => {
      if (!abort.signal.aborted) { setError(reason.message); setLoading(false); }
    });
    return () => abort.abort();
  }, [offering, tracking, revision, lookupSearch, user]);

  const refresh = () => { setLoading(true); setRevision((value) => value + 1); };
  const create = async () => {
    if (busy || !offering || !selected.length) return;
    setBusy(true); setError("");
    try {
      await crossBorderRequest<PartnerBatch>("partner-transport/batches", "POST",
        { cross_border_offering_id: offering, cn_package_ids: selected });
      setSelected([]); refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Không thể tạo lô.");
    } finally {
      setBusy(false);
    }
  };

  return <Space direction="vertical" size="large" style={{ width: "100%" }}>
    <Typography.Title level={2}>Lô vận chuyển đối tác</Typography.Title>
    {error && <Alert showIcon type="error" message={error} action={<Button onClick={() => { setError(""); refresh(); }}>Tải lại</Button>} />}
    {data?.can_create && <Card title="Tạo lô từ kiện đã xác nhận dịch vụ">
      <Space wrap style={{ marginBottom: 12 }}>
        <Select aria-label="Đối tác, tuyến và dịch vụ" placeholder="Chọn đối tác, tuyến và dịch vụ" value={offering}
          disabled={busy} style={{ minWidth: 290 }} options={data.offerings.map((row) => ({
            value: row.id, label: `${row.partner} · ${row.route} · ${row.service}`,
          }))} onChange={(value) => { setSelected([]); setOffering(value); setLoading(true); setError(""); }} />
        {offering && <Input.Search placeholder="Tìm đúng mã vận đơn" allowClear disabled={busy} onSearch={(value) => {
          if (value !== tracking) { setSelected([]); setTracking(value); setLoading(true); }
        }} />}
        <Button type="primary" disabled={!offering || !selected.length || loading} loading={busy} onClick={() => void create()}>Tạo lô</Button>
      </Space>
      {offering && <Table<Package> size="small" rowKey="id" loading={loading} dataSource={loading ? [] : data.packages}
        rowSelection={{ selectedRowKeys: selected, onChange: (keys) => setSelected(keys.map(Number)), getCheckboxProps: () => ({ disabled: busy }) }}
        columns={[{ title: "Mã vận đơn", dataIndex: "tracking_number" }, { title: "Khối lượng (kg)", dataIndex: "weight" }]} />}
    </Card>}
    {hasPermission(user, "cn_batches.read") && <Card title="Các lô được phân công">
      <Table<PartnerBatch> size="small" rowKey="id" loading={loading} dataSource={data?.batches ?? []} columns={[
        { title: "Mã lô", dataIndex: "batch_code" }, { title: "Kho nguồn", dataIndex: "warehouse_name" },
        { title: "Tuyến", dataIndex: "route_name" }, { title: "Đối tác", dataIndex: "partner_name" },
        { title: "Dịch vụ", render: (_, row) => row.shipping_type === "fast" ? "Nhanh" : "Tiêu chuẩn" },
        { title: "Số kiện", dataIndex: "total_packages" },
        { title: "Trạng thái", render: (_, row) => getBatchStatusTag(row.status) },
        ...(canPrepare ? [{ title: "Thao tác", render: (_: unknown, row: PartnerBatch) => row.status === "pending"
          ? <Button onClick={() => setReviewBatch(row)}>Chuẩn bị xuất</Button> : null }] : []),
      ]} />
    </Card>}
    {reviewBatch && <DispatchBatchModal partner key={reviewBatch.id} batch={mapApiBatchToViewModel(partnerBatchRecord(reviewBatch))}
      canDispatch={canDispatch} onCancel={() => setReviewBatch(undefined)} onSubmit={async (input) => {
        await crossBorderRequest<PartnerBatch>(`partner-transport/batches/${reviewBatch.id}/dispatch`, "POST", input);
        setReviewBatch(undefined); refresh();
      }} />}
  </Space>;
}
