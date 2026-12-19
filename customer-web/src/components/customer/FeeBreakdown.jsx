const fmt = value => Number(value).toLocaleString('vi-VN', {maximumFractionDigits:4});

export default function FeeBreakdown({fee}) {
  if (fee?.calculation_method !== 'progressive_tier' || !fee.tiers?.length) return null;
  return <details style={{marginBlock:10, fontSize:14, lineHeight:1.6, fontVariantNumeric:'tabular-nums'}}>
    <summary style={{cursor:'pointer',color:'#1261a4'}}>Lũy tiến từng phần · Xem cách tính {fee.order_code || ''} · v{fee.version}</summary>
    <p>Phí mua hộ được tính lũy tiến từng phần theo giá trị tiền hàng của đơn. Mỗi phần giá trị được áp dụng mức phí tương ứng với từng bậc.</p>
    {fee.tiers.map((t,i) => t.portion_vnd > 0 && <div key={i}>
      {fmt(t.portion_vnd)} × {fmt(t.percentage)}% = <b>{fmt(t.fee_vnd)} đ</b>
    </div>)}
    <strong>Tổng phí mua hộ ban đầu {fmt(fee.gross_amount_vnd)} đ</strong>
    <p>Làm tròn tổng đến đồng. Các dòng phân bổ theo tổng lũy kế.</p>
  </details>;
}
