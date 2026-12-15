# Điều khiển hệ thống bằng CLI

Chạy lệnh PHP trong `C:\laragon\www\extention\logistics-backend`:

```powershell
php artisan serve:optimized
php artisan system:start
php artisan system:stop
php artisan system:restart
php artisan system:status
```

Trong `admin-panel` hoặc `customer-web`:

```powershell
npm run serve
```

Apache phục vụ chung backend **8000**, Admin **5174**, Customer **5173**. Vì vậy `serve:optimized` và hai lệnh `npm run serve` cùng bảo đảm **một nhóm runtime optimized** đang chạy. Gọi lại hoặc gọi đồng thời dùng lại nhóm đã sẵn sàng. Không tạo backend writer riêng cho từng lệnh.

Các lệnh đi qua coordinator, launcher và profile đã nghiệm thu; giữ MySQL3310, Redis6381, OPcache, schema cache, session protection, manifest, ownership, readiness và single-writer. Toàn bộ BAT hiện có vẫn dùng được và giữ nguyên nội dung.

Lệnh trả về sau khi runtime sẵn sàng; runtime chạy nền. `Ctrl+C` sau đó không dừng hệ thống. Dùng `system:stop` để drain và dừng đúng các process thuộc profile; MySQL và tác vụ ngoài profile được giữ nguyên. `system:status` báo `RUNNING`/`STOPPED`; ownership hoặc readiness bất thường trả mã lỗi, không cưỡng ép dừng.

Mặc định không mở trình duyệt. Có thể dùng `php artisan system:start --open` hoặc `npm run serve -- --open`.

## Development có quản lý

Muốn dùng Vite/HMR, dừng runtime hiện tại trước:

```powershell
# Trong logistics-backend
php artisan system:stop

# Trong admin-panel hoặc customer-web
npm run dev
```

Lệnh này dùng cùng coordinator và profile fallback đã duyệt: Apache/OPcache phục vụ backend8000, hai Vite phục vụ frontend5174/5173. Không chạy thêm `php artisan serve` hoặc Vite trực tiếp. Frontend được review qua cơ chế hiện có; nếu có thay đổi cần xác nhận `DEV`, thực hiện theo hướng dẫn review, không tự bỏ qua manifest. Thay đổi backend vẫn cần quy trình kiểm thử/nghiệm thu tương ứng.

`system:start`, `system:restart`, `system:stop`, `system:status` nhận biết chế độ đang hoạt động. Các lệnh optimized từ chối khi development đang chạy; `npm run dev` từ chối khi optimized đang chạy. Chuyển chế độ luôn dùng STOP trước. Để trở lại optimized:

```powershell
php artisan system:stop
php artisan serve:optimized
```

Development không thay production build. BAT development cũ giữ nguyên hành vi đã có. Các giới hạn loopback, demo/dev/test, license và tài nguyên tiếp tục áp dụng; xem [bàn giao main local](../main-local-activation-20261211/MAIN-LOCAL-HANDOVER.md).
