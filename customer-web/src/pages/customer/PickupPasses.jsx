import {useEffect, useState} from "react";
import {Check, Clock3, Copy, Eye, EyeOff, Info, Warehouse} from "lucide-react";
import {getPickupPasses, updatePurchaseCheckout} from "../../api/customerPortal";
import "./pickup-pass.css";

const payments = {
  paid:"Đã thanh toán đủ", current:"Đã thanh toán các phiếu hiện có",
  partial:"Đã thanh toán một phần", unpaid:"Chưa thanh toán", review:"Đang đối soát"
};
const zone = {timeZone:"Asia/Ho_Chi_Minh"};
function vietnamTime(seconds) {
  const date = new Date(seconds * 1000);
  return date.toLocaleTimeString("vi-VN",{...zone,hour:"2-digit",minute:"2-digit"})+" · "+
    date.toLocaleDateString("vi-VN",{...zone,day:"2-digit",month:"2-digit",year:"numeric"});
}

function Pass({item,renew,busy}) {
  const [visible,show]=useState(false);
  const [expanded,expand]=useState(false);
  const [feedback,setFeedback]=useState("");
  const [expired,setExpired]=useState(item.expires<=item.now);
  useEffect(()=>{
    const timer=setTimeout(()=>setExpired(true),Math.max(0,(item.expires-item.now)*1000));
    const hide=()=>{if(document.hidden) show(false)};
    document.addEventListener("visibilitychange",hide);
    return ()=>{clearTimeout(timer);document.removeEventListener("visibilitychange",hide)};
  },[item.expires,item.now]);
  const copy=async()=>{
    try {await navigator.clipboard.writeText(item.code);setFeedback("Đã sao chép")}
    catch {show(true);setFeedback("Hãy sao chép thủ công")}
  };
  const time=vietnamTime(item.expires);
  const extra=item.packages.length-1;
  return <section className="vt-pass" aria-label="Mã nhận hàng tại kho">
    <div className="vt-place">
      <span className="vt-warehouse"><Warehouse size={29} strokeWidth={1.75}/></span>
      <div><div className="vt-line"><strong>{item.warehouse}</strong><span className="vt-ready">Chờ khách đến nhận</span></div>
        <div className="vt-address">{item.address}</div></div>
    </div>
    <div className="vt-parcels">
      <span>Kiện hàng</span>
      <div className="vt-line"><strong>{item.packages[0]}</strong>
        {extra>0 && <button type="button" aria-expanded={expanded} onClick={()=>expand(!expanded)}>{expanded?"Thu gọn":"+"+extra+" kiện"}</button>}
      </div>
      {expanded && item.packages.slice(1).map((value,i)=><div key={i}>{value}</div>)}
    </div>
    <div className="vt-ticket">
      <div className="vt-line">Mã nhận hàng
        <button className="vt-help" type="button" aria-label="Hướng dẫn bảo mật">
          <Info size={15}/><span role="tooltip">Chỉ xuất trình mã cho nhân viên khi đến nhận hàng tại kho. Không chia sẻ mã với người khác.</span>
        </button>
      </div>
      {expired ? <div className="vt-line"><span>{item.expires?"Mã đã hết hạn":"Chưa cấp mã"}</span>
        <button type="button" disabled={busy} onClick={()=>renew(item.id)}>{item.expires?"Cấp lại mã":"Yêu cầu cấp mã"}</button></div>
      : item.consumed ? <><b>Đã xác minh mã</b><small><Clock3 size={15}/>Cấp lại từ {time}</small></> :
        <><div className="vt-line vt-digits">
          <strong>{visible?item.code:"••••••"}</strong>
          <button type="button" aria-label={visible?"Ẩn mã":"Hiện mã"} onClick={()=>show(!visible)}>{visible?<EyeOff size={19}/>:<Eye size={19}/>}</button>
          <button type="button" aria-label="Sao chép mã" onClick={copy}>{feedback==="Đã sao chép"?<Check size={18}/>:<Copy size={18}/>}</button>
        </div>
        <small title="Giờ Việt Nam"><Clock3 size={15}/>Hết hạn {time}</small>
        {feedback && <small role="status">{feedback}</small>}</>}
    </div>
  </section>;
}

export function usePickupPasses(orderId) {
  const [result,set]=useState(null);
  const [busy,wait]=useState(false);
  const [error,warn]=useState("");
  useEffect(()=>{
    if(!orderId) return;
    let active=true;
    const load=()=>getPickupPasses(orderId).then(data=>{if(active)set({...data,orderId})}).catch(()=>{if(active)set(null)});
    load();
    window.addEventListener("focus",load);
    return ()=>{active=false;window.removeEventListener("focus",load)};
  },[orderId]);
  const renew=async task=>{
    wait(true);warn("");
    try {set({...await updatePurchaseCheckout(orderId,{action:"renew_pickup_pass",task}),orderId})}
    catch {warn("Chưa cấp được mã. Vui lòng tải lại trang và thử lại sau.")}
    finally {wait(false)}
  };
  if(!orderId || result?.orderId!==orderId || (!result.passes?.length && !result.received?.length)) return {};
  const {passes,received=[],completed}=result;
  const overview=completed && received.length ? {payment:"paid"} : result.overview;
  return {
    status:received.length ? <span className="vt-ready vt-progress">{completed?"Hoàn thành":"Đã nhận một phần"}</span> : overview && <span className="vt-ready vt-progress">{overview.all_ready?"Chờ khách đến nhận":"Một phần chờ nhận"}</span>,
    payment:overview && <span className={"vt-balance vt-"+overview.payment}>{payments[overview.payment]}</span>,
    cards:<div className="vt-passes">{received.map((time,i)=><section className="vt-pass" key={i}>
      <strong><Check size={18}/> Đã nhận hàng tại kho</strong><span>{vietnamTime(time)}</span>
    </section>)}{passes.map(item=><Pass key={[orderId,item.id,item.expires].join("-")} item={item} renew={renew} busy={busy}/>)}{error && <p role="alert">{error}</p>}</div>
  };
}
