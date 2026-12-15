vi.mock('@refinedev/react-router',()=>({UnsavedChangesNotifier:()=>null}));
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { App, ConfigProvider } from 'antd';
import { OrderEdit } from '../src/pages/orders/edit';
const mocks = vi.hoisted(() => ({ warn:vi.fn(), context: vi.fn(), update: vi.fn(), refetch: vi.fn(), order: null as unknown }));
vi.mock('../src/pages/orders/orderEditApi', () => ({ fetchEditContext: mocks.context, orderEditError:(error:Error)=>error.message }));
vi.mock('@refinedev/core', () => ({ useWarnAboutChange:()=>({setWarnWhen:mocks.warn}), useGetIdentity: () => ({ data: { id: 'staff', name: 'QA staff' } }), useOne: () => ({ query: { data: { data: mocks.order }, refetch: mocks.refetch, isLoading: false, isError: false } }), useList: () => ({ result: { data: [] } }), useUpdate: () => ({ mutateAsync: mocks.update }) }));
vi.mock('react-router', () => ({ useParams: () => ({ id: 'qa-order' }), useNavigate: () => vi.fn() }));
vi.mock('../src/pages/product-lookups/staffExtract', () => ({ staffExtract: vi.fn() }));
vi.mock('../src/pages/orders/components/OrderEditProducts', () => ({ OrderEditProducts: ({lines, disabled, onChange}) => <div><button type='button' disabled={disabled} onClick={() => onChange(lines.map(row => ({...row, quantity: row.quantity + 1})))}>Bổ sung</button><span>{lines[0]?.quantity}</span></div> }));
const context = { revision: 'qa-revision', core: true, products: true, tracking: false, receiver_locked: false, rate: '4006', rate_locked: false, total_cny: '1.99', total_vnd: 7972, fee: { status: 'estimated', final_amount_vnd: 239 }, items: [{ id: 'line', linked: false }], history: [] };
beforeEach(() => { HTMLElement.prototype.scrollTo = vi.fn(); Object.defineProperty(window, 'matchMedia', { writable: true, value: vi.fn(() => ({ matches: false, addListener() { }, removeListener() { }, addEventListener() { }, removeEventListener() { } })) }); globalThis.ResizeObserver = class {
    observe() { }
    unobserve() { }
    disconnect() { }
}; mocks.context.mockReset().mockResolvedValue(context); mocks.refetch.mockReset().mockResolvedValue({}); mocks.update.mockReset(); mocks.order = { id: 'qa-order', order_code: 'QA', status: 'pending', created_at: '2026-12-12T01:00:00Z', customer_id: 'customer', customer: { id: 'customer', name: 'QA customer', phone: '0900000012', address: 'QA address' }, creator: { id: 'staff', name: 'QA staff' }, items: [{ id: 'line', product_name: 'QA product', quantity: 1, price_cny: 1.99 }], note: '[VT-CUSTOMER-REQUEST:00000000-0000-0000-0000-000000000000:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa]\nInternal note' }; });
afterEach(cleanup);
const show = () => render(<ConfigProvider theme={{ token: { motion: false } }}><App><OrderEdit /></App></ConfigProvider>);
async function ready() { await waitFor(() => expect(screen.getByRole('button', { name: /Bổ sung/ }).disabled).toBe(false)); }
test('loads authoritative context and keeps protected source marker out of editable note', async () => { show(); await ready(); expect((screen.getByRole('textbox', { name: 'Ghi chú nội bộ' }) as HTMLTextAreaElement).value).toBe('Internal note'); expect(await screen.findByText('239 đ')).toBeTruthy(); expect(screen.queryByText('Đang tính…')).toBeNull(); expect(mocks.update).not.toHaveBeenCalled(); });
test('API failure is explicit and retry restores capabilities', async () => { mocks.context.mockRejectedValueOnce(new Error('Backend unavailable')); show(); expect(await screen.findByText('Backend unavailable')).toBeTruthy(); expect(screen.getByRole('button', { name: /Bổ sung/ }).disabled).toBe(true); fireEvent.click(screen.getByRole('button', { name: 'Thử lại' })); await ready(); expect(mocks.context).toHaveBeenCalledTimes(2); });
test('failed save retains product draft; sends one atomic guarded update and preserves source marker', async () => { mocks.update.mockRejectedValue(new Error('409 Changed on server')); show(); await ready(); fireEvent.click(screen.getByRole('button', { name: 'Bổ sung' })); const save = screen.getByRole('button', { name: /Cập nhật đơn hàng/ }); fireEvent.click(save); fireEvent.click(save); await screen.findByText('409 Changed on server'); expect(mocks.update).toHaveBeenCalledTimes(1); const request = mocks.update.mock.calls[0][0]; expect(request.values.expected_revision).toBe('qa-revision'); expect(request.values.items[0].id).toBe('line'); expect(request.values.items[0].quantity).toBe(2); expect(request.values).not.toHaveProperty('status'); expect(request.values.note.startsWith('[VT-CUSTOMER-REQUEST:')).toBe(true); expect(screen.getAllByText('3,98 CNY').length).toBeGreaterThan(0); expect(save.disabled).toBe(false); });

vi.mock('../src/pages/orders/components/ShippingInfoSection',async()=>{const {Form}=await import('antd');return {ShippingInfoSection:({disabled})=>{const form=Form.useFormInstance();return <Form.List name="shippingEntries">{()=> <button type="button" disabled={disabled} onClick={()=>form.setFieldValue('shippingEntries',[{packageId:'tracking',trackingCode:'TRACK-QA',parcelValue:0,shippingCompany:'vn-express',packageNote:'QA',selectedItems:[]}])}>Chỉnh tracking</button>}</Form.List>;}};});
test('tracking-only edit observes modal form changes without replacing allocations or products',async()=>{
 mocks.order={...mocks.order,status:'awaiting_tracking'};mocks.context.mockResolvedValue({...context,core:false,products:false,tracking:true});mocks.update.mockResolvedValue({data:mocks.order});show();
 await waitFor(()=>expect(screen.getByText('4.006 đ')).toBeTruthy());
 await waitFor(()=>expect(screen.getByRole('button',{name:'Chỉnh tracking'}).disabled).toBe(false));fireEvent.click(screen.getByRole('button',{name:'Chỉnh tracking'}));const save=screen.getByRole('button',{name:/Cập nhật đơn hàng/});await waitFor(()=>expect(save.disabled).toBe(false));fireEvent.click(save);
 await waitFor(()=>expect(mocks.update).toHaveBeenCalledTimes(1));const input=mocks.update.mock.calls[0][0].values;
 expect(input.packages[0].tracking_number).toBe('TRACK-QA');expect(input.packages[0]).not.toHaveProperty('tracking_items');expect(input).not.toHaveProperty('items');expect(input).not.toHaveProperty('note');
});
