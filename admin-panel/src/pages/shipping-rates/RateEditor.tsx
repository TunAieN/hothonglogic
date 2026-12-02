import { useState } from 'react';
import { Alert, Button, DatePicker, Drawer, Form, Input, InputNumber, Select, Space, Typography, message } from 'antd';
import { DeleteOutlined, PlusOutlined } from '@ant-design/icons';
import dayjs from 'dayjs';
import type { Band, Rate, Workspace, DraftPreview } from './workspace-api';
import { workspaceRequest } from './workspace-api';

export function RateEditor({ data, initialKind, rate, clone, onClose, onSaved }: { data: Workspace; initialKind: string; rate?: Rate; clone?: boolean; onClose: () => void; onSaved: () => Promise<void> }) {
  const [form] = Form.useForm();
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [preview,setPreview]=useState<{key:string;result:DraftPreview}>();
  const [previewing,setPreviewing]=useState(false);
  const [scenario,setScenario]=useState({weight:10,service_type:'purchase',product_price_cny:undefined as number|undefined,quantity:1,delivery_method:'pickup'});
  const watched=Form.useWatch(values=>values,form);
  const [bands, setBands] = useState<Band[]>(rate?.details.map(b => ({ ...b })) ?? [{ min_weight: 0.001, max_weight: null, price: 0, price_type: 'per_kg' }]);
  const kind = Form.useWatch('kind', form) ?? rate?.kind ?? initialKind;
  const service = Form.useWatch('service_id', form);
  const route = Form.useWatch('route_id', form);
  const cost = kind === 'partner';
  const previewKey=JSON.stringify([watched,bands,scenario]);
  const currentPreview=preview?.key===previewKey?preview.result:undefined;
  const draftPayload=(values: {effective_from:dayjs.Dayjs;effective_to?:dayjs.Dayjs;[key:string]:unknown})=>({...values,effective_from:values.effective_from.format('YYYY-MM-DD'),effective_to:values.effective_to?.format('YYYY-MM-DD')??null,details:bands,...scenario});
  const previewDraft=async()=>{
    const values=await form.validateFields().catch(()=>null);if(!values)return;
    setError('');setPreviewing(true);
    try{const result=await workspaceRequest<DraftPreview>('preview-draft',draftPayload(values));setPreview({key:previewKey,result});}
    catch(e){setError(e instanceof Error?e.message:'Không thể xem trước');}
    finally{setPreviewing(false);}
  };
  const changeBand = (i: number, values: Partial<Band>) => setBands(rows => rows.map((b,j) => i === j ? { ...b, ...values } : b));
  const submit = async () => {
    const values = await form.validateFields().catch(() => null); if (!values) return;
    if(!cost && !currentPreview){setError('Hãy xem trước đúng bản hiện tại trước khi lưu.');return;}
    if(!cost && values.status==='active' && currentPreview && !currentPreview.eligible_catalogue){setError('Chưa thể kích hoạt: cần danh mục thương mại không DEMO. Có thể lưu bản chưa áp dụng sau khi duyệt.');return;}
    setError(''); setSaving(true);
    try {
      await workspaceRequest('save', { ...values, ...(rate ? { [clone ? 'source_id' : 'id']: rate.id } : {}),
        effective_from: values.effective_from.format('YYYY-MM-DD'), effective_to: values.effective_to?.format('YYYY-MM-DD') ?? null,
        currency: cost ? values.currency : 'VND', warehouse_id: cost ? null : values.warehouse_id ?? null,
        offering_id: cost ? values.offering_id : null, customer_type: cost ? null : values.customer_type ?? null,
        note: cost ? null : values.note ?? null, details: bands.map(({ min_weight,max_weight,price,price_type,description }) => ({min_weight,max_weight,price,price_type,description})),
      });
      message.success(clone ? 'Đã tạo phiên bản giá mới.' : 'Đã lưu bảng giá.'); await onSaved();
    } catch (e) { setError(e instanceof Error ? e.message : 'Không thể lưu bảng giá'); }
    finally { setSaving(false); }
  };
  return <Drawer open title={clone ? 'Tạo phiên bản giá mới' : rate ? 'Chỉnh sửa bảng giá' : 'Tạo bảng giá'} size={720} onClose={onClose} footer={<Space style={{float:'right'}}><Button onClick={onClose}>Hủy</Button><Button type="primary" loading={saving} onClick={() => void submit()}>Lưu bảng giá</Button></Space>}>
    <Alert style={{marginBottom:16}} type="info" showIcon title="Xem trước không ghi dữ liệu. Lưu bảng giá là thao tác ghi cần duyệt riêng."/>
    {error && <Alert style={{marginBottom:16}} type="error" showIcon title={error} />}
    {clone && <Alert style={{marginBottom:16}} type="info" showIcon title="Giữ nguyên giá và chứng từ lịch sử" description="Phiên bản active cần bắt đầu trong tương lai. Hiệu lực bảng nguồn sẽ kết thúc trước ngày đó; các mức giá và snapshot cũ được giữ nguyên." />}
    <Form form={form} layout="vertical" initialValues={{ ...rate, kind: rate?.kind ?? initialKind, name: clone ? `${rate?.name} — phiên bản mới` : rate?.name,
      status: clone ? 'inactive' : rate?.status ?? 'inactive', currency: rate?.currency ?? 'VND', calculation_method: rate?.calculation_method ?? 'progressive',
      pricing_basis: rate?.pricing_basis ?? 'batch_chargeable_weight', effective_from: clone ? dayjs().add(1,'day') : rate?.effective_from ? dayjs(rate.effective_from) : dayjs(), effective_to: clone ? null : rate?.effective_to ? dayjs(rate.effective_to) : null,
    }}>
      <Form.Item name="kind" label="Loại bảng giá" rules={[{required:true}]}><Select disabled={!!rate} options={[{value:'retail',label:'Giá bán khách hàng'},...(data.can_cost ? [{value:'partner',label:'Giá vốn đối tác'}] : [])]} onChange={k => { setBands([{min_weight:k === 'partner' ? 0 : 0.001,max_weight:null,price:0,price_type:'per_kg'}]); form.setFieldsValue({currency:'VND'}); }} /></Form.Item>
      <Form.Item name="name" label="Tên bảng giá" rules={[{required:true, whitespace:true,max:150}]}><Input placeholder="Nhập tên dễ nhận biết" /></Form.Item>
      <div className="rate-form-grid"><Form.Item name="service_id" label="Dịch vụ" rules={[{required:true}]}><Select disabled={!!clone} options={data.services.map(s=>({value:s.id,label:`${s.name}${s.is_demo?' · DEMO':''}`}))} onChange={() => form.setFieldValue('offering_id',undefined)} /></Form.Item><Form.Item name="route_id" label="Tuyến vận chuyển" rules={[{required:true}]}><Select disabled={!!clone} options={data.routes.map(s=>({value:s.id,label:`${s.name}${s.is_demo?' · DEMO':''}`}))} onChange={() => form.setFieldsValue({offering_id:undefined,warehouse_id:null})} /></Form.Item></div>
      {cost ? <><Form.Item name="offering_id" label="Đối tác cung cấp dịch vụ trên tuyến" rules={[{required:true}]}><Select disabled={!!clone} placeholder="Chọn dịch vụ và tuyến trước" options={data.offerings.filter(o=>o.service_id === service && o.route_id === route).map(o=>({value:o.id,label:`${o.partner.name} (${o.partner.code})`}))} /></Form.Item><Form.Item name="pricing_basis" label="Cách tính cân của lô" rules={[{required:true}]}><Select options={[{value:'batch_chargeable_weight',label:'Lớn hơn giữa cân thực tế và cân quy đổi'},{value:'batch_actual_weight',label:'Cân thực tế của lô'},{value:'batch_goods_weight',label:'Cân hàng, trừ vật liệu đóng gói'}]} /></Form.Item></> : <div className="rate-form-grid"><Form.Item name="customer_type" label="Nhóm khách hàng"><Select disabled={!!clone} allowClear placeholder="Tất cả khách hàng" options={data.customer_groups.map(g=>({value:g,label:g}))} /></Form.Item><Form.Item name="warehouse_id" label="Kho áp dụng"><Select disabled={!!clone} allowClear placeholder="Tất cả kho của tuyến" options={data.routes.filter(r=>r.id === route).map(r=>({value:r.vn_warehouse_id,label:`Kho nhận · ${r.name}`}))} /></Form.Item></div>}
      <div className="rate-form-grid"><Form.Item name="currency" label="Đơn vị tiền" rules={[{required:true}]}><Select disabled={!cost} options={(cost ? ['VND','CNY'] : ['VND']).map(value=>({value,label:value}))} /></Form.Item><Form.Item name="calculation_method" label="Phương pháp tính" rules={[{required:true}]}><Select options={[{value:'progressive',label:'Lũy tiến theo bậc cân'},{value:'whole_weight',label:'Toàn bộ khối lượng'}]} /></Form.Item><Form.Item name="effective_from" label="Ngày bắt đầu" rules={[{required:true}]}><DatePicker format="DD/MM/YYYY" /></Form.Item><Form.Item name="effective_to" label="Ngày kết thúc"><DatePicker format="DD/MM/YYYY" placeholder="Không giới hạn" /></Form.Item></div>
      <Form.Item name="status" label="Trạng thái" rules={[{required:true}]}><Select options={[{value:'inactive',label:'Chưa áp dụng'},{value:'active',label:'Đang áp dụng'}]} /></Form.Item>
      {!cost && <Form.Item name="note" label="Ghi chú"><Input.TextArea rows={2} maxLength={2000} /></Form.Item>}
    </Form>
    <div className="rate-band-header"><Typography.Title level={5}>Khung cân và đơn giá</Typography.Title><Button icon={<PlusOutlined />} onClick={() => {const last=bands[bands.length-1];if (last?.max_weight == null) { message.info('Nhập cận trên của khung cuối trước khi thêm khung.'); return; } setBands([...bands,{min_weight: Number(last.max_weight)+(cost?0:0.001),max_weight:null,price:0,price_type:'per_kg'}]);}}>Thêm khung</Button></div>
    <Typography.Paragraph type="secondary">{cost ? 'Cận dưới loại trừ: (0; 5], (5; 20]…' : 'Cận dưới bao gồm: 0,001–5; 5,001–20…'} Khung cuối để trống cận trên nếu không giới hạn.</Typography.Paragraph>
    {bands.map((b,i) => <div className="rate-band-row" key={i}>
      <label>Từ kg<InputNumber aria-label={`Từ kg khung ${i+1}`} min={0} precision={3} value={Number(b.min_weight)} onChange={v=>changeBand(i,{min_weight:v ?? 0})} /></label>
      <label>Đến kg<InputNumber aria-label={`Đến kg khung ${i+1}`} min={0} precision={3} value={b.max_weight == null ? null : Number(b.max_weight)} placeholder="Không giới hạn" onChange={v=>changeBand(i,{max_weight:v})} /></label>
      <label>Đơn giá<InputNumber aria-label={`Đơn giá khung ${i+1}`} min={0.01} precision={2} value={Number(b.price)} onChange={v=>changeBand(i,{price:v ?? 0})} /></label>
      <label>Kiểu giá<Select aria-label={`Kiểu giá khung ${i+1}`} value={b.price_type} options={[{value:'per_kg',label:'Theo kg'},...(!cost ? [{value:'fixed',label:'Cố định'}] : [])]} onChange={v=>changeBand(i,{price_type:v})} /></label>
      <Button aria-label={`Xóa khung ${i+1}`} danger type="text" disabled={bands.length===1} icon={<DeleteOutlined />} onClick={()=>setBands(bands.filter((_,j)=>j!==i))} />
    </div>)}
    {!cost && <>
      <Typography.Title level={4}>Xem trước bản chưa lưu</Typography.Title>
      <Typography.Paragraph type="secondary">Không cần tạo bảng giá nháp trong database. Dùng đúng engine tính cước; kết quả mất hiệu lực khi bạn sửa cấu hình.</Typography.Paragraph>
      <div className="rate-form-grid">
        <label>Loại đơn<Select aria-label="Loại đơn xem trước" value={scenario.service_type} options={[{value:'purchase',label:'Mua hộ'},{value:'consignment',label:'Ký gửi'}]} onChange={v=>setScenario(s=>({...s,service_type:v}))}/></label>
        <label>Cân tính phí (kg)<InputNumber aria-label="Cân xem trước" min={0.001} max={100000} value={scenario.weight} onChange={v=>setScenario(s=>({...s,weight:v??0}))}/></label>
        {scenario.service_type==='purchase' && <><label>Giá sản phẩm (CNY)<InputNumber aria-label="Giá CNY xem trước" min={0.01} max={9999999.99} value={scenario.product_price_cny} onChange={v=>setScenario(s=>({...s,product_price_cny:v??undefined}))}/></label><label>Số lượng<InputNumber aria-label="Số lượng xem trước" min={1} max={1000} precision={0} value={scenario.quantity} onChange={v=>setScenario(s=>({...s,quantity:v??1}))}/></label></>}
        <label>Nhận hàng<Select aria-label="Nhận hàng xem trước" value={scenario.delivery_method} options={[{value:'pickup',label:'Nhận tại kho'},{value:'delivery',label:'Giao tận nhà · xác nhận phí trên phiếu'}]} onChange={v=>setScenario(s=>({...s,delivery_method:v}))}/></label>
      </div>
      <Button style={{marginTop:16}} loading={previewing} onClick={()=>void previewDraft()}>Xem trước bản chưa lưu</Button>
      {currentPreview && <div className="rate-quote-result">
        <Alert type="info" title={currentPreview.notice}/>
        {currentPreview.activation_warnings.map(w=><Alert key={w} type="warning" style={{marginTop:8}} title={w}/>)}
        {currentPreview.lines.map(line=><p key={line.code}>{line.label}: <strong>{line.amount_vnd.toLocaleString('vi-VN')} đ</strong></p>)}
        <div className="rate-quote-total"><span>Tổng khoản đã xác định</span><strong>{currentPreview.known_total_vnd.toLocaleString('vi-VN')} đ</strong></div>
        <Typography.Title level={5}>Các khoản chờ xác nhận</Typography.Title><ul>{currentPreview.missing_charges.map(s=><li key={s}>{s}</li>)}</ul>
        <Typography.Paragraph>Phí mua hộ xác nhận riêng theo đơn; phí giao nội địa xác nhận trên phiếu giao. Không tự thu % hoặc tổng GHN.</Typography.Paragraph>
        <Typography.Title level={5}>Bản cấu hình để duyệt</Typography.Title><Input.TextArea aria-label="Bản giá để duyệt" readOnly autoSize={{minRows:6,maxRows:14}} value={JSON.stringify({configuration:currentPreview.configuration,policy:{purchase_fee:'manual_confirmation',domestic_fee:'manual_confirmation_on_delivery_voucher'},preview:currentPreview},null,2)}/>
      </div>}
    </>}
  </Drawer>;
}
