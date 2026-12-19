import { useEffect, useState } from "react";
import { getDomesticLocations } from "../../api/publicPricing.js";
import styles from "./PricingWorkspace.module.css";

function SearchSelect({label,rows,value,onChange,disabled}) {
  const [query,setQuery]=useState("");
  const [open,setOpen]=useState(false);
  const [active,setActive]=useState(0);
  const normalize=s=>s.normalize("NFD").replace(/[\u0300-\u036f]/g,"").replace(/đ/g,"d").toLowerCase();
  const selected=rows.find(r=>String(r.id)===String(value));
  const matches=rows.filter(r=>normalize(r.name).includes(normalize(query)));
  const listId=label==="Tỉnh/Thành phố"?"journey-provinces":"journey-wards";
  const choose=row=>{onChange(String(row.id));setQuery("");setOpen(false);};
  return <div className={styles.addressSelect}><label className={styles.field}>{label}<input role="combobox" aria-label={label} aria-autocomplete="list" aria-expanded={open} aria-controls={listId} disabled={disabled} value={open?query:selected?.name || ""} placeholder={`Tìm ${label.toLowerCase()}`} onFocus={()=>{setQuery("");setOpen(true);}} onBlur={()=>setOpen(false)} onChange={e=>{setQuery(e.target.value);setActive(0);setOpen(true);if(value)onChange("");}} onKeyDown={e=>{if(e.key==="ArrowDown"){e.preventDefault();setOpen(true);setActive(n=>Math.min(n+1,matches.length-1));}if(e.key==="ArrowUp"){e.preventDefault();setActive(n=>Math.max(n-1,0));}if(e.key==="Enter"){e.preventDefault();if(open && matches[active])choose(matches[active]);}if(e.key==="Escape")setOpen(false);}}/></label>
    {open && <div role="listbox" id={listId} className={styles.addressOptions}>{matches.map((r,i)=><button key={r.id} type="button" role="option" aria-selected={String(value)===String(r.id)} data-active={i===active} onMouseDown={e=>e.preventDefault()} onClick={()=>choose(r)}>{r.name}</button>)}{!matches.length && <span>Không có địa chỉ phù hợp.</span>}</div>}
  </div>;
}

export default function JourneyAddressFields({options,value,onChange,errors={}}) {
  const [provinces,setProvinces]=useState([]),[wards,setWards]=useState([]),[error,setError]=useState("");
  useEffect(()=>{
    if(!options.ready)return;const c=new AbortController();
    getDomesticLocations('provinces-v2',null,c.signal).then(r=>{setProvinces(r.rows);setError("");}).catch(e=>{if(!c.signal.aborted)setError(e.message);});return()=>c.abort();
  },[options.ready]);
  useEffect(()=>{
    if(!options.ready || !value.province_id || value.saved_address_id)return;
    const c=new AbortController();getDomesticLocations('wards-v2',value.province_id,c.signal).then(r=>{setWards(r.rows);setError("");}).catch(e=>{if(!c.signal.aborted)setError(e.message);});return()=>c.abort();
  },[options.ready,value.province_id,value.saved_address_id]);
  return <fieldset className={styles.journeyAddress}><legend>Địa chỉ giao hàng tại Việt Nam</legend>
    {options.source?.includes('Staging') && <p className={styles.inlineNotice}>GHN thử nghiệm · Báo giá thử nghiệm, chưa phải cước chính thức. Phí thực thu xác nhận trên phiếu giao.</p>}
    {!options.ready && <p role="status" className={styles.fieldError}>{options.reason}</p>}
    {options.saved_addresses?.length>0 && <label className={styles.field}>Địa chỉ đã lưu<select value={value.saved_address_id || ""} onChange={e=>{const saved=options.saved_addresses.find(a=>String(a.id)===e.target.value);onChange(saved?{...value,saved_address_id:saved.id,is_new_to_address:false,address_line:saved.address_line}:{...value,saved_address_id:undefined,is_new_to_address:true,province_id:"",to_ward_id_v2:"",address_line:""});}}><option value="">Nhập địa chỉ khác</option>{options.saved_addresses.map(a=><option key={a.id} value={a.id}>{a.label || a.address_line}{a.is_default ? " · Mặc định" : ""}</option>)}</select></label>}
    {value.saved_address_id ? <div className={styles.savedAddress}>{(() => {const saved=options.saved_addresses?.find(a=>String(a.id)===String(value.saved_address_id));return <><strong>{saved?.label || "Địa chỉ đã lưu"}{saved?.is_default ? " · Mặc định" : ""}</strong><p>{saved?.full_address || [saved?.address_line,saved?.ward_name,saved?.district_name,saved?.province_name].filter(Boolean).join(", ")}</p><small>{saved?.quote_compatible ? "Mapping địa chỉ cũ được GHN kiểm tra khi báo giá. Nếu không khớp, chọn Nhập địa chỉ khác để xác nhận địa chỉ hai cấp; sổ địa chỉ được giữ nguyên." : "Địa chỉ thiếu mapping GHN. Chọn Nhập địa chỉ khác và xác nhận tỉnh/thành, phường/xã để tính phí an toàn."}</small></>;})()}</div> : <>
      <SearchSelect label="Tỉnh/Thành phố" rows={provinces} value={value.province_id} disabled={!options.ready} onChange={id=>{setWards([]);onChange({...value,province_id:id,to_ward_id_v2:"",address_line:""});}}/>
      <SearchSelect key={value.province_id} label="Phường/Xã" rows={wards} value={value.to_ward_id_v2} disabled={!options.ready || !value.province_id} onChange={id=>onChange({...value,to_ward_id_v2:id})}/>
      <label className={styles.field}>Địa chỉ chi tiết<input aria-label="Địa chỉ chi tiết" value={value.address_line} maxLength={255} placeholder="Số nhà, đường, thôn/xóm…" onChange={e=>onChange({...value,address_line:e.target.value})}/></label>
    </>}
    {error && <p role="alert" className={styles.fieldError}>{error}</p>}
    {Object.entries(errors).map(([key,items])=><small key={key} className={styles.fieldError}>{items.join(' ')}</small>)}
  </fieldset>;
}
