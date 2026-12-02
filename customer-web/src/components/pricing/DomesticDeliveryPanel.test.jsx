import { afterEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import DomesticDeliveryPanel from "./DomesticDeliveryPanel.jsx";
import { getDomesticLocations, getDomesticServices, quoteDomesticDelivery } from "../../api/publicPricing.js";
vi.mock("../../api/publicPricing.js",async(original)=>({...await original(),getDomesticLocations:vi.fn(),getDomesticServices:vi.fn(),quoteDomesticDelivery:vi.fn()}));
afterEach(()=>{cleanup();vi.clearAllMocks();});
const options={ready:true,source:"GHN Staging · kiểm thử",warehouses:[{id:1,name:"Kho QA"}],saved_addresses:[]};
const onChange=vi.fn();
it("hiện form cho khách vãng lai và khóa hỏi phí nếu chưa có GHN production",()=>{
  render(<DomesticDeliveryPanel options={{...options,ready:false,reason:"Chưa có GHN production"}} method="delivery" onMethodChange={vi.fn()} onInputChange={onChange}/>);
  expect(screen.getByLabelText("Địa chỉ nhận chi tiết")).toBeInTheDocument();
  expect(screen.getByLabelText("Tỉnh / thành nhận")).toBeDisabled();
  expect(screen.getByRole("button",{name:"Tính phí giao nội địa"})).toBeDisabled();
  expect(screen.getByText("Chưa có GHN production")).toBeInTheDocument();
  expect(quoteDomesticDelivery).not.toHaveBeenCalled();
  expect(getDomesticLocations).not.toHaveBeenCalled();
});
function prepare(){
  getDomesticLocations.mockImplementation(async(kind)=>({rows:kind==="provinces"?[{province_id:201,name:"Hà Nội"}]:kind==="districts"?[{district_id:1488,name:"Hai Bà Trưng"}]:[{ward_code:"1A0301",name:"Bạch Đằng"}]}));
  getDomesticServices.mockResolvedValue({rows:[{service_id:10,name:"Dịch vụ QA"}]});
}
it("không gửi đến GHN khi nhận tại kho và giải thích thiếu production",()=>{
  render(<DomesticDeliveryPanel options={{...options,ready:false,reason:"Chưa có báo giá GHN production"}} method="pickup" onMethodChange={vi.fn()} onInputChange={onChange}/>);
  expect(screen.getByText("Không phát sinh chặng giao tận nhà.")).toBeInTheDocument();
  expect(quoteDomesticDelivery).not.toHaveBeenCalled();
  expect(getDomesticLocations).not.toHaveBeenCalled();
});
it("gửi từng kiện qua backend, hiển thị nguồn GHN và bỏ giá cũ khi đổi địa chỉ",async()=>{
  prepare();
  quoteDomesticDelivery.mockResolvedValue({source:"GHN Staging · kiểm thử",carrier_fee_vnd:76100,customer_fee_vnd:null,service_name:"Dịch vụ QA",package_count:1,dimensions:{weight:10000},notice:"Báo giá tham khảo",calculated_at:"2026-12-02T10:00:00Z"});
  render(<DomesticDeliveryPanel options={options} method="delivery" onMethodChange={vi.fn()} onInputChange={onChange}/>);
  await screen.findByRole("option",{name:"Hà Nội"});
  fireEvent.change(screen.getByLabelText("Tỉnh / thành nhận"),{target:{value:"201"}});
  await screen.findByRole("option",{name:"Hai Bà Trưng"});
  fireEvent.change(screen.getByLabelText("Quận / huyện theo GHN"),{target:{value:"1488"}});
  await screen.findByRole("option",{name:"Bạch Đằng"});
  fireEvent.change(screen.getByLabelText("Phường / xã theo GHN"),{target:{value:"1A0301"}});
  fireEvent.change(screen.getByLabelText("Địa chỉ nhận chi tiết"),{target:{value:"Địa chỉ chỉ dùng QA"}});
  for(const [name,value] of [["Cân nặng (kg)","10"],["Dài (cm)","30"],["Rộng (cm)","25"],["Cao (cm)","20"]])fireEvent.change(screen.getByLabelText(`Kiện 1 ${name}`),{target:{value}});
  fireEvent.click(screen.getByRole("button",{name:"Tính phí giao nội địa"}));
  await screen.findByText("76.100 đ");
  expect(quoteDomesticDelivery).toHaveBeenCalledWith(expect.objectContaining({packages:[{weight_kg:"10",length:"30",width:"25",height:"20"}]}),expect.any(AbortSignal));
  fireEvent.change(screen.getByLabelText("Địa chỉ nhận chi tiết"),{target:{value:"Địa chỉ QA khác"}});
  expect(screen.queryByText("76.100 đ")).not.toBeInTheDocument();
});
it("thêm nhiều kiện và không tạo phí 0 khi API lỗi",async()=>{
  prepare();quoteDomesticDelivery.mockRejectedValue(new Error("GHN tạm thời không khả dụng"));
  render(<DomesticDeliveryPanel options={options} method="delivery" onMethodChange={vi.fn()} onInputChange={onChange}/>);
  fireEvent.click(screen.getByRole("button",{name:"Thêm kiện"}));
  expect(screen.getByLabelText("Kiện 2 Cân nặng (kg)")).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button",{name:"Tính phí giao nội địa"}));
  await screen.findByRole("alert");
  expect(screen.queryByText("0 đ")).not.toBeInTheDocument();
  await waitFor(()=>expect(onChange).toHaveBeenLastCalledWith(expect.objectContaining({packages:expect.arrayContaining([expect.any(Object),expect.any(Object)])})));
});
