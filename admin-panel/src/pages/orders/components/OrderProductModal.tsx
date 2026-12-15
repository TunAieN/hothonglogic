import { useEffect, useRef, useState } from 'react';
import { Alert, App, Button, Collapse, ConfigProvider, Empty, Input, InputNumber, Modal, Tag, theme } from 'antd';
import { LeftOutlined, LinkOutlined, PlusOutlined, ReloadOutlined, RightOutlined, SaveOutlined, ShoppingOutlined, StarFilled, StarOutlined } from '@ant-design/icons';
import { staffExtract, staffRefreshSku } from '../../product-lookups/staffExtract';
import { canRefreshSku, mergeSkuRefresh, skuPriceKey } from '../orderProductSkuRefresh';
import { chooseSku, cny, lineError, lineIdentity, productIdentity, variantIdentity, refreshSourceReferences, selectedSku, sourcePrice, splitProductNote, withBusinessNote, withQuantity, vnd, type EditLine, type SourceProduct, type SourceSku } from '../orderEditDraft';
import { OrderProductVariants } from './OrderProductVariants';
import './order-product-modal.css';

export function OrderProductModal({ line, lines, disabled, busy, exchangeRate, onCancel, onApply }: {
    line: EditLine; lines: EditLine[]; disabled: boolean; busy: boolean; exchangeRate?: string | number | null;
    onCancel: () => void; onApply: (line: EditLine) => void;
}) {
    const { modal } = App.useApp(); const { token } = theme.useToken();
    const isEditing = lines.some(row => row.key === line.key);
    const [editing, setEditing] = useState(() => structuredClone(line));
    const [error, setError] = useState(''); const [loading, setLoading] = useState(false);
    const [synced, setSynced] = useState(''); const [sourceVersion, setSourceVersion] = useState(0); const [photo, setPhoto] = useState<string | null>(null);
    const [failed, setFailed] = useState<string[]>([]); const [pendingVariant, setPendingVariant] = useState(false);
    const [skuLoading, setSkuLoading] = useState(false); const [skuMessage, setSkuMessage] = useState('');
    const skuQueue = useRef<Promise<void>>(Promise.resolve()); const freshSkus = useRef(new Set<string>());
    const priceRevision = useRef(0); const imageRevision = useRef(0);
    const version = useRef(0); useEffect(() => () => { version.current++; }, []);
    const close = () => { version.current++; onCancel(); };
    const update = (patch: Partial<EditLine>) => {
        if ('price_cny' in patch) priceRevision.current++;
        if ('product_image' in patch) imageRevision.current++;
        setEditing(row => ({ ...row, ...patch }));
    };
    const images = [...new Set([editing.product_image, ...(editing.editor.images || [])].filter((src): src is string => Boolean(src)))];
    const displayed = photo && images.includes(photo) ? photo : images[0];
    const imageIndex = images.indexOf(displayed); const source = editing.editor.source;
    const notes = splitProductNote(editing.note || '');
    const total = Number.isFinite(editing.price_cny) ? Math.round(editing.price_cny * 100) * editing.quantity / 100 : null;
    const rate = exchangeRate != null && Number.isFinite(Number(exchangeRate)) && Number(exchangeRate) > 0 ? Number(exchangeRate) : null;
    const locked = disabled || busy || loading;
    const refreshSkuPrice = (line: EditLine, preservePrice = true) => {
        if (!canRefreshSku(line)) return;
        const seq = ++version.current; const priceAtStart = priceRevision.current; const imageAtStart = imageRevision.current;
        setSkuLoading(true); setSkuMessage(''); setError('');
        // The worker has one external read at a time. Drop superseded queued
        // requests; a late response never updates a different SKU or closed modal.
        skuQueue.current = skuQueue.current.catch(() => {}).then(async () => {
            if (seq !== version.current) return;
            try {
                const fresh = await staffRefreshSku(line.product_link!, line.editor.sku_id!) as SourceProduct;
                if (seq !== version.current) return;
                // Validate before entering a React updater; updater failures are
                // not Promise errors and must not crash the whole order editor.
                mergeSkuRefresh(line, fresh, lines);
                freshSkus.current.add(skuPriceKey(line));
                setEditing(current => {
                    if (seq !== version.current || skuPriceKey(current) !== skuPriceKey(line)) return current;
                    const merged = mergeSkuRefresh(current, fresh, lines);
                    return { ...merged,
                        price_cny: priceRevision.current !== priceAtStart || (preservePrice && Number.isFinite(current.price_cny)) ? current.price_cny : merged.editor.reference_price ?? Number.NaN,
                        product_image: imageRevision.current !== imageAtStart ? current.product_image : merged.product_image };
                });
                setSkuMessage(`Đã lấy giá đúng SKU ${line.editor.sku_id}.`);
            } catch (reason) { if (seq === version.current) setError(reason instanceof Error ? reason.message : 'Không lấy được giá SKU. Bản nháp được giữ nguyên.'); }
            finally { if (seq === version.current) setSkuLoading(false); }
        });
    };
    const choose = (sku: SourceSku) => {
        version.current++; setSkuLoading(false); setSkuMessage('');
        const chosen = chooseSku(editing, sku);
        const next = refreshSourceReferences([...lines.filter(row => row.key !== editing.key), chosen]).find(row => row.key === chosen.key)!;
        const needsFreshPrice = canRefreshSku(next) && !freshSkus.current.has(skuPriceKey(next));
        const selected = needsFreshPrice ? { ...next, price_cny: Number.NaN, editor: { ...next.editor, reference_price: null } } : { ...next, price_cny: next.editor.reference_price ?? Number.NaN };
        setEditing(selected); setPhoto(sku.image || null); setError('');
        if (needsFreshPrice) refreshSkuPrice(selected, false);
    };
    const changeQuantity = (quantity: number | null) => setEditing(refreshSourceReferences([...lines.filter(row => row.key !== editing.key), withQuantity(editing, quantity ?? 0)]).find(row => row.key === editing.key)!);
    const apply = () => {
        if (locked || skuLoading || pendingVariant) return;
        const invalid = lineError(editing);
        if (invalid) { setError(invalid); return; }
        if (lines.some(row => row.key !== editing.key && productIdentity(editing.product_link) && lineIdentity(row) === lineIdentity(editing))) {
            setError('Sản phẩm cùng shop và SKU đã có trong đơn. Hãy sửa dòng hiện có; không tự gộp giá hoặc ghi chú.'); return;
        }
        version.current++; onApply({ ...editing, editor: { ...editing.editor, price_confirmed: true } });
    };
    const load = async () => {
        if (!editing.product_link || locked || skuLoading) return;
        const seq = ++version.current; setLoading(true); setError(''); setSynced('');
        try {
            const fresh = await staffExtract(editing.product_link) as SourceProduct;
            if (seq !== version.current) return;
            if (productIdentity(fresh.normalized_url || fresh.source_url) !== productIdentity(editing.product_link)) throw new Error('Kết quả nguồn không khớp link sản phẩm. Bản nháp được giữ nguyên.');
            if (!fresh.title) throw new Error('Nguồn chưa trả tên sản phẩm. Bản nháp được giữ nguyên.');
            modal.confirm({ title: 'Áp dụng dữ liệu vừa lấy từ nguồn?', content: 'Cập nhật tên, gallery và dữ liệu phân loại trong bản nháp. Ghi chú nghiệp vụ và đơn giá đang xác nhận của SKU hiện tại được giữ lại. Chưa lưu vào đơn hàng.', okText: 'Áp dụng dữ liệu', cancelText: 'Giữ bản nháp', onOk: () => {
                if (seq !== version.current) return;
                const sameSku = fresh.skus?.find(sku => sku.sku_id && sku.sku_id === editing.editor.sku_id);
                const reference = sourcePrice(fresh, sameSku, editing.quantity);
                const next: EditLine = { ...editing, product_name: fresh.title!, product_image: sameSku?.image || fresh.main_image || editing.product_image,
                    shop_id: editing.shop_id || (typeof fresh.shop_source?.shop_id === 'string' ? fresh.shop_source.shop_id : null),
                    shop_name: editing.shop_name || (typeof fresh.shop_source?.shop_name === 'string' ? fresh.shop_source.shop_name : null),
                    seller: editing.seller || (typeof fresh.shop_source?.shop_url === 'string' ? fresh.shop_source.shop_url : null),
                    editor: { ...editing.editor, source: fresh, images: fresh.images || [], reference_price: fresh.has_variants && !sameSku ? null : reference } };
                if (sameSku) { next.editor.sku_id = sameSku.sku_id; next.editor.attributes = sameSku.attributes; }
                // Unknown or missing variants are retained for display and cannot silently change identity.
                if (!fresh.has_variants && !Number.isFinite(editing.price_cny)) next.price_cny = reference ?? Number.NaN;
                setEditing(next); setPhoto(null); setSourceVersion(value => value + 1); setPendingVariant(Boolean(fresh.has_variants && !sameSku));
                freshSkus.current.clear();
                setSynced(fresh.extraction_status === 'partial' ? 'Đã lấy dữ liệu một phần. Kiểm tra phân loại và giá còn thiếu trước khi lưu.' : 'Đã đồng bộ dữ liệu nguồn vào bản nháp.');
                if (sameSku && canRefreshSku(next)) refreshSkuPrice(next);
            } });
        } catch (reason) { if (seq === version.current) setError(reason instanceof Error ? reason.message : 'Không lấy được dữ liệu nguồn. Bản nháp được giữ nguyên.'); }
        finally { if (seq === version.current) setLoading(false); }
    };
    let platform = source?.platform || ''; let productId = source?.product_id || ''; let safeLink: string | undefined;
    try { const url = new URL(editing.product_link || ''); if (['https:', 'http:'].includes(url.protocol) && !url.username && !url.password) safeLink = url.href;
        platform ||= /(^|\.)1688\.com$/.test(url.hostname) ? '1688' : /(^|\.)tmall\.com$/.test(url.hostname) ? 'Tmall' : /(^|\.)taobao\.com$/.test(url.hostname) ? 'Taobao' : '';
        productId ||= url.searchParams.get('id') || /\/offer\/(\d+)\.html/.exec(url.pathname)?.[1] || '';
    } catch { /* Invalid URL remains editable; never open it. */ }
    const selectable = source?.has_variants && source.sku_extraction_complete && Boolean(source.skus?.length);
    const verifiedReference = freshSkus.current.has(skuPriceKey(editing)) || source?.field_sources?.price?.verification_status === 'verified';
    return <ConfigProvider theme={{ token: { colorPrimary: '#123c74', borderRadius: token.borderRadius } }}><Modal open width={1020} centered destroyOnHidden className="op-modal" title={<div className="op-heading"><span className="op-heading-icon"><ShoppingOutlined /></span><div>{isEditing ? 'Sửa sản phẩm' : 'Thêm sản phẩm'}<small>Hoàn thiện thông tin trong bản nháp đơn hàng</small></div></div>} onCancel={close} mask={{ closable: false }} footer={<div className="op-footer">
        <div className="op-total" aria-live="polite"><span>Thành tiền sản phẩm</span><strong>{cny(total)}</strong>{total != null && rate != null && <small>≈ {vnd(Math.round(total * rate))} <span>· Tỷ giá {vnd(rate)}/CNY</span></small>}</div>
        <div className="op-footer-actions"><Button onClick={close}>Hủy</Button><Button type="primary" loading={busy} disabled={locked || skuLoading || pendingVariant} icon={isEditing ? <SaveOutlined /> : <PlusOutlined />} onClick={apply}>{isEditing ? 'Lưu thay đổi' : 'Thêm sản phẩm'}</Button></div>
    </div>}>
        <div className="op-body">
            {(error || loading || skuLoading || skuMessage || synced) && <Alert className="op-status" showIcon type={error ? 'error' : loading || skuLoading ? 'info' : skuMessage ? 'success' : source?.extraction_status === 'partial' ? 'warning' : 'success'} title={error || (loading ? 'Đang lấy dữ liệu bằng Staff Extension…' : skuLoading ? `Đang lấy giá SKU ${editing.editor.sku_id}…` : skuMessage || synced)} />}
            <div className="op-grid"><aside className="op-media">
                <div className="op-gallery">
                    {displayed && !failed.includes(displayed) ? <img src={displayed} alt={editing.product_name || 'Ảnh sản phẩm'} onError={() => setFailed(rows => [...rows, displayed])} /> : <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có ảnh khả dụng" />}
                    {images.length > 1 && <><Button className="op-gallery-prev" shape="circle" icon={<LeftOutlined />} aria-label="Ảnh trước" onClick={() => setPhoto(images[(imageIndex - 1 + images.length) % images.length])} /><Button className="op-gallery-next" shape="circle" icon={<RightOutlined />} aria-label="Ảnh tiếp theo" onClick={() => setPhoto(images[(imageIndex + 1) % images.length])} /></>}
                    {displayed && <Button className="op-cover" size="small" icon={displayed === editing.product_image ? <StarFilled /> : <StarOutlined />} disabled={locked || displayed === editing.product_image} onClick={() => update({ product_image: displayed })}>{displayed === editing.product_image ? 'Ảnh đại diện' : 'Đặt làm ảnh đại diện'}</Button>}
                    {images.length > 1 && <span className="op-image-count">{imageIndex + 1} / {images.length}</span>}
                </div>
                {images.length > 1 && <div className="op-thumbnails">{images.map((src, index) => <Button key={src} aria-label={`Ảnh sản phẩm ${index + 1}`} aria-pressed={displayed === src} onClick={() => setPhoto(src)}><img src={src} alt="" />{src === editing.product_image && <StarFilled />}</Button>)}</div>}
                {(platform || productId) && <div className="op-origin">{platform && <Tag>{platform}</Tag>}{productId && <span>Mã nguồn <strong>{productId}</strong></span>}</div>}
                <p className="op-help">Ảnh và thông tin nguồn chỉ cập nhật trong bản nháp. Đơn hàng được lưu khi bấm Cập nhật đơn hàng.</p>
                <Collapse ghost size="small" items={[{ key: 'advanced', label: 'Thông tin nâng cao', children: <div className="op-advanced"><label>URL ảnh sản phẩm<Input aria-label="URL ảnh sản phẩm" disabled={locked} value={editing.product_image || ''} onChange={event => update({ product_image: event.target.value })} /></label><small className="op-help">Dùng ảnh từ nguồn hoặc URL ảnh; không tải tệp tạm lên đơn hàng.</small>{notes.metadata && <details><summary>Metadata nguồn đang được bảo toàn</summary><pre>{notes.metadata}</pre></details>}</div> }]} />
            </aside><fieldset className="op-fields" disabled={locked}>
                <label>Tên sản phẩm <b>*</b><Input.TextArea aria-label="Tên sản phẩm" autoSize={{ minRows: 2, maxRows: 4 }} value={editing.product_name} maxLength={500} onChange={event => update({ product_name: event.target.value })} /></label>
                <label>Link sản phẩm<div className="op-link-row"><Input aria-label="Link sản phẩm" value={editing.product_link || ''} onChange={event => {
                    const url = event.target.value;
                    if (productIdentity(url) !== productIdentity(editing.product_link) || variantIdentity(url) !== variantIdentity(editing.product_link)) {
                        update({ product_link: url, product_image: null, price_cny: Number.NaN, color: null, size: null, seller: null, shop_id: null, shop_name: null, editor: {} });
                        version.current++; freshSkus.current.clear(); setSkuLoading(false); setSkuMessage('');
                        setPhoto(null); setPendingVariant(false); setSynced(''); setError('Link đã đổi. Đồng bộ từ nguồn hoặc nhập thông tin và đơn giá xác nhận mới.');
                    } else update({ product_link: url });
                }} /><Button href={safeLink} target="_blank" rel="noreferrer" icon={<LinkOutlined />} aria-label="Mở link nguồn" disabled={!safeLink || locked} /></div></label>
                <Button className="op-sync" icon={<ReloadOutlined />} loading={loading} disabled={locked || skuLoading || !editing.product_link} onClick={() => void load()}>Đồng bộ từ nguồn</Button>
                <section className="op-variant-section"><h4>Phân loại sản phẩm</h4>
                    {selectable ? <OrderProductVariants key={sourceVersion} source={source!} skuId={editing.editor.sku_id} attributes={editing.editor.attributes} disabled={locked} onChoose={choose} onPending={pending => { setPendingVariant(pending); if (pending) { version.current++; setSkuLoading(false); setSkuMessage(''); } }} /> : <>
                        <div className="op-current-variant">{editing.editor.attributes?.length ? editing.editor.attributes.map(a => <Tag key={`${a.name}:${a.value}`}>{a.name}: {a.value}</Tag>) : [editing.color, editing.size].filter(Boolean).join(' / ') || 'Chưa có dữ liệu phân loại'}</div>
                        <div className="op-sku-caption"><Tag>SKU</Tag><span>{editing.editor.sku_id || 'Chưa xác định'}</span></div>
                        <small className="op-help">Phân loại hiện tại chỉ đọc. Đồng bộ từ nguồn để lấy đủ dữ liệu và chọn phân loại khác; SKU đang lưu được giữ nguyên.</small>
                        {!editing.editor.sku_id && !source?.has_variants && <div className="op-two"><label>Màu / thuộc tính<Input aria-label="Màu sản phẩm" value={editing.color || ''} onChange={event => update({ color: event.target.value })} /></label><label>Kích cỡ<Input aria-label="Kích cỡ" value={editing.size || ''} onChange={event => update({ size: event.target.value })} /></label></div>}
                    </>}{pendingVariant && <small className="op-validation">Chọn đủ thuộc tính trước khi lưu thay đổi.</small>}
                </section>
                <div className="op-reference"><span>Giá nguồn tham khảo</span><strong>{skuLoading ? 'Đang lấy giá…' : cny(editing.editor.reference_price)}</strong><Tag color={verifiedReference ? 'success' : 'default'}>{verifiedReference ? 'Có bằng chứng nguồn' : 'Nguồn chưa xác minh'}</Tag>{canRefreshSku(editing) && <Button size="small" icon={<ReloadOutlined />} loading={skuLoading} disabled={locked || pendingVariant} onClick={() => refreshSkuPrice(editing)}>Lấy lại giá SKU</Button>}</div>
                <div className="op-two"><label>Đơn giá xác nhận (CNY) <b>*</b><InputNumber aria-label="Đơn giá xác nhận CNY" disabled={locked} min={0.01} max={999999999} precision={2} value={Number.isFinite(editing.price_cny) ? editing.price_cny : null} onChange={value => update({ price_cny: value ?? Number.NaN })} /></label>
                    <label>Số lượng <b>*</b><div className="op-stepper"><Button aria-label="Giảm số lượng sản phẩm" disabled={locked || skuLoading || editing.quantity <= 1} onClick={() => changeQuantity(editing.quantity - 1)}>−</Button><InputNumber aria-label="Số lượng sản phẩm" disabled={locked || skuLoading} controls={false} min={1} max={selectedSku(editing)?.stock ?? 1000000} precision={0} value={editing.quantity || null} onChange={changeQuantity} /><Button aria-label="Tăng số lượng sản phẩm" disabled={locked || skuLoading || editing.quantity >= (selectedSku(editing)?.stock ?? 1000000)} onClick={() => changeQuantity(editing.quantity + 1)}>+</Button></div></label>
                </div>
                <label>Ghi chú sản phẩm<Input.TextArea aria-label="Ghi chú sản phẩm" rows={3} maxLength={Math.max(0, 500 - notes.metadata.length - (notes.metadata ? 1 : 0))} showCount placeholder="Ghi chú cần thiết cho nhân viên" value={notes.plain} onChange={event => update({ note: withBusinessNote(editing.note, event.target.value) })} /></label>
            </fieldset></div>
        </div>
    </Modal></ConfigProvider>;
}
