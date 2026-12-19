import { useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { Button, Modal, Spin, Tag } from 'antd';
import { BarChartOutlined, FileTextOutlined, InfoCircleOutlined, RightOutlined, ShoppingOutlined, TagsOutlined } from '@ant-design/icons';
import type { Fee } from './PurchaseFeePanel';
import { feeStatusLabel, feeStatusColors, feePercentageLabel } from './purchaseFeePresentation';
import './purchase-fee-card.css';

const money = (value?:number|null) => value == null ? 'Chưa xác định' : `${Number(value).toLocaleString('vi-VN')} đ`;

export function PurchaseFeeCard({fee,details,footerContainer}:{fee?:Fee;details:ReactNode;footerContainer?:HTMLElement|null}) {
  const [open,setOpen]=useState(false);
  if(!fee) return <div className="order-fee__loading"><Spin size="small" />Đang tải phí mua hộ…</div>;
  const financial=fee.financial, position=financial?.position;
  const adjusted=financial && (financial.goods_reduction_vnd!==0 || financial.fee_reduction_vnd!==0 || financial.documents.length>0);
  const detailsButton=<Button block className="order-fee__details-button" icon={<FileTextOutlined />} onClick={()=>setOpen(true)}>Xem chi tiết phí<RightOutlined /></Button>;
  return <div className="order-fee">
    <section className="order-fee__compact" aria-label="Phí mua hộ">
      <div className="order-fee__heading"><strong><ShoppingOutlined />Phí mua hộ</strong><Tag color={feeStatusColors[fee.status]}>{feeStatusLabel(fee.status)}</Tag></div>
      <strong className="order-fee__amount">{money(fee.final_amount_vnd)}</strong>
      <div className="order-fee__chips">
        {fee.tiers && <span>Lũy tiến từng phần</span>}
        {fee.percentage!=null && <span>{feePercentageLabel(fee.percentage)}</span>}
        {fee.version!=null && <span title={fee.rate_card_name}><TagsOutlined />Bảng giá v{fee.version}</span>}
        {fee.band && <span><FileTextOutlined />{money(fee.band.amount_from_vnd)} – {fee.band.amount_to_vnd==null?'Không giới hạn':money(fee.band.amount_to_vnd)}</span>}
      </div>
      {fee.message && <p className="order-fee__note">{fee.message}</p>}
      {adjusted && <Tag color="gold" className="order-fee__adjusted">Có điều chỉnh · Xem chi tiết phí</Tag>}
    </section>
    {footerContainer ? createPortal(detailsButton,footerContainer) : detailsButton}
    {financial && <section className="order-fee__position" aria-label="Trạng thái công nợ">
      <h3><BarChartOutlined />Trạng thái công nợ</h3>
      <dl>
        <div><dt>Tiền hàng còn hiệu lực</dt><dd>{money(financial.net_goods_vnd)}</dd></div>
        <div><dt>Phí mua hộ còn hiệu lực</dt><dd>{money(financial.net_fee_vnd)}</dd></div>
        <div className={`order-fee__remaining ${position?.trusted && position.stage==='settlement' && position.remaining_vnd===0?'is-settled-vouchers':''}`}><dt>Còn phải thanh toán theo phiếu</dt><dd>{position?.trusted?money(position.remaining_vnd):'Chưa xác định'}</dd></div>
        {position?.trusted && position.excess_vnd!=null && position.excess_vnd>0 && <div><dt>Tiền thừa xét hoàn</dt><dd>{money(position.excess_vnd)}</dd></div>}
      </dl>
      <p className="order-fee__notice"><InfoCircleOutlined /><span>{position?.stage==='advance'||position?.stage==='unbilled'?'Chưa phát hành phiếu thanh toán cuối. ':''}Số dư chỉ tính theo phiếu đã lập, không xác nhận đã thanh toán toàn bộ đơn hàng.</span></p>
    </section>}
    <Modal title="Chi tiết phí mua hộ" open={open} onCancel={()=>setOpen(false)} footer={<Button onClick={()=>setOpen(false)}>Đóng</Button>} width={620} className="order-fee-detail" styles={{body:{maxHeight:'65dvh',overflowY:'auto'}}}>
      {details}
      {position?.notice && <p>{position.notice}</p>}
      {position?.unbilled_obligation_vnd!=null && <p>Nghĩa vụ chưa lập phiếu: {money(position.unbilled_obligation_vnd)}</p>}
      <p className="order-fee__note">Xác nhận hoặc lập phiếu phí không đồng nghĩa với đã thanh toán phí.</p>
    </Modal>
  </div>;
}
