import { FeeTiers, type Tier } from '../orders/components/FeeTiers';
import { useEffect, useState } from 'react';
import { Alert, Button, Drawer, Form, Input, InputNumber, Popconfirm, Space, Table, Tag, Typography, message } from 'antd';
import { feeRequest } from './purchaseFeeApi';

type Band = { amount_from_vnd: number; amount_to_vnd: number | null; percentage: string | number };
type Card = { calculation_method: string; id: number; name: string; version: number; status: string; effective_from: string; effective_to: string | null; details: Band[] };
type Workspace = { enabled: boolean; installed: boolean; can_edit: boolean; can_publish: boolean; cards: Card[]; audit: {id:number;action:string;entity_id:string;created_at:string}[] };
const money = (v: number) => `${Number(v).toLocaleString('vi-VN')} đ`;
export function PurchaseFeeTab() {
  const [workspace, setWorkspace] = useState<Workspace>();
  const [error, setError] = useState('');
  const [editing, setEditing] = useState(false);
  const [busy, setBusy] = useState(false);
  const [preview, setPreview] = useState<{card?:Card; amount?:number; tiers?:Tier[]; result?:number}>({});
  const [form] = Form.useForm();
  const load = async () => { try { setWorkspace(await feeRequest<Workspace>()); setError(''); } catch(e) {setError((e as Error).message);} };
  useEffect(() => {void load();}, []);
  const open = (card?: Card, clone = false) => {
    form.resetFields(); form.setFieldsValue(card ? {...card, id:clone ? undefined : card.id, effective_from:card.effective_from.slice(0,19).replace('T',' '), effective_to:card.effective_to?.slice(0,19).replace('T',' ') || null} : {name:'Phí mua hộ',effective_from:new Date().toISOString().slice(0,19).replace('T',' '),details:[]}); setEditing(true);
  };
  const save = async () => {
    const values = await form.validateFields().catch(()=>null); if (!values) return;
    setBusy(true); try {await feeRequest('save', values); setEditing(false); message.success('Đã lưu và kiểm tra bậc giá.'); await load();} catch(e) {message.error((e as Error).message);} finally {setBusy(false);}
  };
  const transition = async (card:Card, action:string) => {setBusy(true); try {await feeRequest(`${card.id}/transition`,{action}); await load();} catch(e) {message.error((e as Error).message);} finally {setBusy(false);} };
  return <section style={{padding:24, color:'#142c4d'}} aria-label="Quản lý phí mua hộ">
    <Typography.Title level={4}>Phí dịch vụ mua hộ</Typography.Title>
    <p>Phiên bản mới · Phí mua hộ được tính lũy tiến từng phần theo giá trị tiền hàng của đơn. Mỗi phần giá trị được áp dụng mức phí tương ứng với từng bậc. Đơn đã khóa giữ nguyên biểu phí.</p>
    {error && <Alert type="error" title={error} />}
    {workspace && <Alert type={workspace.enabled ? 'info' : 'warning'} showIcon title={workspace.enabled ? 'Đang tiếp nhận đơn áp dụng chính sách mới' : 'Chưa kích hoạt thu phí cho đơn mới'} description="Đơn cũ không được tự bổ sung phí. Tiền đặt cọc tiếp tục tính trên tiền hàng." />}
    <Space style={{margin:'16px 0'}}><Button onClick={()=>void load()}>Tải lại</Button>{workspace?.can_edit && workspace.installed && <Button type="primary" onClick={()=>open()}>Tạo phiên bản</Button>}</Space>
    <Table rowKey="id" scroll={{x:850}} dataSource={workspace?.cards || []} columns={[
      {title:'Bảng giá',dataIndex:'name'}, {title:'Phiên bản',dataIndex:'version'}, {title:'Phương pháp',dataIndex:'calculation_method',render:v=>v==='progressive_tier'?'Lũy tiến từng phần':'Một tỷ lệ toàn đơn'}, {title:'Hiệu lực từ (UTC)',dataIndex:'effective_from',render:v=>String(v).replace('T',' ').slice(0,19)},
      {title:'Trạng thái',dataIndex:'status',render:v=><Tag color={v==='published'?'blue':'default'}>{({draft:'Bản nháp',published:'Đã công bố',retired:'Ngừng áp dụng'} as Record<string,string>)[v] || v}</Tag>},
      {title:'Thao tác',render:(_,card:Card)=><Space wrap><Button onClick={()=>setPreview({card,amount:0})}>Chi tiết / Tính thử</Button>{workspace?.can_edit && <><Button onClick={()=>open(card,true)}>Phiên bản mới</Button>{card.status==='draft' && <Button onClick={()=>open(card)}>Sửa nháp</Button>}</>}{workspace?.can_publish && card.status!=='retired' && <Popconfirm title={card.status==='draft'?'Công bố bảng giá?':'Ngừng áp dụng cho xác nhận mới?'} onConfirm={()=>transition(card,card.status==='draft'?'publish':'retire')}><Button loading={busy}>{card.status==='draft'?'Công bố':'Ngừng áp dụng'}</Button></Popconfirm>}</Space>},
    ]} />
    <Typography.Title level={5}>Nhật ký phiên bản</Typography.Title>
    <Table size="small" rowKey="id" dataSource={workspace?.audit || []} columns={[{title:'Thao tác',dataIndex:'action'},{title:'Bảng giá #',dataIndex:'entity_id'},{title:'Thời gian',dataIndex:'created_at'}]} pagination={{pageSize:5}} />
    <Drawer title="Bản nháp phí mua hộ · Lũy tiến từng phần" open={editing} onClose={()=>!busy && setEditing(false)} size={680} extra={<Button type="primary" loading={busy} onClick={()=>void save()}>Kiểm tra và lưu</Button>}>
      <Form form={form} layout="vertical"><Form.Item name="id" hidden><Input /></Form.Item><Form.Item name="name" label="Tên bảng giá" rules={[{required:true}]}><Input /></Form.Item>
        <Form.Item name="effective_from" label="Bắt đầu (UTC, YYYY-MM-DD HH:mm:ss)" rules={[{required:true}]}><Input /></Form.Item><Form.Item name="effective_to" label="Kết thúc (UTC, để trống nếu không giới hạn)"><Input /></Form.Item>
        <Form.List name="details">{(fields,{add,remove})=><>{fields.map(field=><div key={field.key} style={{borderBottom:'1px solid #e6edf5',paddingBottom:12,marginBottom:12}}><Form.Item name={[field.name,'amount_from_vnd']} label="Từ VND" rules={[{required:true}]}><InputNumber min={0} precision={0} style={{width:'100%'}} /></Form.Item><Form.Item name={[field.name,'amount_to_vnd']} label="Đến VND (trống = không giới hạn)"><InputNumber min={0} precision={0} style={{width:'100%'}} /></Form.Item><Form.Item name={[field.name,'percentage']} label="Tỷ lệ %" rules={[{required:true}]}><InputNumber min={0} max={100} precision={4} style={{width:'100%'}} /></Form.Item><Button danger onClick={()=>remove(field.name)}>Xóa bậc</Button></div>)}<Button onClick={()=>add({amount_from_vnd:0,amount_to_vnd:null,percentage:0})}>Thêm bậc</Button></>}</Form.List>
      </Form>
    </Drawer>
    <Drawer title={preview.card ? `${preview.card.name} · v${preview.card.version}` : 'Tính thử'} open={!!preview.card} onClose={()=>setPreview({})} size={620}>
      <Table rowKey={(_,i)=>String(i)} pagination={false} dataSource={preview.card?.details} columns={[{title:'Từ',dataIndex:'amount_from_vnd',render:money},{title:'Đến',dataIndex:'amount_to_vnd',render:v=>v===null?'Không giới hạn':money(v)},{title:'Tỷ lệ %',dataIndex:'percentage'}]} />
      <p>{preview.card?.calculation_method==='progressive_tier'?'Phí mua hộ được tính lũy tiến từng phần theo giá trị tiền hàng của đơn. Mỗi phần giá trị được áp dụng mức phí tương ứng với từng bậc.':'Tính toàn bộ giá trị đơn theo bậc tương ứng.'}</p><p>Tiền hàng (VND)</p><InputNumber aria-label="Tiền hàng tính thử" min={0} precision={0} value={preview.amount} onChange={v=>setPreview(p=>({...p,amount:v ?? 0,result:undefined,tiers:undefined}))} /> <Button onClick={async()=>{try {const r=await feeRequest<{gross_amount_vnd:number;tiers?:Tier[]}>('preview',{card_id:preview.card?.id,base_amount_vnd:preview.amount});setPreview(p=>p.amount===preview.amount && p.card?.id===preview.card?.id ? {...p,result:r.gross_amount_vnd,tiers:r.tiers} : p);}catch(e){message.error((e as Error).message);}}}>Tính phí</Button><FeeTiers tiers={preview.tiers}/>{preview.result!==undefined && <Typography.Title level={3}>Tổng phí mua hộ · {money(preview.result)}</Typography.Title>}
    </Drawer>
  </section>;
}
