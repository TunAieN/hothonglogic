import { useState } from 'react';
import { CalendarOutlined, DownOutlined, FilterOutlined, ReloadOutlined, SearchOutlined, UpOutlined } from '@ant-design/icons';
import { Button, DatePicker, Select, Space, Tag } from 'antd';
import dayjs from 'dayjs';
import type { FinancialOption, RevenueGroupBy, RevenueReportInput } from './api';
import { filterKey, label } from './presentation';

type Props = {
  draft: RevenueReportInput; applied: RevenueReportInput; options: FinancialOption[];
  onChange: (value: RevenueReportInput) => void; onApply: () => void; onReset: () => void; loading: boolean;
};

export function ReportFilters({ draft, applied, options, onChange, onApply, onReset, loading }: Props) {
  const [advanced, setAdvanced] = useState(false);
  const dirty = filterKey(draft) !== filterKey(applied);
  const update = (key: keyof RevenueReportInput, value: string | boolean | undefined) => onChange({ ...draft, [key]: value });
  const optionList = (kind: string) => options.filter(o => o.kind === kind).map(o => ({ value: o.value, label: kind === 'paymentMethod' ? label(o.value) : o.label }));
  const advancedCount = ['cnWarehouseId', 'routeId', 'partnerId', 'customerGroup', 'customerId', 'paymentMethod', 'paymentStatus', 'costStatus', 'orderKind', 'vasServiceCode'].filter(k => !!draft[k as keyof RevenueReportInput]).length + (draft.includeDemo !== undefined ? 1 : 0);
  const select = (key: keyof RevenueReportInput, kind: string, title: string) => <label className="bi-filter-field" key={key}><span>{title}</span><Select aria-label={title} allowClear showSearch optionFilterProp="label" value={draft[key] as string | undefined} placeholder="Tất cả" options={optionList(kind)} onChange={v => update(key, v)} /></label>;
  const today = dayjs();
  const presets = [
    { label: 'Hôm nay', value: [today, today] as [dayjs.Dayjs, dayjs.Dayjs] },
    { label: '7 ngày', value: [today.subtract(6, 'day'), today] as [dayjs.Dayjs, dayjs.Dayjs] },
    { label: '30 ngày', value: [today.subtract(29, 'day'), today] as [dayjs.Dayjs, dayjs.Dayjs] },
    { label: 'Tháng này', value: [today.startOf('month'), today] as [dayjs.Dayjs, dayjs.Dayjs] },
    { label: 'Tháng trước', value: [today.subtract(1, 'month').startOf('month'), today.subtract(1, 'month').endOf('month')] as [dayjs.Dayjs, dayjs.Dayjs] },
    { label: 'Quý này', value: [today.month(Math.floor(today.month() / 3) * 3).startOf('month'), today] as [dayjs.Dayjs, dayjs.Dayjs] },
    { label: 'Năm nay', value: [today.startOf('year'), today] as [dayjs.Dayjs, dayjs.Dayjs] },
  ];
  return <section className="bi-filters" aria-label="Bộ lọc báo cáo">
    <div className="bi-filter-main">
      <label className="bi-filter-field bi-filter-date"><span><CalendarOutlined /> Khoảng thời gian</span><DatePicker.RangePicker aria-label="Khoảng thời gian" allowClear={false} format="DD/MM/YYYY" value={[dayjs(draft.dateFrom), dayjs(draft.dateTo)]} presets={presets}
        onChange={v => { if (v?.[0] && v[1]) onChange({ ...draft, dateFrom: v[0].format('YYYY-MM-DD'), dateTo: v[1].format('YYYY-MM-DD') }); }} /></label>
      <label className="bi-filter-field"><span>Kho Việt Nam</span><Select aria-label="Kho Việt Nam" allowClear placeholder="Tất cả kho" value={draft.warehouseId} options={[{ value: '0', label: 'Chưa xác định kho' }, ...optionList('warehouse')]} onChange={v => update('warehouseId', v)} /></label>
      <label className="bi-filter-field"><span>Dịch vụ vận chuyển</span><Select aria-label="Dịch vụ vận chuyển" allowClear placeholder="Tất cả dịch vụ" value={draft.serviceCode} options={[{ value: 'normal', label: 'Tiêu chuẩn' }, { value: 'fast', label: 'Nhanh' }, { value: 'unclassified', label: 'Chưa xác định dịch vụ' }]} onChange={v => update('serviceCode', v)} /></label>
      <div className="bi-filter-actions"><Button type={advanced ? 'primary' : 'default'} className="bi-advanced-button" icon={<FilterOutlined />} onClick={() => setAdvanced(v => !v)} aria-expanded={advanced}>Bộ lọc nâng cao{advancedCount ? ` (${advancedCount})` : ''} {advanced ? <UpOutlined /> : <DownOutlined />}</Button><Button type="primary" icon={<SearchOutlined />} disabled={loading || !dirty} onClick={onApply}>Áp dụng</Button></div>
    </div>
    {advanced && <div className="bi-filter-advanced" aria-label="Bộ lọc nâng cao">
      <div className="bi-filter-grid">
        <label className="bi-filter-field"><span>Loại đơn</span><Select aria-label="Loại đơn" allowClear placeholder="Tất cả" value={draft.orderKind} options={[{ value: 'purchase', label: 'Mua hộ' }, { value: 'consignment', label: 'Ký gửi' }]} onChange={v => update('orderKind', v)} /></label>
        <label className="bi-filter-field"><span>Dịch vụ gia tăng</span><Select aria-label="Dịch vụ gia tăng" allowClear placeholder="Tất cả" value={draft.vasServiceCode} options={[{ value: 'INSPECTION', label: 'Kiểm đếm (lịch sử)' }, { value: 'WOOD_PACKING', label: 'Đóng gỗ' }, { value: 'SHOCK_PROTECTION', label: 'Chống sốc' }]} onChange={v => update('vasServiceCode', v)} /></label>
        {select('cnWarehouseId', 'cnWarehouse', 'Kho Trung Quốc')}{select('routeId', 'route', 'Tuyến vận chuyển')}{select('partnerId', 'partner', 'Đối tác logistics')}
        {select('customerGroup', 'customerGroup', 'Nhóm khách hàng')}{select('customerId', 'customer', 'Khách hàng')}{select('paymentMethod', 'paymentMethod', 'Phương thức thanh toán')}
        <label className="bi-filter-field"><span>Trạng thái thanh toán</span><Select aria-label="Trạng thái thanh toán" allowClear placeholder="Tất cả" value={draft.paymentStatus} options={['waiting_payment', 'partial_paid', 'paid'].map(v => ({ value: v, label: label(v) }))} onChange={v => update('paymentStatus', v)} /></label>
        <label className="bi-filter-field"><span>Trạng thái giá vốn</span><Select aria-label="Trạng thái giá vốn" allowClear placeholder="Tất cả" value={draft.costStatus} options={['estimated', 'confirmed'].map(v => ({ value: v, label: label(v) }))} onChange={v => update('costStatus', v)} /></label>
        <label className="bi-filter-field"><span>Nhóm thời gian</span><Select aria-label="Nhóm thời gian" value={draft.groupBy} options={(['DAY', 'WEEK', 'MONTH', 'QUARTER', 'YEAR'] as RevenueGroupBy[]).map((v, i) => ({ value: v, label: ['Ngày', 'Tuần', 'Tháng', 'Quý', 'Năm'][i] }))} onChange={v => update('groupBy', v)} /></label>
        <label className="bi-filter-field"><span>Danh mục demo</span>
          <Select aria-label="Danh mục demo" value={draft.includeDemo === undefined ? 'default' : draft.includeDemo ? 'include' : 'exclude'}
            options={[{value:'default', label:'Theo hệ thống'}, {value:'include', label:'Bao gồm'}, {value:'exclude', label:'Loại trừ'}]}
            onChange={v => update('includeDemo', v === 'default' ? undefined : v === 'include')} />
        </label>
      </div>
    </div>}
    <div className="bi-filter-status"><Space size={6} wrap><Tag color={dirty ? 'gold' : 'blue'}>{dirty ? 'Có thay đổi chưa áp dụng' : 'Bộ lọc đã áp dụng'}</Tag><span>Đang xem: {dayjs(applied.dateFrom).format('DD/MM/YYYY')} – {dayjs(applied.dateTo).format('DD/MM/YYYY')}</span>{applied.includeDemo && <Tag color="gold">Có dữ liệu demo</Tag>}</Space><Button type="text" size="small" icon={<ReloadOutlined />} onClick={onReset}>Đặt lại</Button></div>
  </section>;
}
