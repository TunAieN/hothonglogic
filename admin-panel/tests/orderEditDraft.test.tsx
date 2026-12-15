import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { App, ConfigProvider } from 'antd';
import { OrderEditProducts } from '../src/pages/orders/components/OrderEditProducts';
import { mergeSkuRefresh } from '../src/pages/orders/orderProductSkuRefresh';
import { chooseSku, lineError, payload, productIdentity, sourcePrice, refreshSourceReferences, splitProductNote, withBusinessNote, type EditLine } from '../src/pages/orders/orderEditDraft';
const mocks = vi.hoisted(() => ({ extract: vi.fn(), refresh: vi.fn() }));
vi.mock('../src/pages/product-lookups/staffExtract', () => ({ staffExtract: mocks.extract, staffRefreshSku: mocks.refresh }));
const line = (id = '1'): EditLine => ({ id, key: id, product_name: `Product ${id}`, product_link: 'https://item.taobao.com/item.htm?id=123', product_image: 'https://example.test/image.jpg', price_cny: 1.99, quantity: 1, editor: {}, note: 'Keep note' });
beforeEach(() => { HTMLElement.prototype.scrollTo = vi.fn(); Object.defineProperty(window, 'matchMedia', { writable: true, value: vi.fn(() => ({ matches: false, addListener() { }, removeListener() { }, addEventListener() { }, removeEventListener() { } })) }); globalThis.ResizeObserver = class {
    observe() { }
    unobserve() { }
    disconnect() { }
}; mocks.extract.mockReset(); mocks.refresh.mockReset(); });
afterEach(cleanup);
const numericSkus = ['1','2','3'].map(id => ({sku_id:id,label:`Variant ${id}`,attributes:[{name:'Variant',value:`Variant ${id}`}],price_cny:id==='1'?1.71:null}));
const skuLine = ():EditLine => ({...line(),editor:{sku_id:'1',attributes:numericSkus[0].attributes,source:{has_variants:true,sku_extraction_complete:true,skus:numericSkus}}});
const freshSku = (id='2') => ({normalized_url:line().product_link,product_id:'123',selected_sku_id:id,skus:[{...numericSkus.find(s=>s.sku_id===id)!,price_cny:6.17}]});
test('exact SKU merge rejects wrong source and never substitutes the product-wide price',()=>{
 const selected=chooseSku(skuLine(),numericSkus[1]);
 const merged=mergeSkuRefresh(selected,freshSku(),[selected]);
 expect(merged.editor.reference_price).toBe(6.17);expect(merged.note).toBe(selected.note);expect(merged.editor.source?.skus?.[0]).toBe(numericSkus[0]);
 expect(()=>mergeSkuRefresh(selected,freshSku('3'),[selected])).toThrow(/khớp/);
 expect(()=>mergeSkuRefresh(selected,{...freshSku(),normalized_url:'https://item.taobao.com/item.htm?id=999'},[selected])).toThrow(/khớp/);
 expect(()=>mergeSkuRefresh(selected,{...freshSku(),price_cny:99,skus:[numericSkus[1]]},[selected])).toThrow(/Chưa lấy/);
});
test('SKU read fills exact price while retaining manual edits made during the read',async()=>{
 let resolve!:(value:unknown)=>void;mocks.refresh.mockImplementation(()=>new Promise(done=>{resolve=done;}));const change=show([skuLine()]);
 fireEvent.click(screen.getByRole('button',{name:'Sửa Product 1'}));const dialog=await screen.findByRole('dialog');
 fireEvent.click(within(dialog).getByRole('button',{name:'Variant 2',exact:true}));await waitFor(()=>expect(mocks.refresh).toHaveBeenCalledTimes(1));
 expect(within(dialog).getByRole('button',{name:/Lưu thay đổi/}).disabled).toBe(true);
 fireEvent.change(within(dialog).getByRole('spinbutton',{name:'Đơn giá xác nhận CNY'}),{target:{value:'7.50'}});
 fireEvent.change(within(dialog).getByRole('textbox',{name:'Ghi chú sản phẩm'}),{target:{value:'Manual note'}});
 await act(async()=>resolve(freshSku()));await within(dialog).findByText('Đã lấy giá đúng SKU 2.');
 fireEvent.click(within(dialog).getByRole('button',{name:/Lưu thay đổi/}));
 expect(change.mock.calls[0][0][0]).toMatchObject({price_cny:7.5,editor:{sku_id:'2',reference_price:6.17}});expect(change.mock.calls[0][0][0].note).toContain('Manual note');
});
test('rapid SKU changes serialize source reads and discard the superseded price',async()=>{
 const resolves:Array<(value:unknown)=>void>=[];mocks.refresh.mockImplementation(()=>new Promise(done=>resolves.push(done)));const change=show([skuLine()]);
 fireEvent.click(screen.getByRole('button',{name:'Sửa Product 1'}));const dialog=await screen.findByRole('dialog');
 fireEvent.click(within(dialog).getByRole('button',{name:'Variant 2',exact:true}));await waitFor(()=>expect(resolves).toHaveLength(1));
 fireEvent.click(within(dialog).getByRole('button',{name:'Variant 3',exact:true}));expect(resolves).toHaveLength(1);
 await act(async()=>resolves[0](freshSku('2')));await waitFor(()=>expect(resolves).toHaveLength(2));
 expect((within(dialog).getByRole('spinbutton',{name:'Đơn giá xác nhận CNY'})as HTMLInputElement).value).toBe('');
 await act(async()=>resolves[1](freshSku('3')));await within(dialog).findByText('Đã lấy giá đúng SKU 3.');
 fireEvent.click(within(dialog).getByRole('button',{name:/Lưu thay đổi/}));expect(change.mock.calls[0][0][0]).toMatchObject({price_cny:6.17,editor:{sku_id:'3'}});
});
test('business note editing preserves all legacy technical metadata and unchanged bytes', () => {
 const note='Phân loại: 香味: A\nSKU nguồn: a\nThuộc tính: Size: S\nGiá tham khảo - nguồn khai báo: unknown\nGiá từ trình duyệt chưa được nhân viên xác nhận.\n[VT-SHOP-SOURCE:signed]\nPack carefully';
 expect(splitProductNote(note).plain).toBe('Pack carefully'); expect(withBusinessNote(note,'Pack carefully')).toBe(note);
 const edited=withBusinessNote(note,'New staff note'); expect(splitProductNote(edited).plain).toBe('New staff note'); expect(splitProductNote(edited).metadata).toBe(splitProductNote(note).metadata);
});
const show = (lines = [line(), { ...line('2'), product_link: 'https://item.taobao.com/item.htm?id=456' }], disabled = false) => { const change = vi.fn(); render(<ConfigProvider theme={{ token: { motion: false } }}><App><OrderEditProducts lines={lines} disabled={disabled} busy={false} onChange={change}/></App></ConfigProvider>); return change; };
test('cancel edit leaves parent draft unchanged; apply changes only draft', async () => { const change = show(); fireEvent.click(screen.getByRole('button', { name: 'Sửa Product 1' })); let dialog = await screen.findByRole('dialog'); fireEvent.change(within(dialog).getByRole('textbox', { name: 'Tên sản phẩm' }), { target: { value: 'Edited' } }); fireEvent.click(within(dialog).getByRole('button', { name: 'Hủy' })); expect(change).not.toHaveBeenCalled(); await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull(), { timeout: 3000 }); fireEvent.click(screen.getByRole('button', { name: 'Sửa Product 1' })); dialog = await screen.findByRole('dialog'); expect((within(dialog).getByRole('textbox', { name: 'Tên sản phẩm' }) as HTMLInputElement).value).toBe('Product 1'); fireEvent.change(within(dialog).getByRole('textbox', { name: 'Tên sản phẩm' }), { target: { value: 'Applied' } }); fireEvent.click(within(dialog).getByRole('button', { name: /Lưu thay đổi/ })); expect(change.mock.calls[0][0][0].product_name).toBe('Applied'); });
test('delete requires confirmation and only removes selected draft row', async () => { const change = show(); fireEvent.click(screen.getByRole('button', { name: 'Xóa Product 1' })); const dialog = await screen.findByRole('dialog'); expect(change).not.toHaveBeenCalled(); fireEvent.click(within(dialog).getByRole('button', { name: /Xóa khỏi bản nháp/ })); expect(change.mock.calls[0][0].map((row: EditLine) => row.key)).toEqual(['2']); });
test('read-only and linked rows cannot mutate; final row cannot be deleted', () => { show([{ ...line(), linked: true }], true); expect(screen.getByRole('button', { name: /Bổ sung/ }).disabled).toBe(true); expect(screen.getByRole('button', { name: 'Sửa Product 1' }).disabled).toBe(true); expect(screen.getByRole('button', { name: 'Xóa Product 1' }).disabled).toBe(true); });
test('add rejects unknown price instead of converting it to zero', async () => { const change = show(); fireEvent.click(screen.getByRole('button', { name: /Bổ sung/ })); const dialog = await screen.findByRole('dialog'); fireEvent.change(within(dialog).getByRole('textbox', { name: 'Tên sản phẩm' }), { target: { value: 'New item' } }); fireEvent.click(within(dialog).getByRole('button', { name: /Thêm sản phẩm/ })); expect(await within(dialog).findByRole('alert')).toBeTruthy(); expect(change).not.toHaveBeenCalled(); });
test('changing offer URL clears previous SKU, images and price', async () => { show(); fireEvent.click(screen.getByRole('button', { name: 'Sửa Product 1' })); const dialog = await screen.findByRole('dialog'); fireEvent.change(within(dialog).getByRole('textbox', { name: 'Link sản phẩm' }), { target: { value: 'https://item.taobao.com/item.htm?id=999' } }); expect((within(dialog).getByRole('spinbutton', { name: 'Đơn giá xác nhận CNY' }) as HTMLInputElement).value).toBe(''); fireEvent.click(within(dialog).getByText('Thông tin nâng cao')); expect((within(dialog).getByRole('textbox', { name: 'URL ảnh sản phẩm' }) as HTMLInputElement).value).toBe(''); });
test('SKU selection uses exact source combination and unknown price stays unknown', () => { const source = { has_variants: true, sku_extraction_complete: true, skus: [{ sku_id: 'a', label: 'Wood', attributes: [{ name: 'Material', value: 'Wood' }, { name: 'Pack', value: '2' }], price_cny: 3, image: 'https://example.test/wood.jpg', stock: 2 }, { sku_id: 'b', label: 'Steel', attributes: [{ name: 'Material', value: 'Steel' }], price_cny: null }] }; const selected = chooseSku({ ...line(), editor: { source } }, source.skus[0]); expect(selected.editor.attributes).toHaveLength(2); expect(selected.product_image).toBe('https://example.test/wood.jpg'); expect(selected.price_cny).toBe(3); expect(lineError({ ...selected, quantity: 3 })).toMatch(/tồn kho/); expect(lineError(chooseSku({ ...line(), editor: { source } }, source.skus[1]))).toMatch(/đơn giá/); });
test('conditional tiers are not selected as public prices; known verified public tier applies', () => { const sku = { sku_id: 'a', label: 'A', attributes: [], price_cny: 4, quantity_price_tiers: [{ minimum_quantity: 2, price_cny: 1, eligibility: 'account' }, { minimum_quantity: 2, price_cny: 3, eligibility: 'public' }] }; expect(sourcePrice({}, sku, 2)).toBe(4); expect(sourcePrice({ quantity_price_policy: { verification_status: 'verified', quantity_basis: 'sku' } }, sku, 2)).toBe(3); });
test('only data fields enter mutation payload and tracking parameters do not change identity', () => { expect(productIdentity('https://item.taobao.com/item.htm?id=123&spm=test')).toBe(productIdentity(line().product_link)); const data = payload(line()); expect(data).not.toHaveProperty('key'); expect(data).not.toHaveProperty('linked'); expect(JSON.parse(data.editor_json!)).toEqual({}); expect(payload({ ...line(), linked: true }).editor_json).toBeUndefined(); });

test('SKU changes synchronize source link and variant note',()=>{
 const source={has_variants:true,sku_extraction_complete:true,skus:[{sku_id:'b',label:'B',attributes:[{name:'Material',value:'Steel'}],price_cny:2}]};
 const chosen=chooseSku({...line(),product_link:'https://item.taobao.com/item.htm?id=123&skuId=a',note:'SKU nguồn: a\nThuộc tính: Material: Wood',editor:{source}},source.skus[0]);
 expect(new URL(chosen.product_link!).searchParams.get('skuId')).toBe('b');expect(chosen.note).toContain('SKU nguồn: b');expect(chosen.note).not.toContain('Material: Wood');
});
test('verified offer tiers use the total quantity across source SKUs',()=>{
 const source={quantity_price_policy:{verification_status:'verified',quantity_basis:'offer'},price_cny:4,quantity_price_tiers:[{minimum_quantity:3,price_cny:3,eligibility:'public'}]};
 const result=refreshSourceReferences([{...line(),quantity:2,editor:{source}},{...line('2'),editor:{source}}]);
 expect(result.map(row=>row.editor.reference_price)).toEqual([3,3]);expect(result[0].price_cny).toBe(1.99);
});

test('source failure keeps modal draft and permits retry',async()=>{
 const change=show();mocks.extract.mockRejectedValue(new Error('Nguồn yêu cầu đăng nhập hoặc CAPTCHA'));
 fireEvent.click(screen.getByRole('button',{name:'Sửa Product 1'}));const dialog=await screen.findByRole('dialog');fireEvent.click(within(dialog).getByRole('button',{name:/Đồng bộ từ nguồn/}));
 expect(await within(dialog).findByText('Nguồn yêu cầu đăng nhập hoặc CAPTCHA')).toBeTruthy();expect(change).not.toHaveBeenCalled();expect((within(dialog).getByRole('textbox',{name:'Tên sản phẩm'}) as HTMLInputElement).value).toBe('Product 1');
});
test('closing modal discards a late extraction response',async()=>{
 let resolve!:(value:Record<string,unknown>)=>void;mocks.extract.mockImplementation(()=>new Promise(done=>{resolve=done;}));const change=show();
 fireEvent.click(screen.getByRole('button',{name:'Sửa Product 1'}));const dialog=await screen.findByRole('dialog');fireEvent.click(within(dialog).getByRole('button',{name:/Đồng bộ từ nguồn/}));fireEvent.click(within(dialog).getByRole('button',{name:'Close'}));
 await waitFor(()=>expect(screen.queryByRole('dialog')).toBeNull());await act(async()=>{resolve({normalized_url:line().product_link,title:'Late source'});});
 expect(screen.queryByText('Thay dữ liệu sản phẩm bằng kết quả nguồn?')).toBeNull();expect(change).not.toHaveBeenCalled();
});

test('grouped SKU choices disable unavailable combinations and reuse exact SKU/image selection', async () => {
 const attributes=(color:string,size:string)=>[{name:'Color',value:color},{name:'Size',value:size}];
 const skus=[{sku_id:'rs',label:'Red S',attributes:attributes('Red','S'),price_cny:2,image:'https://example.test/red.jpg'}, {sku_id:'rl',label:'Red L',attributes:attributes('Red','L'),price_cny:3,stock:0}, {sku_id:'bl',label:'Blue L',attributes:attributes('Blue','L'),price_cny:4,image:'https://example.test/blue.jpg'}];
 const change=show([{...line(),editor:{source:{has_variants:true,sku_extraction_complete:true,skus},sku_id:'rs',attributes:skus[0].attributes}}]);
 fireEvent.click(screen.getByRole('button',{name:'Sửa Product 1'}));const dialog=await screen.findByRole('dialog');
 expect(within(dialog).getByRole('button',{name:'Blue',exact:true}).disabled).toBe(true);
 expect(within(dialog).getByRole('button',{name:'L',exact:true}).disabled).toBe(true);
 fireEvent.click(within(dialog).getByRole('button',{name:'S',exact:true}));
 expect(within(dialog).getByRole('button',{name:/Lưu thay đổi/}).disabled).toBe(true);
 fireEvent.click(within(dialog).getByRole('button',{name:'Blue',exact:true}));fireEvent.click(within(dialog).getByRole('button',{name:'L',exact:true}));
 fireEvent.click(within(dialog).getByRole('button',{name:/Lưu thay đổi/}));
 expect(change.mock.calls[0][0][0]).toMatchObject({price_cny:4,product_image:'https://example.test/blue.jpg',editor:{sku_id:'bl'}});
});
test('gallery cover and clean business note save only to the parent draft',async()=>{
 const note='SKU nguồn: old\nThuộc tính: Material: Wood\nPack carefully';
 const change=show([{...line(),note,editor:{images:['https://example.test/second.jpg'],sku_id:'old'}}]);
 fireEvent.click(screen.getByRole('button',{name:'Sửa Product 1'}));const dialog=await screen.findByRole('dialog');
 expect((within(dialog).getByRole('textbox',{name:'Ghi chú sản phẩm'})as HTMLTextAreaElement).value).toBe('Pack carefully');
 fireEvent.click(within(dialog).getByRole('button',{name:'Ảnh sản phẩm 2'}));fireEvent.click(within(dialog).getByRole('button',{name:/Đặt làm ảnh đại diện/}));
 fireEvent.change(within(dialog).getByRole('textbox',{name:'Ghi chú sản phẩm'}),{target:{value:'Staff note'}});
 fireEvent.click(within(dialog).getByRole('button',{name:/Lưu thay đổi/}));
 expect(change.mock.calls[0][0][0]).toMatchObject({product_image:'https://example.test/second.jpg',note:'SKU nguồn: old\nThuộc tính: Material: Wood\nStaff note'});
});
test('same-SKU synchronization retains explicit confirmed price, business note and SKU',async()=>{
 const sku={sku_id:'a',label:'A',attributes:[{name:'Size',value:'S'}],price_cny:3};
 const change=show([{...line(),price_cny:7.5,note:'Keep staff note',editor:{sku_id:'a',attributes:sku.attributes}}]);
 mocks.extract.mockResolvedValue({normalized_url:line().product_link,title:'Fresh actual product',extraction_status:'success',product_id:'123',has_variants:true,sku_extraction_complete:true,skus:[sku],images:['https://example.test/fresh.jpg']});
 fireEvent.click(screen.getByRole('button',{name:'Sửa Product 1'}));const dialog=await screen.findByRole('dialog');fireEvent.click(within(dialog).getByRole('button',{name:/Đồng bộ từ nguồn/}));
 fireEvent.click(await screen.findByRole('button',{name:'Áp dụng dữ liệu',exact:true}));
 await within(dialog).findByText('Đã đồng bộ dữ liệu nguồn vào bản nháp.');
 expect((within(dialog).getByRole('spinbutton',{name:'Đơn giá xác nhận CNY'})as HTMLInputElement).value).toBe('7.50');
 fireEvent.click(within(dialog).getByRole('button',{name:/Lưu thay đổi/}));expect(change.mock.calls[0][0][0]).toMatchObject({price_cny:7.5,note:'Keep staff note',editor:{sku_id:'a',reference_price:3}});
});
