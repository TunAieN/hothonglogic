import {afterEach,it,expect,vi} from 'vitest';
import {render,screen,fireEvent,cleanup,waitFor} from '@testing-library/react';
import {useState} from 'react';
import JourneyAddressFields from './JourneyAddressFields.jsx';
import {getDomesticLocations} from '../../api/publicPricing.js';
vi.mock('../../api/publicPricing.js',()=>({getDomesticLocations:vi.fn()}));
afterEach(()=>{cleanup();vi.clearAllMocks();});
it('tìm tỉnh/phường từ backend hệ mới, đổi tỉnh xóa phường cũ, không có form/nút tính thứ hai',async()=>{
  getDomesticLocations.mockImplementation(async(kind,parent)=>({rows:kind==='provinces-v2'?[{id:1,name:'Hà Nội'},{id:2,name:'Hồ Chí Minh'}]:[{id:String(parent)==='1'?11:22,name:String(parent)==='1'?'Phường Hai Bà Trưng':'Phường Sài Gòn'}]}));
  function Host(){const [value,setValue]=useState({province_id:'',to_ward_id_v2:'',address_line:''});return <JourneyAddressFields options={{ready:true,source:'GHN Staging',saved_addresses:[]}} value={value} onChange={setValue}/>;}
  render(<Host/>);
  await waitFor(()=>expect(getDomesticLocations).toHaveBeenCalledWith('provinces-v2',null,expect.any(AbortSignal)));
  fireEvent.focus(screen.getByRole('combobox',{name:'Tỉnh/Thành phố'}));
  fireEvent.change(screen.getByRole('combobox',{name:'Tỉnh/Thành phố'}),{target:{value:'ha noi'}});
  fireEvent.click(await screen.findByRole('option',{name:'Hà Nội'}));
  await waitFor(()=>expect(getDomesticLocations).toHaveBeenLastCalledWith('wards-v2','1',expect.any(AbortSignal)));
  fireEvent.focus(screen.getByRole('combobox',{name:'Phường/Xã'}));
  fireEvent.click(await screen.findByRole('option',{name:'Phường Hai Bà Trưng'}));
  expect(screen.getByRole('combobox',{name:'Phường/Xã'})).toHaveValue('Phường Hai Bà Trưng');
  fireEvent.focus(screen.getByRole('combobox',{name:'Tỉnh/Thành phố'}));fireEvent.click(screen.getByRole('option',{name:'Hồ Chí Minh'}));
  expect(screen.getByRole('combobox',{name:'Phường/Xã'})).toHaveValue('');
  expect(document.querySelectorAll('form')).toHaveLength(0);
});
