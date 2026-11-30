# Ảnh trên website công khai VietTrung Order

Ảnh kho, cảng và thao tác đóng gói minh họa quy trình. Chúng không xác nhận địa điểm, quyền sở hữu hoặc nhân sự của VietTrung Order.

## Asset mới

Ảnh lưu trong `customer-web/public/images/`. Đã kiểm tra trang ảnh và [giấy phép Pexels](https://www.pexels.com/license) ngày 28/11/2026. Ba ảnh được cung cấp miễn phí theo giấy phép Pexels, cho phép dùng trong website thương mại theo điều khoản của nguồn. Ghi công không bắt buộc. Các bản JPEG dùng kích thước phù hợp khung hiển thị.

| Asset | Nguồn và tác giả | Vị trí |
| --- | --- | --- |
| `cargo-port.jpg` | [Rafael Rodrigues · Pexels](https://www.pexels.com/photo/aerial-view-of-shipping-containers-at-port-terminal-36652836/) | Hero Giới thiệu, bìa chủ đề logistics ở Dịch vụ |
| `warehouse-aisle.jpg` | [endura tiles · Pexels](https://www.pexels.com/photo/photo-of-an-aisle-in-a-warehouse-14554082/) | Gallery trang chủ, Dịch vụ và Giới thiệu |
| `parcel-packing.jpg` | [Kaboompics · Pexels](https://www.pexels.com/photo/anonymous-man-preparing-package-for-shipment-4464482/) | Khối bắt đầu ở Hướng dẫn, gallery Dịch vụ và Giới thiệu |
| `guide-tracking-ui.jpg` | Chụp bản local VietTrung Order ở `/#tra-cuu`, trường mã để trống, timeline có nhãn dữ liệu minh họa | Bước mở khu vực tra cứu trong bài Theo dõi trạng thái đơn |

## Rà soát trước và sau

| Trang và vị trí | Mục đích | Trước | Sau |
| --- | --- | --- | --- |
| Trang chủ · dịch vụ, chi phí, gallery, hướng dẫn | Giúp chọn lộ trình và hiểu cách xử lý | Dịch vụ và giải pháp có nội dung lặp, chưa có bộ ảnh cho bố cục mới | Tái sử dụng ảnh nguồn hàng, xử lý đơn, kệ kho và bìa bài; thêm ảnh lối đi trong kho |
| Giới thiệu · hero, kho và hoạt động | Minh họa chuỗi cung ứng | Hero dùng ảnh dự phòng; ba khung kho trống | Ảnh cảng, hai ảnh kệ kho, ảnh thao tác đóng gói; ghi rõ vai trò minh họa |
| Giới thiệu · nhóm vận hành | Minh họa công việc | Đã có ảnh hoạt động | Giữ ảnh và thêm chú thích minh họa |
| Dịch vụ · gallery và chủ đề dự kiến | Minh họa kho vận và chủ đề biên tập | Sáu khung trống | Ảnh kho, đóng gói và bìa theo chủ đề; giữ trạng thái nháp |
| Hướng dẫn · khối bắt đầu và bìa 3 bài đã đăng | Giúp nhận diện nội dung | Khối bắt đầu dùng icon, bìa bài là khung chờ | Bổ sung ảnh đóng gói và ba ảnh minh họa từ thư viện sẵn có |
| Hướng dẫn · video | Hiển thị trạng thái tài nguyên | Ba khung ảnh chờ | Dùng thẻ văn bản cho video chưa có URL và thumbnail |
| Ba bài hướng dẫn · các bước | Minh họa đúng giao diện khả dụng | Checklist, chưa có ảnh thao tác | Chụp bước tra cứu công khai; các bước khác tiếp tục dùng checklist khi chưa có giao diện công khai phù hợp hoặc ảnh không cần thiết |
| Xác thực và Bảng giá · hero | Định hướng thị giác | Đã có ảnh minh họa phù hợp | Dùng ảnh hiện có |
| Nguồn hàng · logo | Nhận diện nhóm | Icon có chủ đích | Dùng icon sẵn có và tên theo dữ liệu nguồn |

Fallback cho ảnh thiếu hoặc lỗi của `ImageSlot` tiếp tục phục vụ các vị trí có cấu hình ảnh. Không có thay đổi đối với 13 ảnh gốc.
