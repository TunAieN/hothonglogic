import { ContextMessageButton } from '../customer-notifications/context';
import { useMessageContext } from '../customer-notifications/useMessageContext';
import {useState} from 'react';
import {useGetIdentity} from '@refinedev/core';
import type {User} from '../../shared/types';
import {Alert,App,Button,Empty,Input,Pagination,Spin,Tag} from 'antd';
import {CopyOutlined,FileSearchOutlined,LinkOutlined,ReloadOutlined,SearchOutlined,ArrowRightOutlined} from '@ant-design/icons';
import {Link,useLocation} from 'react-router';
import {useLookup} from './useLookup';
import {categories,lookupError,lookupIdentity,matchLabels,matchRank,type LookupItem} from './lookupApi';
import './lookups.css';

const statusLabels:Record<string,string>={processed:'Đã xử lý',reconciliation_needed:'Cần đối soát',inspected:'Đã kiểm tra',pending:'Chờ xử lý',draft:'Bản nháp',declared:'Đã khai báo',matched:'Đã đối khớp',unmatched:'Chưa đối khớp',paid:'Đã thanh toán',partial_paid:'Thanh toán một phần',waiting_payment:'Chờ thanh toán',cancelled:'Đã hủy',completed:'Hoàn tất',created:'Đã tạo',preparing:'Đang chuẩn bị',in_transit:'Đang vận chuyển',exporting:'Đang xuất lô',arrived_vn:'Đã tới Việt Nam',active:'Hoạt động',inactive:'Ngừng hoạt động',open:'Mới mở',assigned:'Đã phân công',in_progress:'Đang xử lý',resolved:'Đã giải quyết',closed:'Đã đóng',rejected:'Đã từ chối',confirmed:'Đã xác nhận',received:'Đã tiếp nhận'};
const orderStatuses:Record<string,string>={pending:'Chờ duyệt',awaiting_deposit:'Chờ đặt cọc',deposited:'Đã đặt cọc',purchasing:'Đang đặt hàng',awaiting_tracking:'Chờ mã vận đơn',waiting_cn_warehouse:'Chờ kho TQ',receiving:'Đang vận chuyển',shipped:'Đang vận chuyển',delivered:'Đã giao',completed:'Hoàn thành',complaint:'Khiếu nại',confirmed:'Đã duyệt',approved:'Đã duyệt'};
const statusText=(item:LookupItem)=>item.kind==='orders'?(orderStatuses[item.status??'']??statusLabels[item.status??'']??item.status):(statusLabels[item.status??'']??item.status);
export function LookupsPage(){
 const {data:user,isLoading}=useGetIdentity<User>();const location=useLocation();
 if(isLoading)return <div role="status"><Spin/> Đang kiểm tra quyền truy cập…</div>;
 return <LookupWorkspace key={lookupIdentity(user)+location.key} owner={lookupIdentity(user)}/>;
}
function LookupWorkspace({owner}:{owner:string}){
 const {message}=App.useApp();const location=useLocation();
 const navigation=location.state as {lookupTerm?:string;lookupIdentity?:string}|null;
 const incoming=navigation?.lookupIdentity===owner?navigation:null;
 const [input,setInput]=useState(incoming?.lookupTerm??'');const [term,setTerm]=useState(incoming?.lookupTerm??'');
 const [category,setCategory]=useState('all');const [group,setGroup]=useState('all');const [page,setPage]=useState(1);const [selection,setSelection]=useState<string|null>(null);
 const search=useLookup(term,group,page);const metadata=useLookup('');
 const rows=search.data?.groups??[];const capabilities=metadata.data?.groups??rows;
 const staleIdentity=!!incoming?.lookupIdentity&&incoming.lookupIdentity!==search.identity;
 const groups=staleIdentity?[]:rows.filter(g=>category==='all'||g.category===category).sort((a,b)=>Math.min(4,...a.items.map(matchRank))-Math.min(4,...b.items.map(matchRank)));
 const items=groups.flatMap(g=>g.items);const selected=items.find(i=>i.key===selection)??items.slice().sort((a,b)=>matchRank(a)-matchRank(b))[0];
 useMessageContext(selection && selected ? {kind:selected.kind,id:selected.key.split(':')[1]} : null);
 const submit=()=>{if(input.trim().length===1&&!/^\d$/.test(input.trim())){message.warning('Nhập ít nhất 2 ký tự hoặc ID dạng số.');return;}setTerm(input.trim());setPage(1);setGroup('all');setSelection(null);};
 const copy=async(code:string)=>{try{await navigator.clipboard.writeText(code);message.success('Đã sao chép mã.');}catch{message.warning('Chưa thể sao chép. Bạn có thể chọn và sao chép mã trực tiếp.');}};
 const card=(item:LookupItem)=><div key={item.key} className={`lookup-result ${selected?.key===item.key?'is-selected':''}`}>
  <button className="lookup-result__select" onClick={()=>setSelection(item.key)}><span className="lookup-result__code">{item.code}</span><span className="lookup-result__title">{item.title}</span></button>
  <div className="lookup-result__meta"><Tag color={item.match==='exact'?'blue':undefined}>{matchLabels[item.match]}</Tag>{item.status&&<span>{statusText(item)}</span>}</div>
  <div className="lookup-result__facts">{item.fields.filter(f=>f.label!=='ID').slice(0,3).map(f=><span key={f.label}>{f.label}: <strong>{f.value}</strong></span>)}</div>
  <div className="lookup-result__actions"><Button size="small" type="text" icon={<CopyOutlined/>} onClick={()=>void copy(item.code)}>Sao chép mã</Button>{item.route&&<Link to={item.route}>Xem chi tiết <ArrowRightOutlined/></Link>}</div>
 </div>;
 const noResult=term&&search.data?.searched&&groups.every(g=>g.status==='ready'&&g.total===0);
 if(!search.allowed)return <Alert type="warning" showIcon title="Bạn chưa có quyền tra cứu các nghiệp vụ này."/>;
 return <div className="lookup-center">
  <header className="lookup-center__heading"><span className="lookup-center__icon"><FileSearchOutlined/></span><div><h1>Tra cứu tổng hợp</h1><p>Tìm kiếm và đối chiếu thông tin đơn hàng, khách hàng, vận đơn và các nghiệp vụ trên toàn hệ thống.</p></div></header>
  <section className="lookup-center__search" aria-label="Tra cứu nghiệp vụ">
   <form onSubmit={e=>{e.preventDefault();submit();}}><Input value={input} onChange={e=>{setInput(e.target.value);if(!e.target.value){setTerm('');setGroup('all');setPage(1);setSelection(null);}}} allowClear maxLength={120} prefix={<SearchOutlined/>} placeholder="Nhập mã đơn hàng, mã vận đơn, mã kiện, số điện thoại..." aria-label="Từ khóa tra cứu nghiệp vụ"/><Button htmlType="submit" type="primary" loading={search.isFetching&&!!term} icon={<SearchOutlined/>}>Tra cứu</Button></form>
   <div className="lookup-center__filters" aria-label="Nhóm nghiệp vụ">{categories.filter(([key])=>key==='all'||capabilities.some(g=>g.category===key)).map(([key,label])=><Button key={key} type={category===key?'primary':'default'} onClick={()=>{setCategory(key);setGroup('all');setPage(1);setSelection(null);}}>{label}</Button>)}</div>
   <small>Chỉ tra cứu dữ liệu đã lưu và thuộc quyền truy cập. Thông tin liên kết dựa trên quan hệ thực tế.</small>
  </section>
  {!term&&<section className="lookup-center__guide"><SearchOutlined/><h2>Bắt đầu từ một mã hoặc thông tin khách hàng</h2><p>Nhập mã đơn, vận đơn Trung Quốc/GHN, ID kiện, mã lô, mã khách hàng hoặc mã phiếu thanh toán.</p><div>{['Mã đơn hàng','Mã vận đơn','ID kiện hàng','Mã khách hàng','Mã phiếu thanh toán'].map(label=><span key={label}>{label}</span>)}</div><p className="lookup-center__hint">Chưa nhập từ khóa: hệ thống chưa tải dữ liệu nghiệp vụ.</p></section>}
  {!term&&metadata.error&&<Alert type="error" title={lookupError(metadata.error)} action={<Button onClick={()=>void metadata.refetch()}>Thử lại</Button>}/>}
  {term&&(search.isFetching||search.isPending)&&!search.error&&<div className="lookup-center__loading" role="status"><Spin/> Đang tra cứu dữ liệu được phép…</div>}
  {term&&search.error&&<Alert type="error" showIcon title={lookupError(search.error)} action={<Button icon={<ReloadOutlined/>} onClick={()=>void search.refetch()}>Thử lại</Button>}/>}
  {staleIdentity&&<Alert type="warning" title="Phiên làm việc đã thay đổi. Vui lòng nhập lại từ khóa để tra cứu."/>}
  {noResult&&<div className="lookup-center__empty"><Empty description="Không tìm thấy dữ liệu phù hợp trong phạm vi được phép xem."/><p>Kiểm tra lại mã hoặc thử từ khóa đầy đủ hơn. Kết quả rỗng không bao gồm các nhóm ngoài quyền truy cập.</p></div>}
  {term&&search.data&&!noResult&&<div className={`lookup-center__workspace ${selected?'has-preview':''}`}>
   <div className="lookup-center__results">{group!=='all'&&<Button onClick={()=>{setGroup('all');setPage(1);}}>Quay lại các nhóm kết quả</Button>}{groups.filter(g=>g.status==='error'||(g.total??0)>0).map(g=><section className="lookup-group" key={g.key}>
    <header><h2><FileSearchOutlined/> {g.title}</h2>{g.total!=null&&<span>{g.total.toLocaleString('vi-VN')} kết quả</span>}</header>
    {g.status==='error'?<Alert type="error" showIcon title="Chưa thể tải nhóm dữ liệu này." description={`Mã hỗ trợ: ${g.reference??'Chưa có'}. Đây là lỗi tải, không phải không có kết quả.`} action={<Button onClick={()=>void search.refetch()}>Thử lại</Button>}/>:g.items.map(card)}
    {g.has_more&&group==='all'&&<Button className="lookup-group__more" onClick={()=>{setGroup(g.key);setPage(g.page+1);setSelection(null);}}>Xem thêm {g.title.toLocaleLowerCase('vi-VN')} <ArrowRightOutlined/></Button>}
    {group!=='all'&&g.total!=null&&g.total>5&&<Pagination size="small" current={page} pageSize={5} total={g.total} showSizeChanger={false} onChange={value=>{setPage(value);setSelection(null);}}/>}
   </section>)}</div>
   {selected&&<aside className="lookup-preview"><header><h2>Thông tin đối chiếu</h2>{selection && ['customers','orders','purchases','cn_tracking','vn_tracking','cn_packages','vn_packages','vouchers','tasks','slips','support'].includes(selected.kind) && <ContextMessageButton kind={selected.kind} id={selected.key.split(':')[1]} />}<Tag color="blue">{matchLabels[selected.match]}</Tag></header><div className="lookup-preview__body"><h3>{selected.code}</h3><p>{selected.title}</p>{selected.status&&<Tag>{statusText(selected)}</Tag>}<dl>{selected.fields.map((field,i)=><div key={`${field.label}:${i}`}><dt>{field.label}</dt><dd>{field.value}</dd></div>)}</dl><h4><LinkOutlined/> Liên kết nghiệp vụ</h4>{selected.links.length?selected.links.map((link,i)=><Link key={`${link.kind}:${i}`} to={link.route}>{capabilities.find(g=>g.key===link.kind)?.title??link.kind}<strong>{link.code}</strong><ArrowRightOutlined/></Link>):<p>{selected.relation_state==='restricted'?'Bạn chưa có quyền tra cứu các nhóm liên kết của đối tượng này.':'Chưa phát sinh liên kết trong các nhóm được phép xem.'}</p>}{selected.links_truncated&&<p>Một số liên kết được hiển thị ở đây. Mở module nghiệp vụ để xem đầy đủ.</p>}<small>Các nhóm ngoài quyền truy cập không được truy vấn hoặc hiển thị.</small></div>{selected.route&&<footer><Link to={selected.route}>Mở module nghiệp vụ <ArrowRightOutlined/></Link></footer>}</aside>}
  </div>}
  {capabilities.some(g=>g.key==='orders')&&<div className="lookup-center__legacy"><span>Yêu cầu lấy thông tin sản phẩm cũ vẫn được giữ riêng.</span><Link to="/product-lookups">Mở hàng đợi sản phẩm <ArrowRightOutlined/></Link></div>}
 </div>;
}
