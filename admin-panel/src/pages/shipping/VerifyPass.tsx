import {useCallback, useEffect, useRef, useState} from "react";
import {Alert, Button, Input, Modal, Tag} from "antd";
import {SafetyCertificateOutlined} from "@ant-design/icons";
import {PickupDraft} from "./PickupDraft";
import {verifyPass} from "./api";

const messages: Record<string,string> = {
  locked:"Đã nhập sai 5 lần. Tạm khóa xác minh trong 15 phút.",
  expired:"Mã hết hạn. Vui lòng để khách cấp lại mã trên chi tiết đơn hàng.",
  missing:"Khách cần mở chi tiết đơn hàng để yêu cầu cấp mã.",
  used:"Mã đã được sử dụng. Không thể xác minh lại.",
  wrong:"Mã chưa đúng. Vui lòng kiểm tra lại.",
  unpaid:"Cần thanh toán đủ và hoàn tất đối soát trước khi xác minh.",
  error:"Không thể xác minh. Kiểm tra nhân viên phụ trách, kho và trạng thái phiếu."
};

export function VerifyPass({task,warehouse,location,title,customer,packages,weight}:{
  task:string; warehouse:string; location:string; title:string; customer:string; packages:string[]; weight:string;
}) {
  const [open,setOpen]=useState(false);
  const [code,setCode]=useState("");
  const [busy,setBusy]=useState(false);
  const [status,setStatus]=useState("");
  const [until,setUntil]=useState(0);
  const pending=useRef(false);
  const run=useCallback(async(value?:string)=>{
    if(pending.current) return;
    pending.current=true;
    if(value) setBusy(true);
    const start=Date.now();
    try {
      const result=await verifyPass(task,warehouse,value);
      setStatus(result.status);
      setUntil(start + result.seconds*1000);
      if(result.status==="verified") setOpen(false);
    } catch { setStatus("error"); }
    finally {
      if(value) setCode("");
      pending.current=false;
      setBusy(false);
    }
  },[task,warehouse]);
  useEffect(()=>{void run()},[run]);
  useEffect(()=>{
    if(status!=="verified" && status!=="locked") return;
    const timer=setTimeout(()=>{setStatus("");void run()},Math.max(0,until-Date.now()));
    const refresh=()=>{if(document.visibilityState==="visible") void run()};
    const interval=setInterval(refresh,30000);
    window.addEventListener("focus",refresh);
    return ()=>{clearTimeout(timer);clearInterval(interval);window.removeEventListener("focus",refresh)};
  },[status,until,run]);
  const disabled=code.length!==6 || busy || status!=="ready" && status!=="wrong";
  const [clock,tick]=useState(Date.now);
  useEffect(()=>{
    if(status!=="verified")return;
    tick(Date.now());
    const timer=setInterval(()=>tick(Date.now()),1000);
    return ()=>clearInterval(timer);
  },[status,until]);
  const left=Math.max(0,Math.ceil((until-clock)/1000));
  const verified=status==="verified" && until>Date.now();
  return <>
    <PickupDraft task={task} warehouse={warehouse} title={title} until={verified?until:0}/>
    {verified ? <Tag color={left<300?"orange":"success"} icon={<SafetyCertificateOutlined/>}>Đã xác minh · Còn {String(Math.floor(left/60)).padStart(2,"0")}:{String(left%60).padStart(2,"0")}</Tag> : <>
    <Button type="primary" icon={<SafetyCertificateOutlined/>} onClick={()=>{setOpen(true);void run()}}>Xác minh mã nhận hàng</Button>
    <Modal open={open} centered width={510} rootClassName="pickup-ready-modal"
      title={<><SafetyCertificateOutlined/> Xác minh mã nhận hàng</>} cancelText="Đóng" okText="Xác minh"
      onCancel={()=>{if(!busy){setOpen(false);setCode("")}}} confirmLoading={busy}
      okButtonProps={{disabled}} onOk={()=>{if(!disabled) void run(code)}}>
      <div style={{background:"#f1f6ff",borderRadius:10,padding:16,lineHeight:2,overflowWrap:"anywhere"}}>
        <strong>{title}</strong> · <Tag color="green">Đã thanh toán đủ</Tag>
        <div>{customer} · {warehouse && <b>{location}</b>}</div>
        <div>{packages.length} kiện · {weight} · {packages.join(", ")}</div>
      </div>
      <p>Nhập 6 chữ số khách xuất trình tại kho.</p>
      <Input aria-label="Mã nhận hàng" type="password" inputMode="numeric" autoComplete="off"
        style={{fontSize:26,letterSpacing:10,textAlign:"center",padding:10,marginBottom:14}}
        placeholder="••••••" value={code} disabled={busy}
        onChange={e=>setCode(e.target.value.replace(/\D/g,"").slice(0,6))}
        onPressEnter={()=>{if(!disabled) void run(code)}}/>
      <Alert type={messages[status]?"warning":"info"} showIcon message={messages[status] || "Xác minh có hiệu lực 30 phút. Hàng vẫn ở kho sau bước này."}/>
    </Modal>
    </>}
  </>;
}
