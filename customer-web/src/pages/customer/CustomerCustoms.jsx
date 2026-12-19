import { ReceiptText, Truck } from 'lucide-react';
import { formatDateTime } from '../../utils/customerFormatters.js';
import styles from './CustomerCustoms.module.css';

const vnd = (value) => value == null ? '—' : `${new Intl.NumberFormat('vi-VN').format(BigInt(value))} ₫`;

function MoneyRows({ rows }) {
  return <dl className={styles.money}>{rows.map(([label, amount]) =>
    <div key={label}><dt>{label}</dt><dd>{vnd(amount)}</dd></div>)}</dl>;
}

export function VoucherTaxRows({ tax }) {
  if (!tax) return null;
  return <div className={styles.voucherTax} aria-label="Thuế trên phiếu">
    <MoneyRows rows={[
      ['Thuế nhập khẩu', tax.duty_vnd], ['VAT nhập khẩu', tax.vat_vnd], ['Tổng tiền thuế trên phiếu', tax.total_vnd],
    ]} />
  </div>;
}

export function OrderImportTax({ tax, paymentUrl }) {
  if (!tax) return null;
  const pending = tax.status === 'pending';
  return <section className={styles.card} aria-label="Thuế nhập khẩu và VAT">
    <h3><ReceiptText size={19} aria-hidden="true" /> Thuế nhập khẩu và VAT</h3>
    <p className={styles.status} data-pending={tax.status !== 'confirmed'}>{pending ? 'Chưa xác nhận chi phí thuế'
      : tax.status === 'partially_confirmed' ? 'Đã xác nhận một phần' : 'Đã xác nhận'}</p>
    {tax.status === 'partially_confirmed' && <p>{tax.pending_packages} kiện chưa xác nhận chi phí thuế.</p>}
    {!pending && <>
      <MoneyRows rows={[
        ['Thuế nhập khẩu', tax.duty_vnd], ['VAT nhập khẩu', tax.vat_vnd], ['Tổng tiền thuế đã xác nhận', tax.total_vnd],
        ['Đã đưa vào phiếu', tax.invoiced_vnd], ['Chưa đưa vào phiếu', tax.uninvoiced_vnd],
      ]} />
      {tax.lines?.length > 0 && <details className={styles.details}>
        <summary>Chi tiết theo sản phẩm</summary>
        <ul className={styles.lines}>{tax.lines.map(row => <li key={row.id}>
          <strong>{row.product_name} · {row.quantity} sản phẩm</strong>
          {(row.batch_code || row.tracking_number) && <small>{[row.tracking_number, row.batch_code].filter(Boolean).join(' · ')}</small>}
          <MoneyRows rows={[
            ['Thuế nhập khẩu', row.duty_vnd], ['VAT nhập khẩu', row.vat_vnd], ['Tổng', row.total_vnd],
          ]} />
          {row.voucher_code ? <small>Đã đưa vào phiếu {row.voucher_code}</small> : <small>Chưa đưa vào phiếu</small>}
        </li>)}</ul>
      </details>}
      {paymentUrl && tax.lines?.some(row => row.voucher_code) && <a className={styles.link} href={paymentUrl}>Xem phiếu thanh toán</a>}
    </>}
  </section>;
}

export function TransportSummary({ transport }) {
  if (!transport?.package_count) return null;
  const pieces = [];
  if (transport.import_cleared_count) pieces.push(`${transport.import_cleared_count}/${transport.package_count} kiện có mốc thông quan nhập khẩu`);
  if (transport.received_vn_count) pieces.push(`${transport.received_vn_count}/${transport.package_count} kiện kho Việt Nam đã nhận`);
  if (!pieces.length) {
    const labels = [...new Set(transport.packages?.map(parcel => parcel.label).filter(Boolean))];
    pieces.push(labels.length === 1 ? labels[0] : `Theo dõi ${transport.package_count} kiện`);
  }
  return <small className={styles.summary}>{pieces.join(' · ')}</small>;
}

export function TransportParcels({ transport, trackingUrl }) {
  if (!transport?.package_count) return null;
  return <section className={styles.card} aria-label="Hành trình từng kiện">
    <h3><Truck size={19} aria-hidden="true" /> Hành trình từng kiện</h3>
    <TransportSummary transport={transport} />
    <ul className={styles.lines}>{transport.packages.map(parcel => <li key={parcel.package_id}>
      <strong>{parcel.tracking_number || `Kiện #${parcel.package_id}`}</strong>
      <span>{parcel.label}</span>
      {parcel.batch_code && <small>Lô {parcel.batch_code}</small>}
      {parcel.occurred_at && <time dateTime={parcel.occurred_at}>{formatDateTime(parcel.occurred_at)}</time>}
      {parcel.events?.length > 0 && <details className={styles.details}>
        <summary>Các mốc thông quan và vận chuyển</summary>
        <ol className={styles.events}>{parcel.events.map(event => <li key={`${event.key}-${event.occurred_at}`}>
          <span>{event.label}</span>
          <time dateTime={event.occurred_at}>{formatDateTime(event.occurred_at)}</time>
        </li>)}</ol>
      </details>}
      {trackingUrl && <a className={styles.link} href={`${trackingUrl}?code=${encodeURIComponent(parcel.package_id)}`}>Tra cứu kiện</a>}
    </li>)}</ul>
  </section>;
}
