import FeeBreakdown from '../customer/FeeBreakdown.jsx';
import { useEffect, useMemo, useState } from "react";
import { Calculator, Check, ChevronDown, CircleHelp, MapPin } from "lucide-react";
import { estimatePublicPricing, money, dateTime } from "../../api/publicPricing.js";
import styles from "./PricingWorkspace.module.css";
import { methodKey, methodsFor } from "./shippingMethods.js";
import JourneyAddressFields from "./JourneyAddressFields.jsx";

const initial = { service_type:"purchase", product_price_cny:"", quantity:"1", weight_kg:"", actual_length:"", actual_width:"", actual_height:"", insurance_value:"", delivery_method:"pickup", additional_services:[] };
const displayMoney = (value) => value == null ? "—" : money(value);
export default function LivePriceCalculator({ catalogue, selection, onSelection, activeMethod, onMethodChange, bulky, onBulkyChange, deliveryMethod, onDeliveryMethodChange, domesticInput, account = false }) {
  const [form, setForm] = useState(initial);
  const [address,setAddress]=useState(() => {
    const saved = account && catalogue.domestic?.saved_addresses?.find(a => a.is_default && a.quote_compatible);
    return saved ? {saved_address_id:saved.id,is_new_to_address:false,address_line:saved.address_line} : {is_new_to_address:true,province_id:"",to_ward_id_v2:"",address_line:""};
  });
  const [copyMessage,setCopyMessage]=useState("");
  const [localBulky, setLocalBulky] = useState(false);
  const dimensions = bulky ?? localBulky;
  const [submitted, setSubmitted] = useState(false);
  const [revision, setRevision] = useState(0);
  const [response, setState] = useState({});
  const option = catalogue.options.find((o) => o.key === selection);
  const effectiveDelivery=deliveryMethod ?? form.delivery_method;
  const domesticOptions=catalogue.domestic || {ready:false,reason:"Chưa tải được thông tin GHN.",warehouses:[],saved_addresses:[]};
  const originWarehouseId=option?.warehouse_id || domesticOptions.warehouses?.[0]?.id;
  const journeyDomestic=useMemo(()=>domesticInput || {...address,warehouse_id:originWarehouseId,insurance_value:form.insurance_value || 0,
    packages:[{weight_kg:form.weight_kg,length:form.actual_length || null,width:form.actual_width || null,height:form.actual_height || null}]},
    [domesticInput,address,originWarehouseId,form.insurance_value,form.weight_kg,form.actual_length,form.actual_width,form.actual_height]);
  const selectedMethod=activeMethod || (option ? methodKey(option) : "normal");
  const requestKey = JSON.stringify([form, dimensions, selection, option, catalogue.fetched_at, revision,effectiveDelivery,journeyDomestic,selectedMethod]);
  const state = response.key === requestKey ? response : {};
  const services = methodsFor(catalogue.options);
  function update(key, value) { setCopyMessage(""); setState({}); setForm((old) => ({ ...old, [key]: value })); }
  useEffect(() => {
    if (!submitted) return;
    const controller = new AbortController();
    const timer = setTimeout(async () => {
      setState({ key:requestKey, loading:true });
      try {
        const quoteOptions = catalogue.quoted_additional_service_ids ?? catalogue.additional_services.map(service => service.id);
        const quoteIds = form.additional_services.filter(id => quoteOptions.includes(id));
        const result = await estimatePublicPricing({ ...form,
          additional_services: quoteIds,
          delivery_method:effectiveDelivery,
          ...(effectiveDelivery==="delivery" ? {domestic:journeyDomestic} : {}),
          measurement_mode: dimensions ? "dimensions" : "weight",
          ...(dimensions ? {} : { actual_length:"", actual_width:"", actual_height:"" }),
          service_id:option?.service_id, route_id:option?.route_id, warehouse_id:option?.warehouse_id,
        }, controller.signal);
        const awaitingQuote = catalogue.additional_services.filter(service =>
          form.additional_services.includes(service.id) && !quoteOptions.includes(service.id));
        if (!controller.signal.aborted) setState({ key:requestKey, result: {
          ...result, missing: [...(result.missing || []), ...awaitingQuote.map(service => `${service.name}: cần xác nhận báo giá.`)],
        } });
      } catch (error) { if (!controller.signal.aborted) setState({ key:requestKey, error:error.message, fields:error.fields }); }
    }, 350);
    return () => { clearTimeout(timer); controller.abort(); };
  }, [form, dimensions, option, submitted, requestKey,effectiveDelivery,journeyDomestic,catalogue]);
  function input(key, label, props = {}) {
    const error = state.fields?.[key]?.[0];
    return <label className={styles.field}>{label}<input aria-label={label} type="number" step="any" min="0" {...props} value={form[key]} onChange={(e) => update(key, e.target.value)} aria-invalid={!!error} aria-describedby={error ? `error-${key}` : undefined} />{error && <small id={`error-${key}`} className={styles.fieldError}>{error}</small>}</label>;
  }
  const result = state.result;
  async function copyQuote() {
    if (!result) return;
    const summary = ["Việt Trung Order · Ước tính", option?.pricing_scope === "account" ? "Chính sách tài khoản" : "Bảng giá công khai",
      `${form.service_type === "purchase" ? "Mua hộ" : "Ký gửi"} · ${option?.service_name} · ${option?.route_name}`,
      `Kho: ${option?.destination} · Cân tính phí: ${result.chargeable_weight} kg`,
      result.exchange_rate ? `Tỷ giá: ${money(result.exchange_rate.rate)}/CNY` : "",
      ...result.lines.map(line => `${line.label}: ${displayMoney(line.amount_vnd)}`),
      `GHN tham khảo: ${displayMoney(result.domestic?.carrier_fee_vnd)} · ${result.domestic?.source || "Nhận tại kho"}`,
      result.domestic?.destination_label || "", `Tổng cước vận chuyển dự kiến: ${displayMoney(result.shipping_total_vnd)}`,
      `Tổng khoản đã xác định: ${displayMoney(result.known_total_vnd)}`, `Cần xác nhận: ${(result.missing || []).join("; ")}`,
      result.shipping_total_source, "Phí mua hộ xác nhận theo đơn; phí giao thực thu xác nhận trên phiếu giao.",
      `Tính lúc ${dateTime(result.calculated_at)} · Chưa phải quyết toán.`,
    ].filter(Boolean).join("\n");
    try { await navigator.clipboard.writeText(summary); setCopyMessage("Đã sao chép tóm tắt báo giá."); }
    catch { setCopyMessage("Không thể sao chép. Vui lòng cho phép truy cập bộ nhớ tạm và thử lại."); }
  }
  const isPurchase = form.service_type === "purchase";
  const goods = result?.lines.find((line) => line.code === "goods");
  const freight = result?.lines.find((line) => line.code === "freight");
  const missing = result?.missing || (isPurchase ? ["Phí mua hộ và ship nội địa Trung Quốc", "Dịch vụ gia tăng, phụ phí thực tế (nếu có)"] : ["Dịch vụ gia tăng, phụ phí thực tế (nếu có)"]);
  return <aside className={styles.calculator} id="uoc-tinh"><header className={styles.calculatorHeader}><span><Calculator /></span><div><h2>Ước tính chi phí</h2><p>Kho Trung Quốc → Kho Việt Trung → Địa chỉ của bạn</p></div></header>
    <form noValidate onSubmit={(e) => { e.preventDefault(); setState({}); setSubmitted(true); setRevision((n) => n + 1); }}>
      <fieldset className={styles.serviceType}><legend>Loại dịch vụ</legend>{[["purchase","Mua hộ"],["consignment","Ký gửi"]].map(([value,label]) => <label key={value}><input type="radio" name="service_type" value={value} checked={form.service_type === value} onChange={() => update("service_type",value)} /><span>{label}</span></label>)}</fieldset>
      {isPurchase && <div className={styles.productInputs}>{input("product_price_cny","Giá sản phẩm (CNY)",{step:".01",placeholder:"Nhập giá sản phẩm"})}{input("quantity","Số lượng",{step:"1",min:"1"})}</div>}
      <div className={styles.shippingInputs}>
        <label className={styles.field}>Phương thức vận chuyển<select value={selectedMethod} onChange={(e) => { setState({}); if(onMethodChange)onMethodChange(e.target.value);else onSelection(catalogue.options.find(o=>methodKey(o)===e.target.value)?.key || ""); }} aria-invalid={!!state.fields?.service_id}>{services.map((s) => <option key={s.key} value={s.key}>{s.name}</option>)}</select>{state.fields?.service_id && <small className={styles.fieldError}>Vui lòng chọn phương thức và tuyến khả dụng.</small>}</label>
        <label className={styles.field}>Tuyến vận chuyển<select value={selection} onChange={(e) => { setState({}); onSelection(e.target.value); }}><option value="">Chọn tuyến vận chuyển</option>{catalogue.options.filter((o) => methodKey(o)===selectedMethod).map((o) => <option key={o.key} value={o.key}>{o.route_name}</option>)}</select></label>
      </div>
      {!catalogue.options.length && <p className={styles.inlineNotice}>Tuyến vận chuyển cần được xác nhận. Bạn vẫn có thể xem khoản tiền hàng quy đổi; liên hệ Việt Trung để nhận cước phù hợp.</p>}
      <div className={styles.weightInputs}>{input("weight_kg","Trọng lượng dự kiến (kg)",{step:".001",placeholder:"Nhập trọng lượng"})}<label className={styles.bulkyToggle}><span>Hàng cồng kềnh</span><span><input aria-label="Hàng cồng kềnh / nhập kích thước" type="checkbox" checked={dimensions} onChange={(e) => { setState({}); if (onBulkyChange) onBulkyChange(e.target.checked); else setLocalBulky(e.target.checked); }} /><span>Nhập kích thước kiện</span></span></label></div>
      {(dimensions || effectiveDelivery==='delivery') && <fieldset className={styles.dimensions}><legend>Kích thước kiện hàng (cm)</legend><div>{input("actual_length","Dài (cm)")}{input("actual_width","Rộng (cm)")}{input("actual_height","Cao (cm)")}</div><p>{dimensions?'Cước áp dụng theo cân thực tế hoặc cân quy đổi, lấy giá trị lớn hơn.':'Có thể để trống để hỏi GHN theo cân khai báo. Nhập kích thước nếu có; hàng cồng kềnh cần bật quy đổi.'}</p></fieldset>}
      <fieldset className={styles.extras}><legend>Dịch vụ gia tăng <span>(tùy chọn, báo giá riêng)</span></legend><div>{catalogue.additional_services.map((service) => <label key={service.id}><input type="checkbox" checked={form.additional_services.includes(service.id)} onChange={(e) => update("additional_services",e.target.checked ? [...form.additional_services,service.id] : form.additional_services.filter((id) => id !== service.id))} />{service.name}</label>)}</div></fieldset>
      <div className={styles.shippingInputs}><label className={styles.field}>Điểm nhận theo tuyến<span className={styles.destination}><MapPin size={16} /><span>{option?.destination || "Liên hệ xác nhận điểm nhận"}</span></span></label><label className={styles.field}>Nhận hàng tại Việt Nam<select value={effectiveDelivery} onChange={(e) => {update("delivery_method",e.target.value);onDeliveryMethodChange?.(e.target.value);}}><option value="pickup">Nhận tại kho</option><option value="delivery">Giao tận địa chỉ</option></select></label></div>
      <label className={styles.field}>Kho nhận Việt Nam / Kho gửi GHN<select value={journeyDomestic.warehouse_id || ""} onChange={e=>{const next=catalogue.options.find(o=>methodKey(o)===selectedMethod && String(o.warehouse_id)===e.target.value);if(next)onSelection(next.key);}}>{domesticOptions.warehouses?.map(w=><option key={w.id} value={w.id} disabled={!catalogue.options.some(o=>methodKey(o)===selectedMethod && o.warehouse_id===w.id)}>{w.name}</option>)}</select></label>
      {effectiveDelivery==='delivery' && <><JourneyAddressFields options={domesticOptions} value={address} onChange={setAddress} errors={result?.domestic?.fields || {}}/>{input("insurance_value","Giá trị khai giá (VND)",{step:"1",placeholder:"Không khai giá: để trống"})}</>}
      <div className={styles.result} aria-live="polite" aria-busy={!!state.loading}>
        <section className={styles.known}><h3>Khoản đã xác định <CircleHelp size={14} /></h3><dl>{isPurchase && <><div><dt>Tiền hàng (VND)</dt><dd>{displayMoney(goods?.amount_vnd)}</dd></div><div><dt>Phí mua hộ</dt><dd>{displayMoney(result?.lines?.find(line=>line.code==="purchase_fee")?.amount_vnd)}</dd></div></>}<div><dt>Cước Trung Quốc – Việt Nam</dt><dd>{displayMoney(freight?.amount_vnd)}</dd></div><div><dt>Giao nội địa Việt Nam</dt><dd>{effectiveDelivery==="pickup"?"Không giao nhà":displayMoney(result?.domestic?.customer_fee_vnd)}</dd></div><div className={styles.total}><dt>Tổng khoản đã xác định</dt><dd>{displayMoney(result?.known_total_vnd)}</dd></div></dl><FeeBreakdown fee={result?.purchase_fee}/></section>
        <section className={styles.pending}><h3>Cần báo giá / xác nhận</h3><ul>{missing.map((item) => <li key={item}><Check size={14} /><span>{item}</span></li>)}</ul></section>
      </div>
      {state.loading && <p role="status" className={styles.resultMessage}>Đang lấy giá và tính chi phí…</p>}
      {state.error && <p role="alert" className={styles.fieldError}>{state.fields && Object.keys(state.fields).length ? "Kiểm tra các trường được đánh dấu." : state.error}</p>}
      {result && <div className={styles.resultMeta}>
        <section className={styles.journeyTotals} aria-label="Cước vận chuyển dự kiến"><h3>Cước vận chuyển dự kiến</h3><dl><div><dt>Trung Quốc → Việt Nam</dt><dd>{displayMoney(freight?.amount_vnd)}</dd></div><div><dt>Việt Nam → Địa chỉ khách</dt><dd>{effectiveDelivery==='pickup'?'Không phát sinh':displayMoney(result.domestic?.carrier_fee_vnd)}</dd></div><div><dt>Tổng cước vận chuyển</dt><dd>{displayMoney(result.shipping_total_vnd)}</dd></div></dl><p>{result.shipping_total_source}{result.domestic?.staging?' · Chưa phải giá production.':''}</p><p>Phí giao thực thu xác nhận trên phiếu giao. Tổng cước vận chuyển tách riêng tiền hàng và phí mua hộ.</p></section>
        <p>Loại dịch vụ: {isPurchase?"Mua hộ":"Ký gửi"} · {services.find(m=>m.key===selectedMethod)?.name}. Tuyến: {option?.route_name || "Chưa có tuyến thương mại phù hợp"}.</p>
        {result.domestic?.carrier_fee_vnd != null && <div className={styles.domesticResult}><strong>{result.domestic.source}</strong><p>Từ {result.domestic.warehouse_name || option?.destination} → {result.domestic.destination_label}</p><p>{result.domestic.notice}</p></div>}
        {result.domestic?.error && <p className={styles.fieldError}>Giao nội địa: {result.domestic.error}</p>}
        {result.product_total_cny && <p>Giá trị hàng: {Number(result.product_total_cny).toLocaleString("vi-VN")} CNY{result.exchange_rate ? ` · Tỷ giá sử dụng: ${money(result.exchange_rate.rate)}/CNY` : ""}</p>}
        <p>Cân dự kiến: {result.actual_weight} kg · Quy đổi: {result.volumetric_weight} kg · Tính phí: <strong>{result.chargeable_weight} kg</strong>.</p>
        {result.rate_terms?.charged_tiers?.length > 0 && <details><summary>Chi tiết cước từng bậc <ChevronDown size={14} /></summary><ul>{result.rate_terms.charged_tiers.map((tier) => <li key={tier.id}>{tier.charged_weight} kg · {money(tier.unit_price)}/kg: {money(tier.amount_before_rounding)}</li>)}</ul></details>}
        <p>Tính lúc {dateTime(result.calculated_at)}. Đây là khoản tạm tính trước khi cân đo, kiểm hàng; chưa phải số tiền quyết toán.</p>
      </div>}
      <button className={styles.calculateButton} type="submit" disabled={state.loading}><Calculator size={18} />{state.loading ? "Đang tính…" : account && submitted ? "Tính lại" : "Tính chi phí vận chuyển"}</button>
      {account && <><div className={styles.quoteActions}>{result && <button type="button" onClick={copyQuote}>Sao chép tóm tắt báo giá</button>}<a href={isPurchase ? "/tai-khoan/tao-don" : "/tai-khoan/ky-gui/tao-moi"}>{isPurchase ? "Tạo yêu cầu mua hộ" : "Khai báo ký gửi"}</a></div>{copyMessage && result && <p role="status">{copyMessage}</p>}</>}
      <p className={styles.formFootnote}>Chỉ cộng khoản đã xác định. <a href="#pricing-contact">Liên hệ nhận báo giá đầy đủ</a>.</p>
    </form>
  </aside>;
}
