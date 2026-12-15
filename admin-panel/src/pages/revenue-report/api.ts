import { client, getGraphqlAuthHeaders, syncGraphqlAuthToken } from '../../providers/graphqlClient';

export type RevenueGroupBy = 'DAY' | 'WEEK' | 'MONTH' | 'QUARTER' | 'YEAR';
export type RevenueReportInput = {
  dateFrom: string; dateTo: string; groupBy: RevenueGroupBy;
  warehouseId?: string; cnWarehouseId?: string; routeId?: string; partnerId?: string;
  customerId?: string; customerGroup?: string; serviceCode?: string; paymentMethod?: string;
  paymentStatus?: string; costStatus?: string; includeDemo?: boolean; orderKind?: string; vasServiceCode?: string;
  detailPage?: number; detailPageSize?: number; detailSortField?: string; detailSortDirection?: 'asc' | 'desc';
  detailSearch?: string; freightMissingOnly?: boolean;
};
export type FinancialMetric = { key: string; label: string; value: number | null; previous: number | null; changePercent: number | null };
export type FinancialRow = {
  id: string; code: string; date?: string | null; customer?: string | null; status?: string | null;
  amount?: number | null; paid?: number | null; remaining?: number | null; voucherId?: string | null; voucherCode?: string | null;
  category?: string | null; method?: string | null; provider?: string | null; dueAt?: string | null; invoiceCode?: string | null; orderCode?: string | null;
  packageCode?: string | null; batchCode?: string | null; route?: string | null; partner?: string | null; service?: string | null;
  cnWarehouse?: string | null; vnWarehouse?: string | null; customerRateId?: string | null; partnerRateId?: string | null;
  weight?: number | null; batchEstimated?: number | null; currency?: string | null; confirmedCost?: number | null;
  contribution?: number | null; margin?: number | null; costStatus?: string | null; demo?: boolean | null;
  expected?: number | null; actual?: number | null; difference?: number | null; reason?: string | null;
  voucherType?: string | null; positiveAmount?: number | null; adjustments?: number | null;
};
export type FinancialPage = { rows: FinancialRow[]; pagination: { currentPage: number; perPage: number; total: number; lastPage: number } };
export type FinancialTrace = { voucher: FinancialRow; components: FinancialRow[]; related: FinancialPage; items: FinancialPage; payments: FinancialPage; documents: FinancialPage; freight: FinancialPage };
export type FinancialOption = { kind: string; value: string; label: string };
export type FinancialReport = {
  version: number; timezone: string; generatedAt: string; dateFrom: string; dateTo: string;
  metrics: FinancialMetric[]; timeline: { period: string; sales: number; cash: number; previousSales: number | null }[];
  groups: { dimension: string; label: string; amount: number; count?: number | null; latestAt?: string | null }[];
  sales: FinancialPage; components: FinancialPage; cash: FinancialPage; receivables: FinancialPage; freight: FinancialPage; quality: FinancialPage; notes: string[];
};
export type ReportSection = 'sales' | 'components' | 'cash' | 'receivables' | 'freight' | 'quality';
export const ROW_FIELDS = `id code date customer status amount paid remaining voucherId voucherCode voucherType invoiceCode orderCode category method provider dueAt positiveAmount adjustments
  packageCode batchCode route partner service cnWarehouse vnWarehouse customerRateId partnerRateId weight batchEstimated currency
  confirmedCost contribution margin costStatus demo expected actual difference reason`;
const PAGE_FIELDS = `rows { ${ROW_FIELDS} } pagination { currentPage perPage total lastPage }`;
const normalize = (input: RevenueReportInput) => ({ ...input,
  // The existing Lighthouse DateTime scalar requires a timezone-free string.
  // Backend interprets Y-m-d as a business calendar selection before converting to UTC.
  dateFrom: `${input.dateFrom.slice(0, 10)} 00:00:00`, dateTo: `${input.dateTo.slice(0, 10)} 23:59:59`,
});
async function request<T>(query: string, variables: Record<string, unknown>, signal?: AbortSignal) {
  syncGraphqlAuthToken();
  try {
    return await client.request<T>({ document: query, variables, requestHeaders: getGraphqlAuthHeaders(), signal });
  } catch (error) {
    if (signal?.aborted) throw error;
    const response = (error as {response?: {errors?: {message?: string}[]}})?.response;
    const messages = response?.errors?.map(e => e.message).filter(Boolean);
    throw new Error(messages?.length ? messages.join(' · ') : 'Không tải được dữ liệu tài chính. Vui lòng kiểm tra kết nối và thử lại.');
  }
}
export async function fetchFinancialReport(input: RevenueReportInput, signal?: AbortSignal) {
  const result = await request<{ revenueFinancialReport: FinancialReport }>(`query FinancialReport($input: RevenueReportInput!) {
    revenueFinancialReport(input: $input) { version timezone generatedAt dateFrom dateTo
      metrics { key label value previous changePercent } timeline { period sales cash previousSales }
      groups { dimension label amount count latestAt } sales { ${PAGE_FIELDS} } components { ${PAGE_FIELDS} } cash { ${PAGE_FIELDS} }
      receivables { ${PAGE_FIELDS} } freight { ${PAGE_FIELDS} } quality { ${PAGE_FIELDS} } notes }
  }`, { input: normalize(input) }, signal);
  return result.revenueFinancialReport;
}
export async function fetchFinancialTrace(input: RevenueReportInput, voucherId: string, signal?: AbortSignal) {
  const result = await request<{ revenueFinancialTrace: FinancialTrace }>(`query Trace($input: RevenueReportInput!, $voucherId: ID!) {
    revenueFinancialTrace(input: $input, voucherId: $voucherId) { voucher { ${ROW_FIELDS} } components { ${ROW_FIELDS} } related { ${PAGE_FIELDS} } items { ${PAGE_FIELDS} } payments { ${PAGE_FIELDS} } documents { ${PAGE_FIELDS} } freight { ${PAGE_FIELDS} } }
  }`, { input: normalize(input), voucherId }, signal);
  return result.revenueFinancialTrace;
}
export async function fetchFinancialOptions() {
  return (await request<{ revenueFinancialOptions: FinancialOption[] }>(`query { revenueFinancialOptions { kind value label } }`, {})).revenueFinancialOptions;
}

export async function fetchFinancialSection(input: RevenueReportInput, section: ReportSection, signal?: AbortSignal) {
  const result = await request<{revenueFinancialReport: Partial<Record<ReportSection, FinancialPage>>}>(`query FinancialSection($input: RevenueReportInput!) {
    revenueFinancialReport(input:$input) { ${section} { ${PAGE_FIELDS} } }
  }`, {input:normalize(input)}, signal);
  return result.revenueFinancialReport[section]!;
}

export async function fetchAllFinancialRows(input: RevenueReportInput, onProgress: (page: number) => void, signal?: AbortSignal) {
  const first = await fetchFinancialReport({ ...input, detailPage: 1, detailPageSize: 200, detailSortField: 'date', detailSortDirection: 'asc' }, signal);
  const sections: ReportSection[] = ['sales', 'components', 'cash', 'receivables', 'freight', 'quality'];
  const totals = sections.map(s => first[s].pagination.total);
  const fingerprint = (r: FinancialReport) => JSON.stringify({metrics:r.metrics.map(m=>[m.key,m.value,m.previous]).sort(),groups:r.groups.map(g=>[g.dimension,g.label,g.amount]).sort()});
  const originalFingerprint = fingerprint(first);
  if (totals.reduce((a, b) => a + b, 0) > 50000) throw new Error('Báo cáo vượt 50.000 dòng. Hãy chia kỳ hoặc thu hẹp bộ lọc để xuất đầy đủ.');
  const last = Math.max(...sections.map(s => first[s].pagination.lastPage));
  for (let page = 2; page <= last; page++) {
    signal?.throwIfAborted(); onProgress(page);
    const next = await fetchFinancialReport({ ...input, detailPage: page, detailPageSize: 200, detailSortField: 'date', detailSortDirection: 'asc' }, signal);
    if (fingerprint(next) !== originalFingerprint) throw new Error('Số tổng tài chính thay đổi trong lúc xuất. Vui lòng xuất lại.');
    sections.forEach((s, i) => {
      if (next[s].pagination.total !== totals[i]) throw new Error('Dữ liệu thay đổi trong lúc xuất. Vui lòng xuất lại để bảo đảm đủ dòng.');
      if (page <= first[s].pagination.lastPage) first[s].rows.push(...next[s].rows);
    });
  }
  sections.forEach((s, i) => {
    if (first[s].rows.length !== totals[i] || new Set(first[s].rows.map(r => r.id)).size !== totals[i]) throw new Error('Số dòng xuất không khớp. Vui lòng xuất lại.');
  });
  return first;
}
