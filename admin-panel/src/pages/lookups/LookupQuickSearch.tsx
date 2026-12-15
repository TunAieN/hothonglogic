import {useState} from 'react';
import {useGetIdentity} from '@refinedev/core';
import type {User} from '../../shared/types';
import {AutoComplete,Button,Input,Spin} from 'antd';
import {SearchOutlined} from '@ant-design/icons';
import {useNavigate} from 'react-router';
import {useLookup} from './useLookup';
import {lookupError,lookupIdentity,matchRank} from './lookupApi';
import './lookups.css';

export function LookupQuickSearch(){
 const {data:user}=useGetIdentity<User>();return <QuickSearch key={lookupIdentity(user)}/>;
}
function QuickSearch(){
 const [term,setTerm]=useState('');const [open,setOpen]=useState(false);const navigate=useNavigate();
 const search=useLookup(term,'all',1,2,350);
 const rows=(search.data?.groups.flatMap(g=>g.items.map(item=>({...item,groupTitle:g.title})))??[]).sort((a,b)=>matchRank(a)-matchRank(b)).slice(0,8);
 const submit=()=>{if(!term.trim()||(term.trim().length<2&&!/^\d$/.test(term.trim())))return;navigate('/lookups',{state:{lookupTerm:term.trim(),lookupIdentity:search.identity}});setOpen(false);};
 if(!search.allowed)return null;
 return <AutoComplete className="lookup-quick" value={term} open={open&&term.trim().length>0} onOpenChange={setOpen} onChange={setTerm}
  options={rows.map(item=>({value:item.key,label:<div className="lookup-quick__row"><strong>{item.code}</strong><small>{item.groupTitle} · {item.title}</small></div>}))}
  onSelect={key=>{const row=rows.find(item=>item.key===key);if(row?.route)navigate(row.route);else submit();setOpen(false);setTerm('');}}
  notFoundContent={search.isFetching||search.debouncing?<Spin size="small"/>:search.error?<span role="alert">{lookupError(search.error)}</span>:<span>{term.trim().length<2&&!/^\d$/.test(term)?'Nhập ít nhất 2 ký tự hoặc ID.':'Không tìm thấy kết quả trong phạm vi được phép.'}</span>}
  popupRender={menu=><div className="lookup-quick__popup">{menu}{search.data?.groups.some(g=>g.status==='error')&&<p role="alert">Một số nhóm chưa tải được. Mở trung tâm tra cứu để thử lại.</p>}<Button type="link" block onMouseDown={e=>e.preventDefault()} onClick={submit}>Xem tất cả kết quả</Button></div>}>
  <Input placeholder="Tìm kiếm đơn hàng, khách hàng, mã vận đơn..." aria-label="Tra cứu nhanh nghiệp vụ" prefix={<SearchOutlined style={{color:'var(--text-secondary)'}}/>} allowClear className="admin-shell__search-input" onFocus={()=>setOpen(true)} onPressEnter={submit}/>
 </AutoComplete>;
}
