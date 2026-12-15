export function valueAddedScope(positions) {
  return positions == null
    ? { scope: 'order', item_ids: [] }
    : { scope: 'items', item_ids: [], item_positions: positions };
}
