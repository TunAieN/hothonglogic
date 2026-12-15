import { ContextMessageButton } from '../customer-notifications/context';
import { useMessageContext } from '../customer-notifications/useMessageContext';
import { useEffect, useState } from 'react';
import { useGetIdentity, useInvalidate } from '@refinedev/core';
import { Link, useSearchParams } from 'react-router';
import { Alert, App, Button, Card, Col, DatePicker, Descriptions, Empty, Form, Input, InputNumber, Modal, Row, Select, Skeleton, Space, Table, Tag, Timeline, Tooltip, Typography } from 'antd';
import { CopyOutlined, DeleteOutlined, EditOutlined, EyeOutlined, FilterOutlined, LockOutlined, PlusOutlined, ReloadOutlined, SearchOutlined, TruckOutlined } from '@ant-design/icons';
import dayjs from 'dayjs';
import type { User } from '../../shared/types';
import { hasPermission } from '../../shared/auth/permissions';
import { detailTracking, listTracking, saveTracking, statusLabels, trackingError, trackingOptions } from './api';
import type { Tracking, TrackingFilter, TrackingResult } from './api';
import './tracking.css';

const orderLink = (row: Tracking) => '/orders/show/' + row.order_id;
const trackingStatus = (row: Tracking) => row.receiving_blocked ? <Tag>Khai báo thử đã đóng</Tag> : badge(row.status);
const date=(value?:string)=>value?dayjs(value).format('DD/MM/YYYY HH:mm'):'—';
const badge=(status?:string)=><Tag color={status==='received'||status==='completed'?'green':status==='cancelled'?'red':'blue'}>{statusLabels[status??'']??status??'—'}</Tag>;
const editValues=(row:Tracking)=>({tracking_number:row.code,carrier:row.carrier,note:row.note,quantities:Object.fromEntries((row.allocations??[]).map(a=>[a.order_item_id,a.quantity]))});
type EditValues={tracking_number:string;carrier?:string;note?:string;quantities?:Record<string,number>};

export function TrackingNumbersPage() {
  const { message, modal }=App.useApp();
  const {data:user}=useGetIdentity<User>();
  const invalidate=useInvalidate();
  const [params,setParams]=useSearchParams();
  const canCN=hasPermission(user,'orders.read'),canVN=hasPermission(user,'shipping_tasks.read');
  const [filter,setFilter]=useState<TrackingFilter>({kind:params.get('kind')==='vn'?'vn':'cn'});
  const [draft,setDraft]=useState<TrackingFilter>(filter);
  const [advanced,setAdvanced]=useState(false);
  const [warehouses,setWarehouses]=useState<{id:string;name:string}[]>([]);
  const [page,setPage]=useState(1),[first,setFirst]=useState(20),[sort,setSort]=useState('created_at'),[refresh,setRefresh]=useState(0);
  const [result,setResult]=useState<TrackingResult>(),[loading,setLoading]=useState(false),[error,setError]=useState<string>();
  const [selected,setSelected]=useState<Tracking>(),[detailLoading,setDetailLoading]=useState(false),[detailError,setDetailError]=useState<string>();
  const [mode,setMode]=useState<'detail'|'edit'|'delete'>('detail'),[dirty,setDirty]=useState(false),[saving,setSaving]=useState(false);
  const [form]=Form.useForm<EditValues>();
  const trackingId=params.get('tracking'),trackingKind=params.get('kind')??'cn',action=params.get('action');
  useMessageContext(trackingId ? {kind:trackingKind==='vn'?'vn_tracking':'cn_tracking',id:trackingId} : null);
  const identity=JSON.stringify([user?.id,user?.role?.permissions,user?.status]);
  useEffect(()=>{
    if(!user||(!canCN&&!canVN))return;
    const controller=new AbortController();
    setLoading(true);setError(undefined);setResult(undefined);
    listTracking({...filter,kind:!canCN&&canVN?'vn':filter.kind},page,first,sort,controller.signal).then(setResult).catch(e=>{if(!controller.signal.aborted)setError(trackingError(e));}).finally(()=>{if(!controller.signal.aborted)setLoading(false);});
    return ()=>controller.abort();
  },[filter,page,first,sort,refresh,identity,user,canCN,canVN]);
  useEffect(()=>{
    if(!trackingId||!user){setSelected(undefined);return;}
    const controller=new AbortController();setSelected(undefined);setDetailLoading(true);setDetailError(undefined);setMode('detail');setDirty(false);
    detailTracking(trackingId,trackingKind,controller.signal).then(row=>{setSelected(row);if(action==='edit'&&row.capabilities?.can_edit){form.setFieldsValue(editValues(row));setMode('edit');}else if(action==='delete'&&row.capabilities?.can_delete)setMode('delete');}).catch(e=>{if(!controller.signal.aborted)setDetailError(trackingError(e));}).finally(()=>{if(!controller.signal.aborted)setDetailLoading(false);});
    return ()=>controller.abort();
  },[trackingId,trackingKind,refresh,identity,user,action,form]);
  useEffect(()=>{
    if(!canCN)return;const controller=new AbortController();
    trackingOptions(controller.signal).then(data=>setWarehouses(data.warehouses)).catch(()=>{});
    return ()=>controller.abort();
  },[canCN,identity]);
  const open=(row:Tracking,action='detail')=>{setParams({tracking:row.id,kind:row.kind,action});};
  const close=()=>{
    const finish=()=>{setParams({kind:filter.kind});setSelected(undefined);setDirty(false);};
    if(dirty)modal.confirm({title:'Bỏ thay đổi chưa lưu?',content:'Các thông tin đang chỉnh sửa sẽ chưa được lưu.',okText:'Bỏ thay đổi',cancelText:'Tiếp tục sửa',onOk:finish});else finish();
  };
  const edit=()=>{if(!selected)return;form.setFieldsValue(editValues(selected));setDirty(false);setMode('edit');};
  const save=async()=>{
    if(!selected)return;
    let values:EditValues|undefined;
    if(mode==='edit'){try{values=await form.validateFields();}catch{return;}}
    setSaving(true);
    try{
      await saveTracking(selected,values?{tracking_number:values.tracking_number,carrier:values.carrier,note:values.note,
        ...((selected.allocations?.length??0)>0?{tracking_items:(selected.allocations??[]).map(a=>({order_item_id:a.order_item_id,quantity:values!.quantities?.[a.order_item_id]??a.quantity}))}:{})}:undefined,mode==='delete');
      message.success(mode==='delete'?'Đã xóa mã vận đơn.':'Đã lưu thay đổi.');setDirty(false);
      await invalidate({resource:'orders',invalidates:['all']});
      if(mode==='delete')setParams({kind:filter.kind});
      setRefresh(v=>v+1);
    }catch(e){message.error(trackingError(e));}finally{setSaving(false);}
  };
  const copy=async(code:string)=>{try{await navigator.clipboard.writeText(code);message.success('Đã sao chép mã vận đơn.');}catch{message.error('Không thể sao chép. Vui lòng chọn và sao chép mã.');}};
  const submit=()=>{setFilter({...draft});setPage(1);};
  if(user&&!canCN&&!canVN)return <Alert type="warning" title="Bạn chưa có quyền xem mã vận đơn." showIcon />;
  return <div className="tracking-page">
    <header className="tracking-page__header"><div className="tracking-page__heading"><span className="tracking-page__icon"><TruckOutlined /></span><div><h1>Quản lý mã vận đơn</h1><p>Quản lý, đối chiếu và theo dõi mã vận đơn trong toàn hệ thống</p></div></div>
      {hasPermission(user,'orders.update')&&<Button type="primary" icon={<PlusOutlined />} onClick={()=>modal.info({title:'Thêm mã vận đơn từ đơn hàng',content:<p>Chọn đơn hàng, mở “Quản lý mã vận đơn” và chọn đơn mua đã xác nhận để khai báo, phân bổ sản phẩm. <Link to="/orders">Mở danh sách đơn hàng</Link></p>,okText:'Đóng'})}>Thêm mã vận đơn</Button>}
    </header>
    <div className="tracking-page__statistics"><Card><span>Tổng mã vận đơn theo bộ lọc</span><strong>{loading?'—':(result?.total??0).toLocaleString('vi-VN')}</strong></Card>{(result?.milestones?.length?result.milestones:result?.statistics??[]).map(s=><Card key={s.status}><span>{statusLabels[s.status]??s.status}</span><strong>{s.total.toLocaleString('vi-VN')}</strong></Card>)}</div>
    <Card className="tracking-page__table-card">
      <div className="tracking-page__filters">
        <Input aria-label="Tìm mã vận đơn" prefix={<SearchOutlined />} placeholder="Mã vận đơn, đơn hàng, đơn mua, khách hàng, kiện, lô…" value={draft.search??''} onChange={e=>setDraft({...draft,search:e.target.value})} onPressEnter={submit} allowClear maxLength={120} />
        <Select aria-label="Loại vận đơn" value={!canCN&&canVN?'vn':draft.kind} onChange={kind=>setDraft({kind})} options={[...(canCN?[{value:'cn',label:'Vận đơn Trung Quốc'}]:[]),...(canVN?[{value:'vn',label:'Giao hàng Việt Nam'}]:[])]} />
        {draft.kind==='cn' && <Select aria-label="Loại đơn" placeholder="Tất cả loại đơn" allowClear value={draft.order_kind}
          options={[{value:'purchase',label:'Mua hộ'},{value:'consignment',label:'Ký gửi'}]}
          onChange={order_kind=>setDraft({...draft,order_kind})} />}
        <Select aria-label="Trạng thái vận đơn" placeholder="Tất cả trạng thái" value={draft.status} onChange={status=>setDraft({...draft,status})} options={[...new Set([...(result?.statistics??[]).map(s=>s.status),...(draft.kind==='cn'?['pending','matched','received']:['pending','created','cancelled'])])].map(value=>({value,label:statusLabels[value]??value}))} allowClear />
        <Button icon={<FilterOutlined />} onClick={()=>setAdvanced(!advanced)}>Nâng cao</Button>
        <Button type="primary" icon={<SearchOutlined />} onClick={submit}>Tìm kiếm</Button>
        <Button onClick={()=>{const next:TrackingFilter={kind:filter.kind};setDraft(next);setFilter(next);setPage(1);}}>Đặt lại</Button>
        <Tooltip title="Làm mới"><Button aria-label="Làm mới" icon={<ReloadOutlined />} onClick={()=>setRefresh(v=>v+1)} /></Tooltip>
      </div>
      {advanced&&<div className="tracking-page__advanced"><Input placeholder="Đơn vị vận chuyển" aria-label="Đơn vị vận chuyển" value={draft.carrier} onChange={e=>setDraft({...draft,carrier:e.target.value||undefined})} />
        {draft.kind==='cn'&&<><Select aria-label="Nền tảng" placeholder="Nền tảng mua hàng" allowClear value={draft.platform} options={['Taobao','Tmall','1688'].map(value=>({value,label:value}))} onChange={platform=>setDraft({...draft,platform})} />
          {hasPermission(user,'cn_packages.read')&&<><Select placeholder="Kho Trung Quốc" aria-label="Kho liên quan" allowClear showSearch optionFilterProp="label" value={draft.warehouse_id} options={warehouses.map(w=>({value:w.id,label:w.name}))} onChange={warehouse_id=>setDraft({...draft,warehouse_id})} /><Select placeholder="Trạng thái đối chiếu" aria-label="Trạng thái đối chiếu" allowClear value={draft.reconciliation} options={['matched','unmatched'].map(value=>({value,label:statusLabels[value]}))} onChange={reconciliation=>setDraft({...draft,reconciliation})} /></>}</>}
        {draft.kind==='cn'&&hasPermission(user,'cn_packages.read')&&hasPermission(user,'vn_warehouse.read')&&<Select aria-label="Sự cố kiểm hàng Việt Nam" placeholder="Sự cố kiểm hàng VN" allowClear value={draft.has_issue} options={[{value:true,label:'Có sự cố'},{value:false,label:'Không có sự cố'}]} onChange={has_issue=>setDraft({...draft,has_issue})} />}
        <DatePicker.RangePicker aria-label="Khoảng ngày khai báo" value={[draft.created_from?dayjs(draft.created_from):null,draft.created_to?dayjs(draft.created_to):null]} onChange={dates=>setDraft({...draft,created_from:dates?.[0]?.format('YYYY-MM-DD'),created_to:dates?.[1]?.format('YYYY-MM-DD')})} format="DD/MM/YYYY" />
      </div>}
      <div className="tracking-page__table-heading"><span>{filter.kind==='cn'&&canCN?'Mã vận đơn nội địa Trung Quốc':'Mã vận đơn giao hàng Việt Nam · chỉ đọc'}</span><Select aria-label="Sắp xếp" value={sort} onChange={value=>{setSort(value);setPage(1);}} options={[{value:'created_at',label:'Khai báo mới nhất'},{value:'updated_at',label:'Cập nhật mới nhất'}]} /></div>
      {error?<Alert type="error" showIcon title={error} action={<Button onClick={()=>setRefresh(v=>v+1)}>Thử lại</Button>} />:<Table<Tracking> rowKey="id" loading={loading} dataSource={result?.items??[]} size="middle" tableLayout="fixed" scroll={{x:1040}} locale={{emptyText:<Empty description="Không có mã vận đơn phù hợp" />}} pagination={{current:page,pageSize:first,total:result?.total??0,showSizeChanger:true,pageSizeOptions:[20,50,100],onChange:(p,size)=>{setPage(size!==first?1:p);setFirst(size);},showTotal:total=>`${total.toLocaleString('vi-VN')} mã vận đơn`}} columns={[
        {title:'#',width:42,render:(_,__,i)=>(page-1)*first+i+1},
        {title:'Mã vận đơn',dataIndex:'code',width:190,render:(code:string,row)=><div className="tracking-code"><Button type="link" onClick={()=>open(row)} title={code}>{code}</Button><Button size="small" type="text" aria-label={`Sao chép ${code}`} icon={<CopyOutlined />} onClick={()=>copy(code)} /></div>},
        {title:'Đơn hàng / Đơn mua',width:195,render:(_,row)=><div>{row.order_id?<Link to={orderLink(row)}>{row.order_code}</Link>:'—'}<div className="tracking-muted" title={row.purchases.map(p=>p.code).join(', ')}>{row.purchases[0]?.code}{row.purchases.length>1?` +${row.purchases.length-1} đơn mua`:''}</div></div>},
        {title:'Loại đơn',dataIndex:'order_kind',width:95,render:kind=>kind==='consignment'?<Tag color="blue">Ký gửi</Tag>:kind==='purchase'?'Mua hộ':'—'},
        {title:'Khách hàng',dataIndex:'customer',ellipsis:true,width:120,render:v=>v??'—'},
        {title:'Vận chuyển / Kho',width:140,render:(_,row)=><div>{row.carrier??'—'}<div className="tracking-muted">{row.warehouse??'—'}</div></div>},
        {title:'SL',dataIndex:'quantity',width:48,render:v=>v??'—'},
        {title:'Trạng thái',dataIndex:'status',width:160,render:(_,row)=>trackingStatus(row)},
        {title:'Ngày khai báo',dataIndex:'created_at',width:130,render:date},
        {title:'Thao tác',width:116,render:(_,row)=><Space size={3}><Tooltip title="Xem chi tiết"><Button size="small" aria-label={`Chi tiết ${row.code}`} icon={<EyeOutlined />} onClick={()=>open(row)} /></Tooltip><Tooltip title={row.capabilities?.edit_reason??'Chỉnh sửa'}><Button size="small" aria-label={`Sửa ${row.code}`} disabled={!row.capabilities?.can_edit} icon={<EditOutlined />} onClick={()=>open(row,'edit')} /></Tooltip><Tooltip title={row.capabilities?.delete_reason??'Xóa mã vận đơn'}><Button size="small" danger aria-label={`Xóa ${row.code}`} disabled={!row.capabilities?.can_delete} icon={<DeleteOutlined />} onClick={()=>open(row,'delete')} /></Tooltip></Space>},
      ]} />}
    </Card>
    <Modal open={!!trackingId} width={mode==='delete'?530:mode==='edit'?850:1020} className={`tracking-modal tracking-modal--${mode}`} title={<Space>{mode==='delete'?<DeleteOutlined />:mode==='edit'?<EditOutlined />:<TruckOutlined />}<span>{mode==='delete'?'Xác nhận xóa mã vận đơn':mode==='edit'?'Chỉnh sửa mã vận đơn':'Chi tiết mã vận đơn'}</span></Space>} onCancel={close} maskClosable={!dirty&&!saving} closable={!saving} footer={mode==='detail'?<Space><Button onClick={close}>Đóng</Button>{selected&&<><ContextMessageButton kind={selected.kind==='vn'?'vn_tracking':'cn_tracking'} id={String(selected.id)} /><Tooltip title={selected.capabilities?.edit_reason}><Button icon={selected.capabilities?.can_edit?<EditOutlined />:<LockOutlined />} disabled={!selected.capabilities?.can_edit} onClick={edit}>Chỉnh sửa</Button></Tooltip><Tooltip title={selected.capabilities?.delete_reason}><Button danger icon={<DeleteOutlined />} disabled={!selected.capabilities?.can_delete} onClick={()=>setMode('delete')}>Xóa mã vận đơn</Button></Tooltip></>}</Space>:<Space><Button disabled={saving} onClick={()=>{if(dirty)close();else setMode('detail');}}>Hủy</Button><Button type="primary" danger={mode==='delete'} loading={saving} onClick={save}>{mode==='delete'?'Xóa mã vận đơn':'Lưu thay đổi'}</Button></Space>}>
      {detailLoading?<Skeleton active paragraph={{rows:10}} />:detailError?<Alert type="error" title={detailError} action={<Button onClick={()=>setRefresh(v=>v+1)}>Thử lại</Button>} />:selected&&<>
        <div className="tracking-modal__summary"><div><small>{selected.kind==='cn'?'Vận đơn Trung Quốc':'Giao hàng Việt Nam'}</small><h2>{selected.code}<Button aria-label="Sao chép mã" type="text" icon={<CopyOutlined />} onClick={()=>copy(selected.code)} /></h2></div><div>{trackingStatus(selected)}<p>{selected.carrier??'Chưa có đơn vị vận chuyển'}</p></div></div>
        {mode==='delete'?<><Alert type="warning" showIcon title="Thao tác không thể hoàn tác" description="Chỉ xóa mã vận đơn đủ điều kiện và các phân bổ của mã này. Không xóa đơn hàng, đơn mua hoặc kiện hàng." /><Descriptions column={1} items={[{key:'order',label:'Đơn hàng',children:selected.order_code},{key:'purchase',label:'Đơn mua',children:selected.purchases.map(p=>p.code).join(', ')||'Chưa liên kết'},{key:'quantity',label:'Số sản phẩm phân bổ',children:selected.quantity}]} /></>:mode==='edit'?<Form form={form} layout="vertical" onValuesChange={()=>setDirty(true)}><Alert type="info" title="Đơn hàng, đơn mua và trạng thái chỉ đọc" description={selected.order_code} showIcon />
          <Row gutter={20}><Col span={16}><Form.Item name="tracking_number" label="Mã vận đơn" rules={[{required:true,message:'Nhập mã vận đơn'},{pattern:/^[A-Za-z0-9_-]{1,100}$/,message:'Tối đa 100 ký tự chữ, số, gạch nối hoặc gạch dưới; không có khoảng trắng.'}]}><Input maxLength={100} /></Form.Item></Col><Col span={8}><Form.Item name="carrier" label="Đơn vị vận chuyển"><Input maxLength={100} /></Form.Item></Col></Row>
          <Form.Item name="note" label="Ghi chú"><Input.TextArea rows={3} maxLength={1000} showCount /></Form.Item>
          <h3>Phân bổ sản phẩm hiện tại</h3>{selected.allocations?.length?selected.allocations.map(a=><div className="tracking-allocation-edit" key={a.id}><span>{a.name}<small>{a.variant} · Đã đặt {a.ordered} · Đã mua {a.purchased}</small></span><Form.Item name={['quantities',a.order_item_id]} rules={[{required:true,message:'Nhập số lượng'},{type:'number',min:1,message:'Số lượng phải lớn hơn 0'}]}><InputNumber min={1} precision={0} aria-label={`Phân bổ ${a.name}`} /></Form.Item></div>):<Empty description="Chưa có phân bổ chi tiết. Mở đơn hàng để khai báo qua luồng hiện có." />}
          {selected.order_id&&<Link to={`/orders/show/${selected.order_id}`}>Mở đơn hàng để quản lý toàn bộ sản phẩm và đơn mua</Link>}
        </Form>:<>
          {!selected.capabilities?.can_edit&&<Alert type="info" showIcon icon={<LockOutlined />} title={selected.capabilities?.edit_reason} />}
          <Row gutter={[16,16]}><Col xs={24} md={12}><Card size="small" title="Đơn hàng và khách hàng"><Descriptions column={1} size="small" items={[{key:'order',label:'Đơn hàng',children:selected.order_id?<Link to={orderLink(selected)}>{selected.order_code}</Link>:'—'},{key:'customer',label:'Khách hàng',children:selected.customer??'Không có dữ liệu trong phạm vi quyền'},{key:'purchases',label:'Đơn mua',children:selected.purchases.map(p=><div key={p.id}>{p.code} · {p.platform}</div>)},{key:'created',label:'Ngày khai báo',children:date(selected.created_at)},{key:'updated',label:'Cập nhật cuối',children:date(selected.updated_at)}]} /></Card></Col><Col xs={24} md={12}><Card size="small" title="Thông tin nghiệp vụ và kho"><Descriptions column={1} size="small" items={(selected.facts??[]).map((f,i)=>({key:i,label:f.label,children:f.value}))} /><Space wrap>{selected.links?.map((l,i)=><Link key={i} to={l.route}>{l.code} ↗</Link>)}</Space></Card></Col></Row>
          <Card size="small" title="Sản phẩm được phân bổ"><Table rowKey="id" pagination={false} size="small" dataSource={selected.allocations??[]} locale={{emptyText:'Chưa có dữ liệu phân bổ chi tiết; không tự suy ra từ sản phẩm của đơn hàng.'}} scroll={{x:700}} columns={[{title:'Sản phẩm',render:(_,a)=><div className="tracking-product">{a.image&&<img src={a.image} alt="" />}<span>{a.name}<small>{[a.sku,a.variant].filter(Boolean).join(' · ')}</small></span></div>},{title:'Đơn mua',dataIndex:'purchase_codes',width:170},{title:'Đặt',dataIndex:'ordered',width:55},{title:'Mua',dataIndex:'purchased',width:55},{title:'Phân bổ',dataIndex:'quantity',width:80}]} /></Card>
          {selected.note&&<Card size="small" title="Ghi chú">{selected.note}</Card>}
          <Card size="small" title="Lịch sử nghiệp vụ"><Typography.Paragraph type="secondary">Các sự kiện có bản ghi trong hệ thống; không phải hành trình thời gian thực từ hãng vận chuyển.</Typography.Paragraph><Timeline items={(selected.events??[]).map((e,i)=>({key:i,children:<div><strong>{e.title}</strong><div>{date(e.time)}{e.actor?` · ${e.actor}`:''}</div><small className="tracking-muted">Nguồn: {e.source}</small></div>}))} /></Card>
        </>}
      </>}
    </Modal>
  </div>;
}
