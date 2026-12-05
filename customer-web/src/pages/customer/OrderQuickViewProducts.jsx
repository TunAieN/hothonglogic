import { useState } from 'react';
import { ExternalLink, Info, List, Store } from 'lucide-react';
import ProductThumbnail from '../../components/customer/ProductThumbnail.jsx';
import { EmptyState } from '../../components/customer/PortalComponents.jsx';
import { productPresentation } from './orderProductPresentation.js';
import { cny, groupRecordedTotals, groupsByProduct, groupsByShop, itemPlatform, itemPriceState, itemSubtotal, itemVariant, offerId, orderDisplayCounts, platformLabels } from './orderMultiplatformPresentation.js';
import s from './OrderQuickView.module.css';

export function SourceBadge({ platform }) {
  return <span className={s.badge} data-platform={platform}>{platformLabels[platform] || platformLabels.unknown}</span>;
}
function PriceNote({ order, item }) {
  return <small className={s.priceNote} title="Giá ghi nhận trên đơn; không lấy giá nguồn hoặc tỷ giá hiện tại để tính lại.">{itemPriceState(order, item)} <Info size={11} aria-hidden="true" /></small>;
}
function SourceLink({ item }) {
  const display = productPresentation(item);
  return display.productUrl && <a className={s.sourceLink} href={display.productUrl} target="_blank" rel="noopener noreferrer">Xem nguồn <ExternalLink size={12} /></a>;
}
function ProductNotes({ items }) {
  return items.some((row) => row.note) && <details className={s.notes}><summary>Ghi chú sản phẩm</summary>{items.filter((row) => row.note).map((row) => <p key={row.id}>{itemVariant(row)}: {productPresentation(row).note}</p>)}</details>;
}
function WholesaleProduct({ group, order, number }) {
  const [expanded, setExpanded] = useState(false);
  const first = group.first;
  const display = productPresentation(first);
  const total = groupRecordedTotals(group.items, order);
  const shown = expanded ? group.items : group.items.slice(0, 5);
  return <section className={s.wholesaleCard} aria-label={`Sản phẩm ${number}: ${first.product_name || 'Chưa có tên'}`}>
    <div className={s.productNumber}>Sản phẩm {number}</div>
    <div className={s.wholesaleLayout}>
      <ProductThumbnail src={first.product_image} alt={first.product_name || 'Sản phẩm'} size="medium" />
      <div className={s.wholesaleContent}>
        <div className={s.productTitle}><SourceBadge platform="1688" /><h3 title={first.product_name}>{first.product_name || 'Chưa có tên sản phẩm'}</h3></div>
        <p className={s.supplier}><Store size={12} />{display.shopName}{display.shopUrl && <a href={display.shopUrl} target="_blank" rel="noopener noreferrer" aria-label={`Xem shop ${display.shopName}`}><ExternalLink size={12} /></a>}</p>
        <div className={s.productMetadata}><span>{offerId(first) ? `Mã offer: ${offerId(first)}` : 'Chưa có mã offer'}</span><span>{group.items.length} dòng SKU · Số lượng: {total.quantity}</span><SourceLink item={first} /></div>
        <div className={s.skuScroll} tabIndex={0} role="region" aria-label={`Phân loại sản phẩm ${number}`}><table className={s.skus}><thead><tr><th>Phân loại đã đặt</th><th>Số lượng</th><th>Đơn giá</th><th>Thành tiền</th></tr></thead><tbody>{shown.map((row) => <tr key={row.id}><td><div className={s.variant}><ProductThumbnail src={row.product_image} alt={itemVariant(row)} size="small" /><div><strong title={itemVariant(row)}>{itemVariant(row)}</strong>{row.source_sku_id && <small>SKU: {row.source_sku_id}</small>}</div></div></td><td>{row.quantity}{row.sales_unit && <small>{row.sales_unit}</small>}</td><td>{cny(row.reference_price_known === false ? null : row.price_cny)}<PriceNote order={order} item={row} /></td><td><strong>{cny(itemSubtotal(row))}</strong></td></tr>)}</tbody></table></div>
        {group.items.length > 5 && <button className={s.expand} aria-expanded={expanded} onClick={() => setExpanded((v) => !v)}>{expanded ? 'Thu gọn phân loại' : `Xem đủ ${group.items.length} dòng SKU`}</button>}
        <div className={s.productTotal}><span>{order.creation_source === 'customer_portal' ? 'Tạm tính' : 'Tiền hàng'} sản phẩm {number}<small>SL: {total.quantity}</small></span><div><strong>{total.cny}</strong>{total.vnd && <small>{total.vnd} · quy đổi đã lưu</small>}</div></div>
        <details className={s.priceDetails}><summary>Chi tiết giá sỉ</summary><p>Không có dữ liệu bậc giá đã lưu. Giá từng dòng là giá ghi nhận trên đơn, không áp lại bậc giá nguồn hiện tại.</p></details>
        <ProductNotes items={group.items} />
      </div>
    </div>
  </section>;
}

function RetailRow({ item, order }) {
  const display = productPresentation(item);
  return <article className={s.retailRow} aria-label={item.product_name || 'Sản phẩm chưa có tên'}>
    <ProductThumbnail src={item.product_image} alt={item.product_name || 'Sản phẩm'} size="medium" />
    <div className={s.retailInfo}><div className={s.productTitle}><SourceBadge platform={itemPlatform(item)} /><h3 title={item.product_name}>{item.product_name || 'Chưa có tên sản phẩm'}</h3></div><p className={s.retailVariant} title={itemVariant(item)}>{itemVariant(item)}</p>{item.source_sku_id && <small>SKU: {item.source_sku_id}</small>}<div className={s.rowLinks}><SourceLink item={item} /><span title={display.shopName}>{display.shopName}</span></div>{item.note && <ProductNotes items={[item]} />}</div>
    <div className={s.retailPrice}><span>Đơn giá</span><strong>{cny(item.reference_price_known === false ? null : item.price_cny)}</strong><PriceNote order={order} item={item} /></div>
    <div className={s.retailQuantity}><span>Số lượng</span><strong>{item.quantity}</strong>{item.sales_unit && <small>{item.sales_unit}</small>}</div>
    <div className={s.retailSubtotal}><span>Thành tiền</span><strong>{cny(itemSubtotal(item))}</strong></div>
  </article>;
}
function RetailProducts({ items, order }) {
  const shops = groupsByShop(items);
  const known = shops.filter((shop) => shop.identified);
  const [view, setView] = useState('shops');
  const canGroup = known.length > 1 || shops.some((shop) => shop.identified && shop.items.length > 1);
  const grouped = canGroup && view === 'shops';
  return <section className={s.retailCard} aria-label="Sản phẩm Taobao/Tmall và nguồn khác">
    <div className={s.retailToolbar}><strong>Danh sách sản phẩm <small>{groupsByProduct({ items }).length} sản phẩm · {items.length} dòng</small></strong>{canGroup && <div className={s.viewButtons} aria-label="Kiểu xem sản phẩm"><button aria-pressed={!grouped} onClick={() => setView('list')}><List size={15} />Danh sách</button><button aria-pressed={grouped} onClick={() => setView('shops')}><Store size={15} />Nhóm theo shop</button></div>}</div>
    {grouped ? shops.map((group) => <div className={s.shopGroup} key={group.key}><header><Store size={15} /><strong>{group.identified ? group.shop.shopName : 'Sản phẩm chưa xác định shop'}</strong>{group.identified && group.shop.shopUrl && <a href={group.shop.shopUrl} target="_blank" rel="noopener noreferrer" aria-label={`Xem shop ${group.shop.shopName}`}><ExternalLink size={13} /></a>}<small>{group.items.length} dòng sản phẩm</small></header>{group.items.map((item) => <RetailRow key={item.id} item={item} order={order} />)}</div>) : items.map((item) => <RetailRow key={item.id} item={item} order={order} />)}
  </section>;
}
export default function OrderQuickViewProducts({ order }) {
  const products = groupsByProduct(order);
  const wholesale = products.filter((group) => group.platform === '1688');
  const retail = (order.items || []).filter((item) => itemPlatform(item) !== '1688');
  const counts = orderDisplayCounts(order);
  return <div className={s.products}>
    <div className={s.productsCount}><span>Tổng sản phẩm: <b>{counts.products}</b></span><span>Dòng phân loại / SKU: <b>{counts.rows}</b></span><span>Tổng số lượng: <b>{counts.quantity}</b></span></div>
    {!products.length && <EmptyState title="Đơn chưa có dữ liệu sản phẩm" />}
    {wholesale.map((group, index) => <WholesaleProduct key={group.key} group={group} order={order} number={index + 1} />)}
    {retail.length > 0 && <RetailProducts items={retail} order={order} />}
  </div>;
}
