import { useCallback, useEffect, useRef, useState } from 'react';
import { ChevronDown, FileText, Headphones, Info, LoaderCircle, Search, Send, UploadCloud, X } from 'lucide-react';
import { FieldError, Modal } from '../../components/customer/PortalComponents.jsx';
import { createSupportCase, getCancellationEligibility, getCustomerOrder, getSupportOptions } from '../../api/customerPortal.js';
import { fallbackSupportGroups } from './supportRequestGroups.js';
import SupportContextFields from './SupportContextFields.jsx';

const empty = () => ({ type: 'support', order_id: '', category: 'consultation', title: '', description: '', request_context: {} });
const fileError = files => files.length > 5 ? 'Bạn chỉ được đính kèm tối đa 5 tệp.' : files.some(file => file.size > 5 * 1024 * 1024) ? 'Mỗi tệp phải có dung lượng không quá 5 MB.' : files.some(file => !['image/jpeg', 'image/png', 'image/webp', 'application/pdf'].includes(file.type)) ? 'Chỉ chấp nhận ảnh JPG, PNG, WebP hoặc tài liệu PDF.' : '';

export default function SupportRequestComposer({ open, onClose, onCreated, orders, prefill, catalog, closeHint = "Nội dung chưa gửi được giữ khi đóng." }) {
  const groups = catalog || fallbackSupportGroups;
  const [form, setForm] = useState(() => ({ ...empty(), title: prefill.title || '', description: prefill.description || '', type: prefill.type, category: prefill.type === 'cancel' ? 'cancel' : 'consultation' }));
  const [files, setFiles] = useState([]);
  const [errors, setErrors] = useState({});
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [dragging, setDragging] = useState(false);
  const [dirty, setDirty] = useState(false);
  const [orderText, setOrderText] = useState('');
  const [optionState, setOptions] = useState(orders || []);
  const [optionsOpen, setOptionsOpen] = useState(false);
  const [searching, setSearching] = useState(false);
  const [searchQuery, setSearchQuery] = useState(null);
  const options = searchQuery === null ? [...new Map([...optionState, ...(orders || [])].map(order => [String(order.id), order])).values()] : optionState;
  const [searchError, setSearchError] = useState('');
  const [activeOption, setActiveOption] = useState(-1);
  const [eligibilityState, setEligibility] = useState(null);
  const eligibility = eligibilityState?.orderId === form.order_id ? eligibilityState.value : null;
  const [viewport, setViewport] = useState(null);
  const key = useRef(crypto.randomUUID());
  const lock = useRef(false);
  const orderTouched = useRef(false);
  const upload = useRef(null);
  const orderInput = useRef(null);
  const sequence = useRef(0);
  const invalidateSearch = useCallback(() => { sequence.current++; }, []);
  const close = useCallback(() => { if (!lock.current) onClose(); }, [onClose]);

  useEffect(() => {
    if (!prefill.order) return undefined;
    let active = true;
    getCustomerOrder(prefill.order).then(result => {
      if (active && !lock.current && !orderTouched.current && result?.order) {
        setForm(value => ({ ...value, order_id: String(result.order.id) }));
        setOrderText(result.order.order_code); setOptions(current => [result.order, ...current.filter(item => item.id !== result.order.id)]);
      }
    }).catch(() => { if (active && !orderTouched.current) setErrors(value => ({ ...value, order_id: 'Không thể chọn đơn hàng này. Vui lòng tìm một đơn thuộc tài khoản của bạn.' })); });
    return () => { active = false; };
  }, [prefill.order]);
  useEffect(() => {
    let active = true;
    if (form.order_id) getCancellationEligibility(form.order_id).then(value => { if (active) setEligibility({ orderId: form.order_id, value }); }).catch(() => {});
    return () => { active = false; };
  }, [form.order_id]);
  useEffect(() => {
    if (searchQuery === null) return undefined;
    const id = ++sequence.current;
    const timer = setTimeout(() => {
      setSearching(true); setSearchError('');
      getSupportOptions(searchQuery).then(value => { if (id === sequence.current) { setOptions(value.data || []); setActiveOption(-1); } }).catch(() => { if (id === sequence.current) { setOptions([]); setSearchError('Chưa tìm được đơn hàng. Vui lòng nhập lại để thử.'); } }).finally(() => { if (id === sequence.current) setSearching(false); });
    }, 250);
    return () => { clearTimeout(timer); invalidateSearch(); };
  }, [searchQuery, invalidateSearch]);
  useEffect(() => {
    if (optionsOpen && activeOption >= 0) document.getElementById(`support-order-option-${activeOption}`)?.scrollIntoView?.({ block: 'nearest' });
  }, [optionsOpen, activeOption]);
  useEffect(() => {
    if (!open) return undefined;
    const overflow = document.body.style.overflow; document.body.style.overflow = 'hidden';
    const update = () => setViewport({ height: window.visualViewport?.height || window.innerHeight, top: window.visualViewport?.offsetTop || 0 });
    update(); window.visualViewport?.addEventListener('resize', update); window.visualViewport?.addEventListener('scroll', update);
    return () => { document.body.style.overflow = overflow; window.visualViewport?.removeEventListener('resize', update); window.visualViewport?.removeEventListener('scroll', update); };
  }, [open]);
  useEffect(() => {
    if (!dirty) return undefined;
    const warn = event => { event.preventDefault(); event.returnValue = ''; };
    window.addEventListener('beforeunload', warn); return () => window.removeEventListener('beforeunload', warn);
  }, [dirty]);

  const touch = () => { key.current = crypto.randomUUID(); setDirty(true); setError(''); };
  const change = (name, event) => { touch(); setForm(value => ({ ...value, [name]: event.target.value })); setErrors(value => ({ ...value, [name]: '' })); };
  const choose = order => { touch(); orderTouched.current = true; setForm(value => ({ ...value, order_id: order ? String(order.id) : '', request_context: {} })); setOrderText(order?.order_code || ''); setOptionsOpen(false); setErrors(value => ({ ...value, order_id: '' })); orderInput.current?.focus(); };
  const addFiles = next => { touch(); const value = [...files, ...next]; setFiles(value); setErrors(current => ({ ...current, files: fileError(value) })); if (upload.current) upload.current.value = ''; };
  const removeFile = index => { touch(); const value = files.filter((_, i) => i !== index); setFiles(value); setErrors(current => ({ ...current, files: fileError(value) })); };
  const submit = async event => {
    event.preventDefault(); if (lock.current) return;
    const next = {};
    if (form.title.trim().length < 5) next.title = 'Vui lòng nhập tiêu đề từ 5 đến 255 ký tự.';
    if (form.description.trim().length < 10) next.description = 'Vui lòng mô tả chi tiết từ 10 đến 10.000 ký tự.';
    if (form.type === 'cancel' && !form.order_id) next.order_id = 'Vui lòng chọn đơn hàng bạn muốn yêu cầu hủy.';
    if (groups[form.category]?.order_required && !form.order_id && form.type !== 'cancel') next.order_id = 'Vui lòng chọn đơn liên quan cho nhóm yêu cầu này.';
    if (['order_change', 'item_claim'].includes(form.category) && !form.request_context.order_item_id) next.request_context = 'Vui lòng chọn sản phẩm/SKU liên quan.';
    if (form.category === 'item_claim' && (!form.request_context.issue_type || !form.request_context.affected_quantity)) next.request_context = 'Vui lòng chọn vấn đề và số lượng bị ảnh hưởng.';
    if (fileError(files)) next.files = fileError(files);
    setErrors(next); setError('');
    if (Object.keys(next).length) return;
    lock.current = true; setBusy(true);
    try {
      const result = await createSupportCase({ ...form, order_id: form.order_id ? Number(form.order_id) : null, idempotency_key: key.current }, files);
      if (!result?.id) throw new Error('Máy chủ chưa xác nhận hồ sơ. Vui lòng thử lại.');
      setForm(empty()); setFiles([]); setOrderText(''); setSearchQuery(null); setErrors({}); setDirty(false); key.current = crypto.randomUUID(); orderTouched.current = true;
      onCreated(result);
    } catch (reason) {
      setError(reason instanceof TypeError ? 'Không thể kết nối máy chủ. Nội dung của bạn vẫn được giữ để thử lại.' : reason.message || 'Chưa gửi được yêu cầu. Vui lòng thử lại.');
      setErrors(Object.fromEntries(Object.entries(reason.errors || {}).map(([name, value]) => [name.startsWith('files') ? 'files' : name.startsWith('request_context') ? 'request_context' : name, Array.isArray(value) ? value.join(' ') : value])));
    } finally { lock.current = false; setBusy(false); }
  };
  const fieldError = name => <FieldError id={`support-create-${name}-error`}>{errors[name]}</FieldError>;
  const errorAttrs = name => ({ 'aria-invalid': !!errors[name], 'aria-describedby': errors[name] ? `support-create-${name}-error` : undefined });
  return <div style={viewport ? { '--support-viewport-height': `${viewport.height}px`, '--support-viewport-top': `${viewport.top}px` } : undefined}>
    <Modal open={open} title="Tạo yêu cầu hỗ trợ" description="Vui lòng cung cấp thông tin chi tiết để chúng tôi hỗ trợ bạn nhanh chóng và chính xác." icon={Headphones} onClose={close} className="support-create-modal">
      <form className="support-create-form" onSubmit={submit} noValidate aria-busy={busy}>
        <div className="support-create-body">
          {form.type === 'cancel' && prefill.eligibility_reason && <p className="support-context-note" role="note">{prefill.eligibility_reason}</p>}
          {error && <div className="support-create-error" role="alert"><Info size={18} /><span>{error}</span></div>}
          <fieldset disabled={busy}>
            <label className="support-create-field">Loại yêu cầu <span aria-hidden="true">*</span><select value={form.category} onChange={event => { touch(); const category = event.target.value; setForm(value => ({ ...value, category, type: groups[category].type, request_context: {} })); setErrors({}); }} aria-label="Loại yêu cầu" required>{Object.entries(groups).map(([key, group]) => <option key={key} value={key}>{group.label}</option>)}</select></label>
            <div className="support-create-field"><label htmlFor="support-order-search">Đơn hàng liên quan {form.type === 'cancel' && <span aria-hidden="true">*</span>}</label>
              <div className="support-order-picker" onBlur={event => { if (!event.currentTarget.contains(event.relatedTarget)) setOptionsOpen(false); }}>
                <Search className="support-order-picker__search" size={17} aria-hidden="true" />
                <input ref={orderInput} id="support-order-search" role="combobox" aria-controls="support-order-options" aria-expanded={optionsOpen} aria-autocomplete="list" aria-activedescendant={optionsOpen && !searching && activeOption >= 0 ? `support-order-option-${activeOption}` : undefined} autoComplete="off" value={orderText} placeholder="Tìm kiếm hoặc chọn đơn hàng..." {...errorAttrs('order_id')} onFocus={() => setOptionsOpen(true)} onChange={event => { touch(); orderTouched.current = true; setActiveOption(-1); setOrderText(event.target.value); setSearchQuery(event.target.value); setForm(value => ({ ...value, order_id: '' })); setOptionsOpen(true); }} onKeyDown={event => {
                  if (event.key === 'Escape' && optionsOpen) { event.stopPropagation(); setOptionsOpen(false); }
                  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') { event.preventDefault(); setOptionsOpen(true); setActiveOption(value => Math.min(options.length - 1, Math.max(0, value + (event.key === 'ArrowDown' ? 1 : -1)))); }
                  if (event.key === 'Enter' && optionsOpen) { event.preventDefault(); if (!searching && activeOption >= 0 && options[activeOption]) choose(options[activeOption]); }
                }} />
                {orderText ? <button type="button" aria-label="Bỏ chọn đơn hàng" onClick={() => { choose(null); setSearchQuery(''); }}><X size={16} /></button> : <button type="button" aria-label="Mở danh sách đơn hàng" onClick={() => { setOptionsOpen(value => !value); orderInput.current?.focus(); }}><ChevronDown size={17} /></button>}
                {optionsOpen && <div className="support-order-options" id="support-order-options" role="listbox" aria-label="Đơn hàng của bạn" aria-busy={searching}>
                  {searching ? <p role="status">Đang tìm đơn hàng…</p> : searchError ? <p role="alert">{searchError}</p> : <>
                    {form.type !== 'cancel' && <button type="button" role="option" aria-selected={!form.order_id} tabIndex={-1} onMouseDown={event => event.preventDefault()} onClick={() => choose(null)}>Không liên kết đơn hàng</button>}
                    {options.map((order, index) => <button id={`support-order-option-${index}`} className={activeOption === index ? 'active' : ''} key={order.id} role="option" type="button" tabIndex={-1} aria-selected={String(order.id) === form.order_id} onMouseDown={event => event.preventDefault()} onClick={() => choose(order)}><strong>{order.order_code}</strong><small>Đơn hàng của bạn · #{order.id}</small></button>)}
                    {!options.length && <p>Không tìm thấy đơn phù hợp. Thử tìm theo mã đơn.</p>}
                  </>}
                </div>}
              </div>{fieldError('order_id')}
            </div>
            <SupportContextFields group={form.category} orderId={form.order_id} value={form.request_context} onChange={context => { touch(); setForm(value => ({ ...value, request_context: context })); }} />{fieldError('request_context')}
            <label className="support-create-field">Tiêu đề vấn đề <span aria-hidden="true">*</span><input value={form.title} onChange={event => change('title', event)} aria-label="Tiêu đề vấn đề" {...errorAttrs('title')} required minLength={5} maxLength={255} placeholder="Ví dụ: Tôi cần kiểm tra kiện hàng thiếu sản phẩm" />{fieldError('title')}</label>
            <label className="support-create-field">Mô tả chi tiết <span aria-hidden="true">*</span><span className="support-create-description"><textarea value={form.description} onChange={event => change('description', event)} aria-label="Mô tả chi tiết" {...errorAttrs('description')} required minLength={10} maxLength={10000} rows={4} placeholder="Mô tả tình huống, vấn đề gặp phải và mong muốn được hỗ trợ..." /><small>{form.description.length.toLocaleString('vi-VN')} / 10.000</small></span>{fieldError('description')}</label>
          </fieldset>
          <div className="support-create-field"><label htmlFor="support-create-files">Ảnh / tài liệu minh chứng</label>
            <input ref={upload} id="support-create-files" aria-label="Bằng chứng yêu cầu" type="file" multiple hidden disabled={busy} accept="image/jpeg,image/png,image/webp,application/pdf" {...errorAttrs('files')} onChange={event => addFiles(Array.from(event.target.files || []))} />
            <div className={`support-dropzone${dragging ? ' dragging' : ''}${errors.files ? ' invalid' : ''}`} onDragOver={event => { event.preventDefault(); setDragging(true); }} onDragLeave={() => setDragging(false)} onDrop={event => { event.preventDefault(); setDragging(false); if (!busy) addFiles(Array.from(event.dataTransfer.files || [])); }}>
              <button type="button" disabled={busy} onClick={() => upload.current?.click()}><UploadCloud size={28} /><span><strong>Chọn tệp</strong> hoặc kéo thả vào đây</span><small>JPG, PNG, WebP, PDF · tối đa 5 tệp, 5 MB/tệp.</small></button>
            </div>
            {!!files.length && <ul className="support-file-list">{files.map((file, index) => <li key={`${file.name}-${index}`}><FileText size={18} /><span><strong>{file.name}</strong><small>{Math.max(1, Math.ceil(file.size / 1024))} KB</small></span><button type="button" disabled={busy} aria-label={`Xóa tệp ${file.name}`} onClick={() => removeFile(index)}><X size={16} /></button></li>)}</ul>}{fieldError('files')}
          </div>
          <div className="support-create-note" role="note"><Info size={18} /><p>{form.type === 'cancel' ? eligibility?.international_shipping ? 'Đơn hàng đã vận chuyển. Nhân viên sẽ xem xét yêu cầu và phản hồi phương án xử lý. Việc gửi yêu cầu không đồng nghĩa đơn được hủy ngay.' : 'Gửi yêu cầu không đồng nghĩa đơn được hủy ngay. Nhân viên sẽ kiểm tra và phản hồi phương án xử lý.' : 'Bạn có thể đính kèm hình ảnh hoặc tài liệu liên quan để chúng tôi dễ dàng kiểm tra và xử lý.'}</p></div>
        </div>
        <footer className="support-create-footer"><small>{closeHint}</small><div><button type="button" className="support-secondary" onClick={close} disabled={busy}>Hủy</button><button className="support-primary" type="submit" disabled={busy}>{busy ? <LoaderCircle className="support-spin" size={18} /> : <Send size={18} />}{busy ? 'Đang gửi...' : 'Gửi yêu cầu'}</button></div></footer>
      </form>
    </Modal>
  </div>;
}
