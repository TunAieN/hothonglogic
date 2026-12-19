export type Tier = { portion_vnd: number; percentage: string; fee_vnd: number };
const number = (value: string | number) => Number(value).toLocaleString('vi-VN', { maximumFractionDigits: 4 });

export function FeeTiers({ tiers }: { tiers?: Tier[] }) {
  if (!tiers?.length) return null;
  return <div style={{ marginBlock: 10, fontVariantNumeric: 'tabular-nums' }}>
    <strong>Lũy tiến từng phần</strong>
    {tiers.map((tier, index) => tier.portion_vnd > 0 && <div key={index} style={{display:'flex', justifyContent:'space-between', gap:14, paddingBlock:4}}>
      <span>{number(tier.portion_vnd)} × {number(tier.percentage)}%</span>
      <b>{number(tier.fee_vnd)} đ</b>
    </div>)}
    <small>Làm tròn tổng phí đến đồng. Chi tiết phân bổ theo tổng lũy kế.</small>
  </div>;
}
