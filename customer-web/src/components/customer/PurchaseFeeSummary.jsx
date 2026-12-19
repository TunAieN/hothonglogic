import FeeBreakdown from './FeeBreakdown.jsx';
import { Coins, HandCoins, Info } from 'lucide-react';
import styles from './CartSummary.module.css';
import { CheckoutCostSummary } from './CheckoutSummary.jsx';
import feeStyles from './PurchaseFeeDisplay.module.css';
import { useEffect, useState } from 'react';
import { quotePurchaseFee, money } from '../../api/publicPricing.js';

const statuses = {estimated:'Dự kiến',confirmed:'Đã xác nhận',billed:'Đã lập phiếu',waived:'Được miễn',cancelled:'Đã hủy',not_applicable:'Không áp dụng',disabled:'Chưa kích hoạt',unavailable:'Chưa xác định'};
export function PurchaseFeeDisplay({fee, variant}) {
  return <section aria-label="Phí dịch vụ mua hộ" className={variant === 'order-detail' ? feeStyles.detail : undefined} style={variant === 'order-detail' ? undefined : {padding:'16px 0',color:'#173459'}}>
    <strong>Phí dịch vụ mua hộ · {statuses[fee?.status] || 'Đang báo giá'}</strong>
    <dl>{fee?.base_amount_vnd != null && <div><dt>Cơ sở tính: tiền hàng toàn đơn</dt><dd>{money(fee.base_amount_vnd)}</dd></div>}
      {fee?.percentage != null && <div><dt>Tỷ lệ áp dụng</dt><dd>{Number(fee.percentage).toLocaleString('vi-VN')}%</dd></div>}
      <div><dt>Phí mua hộ</dt><dd>{fee?.final_amount_vnd != null ? money(fee.final_amount_vnd) : fee?.message || 'Chưa xác định'}</dd></div>
    </dl><FeeBreakdown fee={fee}/>{fee?.rate_card_name && <small>{fee.rate_card_name} · phiên bản {fee.version}</small>}
    {fee?.financial && <><h4>Nghĩa vụ sau điều chỉnh</h4><dl>{[
      ['Tiền hàng gốc',fee.financial.original_goods_vnd],['Giảm tiền hàng đã ghi sổ',fee.financial.goods_reduction_vnd],['Tiền hàng còn hiệu lực',fee.financial.net_goods_vnd],
      ['Giảm phí mua hộ đã ghi sổ',fee.financial.fee_reduction_vnd],['Phí mua hộ còn hiệu lực',fee.financial.net_fee_vnd],
      ...(fee.financial.position?.trusted ? [['Còn phải thanh toán theo phiếu',fee.financial.position.remaining_vnd],['Tiền thừa xét hoàn',fee.financial.position.excess_vnd]]:[]),
    ].map(([label,value])=><div key={label}><dt>{label}</dt><dd>{money(value)}</dd></div>)}</dl>
      {fee.financial.documents?.map(doc=><p key={doc.id}>{doc.adjustment_code} · {doc.adjustment_type==='credit'?'Giảm':'Đảo giảm'} {money(doc.total_amount_vnd)} · Hồ sơ hỗ trợ #{doc.support_case_id}</p>)}
    </>}
  </section>;
}
export default function PurchaseFeeSummary({items = [], variant, totalLabel, footer}) {
  const [state, setState] = useState({});
  const key = JSON.stringify(items.map(item=>({price_cny:Object.hasOwn(item,'reference_price_cny') ? item.reference_price_cny : item.price_cny ?? null,quantity:item.quantity})));
  useEffect(()=>{
    const controller = new AbortController();
    const timer = setTimeout(()=>{
      if (!JSON.parse(key).length) {setState({key,error:'Chọn sản phẩm để nhận báo giá.'});return;}
      quotePurchaseFee({items:JSON.parse(key)},controller.signal).then(data=>{if(!controller.signal.aborted)setState({key,data});}).catch(e=>{if(!controller.signal.aborted && e.name!=='AbortError')setState({key,error:e.message});});
    },250);
    return ()=>{clearTimeout(timer);controller.abort();};
  },[key]);
  const data = state.key===key ? state.data : null;
  if (variant === 'cart' || variant === 'checkout') {
    const fee = data?.purchase_fee;
    const pending = state.key !== key;
    const message = !items.length ? 'Chọn sản phẩm để nhận báo giá.' : pending ? 'Đang tính báo giá…' : state.error || fee?.message || 'Chưa xác định';
    // Only add amounts supplied by the current quote; unknown values remain unknown.
    const subtotal = data?.product_total_vnd != null && fee?.final_amount_vnd != null
      && Number.isFinite(Number(data.product_total_vnd)) && Number.isFinite(Number(fee.final_amount_vnd))
      ? Number(data.product_total_vnd) + Number(fee.final_amount_vnd) : null;
    if (variant === 'checkout') return <CheckoutCostSummary data={data} subtotal={subtotal} totalLabel={totalLabel} message={message} pending={items.length > 0 && pending} feeStatus={statuses[fee?.status]} />;
    return <>
      <div className={styles.quote} aria-live="polite" aria-busy={items.length > 0 && pending}>
        <section><h3 className={styles.title}><Coins aria-hidden="true" />Tiền hàng</h3><dl className={styles.rows}>
          <div className={styles.emphasis}><dt>Tổng tiền tham khảo</dt><dd>{totalLabel}</dd></div>
          <div><dt>Tiền hàng VNĐ dự kiến</dt><dd>{money(data?.product_total_vnd)}</dd></div>
          <div><dt>Tỷ giá tham khảo</dt><dd>{data?.exchange_rate ? `${Number(data.exchange_rate).toLocaleString('vi-VN')} VND/CNY` : 'Chưa xác định'}</dd></div>
        </dl></section>
        <section aria-label="Phí dịch vụ mua hộ"><h3 className={styles.title}><HandCoins aria-hidden="true" />Phí mua hộ dự kiến</h3><dl className={styles.rows}>
          <div><dt>Cơ sở tính</dt><dd>Tiền hàng toàn đơn</dd></div>
          {fee?.calculation_method !== 'progressive_tier' && <div><dt>Tỷ lệ áp dụng</dt><dd>{fee?.percentage != null ? `${Number(fee.percentage).toLocaleString('vi-VN')}%` : 'Chưa xác định'}</dd></div>}
          <div className={styles.fee}><dt>Phí mua hộ</dt><dd className={fee?.final_amount_vnd == null ? styles.message : undefined}>{fee?.final_amount_vnd != null ? money(fee.final_amount_vnd) : message}</dd></div>
        </dl>
        <FeeBreakdown fee={fee}/>{fee?.status && <p className={styles.meta}>{statuses[fee.status] || fee.status}</p>}
        {fee?.rate_card_name && <p className={styles.meta}><Info aria-hidden="true" />{fee.rate_card_name} · phiên bản {fee.version}</p>}
        </section>
      </div>
      {footer?.(subtotal)}
    </>;
  }
  return <div aria-live="polite"><div>Tiền hàng VND dự kiến: <strong>{money(data?.product_total_vnd)}</strong></div>{data?.exchange_rate && <small>Tỷ giá tham khảo: {Number(data.exchange_rate).toLocaleString('vi-VN')} VND/CNY</small>}<PurchaseFeeDisplay fee={data?.purchase_fee || {message:state.key===key ? state.error : 'Đang tính báo giá…'}} /></div>;
}
