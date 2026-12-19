import { useEffect, useState } from "react";
import { MapPin, Plus, Truck, X } from "lucide-react";
import { getDomesticLocations, getDomesticServices, quoteDomesticDelivery, money, dateTime } from "../../api/publicPricing.js";
import styles from "./PricingWorkspace.module.css";

const emptyPackage = () => ({weight_kg:"",length:"",width:"",height:""});
export default function DomesticDeliveryPanel({ options, originId, method, onMethodChange, onInputChange }) {
  const [form,setForm]=useState({warehouse_id:originId || options.warehouses[0]?.id || "",province_id:"",district_id:"",ward_code:"",address_line:"",service_id:"",insurance_value:"",packages:[emptyPackage()]});
  const [formOrigin,setFormOrigin]=useState(originId);
  if(formOrigin!==originId){
    setFormOrigin(originId);
    if(originId)setForm(old=>({...old,warehouse_id:originId,service_id:""}));
  }
  const [provinces,setProvinces]=useState([]), [districts,setDistricts]=useState([]), [wards,setWards]=useState([]), [services,setServices]=useState([]);
  const [lookupError,setLookupError]=useState("");
  const [submitted,setSubmitted]=useState(false), [revision,setRevision]=useState(0), [output,setOutput]=useState({});
  const key=JSON.stringify([form,revision,method]);
  const state=output.key===key ? output : {};
  useEffect(()=>{onInputChange(form);},[form,onInputChange]);
  useEffect(()=>{
    if(!options.ready || method!=="delivery")return;
    const c=new AbortController();
    getDomesticLocations("provinces",null,c.signal).then((r)=>setProvinces(r.rows)).catch((e)=>{if(!c.signal.aborted)setLookupError(e.message);});
    return()=>c.abort();
  },[options.ready,method]);
  useEffect(()=>{
    if(!options.ready || !form.province_id)return;
    const c=new AbortController();
    getDomesticLocations("districts",form.province_id,c.signal).then((r)=>setDistricts(r.rows)).catch((e)=>{if(!c.signal.aborted)setLookupError(e.message);});
    return()=>c.abort();
  },[options.ready,form.province_id]);
  useEffect(()=>{
    if(!options.ready || !form.district_id)return;
    const c=new AbortController();
    getDomesticLocations("wards",form.district_id,c.signal).then((r)=>setWards(r.rows)).catch((e)=>{if(!c.signal.aborted)setLookupError(e.message);});
    if(form.warehouse_id)getDomesticServices(form.warehouse_id,form.district_id,c.signal).then((r)=>setServices(r.rows)).catch((e)=>{if(!c.signal.aborted)setLookupError(e.message);});
    return()=>c.abort();
  },[options.ready,form.district_id,form.warehouse_id]);
  useEffect(()=>{
    if(!submitted || method!=="delivery")return;
    const c=new AbortController();
    const timer=setTimeout(async()=>{
      setOutput({key,loading:true});
      try {const result=await quoteDomesticDelivery(form,c.signal);if(!c.signal.aborted)setOutput({key,result});}
      catch(e){if(!c.signal.aborted)setOutput({key,error:e.message,fields:e.fields});}
    },500);
    return()=>{clearTimeout(timer);c.abort();};
  },[form,key,submitted,method]);
  function change(name,value){setLookupError("");setForm((old)=>({...old,[name]:value,saved_address_id:undefined,...(name==="province_id"?{district_id:"",ward_code:"",service_id:""}:name==="district_id"||name==="warehouse_id"?{ward_code:name==="district_id"?"":old.ward_code,service_id:""}:{})}));}
  function field(name,label,control){return <label key={name} className={styles.field}>{label}{control}{state.fields?.[name]?.map((e)=><small className={styles.fieldError} key={e}>{e}</small>)}</label>;}
  return <section className={styles.card} id="giao-noi-dia"><div className={styles.sectionHeading}><span className={styles.icon}><Truck /></span><div><h2>Giao hàng nội địa Việt Nam</h2><p>Từ kho Việt Trung đến địa chỉ nhận. Tách riêng với ship tại Trung Quốc và cước Trung Quốc – Việt Nam.</p></div></div>
    <div className={styles.deliveryChoice}><label><input type="radio" name="domestic_method" checked={method==="pickup"} onChange={()=>onMethodChange("pickup")} />Nhận tại kho Việt Trung</label><label><input type="radio" name="domestic_method" checked={method==="delivery"} onChange={()=>onMethodChange("delivery")} />Giao tận địa chỉ</label></div>
    {method==="pickup" ? <div className={styles.infoNote}><MapPin size={18}/><div><p>Không phát sinh chặng giao tận nhà.</p>{field("warehouse_id","Kho nhận tại Việt Nam",<select value={form.warehouse_id} disabled={!!originId} onChange={(e)=>change("warehouse_id",e.target.value)}><option value="">Chọn kho đang hoạt động</option>{options.warehouses.map((w)=><option key={w.id} value={w.id}>{w.name}</option>)}</select>)}</div></div> : <form className={styles.domesticForm} noValidate onSubmit={(e)=>{e.preventDefault();if(!options.ready)return;setSubmitted(true);setRevision((n)=>n+1);}}>
      {!options.ready && <p role="status" className={styles.inlineNotice}>{options.reason}</p>}
      {options.source?.includes("Staging") && options.ready && <p className={styles.demoBanner}>GHN thử nghiệm · Báo giá thử, không áp dụng cho khách thật.</p>}
      {field("warehouse_id","Kho xuất tại Việt Nam",<select value={form.warehouse_id} disabled={!!originId} onChange={(e)=>change("warehouse_id",e.target.value)}><option value="">Chọn kho gửi</option>{options.warehouses.map((w)=><option key={w.id} value={w.id}>{w.name}</option>)}</select>)}
      {options.saved_addresses?.length>0 && <label className={styles.field}>Địa chỉ đã lưu<select value={form.saved_address_id || ""} onChange={(e)=>{const a=options.saved_addresses.find((a)=>String(a.id)===e.target.value);if(a)setForm((old)=>({...old,saved_address_id:a.id,province_id:a.province_code,district_id:a.district_code,ward_code:a.ward_code,address_line:a.address_line,service_id:""}));else setForm((old)=>({...old,saved_address_id:undefined}));}}><option value="">Nhập địa chỉ khác</option>{options.saved_addresses.map((a)=><option key={a.id} value={a.id}>{a.label || a.address_line} · {a.province_name}</option>)}</select></label>}
      <div className={styles.shippingInputs}>{field("province_id","Tỉnh / thành nhận",<select disabled={!options.ready} value={form.province_id} onChange={(e)=>{setDistricts([]);setWards([]);change("province_id",e.target.value);}}><option value="">{options.ready?"Chọn tỉnh / thành":"Danh mục GHN chưa sẵn sàng"}</option>{provinces.map((p)=><option key={p.province_id} value={p.province_id}>{p.name}</option>)}</select>)}{field("district_id","Quận / huyện theo GHN",<select disabled={!options.ready || !form.province_id} value={form.district_id} onChange={(e)=>{setWards([]);change("district_id",e.target.value);}}><option value="">Chọn quận / huyện</option>{districts.map((d)=><option key={d.district_id} value={d.district_id}>{d.name}</option>)}</select>)}</div>
      {field("ward_code","Phường / xã theo GHN",<select disabled={!options.ready || !form.district_id} value={form.ward_code} onChange={(e)=>change("ward_code",e.target.value)}><option value="">Chọn phường / xã</option>{wards.map((w)=><option key={w.ward_code} value={w.ward_code}>{w.name}</option>)}</select>)}
      {field("address_line","Địa chỉ nhận chi tiết",<input value={form.address_line} maxLength={255} placeholder="Số nhà, tên đường" onChange={(e)=>change("address_line",e.target.value)} />)}
      <p className={styles.muted}>{options.address_notice}</p>
      <div className={styles.parcels}><h3>Thông tin từng kiện giao nội địa</h3><p>Nhập cân và kích thước dự kiến của từng kiện; số đo sau gom kiện cần kho xác nhận.</p>{form.packages.map((p,i)=><fieldset key={i}><legend>Kiện {i+1}</legend><div>{[["weight_kg","Cân nặng (kg)"],["length","Dài (cm)"],["width","Rộng (cm)"],["height","Cao (cm)"]].map(([n,label])=>field(`packages.${i}.${n}`,label,<input type="number" aria-label={`Kiện ${i+1} ${label}`} min="0.001" step="any" value={p[n]} onChange={(e)=>setForm((old)=>({...old,packages:old.packages.map((row,j)=>j===i?{...row,[n]:e.target.value}:row)}))} />))}</div>{form.packages.length>1 && <button type="button" onClick={()=>setForm((old)=>({...old,packages:old.packages.filter((_,j)=>j!==i)}))}><X size={14}/>Bỏ kiện</button>}</fieldset>)}<button type="button" disabled={form.packages.length>=20} onClick={()=>setForm((old)=>({...old,packages:[...old.packages,emptyPackage()]}))}><Plus size={15}/>Thêm kiện</button></div>
      <div className={styles.shippingInputs}>{field("service_id","Dịch vụ GHN",<select value={form.service_id} onChange={(e)=>change("service_id",e.target.value)}><option value="">Tự chọn dịch vụ phù hợp</option>{services.map((s)=><option key={s.service_id} value={s.service_id}>{s.name}</option>)}</select>)}{field("insurance_value","Giá trị khai giá (VND)",<input type="number" min="0" max={options.max_insurance_value} value={form.insurance_value} placeholder="Không khai giá: để trống" onChange={(e)=>change("insurance_value",e.target.value)} />)}</div>
      {lookupError && <p role="alert" className={styles.fieldError}>{lookupError}</p>}
      {state.error && <p role="alert" className={styles.fieldError}>{state.fields && Object.keys(state.fields).length?"Vui lòng kiểm tra địa chỉ và thông tin từng kiện.":state.error}</p>}
      {state.result && <div className={styles.domesticResult}><span>{state.result.source}</span><h3>Báo giá giao nội địa: <strong>{money(state.result.carrier_fee_vnd)}</strong></h3><p>{state.result.service_name} · {state.result.package_count} kiện · {state.result.dimensions.weight} gram</p><p>{state.result.notice}</p><small>Báo lúc {dateTime(state.result.calculated_at)}</small></div>}
      <button className={styles.calculateButton} disabled={!options.ready || state.loading}>{state.loading?"Đang hỏi cước GHN…":"Tính phí giao nội địa"}</button>
      {!options.ready && <p className={styles.muted}>Chưa có phí GHN dự kiến; phí thực thu được xác nhận trên phiếu giao. <a href="#pricing-contact">Liên hệ báo giá</a>.</p>}
    </form>}
  </section>;
}
