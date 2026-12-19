import {useEffect, useRef, useState} from "react";
import {Alert, Button, Modal, Tag} from "antd";
import {AuditOutlined, CheckCircleFilled, CloseOutlined, CloudUploadOutlined, CodeSandboxOutlined,
  CreditCardOutlined, DeleteOutlined, ScanOutlined, UserOutlined, ZoomInOutlined} from "@ant-design/icons";
import {finalizePickup, pickupDraft, shippingErrorMessage} from "./api";
import "./pickup-draft.css";

type Check = {id:number; checked:boolean; condition:string};
type Photo = {id?:string; src:string};
type Form = {kind:"owner"|"proxy"; name:string; phone:string; authority:string; note:string; checks:Check[]; issues:string[]};
type Draft = {
  blocked:boolean; version:number; staff:string; warehouse:string; editor?:string; savedAt?:string; complete:boolean;
  owner:{name:string;phone:string}; form:Form; photos:Photo[];
  parcels:Array<{id:number;order:string;code:string;weight:number}>;
  payment:{codes:string[];total:number;paid:number;deposit:number;credit:number;remaining:number};
};
const money=(n:number)=>Number(n).toLocaleString("vi-VN")+" đ";
const fileData=(file:File)=>new Promise<Photo>((resolve,reject)=>{
  const reader=new FileReader();
  reader.onload=()=>resolve({src:String(reader.result)});
  reader.onerror=()=>reject(new Error("Không đọc được ảnh."));
  reader.readAsDataURL(file);
});
const pad=(n:number)=>String(n).padStart(2,"0");

export function PickupDraft({task,warehouse,title,until}:{task:string;warehouse:string;title:string;until:number}) {
  const [draft,set]=useState<Draft>();
  const [open,show]=useState(false);
  const [busy,wait]=useState(false);
  const [confirm,ask]=useState(false);
  const [accepted,accept]=useState(false);
  useEffect(()=>{if(!until){ask(false);accept(false)}},[until]);
  const [dirty,mark]=useState(false);
  const [error,warn]=useState("");
  const [scan,enter]=useState("");
  const [preview,zoom]=useState("");
  const [now,tick]=useState(Date.now);
  const lock=useRef(false);
  const seconds=Math.max(0,Math.ceil((until-now)/1000));
  useEffect(()=>{
    tick(Date.now());
    if(!until){show(false);zoom("");return}
    const timer=setInterval(()=>tick(Date.now()),1000);
    return ()=>clearInterval(timer);
  },[until]);

  async function sync(save=false){
    if(lock.current || Date.now()>=until) return;
    lock.current=true;wait(true);warn("");
    try {
      const input=save && draft ? {...draft.form,version:draft.version,
        keep:draft.photos.flatMap(p=>p.id?[p.id]:[]),images:draft.photos.filter(p=>!p.id).map(p=>p.src)}:undefined;
      const data:Draft=JSON.parse(await pickupDraft(task,warehouse,input));
      data.form.checks=data.parcels.map(p=>data.form.checks.find(c=>c.id===p.id) || {id:p.id,checked:false,condition:"ok"});
      if(!save && dirty && draft && data.version===draft.version){
        set({...data,form:draft.form,photos:draft.photos});
      }else{
        set(data);mark(false);
        if(!save && dirty) warn("Đang xem phiên bản mới nhất do hồ sơ đã thay đổi.");
      }
      enter("");show(Date.now()<until);
    }catch(e){warn(shippingErrorMessage(e))}
    finally{wait(false);lock.current=false}
  }
  if(!until || !seconds) return null;
  const enabled=!!draft?.version && draft.complete && !draft.blocked && !dirty && !scan.trim() && !draft.payment.remaining;
  async function finish(){
    if(!enabled || !draft || !accepted || lock.current || Date.now()>=until)return;
    lock.current=true;wait(true);warn("");
    try{
      await finalizePickup(task,warehouse,draft.version);
      window.location.reload();
    }catch(e){warn(shippingErrorMessage(e));ask(false);accept(false);wait(false);lock.current=false}
  }
  const update=(changes:Partial<Form>,photos?:Photo[])=>{
    if(!draft)return;
    set({...draft,form:{...draft.form,...changes},photos:photos??draft.photos});mark(true);warn("");
  };
  const form=draft?.form;
  const change=(id:number,change:Partial<Check>)=>update({checks:form?.checks.map(c=>c.id===id?{...c,...change}:c)});
  const compare=()=>{
    if(!draft || !form || !scan.trim())return;
    const code=scan.trim();
    const rows=draft.parcels.filter(p=>p.code?.trim()===code);
    const row=rows[0];
    const issue=rows.length!==1 ? "Mã sai hoặc không duy nhất" : form.checks.find(c=>c.id===row.id)?.checked ? "Đã kiểm tra kiện này" : "";
    if(issue){
      const msg=issue+" · "+code;
      if(!form.issues.includes(msg) && form.issues.length<30) update({issues:[...form.issues,msg]});
      else warn(msg);
    }else change(row.id,{checked:true});
    enter("");
  };
  const upload=async(files:File[])=>{
    if(!draft || !files.length || lock.current)return;
    if(files.length+draft.photos.length>5 || files.some(f=>!["image/jpeg","image/png","image/webp"].includes(f.type)||!f.size||f.size>2097152)){
      warn("Chọn tối đa 5 ảnh JPG, PNG hoặc WEBP, mỗi ảnh không quá 2 MB.");return;
    }
    wait(true);lock.current=true;
    try{
      const added=await Promise.all(files.map(fileData));
      update({},[...draft.photos,...added]);
    }catch{warn("Không đọc được ảnh. Vui lòng chọn lại.")}
    finally{lock.current=false;wait(false)}
  };
  const checked=form?.checks.filter(c=>c.checked && c.condition==="ok").length||0;
  const pay=draft?.payment;
  const close=()=>{if(!busy){show(false);zoom("");enter("");warn("")}};
  return <>
    <Button type="primary" icon={<AuditOutlined/>} loading={!open && busy} onClick={()=>sync()}>
      {draft?.version?"Xem hồ sơ bàn giao":"Lập biên bản bàn giao"}
    </Button>
    {!open && error && <Tag color="red">{error}</Tag>}
    {draft && form && pay && <Modal rootClassName="handover-draft" open={open} width={1100} centered
      closable={!busy} maskClosable={false} closeIcon={<CloseOutlined/>} onCancel={close}
      title={<div className="hd-title"><AuditOutlined/><div>Biên bản bàn giao tại kho<small>{title} · {draft.warehouse} · {draft.staff}</small></div>
        <span style={seconds<300?{color:"#ffb54c"}:undefined}><CheckCircleFilled/> Đã xác minh · Còn {pad(Math.floor(seconds/60))}:{pad(seconds%60)}</span></div>}
      footer={<div className="hd-actions">
        <div><b>{dirty?"Có thay đổi chưa lưu":draft.version?draft.complete?"Đủ thông tin · Chưa bàn giao":"Đã lưu nháp · Chưa bàn giao":"Bản nháp · Chưa bàn giao"}</b>
          {draft.savedAt && <small>{draft.editor} · {new Date(draft.savedAt).toLocaleString("vi-VN",{timeZone:"Asia/Ho_Chi_Minh"})}</small>}</div>
        <Button disabled={busy} onClick={close}>Đóng</Button>
        <Button loading={busy && !confirm} disabled={!dirty || !!scan.trim()} onClick={()=>sync(true)}>Lưu hồ sơ</Button>
        <Button type="primary" disabled={!enabled || busy} onClick={()=>{accept(false);ask(true)}}>Xác nhận bàn giao</Button>
      </div>}>
      <fieldset disabled={busy} className="hd-grid">
        <section><h3><UserOutlined/>Thông tin người nhận</h3>
          <div className="hd-switch">{(["owner","proxy"] as const).map(kind=><button key={kind}
            type="button" aria-pressed={form.kind===kind} onClick={()=>{if(kind!==form.kind)update({kind,authority:"",...(kind==="owner"?draft.owner:{name:"",phone:""})})}}>
            {kind==="owner"?"Chính chủ":"Người nhận thay"}</button>)}</div>
          <div className="hd-fields"><label>Họ và tên<input maxLength={120} readOnly={form.kind==="owner"} value={form.name||""} onChange={e=>update({name:e.target.value})}/></label>
          <label>Điện thoại<input type="tel" maxLength={25} readOnly={form.kind==="owner"} value={form.phone||""} onChange={e=>update({phone:e.target.value})}/></label></div>
          {form.kind==="proxy" && <label>Căn cứ ủy quyền *<input placeholder="Nội dung hoặc tham chiếu ủy quyền" maxLength={500} value={form.authority} onChange={e=>update({authority:e.target.value})}/></label>}
        </section>
        <section><h3><CreditCardOutlined/>Thanh toán <Tag color="green">Đã thanh toán đủ</Tag></h3>
          <div className="hd-money"><span>Phiếu thanh toán</span><strong>{pay.codes.join(", ")}</strong>
          <span>Tổng nghĩa vụ</span><b>{money(pay.total)}</b>
          <span>Đã thanh toán (gồm cọc)</span><b>{money(pay.paid+pay.deposit+pay.credit)}</b></div>
          <div className="hd-zero">Còn phải thu <b>{money(pay.remaining)}</b></div>
        </section>
        <section><h3><CodeSandboxOutlined/>Kiểm tra kiện hàng <Tag color={checked===draft.parcels.length?"green":"gold"}>{checked}/{draft.parcels.length} kiện</Tag></h3>
          <div className="hd-scan"><input aria-label="Quét mã kiện" placeholder="Quét hoặc nhập mã kiện" value={scan} maxLength={110}
            onChange={e=>enter(e.target.value)} onKeyDown={e=>{if(e.key==="Enter"){e.preventDefault();compare()}}}/>
            <button type="button" onClick={compare}><ScanOutlined/> Đối chiếu</button></div>
          <div className="hd-table"><table><thead><tr><th></th><th>Đơn / Mã kiện</th><th>Khối lượng</th><th>Tình trạng</th></tr></thead>
            <tbody>{draft.parcels.map((p,i)=>{
              const c=form.checks[i];
              return <tr key={p.id}><td><input aria-label={"Xác nhận "+p.code} type="checkbox" checked={c.checked} onChange={e=>change(p.id,{checked:e.target.checked})}/></td>
                <td><small>{p.order}</small><strong>{p.code || "#"+p.id}</strong></td><td>{Number(p.weight).toLocaleString("vi-VN")} kg</td>
                <td><select aria-label={"Tình trạng "+p.code} value={c.condition} onChange={e=>change(p.id,{condition:e.target.value})}>
                  <option value="ok">Nguyên vẹn</option><option value="missing">Thiếu kiện</option>
                  <option value="wrong">Sai kiện</option><option value="damaged">Hư hỏng</option></select></td></tr>
            })}</tbody></table></div>
          {checked<draft.parcels.length && <p>Chưa kiểm tra đủ hoặc còn kiện sai lệch. Chỉ có thể lưu nháp.</p>}
          {form.issues.map(issue=><p key={issue}>{issue} <button type="button" onClick={()=>update({issues:form.issues.filter(x=>x!==issue)})}>Đã xử lý</button></p>)}
        </section>
        <section><h3><CloudUploadOutlined/>Bằng chứng bàn giao <Tag>{draft.photos.length}/5 ảnh</Tag></h3>
          <label className="hd-upload"><CloudUploadOutlined/> Chọn ảnh minh chứng hoặc biên bản ký nhận
            <small>JPG, PNG, WEBP · tối đa 2 MB/ảnh · cần ít nhất 1 ảnh</small>
            <input aria-label="Chọn ảnh" type="file" multiple accept="image/jpeg,image/png,image/webp" onChange={e=>{void upload(Array.from(e.target.files||[]));e.target.value=""}}/></label>
          <div className="hd-gallery">{draft.photos.map((p,i)=><div key={p.id||i}><button type="button" aria-label="Phóng to ảnh" onClick={()=>zoom(p.src)}><img src={p.src} alt={"Minh chứng "+(i+1)}/><ZoomInOutlined/></button>
            <button type="button" aria-label="Xóa ảnh nháp" onClick={()=>update({},draft.photos.filter((_,j)=>i!==j))}><DeleteOutlined/></button></div>)}</div>
          <label>Ghi chú bổ sung<textarea rows={2} maxLength={1500} value={form.note} placeholder="Ghi chú khi kiểm tra tại kho…" onChange={e=>update({note:e.target.value})}/></label>
        </section>
        {!!preview && <button className="hd-preview" aria-label="Đóng ảnh" onClick={()=>zoom("")}><img src={preview} alt="Minh chứng bàn giao"/><CloseOutlined/></button>}
      </fieldset>
      {draft.blocked && <Alert type="warning" message="Hồ sơ đang bị khóa. Kiểm tra tranh chấp và trạng thái đơn hàng."/>}
      {error && <Alert type="error" showIcon message={error}/>}
    </Modal>}
    {confirm && draft && <Modal open centered title="Xác nhận bàn giao tại kho" cancelText="Hủy" okText="Xác nhận hoàn tất"
      onCancel={()=>{if(!busy)ask(false)}} onOk={finish} okButtonProps={{disabled:!accepted || !enabled}} confirmLoading={busy}>
      <p><strong>{draft.form.name}</strong> · {draft.warehouse}</p>
      <p>{draft.parcels.length} kiện · {draft.parcels.reduce((n,p)=>n+Number(p.weight),0).toLocaleString("vi-VN")} kg · <Tag color="green">Đã thanh toán đủ</Tag></p>
      <Alert type="warning" showIcon message="Thao tác này ghi nhận thực xuất kho và khóa biên bản. Không thể hủy nhiệm vụ sau khi bàn giao."/>
      <label style={{display:"block",marginTop:16}}><input type="checkbox" checked={accepted} disabled={busy} onChange={e=>accept(e.target.checked)}/> Tôi xác nhận đã bàn giao đầy đủ hàng hóa cho người nhận</label>
    </Modal>}
  </>;
}

type RecordData=Draft & {record:{number:string;task:string;export:string;at:string;verified:string;address:string}};
const localTime=(value:string)=>new Date(value).toLocaleString("vi-VN",{timeZone:"Asia/Ho_Chi_Minh"});
export function PickupRecord({task,warehouse}:{task:string;warehouse:string}){
  const [data,set]=useState<RecordData>();
  const [error,warn]=useState("");
  const [busy,wait]=useState(false);
  async function view(){
    wait(true);warn("");
    try{
      const result=JSON.parse(await pickupDraft(task,warehouse));
      if(!result.record) throw Error();
      set(result);
    } catch{warn("Không thể mở biên bản. Kiểm tra quyền truy cập và nhân viên phụ trách.")}
    finally{wait(false)}
  }
  const r=data?.record;
  return <>
    <Button type="primary" loading={busy} onClick={view}>Xem biên bản bàn giao</Button>
    {error && <Tag color="red">{error}</Tag>}
    {data && r && <Modal open width={820} onCancel={()=>set(undefined)} rootClassName="pickup-record"
      footer={<><Button onClick={()=>set(undefined)}>Đóng</Button><Button type="primary" onClick={()=>window.print()}>In biên bản A4</Button></>}>
      <article className="receipt-sheet">
        <header><b>VietTrung Order</b><span>{r.number}</span></header>
        <h2>BIÊN BẢN BÀN GIAO HÀNG TẠI KHO</h2>
        <center>{r.task} · {r.export} · {localTime(r.at)}</center>
        <p><b>Kho bàn giao</b> · {data.warehouse} — {r.address}<br/>
        <b>Nhân viên</b> · {data.staff} · Đã xác minh mã lúc {localTime(r.verified)}<br/>
        <b>Khách hàng</b> · {data.owner.name} · {data.owner.phone}<br/>
        <b>{data.form.kind==="proxy"?"Người nhận thay":"Người nhận"}</b> · {data.form.name} · {data.form.phone}
        {data.form.authority && <> · {data.form.authority}</>}</p>
        <table><thead><tr><th>Đơn hàng</th><th>Mã kiện</th><th>Khối lượng</th><th>Tình trạng</th></tr></thead>
        <tbody>{data.parcels.map(p=><tr key={p.id}><td>{p.order}</td><td>{p.code}</td><td>{p.weight} kg</td><td>Đã kiểm tra, nguyên vẹn</td></tr>)}</tbody></table>
        <p><b>{data.parcels.length} kiện · {data.parcels.reduce((n,p)=>n+Number(p.weight),0).toLocaleString("vi-VN")} kg</b> · {data.payment.codes.join(", ")}</p>
        <section>Tổng nghĩa vụ <b>{money(data.payment.total)}</b> · Đã thanh toán và khấu trừ <b>{money(data.payment.paid+data.payment.deposit+data.payment.credit)}</b> · Còn thu <b>{money(data.payment.remaining)}</b></section>
        <p>Ghi chú · {data.form.note || "—"}</p>
        <aside>{data.photos.map(p=><a key={p.id} href={p.src} download="minh-chung"><img src={p.src} alt="Minh chứng bàn giao"/></a>)}</aside>
        <footer>{["Người giao","Người nhận"].map(t=><div key={t}><b>{t}</b><br/>(Ký và ghi rõ họ tên)</div>)}</footer>
      </article>
    </Modal>}
  </>;
}
