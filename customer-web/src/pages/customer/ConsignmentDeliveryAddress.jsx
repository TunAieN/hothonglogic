import { useCallback, useState } from 'react';
import { createPortal } from 'react-dom';
import { MapPin, Plus } from 'lucide-react';
import { AddressForm } from '../../components/customer/CustomerAddressBook.jsx';
import { Modal } from '../../components/customer/PortalComponents.jsx';
import css from './ConsignmentCreate.module.css';

export default function ConsignmentDeliveryAddress({ book, selected, onSelect, invalid }) {
  const [mode, setMode] = useState('');
  const [pending, setPending] = useState(null);
  const close = useCallback(() => setMode(''), []);
  const open = next => {
    setPending(selected?.id ?? null);
    setMode(next);
    if (next === 'choose') void book.load();
  };

  return <section className={css.card}>
    <div className={css.deliveryHeading}>
      <h2><MapPin size={18} /> Địa chỉ nhận hàng tại Việt Nam</h2>
      <button type="button" onClick={() => open('add')} aria-invalid={invalid && !selected}><Plus size={15} /> Thêm địa chỉ mới</button>
    </div>
    {book.error && <p role="alert">{book.error} <button type="button" onClick={book.load}>Thử lại</button></p>}
    {book.loading ? <p role="status">Đang tải sổ địa chỉ…</p> : selected ? <div className={css.deliveryCard}>
      <span className={css.deliveryIcon}><MapPin size={17} /></span>
      <div><strong>{selected.receiver_name}</strong> <span>· {selected.receiver_phone}</span> {selected.is_default && <small>Mặc định</small>}
        <p>{selected.full_address}</p></div>
      <button type="button" onClick={() => open('choose')}>Thay đổi địa chỉ</button>
    </div> : !book.error && (book.addresses.length
      ? <button type="button" onClick={() => open('choose')}>Chọn địa chỉ nhận hàng</button>
      : <p>Bạn chưa có địa chỉ nhận hàng.</p>)}
    {mode && createPortal(<Modal open onClose={close} icon={MapPin} title={mode === 'add' ? 'Thêm địa chỉ nhận hàng' : 'Chọn địa chỉ nhận hàng'}>
      <div className={css.addressPicker} onSubmit={event => event.stopPropagation()}>
        {mode === 'add' ? <AddressForm onCancel={() => book.addresses.length ? setMode('choose') : close()} onSaved={async address => {
          await book.load();
          onSelect(address);
          close();
        }} /> : <>
          <fieldset><legend>Địa chỉ đã lưu</legend>{book.addresses.map(address => <label key={address.id}>
            <input type="radio" name="consignment-delivery-address" checked={address.id === pending} onChange={() => setPending(address.id)} />
            <span><strong>{address.receiver_name} · {address.receiver_phone}</strong><br />{address.full_address}</span>
          </label>)}</fieldset>
          <div className={css.deliveryHeading}>
            <button type="button" onClick={() => setMode('add')}><Plus size={16} /> Thêm địa chỉ mới</button>
            <button type="button" disabled={!book.addresses.some(address => address.id === pending)} onClick={() => {
              onSelect(book.addresses.find(address => address.id === pending)); close();
            }}>Xác nhận địa chỉ</button>
          </div>
        </>}
      </div>
    </Modal>, document.body)}
  </section>;
}
