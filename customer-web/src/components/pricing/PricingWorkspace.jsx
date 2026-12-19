import { useEffect, useState } from "react";
import { BadgeInfo, Boxes, CircleDollarSign, Headphones, Layers3, PackageCheck, ShoppingCart, ShieldCheck, Truck } from "lucide-react";
import LivePriceCalculator from "./LivePriceCalculator.jsx";
import { methodKey, methodsFor } from "./shippingMethods.js";
import { getPublicPricing, money, dateTime } from "../../api/publicPricing.js";
import styles from "./PricingWorkspace.module.css";

const offeredAdditions = [
  { id: "wooden", name: "Đóng gỗ", message: "Báo giá sau kiểm tra" },
  { id: "shock_protection", name: "Bọc chống sốc", message: "Báo giá sau kiểm tra" },
];

export default function PricingWorkspace({ account = false }) {
  const [catalogue, setCatalogue] = useState(null);
  const [error, setError] = useState("");
  const [selection, setSelection] = useState("");
  const [activeMethod,setActiveMethod]=useState("normal");
  const [refresh, setRefresh] = useState(0);
  const [bulky, setBulky] = useState(false);
  const [deliveryMethod,setDeliveryMethod]=useState("pickup");
  useEffect(() => {
    const refreshRates = () => setRefresh((n) => n + 1);
    const interval = window.setInterval(refreshRates, 60000);
    window.addEventListener("focus", refreshRates);
    return () => { window.clearInterval(interval); window.removeEventListener("focus", refreshRates); };
  }, []);
  useEffect(() => {
    const controller = new AbortController();
    getPublicPricing(controller.signal).then((data) => {
      setCatalogue({
        ...data,
        additional_services: offeredAdditions,
        quoted_additional_service_ids: (data.additional_services || []).map(service => service.id),
      });
      setError("");
      setSelection((current) => data.options.some((o) => o.key === current) ? current : data.options.find((o) => o.rate && methodKey(o)==="normal")?.key || data.options.find((o)=>methodKey(o)==="normal")?.key || "");
    }).catch((e) => { if (!controller.signal.aborted) setError(e.message); });
    return () => controller.abort();
  }, [refresh]);
  const option = catalogue?.options.find((o) => o.key === selection);
  const services = methodsFor(catalogue?.options || []);
  function selectMethod(key) {
    setActiveMethod(key);
    setSelection(catalogue.options.find((o)=>methodKey(o)===key && o.route_id===option?.route_id)?.key || catalogue.options.find((o)=>methodKey(o)===key)?.key || "");
  }
  const rate = option?.rate;
  const overview = catalogue && (<section className={styles.overview} aria-label="Thông tin giá dịch vụ">
          <article><span className={styles.icon}><CircleDollarSign /></span><div><h2>Tỷ giá CNY/VND Việt Trung</h2><strong>{catalogue.exchange_rate ? `1 CNY = ${money(catalogue.exchange_rate.rate)}` : "Liên hệ xác nhận"}</strong><p>{catalogue.exchange_rate ? `Hiệu lực: ${dateTime(catalogue.exchange_rate.effective_from || catalogue.exchange_rate.updated_at)}` : "Chưa có tỷ giá phù hợp để quy đổi."}</p>{catalogue.exchange_rate?.reference_stale && <p role="status">Nguồn tham chiếu chưa cập nhật; đang dùng tỷ giá Việt Trung đã duyệt.</p>}{catalogue.exchange_rate?.rate_attribution_url && <a href="https://www.exchangerate-api.com" target="_blank" rel="noreferrer">Rates By Exchange Rate API</a>}</div></article>
          <article><span className={styles.icon}><ShoppingCart /></span><div><h2>Phí mua hộ</h2><strong>{catalogue.purchase_fee?.status === "available" ? catalogue.purchase_fee.card.name : "Chưa có biểu phí áp dụng"}</strong><p>{catalogue.purchase_fee?.message}</p></div></article>
          <article><span className={styles.icon}><Truck /></span><div><h2>{account ? "Phí giao nội địa" : "Phí vận chuyển"}</h2><strong>{account ? "Xác nhận trên phiếu giao" : "Theo trọng lượng tính cước"}</strong><p>{account ? "GHN báo giá tham khảo theo địa chỉ" : "Phân biệt phương thức và tuyến nhận"}</p></div></article>
          {!account && <article><span className={styles.icon}><Layers3 /></span><div><h2>Dịch vụ gia tăng</h2><strong>Theo nhu cầu của bạn</strong><p>Đóng gỗ và bọc chống sốc</p></div></article>}
        </section>);
  return <div className={`${styles.page} ${account ? styles.accountWorkspace : ""}`}><div className={`${account ? "" : "container"} ${styles.content}`}>
      {catalogue?.demo && <div className={styles.demoBanner}><BadgeInfo size={19} /><div><strong>DEMO QA · Dữ liệu thử nghiệm</strong><span>Biểu phí chỉ phục vụ tính thử, không áp dụng cho đơn hàng thật.</span></div></div>}
      {error && <div role="alert" className={styles.alert}>{error}<button onClick={() => setRefresh((n) => n + 1)}>Thử lại</button></div>}
      {!catalogue && !error && <p className={styles.loading} role="status">Đang tải bảng giá dịch vụ…</p>}
      {catalogue && <>
        {!account && overview}
        <div className={styles.workspace}>
          <div className={styles.leftColumn}>
            {catalogue.purchase_fee?.details && <section className={styles.card}><h2>Biểu phí mua hộ đang áp dụng</h2><p>{catalogue.purchase_fee.message} · Phiên bản {catalogue.purchase_fee.card.version}</p><div className={styles.tableWrap}><table><thead><tr><th>{catalogue.purchase_fee.card.calculation_method==="progressive_tier"?"Phần tiền hàng (VND)":"Tiền hàng toàn đơn (VND)"}</th><th>Tỷ lệ</th></tr></thead><tbody>{catalogue.purchase_fee.details.map(b=><tr key={b.id}><td>{money(b.amount_from_vnd)} – {b.amount_to_vnd == null ? "Không giới hạn" : money(b.amount_to_vnd)}</td><td>{Number(b.percentage).toLocaleString("vi-VN",{maximumFractionDigits:4})}%</td></tr>)}</tbody></table></div></section>}
            {account && overview}
            <section className={styles.card} aria-labelledby="shipping-heading">
              <div className={styles.sectionHeading}><span className={styles.icon}><Truck /></span><div><h2 id="shipping-heading">Cước vận chuyển Trung Quốc – Việt Nam</h2><p>Tra cứu giá theo dịch vụ và tuyến. Cước cuối cùng được xác nhận sau khi cân đo tại kho.</p></div></div>
              <p className={styles.pricingScope}>{option?.pricing_scope === "account" ? "Bảng giá theo chính sách tài khoản" : "Bảng giá công khai"}</p>
              <div className={styles.tariffControls}>
                <div className={styles.pills} role="tablist" aria-label="Phương thức xem bảng giá">{services.map((s) => <button type="button" role="tab" key={s.key} aria-selected={activeMethod===s.key} aria-pressed={activeMethod===s.key} onClick={() => selectMethod(s.key)}>{s.name}</button>)}</div>
                <div className={styles.unitTabs} role="group" aria-label="Cách tính cước"><button type="button" aria-pressed={!bulky} onClick={() => setBulky(false)}><PackageCheck size={16} />Theo kg</button><button type="button" aria-pressed={bulky} onClick={() => setBulky(true)}><Boxes size={16} />Hàng cồng kềnh</button></div>
              </div>
              {option && <div className={styles.routeLine}><span>{option.route_name}</span><span>Nhận tại {option.destination}</span></div>}
              {option?.eta_min_days && <p className={styles.muted}>Thời gian dự kiến: {option.eta_min_days}{option.eta_max_days && option.eta_max_days!==option.eta_min_days ? `–${option.eta_max_days}` : ""} ngày từ khi xuất kho Trung Quốc.</p>}
              {rate ? <><div className={styles.tableWrap}><table><caption>{catalogue.demo ? "Bảng cước DEMO QA" : "Đơn giá đang áp dụng"} · {option.service_name}</caption><thead><tr><th scope="col">Khoảng trọng lượng</th><th scope="col">Đơn giá (VND)</th><th scope="col">Cách áp dụng</th></tr></thead><tbody>{rate.details.map((d, i) => <tr key={i}><td>{Number(d.min).toLocaleString("vi-VN")} {d.max ? `– ${Number(d.max).toLocaleString("vi-VN")}` : "trở lên"} kg</td><td><strong>{money(d.price)}<small>/{d.type === "fixed" ? "kiện" : "kg"}</small></strong></td><td>{rate.method === "progressive" ? "Từng phần khối lượng" : d.type === "fixed" ? "Phí cố định" : "Toàn bộ khối lượng"}</td></tr>)}</tbody></table></div><div className={styles.tariffMeta}><span>{rate.method === "progressive" ? "Cước lũy tiến theo từng bậc" : "Cước theo bậc toàn bộ khối lượng"}</span><span>Hiệu lực từ {rate.effective_from}{rate.effective_to ? ` đến ${rate.effective_to}` : ""}</span></div></> : <div className={styles.emptyPrice}><Truck size={30} /><h3>Chưa có bảng cước thương mại phù hợp</h3><p>{option?.configuration_error || "Chưa có phương thức và tuyến vận chuyển với giá bán đã được xác nhận để công khai. Việt Trung sẽ báo cước riêng theo thông tin lô hàng của bạn."}</p><a href="#pricing-contact">Liên hệ nhận báo giá</a></div>}
              <div className={styles.infoNote}><BadgeInfo size={18} /><p>{bulky ? catalogue.weight_policy?.bulky : "Lưu ý: giá cước phụ thuộc phương thức, tuyến nhận và trọng lượng tính phí. Các khoản chưa xác định sẽ được báo riêng trước khi xác nhận."}</p></div>
            </section>
            <section className={styles.card} aria-labelledby="additional-heading"><div className={styles.sectionHeading}><span className={styles.icon}><Layers3 /></span><div><h2 id="additional-heading">Dịch vụ gia tăng</h2><p>Chọn dịch vụ phù hợp; mức phí được xác nhận theo tình trạng hàng.</p></div></div><div className={styles.additionalGrid}>{catalogue.additional_services.map((s) => <article key={s.id}>{s.id === "shock_protection" ? <ShieldCheck /> : <Boxes />}<h3>{s.name}</h3><p>{s.id === "shock_protection" ? "Bảo vệ sản phẩm bằng lớp đệm phù hợp." : "Gia cố kiện hàng bằng khung hoặc thùng gỗ."}</p><span>{s.message}</span></article>)}</div><p className={styles.muted}>Bảo hiểm, lưu kho và các yêu cầu khác: liên hệ để xác nhận điều kiện, phạm vi hỗ trợ và phí áp dụng.</p></section>
            <section className={styles.policyNote}><BadgeInfo size={20} /><div><h3>Hiểu đúng khoản tạm tính</h3><p>Tiền hàng và cước dự kiến được tính riêng. Ship nội địa Trung Quốc, phí mua hộ, dịch vụ gia tăng và giao nội địa Việt Nam chỉ được cộng khi đã xác nhận.</p><p>{catalogue.exchange_rate?.notice}</p><button type="button" onClick={() => setRefresh((n) => n + 1)}>Tra cứu lại dữ liệu giá</button></div></section>
          </div>
          <LivePriceCalculator account={account} catalogue={catalogue} selection={selection} onSelection={setSelection} activeMethod={activeMethod} onMethodChange={selectMethod} bulky={bulky} onBulkyChange={setBulky} deliveryMethod={deliveryMethod} onDeliveryMethodChange={setDeliveryMethod} />
        </div>
        <section id="pricing-contact" className={styles.contact}><span className={styles.contactIcon}><Headphones /></span><div><h2>Bạn cần báo giá phù hợp với đơn hàng?</h2><p>Việt Trung hỗ trợ xác nhận tuyến, phương thức vận chuyển và các khoản phí trước khi bạn đặt hàng.</p></div><a href={account ? "/tai-khoan/ho-tro" : "/#ho-tro"}>Liên hệ tư vấn</a></section>
      </>}
    </div>
  </div>;
}
