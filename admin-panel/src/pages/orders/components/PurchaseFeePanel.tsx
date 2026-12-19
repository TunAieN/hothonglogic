import {FeeTiers, type Tier} from './FeeTiers';
import {useEffect, useState} from 'react';
import {Alert, Descriptions, Space, Tag} from 'antd';
import {feeRequest} from '../../shipping-rates/purchaseFeeApi';
import { PurchaseFeeCard } from './PurchaseFeeCard';
import { feeStatusLabel, feePercentageLabel } from './purchaseFeePresentation';
export type Fee = {tiers?:Tier[];quote_token?:string;calculation_method?:string;status:string;message?:string;rate_card_name?:string;version?:number;percentage?:string;gross_amount_vnd?:number;discount_amount_vnd?:number;base_amount_vnd?:number;final_amount_vnd?:number;band?:{amount_from_vnd:number;amount_to_vnd:number|null};financial?:{original_goods_vnd:number;goods_reduction_vnd:number;net_goods_vnd:number;original_fee_vnd:number;fee_reduction_vnd:number;net_fee_vnd:number;position:{trusted:boolean;stage?:string;notice?:string;remaining_vnd?:number;excess_vnd?:number;unbilled_obligation_vnd?:number};documents:{id:number;adjustment_code:string;support_case_id:number;total_amount_vnd:number;adjustment_type:string}[]}};
export function PurchaseFeePanel({orderId,footerContainer}:{orderId:string|number;footerContainer?:HTMLElement|null}) {
  const [fee,setFee]=useState<Fee>(); const [error,setError]=useState('');
  // Preserve the existing reset so a different order never displays the previous order's fee.
  // eslint-disable-next-line react-hooks/set-state-in-effect
  useEffect(()=>{let live=true;setFee(undefined);setError('');feeRequest<Fee>(`orders/${orderId}`).then(f=>{if(live)setFee(f);}).catch(e=>{if(live)setError(e.message);});return()=>{live=false;};},[orderId]);
  if(error)return <Alert type="warning" title={error}/>;
  const money=(v?:number)=>v==null?'Chưa xác định':`${v.toLocaleString('vi-VN')} đ`;
  const details = <><Descriptions title="Phí mua hộ" column={1} size="small" items={[
    {key:'card',label:'Bảng giá',children:fee?.rate_card_name ? `${fee.rate_card_name} · v${fee.version}` : fee?.message || 'Đang tải…'},
    {key:'version',label:'Phiên bản chính sách',children:fee?.version ?? 'Chưa xác định'},
    {key:'base',label:'Tiền sản phẩm toàn đơn',children:money(fee?.base_amount_vnd)},
    ...(fee?.tiers ? [{key:'tiers',label:'Cách tính',children:<FeeTiers tiers={fee.tiers}/>}] : [
    {key:'band',label:'Bậc giá',children:fee?.band ? `${money(fee.band.amount_from_vnd)} – ${fee.band.amount_to_vnd==null?'Không giới hạn':money(fee.band.amount_to_vnd)}` : '—'},
    {key:'rate',label:'Tỷ lệ',children:fee?.percentage==null?'Chưa xác định':feePercentageLabel(fee.percentage)}]),
    {key:'gross',label:'Phí mua hộ ban đầu',children:money(fee?.gross_amount_vnd)},
    {key:'discount',label:'Giảm phí theo chính sách',children:money(fee?.discount_amount_vnd)},
    {key:'fee',label:'Phí mua hộ',children:money(fee?.final_amount_vnd)},
    {key:'status',label:'Trạng thái',children:fee ? feeStatusLabel(fee.status) : 'Đang tải'},
  ]}/>{fee?.financial && <><Descriptions title="Nghĩa vụ sau điều chỉnh" column={1} size="small" items={[
    {key:'original-goods',label:'Tiền hàng gốc',children:money(fee.financial.original_goods_vnd)},
    {key:'goods-credit',label:'Giảm tiền hàng đã ghi sổ',children:money(fee.financial.goods_reduction_vnd)},
    {key:'goods-net',label:'Tiền hàng còn hiệu lực',children:money(fee.financial.net_goods_vnd)},
    {key:'fee-original',label:'Phí mua hộ gốc',children:money(fee.financial.original_fee_vnd)},
    {key:'fee-credit',label:'Giảm phí mua hộ đã ghi sổ',children:money(fee.financial.fee_reduction_vnd)},
    {key:'fee-net',label:'Phí mua hộ còn hiệu lực',children:money(fee.financial.net_fee_vnd)},
    {key:'debt',label:'Còn phải thanh toán theo phiếu',children:fee.financial.position.trusted ? money(fee.financial.position.remaining_vnd) : 'Chưa có phiếu phân bổ'},
    {key:'excess',label:'Tiền thừa xét hoàn',children:fee.financial.position.trusted ? money(fee.financial.position.excess_vnd) : 'Chưa có phiếu phân bổ'},
  ]}/><Space wrap>{fee.financial.documents.map(doc=><Tag key={doc.id}><a href={`/customer-support?case=${doc.support_case_id}`}>{doc.adjustment_code}</a> · {doc.adjustment_type==='credit'?'Giảm':'Đảo giảm'} {money(doc.total_amount_vnd)}</Tag>)}</Space></>}</>;
  return <PurchaseFeeCard fee={fee} details={details} footerContainer={footerContainer} />;
}
