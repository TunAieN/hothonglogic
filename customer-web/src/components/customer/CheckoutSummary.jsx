import FeeBreakdown from './FeeBreakdown.jsx';
import { Calculator, HandCoins, Info, MapPin, ShoppingBag, Truck, Wallet } from 'lucide-react';
import ProductThumbnail from './ProductThumbnail.jsx';
import { checkoutPaymentLabels } from '../../utils/customerFormatters.js';
import { money } from '../../api/publicPricing.js';
import css from './CheckoutSummary.module.css';

const cny = (value) => value == null ? 'Chưa xác định' : `${Number(value).toLocaleString('vi-VN')} CNY`;
const paymentNotes = {
  prepaid: 'Thanh toán số còn lại khi phiếu chính thức được phát hành.',
  cod: 'Đặt cọc theo quy định; phần còn lại thanh toán khi nhận hàng sau khi đơn đáp ứng điều kiện COD.',
  pickup: 'Thanh toán tại kho trước khi bàn giao.',
};

export default function CheckoutSummary({ items, delivery, payment, warehouse, address, service, children }) {
  const pickup = delivery === 'pickup_at_warehouse';
  return <section className={css.summary} aria-label="Tóm tắt yêu cầu mua hộ">
    <div className={css.heading}><h3>Tóm tắt yêu cầu mua hộ</h3><span>{items.length} sản phẩm</span></div>
    <div className={css.columns}>
      <div className={css.card}>
        <section className={css.group}>
          <h4><ShoppingBag aria-hidden="true" />Sản phẩm đã chọn</h4>
          {items.length ? <ul className={css.products}>{items.map((item, index) => <li key={item.local_item_id || index}>
            <ProductThumbnail src={item.main_image} alt={item.title} size="medium" />
            <div><strong className={css.productTitle} title={item.title}>{item.title}</strong>
              <p>{item.platform || 'Nguồn khác'} · SL: {item.quantity}</p>
              {item.sku_id && <p className={css.variant}>SKU: {item.sku_id}</p>}
              {(item.variant_label || Object.keys(item.selected_attributes || {}).length > 0) && <p className={css.variant}>{item.variant_label || Object.entries(item.selected_attributes).map(([name, value]) => `${name}: ${value}`).join(' · ')}</p>}
              <span className={css.unitPrice}>Đơn giá: {cny(item.reference_price_cny)}</span>
            </div>
          </li>)}</ul> : <p className={css.muted}>Chưa chọn sản phẩm.</p>}
        </section>
        <section className={css.group}><h4><Truck aria-hidden="true" />Vận chuyển quốc tế</h4>
          <div className={css.highlight}>{service ? <><strong>{service.name}</strong><p>{service.route_name}</p>{service.destination && <p>{service.destination}</p>}</> : <p>Chưa chọn phương thức vận chuyển.</p>}</div>
        </section>
        <section className={css.group}><h4><MapPin aria-hidden="true" />Thông tin nhận hàng</h4>
          <strong>{delivery ? pickup ? 'Nhận tại kho Việt Nam' : 'Giao tận nơi' : 'Chưa chọn hình thức nhận hàng'}</strong>
          {pickup ? warehouse ? <><p>{warehouse.name}</p><p className={css.muted}>{warehouse.address}</p></> : <p className={css.muted}>Chưa chọn kho nhận hàng.</p>
            : delivery && (address ? <><p>{address.receiver_name}{address.receiver_phone && ` · ${address.receiver_phone}`}</p><p className={css.muted}>{address.full_address}</p>{address.delivery_note && <p className={css.muted}>{address.delivery_note}</p>}</> : <p className={css.muted}>Chưa chọn địa chỉ nhận hàng.</p>)}
        </section>
        <section className={css.group}><h4><Wallet aria-hidden="true" />Phương thức thanh toán</h4>
          <div className={css.highlight}><strong>{checkoutPaymentLabels[payment] || payment || 'Chưa chọn phương thức thanh toán'}</strong>{paymentNotes[payment] && <p>{paymentNotes[payment]}</p>}</div>
          {payment !== 'cod' && <p className={css.muted}>Đơn mua hộ vẫn có thể cần đặt cọc. Số tiền cuối cùng được xác định sau khi kiểm tra giá, trọng lượng và cước.</p>}
        </section>
      </div>
      {children}
    </div>
  </section>;
}

// A presentation of the same current quote used by the cart, without calculating fees.
export function CheckoutCostSummary({ data, subtotal, totalLabel, message, pending, feeStatus }) {
  const fee = data?.purchase_fee;
  return <section className={css.card} aria-label="Chi tiết chi phí" aria-live="polite" aria-busy={pending}>
    <div className={css.group}><h4><Calculator aria-hidden="true" />Chi tiết chi phí</h4>
      <dl className={css.rows}>
        <div><dt>Tiền hàng (CNY)</dt><dd>{totalLabel || 'Chưa xác định'}</dd></div>
        <div><dt>Tỷ giá tham khảo</dt><dd>{data?.exchange_rate ? `${Number(data.exchange_rate).toLocaleString('vi-VN')} đ/¥` : 'Chưa xác định'}</dd></div>
        <div className={css.converted}><dt>Tiền hàng quy đổi</dt><dd>{money(data?.product_total_vnd)}</dd></div>
      </dl>
    </div>
    <section className={css.fee}><h4><HandCoins aria-hidden="true" />Phí dịch vụ mua hộ</h4>
      <dl className={css.rows}>
        <div><dt>Cơ sở tính</dt><dd>{money(fee?.base_amount_vnd)}</dd></div>
        {fee?.calculation_method !== 'progressive_tier' && <div><dt>Tỷ lệ áp dụng</dt><dd>{fee?.percentage != null ? `${Number(fee.percentage).toLocaleString('vi-VN')}%` : 'Chưa xác định'}</dd></div>}
        <div className={css.feeTotal}><dt>Phí mua hộ</dt><dd className={fee?.final_amount_vnd == null ? css.message : undefined}>{fee?.final_amount_vnd != null ? money(fee.final_amount_vnd) : message}</dd></div>
      </dl>
      <FeeBreakdown fee={fee}/>{feeStatus && <p className={css.muted}>{feeStatus}</p>}
      {fee?.rate_card_name && <p className={css.muted}>{fee.rate_card_name} · Phiên bản {fee.version}</p>}
    </section>
    <dl className={`${css.rows} ${css.shipping}`}><div><dt>Phí vận chuyển</dt><dd>Chờ xác nhận</dd></div></dl>
    <div className={css.total}><span>Tổng chi phí dự kiến</span><strong>{money(subtotal)}</strong></div>
    <p className={css.notice}><Info aria-hidden="true" /><span>Chưa bao gồm phí vận chuyển và các chi phí chưa xác định. Đây không phải số tiền đặt cọc hoặc số tiền thanh toán chính thức.</span></p>
  </section>;
}
