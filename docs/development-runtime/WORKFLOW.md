# Development hằng ngày

Bản sửa encoding/ownership recovery ngày12/12/2026 giữ nguyên các CLI bên dưới. Xem [cơ chế phục hồi và trạng thái DEGRADED](RECOVERY.md). Chỉ profile/process đã xác minh được mới được phục hồi; single-writer, session, quota và guard protected-source giữ nguyên.

Chatbot có verifier riêng đã được chủ dự án cho phép ngày 12/12/2026: `php artisan dev:review chatbot`. Verifier chạy suite `AiChat` với provider mock trên QA3311 và chỉ chấp nhận đúng các adapter/presentation/knowledge thuộc allowlist; không chấp nhận provider, key, config, authentication hoặc code tài chính. Xem [báo cáo và phạm vi](../chatbot-advice-20261212/REPORT.md). Quy trình finance bên dưới giữ nguyên.

Trong `logistics-backend`: `php artisan dev:server`. Backend Apache8000/Redis chạy nền; dừng bằng `php artisan dev:stop`.

Trong mỗi frontend: `npm run dev`. Admin5174, Customer5173, HMR; Ctrl+C hoặc `npm run dev:stop` chỉ dừng frontend đó. Có thể chạy frontend trước backend.

## Security scope đã nghiệm thu

`php artisan dev:review security --scope=purchase-intent` chỉ nhận đúng `app/Services/Ai/PurchaseIntent.php`. File giữ nguyên phân loại security. Không nhận xóa file, không nhận mọi file Services/Ai, không nhận security scope khác. Thêm scope cần review/nâng cấp runner được bảo vệ riêng.

Khi thay đổi đồng thời đặt hộ và adapter chatbot:

```powershell
php artisan dev:check
php artisan dev:review security --scope=purchase-intent
php artisan dev:review chatbot
php artisan dev:check
php artisan system:status --no-browser
```

Mỗi scope chạy test mới trên QA3311 với provider mock và fingerprint source trước/sau; không nhập JUnit cũ. Receipt format 2 gắn SHA runner, source, evidence và chính xác các path đã kiểm. Security đòi đủ các lớp test đã chỉ định, không cho skip. Receipt finance/chatbot cũ vẫn xác minh theo quy tắc kế thừa hiện hành. Còn bất kỳ protected delta nào, supervisor tiếp tục đóng admissions.

Verifier mới không tự chấp nhận source của nó. Nếu SHA runner không khớp baseline pin, review bị từ chối. Khi chưa có cơ chế nâng cấp đã nghiệm thu cho chính verifier, dựng và kiểm thử ứng viên cô lập, trình exact diff/SHA/evidence để chủ dự án duyệt kích hoạt. Không tự build lại policy, đổi trust anchor hoặc chạy lại script publication một lần.

## Source thường

Controller/Service PHP thông thường: lưu file rồi tiếp tục dùng. Supervisor đóng admissions, chờ request cũ, kiểm parser PHP, nạp OPcache và cache riêng của Development rồi mở lại. GraphQL kiểm parser, compile Lighthouse cache; sai cú pháp giữ backend blocked, sửa đúng tự phục hồi. Cold start cũng kiểm source; không cần cập nhật baseline hay chạy full regression. Kết quả parse theo SHA được giữ riêng từng profile để không parse lại file không đổi.

Tên `CoffeeService` hoặc `AuthorController` không bị nhận nhầm là phí/xác thực do substring. Các module bảo mật và tài chính thật vẫn được bảo vệ. Không chỉnh source hoặc giao diện thay bạn.

## Khi backend báo cần kiểm tra

Chạy trong backend:

```powershell
php artisan dev:check
php artisan dev:check --json
```

Kết quả liệt kê **tất cả** file added/modified/deleted, loại thay đổi, module và bước xử lý. Syntax error có đường dẫn và dòng. Chỉ kiểm tra, không tự chấp nhận source.

Với module thanh toán/phí đã có verifier:

```powershell
php artisan dev:review finance
php artisan dev:server
```

Verifier xác minh MySQL QA3311/logistics_system_test, chạy bộ test tài chính có trọng tâm và kiểm guard thiếu schema. Môi trường tiến trình test được tạo từ `.env.testing`/phpunit.xml; không kế thừa DB, key/provider hoặc business flags của Artisan main. Không sửa các file env. QA3311 phải đang chạy; dùng MySQL QA đã chuẩn bị, không đổi sang3310. Nếu cần khởi động QA MySQL trong terminal riêng:

```powershell
& 'C:\Program Files\VietTrungOrder\MySQL\8.4.3\bin\mysqld.exe' --defaults-file='C:\ProgramData\VietTrungOrder\MySQL\QA-8.4\my.ini' --event-scheduler=OFF --console
```

Kiểm tra cổng3311 trước; không tạo process thứ hai nếu đã có. Verifier không dừng MySQL dùng chung.

Chỉ khi test PASS và fingerprint source trước/sau không đổi, receipt mới chấp nhận đúng các file thuộc module. Không có `--force`, filter tùy ý hoặc import một JUnit tùy ý để vượt kiểm tra. QA fail, skip toàn bộ, evidence hỏng hoặc source thay đổi giữa lượt test đều không cập nhật baseline. Chạy lại khi không còn delta không chạy lại test.

Baseline gốc Development vẫn được pin; các receipt QA bổ sung nằm ở `ops/runtime/private/development-reviews/`. Chúng giữ nguồn/hashes và evidence riêng trong `artifacts/development-workflow/`. Giữ các file này qua reboot. Cập nhật tài chính bình thường không đổi approval/receipt/manifest của Optimized. Không chạy lại các script migration-infrastructure một lần trong artifacts.

## Schema, dependency, env, bảo mật, runtime

Các thay đổi này không được verifier tài chính chấp nhận, ngoại trừ **định nghĩa** migration089 thuộc module đã kiểm QA. Không có migration tự động. Định nghĩa089 được ghi pending; thu thủ công vẫn trả503 nếu schema chống trùng chưa có trên3310. Chấp nhận source Development không phải duyệt migrate hoặc bật thu phí.

Với một protected delta khác: xuất `dev:check --json`, review đúng diff/ảnh hưởng, chạy verifier QA tương ứng trên3311 và kiểm source fingerprint; chỉ cập nhật đúng scope và bằng chứng sau PASS bằng quy trình review runtime. Nếu chưa có verifier đã review cho scope đó, backend tiếp tục chặn và ghi rõ path. Không chạy build lại toàn bộ policy hay promote Optimized để xử lý nhanh. Thay `.env`, lock/vendor, middleware/security hoặc runtime cần review riêng; không dùng verifier tài chính thay thế.

Optimized vẫn dùng full manifest; source chưa promote sẽ bị chặn. Development không thay release hoặc production build để chạy code thường. Test ghi dữ liệu/tài chính và migration chỉ dùng QA; không chạy trên3310.
