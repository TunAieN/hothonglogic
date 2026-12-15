export const consignmentOrdersPath = '/orders?' + new URLSearchParams({
  'filters[0][field]': 'service_order_kind',
  'filters[0][operator]': 'eq',
  'filters[0][value]': 'consignment',
}).toString();
