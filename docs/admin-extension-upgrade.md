# VietTrung Order — nâng cấp Extension Admin, 12/12/2026

## Trạng thái bàn giao

Đã triển khai trực tiếp vào dự án local, giữ Chrome Side Panel và Extension ID Admin
`eogpifmekhnhijkljbagjlhjddpgeopi`. **Đã nghiệm thu thực tế luồng đăng nhập → tìm/chọn
khách hàng → chuyển bản nháp sang form Admin**, sau khi người dùng tự đăng nhập.
Không có đơn/phiếu thanh toán thật được tạo. Các mục Tmall/1688 live và ghi nghiệp vụ
trên QA3311 vẫn còn giới hạn nêu trong bảng bên dưới.

- Admin: **2.0.0**, build **f5c6e8ffd95da2ab309b**.
- Shared Core fingerprint: `d2b3b51393b543e90fe52559ef01ae6b308ba332a427f1a5ad930edf0c4f3c0b`.
- Đường dẫn đang cài: `C:/laragon/www/extention/extension-src`.
- Bản build độc lập: `C:/laragon/www/extention/build/admin-extension`.
- Customer đang cài: **1.0.11 / 9fdfee7735d7975f7596**, không reload hoặc build đè.

## Nguyên nhân và phân tích source local

Admin 1.0.0 lấy được Product Contract mới nhưng popup đọc `price`, `img`, `seller`,
`url`, `size`, `color`, `originalPrice`. Contract trả `price_cny`, `main_image`,
`seller_name`, `source_url`, `selected_size`, `selected_color`, `original_price_cny`.
Hai fallback `price || "0"` và `parseFloat(price) || 0` che mất dữ liệu thiếu.
Popup chỉ hiển thị size/color dạng text, không resolve tổ hợp SKU. Giỏ cũ không giữ
đầy đủ SKU, có nút Upload chưa hoạt động. Cấu hình mặc định mở form ở Customer 5173;
kiểm tra origin của worker cũ chỉ so hostname, không phân biệt cổng.

Đã đọc scraper, Product Contract, SKU extractor, cơ chế đọc Taobao JSON/DOM, Customer
MAIN/ISOLATED/frame projector, build script, bridge, selection/wholesale/cart, các
báo cáo 1688 mới và fixtures hiện có. Collector đã có sửa lỗi `priceAmount` là dữ liệu
số lượng, giá current phải có bằng chứng CNY, và ảnh CDN phải dùng no-referrer.
Không đưa lại các lỗi đó vào Admin. File build-info trong Customer source còn là
placeholder; thông tin phiên bản thực tế lấy từ manifest và build đang cài.

Đã đọc route `/orders/external/create`, external draft adapter, product lookup
`STAFF_PRODUCT_EXTRACT`, schema/resolver Auth, Customer, Order, giá/tỷ giá, phí mua hộ
và chính sách đặt cọc. Form Admin gọi `createOrder`, backend kiểm tra `orders.create`,
enroll nghiệp vụ phí mua hộ trong luồng hiện có. Extension không tính lại phí/VIP/cọc.

## Kiến trúc sau nâng cấp

Một lõi parser/Product Contract giữ nguyên, hai consumer nghiệp vụ riêng. Customer
vẫn build từ những file shared/content cũ. Admin dùng `background/extraction.js`
để inject fresh parser trong ISOLATED, đọc snapshot 1688 qua MAIN, lấy mẫu có giới
hạn, kiểm tra đúng offer trước khi merge frame SKU đã xác minh. Ba module thuần
được build sao chép vào `admin-core/`; không sao chép Customer worker, token,
request store, giỏ hay protocol Customer.

Admin đọc lại trạng thái tab trực tiếp, không dùng currentProduct cũ trong storage.
Guard tab/product/SKU URL và generation của popup ngăn request cũ ghi đè. Lệnh đọc
cùng tab được coalesce, source observer riêng có dispose khi đổi build. Worker
không đóng tab nguồn; chỉ đóng tab tạm nó tạo khi lấy thành công. Lookup từ Admin
Web tái sử dụng tab cùng sản phẩm/SKU và chỉ nhận đúng origin 5174, có phiên nhân viên.

UI bốn tab dùng Vanilla JS, SVG thống nhất, navy/xanh dương, gallery, thuộc tính,
multi-SKU 1688, số lượng, note 200 ký tự, sticky footer và diagnostic xuất whitelist.
Không có tên nhân viên, tỷ giá hay trạng thái kết nối giả. VNĐ chỉ hiện khi API
activeExchangeRate trả tỷ giá CNY/VND hợp lệ và người dùng có quyền đọc.

Giá thiếu giữ null. Giá chung offer không tự áp cho SKU. Bậc giá chỉ cộng nhiều SKU
khi chính sách nguồn xác minh phạm vi; chọn/bỏ dòng giỏ tính lại giá theo các dòng
được chọn. MOQ, số nguyên dương và stock được kiểm tra. Dữ liệu legacy giữ nguyên
dòng/ID/note/số lượng, gắn cần kiểm tra, không đoán SKU và không reset storage.
Mỗi lần thêm là dòng riêng, không gộp nhầm SKU. Chọn số lượng 1688 gắn theo SKU ID,
không gắn index khi nguồn sắp xếp lại danh sách.

Handoff giữ transport payload URL hiện có, chỉ đưa dòng chọn và customer ID;
lọc query tracking khỏi link chuyển form, bỏ toàn bộ cây SKU/diagnostic không cần
thiết, không mang token/hồ sơ khách. Revalidate customer bằng API trước khi mở.
Draft ID ổn định khi gửi lại cùng nội dung. Chặn giá thiếu và payload quá lớn.
Adapter Admin bảo toàn metadata SKU/shop/nguồn giá trong draft; shop ID/name được
đưa vào input hiện có. Vì backend không có trường SKU riêng trong OrderItemInput,
SKU/thuộc tính/link shop được ghi vào note, không tự thêm schema hay endpoint.
Giá null trong form cũng không bị chuyển thành 0 và phải xác nhận trước submit.

## File thay đổi trong task

- Admin manifest, README, config/config.js, config/build-info.js, build-info.json.
- `extension-src/background/background.js`, `background/extraction.js`.
- `extension-src/admin-content/observer.js` và ba file build-generated `admin-core/`.
- `extension-src/popup/{popup.html,popup.css,popup.js,product.js,cart.js,ui.js,model.js,icons.js}`.
- `extension-src/api/{customers.js,graphqlClient.js}`, `storage/settings.js`.
- `admin-panel/src/pages/external-orders/{ExternalOrderCreate.tsx,externalOrderDraft.ts}`.
- `scripts/{build-admin-extension.mjs,admin-extension.test.mjs,admin-extraction.test.mjs,admin-extension-ui.test.mjs}`.
- `admin-panel/tests/adminExtensionDraft.test.ts`, báo cáo và artifacts riêng Admin.

Các diff Git ở `extension-src/shared`, `extension-src/content`, Customer source,
Customer Web và backend có trước task được giữ nguyên theo baseline hash. Không
commit/push; không sửa database, Apache, Redis, BAT hoặc cơ chế runtime.

## Kết quả kiểm thử

| Phạm vi | Kết quả | Bằng chứng/giới hạn |
|---|---|---|
| Manifest Admin, JS references, icons | PASS static | validate-extension.mjs |
| Build Customer đang dùng | PASS static | manifest, origins, assets, build ID nhất quán |
| Contract + SKU + mapping 1688 + transport/diagnostic Customer | PASS fixture/mock, 40/40 | Chạy trực tiếp từng file Node do process isolation sandbox EPERM |
| Customer Web bridge, selection, giá, cart, wholesale, actual capture replay | PASS fixture/mock, 37/37 | 6 suite Vitest; không fetch nguồn mới |
| Admin model, guard orchestration, actual modules UI, race, cart/handoff, draft adapter | PASS fixture/mock, 9/9 | Giá null, hai SKU, giá theo số lượng, deselection, MOQ/stock, origin 5173 bị từ chối, XSS, retry draft |
| Admin TypeScript | PASS static | tsc --noEmit |
| Taobao 1064518891287 | PASS thực tế trong phạm vi quan sát | Ảnh, shop, hai SKU, stock; SKU 6114383053823 lúc 19:12 giá 1,81, SL2 → 3,62. SKU chưa có giá hiển thị chưa xác định; sau nguồn chọn SKU 6317451795339 và lấy lại lúc 19:26 có giá 1,81, khớp nguồn. Không coi giá/stock là cố định |
| Taobao 1097328143858 | PASS thực tế trong phạm vi quan sát | SKU 6321264759719 trên nguồn và panel cùng 6,17; 3 SKU, đổi nhóm, ảnh. Trang có cảnh báo truy cập bất thường, không vượt kiểm soát nguồn |
| Admin giỏ sau reload | PASS thực tế | 3 dòng cũ giữ lại; thêm dòng thử SL2 rồi xóa đúng dòng thử, còn 3 dòng ban đầu |
| Bốn tab và export diagnostic | PASS thực tế | Ảnh và JSON whitelist; chưa có nhân viên đăng nhập |
| Responsive | PASS UI fixture + kéo thật | Đo cả 4 tab ở 320/400/480/600/800px: body/header/tabs không tràn; kéo Chrome khoảng 400/480/600/800 và mức tối thiểu browser. Số px native là khoảng đo từ ảnh; 320px kiểm bằng iframe chính xác |
| Tmall | PASS parser fixture; BLOCKED nghiệm thu live | Homepage đang mở không có link detail.tmall.com; chưa có sản phẩm Tmall hợp lệ để đối chiếu cùng SKU |
| 1688 live | BLOCKED chính sách công cụ | URL 1063253764759 bị browser site-safety gate chặn. Không dùng native/CDP/worker để đi vòng. Capture 902736997689 replay qua Admin giữ 5,01 × 2 = 10,02 |
| Tìm/chọn khách và handoff live | PASS thực tế sau đăng nhập | Admin / Quản trị viên; tìm tên, mã, điện thoại đều đúng. Bản nháp mở đúng localhost:5174/orders/external/create; giữ khách, ảnh, SKU 6317451795339 trong URL, thuộc tính, note, SL2, đơn giá 1,81, tổng 3,62. Dòng giá null bị chặn trước chuyển. Không bấm Xác nhận tạo đơn hàng |
| Tạo yêu cầu trên QA3311 | BLOCKED / chưa chạy | Chưa có phiên QA được xác định; không tạo đơn production để kiểm thử |
| Hai Extension đồng thời | PASS thực tế cho Taobao + regression | Dán URL cùng SKU 6317451795339 trên trang Customer tạo yêu cầu: tự lấy thành công bằng Customer 1.0.11 / 9fdfee7735d7975f7596, ảnh và giá 1,81 khớp. Sau đó Admin vẫn đọc cùng SKU/giá, giữ phiên Admin và giỏ ba dòng. Không reload Customer, không thêm/sửa cart hoặc draft Customer. Chưa kiểm chứng đồng thời ở Tmall/1688 |

77 test Customer và 9 test Admin PASS không thay thế các mục live/QA còn BLOCKED.
Chưa đủ điều kiện tuyên bố nghiệm thu cuối toàn bộ task hoặc tất cả SKU nguồn.

## Evidence và ảnh

### Cập nhật nghiệm thu sau đăng nhập

Đã kiểm tra API thật qua UI với tài khoản Admin. Mã, tên và số điện thoại đều tìm
đúng khách hàng đã chọn. Tỷ giá do API trả **4.006 VND/CNY** tại lúc quan sát; panel
hiển thị 1,81 CNY ≈ 7.251 VNĐ, không dùng tỷ giá minh họa trong demo.

Giỏ hiện tại trước kiểm thử có ba dòng, một dòng thiếu giá. Thử chuyển ba dòng
được chọn trả đúng thông báo **Có giá chưa xác định. Lấy lại dữ liệu trước khi
chuyển sang form.** Sau đó chỉ chọn dòng kiểm thử mới từ SKU có giá, số lượng 2,
ghi chú `QA Admin handoff — chỉ kiểm tra bản nháp`.

Form Admin đã nhận đúng khách hàng và một dòng sản phẩm, ảnh, thuộc tính,
URL chứa SKU `6317451795339`, SL2, đơn giá 1,81, tổng 3,62 và nguyên ghi chú.
Form nêu rõ dữ liệu là đơn tạm; không gọi bước xác nhận tạo đơn. Transport URL đã
được form loại bỏ khỏi thanh địa chỉ bằng cơ chế hiện có. Shop metadata đã được
kiểm tra bằng test adapter; form hiện không có trường xem shop ID/nguồn giá để
đối chiếu trực quan từng trường trong phiên live này.

Đã xóa riêng dòng kiểm thử vừa thêm và khôi phục ba dòng cùng trạng thái chọn
có trước kiểm thử. Bản nháp cục bộ có ghi chú QA được giữ ở tab form để xem lại;
chưa lưu thành đơn backend. Không cần thay đổi source/build cho bước nghiệm thu này.

Ảnh bổ sung: `customer-authenticated-live.png`, `product-authenticated-live.png`,
`handoff-form-live.png`, `handoff-items-live.png`. Kết quả máy đọc được tại
`authenticated-acceptance.json` cùng thư mục artifacts.

Đã kiểm tra thêm Customer Web tại `/tai-khoan/tao-don` bằng trang tạm mới, form
khởi tạo trống (source xác nhận không autosave). Chỉ dán link Taobao cùng SKU;
không bấm nút lấy thủ công. UI xác nhận **Customer Extension đã kết nối**, đúng
version/build hiện có, **Đã lấy thông tin tự động bằng VietTrung Extension**,
đúng SKU/ảnh/giá 1,81 CNY. Giá nguồn được khóa theo cơ chế hiện có. Admin Side
Panel vẫn mở, không kích hoạt luồng Admin trên origin Customer 5173. Sau khi đóng
trang thử, Admin lấy lại cùng SKU/giá, phiên Admin và giỏ ba dòng vẫn còn.
Ảnh `customer-auto-lookup-live.png` ghi nhận hai giao diện trong cùng Chrome.
Không thêm giỏ, lưu draft hoặc gửi yêu cầu mua hộ bên Customer.

Trong `artifacts/admin-extension-upgrade/`:

- `customer-baseline.json`: 285 hash trước sửa, version/build Customer.
- `customer-protection-proof.json`: **285/285 không thay đổi**, không file thiếu;
  build Customer vẫn 1.0.11 / 9fdfee7735d7975f7596.
- `automated-tests.log`: các lệnh/kết quả Node, tóm tắt Vitest/TypeScript.
- `product-final-live.png`, `cart-final-live.png`, `customer-final-live.png`,
  `settings-final-live.png`, `system-final-live.png`: bốn tab và hệ thống thực tế.
- `sku-unknown-live.png`: SKU thiếu giá trước khi có capture mới.
- `taobao-regression-live.png`: cùng SKU nguồn và panel 6,17 CNY.
- `responsive-*-live.png`: kéo panel thật; `responsive-320-fixture.png` ghi rõ API giả lập.
- `responsive-fixture-measurements.json`: số đo 20 trường hợp UI.
- `admin-diagnostic-live.json`: export whitelist từ Extension, không token/cookie/session.

Các ảnh trước bản tinh chỉnh cuối vẫn là quan sát thật tại thời điểm chụp. File
build-info của bản giao và fingerprint trong diagnostic mới xác định phiên bản
đang chạy; không suy ra từ ảnh demo.

## Cập nhật, nghiệm thu tiếp và rollback

Giữ Load unpacked tại `extension-src`, không chuyển sang thư mục build nếu muốn
giữ ID/storage. Chạy build Admin rồi Reload đúng thẻ **VietTrung Order — Trợ lý nhân
viên**. Không bấm Update tất cả, không uninstall hay reload Customer. Bản
`build/admin-extension` dành cho kiểm tra/cài đặt mới riêng, không cần đổi bản cũ.

Sau khi nhân viên tự đăng nhập vào Extension: tìm khách hàng theo tên/điện thoại/mã,
chọn dòng giỏ có giá rõ, chuyển form 5174, đối chiếu SKU/shop/note/SL/giá và giữ ở
bước bản nháp. Chỉ thử submit trên QA3311 theo phiên QA đã xác định. Không phát
hành phiếu/thu tiền thật. Tmall/1688 cần người dùng quan sát trên phiên truy cập
hợp lệ; không yêu cầu vượt CAPTCHA hay chính sách công cụ.

Rollback riêng Admin: bản sao trước task ở
`artifacts/admin-extension-upgrade/rollback/`. Khôi phục từng file Admin đã sửa
từ `rollback/extension-src/` về cùng đường dẫn, gồm manifest/README/background,
popup, config/config.js, api và storage/settings.js; khôi phục hai file adapter
Admin từ `rollback/admin-panel/src/pages/external-orders/` nếu không có chỉnh sửa
mới sau task. Không khôi phục shared/content, Customer, backend hay database.
Reload chỉ Admin tại cùng đường dẫn. Các file mới admin-core/observer/model không
được manifest cũ tham chiếu nên không cần xóa. Storage giỏ/token không bị reset.
# Sửa tiếp: lấy giá khi đổi SKU (12/12/2026)

Build `9d16d3c164ab4a59792a`: khi chọn SKU Taobao/Tmall chưa có giá, Admin mở tab nền riêng theo đúng `skuId`, trích xuất lại và chỉ nhận bản ghi khớp sản phẩm/SKU. Tab tạm được đóng trong `finally`; tab nguồn giữ nguyên. Panel chặn thêm giỏ trong lúc đọc, bỏ kết quả cũ khi đổi lựa chọn hoặc sản phẩm, không lấy giá của SKU trước để điền thay.

Đã kiểm tra Chrome trực tiếp: nguồn vẫn chọn `6114383053823`, panel đổi sang `6317451795339`, tự lấy được **1,81 CNY**, tồn kho **154** từ lần đọc mới, rồi đóng tab tạm. Bằng chứng: `artifacts/admin-extension-upgrade/sku-refresh-live.png`. Không thêm/xóa giỏ hay tạo đơn trong lần kiểm tra này.

Kiểm thử bổ sung: tab tạm inactive và cleanup cả lỗi; từ chối kết quả sai SKU; kết quả cũ không ghi đè lựa chọn mới; giá mới chỉ gắn đúng SKU. Các bài `admin-sku-refresh`, `admin-extension-ui`, `admin-extraction` đều đạt. 285 tệp Customer/shared được đối chiếu hash lại, không thay đổi.
