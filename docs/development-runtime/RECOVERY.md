# Phục hồi Backend Development

Cập nhật13/12/2026: cold start sau reboot kiểm checkpoint tại đúng boundary của AOF rồi replay phần append, thay vì bắt toàn state mới bằng checkpoint cũ. Chỉ pin run_id sau khi Redis vừa nạp khớp toàn bộ proof. Recovery thất bại giữ checkpoint. PID tái sử dụng có creation time mới hơn metadata được archive an toàn, không dừng process đó; cây process cũng so creation time cha–con. Xem [báo cáo và kiểm thử](../../artifacts/runtime-reboot-20261213/REPORT.md).

Probe vẫn giữ8 giây; `probe-progress.json` ghi stage và `probe_timings` ghi thời gian từng bước. Log timeout cũ không đủ stage để kết luận chính xác nguyên nhân lịch sử. AOF rewrite/format/lệnh không hỗ trợ, prefix đổi, state không khớp, epoch sai hoặc ownership chưa rõ đều từ chối; không reset state để vượt kiểm tra.

Giữ cách chạy ba terminal hiện tại:

```powershell
# logistics-backend
php artisan dev:server
# admin-panel
npm run dev
# customer-web
npm run dev
```

`dev:stop`, `dev:check`, `system:status`, `system:restart` và các BAT giữ nguyên. Backend vẫn là Apache/ZTS/OPcache với Redis/schema cache hiện có, MySQL3310; không có PHP server thứ hai.

## Lỗi đã sửa

PowerShell trả process inventory có Unicode nhưng Python dùng encoding mặc định Windows (`cp1252`). Log thực tế có `UnicodeDecodeError` cả ở health check và cleanup. Health failure làm supervisor đóng admissions; cleanup lại gọi hàm inventory lỗi, để lại Apache và state. Coordinator sau đó cũng thất bại khi yêu cầu stop. Cổng8000 còn mở nhưng guard trả503 vì heartbeat/admissions không sẵn sàng.

`ops/process_inventory.py` đặt encoding ngay tại PowerShell producer, đọc UTF-8/JSON strict và kiểm schema. Không in command line khi lỗi. Inventory lỗi/timeout không thể cấp quyền stop. Pipe Python và PHP JSON cũng được đọc bằng encoding rõ ràng; Python stdout/stderr của runtime dùng UTF-8, không thay thiết lập Windows.

`ops/runtime/health_state.py` giữ supervisor sống qua probe timeout/encoding lỗi: admissions đóng, heartbeat vẫn cập nhật, mỗi5 giây kiểm tra lại. Chỉ mở lại sau health thành công và source reload hợp lệ. Coordinator báo `DEGRADED, ready=false` khi probe/heartbeat chưa đạt, không lấy kết quả cũ để báo READY. Stop tường minh, child exit và protected-source guard vẫn giữ nguyên.

`ops/runtime/recovery.py` xử lý state Backend Development cũ trong lệnh start/stop/restart hiện có. Nếu coordinator còn sống, lệnh vận hành nhờ chính owner đó drain. Nếu coordinator mất nhưng supervisor còn sống và xác minh được profile, yêu cầu supervisor drain trước. Nếu cả hai mất, xác minh Apache từ inventory mới: executable, command line `-f` chính xác, listener, quan hệ parent/child, creation time; trước khi dừng còn kiểm lại bằng Windows handle. Không lấy PID cũ để kill. PID tái sử dụng chỉ được bỏ qua khi creation time chứng minh process hiện tại xuất hiện sau metadata; không dừng process đó. Listener không xác minh được hoặc startup reservation còn sống vẫn làm recovery bị từ chối.

Recovery giữ OS writer/admission/family locks, không xóa hoặc chiếm lock. Request marker chỉ được archive khi process đã mất hoặc creation time chứng minh PID đã được tái sử dụng. State/control metadata được lưu trong thư mục `recovery-*` sau khi đã quiescent, không xóa dữ liệu ứng dụng. State dọn dở chỉ được phục hồi khi có mode Backend Development hoặc bằng chứng Apache-only đã drain và cổng Backend trống.

Redis đang chạy chỉ được nhận lại sau kiểm executable/config/creation time, namespace/epoch/ACL/AOF và health. `RetainedRedis` giữ Windows handle của process đã xác minh để quan sát exit, tránh coi metadata CIM đang biến mất lúc shutdown là PID mismatch. Không reset/reseed Redis. Dừng/khởi động thường vẫn checkpoint, kiểm AOF và khôi phục namespace bằng cơ chế hiện có.

## Khi dùng hằng ngày

Chạy `php artisan dev:server` như trước. Sau crash/reboot, nếu có đủ bằng chứng ownership, lệnh tự lưu metadata cũ, thu hồi child đã quiescent và phục hồi đúng Backend Development. Không cần duyệt lại source thường hoặc chạy lại bộ QA runtime này mỗi lần start.

`php artisan system:status --no-browser` chỉ báo RUNNING/ready sau khi health/ownership/heartbeat đều hợp lệ. `DEGRADED` cho biết runtime vẫn đang kiểm tra lại; API tiếp tục fail-closed khi chưa đạt. Xem `health-failure.json`, `supervisor.json`, `monitor.json`, `failure.json`, `stop-decision.json` và log trong control/runtime của profile để biết nguyên nhân. Lỗi inventory có thông báo riêng, không bỏ qua exception để tiếp tục kill.

Các file last-failure có thể chứa lỗi lịch sử; đối chiếu timestamp với heartbeat/monitor và `system:status` hiện tại. Giữ chúng làm bằng chứng, không xóa để che lỗi.

Khi CLI báo PID reuse, ownership mismatch, listener lạ, request chưa drain hoặc startup còn sống: giữ nguyên các process/state đó và xử lý đúng danh tính được báo. Không sửa `admissions`, xóa lock, kill PID không xác minh, hoặc mở `artisan serve` để né lỗi. Thay đổi tài chính/schema/dependency/bảo mật vẫn qua review hiện tại.

## Review và kiểm chứng bản sửa ngày12/12/2026

Chỉ sửa7 file runtime: `ops/process_inventory.py`, `ops/native_local.py`, `ops/main_local.py`, `ops/dev_policy.py`, `ops/runtime/runtime.py`, `ops/runtime/health_state.py`, `ops/runtime/recovery.py`. `scripts/runtime-recovery.test.py` có6 unit test cho Unicode/output lỗi, timeout/retry, DEGRADED/heartbeat, config ownership, PID reuse và retained-handle creation identity.

Hai suite QA cô lập dùng MySQL3311/Redis6382/Backend8256 kiểm cold start, stop/start/restart, chống writer trùng, supervisor chết còn Apache, coordinator chết/supervisor còn sống, metadata dọn dở, GraphQL200 và Redis/session/quota. Fault process chỉ thực hiện trên QA. Digest/quota/registry được so sánh ngay qua ranh giới recovery; lượt GraphQL hợp lệ được phép tiêu thụ quota theo nghiệp vụ.

Review chỉ cập nhật hash đúng các file runtime trên, thêm chúng vào tập được bảo vệ, giữ nguyên scope/evidence các receipt nghiệp vụ đã PASS. Optimized candidate, profile, env, ACL, schema và dữ liệu không được promote/thay đổi. Bằng chứng và bản trước sửa ở `artifacts/runtime-recovery-20261212/`, gồm bản bổ sung `stage2/`. Các script publish trong artifacts là giao dịch review một lần, có kiểm baseline; không dùng làm launcher hoặc tự chấp nhận source khác.
