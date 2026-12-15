import { useEffect, useMemo, useState } from "react";
import ValueAddedSelector from './ValueAddedSelector.jsx';
import { valueAddedScope } from './valueAddedScope.js';
import { Check, Home, LoaderCircle, MapPin, Pencil, Plus, Star, Trash2 } from "lucide-react";
import { createCustomerAddress, deleteCustomerAddress, getAddressDistricts, getAddressProvinces, getAddressWards, getPurchaseCheckoutOptions, setDefaultCustomerAddress, updateCustomerAddress } from "../../api/customerPortal.js";
import { useCustomerAddressBook as useAddressBook } from './useCustomerAddressBook.js';
import { EmptyState, FieldError, Modal } from "./PortalComponents.jsx";
import { checkoutPaymentLabels, formatVnd } from "../../utils/customerFormatters.js";
import PurchaseFeeSummary from "./PurchaseFeeSummary.jsx";
import CheckoutSummary from "./CheckoutSummary.jsx";
import { getTotals } from "../../services/customerLocalCart.js";
import css from "./CustomerAddressBook.module.css";

const emptyForm = { label: "Nhà riêng", receiver_name: "", receiver_phone: "", province_code: "", province_name: "", district_code: "", district_name: "", ward_code: "", ward_name: "", address_line: "", delivery_note: "", is_default: false };
const errorText = (error) => error?.message || "Không thể xử lý địa chỉ. Vui lòng thử lại.";

export function AddressForm({ initialValue, onSaved, onCancel }) {
  const [form, setForm] = useState(() => ({ ...emptyForm, ...(initialValue || {}) }));
  const [provinces, setProvinces] = useState([]); const [districts, setDistricts] = useState([]); const [wards, setWards] = useState([]);
  const [loading, setLoading] = useState(false); const [error, setError] = useState("");
  useEffect(() => { getAddressProvinces().then((v) => setProvinces(v.provinces || [])).catch((e) => setError(errorText(e))); }, []);
  useEffect(() => { if (form.province_code) getAddressDistricts(form.province_code).then((v) => setDistricts(v.districts || [])).catch((e) => setError(errorText(e))); }, [form.province_code]);
  useEffect(() => { if (form.district_code) getAddressWards(form.district_code).then((v) => setWards(v.wards || [])).catch((e) => setError(errorText(e))); }, [form.district_code]);
  const set = (key, value) => setForm((current) => ({ ...current, [key]: value }));
  const submit = async (event) => { event.preventDefault(); setLoading(true); setError(""); try { const response = await (initialValue?.id ? updateCustomerAddress(initialValue.id, form) : createCustomerAddress(form)); onSaved(response.address); } catch (reason) { setError(errorText(reason)); } finally { setLoading(false); } };
  return <form className={css.form} onSubmit={submit} noValidate><div className={css.formGrid}>
    <label><span>Họ tên người nhận *</span><input value={form.receiver_name} maxLength="150" onChange={(e) => set("receiver_name", e.target.value)} required /></label>
    <label><span>Số điện thoại *</span><input value={form.receiver_phone} maxLength="30" inputMode="tel" onChange={(e) => set("receiver_phone", e.target.value)} required /></label>
    <label><span>Tỉnh/Thành phố *</span><select value={form.province_code} onChange={(e) => { const option = e.target.selectedOptions[0]; setForm((current) => ({ ...current, province_code: e.target.value, province_name: option?.dataset.name || "", district_code: "", district_name: "", ward_code: "", ward_name: "" })); }} required><option value="">Chọn Tỉnh/Thành phố</option>{provinces.map((item) => <option key={item.province_id} value={item.province_id} data-name={item.name}>{item.name}</option>)}</select></label>
    <label><span>Quận/Huyện vận chuyển *</span><select value={form.district_code} onChange={(e) => { const option = e.target.selectedOptions[0]; setForm((current) => ({ ...current, district_code: e.target.value, district_name: option?.dataset.name || "", ward_code: "", ward_name: "" })); }} required><option value="">Chọn Quận/Huyện</option>{districts.map((item) => <option key={item.district_id} value={item.district_id} data-name={item.name}>{item.name}</option>)}</select></label>
    <label><span>Phường/Xã *</span><select value={form.ward_code} onChange={(e) => { const option = e.target.selectedOptions[0]; setForm((current) => ({ ...current, ward_code: e.target.value, ward_name: option?.dataset.name || "" })); }} required><option value="">Chọn Phường/Xã</option>{wards.map((item) => <option key={item.ward_code} value={item.ward_code} data-name={item.name}>{item.name}</option>)}</select></label>
    <label><span>Nhãn địa chỉ</span><select value={form.label} onChange={(e) => set("label", e.target.value)}><option>Nhà riêng</option><option>Văn phòng</option><option>Khác</option></select></label>
    <label className={css.full}><span>Địa chỉ chi tiết *</span><input value={form.address_line} maxLength="255" placeholder="Số nhà, tên đường, tòa nhà..." onChange={(e) => set("address_line", e.target.value)} required /></label>
    <label className={css.full}><span>Ghi chú giao hàng</span><textarea value={form.delivery_note || ""} maxLength="500" onChange={(e) => set("delivery_note", e.target.value)} placeholder="Ví dụ: gọi trước khi giao" /></label>
    <label className={`${css.checkbox} ${css.full}`}><input type="checkbox" checked={Boolean(form.is_default)} onChange={(e) => set("is_default", e.target.checked)} /><span>Đặt làm địa chỉ mặc định</span></label>
  </div><FieldError>{error}</FieldError><footer className={css.formActions}><button type="button" onClick={onCancel}>Hủy</button><button className={css.primary} disabled={loading}>{loading ? <LoaderCircle className={css.spin} /> : <Check />}{initialValue?.id ? "Lưu thay đổi" : "Thêm địa chỉ"}</button></footer></form>;
}

function AddressCard({ address, selected, selectable, onSelect, onEdit, onDelete, onDefault, busy }) {
  return <article className={`${css.card} ${selected ? css.selected : ""}`}>{selectable && <button className={css.selectArea} type="button" onClick={() => onSelect(address.id)} aria-pressed={selected} aria-label={`Chọn địa chỉ ${address.label}`} />}<header><span className={css.icon}><Home /></span><div><strong>{address.label || "Địa chỉ giao hàng"}</strong><p>{address.receiver_name} · {address.receiver_phone}</p></div>{address.is_default && <em><Star />Mặc định</em>}</header><p className={css.address}><MapPin />{address.full_address}</p>{address.delivery_note && <small>Ghi chú: {address.delivery_note}</small>}{!selectable && <footer><button onClick={() => onEdit(address)}><Pencil />Sửa</button>{!address.is_default && <button onClick={() => onDefault(address.id)} disabled={busy}><Star />Đặt mặc định</button>}<button className={css.danger} onClick={() => onDelete(address)} disabled={busy}><Trash2 />Xóa</button></footer>}{selectable && <span className={css.radio}>{selected && <Check />}</span>}</article>;
}

export function AddressBook() {
  const { addresses, loading, error, load } = useAddressBook(); const [editing, setEditing] = useState(null); const [formOpen, setFormOpen] = useState(false); const [busy, setBusy] = useState(false); const [feedback, setFeedback] = useState("");
  const remove = async (address) => { if (!window.confirm(`Xóa địa chỉ “${address.label}”?`)) return; setBusy(true); try { await deleteCustomerAddress(address.id); setFeedback("Đã xóa địa chỉ."); await load(); } catch (reason) { setFeedback(errorText(reason)); } finally { setBusy(false); } };
  const makeDefault = async (id) => { setBusy(true); try { await setDefaultCustomerAddress(id); setFeedback("Đã cập nhật địa chỉ mặc định."); await load(); } catch (reason) { setFeedback(errorText(reason)); } finally { setBusy(false); } };
  return <section className={css.book}><div className={css.toolbar}><div><strong>{addresses.length} địa chỉ</strong><span>Mỗi đơn sẽ lưu một bản chụp độc lập.</span></div><button className={css.primary} onClick={() => { setEditing(null); setFormOpen(true); }}><Plus />Thêm địa chỉ</button></div>{feedback && <p className={css.feedback}>{feedback}</p>}{error && <p className={css.error}>{error}</p>}{loading ? <div className={css.loading}><LoaderCircle className={css.spin} />Đang tải sổ địa chỉ...</div> : addresses.length ? <div className={css.grid}>{addresses.map((address) => <AddressCard key={address.id} address={address} onEdit={(value) => { setEditing(value); setFormOpen(true); }} onDelete={remove} onDefault={makeDefault} busy={busy} />)}</div> : <EmptyState title="Bạn chưa có địa chỉ nhận hàng" description="Thêm địa chỉ đầu tiên để sử dụng khi gửi yêu cầu mua hộ." />}<Modal open={formOpen} onClose={() => setFormOpen(false)} title={editing ? "Chỉnh sửa địa chỉ" : "Thêm địa chỉ nhận hàng"} description="Thông tin này chỉ dùng cho giao hàng tại Việt Nam." icon={MapPin} className={css.modal}><AddressForm initialValue={editing} onCancel={() => setFormOpen(false)} onSaved={async () => { setFormOpen(false); setFeedback(editing ? "Đã cập nhật địa chỉ." : "Đã thêm địa chỉ."); await load(); }} /></Modal></section>;
}

export function AddressSelectionModal({ open, onClose, onConfirm, busy }) {
  const { addresses, loading, error, load } = useAddressBook(open); const [selectedId, setSelectedId] = useState(null); const [formOpen, setFormOpen] = useState(false);
  const effectiveSelectedId = addresses.some((item) => item.id === selectedId) ? selectedId : (addresses.find((item) => item.is_default)?.id || addresses[0]?.id || null);
  const selected = useMemo(() => addresses.find((item) => item.id === effectiveSelectedId), [addresses, effectiveSelectedId]);
  return <Modal open={open} onClose={onClose} title="Chọn địa chỉ nhận hàng" description="Đơn hàng sẽ lưu bản chụp của địa chỉ được chọn." icon={MapPin} className={css.selectionModal}><div className={css.selectionBody}>{error && <p className={css.error}>{error}</p>}{loading ? <div className={css.loading}><LoaderCircle className={css.spin} />Đang tải địa chỉ mới nhất...</div> : addresses.length ? <div className={css.selectionList}>{addresses.map((address) => <AddressCard key={address.id} address={address} selectable selected={address.id === effectiveSelectedId} onSelect={setSelectedId} />)}</div> : !formOpen && <EmptyState title="Bạn chưa có địa chỉ nhận hàng" description="Thêm địa chỉ ngay tại đây; sản phẩm trong giỏ vẫn được giữ nguyên." />}{formOpen ? <AddressForm onCancel={() => setFormOpen(false)} onSaved={async (address) => { setFormOpen(false); await load(); setSelectedId(address.id); }} /> : <button className={css.addInline} onClick={() => setFormOpen(true)}><Plus />Thêm địa chỉ nhận hàng</button>}</div>{!formOpen && <footer className={css.selectionActions}><button onClick={onClose}>Hủy</button><button className={css.primary} disabled={!selected || busy} onClick={() => onConfirm(selected.id)}>{busy ? <LoaderCircle className={css.spin} /> : <Check />}Xác nhận địa chỉ và gửi yêu cầu</button></footer>}</Modal>;
}

export function PurchaseCheckoutModal({ onClose, onConfirm, busy, items = [], initial, submitError }) {
  const [delivery, setDelivery] = useState(initial?.delivery_method ?? "");
  const [payment, setPayment] = useState(initial?.collection_method ?? "");
  const [warehouseId, setWarehouseId] = useState(String(initial?.warehouse?.id ?? ""));
  const [confirmed, setConfirmed] = useState(false);
  const [addressId, setAddressId] = useState(initial?.customer_address_id ?? null);
  const [editor, setEditor] = useState(null);
  const [options, setOptions] = useState(null);
  const [optionsError, setOptionsError] = useState("");
  const [serviceKey, setServiceKey] = useState("");
  const [selectedValueAdded, setSelectedValueAdded] = useState([]);
  const [valueAddedScopes, setValueAddedScopes] = useState({});
  const pickup = delivery === "pickup_at_warehouse";
  const { addresses, loading, error, load } = useAddressBook(delivery === "delivery");
  useEffect(() => {
    let active = true;
    getPurchaseCheckoutOptions().then((data) => { if (active) setOptions(data); })
      .catch((reason) => { if (active) setOptionsError(errorText(reason)); });
    return () => { active = false; };
  }, []);
  const address = addresses.find((item) => String(item.id) === String(addressId))
    ?? (addressId == null ? addresses.find((item) => item.is_default) ?? addresses[0] : null);
  const warehouse = options?.warehouses?.find((item) => String(item.id) === warehouseId);
  const chooseService = !initial && options?.cross_border_enabled;
  const services = (options?.cross_border_options ?? []).filter((item) => !pickup || String(item.vn_warehouse_id) === warehouseId);
  const service = services.find((item) => `${item.id}:${item.route_id}` === serviceKey);
  const payOnReceipt = pickup ? "pickup" : "cod";
  const receiptAvailable = pickup ? options?.pickup_collection_available : options?.cod_available;
  const reference = getTotals(items);
  const referenceRate = Number(options?.vip_cod_reference_rate);
  const estimatedGoods = items.length && !reference.unknownPriceCount && referenceRate > 0
    ? Math.round(reference.knownTotalCny * referenceRate) : null;
  const estimatedCod = estimatedGoods !== null && receiptAvailable && options?.vip_cod
    ? Math.min(estimatedGoods, options.vip_cod.max_cod_vnd) : null;
  const canSubmit = options?.ready && delivery && (payment === "prepaid" || (payment === payOnReceipt && receiptAvailable))
    && (pickup ? warehouse && confirmed : address && !loading) && (!chooseService || service)
    && selectedValueAdded.every(id => valueAddedScopes[id]?.length !== 0);
  const changeDelivery = (method) => {
    setDelivery(method);
    setPayment("");
    setConfirmed(false);
    setEditor(null);
  };
  const submit = () => onConfirm({
    delivery_method: delivery, collection_method: payment,
    ...(pickup ? { vn_warehouse_id: Number(warehouse.id), warehouse_confirmed: true } : { customer_address_id: Number(address.id) }),
    ...(chooseService ? { cross_border_service_id: Number(service.id), cross_border_route_id: Number(service.route_id) } : {}),
    ...(!initial && selectedValueAdded.length ? { services: (options?.value_added_services || []).filter(item => selectedValueAdded.includes(item.service_id)).map(item => ({ service_id: item.service_id, rate_card_id: item.rate_card_id, ...valueAddedScope(valueAddedScopes[item.service_id]), consent_evidence: `Khách tự chọn ${item.name} và chấp thuận bảng giá phiên bản ${item.version} trên Customer Web.` })) } : {}),
  });

  return <Modal open onClose={() => { if (!busy) onClose(); }} title={initial ? "Cập nhật giao nhận và thanh toán" : "Xác nhận yêu cầu mua hộ"} icon={MapPin} className={initial ? css.selectionModal : `${css.selectionModal} ${css.checkoutModal}`}>
    <div className={initial ? css.selectionBody : `${css.selectionBody} ${css.checkoutBody}`}>
      {(optionsError || submitError) && <p className={css.error} role="alert">{optionsError || submitError}</p>}
      {!options && !optionsError && <p role="status">Đang tải phương án giao nhận…</p>}
      {options && !options.ready && <p className={css.error} role="alert">Checkout đang chờ cập nhật. Giỏ hàng vẫn được giữ nguyên.</p>}
      <fieldset className={css.checkoutGroup} disabled={busy || !options?.ready}>
        <legend>Hình thức nhận hàng</legend>
        <div className={css.checkoutCards}>
          <label><input type="radio" name="purchase-delivery" checked={delivery === "delivery"} onChange={() => changeDelivery("delivery")} />Giao tận nơi</label>
          <label><input type="radio" name="purchase-delivery" checked={pickup} onChange={() => changeDelivery("pickup_at_warehouse")} />Nhận tại kho Việt Nam</label>
        </div>
      </fieldset>
      {delivery === "delivery" && <section className={css.checkoutSection}>
        <h3>Địa chỉ nhận hàng</h3>
        {error && <p className={css.error} role="alert">{error}</p>}
        {loading ? <p>Đang tải địa chỉ mới nhất…</p> : <div className={css.selectionList}>
          {addresses.map((item) => <div key={item.id}>
            <AddressCard address={item} selectable selected={item.id === address?.id} onSelect={setAddressId} />
            {!busy && <button className={css.addInline} type="button" onClick={() => setEditor(item)}>Sửa địa chỉ {item.label}</button>}
          </div>)}
        </div>}
        {editor ? <AddressForm key={editor.id ?? "new"} initialValue={editor} onCancel={() => setEditor(null)} onSaved={async (saved) => {
          setEditor(null); await load(); setAddressId(saved.id);
        }} /> : <button className={css.addInline} type="button" disabled={busy} onClick={() => setEditor({})}><Plus />Thêm địa chỉ nhận hàng</button>}
      </section>}
      {pickup && <fieldset className={css.checkoutGroup} disabled={busy}>
        <legend>Kho nhận hàng</legend>
        <div className={css.checkoutCards}>
          {options?.warehouses?.map((item) => <label key={item.id}>
            <input type="radio" name="purchase-warehouse" checked={String(item.id) === warehouseId} onChange={() => { setWarehouseId(String(item.id)); setConfirmed(false); }} />
            <span><strong>{item.name}</strong><small>{item.address}</small></span>
          </label>)}
        </div>
        {!options?.warehouses?.length && <p>Hiện chưa có kho phục vụ nhận hàng.</p>}
        {warehouse && <label className={css.checkoutConfirmation}><input type="checkbox" checked={confirmed} onChange={(event) => setConfirmed(event.target.checked)} />Tôi đã xem địa chỉ của kho đã chọn</label>}
      </fieldset>}
      {delivery && <fieldset className={css.checkoutGroup} disabled={busy}>
        <legend>Phương thức thanh toán</legend>
        <div className={css.checkoutCards}>
          <label><input type="radio" name="purchase-payment" checked={payment === "prepaid"} onChange={() => setPayment("prepaid")} />
            <span><strong>Thanh toán trước</strong><small>Thanh toán số còn lại khi phiếu chính thức được phát hành.</small></span>
          </label>
          <label><input type="radio" name="purchase-payment" disabled={!receiptAvailable} checked={payment === payOnReceipt} onChange={() => setPayment(payOnReceipt)} />
            <span><strong>{pickup ? "Thanh toán khi nhận tại kho" : "Thanh toán khi nhận hàng (COD)"}</strong><small>{pickup
              ? receiptAvailable ? "Thanh toán tại kho trước khi bàn giao." : "Thanh toán tại kho chưa khả dụng."
              : receiptAvailable ? "Thanh toán tiền đặt cọc theo quy định. Phần còn lại được thanh toán khi nhận hàng, sau khi đơn đáp ứng điều kiện COD."
                : options?.cod_unavailable_reason ?? "COD chưa khả dụng."}</small></span>
          </label>
        </div>
        {!pickup && receiptAvailable && options?.vip_cod && <div>
          <p>Hạng {options.vip_cod.tier} · Hạn mức còn lại {formatVnd(options.vip_cod.available_vnd)}</p>
          {payment === "cod" && estimatedCod !== null && <p>Theo giá hàng tham khảo, COD tối đa {formatVnd(estimatedCod)}
            {estimatedGoods > estimatedCod && ` · Phần vượt hạn mức dự kiến cần trả trước ${formatVnd(estimatedGoods - estimatedCod)}`}.</p>}
        </div>}
      </fieldset>}
      {chooseService && <fieldset className={css.checkoutGroup} disabled={busy}>
        <legend>Dịch vụ vận chuyển Trung Quốc → Việt Nam</legend>
        <div className={css.checkoutCards}>
          {services.map((item) => {
            const key = `${item.id}:${item.route_id}`;
            return <label key={key}>
              <input type="radio" name="purchase-cross-border" checked={serviceKey === key} onChange={() => setServiceKey(key)} />
              <span><strong>{item.name}</strong><small>{item.description}</small><small>{item.eta_min_days}–{item.eta_max_days} ngày kể từ khi xuất lô</small><small>{item.route_name} · {item.destination}</small></span>
            </label>;
          })}
        </div>
        {!services.length && <p>{pickup && !warehouse ? "Chọn kho nhận để xem dịch vụ hỗ trợ." : "Chưa có dịch vụ vận chuyển cho kho hoặc tuyến này."}</p>}
        <p>Cước tính theo cân tính phí. Phí chính thức được xác định sau khi có cân tính phí của kiện.</p>
      </fieldset>}
      {!initial && <ValueAddedSelector services={options?.value_added_services || []} selected={selectedValueAdded} onChange={setSelectedValueAdded}
        items={items.map(item => item.title)} scopes={valueAddedScopes}
        onScopeChange={(id, positions) => setValueAddedScopes(current => ({ ...current, [id]: positions }))} disabled={busy} />}
      {!initial ? <CheckoutSummary items={items} delivery={delivery} payment={payment} warehouse={warehouse} address={address} service={service}>
        <PurchaseFeeSummary items={items} variant="checkout" totalLabel={items.length && !reference.unknownPriceCount ? `${reference.knownTotalCny.toLocaleString('vi-VN')} CNY` : 'Chưa xác định'} />
      </CheckoutSummary> : <section className={css.checkoutSection}>
        <h3>Tóm tắt lựa chọn</h3>
        {items.length > 0 && <PurchaseFeeSummary items={items} />}
        {chooseService && service && <p>{service.name} · {service.route_name}</p>}
        {!!items.length && <ul>{items.map((item) => <li key={item.local_item_id}>{item.title} × {item.quantity}</li>)}</ul>}
        {delivery && <p>{pickup ? "Nhận tại kho Việt Nam" : "Giao tận nơi"} · {pickup ? warehouse?.address : address?.full_address}</p>}
        {payment && <p>{checkoutPaymentLabels[payment]}</p>}
        {payment !== "cod" && <p>Đơn mua hộ vẫn có thể cần đặt cọc. Số tiền cuối cùng được xác định sau khi kiểm tra giá, trọng lượng và cước.</p>}
      </section>}
    </div>
    <footer className={css.selectionActions}>
      <button type="button" disabled={busy} onClick={onClose}>Hủy</button>
      <button type="button" className={css.primary} disabled={!canSubmit || busy || !!editor} onClick={submit}>
        {busy ? <LoaderCircle className={css.spin} /> : <Check />}{initial ? "Lưu lựa chọn" : "Xác nhận và gửi yêu cầu mua hộ"}
      </button>
    </footer>
  </Modal>;
}
