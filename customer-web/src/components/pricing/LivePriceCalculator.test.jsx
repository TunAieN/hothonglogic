import { fireEvent, render, screen, waitFor, cleanup } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import LivePriceCalculator from "./LivePriceCalculator.jsx";
import { estimatePublicPricing, getDomesticLocations } from "../../api/publicPricing.js";
vi.mock("../../api/publicPricing.js", async (original) => ({ ...await original(), estimatePublicPricing: vi.fn(),getDomesticLocations:vi.fn() }));
afterEach(() => { cleanup(); vi.clearAllMocks(); });
const catalogue = { fetched_at: "2026-12-02", options: [{ key:"1:2",service_id:1,route_id:2,warehouse_id:3,service_name:"Tiêu chuẩn",route_name:"Tuyến QA",destination:"Kho QA" }], additional_services:[{ id:"inspection",name:"Kiểm hàng" }] };
const result = { status:"partial",lines:[{code:"freight",label:"Vận chuyển Trung Quốc – Việt Nam",amount_vnd:335000}],known_total_vnd:335000,total_vnd:null,actual_weight:"10.000",volumetric_weight:"0.000",chargeable_weight:"10.000",missing:["Phí thực tế cần báo giá"],calculated_at:"2026-12-02T10:00:00Z",notice:"Tham khảo" };
describe("calculator dùng backend", () => {
  it("tài khoản dùng địa chỉ mặc định của backend, sao chép báo giá và đổi địa chỉ sẽ tính lại", async () => {
    getDomesticLocations.mockResolvedValue({rows:[]});
    const writeText=vi.fn().mockResolvedValue();
    Object.defineProperty(navigator,"clipboard",{value:{writeText},configurable:true});
    estimatePublicPricing.mockResolvedValue({...result,shipping_total_vnd:411100,domestic:{carrier_fee_vnd:76100,source:"GHN Staging",destination_label:"Địa chỉ QA"}});
    render(<LivePriceCalculator account catalogue={{...catalogue,domestic:{ready:true,warehouses:[{id:3,name:"Kho QA"}],saved_addresses:[{id:11,label:"Nhà QA",is_default:true,quote_compatible:true,address_line:"Địa chỉ QA"},{id:12,label:"Cơ quan QA",quote_compatible:true,address_line:"Địa chỉ QA khác"}]}}} selection="1:2" onSelection={()=>{}}/>);
    fireEvent.click(screen.getByLabelText("Ký gửi"));
    fireEvent.change(screen.getByLabelText("Trọng lượng dự kiến (kg)"),{target:{value:"10"}});
    fireEvent.change(screen.getByLabelText("Nhận hàng tại Việt Nam"),{target:{value:"delivery"}});
    expect(screen.getByLabelText("Địa chỉ đã lưu")).toHaveValue("11");
    fireEvent.click(screen.getByRole("button",{name:"Tính chi phí vận chuyển"}));
    await screen.findByRole("button",{name:"Sao chép tóm tắt báo giá"});
    expect(estimatePublicPricing).toHaveBeenLastCalledWith(expect.objectContaining({domestic:expect.objectContaining({saved_address_id:11,is_new_to_address:false})}),expect.any(AbortSignal));
    fireEvent.click(screen.getByRole("button",{name:"Sao chép tóm tắt báo giá"}));
    await screen.findByText("Đã sao chép tóm tắt báo giá.");
    expect(writeText).toHaveBeenCalledWith(expect.stringContaining("GHN Staging"));
    fireEvent.change(screen.getByLabelText("Địa chỉ đã lưu"),{target:{value:"12"}});
    await waitFor(()=>expect(estimatePublicPricing).toHaveBeenLastCalledWith(expect.objectContaining({domestic:expect.objectContaining({saved_address_id:12})}),expect.any(AbortSignal)));
    expect(screen.getByRole("button",{name:"Tính lại"})).toBeInTheDocument();
    expect(screen.getByRole("link",{name:"Khai báo ký gửi"})).toHaveAttribute("href","/tai-khoan/ky-gui/tao-moi");
    expect(document.querySelectorAll("form")).toHaveLength(1);
  });

  it("một form và một lần submit gửi chung cân, kiện và địa chỉ mới cho cả hành trình",async()=>{
    getDomesticLocations.mockImplementation(async(kind)=>({rows:kind==='provinces-v2'?[{id:1000000,name:'Hà Nội'}]:[{id:1003442,name:'Phường Hai Bà Trưng'}]}));
    estimatePublicPricing.mockResolvedValue({...result,shipping_total_vnd:411100,domestic:{carrier_fee_vnd:76100,source:'GHN Staging',staging:true}});
    render(<LivePriceCalculator catalogue={{...catalogue,domestic:{ready:true,source:'GHN Staging',warehouses:[{id:3,name:'Kho Việt Nam'}],saved_addresses:[]}}} selection="1:2" onSelection={()=>{}}/>);
    fireEvent.click(screen.getByLabelText('Ký gửi'));
    fireEvent.change(screen.getByLabelText('Trọng lượng dự kiến (kg)'),{target:{value:'10'}});
    fireEvent.change(screen.getByLabelText('Nhận hàng tại Việt Nam'),{target:{value:'delivery'}});
    await waitFor(()=>expect(getDomesticLocations).toHaveBeenCalled());
    fireEvent.focus(screen.getByRole('combobox',{name:'Tỉnh/Thành phố'}));fireEvent.click(await screen.findByRole('option',{name:'Hà Nội'}));
    fireEvent.focus(screen.getByRole('combobox',{name:'Phường/Xã'}));fireEvent.click(await screen.findByRole('option',{name:'Phường Hai Bà Trưng'}));
    fireEvent.change(screen.getByLabelText('Địa chỉ chi tiết'),{target:{value:'Địa chỉ thử nghiệm'}});
    fireEvent.click(screen.getByRole('button',{name:'Tính chi phí vận chuyển'}));
    await screen.findByText('411.100 đ');
    expect(estimatePublicPricing).toHaveBeenCalledTimes(1);
    expect(estimatePublicPricing).toHaveBeenCalledWith(expect.objectContaining({weight_kg:'10',domestic:expect.objectContaining({warehouse_id:3,is_new_to_address:true,province_id:'1000000',to_ward_id_v2:'1003442',packages:[{weight_kg:'10',length:null,width:null,height:null}]})}),expect.any(AbortSignal));
    expect(document.querySelectorAll('form')).toHaveLength(1);
    expect(document.querySelectorAll('button[type=submit]')).toHaveLength(1);
    expect(screen.queryByRole('button',{name:'Tính phí giao nội địa'})).not.toBeInTheDocument();
  });
  it("khách vãng lai vẫn chọn được hai phương thức khi thiếu cấu hình, không gửi service ID giả", async () => {
    const changeMethod=vi.fn();
    estimatePublicPricing.mockResolvedValue({...result,lines:[{code:"goods",amount_vnd:1800000}],known_total_vnd:1800000,rate_terms:null});
    render(<LivePriceCalculator catalogue={{...catalogue,options:[]}} selection="" onSelection={()=>{}} activeMethod="normal" onMethodChange={changeMethod}/>);
    expect(screen.getByRole("option",{name:"Vận chuyển Tiêu chuẩn"})).toBeInTheDocument();
    expect(screen.getByRole("option",{name:"Vận chuyển Nhanh"})).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Phương thức vận chuyển"),{target:{value:"fast"}});
    expect(changeMethod).toHaveBeenCalledWith("fast");
    fireEvent.change(screen.getByLabelText("Giá sản phẩm (CNY)"),{target:{value:"100"}});
    fireEvent.change(screen.getByLabelText("Số lượng"),{target:{value:"5"}});
    fireEvent.change(screen.getByLabelText("Trọng lượng dự kiến (kg)"),{target:{value:"10"}});
    fireEvent.click(screen.getByRole("button",{name:"Tính chi phí vận chuyển"}));
    await screen.findAllByText("1.800.000 đ");
    expect(estimatePublicPricing).toHaveBeenLastCalledWith(expect.objectContaining({service_id:undefined,route_id:undefined,warehouse_id:undefined}),expect.any(AbortSignal));
    expect(screen.queryByText("335.000 đ")).not.toBeInTheDocument();
  });
  it("ký gửi bỏ giá mua và hiển thị tổng đã xác định; đổi cân gọi lại backend", async () => {
    estimatePublicPricing.mockResolvedValue(result);
    render(<LivePriceCalculator catalogue={catalogue} selection="1:2" onSelection={()=>{}} />);
    fireEvent.click(screen.getByLabelText("Ký gửi"));
    expect(screen.queryByLabelText("Giá sản phẩm (CNY)")).not.toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Trọng lượng dự kiến (kg)"),{target:{value:"10"}});
    fireEvent.click(screen.getByRole("button",{name:"Tính chi phí vận chuyển"}));
    await waitFor(()=>expect(screen.getAllByText("335.000 đ")).toHaveLength(3));
    expect(screen.getByText("Tổng khoản đã xác định")).toBeInTheDocument();
    expect(estimatePublicPricing).toHaveBeenLastCalledWith(expect.objectContaining({service_type:"consignment",service_id:1,route_id:2,warehouse_id:3,weight_kg:"10"}),expect.any(AbortSignal));
    fireEvent.change(screen.getByLabelText("Trọng lượng dự kiến (kg)"),{target:{value:"20"}});
    expect(screen.queryAllByText("335.000 đ")).toHaveLength(0);
    await waitFor(()=>expect(estimatePublicPricing).toHaveBeenCalledTimes(2));
  });
  it("hiển thị lỗi đúng trường và kích thước chỉ khi được chọn", async () => {
    estimatePublicPricing.mockRejectedValue(Object.assign(new Error("Dữ liệu không hợp lệ"),{fields:{weight_kg:["Trọng lượng phải lớn hơn 0"]}}));
    render(<LivePriceCalculator catalogue={catalogue} selection="1:2" onSelection={()=>{}} />);
    expect(screen.queryByLabelText("Dài (cm)")).not.toBeInTheDocument();
    fireEvent.click(screen.getByLabelText("Hàng cồng kềnh / nhập kích thước"));
    expect(screen.getByLabelText("Dài (cm)")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button",{name:"Tính chi phí vận chuyển"}));
    await screen.findByText("Trọng lượng phải lớn hơn 0");
    expect(screen.getByLabelText("Trọng lượng dự kiến (kg)")).toHaveAttribute("aria-invalid","true");
    expect(screen.queryAllByText("335.000 đ")).toHaveLength(0);
  });
  it("bỏ kết quả cũ khi đổi tuyến và xử lý lỗi API", async () => {
    estimatePublicPricing.mockResolvedValueOnce(result).mockRejectedValueOnce(new Error("API tạm thời không khả dụng"));
    const {rerender}=render(<LivePriceCalculator catalogue={catalogue} selection="1:2" onSelection={()=>{}} />);
    fireEvent.click(screen.getByRole("button",{name:"Tính chi phí vận chuyển"}));
    await screen.findAllByText("335.000 đ");
    rerender(<LivePriceCalculator catalogue={catalogue} selection="" onSelection={()=>{}} />);
    expect(screen.queryAllByText("335.000 đ")).toHaveLength(0);
    await screen.findByRole("alert");
    expect(screen.getByText("API tạm thời không khả dụng")).toBeInTheDocument();
  });
});



