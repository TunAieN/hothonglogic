declare module '*services/skuSelection.js' {
    type Sku = { attributes?: Array<{ group_id?: string; value_id?: string }>; availability?: boolean };
    export function optionIsSelectable(groupId: string, valueId: string, skus: Sku[], selection: Record<string, string>, complete: boolean): boolean;
    export function resolveSelectedSku<T extends Sku>(groups: Array<{ group_id: string }>, skus: T[], selection: Record<string, string>): T | null;
}
