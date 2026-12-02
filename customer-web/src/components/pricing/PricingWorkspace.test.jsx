import {render,screen,cleanup,fireEvent} from "@testing-library/react";
import {afterEach,it,expect,vi} from "vitest";
import PricingWorkspace from "./PricingWorkspace.jsx";
import {getPublicPricing} from "../../api/publicPricing.js";
vi.mock("../../api/publicPricing.js",async original=>({...await original(),getPublicPricing:vi.fn()}));
afterEach(()=>{cleanup();vi.clearAllMocks();});
const catalogue={options:[{key:"normal:1",service_id:1,service_code:"normal",route_id:1,service_name:"Tiêu chuẩn",route_name:"Quảng Châu → Hà Nội",pricing_scope:"public",rate:{method:"progressive",effective_from:"2026-12-01",details:[{min:0.001,max:5,price:35000,type:"per_kg"}]}},{key:"fast:1",service_id:2,service_code:"fast",route_id:1,service_name:"Nhanh",route_name:"Quảng Châu → Hà Nội",pricing_scope:"account",rate:{method:"progressive",effective_from:"2026-12-01",details:[{min:0.001,max:5,price:55000,type:"per_kg"}]}}],additional_services:[],exchange_rate:{rate:3600}};
it("mở tài khoản an toàn khi chưa có dữ liệu, dùng một form và nhãn theo biểu phí thực sự được chọn",async()=>{
  let resolve;getPublicPricing.mockReturnValue(new Promise(done=>resolve=done));
  render(<PricingWorkspace account/>);
  expect(screen.getByRole("status")).toHaveTextContent("Đang tải bảng giá");
  resolve(catalogue);
  await screen.findByText("Bảng giá công khai");
  expect(document.querySelectorAll("form")).toHaveLength(1);
  fireEvent.click(screen.getByRole("tab",{name:"Vận chuyển Nhanh"}));
  expect(screen.getByText("Bảng giá theo chính sách tài khoản")).toBeInTheDocument();
  expect(screen.getByRole("link",{name:"Tạo yêu cầu mua hộ"})).toHaveAttribute("href","/tai-khoan/tao-don");
  expect(document.querySelector("iframe")).toBeNull();
});
it("trang công khai tiếp tục hiển thị cùng bảng giá và một calculator",async()=>{
  getPublicPricing.mockResolvedValue(catalogue);render(<PricingWorkspace/>);
  await screen.findByText("Bảng giá công khai");
  expect(screen.getByText("35.000 đ")).toBeInTheDocument();
  expect(document.querySelectorAll("form")).toHaveLength(1);
});
