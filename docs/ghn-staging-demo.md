# GHN Staging và mô phỏng COD

## Kiểm tra độc lập với database nghiệp vụ

Trong Admin, mở **Xuất hàng → GHN Staging** bằng tài khoản có quyền `ghn_staging.simulate`. Khu vực này kiểm tra Shop, báo giá và tra cứu trực tiếp. Mã ngoài hệ thống như `LYV4FV` chỉ dùng để đọc.

Nút **Tạo vận đơn GHN Staging** chỉ bật khi `GHN_STAGING_SANDBOX_CREATE_ENABLED=true` và `GHN_STAGING_SANDBOX_FIXTURE` trỏ tới file JSON thử hợp lệ trên máy chủ. Nhập người nhận và mã địa bàn khớp file đã duyệt, nhập thông số kiện, rồi kiểm tra dữ liệu và xác nhận trên giao diện. `GHN_STAGING_SANDBOX_COD_LIMIT_VND` mặc định bằng 0, chỉ cấu hình số dương theo hạn mức demo đã phê duyệt. Hồ sơ, trạng thái hãng và audit `audit.jsonl` lưu dưới `storage/app/ghn-staging-probe`. Audit ghi actor, thao tác và kết quả, không lưu thông tin người nhận hoặc token.

Màn hình tách cước `total_fee` trả lúc tạo khỏi cước hiện tại `shipping-order/soc`. Khi SOC thiếu trường tổng, hệ thống chỉ cộng các khoản phí đã biết và ghi rõ nguồn. Tra cứu vận đơn bên ngoài không có cước lúc tạo nếu ứng dụng không lưu phản hồi tạo ban đầu.

Nạp token Staging đã thay thế qua `GHN_STAGING_TOKEN`. Lệnh probe chỉ sử dụng host Staging chính thức và không dùng token hoặc cấu hình Shop của website.

```powershell
php artisan ghn:staging-probe --shop=242498 --district=1617 --ward=290101 --order=LYV4FV --fee
```

`--order` tra cứu và `--fee` đọc cước. Probe không liên kết mã đã có với đơn, Shipment hoặc nhiệm vụ. Dùng `--quote=<file.json>` để báo giá thử. JSON cần `to_district_id`, `to_ward_code`, `weight` (gram), `length`, `width`, `height` (cm) và `service_type_id=2`.

Tạo vận đơn thử độc lập cần `GHN_STAGING_SANDBOX_CREATE_ENABLED=true` và `--create=<file.json> --confirm-test-data`. Bổ sung `client_order_code` với tiền tố `VT-STG-PROBE-`, cùng các trường người nhận thử `to_name`, `to_phone`, `to_address`, `to_ward_name`, `to_district_name`, `to_province_name`. Lệnh ép COD bằng 0 và Shop chịu cước, tra cứu mã yêu cầu trước khi gửi và lưu dấu lần thử cục bộ. Khi timeout, chạy lại cùng mã để tra cứu. Không đổi sang mã mới khi kết quả lần gửi trước chưa được xác minh.

Tạo vận đơn từ **Admin → Danh sách nhiệm vụ → Chi tiết nhiệm vụ** sử dụng các thiết lập và lớp bảo vệ nghiệp vụ ở phần dưới. Lệnh probe không cấp quyền này trên database production.

## Xác minh cấu hình

1. Thu hồi Token GHN từng xuất hiện trong ảnh. Lưu Token Staging mới vào cấu hình cục bộ hoặc kho bí mật. Sau đó đặt `GHN_STAGING_CREDENTIALS_CONFIRMED=true`.
2. Đặt `GHN_MODE=test` và `GHN_TEST_BASE_URL=https://dev-online-gateway.ghn.vn/shiip/public-api`. Cấu hình `GHN_SHOP_ID`, `GHN_FROM_DISTRICT_ID` và `GHN_FROM_WARD_CODE` theo cửa hàng Staging. Chạy `php artisan ghn:verify-staging-shop` trong `logistics-backend`. Lệnh chỉ báo mã Shop và kết quả kiểm tra.
3. Dùng MySQL QA đã được dự án cho phép tại `127.0.0.1:3311` với tài khoản `viettrung_qa_runner` và tên database cấu hình có hậu tố `_test`. Test tự động dùng SQLite `:memory:`. Áp dụng các migration 060, 061 và 062 còn thiếu trên database QA. Cấu hình ghi nghiệp vụ của phiên QA phải cho phép thao tác mô phỏng.
4. Bật `GHN_STAGING_CREATE_ORDER_ENABLED`, phương án cần thử trong `PAYMENT_COD_ENABLED` hoặc `PAYMENT_DEPOSIT_COD_ENABLED`, và đặt `PAYMENT_COD_LIMIT_VND` theo hạn mức cửa hàng. Cấp chính sách COD cho khách thử. Kho xuất phải dùng địa chỉ lấy hàng của Shop đã xác minh.
5. Bật `GHN_DEMO_SIMULATION_ENABLED` khi cần trình diễn. Cấp quyền `ghn_staging.simulate` cho tài khoản QA phù hợp. Quyền `payment_collection.receive_return` dùng cho xác nhận nhận và kiểm kiện hoàn.

## Chạy một kịch bản

1. Chọn giao tận nơi và đăng ký COD tại checkout bằng khách thử đủ điều kiện. Đưa kiện QA qua nhập và kiểm tại kho Việt Nam rồi lập phiếu giao tận nơi. Phiếu kế thừa lựa chọn. Hệ thống tự duyệt khi đủ điều kiện, các ngoại lệ xuất hiện ở hàng đợi xét duyệt.
2. Chọn kiện đủ điều kiện trong hàng đợi. Xem báo giá, ghi mô tả hàng hóa và tạo nhiệm vụ. Trong chi tiết nhiệm vụ, chọn **Tạo vận đơn GHN Staging**. Sau khi tạo mã, dùng **Đồng bộ trạng thái GHN** để đọc trạng thái hãng.
3. Trong khung **SIMULATED**, chuyển từng bước theo trình tự. Có thể thử nhánh giao thất bại hoặc từ chối nhận và hoàn về kho. Sau giao thành công, mô phỏng thu hộ và nhập số tiền đối soát với phí khấu trừ. Số tiền nhận cộng cước hãng và phí khấu trừ phải bằng COD.
4. Nếu kết quả tạo vận đơn chưa rõ, dùng **Đối chiếu và thử lại**. Backend tra cứu theo `client_order_code` và dùng lại đúng mã của lần gửi đầu. Yêu cầu chưa xác minh vẫn giữ COD, tránh mở thêm một kênh thu tiền.
5. Chỉ dùng **Xác nhận nhận và kiểm hàng hoàn** sau khi GHN xác nhận hoàn hoặc hủy và chưa thu hộ. Thao tác cần bằng chứng kho đã nhận, kiểm kiện và xử lý ngoại lệ. Nhiệm vụ, vận đơn và phiếu xuất cũ vẫn có lịch sử. Lần giao tiếp theo cần quyền COD còn hiệu lực và dư nợ khớp.

## Webhook tùy chọn

Tự mở HTTPS tunnel trỏ đến Laravel QA khi cần nhận callback. Chỉ công khai đường dẫn `/api/webhooks/ghn-staging` qua reverse proxy nếu dùng tunnel. Trong cổng GHN Staging, đăng ký URL HTTPS đầy đủ của đường dẫn này và đặt custom header `X-VietTrung-GHN-Staging` trùng giá trị từ `GHN_STAGING_WEBHOOK_SECRET`. Dùng bí mật ít nhất 32 ký tự, tách riêng với Token API. Bật `GHN_STAGING_WEBHOOK_ENABLED` để nhận sự kiện. Dùng chức năng đồng bộ từ API khi callback đến thiếu hoặc trễ.

Mô phỏng lưu sự kiện `simulated` và bảng đối soát thử nghiệm riêng. Trạng thái từ GHN Staging và các dòng tiền trong mô phỏng không cập nhật giao dịch ví, SePay hoặc số tiền đã trả của phiếu.

## Cờ checkout và trạng thái thu hộ

- `PAYMENT_COD_CHECKOUT_ENABLED=true` cho phép nhận **lựa chọn có điều kiện** khi khách hoạt động, có quyền COD và đã cấu hình hạn mức. Khi bỏ trống, checkout tiếp tục phụ thuộc cờ COD và kết nối hãng như trước. Giá trị `false` tắt đăng ký.
- `PAYMENT_COD_ENABLED` và `PAYMENT_DEPOSIT_COD_ENABLED` kiểm soát phương án khi xét quyền thu. Tạo vận đơn vẫn cần cấu hình GHN Staging và database QA cách ly.
- **Đã thu hộ** cần dữ liệu tra cứu GHN khớp mã vận đơn, shop, số tiền, bên chịu phí và có dấu thời gian thu. **GHN báo đã chuyển COD** chỉ mở trạng thái chờ đối chiếu tiền về. Dữ liệu Staging và mô phỏng không dùng làm chứng từ quyết toán ngân hàng.
