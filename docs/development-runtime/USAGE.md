# Development — ba thành phần độc lập

Quy trình hiện tại cho source thường và baseline có kiểm soát: [WORKFLOW.md](WORKFLOW.md). Chẩn đoán bằng `php artisan dev:check`; delta thanh toán/phí dùng `php artisan dev:review finance` trên QA3311. [Báo cáo mới](WORKFLOW-REPORT.md) ghi rõ migration089 còn pending trên3310.

Mở terminal trong đúng thư mục. Không cần build production khi sửa frontend.

| Thành phần | Thư mục | Khởi động | Dừng |
|---|---|---|---|
| Backend Apache + Redis | `logistics-backend` | `php artisan dev:server` | `php artisan dev:stop` |
| Admin Vite/HMR | `admin-panel` | `npm run dev` | Ctrl+C trong terminal đó, hoặc `npm run dev:stop` |
| Customer Vite/HMR | `customer-web` | `npm run dev` | Ctrl+C trong terminal đó, hoặc `npm run dev:stop` |

Backend: <http://127.0.0.1:8000>. Admin: <http://127.0.0.1:5174>. Customer: <http://127.0.0.1:5173>.

`dev:server` trả về sau readiness; backend/Redis chạy nền qua coordinator hiện có. Đóng terminal backend không dừng daemon; dùng `dev:stop`. Frontend chạy foreground trong terminal riêng. Có thể chạy ba lệnh theo thứ tự bất kỳ. Frontend không tự bật backend, Redis hoặc frontend còn lại. Khi API chưa sẵn sàng, terminal Vite báo “API chưa kết nối”; frontend vẫn chạy và tự kiểm tra kết nối trở lại, không tự gửi lại giao dịch.

`php artisan system:status` xem runtime. Trong Development, `system:stop` dừng backend/Redis, không dừng hai Vite độc lập; `system:restart` khởi động lại backend đang được quản lý, giữ hai Vite. `dev:stop` từ chối dừng nhầm Optimized.

## Sửa code

- Frontend source: Vite/HMR như bình thường; không kiểm manifest backend, không build production, không ký lại source Optimized.
- Backend PHP thông thường: supervisor đóng admissions, chờ request đang chạy kết thúc, lint PHP thay đổi và compile lại config/schema cache riêng. OPcache Development kiểm timestamp mỗi request. Không tạo backend writer thứ hai.
- GraphQL schema: compile lại cache bằng Lighthouse trước khi mở admissions. Schema lỗi giữ backend ở `DEVELOPMENT_BLOCKED`; sửa lỗi rồi supervisor thử lại. Không có migration tự động.
- Dependency/lock/vendor, `.env*`, config, routes, database/migrations, auth/session/Redis, code tài chính/thanh toán/phí, prompt/AI và runtime: cần QA/review và cập nhật policy có bằng chứng. Backend bị chặn đúng phạm vi; hai Vite vẫn độc lập. Thay đổi dependency/env/config của chính frontend đó cũng cần review.
- `DEVELOPMENT_BLOCKED`: xem `system:status` và private `development-compile.log` của fallback runtime. Không sửa manifest, reset Redis hoặc bỏ protection để vượt lỗi.

Code tài chính, kiểm thử ghi và migration chỉ thử trên QA3311. Các lệnh khởi động không thực hiện migrate/seed/restore. Database sử dụng của runtime main vẫn là3310 với account/flags hiện có; thay đổi source Development không tự động được nghiệm thu cho Optimized.

## Chuyển chế độ

Development → Optimized:

1. Dừng mỗi Vite bằng Ctrl+C hoặc `npm run dev:stop` tại mỗi frontend.
2. Trong backend chạy `php artisan dev:stop`.
3. Chạy `php artisan serve:optimized` hoặc `php artisan system:start`. Source/build phải khớp candidate đã QA; dirty source chưa nghiệm thu bị từ chối.

Optimized → Development:

1. Trong backend chạy `php artisan system:stop`, chờ drain hoàn tất.
2. Chạy `php artisan dev:server` và từng `npm run dev` theo nhu cầu.

Optimized vẫn dùng shared Apache, OPcache, Redis, session protection, cached schema và hai production builds. `npm run serve` ở một frontend vẫn yêu cầu Optimized cho toàn hệ thống. Không chạy hai mode cùng lúc; lệnh sai mode từ chối, không kill process khác. Khi đã có Development backend, `system:start` tái sử dụng backend đó; chọn Optimized rõ ràng bằng `serve:optimized` sau khi dừng Development.

Tại lượt bàn giao này, source phí mua hộ trong workspace chưa được promote thành release Optimized. Cold-start Optimized sẽ bị full manifest chặn với `Approved candidate file inventory changed`. Development đã chạy và được kiểm thử riêng; chưa nghiệm thu positive cold-start Optimized trên delta phí. Xem [REPORT.md](REPORT.md); không tự ký lại toàn bộ source/build chỉ để vượt gate.

Toàn bộ11BAT gốc giữ nguyên. BAT Development cũ vẫn là launcher nhóm tương thích; để chạy riêng từng thành phần, dùng ba lệnh trong bảng. Redis/AOF/namespace/quota/registry và MySQL3310 không bị reset khi chuyển chế độ.
