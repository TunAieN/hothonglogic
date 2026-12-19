import { useCallback, useEffect, useRef, useState } from "react";
import { Alert, Button, Input, InputNumber, Modal, Segmented, Select, Tooltip } from "antd";
import { DollarOutlined, QrcodeOutlined, ReloadOutlined, WalletOutlined } from "@ant-design/icons";
import { collectPickup, fetchShippingTask, shippingErrorMessage, type PickupQr } from "./api";
import type { ShippingTask } from "./types";
import "./pickup-counter.css";

type Props = {task:ShippingTask; customer?:string|null; onSync:(task:ShippingTask)=>void};
type Voucher = NonNullable<ShippingTask["pickup_detail"]>["vouchers"][number];
const money = (n:number) => n.toLocaleString("vi-VN")+" đ";
const eligible = (v:Voucher) => v.remaining>0 && v.approval==="approved" && !v.bank_review
  && ["waiting_payment","partial_paid"].includes(v.status);

export function PickupCounter({task, customer, onSync}:Props) {
  const data = task.pickup_detail;
  const choices = data?.vouchers.filter(eligible) || [];
  const [selected,select] = useState("");
  const [error,setError] = useState("");
  const [refreshing,setRefreshing] = useState(false);
  const sequence = useRef(0);
  const refresh = useCallback(async (manual=false) => {
    const version = ++sequence.current;
    if (manual) setRefreshing(true);
    try {
      const updated = await fetchShippingTask(task.id);
      if (version !== sequence.current || updated.id !== task.id) return;
      setError("");
      onSync(updated);
    } catch (e) {
      if (version === sequence.current) setError(shippingErrorMessage(e));
    } finally {
      if (version === sequence.current) setRefreshing(false);
    }
  },[task.id,onSync]);

  useEffect(()=>{
    const tick = () => { if (!document.hidden) void refresh(); };
    const timer = window.setInterval(tick,selected?4000:15000);
    document.addEventListener("visibilitychange",tick);
    return ()=>{ clearInterval(timer); document.removeEventListener("visibilitychange",tick); };
  },[refresh,selected]);

  useEffect(()=>()=>{sequence.current++;},[]);
  const voucher = choices.find(v=>v.id===selected);
  useEffect(()=>{ if (!voucher) select(""); },[voucher]);
  if (!data?.can_collect || !data.warehouse_id) return null;
  return <>
    <Tooltip title={choices.length ? error : "Kiểm tra phê duyệt và đối soát ngân hàng"}>
      <Button type="primary" icon={<WalletOutlined/>} disabled={!choices.length}
        onClick={()=>{ select(choices[0].id); void refresh(true); }}>Thu tiền tại kho</Button>
    </Tooltip>
    {voucher && <CounterDialog key={voucher.id+"-"+voucher.remaining} task={task} customer={customer}
      voucher={voucher} choices={choices} select={select} refresh={refresh} refreshing={refreshing} error={error}/>}
  </>;
}

function CounterDialog({task,customer,voucher:v,choices,select,refresh,refreshing,error}:Omit<Props,"onSync"> & {
  voucher:Voucher; choices:Voucher[]; select:(id:string)=>void;
  refresh:(manual?:boolean)=>Promise<void>; refreshing:boolean; error:string;
}) {
  const [cash,setCash] = useState(true);
  const [amount,setAmount] = useState<number|null>(v.remaining);
  const [note,setNote] = useState("");
  const [confirm,setConfirm] = useState(false);
  const [busy,setBusy] = useState(false);
  const [warning,warn] = useState("");
  const [qr,setQr] = useState<PickupQr|null>(null);
  const [expired,setExpired] = useState(false);
  const [broken,setBroken] = useState(false);
  const lock = useRef(false);
  const receipt = useRef({payload:"",key:""});
  useEffect(()=>{
    if (!qr) return;
    const timer = window.setTimeout(()=>setExpired(true),Math.max(0,Date.parse(qr.expires_at)-Date.now()));
    return ()=>clearTimeout(timer);
  },[qr]);
  const invalid = !amount || !Number.isSafeInteger(amount) || amount<=0 || amount>v.remaining;
  const noInvoice = amount===v.remaining && !task.pickup_detail?.can_invoice;
  const submit = async () => {
    if (lock.current || !task.pickup_detail?.warehouse_id || (cash && (invalid || noInvoice || !confirm))) return;
    lock.current=true; setBusy(true); warn("");
    const payload=JSON.stringify([cash,amount,note]);
    if (!cash || receipt.current.payload!==payload) receipt.current={payload,key:crypto.randomUUID()};
    try {
      const result=await collectPickup({task:task.id,voucher:v.id,warehouse:task.pickup_detail.warehouse_id,
        amount:cash?Number(amount):v.remaining,expected:v.remaining,method:cash?"CASH":"VIETQR",
        key:receipt.current.key,note:cash?note.trim():undefined});
      if (!cash) { setQr(result.qr); setExpired(false); setBroken(false); }
    } catch(e) { warn(shippingErrorMessage(e)); setConfirm(false); }
    finally { await refresh(true); lock.current=false; setBusy(false); }
  };
  const close=()=>{ if(!busy) select(""); };
  return <Modal open centered width={670} className="pickup-counter" onCancel={close} maskClosable={false}
    title={<><WalletOutlined/> Thu tiền tại kho<small>{customer || "—"} · {task.task_code}</small></>}
    footer={<div className="pc-actions">
      <Button type="text" loading={refreshing} disabled={busy} icon={<ReloadOutlined/>} onClick={()=>void refresh(true)}>Làm mới</Button>
      <Button disabled={busy} onClick={()=>confirm?setConfirm(false):close()}>{confirm?"Quay lại":"Đóng"}</Button>
      {cash ? <Button type="primary" disabled={!!error || refreshing || invalid || noInvoice} loading={busy}
        onClick={()=>confirm?void submit():setConfirm(true)}>{confirm?"Xác nhận đã nhận tiền":"Kiểm tra tiền mặt"}</Button>
        : (!qr || expired) && <Button type="primary" loading={busy} disabled={!!error || refreshing} onClick={()=>void submit()}>{qr?"Tạo QR mới":"Tạo VietQR"}</Button>}
    </div>}>
    <div className="pc-top">
      {choices.length>1?<Select disabled={busy||confirm} value={v.id} onChange={select} options={choices.map(o=>({label:o.code,value:o.id}))}/>:<strong>{v.code}</strong>}
      <span>{task.warehouse_name}</span>
    </div>
    <div className="pc-summary">
      <div>Tổng nghĩa vụ<b>{money(v.subtotal)}</b></div>
      <div>Cọc đã khấu trừ<b>{money(v.deposit)}</b></div>
      {!!v.credit && <div>Tiền dư áp dụng<b>{money(v.credit)}</b></div>}
      <div>Đã thu thêm<b>{money(v.paid)}</b></div>
    </div>
    <div className="pc-due">Còn phải thu<strong>{money(v.remaining)}</strong></div>
    <Segmented block size="large" disabled={busy||confirm} value={cash?"cash":"qr"}
      onChange={value=>{setCash(value==="cash"); warn("");}}
      options={[{value:"cash",label:"Tiền mặt",icon:<DollarOutlined/>},{value:"qr",label:"Chuyển khoản VietQR",icon:<QrcodeOutlined/>}]}/>
    {cash ? confirm ? <Alert showIcon type="warning" title={"Đã nhận "+money(Number(amount))+" tiền mặt từ "+(customer||"khách hàng")+"?"}
      description={"Sau khi ghi nhận còn thu "+money(v.remaining-Number(amount))+". Chưa bàn giao hàng."}/>
      : <div className="pc-fields">
        <label>Tiền mặt thực nhận
          <InputNumber<number> size="large" suffix="đ" min={1} max={v.remaining} precision={0} controls={false}
            value={amount} formatter={n=>n?Number(n).toLocaleString("vi-VN"):""} parser={n=>Number(n?.replace(/\D/g,""))} onChange={setAmount}/>
        </label>
        <label>Ghi chú<Input size="large" placeholder="Không bắt buộc" maxLength={500} value={note} onChange={e=>setNote(e.target.value)}/></label>
      </div> : !qr || expired ? <Alert type={expired?"warning":"info"} showIcon title={expired?"QR đã hết hạn":"Tạo mã cho đúng số tiền còn thu. SePay sẽ tự xác nhận khi nhận được tiền."}/>
      : <div className="pc-qr">
        {broken?<Button onClick={()=>setBroken(false)}>Tải lại ảnh QR</Button>:<img alt="VietQR" referrerPolicy="no-referrer" src={qr.qr_url} onError={()=>setBroken(true)}/>}
        <div><b>{qr.bank.name}</b><strong>{qr.bank.account_number}</strong>{qr.bank.account_holder}
          <p>Số tiền <b>{money(qr.amount_vnd)}</b></p>
          Nội dung <b>{qr.reference}</b>
          <small>Hết hạn {new Date(qr.expires_at).toLocaleString("vi-VN")}</small>
          <small>Đang chờ SePay xác nhận</small>
        </div>
      </div>}
    {(warning || error || (cash && noInvoice)) && <Alert type="error" showIcon title={warning || error || "Thu đủ tiền mặt cần quyền lập hóa đơn."}/>}
  </Modal>;
}
