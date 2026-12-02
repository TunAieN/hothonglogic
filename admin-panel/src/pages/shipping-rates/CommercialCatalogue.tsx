import { useState } from 'react';
import { Alert, Button, Form, Input, InputNumber, Popconfirm, Select, Typography, message } from 'antd';
import { workspaceRequest } from './workspace-api';
import type { CommercialReadiness } from './workspace-api';

type Proposal={configuration:Record<string,unknown>;notice:string;write_performed:false};
export function CommercialCatalogue({data,onSaved}:{data:CommercialReadiness;onSaved:()=>Promise<void>}) {
  const [form]=Form.useForm();
  const values=Form.useWatch(v=>v,form);
  const key=JSON.stringify(values);
  const [draft,setDraft]=useState<{key:string;proposal:Proposal}>();
  const [busy,setBusy]=useState(false),[error,setError]=useState('');
  const current=draft?.key===key?draft.proposal:undefined;
  const preview=async()=>{
    const input=await form.validateFields().catch(()=>null);if(!input)return;
    setError('');setBusy(true);
    try{setDraft({key,proposal:await workspaceRequest<Proposal>('preview-catalogue',input)});}
    catch(e){setError(e instanceof Error?e.message:'Không thể xem trước danh mục');}finally{setBusy(false);}
  };
  const save=async()=>{
    if(!current)return;setBusy(true);setError('');
    try{await workspaceRequest('save-catalogue',{...current.configuration,approved:true});message.success('Đã tạo danh mục được duyệt; chưa tạo giá bán.');setDraft(undefined);form.resetFields();await onSaved();}
    catch(e){setError(e instanceof Error?e.message:'Không thể lưu danh mục');}finally{setBusy(false);}
  };
  return <section style={{marginTop:24}}><Typography.Title level={4}>Soạn danh mục thương mại thật</Typography.Title>
    <Alert type="info" showIcon title="Tái sử dụng danh mục service, tuyến, đối tác và offering hiện có" description="Chọn lại danh mục thật hoặc đề xuất bản mới. Không sửa cờ DEMO hay danh mục cũ. Chỉ bước xác nhận Lưu mới ghi dữ liệu; chưa có giá bán thì chưa thể tính cước khách hàng."/>
    <Form form={form} layout="vertical" style={{marginTop:16}}>
      <Form.Item name="existing_service_id" label="Dịch vụ thương mại đã có"><Select allowClear placeholder="Để trống để tạo dịch vụ mới" options={data.catalogues.services.filter(s=>!s.is_demo).map(s=>({value:s.id,label:s.name}))}/></Form.Item>
      {!values?.existing_service_id && <><div className="rate-form-grid"><Form.Item name="service_code" label="Mã dịch vụ mới" rules={[{required:true}]}><Input placeholder="Mã duy nhất, không dấu"/></Form.Item><Form.Item name="service_name" label="Tên dịch vụ mới" rules={[{required:true}]}><Input placeholder="Tiêu chuẩn hoặc Nhanh theo quyết định"/></Form.Item><Form.Item name="eta_min_days" label="ETA tối thiểu (ngày)" rules={[{required:true}]}><InputNumber min={1} precision={0}/></Form.Item><Form.Item name="eta_max_days" label="ETA tối đa (ngày)" rules={[{required:true}]}><InputNumber min={1} precision={0}/></Form.Item></div></>}
      <Form.Item name="existing_route_id" label="Tuyến thương mại đã có"><Select allowClear placeholder="Để trống để tạo tuyến mới" options={data.catalogues.routes.filter(r=>!r.is_demo).map(r=>({value:r.id,label:r.name}))}/></Form.Item>
      {!values?.existing_route_id && <div className="rate-form-grid"><Form.Item name="route_code" label="Mã tuyến mới" rules={[{required:true}]}><Input/></Form.Item><Form.Item name="route_name" label="Tên tuyến mới" rules={[{required:true}]}><Input/></Form.Item><Form.Item name="cn_warehouse_id" label="Kho Trung Quốc thực tế" rules={[{required:true}]}><Select options={(data.cn_warehouses??[]).map(w=>({value:w.id,label:w.name}))}/></Form.Item><Form.Item name="vn_warehouse_id" label="Kho nhận Việt Nam thực tế" rules={[{required:true}]}><Select options={data.warehouses.map(w=>({value:w.id,label:w.name}))}/></Form.Item></div>}
      <Form.Item name="partner_id" label="Đối tác thương mại thực hiện tuyến"><Select allowClear placeholder="Chọn đối tác thật hoặc đề xuất đối tác mới" options={(data.partners??[]).map(p=>({value:p.id,label:`${p.name} (${p.code})`}))}/></Form.Item>
      {!values?.partner_id && <div className="rate-form-grid"><Form.Item name="partner_code" label="Mã đối tác thực tế mới" rules={[{required:true}]}><Input/></Form.Item><Form.Item name="partner_name" label="Tên đối tác thực tế mới" rules={[{required:true}]}><Input/></Form.Item></div>}
    </Form>
    <Button loading={busy} onClick={()=>void preview()}>Xem trước danh mục chưa lưu</Button>
    {error && <Alert style={{marginTop:12}} type="error" title={error}/>}
    {current && <><p>{current.notice}</p><Input.TextArea aria-label="Danh mục thương mại để duyệt" readOnly autoSize={{minRows:6,maxRows:14}} value={JSON.stringify(current,null,2)}/>{data.can_write && <Popconfirm title="Lưu danh mục thương mại đã duyệt?" description="Tạo service/tuyến/đối tác mới nếu được đề xuất và bật offering trên database đang kết nối. Không tạo biểu phí. Chỉ xác nhận sau khi đã duyệt riêng." onConfirm={()=>void save()}><Button style={{marginTop:12}} loading={busy}>Lưu danh mục đã duyệt</Button></Popconfirm>}</>}
  </section>;
}
