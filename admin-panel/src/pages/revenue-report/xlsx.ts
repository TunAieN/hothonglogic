import type { FinancialReport, FinancialRow, RevenueReportInput } from './api';

type Cell = string | number | boolean | null | undefined;
type Sheet = { name: string; rows: Cell[][] };
const encoder = new TextEncoder();
const xml = (value: Cell) => Array.from(String(value ?? '')).filter(character => {
  const code = character.charCodeAt(0);
  return code > 31 || code === 9 || code === 10 || code === 13;
}).join('')
  .replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;');
const column = (n: number): string => n < 26 ? String.fromCharCode(65 + n) : column(Math.floor(n / 26) - 1) + column(n % 26);
const crc32 = (bytes: Uint8Array) => {
  let crc = 0xffffffff;
  for (const byte of bytes) {
    crc ^= byte;
    for (let i = 0; i < 8; i++) crc = (crc >>> 1) ^ (crc & 1 ? 0xedb88320 : 0);
  }
  return (crc ^ 0xffffffff) >>> 0;
};
const header = (size: number, values: [number, number, number][]) => {
  const bytes = new Uint8Array(size); const view = new DataView(bytes.buffer);
  values.forEach(([offset, value, length]) => length === 4 ? view.setUint32(offset, value, true) : view.setUint16(offset, value, true));
  return bytes;
};

/** Minimal OOXML ZIP writer using uncompressed entries; no HTML masquerading as Excel. */
export function createXlsx(sheets: Sheet[]): Uint8Array<ArrayBuffer> {
  const files: [string, string][] = [
    ['[Content_Types].xml', `<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>${sheets.map((_, i) => `<Override PartName="/xl/worksheets/sheet${i + 1}.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>`).join('')}</Types>`],
    ['_rels/.rels', `<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>`],
    ['xl/workbook.xml', `<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>${sheets.map((s, i) => `<sheet name="${xml(s.name)}" sheetId="${i + 1}" r:id="rId${i + 1}"/>`).join('')}</sheets></workbook>`],
    ['xl/_rels/workbook.xml.rels', `<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">${sheets.map((_, i) => `<Relationship Id="rId${i + 1}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet${i + 1}.xml"/>`).join('')}</Relationships>`],
  ];
  sheets.forEach((s, index) => files.push([`xl/worksheets/sheet${index + 1}.xml`, `<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetData>${s.rows.map((row, i) => `<row r="${i + 1}">${row.map((value, j) => {
    const ref = `${column(j)}${i + 1}`;
    return typeof value === 'number' && Number.isFinite(value) ? `<c r="${ref}"><v>${value}</v></c>` : `<c r="${ref}" t="inlineStr"><is><t xml:space="preserve">${xml(value ?? 'Chưa đủ dữ liệu')}</t></is></c>`;
  }).join('')}</row>`).join('')}</sheetData></worksheet>`]));
  const chunks: Uint8Array[] = []; const directory: Uint8Array[] = []; let offset = 0;
  files.forEach(([path, content]) => {
    const name = encoder.encode(path); const data = encoder.encode(content); const crc = crc32(data);
    const local = header(30, [[0,0x04034b50,4],[4,20,2],[6,0x800,2],[12,33,2],[14,crc,4],[18,data.length,4],[22,data.length,4],[26,name.length,2]]);
    chunks.push(local, name, data);
    directory.push(header(46, [[0,0x02014b50,4],[4,20,2],[6,20,2],[8,0x800,2],[14,33,2],[16,crc,4],[20,data.length,4],[24,data.length,4],[28,name.length,2],[42,offset,4]]), name);
    offset += local.length + name.length + data.length;
  });
  const directorySize = directory.reduce((n, a) => n + a.length, 0);
  chunks.push(...directory, header(22, [[0,0x06054b50,4],[8,files.length,2],[10,files.length,2],[12,directorySize,4],[16,offset,4]]));
  const result = new Uint8Array(chunks.reduce((n, a) => n + a.length, 0)); let cursor = 0;
  chunks.forEach(a => { result.set(a, cursor); cursor += a.length; });
  return result;
}

const fields: [keyof FinancialRow, string][] = [
  ['code','Mã chứng từ'],['voucherCode','Mã phiếu'],['invoiceCode','Mã hóa đơn'],['orderCode','Mã đơn có liên kết trực tiếp'],['date','Ngày UTC'],['customer','Khách hàng'],['category','Phân loại'],['status','Trạng thái thanh toán'],
  ['amount','Giá trị VND'],['paid','Đã thanh toán hiện tại VND'],['remaining','Còn thu hiện tại VND'],['method','Phương thức'],['provider','Nguồn'],['dueAt','Hạn thanh toán UTC'],
  ['packageCode','Mã kiện'],['batchCode','Mã lô'],['route','Tuyến'],['service','Dịch vụ snapshot'],['partner','Đối tác'],['cnWarehouse','Kho CN'],['vnWarehouse','Kho VN'],
  ['customerRateId','ID bảng cước khách'],['partnerRateId','ID bảng giá vốn'],['weight','Cân tính cước kg'],['batchEstimated','Dự kiến CẤP LÔ — không cộng theo kiện'],['currency','Tiền tệ dự kiến'],
  ['confirmedCost','Giá vốn phân bổ confirmed VND'],['contribution','Chênh lệch cước VND — chưa phải lãi thực nhận'],['margin','Biên %'],['costStatus','Tình trạng giá vốn'],['demo','Demo'],
  ['expected','Kỳ vọng VND'],['actual','Thực tế VND'],['difference','Lệch VND'],['reason','Lý do'],
];
export function reportWorkbook(report: FinancialReport, input: RevenueReportInput) {
  const sheet = (name: string, rows: FinancialRow[]): Sheet => ({ name, rows: [fields.map(f => f[1]), ...rows.map(row => fields.map(f => row[f[0]]))] });
  return createXlsx([
    { name: 'Thông tin và định nghĩa', rows: [['Báo cáo tài chính Việt Trung Order','Đơn vị VND trừ khi ghi rõ'], ['Từ ngày',report.dateFrom],['Đến ngày',report.dateTo],['Múi giờ',report.timezone],['Lúc xuất',report.generatedAt],
      ...Object.entries(input).map(([k,v]) => [k,String(v)]), ...report.notes.map(n => ['Định nghĩa',n])] },
    { name: 'KPI', rows: [['Chỉ tiêu','Giá trị','Kỳ trước','Thay đổi %'], ...report.metrics.map(m => [m.label,m.value,m.previous,m.changePercent])] },
    sheet('Doanh số',report.sales.rows), sheet('Cấu phần chứng từ',report.components.rows), sheet('Giao dịch nhận tiền',report.cash.rows), sheet('Công nợ hiện tại',report.receivables.rows),
    sheet('Giá vốn và chênh lệch',report.freight.rows), sheet('Cần đối soát',report.quality.rows),
    { name: 'Cấu phần và phân bổ', rows: [['Nhóm','Phân loại','Giá trị VND'], ...report.groups.map(g => [g.dimension,g.label,g.amount])] },
  ]);
}
