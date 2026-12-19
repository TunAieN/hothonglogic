import { useState } from 'react';
import { Check, Copy, MapPin, Warehouse } from 'lucide-react';
import styles from './ConsignmentWarehouseCard.module.css';

const guidance = 'Vui lòng cung cấp đầy đủ thông tin nhận hàng cho nhà cung cấp và yêu cầu ghi mã khách hàng trên kiện hàng để kho nhận diện chính xác.';
const demoNotice = 'Dữ liệu minh họa Local. Không dùng để gửi hàng thật.';
const labels = { receiving: 'Đang tiếp nhận', paused: 'Tạm ngừng tiếp nhận', unconfigured: 'Chưa cấu hình địa chỉ' };

export default function ConsignmentWarehouseCard({ warehouse }) {
  const [feedback, setFeedback] = useState(null);
  if (!warehouse) return <p className={styles.empty}>Kho chưa có địa chỉ ký gửi khả dụng.</p>;

  const { address, customer_code: code } = warehouse;
  const recipient = code ? 'VT-' + code : '';
  const complete = Boolean(recipient && address?.phone && address?.address_zh);
  const state = warehouse.receiving_status ?? (complete ? 'receiving' : 'unconfigured');
  const available = state === 'receiving' && complete;
  const fields = [
    { label: 'Người nhận', value: recipient },
    { label: 'Điện thoại', value: address?.phone },
    { label: 'Địa chỉ tiếng Trung', value: address?.address_zh, language: 'zh-Hans', wide: true },
    { label: 'Mã khách hàng', value: code },
  ];

  async function copy(key, value) {
    try {
      await navigator.clipboard.writeText(value);
      setFeedback({ key, text: 'Đã sao chép ' + key.toLocaleLowerCase('vi-VN') + '.' });
    } catch {
      setFeedback({ key: null, text: 'Chưa thể sao chép. Bạn có thể chọn và sao chép nội dung thủ công.' });
    }
  }

  return <div className={styles.card} aria-label="Thông tin nhận hàng tại kho Trung Quốc">
    <div className={styles.header}>
      <span className={styles.icon}><Warehouse size={21} aria-hidden="true" /></span>
      <div className={styles.heading}>
        <strong>{warehouse.name}</strong>
        <span className={styles.status} data-state={state}>{labels[state] || labels.unconfigured}</span>
      </div>
      {available && <button type="button" className={styles.copyAll} onClick={() => copy('Toàn bộ thông tin', [
        ...fields.map(field => field.label + ': ' + field.value),
        address.postal_code && 'Mã bưu điện: ' + address.postal_code,
        warehouse.local_demo && demoNotice,
      ].filter(Boolean).join('\n'))}>
        {feedback?.key === 'Toàn bộ thông tin' ? <Check size={16} /> : <Copy size={16} />} Sao chép tất cả
      </button>}
    </div>
    {available ? <>
      <dl className={styles.fields}>{fields.map(({ label, value, language, wide }) => <div key={label} className={wide ? styles.wide : undefined}>
        <dt>{label}</dt>
        <dd><span lang={language}>{value}</span>
          <button type="button" aria-label={'Sao chép ' + label.toLocaleLowerCase('vi-VN')} onClick={() => copy(label, value)}>
            {feedback?.key === label ? <Check size={16} /> : <Copy size={16} />}
          </button>
        </dd>
      </div>)}</dl>
      {address.address_vi && <p className={styles.translation}><MapPin size={15} aria-hidden="true" />{address.address_vi}</p>}
      <p className={styles.hint}>{guidance}</p>
      {warehouse.local_demo && <p className={styles.warning}>{demoNotice}</p>}
    </> : <p className={styles.empty}>{state === 'paused' ? 'Kho đang tạm ngừng tiếp nhận hàng ký gửi.' : 'Địa chỉ nhận hàng chưa được cung cấp cho kho này.'}</p>}
    {feedback && <p role="status" className={styles.feedback}>{feedback.text}</p>}
  </div>;
}
