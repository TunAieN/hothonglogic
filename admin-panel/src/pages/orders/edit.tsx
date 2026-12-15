import { UnsavedChangesNotifier } from '@refinedev/react-router';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useGetIdentity, useList, useOne, useUpdate, useWarnAboutChange, type HttpError } from '@refinedev/core';
import { Alert, App, Button, Card, Form, Input, Select, Spin, Tag, Timeline } from 'antd';
import { ArrowLeftOutlined, ClockCircleOutlined, FileTextOutlined, InboxOutlined, PaperClipOutlined, SaveOutlined, ShopOutlined, TruckOutlined } from '@ant-design/icons';
import { useNavigate, useParams } from 'react-router';
import type { Order as IOrder, Customer as ICustomer, OrderUpdateInput, User } from '../../shared/types';
import { CustomerPersonnelSection } from './components/CustomerPersonnelSection';
import { ReceiverInformationSection } from './components/ReceiverInformationSection';
import { ShippingInfoSection } from './components/ShippingInfoSection';
import { OrderEditProducts } from './components/OrderEditProducts';
import { getDefaultShippingEntry, parseOrderEditNote, serializeOrderEditNote } from './orderEditNoteMeta';
import { PACKAGING_TYPE_OPTIONS, SHIPPING_COMPANY_OPTIONS, SHIPPING_METHOD_OPTIONS, type OrderEditFormValues, type ShippingEntryFormValue } from './orderEditTypes';
import { cny, fromOrderItem, lineError, payload, vnd, splitSystemNote, refreshSourceReferences, type EditContext, type EditLine } from './orderEditDraft';
import { fetchEditContext, orderEditError } from './orderEditApi';
import './order-edit.css';
const normalizeStatus = (status?: string | null) => status?.trim().toLowerCase() ?? "";
const getDisplayStatusLabel = (status?: string) => {
    const normalized = normalizeStatus(status);
    switch (normalized) {
        case "awaiting_deposit":
            return "CHỜ ĐẶT CỌC";
        case "deposited":
            return "ĐÃ ĐẶT CỌC";
        case "purchasing":
            return "ĐANG ĐẶT HÀNG";
        case "awaiting_tracking":
            return "CHỜ MÃ VẬN ĐƠN";
        case "waiting_cn_warehouse":
            return "CHỜ KHO TQ NHẬN HÀNG";
        case "approved":
            return "ĐÃ DUYỆT";
        case "pending":
            return "CHỜ DUYỆT";
        case "cancelled":
            return "ĐÃ HỦY";
        case "rejected":
            return "ĐÃ TỪ CHỐI";
        case "shipped":
            return "ĐANG VẬN CHUYỂN";
        case "completed":
        case "delivered":
            return "HOÀN THÀNH";
        default:
            return "ĐANG XỬ LÝ";
    }
};
const formatDateTime = (value?: string | null) => {
    if (!value) {
        return "--";
    }
    const parsed = new Date(value);
    if (Number.isNaN(parsed.getTime())) {
        return "--";
    }
    return new Intl.DateTimeFormat("vi-VN", {
        day: "2-digit",
        month: "2-digit",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
    }).format(parsed);
};
const validateShippingEntries = (shippingEntries: ShippingEntryFormValue[]) => {
    const trackingNumbers = new Set<string>();
    shippingEntries.forEach((entry, entryIndex) => {
        const trackingCode = entry.trackingCode.trim().toUpperCase();
        if (!trackingCode) {
            throw new Error(`Mã vận đơn thứ ${entryIndex + 1} chưa được nhập.`);
        }
        if (trackingNumbers.has(trackingCode)) {
            throw new Error(`Mã vận đơn ${trackingCode} đang bị trùng trong cùng đơn hàng.`);
        }
        trackingNumbers.add(trackingCode);
    });
};
const mapCarrierToShippingCompany = (carrier?: string | null) => {
    const normalizedCarrier = carrier?.trim().toLowerCase();
    switch (normalizedCarrier) {
        case "vn express":
            return "vn-express";
        case "j&t express":
            return "jt-express";
        case "giao hang nhanh":
            return "ghn";
        case "dhl ecommerce":
            return "dhl";
        default:
            return "vn-express";
    }
};
const mapShippingCompanyToCarrier = (shippingCompany?: string) => {
    switch (shippingCompany) {
        case "jt-express":
            return "J&T Express";
        case "ghn":
            return "Giao Hang Nhanh";
        case "dhl":
            return "DHL eCommerce";
        case "vn-express":
        default:
            return "VN Express";
    }
};
const mapPackageToShippingEntry = (pkg: NonNullable<IOrder["cn_packages"]>[number], fallbackEntry?: ShippingEntryFormValue): ShippingEntryFormValue => ({
    // Backend expects OrderPackageInput.id to be the order_tracking id, not the cn_package id.
    packageId: pkg.order_tracking?.id ?? fallbackEntry?.packageId,
    trackingCode: pkg.tracking_number ?? "",
    parcelValue: pkg.declared_value ?? 0,
    shippingCompany: fallbackEntry?.shippingCompany ?? mapCarrierToShippingCompany(pkg.carrier),
    packagingType: fallbackEntry?.packagingType ?? "wooden-crating",
    packageNote: pkg.note ?? fallbackEntry?.packageNote ?? "",
    selectedItems: pkg.package_items?.map((packageItem) => ({
        orderItemId: packageItem.order_item_id,
        quantity: packageItem.quantity,
    })) ?? fallbackEntry?.selectedItems ?? [],
});
const mapTrackingToShippingEntry = (tracking: NonNullable<IOrder["order_trackings"]>[number], fallbackEntry?: ShippingEntryFormValue): ShippingEntryFormValue => ({
    packageId: tracking.id,
    trackingCode: tracking.tracking_number ?? "",
    parcelValue: tracking.declared_value ?? 0,
    shippingCompany: fallbackEntry?.shippingCompany ?? mapCarrierToShippingCompany(tracking.carrier),
    packagingType: fallbackEntry?.packagingType ?? "wooden-crating",
    packageNote: tracking.note ?? fallbackEntry?.packageNote ?? "",
    selectedItems: tracking.tracking_items?.map((trackingItem) => ({
        orderItemId: trackingItem.order_item_id,
        quantity: trackingItem.quantity,
    })) ?? fallbackEntry?.selectedItems ?? [],
});
const trackingPayload=(rows:ShippingEntryFormValue[])=>rows.map(row=>({id:row.packageId,tracking_number:row.trackingCode.trim(),declared_value:row.parcelValue ?? 0,carrier:mapShippingCompanyToCarrier(row.shippingCompany),note:row.packageNote?.trim() || null}));

export const OrderEdit = () => {
    const { id = '' } = useParams();
    const navigate = useNavigate();
    const { message } = App.useApp();
    const {setWarnWhen}=useWarnAboutChange();
    const [form] = Form.useForm<OrderEditFormValues>();
    const { data: identity } = useGetIdentity<User>();
    const { query } = useOne<IOrder>({ resource: 'orders', id, queryOptions: { enabled: Boolean(id) } });
    const { result: customersResult } = useList<ICustomer>({ resource: 'customers', pagination: { currentPage: 1, pageSize: 100 } });
    const { result: staffResult } = useList<IOrder>({ resource: 'orders', pagination: { currentPage: 1, pageSize: 100 } });
    const { mutateAsync: updateOrder } = useUpdate<IOrder, HttpError, OrderUpdateInput>();
    const order = query.data?.data;
    const [context, setContext] = useState<EditContext | null>(null);
    const [preview, setPreview] = useState<EditContext | null>(null);
    const [lines, setLines] = useState<EditLine[]>([]);
    const initialLines = useRef('');
    const systemNotePrefix = useRef('');
    const [dirty, setDirty] = useState(false);
    const dirtyRef = useRef(false);
    const [saving, setSaving] = useState(false);
    const saveLock = useRef(false);
    const [error, setError] = useState('');
    const [contextLoading, setContextLoading] = useState(false);
    const [previewLoading, setPreviewLoading] = useState(false);
    const [previewError, setPreviewError] = useState('');
    const [generation, setGeneration] = useState(0);
    const initialized = useRef('');
    const trackingBase=useRef('');
    const trackingRows=Form.useWatch('shippingEntries',{form,preserve:true});
    const loadContext = useCallback(async () => { setContextLoading(true); setError(''); try {
        const result = await fetchEditContext(id);
        setContext(result);
        setPreview(result);
        setGeneration(value => value + 1);
    }
    catch (e) {
        setContext(null);
        setError(orderEditError(e,'Không tải được quyền và dữ liệu chỉnh sửa. Vui lòng thử lại.'));
    }
    finally {
        setContextLoading(false);
    } }, [id]);
    useEffect(() => { initialized.current = ''; setDirty(false); void loadContext(); }, [loadContext, identity?.id]);
    useEffect(() => {
        if (!order || !context)
            return;
        const key = `${id}:${generation}`;
        if (initialized.current === key)
            return;
        initialized.current = key;
        const { meta, plainNote } = parseOrderEditNote(order.note);
        const systemNote = splitSystemNote(plainNote);
        systemNotePrefix.current = systemNote.prefix;
        const address = order.deliveryRequest?.address;
        form.setFieldsValue({ accountManagerId: order.accountManager?.id || meta.accountManagerId || order.creator?.id || identity?.id, customerId: order.customer_id || order.customer?.id, receiverName: address?.receiver_name || meta.receiverName || order.customer?.name || '', receiverPhone: address?.receiver_phone || meta.receiverPhone || order.customer?.phone || '', receiverAddress: address?.full_address || meta.receiverAddress || order.customer?.address || '', shippingMethod: meta.shippingMethod || undefined, shippingEntries: order.order_trackings?.length ? order.order_trackings.map((row, index) => mapTrackingToShippingEntry(row, meta.shippingEntries?.[index])) : order.cn_packages?.length ? order.cn_packages.map((row, index) => mapPackageToShippingEntry(row, meta.shippingEntries?.[index])) : meta.shippingEntries || [getDefaultShippingEntry()], note: systemNote.plain });
        trackingBase.current=JSON.stringify(trackingPayload(form.getFieldValue('shippingEntries') || []));
        const next = order.items.map(row => fromOrderItem(row, context));
        setLines(next);
        initialLines.current = JSON.stringify(next);
        setDirty(false);
    }, [order, context, id, generation, form, identity?.id]);
    useEffect(()=>{if(context?.tracking && trackingRows)setDirty(JSON.stringify(trackingPayload(trackingRows))!==trackingBase.current);},[trackingRows,context?.tracking]);
    useEffect(() => { dirtyRef.current = dirty; }, [dirty]);
    useEffect(()=>{setWarnWhen?.(dirty);return()=>setWarnWhen?.(false);},[dirty,setWarnWhen]);
    useEffect(()=>{
        // Keep the existing BrowserRouter and Refine notifier. Native Back/Forward
        // needs a capture listener because it does not call navigator.go().
        const index=window.history.state?.idx;
        if(typeof index!=='number')return;
        let restoring=false;
        const pop=(event:PopStateEvent)=>{
            if(restoring){restoring=false;event.stopImmediatePropagation();return;}
            if(!dirtyRef.current||typeof event.state?.idx!=='number')return;
            if(window.confirm('Đơn hàng có thay đổi chưa lưu. Rời khỏi trang?'))return;
            event.stopImmediatePropagation();restoring=true;
            window.history.go(index-event.state.idx);
        };
        window.addEventListener('popstate',pop,true);
        return()=>window.removeEventListener('popstate',pop,true);
    },[]);
    const productsChanged = JSON.stringify(lines) !== initialLines.current;
    useEffect(() => { if (!context || !productsChanged) {
        setPreview(context);
        setPreviewLoading(false);
        setPreviewError('');
        return;
    } if (lines.some(row => lineError(row))) {
        setPreview(null);
        setPreviewError('Cần hoàn thiện sản phẩm để tính phí dự kiến.');
        return;
    } let active = true; setPreview(null); setPreviewLoading(true); const timer = window.setTimeout(() => { fetchEditContext(id, lines.map(payload)).then(result => { if (active) {
        setPreview(result);
        setPreviewError('');
    } }).catch(e => { if (active)
        setPreviewError(orderEditError(e,'Không tính được phí dự kiến. Vui lòng thử lại.')); }).finally(() => { if (active)
        setPreviewLoading(false); }); }, 350); return () => { active = false; window.clearTimeout(timer); }; }, [context, id, lines, productsChanged]);
    const customers = customersResult?.data || [];
    const customerOptions = useMemo(() => { const rows = [...(customersResult?.data || [])]; if (order?.customer && !rows.some(row => row.id === order.customer.id))
        rows.unshift(order.customer); return rows.map(row => ({ value: row.id, label: `${row.code || ''} ${row.name}${row.phone ? ` · ${row.phone}` : ''}` })); }, [customersResult?.data, order?.customer]);
    const staffOptions = useMemo(() => { const rows = new Map<string, {
        value: string;
        label: string;
    }>(); for (const user of [order?.accountManager, order?.creator, identity, ...(staffResult?.data || []).flatMap(row => [row.creator, row.accountManager])])
        if (user)
            rows.set(user.id, { value: user.id, label: user.name }); return [...rows.values()]; }, [order?.accountManager, order?.creator, identity, staffResult?.data]);
    const changeLines = (next: EditLine[]) => { setLines(refreshSourceReferences(next)); setDirty(true); setError(''); };
    const save = async (values: OrderEditFormValues) => { if (saveLock.current || !order || !context || (!context.core && !context.tracking))
        return; saveLock.current = true; setSaving(true); setError('');
        values={...values,...form.getFieldsValue(true)};
        try {
        const input: OrderUpdateInput = { expected_revision: context.revision };
        if (context.core) {
            Object.assign(input, { customer_id: values.customerId, account_manager_id: values.accountManagerId, note: systemNotePrefix.current + serializeOrderEditNote(values) });
            if (productsChanged) {
                if (!context.products)
                    throw new Error('Sản phẩm đã khóa chỉnh sửa.');
                if (!lines.length)
                    throw new Error('Đơn hàng phải có ít nhất một sản phẩm.');
                const invalid = lines.map(lineError).find(Boolean);
                if (invalid)
                    throw new Error(invalid);
                input.items = lines.map(payload);
            }
        }
        else {
            const entries=values.shippingEntries ?? form.getFieldValue('shippingEntries');
            if(!Array.isArray(entries))throw new Error('Chưa tải được danh sách mã vận đơn. Vui lòng thử lại.');
            validateShippingEntries(entries);
            input.packages = trackingPayload(entries);
        }
        const result = await updateOrder({ resource: 'orders', id: order.id, values: input });
        if (!result.data)
            throw new Error('Máy chủ chưa trả lại đơn hàng đã lưu.');
        setDirty(false);
        dirtyRef.current = false;
        message.success('Đơn hàng đã được cập nhật.');
        await query.refetch();
        await loadContext();
    }
    catch (e) {
        setError(orderEditError(e,'Không cập nhật được đơn hàng. Bản nháp vẫn được giữ nguyên.'));
    }
    finally {
        saveLock.current = false;
        setSaving(false);
    } };
    const back=()=>navigate(`/orders/show/${id}`);
    const total = lines.reduce((sum, row) => sum + (Number.isFinite(row.price_cny) ? Math.round(row.price_cny * 100) * row.quantity : 0), 0) / 100;
    const known = lines.length > 0 && lines.every(row => Number.isFinite(row.price_cny));
    const ready=Boolean(context&&initialized.current===`${id}:${generation}`);
    const canSave = Boolean(ready && context && (context.core || context.tracking));
    return <div className="order-edit-workspace"><UnsavedChangesNotifier message="Đơn hàng có thay đổi chưa lưu. Rời khỏi trang?"/><Spin spinning={query.isLoading || contextLoading || Boolean(context&&!ready)}><header className="oe-header"><Button aria-label="Quay lại chi tiết đơn" icon={<ArrowLeftOutlined />} onClick={back}/><div><h1>Sửa đơn hàng #{id}</h1><p>Mã đơn: {order?.order_code || '—'} <span>·</span> Ngày tạo: {formatDateTime(order?.created_at)} <span>·</span> Trạng thái: <Tag color="gold">{getDisplayStatusLabel(order?.status)}</Tag></p></div></header>
 {query.isError && <Alert type="error" title="Không tải được đơn hàng" action={<Button onClick={() => void query.refetch()}>Thử lại</Button>}/>}{error && <Alert type="error" showIcon title={error} action={!context ? <Button onClick={() => void loadContext()}>Thử lại</Button> : undefined}/>}
 <div className="oe-metrics">{[{ icon: <FileTextOutlined />, label: 'Trạng thái', value: getDisplayStatusLabel(order?.status) }, { icon: <ShopOutlined />, label: context?.rate_locked ? 'Tỷ giá đã chốt' : 'Tỷ giá tham khảo', value: vnd(context?.rate) }, { icon: <InboxOutlined />, label: 'Sản phẩm', value: `${lines.length} dòng · ${lines.reduce((sum, row) => sum + row.quantity, 0)} sản phẩm` }, { icon: <ShopOutlined />, label: 'Tiền hàng', value: cny(known ? total : null) }].map(metric => <div key={metric.label}><i>{metric.icon}</i><section><small>{metric.label}</small><strong>{metric.value}</strong></section></div>)}</div>
 {!canSave && context && <Alert type="info" showIcon title="Đơn hàng đang ở chế độ chỉ xem" description="Quyền và trạng thái hiện tại không cho phép lưu thay đổi từ màn hình này."/>}
 <Form form={form} layout="vertical" onFinish={save} onValuesChange={changed => { setDirty(true); if (changed.customerId && !context?.receiver_locked) {
        const customer = customers.find(row => row.id === changed.customerId);
        if (customer)
            form.setFieldsValue({ receiverName: customer.name || '', receiverPhone: customer.phone || '', receiverAddress: customer.address || '' });
    } }}>
 <div className="oe-layout"><main><CustomerPersonnelSection customerOptions={customerOptions} staffOptions={staffOptions} disabled={!context?.core || !ready || saving}/><OrderEditProducts lines={lines} disabled={!context?.products || !ready} busy={saving} exchangeRate={context?.rate} onChange={changeLines}/>
 {context?.receiver_locked ? <Card className="oe-card" title="Thông tin người nhận"><Alert type="info" title="Địa chỉ giao nhận đã được ghi nhận" description="Thay đổi giao nhận qua luồng nghiệp vụ tương ứng; trang sửa đơn giữ nguyên snapshot."/><p>{order?.deliveryRequest?.address?.receiver_name} · {order?.deliveryRequest?.address?.receiver_phone}</p><p>{order?.deliveryRequest?.address?.full_address}</p></Card> : <ReceiverInformationSection hideShippingMethod shippingMethodOptions={SHIPPING_METHOD_OPTIONS} disabled={!context?.core || !ready || saving}/>}
 <Card className="oe-card" title={<><TruckOutlined /> Dịch vụ & vận chuyển</>}><p><strong>{context?.shipping?.service?.name || 'Chưa chọn dịch vụ Trung–Việt'}</strong>{context?.shipping?.route_name?` · ${context.shipping.route_name}`:''}</p><p>{order?.creation_source === 'customer_portal' ? 'Yêu cầu mua hộ từ khách hàng' : 'Đơn hàng do nhân viên tạo'}</p>{!context?.shipping && <Form.Item name="shippingMethod" label="Phương thức vận chuyển (ghi chú nội bộ)"><Select placeholder="Chưa có ghi chú vận chuyển" disabled={!context?.core || !ready || saving} options={SHIPPING_METHOD_OPTIONS}/></Form.Item>}<small className="oe-muted">Lựa chọn này không thay đổi dịch vụ xuất kho, giá vận chuyển hoặc phương thức thanh toán.</small></Card>
 <ShippingInfoSection disabled={!context?.tracking || !ready || saving} orderItems={order?.items || []} packagingTypeOptions={PACKAGING_TYPE_OPTIONS} shippingCompanyOptions={SHIPPING_COMPANY_OPTIONS}/></main>
 <aside><Card className="oe-card oe-summary" title={<><FileTextOutlined /> Tóm tắt đơn hàng</>}><dl><div><dt>Tiền hàng</dt><dd>{cny(known ? total : null)}</dd></div><div><dt>Quy đổi tham khảo</dt><dd>{previewLoading ? 'Đang tính…' : vnd(preview?.total_vnd)}</dd></div><div><dt>Phí mua hộ</dt><dd>{previewLoading ? 'Đang tính…' : preview?.fee.final_amount_vnd != null ? vnd(preview.fee.final_amount_vnd) : preview?.fee.message || 'Chưa xác định'}</dd></div><div><dt>Chính sách phí</dt><dd>{preview?.fee.status === 'estimated' ? 'Dự kiến' : preview?.fee.status === 'confirmed' ? 'Đã xác nhận' : preview?.fee.status === 'not_applicable' ? 'Không áp dụng' : preview?.fee.status === 'cancelled' ? 'Đã hủy' : 'Chưa xác định'}</dd></div><div><dt>Tiền đặt cọc</dt><dd>{order?.depositVoucher ? vnd(order.deposit_amount_vnd) : 'Chưa phát hành'}</dd></div></dl>{previewError && <Alert type="warning" title={previewError} action={<Button size="small" onClick={() => setLines([...lines])}>Thử lại</Button>}/>}<Button block type="primary" htmlType="submit" icon={<SaveOutlined />} loading={saving} disabled={!canSave || !dirty}>Cập nhật đơn hàng</Button><small className="oe-muted">{dirty ? 'Có thay đổi chưa lưu' : 'Thông tin đã lưu trên hệ thống'}</small></Card>
 <Card className="oe-card" title={<><PaperClipOutlined /> Ghi chú & Tệp đính kèm</>}><Form.Item name="note" label="Ghi chú nội bộ"><Input.TextArea disabled={!context?.core || !ready || saving} autoSize={{ minRows: 4, maxRows: 10 }}/></Form.Item><Alert type="info" title="Tệp đính kèm" description="Tệp đính kèm chưa được hỗ trợ trên trang sửa đơn."/></Card>
 <Card className="oe-card" title={<><ClockCircleOutlined /> Lịch sử chỉnh sửa</>}>{context?.history.length ? <Timeline items={context.history.map((row, index) => ({ color: index === 0 ? 'blue' : 'gray', content: <div><strong>{row.action === 'order_updated' ? 'Cập nhật thông tin đơn hàng' : row.action === 'order_deposit_setup' ? 'Thiết lập yêu cầu đặt cọc' : row.action === 'order_confirmed' ? 'Xác nhận và tiếp nhận đơn' : row.action}</strong><p className="oe-muted">{row.name || 'Hệ thống'} · {formatDateTime(row.at)}</p></div> }))}/> : <p className="oe-muted">Chưa có lịch sử được phép xem.</p>}</Card></aside></div></Form></Spin></div>;
};
