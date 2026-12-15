import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { FinancialReport, RevenueReportInput } from '../src/pages/revenue-report/api';
import { createXlsx, reportWorkbook } from '../src/pages/revenue-report/xlsx';

const mockRequest = vi.hoisted(() => vi.fn());
vi.mock('../src/providers/graphqlClient', () => ({ client: { request: mockRequest }, getGraphqlAuthHeaders: () => ({ Authorization: 'Bearer anonymous-test' }), syncGraphqlAuthToken: vi.fn() }));
import { fetchAllFinancialRows } from '../src/pages/revenue-report/api';
import { RevenueReportPage } from '../src/pages/revenue-report';
import { businessDate, fee, methodGroup } from '../src/pages/revenue-report/presentation';
import { MoneyTrend } from '../src/pages/revenue-report/ReportCharts';

const sections = ['sales','components','cash','receivables','freight','quality'] as const;
const input: RevenueReportInput = { dateFrom:'2026-11-01',dateTo:'2026-11-30',groupBy:'DAY',includeDemo:false };
function report(total=0,page=1,pageSize=200): FinancialReport {
  const rows=Array.from({length:Math.max(0,Math.min(pageSize,total-(page-1)*pageSize))},(_,i)=>({id:String((page-1)*pageSize+i+1),code:`Anonymous ${(page-1)*pageSize+i+1}`}));
  const data={rows,pagination:{currentPage:page,perPage:pageSize,total,lastPage:Math.max(1,Math.ceil(total/pageSize))}};
  return { version:2,timezone:'Asia/Bangkok',generatedAt:'2026-12-02T12:00:00Z',dateFrom:input.dateFrom,dateTo:input.dateTo,
    metrics:[{key:'confirmedCost',label:'Giá vốn phân bổ đã xác nhận',value:null,previous:null,changePercent:null},{key:'coverage',label:'Bao phủ giá vốn (%)',value:0,previous:null,changePercent:null},{key:'costPackages',label:'Số kiện',value:total,previous:null,changePercent:null},{key:'costCoveredPackages',label:'Đã có vốn',value:0,previous:null,changePercent:null}],
    timeline:[],groups:[],notes:['Công nợ hiện tại của tập phiếu'],sales:structuredClone(data),components:structuredClone(data),cash:structuredClone(data),receivables:structuredClone(data),freight:structuredClone(data),quality:structuredClone(data) };
}
function trace() {
  return {voucher:{id:'1',code:'PT-TEST',voucherType:'shipping',amount:700,positiveAmount:1000,adjustments:-300,actual:700,paid:200,remaining:500,status:'partial_paid'},
    components:[{id:'a',code:'weight_fee',amount:1000},{id:'b',code:'deposit_applied',amount:-300}],
    related:report().sales,items:report().sales,payments:report().sales,documents:report().sales,freight:report().freight};
}
beforeEach(() => {
  mockRequest.mockReset();
  mockRequest.mockImplementation(({document,variables}) => {
    if(document.includes('revenueFinancialOptions'))return Promise.resolve({revenueFinancialOptions:[]});
    if(document.includes('revenueFinancialTrace'))return Promise.resolve({revenueFinancialTrace:trace()});
    return Promise.resolve({revenueFinancialReport:report(0,variables.input.detailPage??1,variables.input.detailPageSize??10)});
  });
  Object.defineProperty(window,'matchMedia',{writable:true,value:vi.fn().mockImplementation(query=>({matches:false,media:query,addListener:vi.fn(),removeListener:vi.fn(),addEventListener:vi.fn(),removeEventListener:vi.fn(),dispatchEvent:vi.fn()}))});
  global.ResizeObserver=class {observe(){} unobserve(){} disconnect(){}};
});
afterEach(cleanup);

describe('Financial report export',()=>{
  it('removes XML-forbidden controls while preserving tabs, line breaks and Unicode text',()=>{
    const value='Việt'+String.fromCharCode(0,1,8)+' Trung\t\n\r'+String.fromCharCode(11,12,14,31)+'🚚';
    const text=new TextDecoder().decode(createXlsx([{name:'QA',rows:[[value,120000]]}]));
    const sheet=text.match(/<worksheet[\s\S]*?<\/worksheet>/)?.[0] || '';
    expect(sheet).toContain('Việt Trung\t\n\r🚚');
    for(const code of [0,1,8,11,12,14,31])expect(sheet).not.toContain(String.fromCharCode(code));
    expect(sheet).toContain('<v>120000</v>');
  });
  it('fetches every section beyond the old 100-row cap and preserves all unique IDs',async()=>{
    mockRequest.mockImplementation(({variables})=>Promise.resolve({revenueFinancialReport:report(205,variables.input.detailPage)}));
    const progress=vi.fn(); const result=await fetchAllFinancialRows(input,progress);
    for(const section of sections) expect(result[section].rows).toHaveLength(205);
    expect(mockRequest).toHaveBeenCalledTimes(2); expect(progress).toHaveBeenCalledWith(2);
    expect(mockRequest.mock.calls[0][0].variables.input.dateTo).toBe('2026-11-30 23:59:59');
    expect(mockRequest.mock.calls[0][0].requestHeaders.Authorization).toBe('Bearer anonymous-test');
  });
  it('rejects changing datasets instead of silently dropping records',async()=>{
    mockRequest.mockImplementation(({variables})=>Promise.resolve({revenueFinancialReport:report(variables.input.detailPage===1?205:206,variables.input.detailPage)}));
    await expect(fetchAllFinancialRows(input,vi.fn())).rejects.toThrow(/thay đổi/);
  });
  it('rejects oversized exports instead of clipping them',async()=>{
    mockRequest.mockResolvedValue({revenueFinancialReport:report(10001)});
    await expect(fetchAllFinancialRows(input,vi.fn())).rejects.toThrow('50.000');
  });
  it('rejects monetary changes even when row counts stay the same',async()=>{
    mockRequest.mockImplementation(({variables})=>{
      const r=report(205,variables.input.detailPage);
      r.metrics[0].value=variables.input.detailPage===1?1000:1100;
      return Promise.resolve({revenueFinancialReport:r});
    });
    await expect(fetchAllFinancialRows(input,vi.fn())).rejects.toThrow('Số tổng tài chính thay đổi');
  });
  it('writes an OOXML ZIP with numeric cells and safe inline strings',()=>{
    const bytes=createXlsx([{name:'Đối soát',rows:[['Mã','Tiền'],['=HYPERLINK("unsafe")',379928],['<>&',null]]}]);
    expect([...bytes.slice(0,4)]).toEqual([0x50,0x4b,0x03,0x04]);
    const text=new TextDecoder().decode(bytes);
    expect(text).toContain('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml');
    expect(text).toContain('<v>379928</v>'); expect(text).toContain('&lt;&gt;&amp;');
    expect(text).not.toContain('<f>'); expect(text).toContain('Chưa đủ dữ liệu');
    expect(new TextDecoder().decode(reportWorkbook(report(205),input))).toContain('Anonymous 200');
  });
});

describe('Report workspace',()=>{
  it('keeps advanced filters local until Apply and includes the purchase fee tab',async()=>{
    render(<RevenueReportPage/>);
    await screen.findByRole('tab',{name:'Chi tiết & đối soát'});
    expect(screen.getAllByRole('tab')).toHaveLength(5);
    expect(screen.getByRole('tab',{name:'Phí mua hộ'})).toBeTruthy();
    const calls=mockRequest.mock.calls.length;
    fireEvent.click(screen.getByRole('button',{name:/Bộ lọc nâng cao/}));
    fireEvent.click(screen.getByRole('switch',{name:'Bao gồm dữ liệu demo'}));
    expect(mockRequest).toHaveBeenCalledTimes(calls);
    fireEvent.click(screen.getByRole('button',{name:/Áp dụng/}));
    await waitFor(()=>expect(mockRequest.mock.calls.length).toBe(calls+1));
  });
  it('displays missing confirmed costs as unknown and never labels contribution net profit',async()=>{
    render(<RevenueReportPage/>);
    await screen.findByRole('tab',{name:'Giá vốn & hiệu quả'});
    fireEvent.click(screen.getByRole('tab',{name:'Giá vốn & hiệu quả'}));
    await screen.findAllByText('Chưa đủ dữ liệu');
    expect(screen.queryByText('Lợi nhuận ròng')).toBeNull();
    expect(screen.getAllByText('0%').length).toBeGreaterThan(0);
  });
  it('opens document provenance from voucher rows',async()=>{
    mockRequest.mockImplementation(({document})=>{
      if(document.includes('revenueFinancialOptions'))return Promise.resolve({revenueFinancialOptions:[]});
      if(document.includes('revenueFinancialTrace'))return Promise.resolve({revenueFinancialTrace:trace()});
      return Promise.resolve({revenueFinancialReport:report(1,1,10)});
    });
    render(<RevenueReportPage/>);
    fireEvent.click(await screen.findByRole('tab',{name:'Chi tiết & đối soát'}));
    fireEvent.click(await screen.findByRole('button',{name:'Xem phiếu Anonymous 1'}));
    await screen.findByText('PT-TEST');
    const dialog=screen.getByRole('dialog');
    expect(within(dialog).getByText('700 ₫')).toBeTruthy();
    expect(within(dialog).getByText('-300 ₫')).toBeTruthy();
    expect(within(dialog).queryByText('weight_fee')).toBeNull();
    await waitFor(()=>expect(mockRequest.mock.calls.some(c=>c[0].document.includes('revenueFinancialTrace'))).toBe(true));
  });
  it('shows four primary KPIs and opens business explanations without another request',async()=>{
    render(<RevenueReportPage/>);
    await screen.findAllByText('Tổng tiền theo phiếu phát sinh');
    expect(document.querySelectorAll('.bi-kpi')).toHaveLength(4);
    expect(screen.queryByText('Kho Trung Quốc')).toBeNull();
    expect(mockRequest.mock.calls.find(c=>c[0].variables?.input)?.[0].variables.input.groupBy).toBe('WEEK');
    const count=mockRequest.mock.calls.length;
    fireEvent.click(screen.getByRole('button',{name:/Cách tính các chỉ số/}));
    await screen.findByText('Ý nghĩa và cách tính');
    expect(mockRequest).toHaveBeenCalledTimes(count);
  });
  it('uses server search and pagination without reloading dashboard totals',async()=>{
    mockRequest.mockImplementation(({document,variables})=>{
      if(document.includes('revenueFinancialOptions'))return Promise.resolve({revenueFinancialOptions:[]});
      const r=report(variables.input.detailSearch?1:21,variables.input.detailPage??1,variables.input.detailPageSize??10);
      r.metrics=[];
      return Promise.resolve({revenueFinancialReport:r});
    });
    render(<RevenueReportPage/>);
    fireEvent.click(await screen.findByRole('tab',{name:'Chi tiết & đối soát'}));
    fireEvent.click(await screen.findByTitle('Next Page'));
    await screen.findByRole('button',{name:'Xem phiếu Anonymous 11'});
    const search=await screen.findByPlaceholderText('Tìm mã phiếu, khách hàng…');
    const count=mockRequest.mock.calls.length;
    fireEvent.change(search,{target:{value:'PT-SEARCH'}});
    expect(mockRequest).toHaveBeenCalledTimes(count);
    fireEvent.click(screen.getByRole('button',{name:'Tìm kiếm'}));
    await waitFor(()=>expect(mockRequest.mock.calls.some(c=>c[0].variables?.input?.detailSearch==='PT-SEARCH')).toBe(true));
    expect(mockRequest.mock.calls.filter(c=>c[0].document.includes('query FinancialReport('))).toHaveLength(1);
  });
  it('opens the actual missing-cost filter',async()=>{
    mockRequest.mockImplementation(({document,variables})=>document.includes('revenueFinancialOptions')?Promise.resolve({revenueFinancialOptions:[]}):Promise.resolve({revenueFinancialReport:report(1,variables.input.detailPage??1,variables.input.detailPageSize??10)}));
    render(<RevenueReportPage/>);
    fireEvent.click(await screen.findByRole('tab',{name:'Giá vốn & hiệu quả'}));
    fireEvent.click(await screen.findByRole('button',{name:/Xem các kiện chưa chốt giá vốn/}));
    await waitFor(()=>expect(mockRequest.mock.calls.some(c=>c[0].variables?.input?.freightMissingOnly===true)).toBe(true));
  });
});

describe('Business presentation',()=>{
  it('opens a money tooltip and switches chart grouping',async()=>{
    const r=report(); r.timeline=[{period:'2026-11-03',sales:1000,cash:200,previousSales:null}];
    const change=vi.fn(); render(<MoneyTrend report={r} input={input} onGroup={change}/>);
    fireEvent.focus(screen.getByLabelText(/03\/11: Phiếu phát sinh/));
    const tip=await screen.findByRole('tooltip');
    expect(within(tip).getByText('1.000 ₫')).toBeTruthy();
    expect(within(tip).getByText('200 ₫')).toBeTruthy();
    fireEvent.click(screen.getByText('Tuần'));
    expect(change).toHaveBeenCalledWith('WEEK');
  });
  it('translates receipt method codes into business labels',()=>{
    expect(methodGroup('bank_transfer / manual / deposit_received').title).toBe('Đặt cọc qua chuyển khoản · Xác nhận thủ công');
  });
  it('formats UTC timestamps in the business timezone exactly once',()=>{
    expect(businessDate('2026-11-20 06:00:00',true)).toContain('13:00');
  });
  it('keeps goods, deposit, internal credit and surcharges out of cross-border freight',()=>{
    const r=report(); r.groups=[{dimension:'fee',label:'weight_fee',amount:335000},{dimension:'fee',label:'shipping_fee',amount:20000},{dimension:'fee',label:'order_amount',amount:1000000},{dimension:'fee',label:'deposit',amount:500000},{dimension:'fee',label:'deposit_applied',amount:-300000},{dimension:'fee',label:'surcharge',amount:10000}];
    expect(fee(r,'weight_fee','shipping_fee')).toBe(355000);
  });
});
