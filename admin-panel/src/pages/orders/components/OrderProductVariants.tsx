import { useState } from 'react';
import { Button, Tag } from 'antd';
// Reuse the existing exact-combination resolver; no second SKU matching engine.
import { optionIsSelectable, resolveSelectedSku } from '../../../../../customer-web/src/services/skuSelection.js';
import type { Attribute, SourceProduct, SourceSku } from '../orderEditDraft';

export function OrderProductVariants({ source, skuId, attributes, disabled, onChoose, onPending }: {
    source: SourceProduct; skuId?: string | null; attributes?: Attribute[]; disabled: boolean;
    onChoose: (sku: SourceSku) => void; onPending: (pending: boolean) => void;
}) {
    const skus = (source.skus || []).map(sku => ({ ...sku, attributes: (sku.attributes || []).map(a => ({ ...a, group_id: a.group_id || a.name, value_id: a.value_id || a.value })) }));
    const groups = [...new Set(skus.flatMap(sku => sku.attributes.map(a => a.group_id)))].map(id => {
        const values = skus.flatMap(sku => sku.attributes.filter(a => a.group_id === id));
        return { group_id: id, name: values[0].name, values: [...new Map(values.map(a => [a.value_id, a])).values()] };
    });
    const [selection, setSelection] = useState<Record<string, string>>(() => Object.fromEntries((attributes || []).map(a => [a.group_id || a.name, a.value_id || a.value]).filter(([id, value]) => groups.some(group => group.group_id === id && group.values.some(option => option.value_id === value)))));
    const available = skus.filter(sku => sku.stock !== 0);
    const choose = (sku: SourceSku) => { onPending(false); onChoose(source.skus!.find(original => original.sku_id === sku.sku_id)!); };
    return <div className="op-variants" aria-label="Phân loại sản phẩm">
        {groups.length ? groups.map(group => <fieldset key={group.group_id}><legend>{group.name}</legend><div className="op-chips">{group.values.map(value => {
            const selected = selection[group.group_id] === value.value_id;
            const possible = optionIsSelectable(group.group_id, value.value_id, available, selection, true);
            return <Button key={value.value_id} aria-pressed={selected} disabled={disabled || (!selected && !possible)} className={selected ? 'op-chip-selected' : ''} onClick={() => {
                const next = { ...selection }; if (selected) delete next[group.group_id]; else next[group.group_id] = value.value_id;
                setSelection(next); const sku = resolveSelectedSku(groups, available, next);
                if (sku?.sku_id) choose(sku); else onPending(true);
            }}>{value.value}</Button>;
        })}</div></fieldset>) : <div className="op-chips">{skus.map((sku, index) => <Button key={sku.sku_id || index} aria-pressed={sku.sku_id === skuId} disabled={disabled || !sku.sku_id || sku.availability === false || sku.stock === 0} className={sku.sku_id === skuId ? 'op-chip-selected' : ''} onClick={() => choose(sku)}>{sku.label || sku.sku_id || 'SKU chưa xác định'}</Button>)}</div>}
        <div className="op-sku-caption"><Tag>SKU</Tag><span>{skuId || 'Chọn đủ thuộc tính để xác định SKU'}</span></div>
        <small className="op-help">Tổ hợp không khả dụng được khóa. Bấm lại lựa chọn hiện tại để bỏ chọn và đổi tổ hợp.</small>
    </div>;
}
