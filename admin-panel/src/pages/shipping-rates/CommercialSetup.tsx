import { useEffect, useState } from 'react';
import { Alert, Button, Descriptions, Drawer, Input, InputNumber, Select, Space, Table, Tag, Typography } from 'antd';
import { workspaceRequest } from './workspace-api';
import type { CommercialReadiness } from './workspace-api';
import { CommercialCatalogue } from './CommercialCatalogue';

export function CommercialSetup({ onClose, onSaved }: {onClose:()=>void;onSaved:()=>Promise<void>}) {
  const [data,setData]=useState<CommercialReadiness>();
  const [error,setError]=useState('');
  const [warehouse,setWarehouse]=useState<number>();
  const [shop,setShop]=useState<number>();
  const [district,setDistrict]=useState<number>();
  const [ward,setWard]=useState('');
  useEffect(()=>{let active=true;workspaceRequest<CommercialReadiness>('commercial-readiness').then(r=>{if(active)setData(r);}).catch(e=>{if(active)setError(e.message);});return()=>{active=false;};},[]);
  const proposal={purpose:'Đề xuất cần duyệt, chưa áp dụng',purchase_fee:'manual_confirmation',domestic_customer_fee:'manual_confirmation_on_delivery_voucher',
    warehouse_pickups:warehouse && shop && district && ward ? {[warehouse]:{shop_id:shop,district_id:district,ward_code:ward}} : {},
    production_activation:false};
  return <Drawer open size={780} title="Cấu hình thương mại · Kiểm tra trước kích hoạt" onClose={onClose}>
    <Alert type="info" showIcon title="Chỉ đọc và soạn đề xuất" description="Màn hình này không ghi giá, không đổi GHN/môi trường và không tạo phiếu. Phí mua hộ xác nhận theo đơn; phí giao nội địa xác nhận trên phiếu giao theo lựa chọn đã duyệt." />
    {error && <Alert type="error" title={error}/>}
    {!data && !error && <p>Đang đọc cấu hình…</p>}
    {data && <>
      <Typography.Title level={4}>Giá có thể hiển thị cho khách vãng lai</Typography.Title>
      <Alert type={data.public_options.length?'success':'warning'} showIcon title={`${data.public_options.length} lựa chọn thương mại hiện tại`} description="Dùng bộ lọc Customer Web; chỉ tính service/tuyến/đối tác không DEMO và biểu phí có hiệu lực. Nhóm VIP được xét riêng khi khách đăng nhập."/>
      {!!data.unpriced_options?.length && <p>{data.unpriced_options.length} phương án có danh mục thật nhưng chưa có biểu phí khả dụng; cần tạo hoặc kiểm tra hiệu lực/phạm vi biểu phí.</p>}
      <Typography.Title level={5}>Danh mục đang có</Typography.Title>
      <Table size="small" pagination={false} rowKey="id" dataSource={data.catalogues.services} columns={[{title:'Dịch vụ',dataIndex:'name'},{title:'Mã',dataIndex:'code'},{title:'Nguồn',render:(_,r)=><Tag color={r.is_demo?'orange':'green'}>{r.is_demo?'DEMO · không công khai':'Thương mại'}</Tag>}]}/>
      <Table style={{marginTop:12}} size="small" pagination={false} rowKey="id" dataSource={data.catalogues.routes} columns={[{title:'Tuyến',dataIndex:'name'},{title:'Kho CN → VN',render:(_,r)=>`${r.cn_warehouse_id} → ${r.vn_warehouse_id}`},{title:'Nguồn',render:(_,r)=><Tag color={r.is_demo?'orange':'green'}>{r.is_demo?'DEMO':'Thương mại'}</Tag>}]}/>
      <p>{data.catalogues.offerings.filter(o=>o.commercial).length} offering thương mại đang hoạt động (dịch vụ + tuyến + đối tác + hai kho hợp lệ).</p>
      <Alert type="warning" showIcon title="Không chuyển DEMO thành thương mại" description="Giữ ID 851/852 và ID 1. Nếu chỉ có danh mục DEMO, dùng phần Soạn danh mục thương mại thật bên dưới để xem trước và duyệt service Tiêu chuẩn/Nhanh, tuyến, kho và offering thật."/>
      <CommercialCatalogue data={data} onSaved={async()=>{setData(await workspaceRequest<CommercialReadiness>('commercial-readiness'));await onSaved();}}/>
      <Typography.Title level={4}>Biểu phí khách hàng</Typography.Title>
      <p>Ngay tại Bảng giá cước → Giá bán khách hàng → Tạo bảng giá. Chọn service/tuyến thật, kho nhận khớp tuyến, nhóm khách (để trống cho khách vãng lai), bậc cân, đơn giá, cách tính, ngày hiệu lực và trạng thái Chưa áp dụng.</p>
      <p>Dùng “Xem trước bản chưa lưu” trong form để kiểm tra mua hộ/ký gửi và nhận tại kho/giao tận nhà. Bản xem trước dùng cùng engine với Customer Web. Lưu hoặc kích hoạt là thao tác ghi riêng, chỉ thực hiện sau khi duyệt.</p>
      <Typography.Title level={4}>Quy tắc thu phí hiện tại</Typography.Title>
      <Descriptions column={1} items={[
        {key:'purchase',label:'Phí mua hộ',children:data.purchase_fee.notice},
        {key:'domestic',label:'Phí giao nội địa',children:'Chờ nhân viên xác nhận trên phiếu giao. Giá GHN là tham khảo; không tự cộng vào khoản thu khách.'},
        {key:'engine',label:'Đối chiếu phiếu',children:data.accounting},
        {key:'ghn',label:'Nguồn GHN hiện tại',children:data.domestic.source},
        {key:'policy',label:'Cấu hình engine nội địa',children:data.domestic.customer_fee_policy},
      ]}/>
      {data.domestic.reason && <Alert type="warning" showIcon title={data.domestic.reason}/>}
      <p>{data.domestic.address_notice}</p>
      <Typography.Title level={4}>Mapping kho GHN · Bản đề xuất chưa áp dụng</Typography.Title>
      <Table rowKey="id" size="small" pagination={false} dataSource={data.warehouses} columns={[{title:'Kho',dataIndex:'name'},{title:'Địa chỉ thực tế',dataIndex:'address'},{title:'Mapping',render:(_,r)=>r.pickup_mapping_configured?'Đã có cấu hình; cần đối chiếu shop':'Chưa cấu hình'}]}/>
      <p>Chỉ nhập ShopId production thuộc tài khoản GHN và mã địa chỉ GHN trùng đúng kho. Không nhập token tại đây. Adapter hiện tại kiểm tra thêm shop thực và địa chỉ khi báo giá.</p>
      <Space wrap style={{marginBottom:12}}>
        <Select aria-label="Kho mapping đề xuất" placeholder="Kho thực tế" style={{width:200}} value={warehouse} onChange={setWarehouse} options={data.warehouses.map(w=>({value:w.id,label:w.name}))}/>
        <InputNumber aria-label="ShopId production đề xuất" placeholder="ShopId production" min={1} precision={0} value={shop} onChange={v=>setShop(v??undefined)}/>
        <InputNumber aria-label="DistrictId GHN đề xuất" placeholder="DistrictId GHN" min={1} precision={0} value={district} onChange={v=>setDistrict(v??undefined)}/>
        <Input aria-label="WardCode GHN đề xuất" placeholder="WardCode GHN" value={ward} onChange={e=>setWard(e.target.value)} style={{width:170}}/>
      </Space>
      <Input.TextArea aria-label="Đề xuất cấu hình chưa áp dụng" readOnly autoSize={{minRows:8}} value={JSON.stringify(proposal,null,2)}/>
      <Typography.Title level={4}>Thứ tự kích hoạt sau khi duyệt riêng</Typography.Title>
      <ol><li>Duyệt danh mục thật và biểu phí, giữ các bản DEMO/lịch sử.</li><li>Lưu biểu phí mới ở trạng thái Chưa áp dụng; kiểm tra phạm vi và ngày hiệu lực không chồng lấn.</li><li>Kiểm tra bản xem trước và tính cước thử. Duyệt riêng việc chuyển trạng thái Đang áp dụng.</li><li>Duyệt GHN production và mapping kho; giữ chính sách carrier_reference (không bật pass_through theo chính sách đã chọn).</li><li>Tải lại localhost:5173/bang-gia; so tuyến, bậc giá và tiền với backend cho khách vãng lai/nhóm riêng. Nếu sai, ngừng bản mới chưa dùng; bản đã dùng phải tạo phiên bản tương lai.</li></ol>
    </>}
    <Button onClick={onClose}>Đóng</Button>
  </Drawer>;
}
