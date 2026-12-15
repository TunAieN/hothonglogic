import { useState } from 'react';
import { App, Button, Card, Empty, Modal, Table, Typography } from 'antd';
import { DeleteOutlined, EditOutlined, PlusOutlined, ShoppingOutlined } from '@ant-design/icons';
import { PurchaseProductThumb } from './PurchaseProductPicker';
import { OrderProductModal } from './OrderProductModal';
import { cny, lineError, withQuantity, type EditLine } from '../orderEditDraft';
const platformName = (link?: string | null) => { try { const host = new URL(link || '').hostname; return /(^|\.)1688\.com$/.test(host) ? '1688' : /(^|\.)tmall\.com$/.test(host) ? 'Tmall' : /(^|\.)taobao\.com$/.test(host) ? 'Taobao' : ''; } catch { return ''; } };
type Props = { lines: EditLine[]; disabled: boolean; busy: boolean; exchangeRate?: string | number | null; onChange: (lines: EditLine[]) => void };
const blank = (): EditLine => ({ key: crypto.randomUUID(), product_name: '', product_link: '', quantity: 1, price_cny: Number.NaN, note: '', editor: {} });
export function OrderEditProducts({ lines, disabled, busy, exchangeRate, onChange }: Props) {
    const { modal } = App.useApp();
    const [editing, setEditing] = useState<EditLine | null>(null);
    const [deleting, setDeleting] = useState<EditLine | null>(null);
    const open = (line: EditLine) => setEditing(structuredClone(line));
    return <><Card className="oe-card" title={<><ShoppingOutlined /> Danh sách sản phẩm <span className="oe-muted">({lines.length})</span></>} extra={<Button icon={<PlusOutlined />} disabled={disabled || busy} onClick={() => open(blank())}>Bổ sung</Button>}>
 <Table rowKey="key" dataSource={lines} pagination={false} scroll={{ x: 680 }} size="small" locale={{ emptyText: <Empty description="Chưa có sản phẩm"/> }} columns={[
            { title: '#', width: 35, render: (_, _row, index) => index + 1 },
            { title: 'Sản phẩm', render: (_, row) => <div className="oe-product"><PurchaseProductThumb src={row.product_image} name={row.product_name}/><div><Typography.Text strong ellipsis={{ tooltip: row.product_name }}>{row.product_name}</Typography.Text><small>{platformName(row.product_link) && `${platformName(row.product_link)} · `}{row.editor.sku_id ? `SKU: ${row.editor.sku_id} · ` : ''}{row.editor.attributes?.length ? row.editor.attributes.map(a => `${a.name}: ${a.value}`).join(' · ') : [row.color, row.size].filter(Boolean).join(' · ') || 'Chưa có phân loại'}</small>{row.product_link && <a href={row.product_link} target="_blank" rel="noreferrer">Xem nguồn</a>}{row.linked && <small>Đã liên kết nghiệp vụ · Chỉ xem</small>}</div></div> },
            { title: 'Số lượng', width: 112, render: (_, row) => <div className="oe-quantity"><Button aria-label={`Giảm số lượng ${row.product_name}`} disabled={disabled || busy || row.linked || row.quantity <= 1} onClick={() => onChange(lines.map(item => item.key === row.key ? withQuantity(item, item.quantity - 1) : item))}>−</Button><span>{row.quantity}</span><Button aria-label={`Tăng số lượng ${row.product_name}`} disabled={disabled || busy || row.linked} onClick={() => { const next = withQuantity(row, row.quantity + 1); const reason = lineError(next); if (reason) {
                    modal.error({ title: 'Không thể tăng số lượng', content: reason });
                    return;
                } onChange(lines.map(item => item.key === row.key ? next : item)); }}>+</Button></div> },
            { title: 'Đơn giá (CNY)', width: 112, render: (_, row) => <><strong>{cny(row.price_cny)}</strong>{row.editor.reference_price != null && <small className="oe-muted">Tham khảo: {cny(row.editor.reference_price)}</small>}</> },
            { title: 'Thành tiền', width: 112, render: (_, row) => <strong>{cny(Number.isFinite(row.price_cny) ? Math.round(row.price_cny * 100) * row.quantity / 100 : null)}</strong> },
            { title: 'Thao tác', width: 86, render: (_, row) => <div className="oe-actions"><Button type="text" icon={<EditOutlined />} aria-label={`Sửa ${row.product_name}`} disabled={disabled || busy || row.linked} onClick={() => open(row)}/><Button danger type="text" icon={<DeleteOutlined />} aria-label={`Xóa ${row.product_name}`} disabled={disabled || busy || row.linked || lines.length <= 1} onClick={() => setDeleting(row)}/></div> }
        ]}/></Card>
 {editing && <OrderProductModal key={editing.key} line={editing} lines={lines} disabled={disabled} busy={busy} exchangeRate={exchangeRate} onCancel={() => setEditing(null)} onApply={updated => {
    onChange(lines.some(row => row.key === updated.key) ? lines.map(row => row.key === updated.key ? updated : row) : [...lines, updated]); setEditing(null);
 }} />}
 <Modal open={Boolean(deleting)} title={<span><DeleteOutlined /> Xóa sản phẩm</span>} centered onCancel={() => setDeleting(null)} footer={<><Button onClick={() => setDeleting(null)}>Hủy</Button><Button danger type="primary" icon={<DeleteOutlined />} onClick={() => { onChange(lines.filter(row => row.key !== deleting?.key)); setDeleting(null); }}>Xóa khỏi bản nháp</Button></>}>
 <p>Bạn có chắc muốn xóa sản phẩm này khỏi đơn hàng?</p>{deleting && <div className="oe-delete-preview"><PurchaseProductThumb src={deleting.product_image} name={deleting.product_name}/><div><strong>{deleting.product_name}</strong><p>{deleting.editor.attributes?.length ? deleting.editor.attributes.map(attribute=>`${attribute.name}: ${attribute.value}`).join(' · ') : [deleting.color, deleting.size].filter(Boolean).join(' · ')}</p><b>{cny(deleting.price_cny)} × {deleting.quantity}</b></div></div>}<p className="oe-muted">Thay đổi chỉ được lưu khi bấm Cập nhật đơn hàng.</p>
 </Modal></>;
}
