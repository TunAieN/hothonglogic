# Nghiệm thu tách ba trang Support — 07/12/2026

**Đã tách đúng ba loại dữ liệu và đạt 10 tiêu chí kiểm thử trong phạm vi task.** Không chỉ thêm menu: bốn tab hồ sơ dùng case owner; công việc dùng Work Item/assignee/department scope thật; Incident giữ module và liên kết riêng.

## Routes và thành phần tái sử dụng

- `/customer-support`: Tất cả yêu cầu, Hồ sơ tôi phụ trách, Chờ tiếp nhận, Đã giải quyết. Không còn hai tab danh sách công việc ở đây.
- `/assigned-work`: tái sử dụng route, menu và `AssignedWorkPage` có sẵn; dùng nguyên `AssignedWorkInbox` làm trang chính. Không tạo route trùng hoặc hệ thống Work Item thứ hai.
- `/incident-management`: giữ nguyên route, phân loại và quy trình điều tra.

Sidebar “Hỗ trợ & vận hành” đã có ba mục độc lập trước task; được tái sử dụng và chụp kiểm tra. Giữ theme navy. Không sửa resources/routes/sidebar chỉ để tạo thay đổi không cần thiết.

`CustomerSupportList` chỉ render hồ sơ; `CaseDetail`/`CustomerCaseWorkspace`, `CooperationWorkForm`, `WorkResultPanel`, `RelatedCasesPanel` và modal Work Item được tái sử dụng. Modal chi tiết Support vẫn có Tổng quan/Xử lý yêu cầu/Trao đổi/Lịch sử/Tài liệu & chứng cứ. Không ép tư vấn đơn giản tạo việc, không tự tạo Incident.

## Phân biệt owner, assignee và actor

- **Hồ sơ tôi phụ trách:** backend `case_scope=mine`, thêm `support_cases.assigned_to = authenticated_user.id` vào query đã được giới hạn quyền và module customer. Không lấy ID do client gửi làm current actor; không phụ thuộc số Work Item.
- **Chờ tiếp nhận:** case chưa có assigned_to, loại trạng thái terminal. **Đã giải quyết:** giữ định nghĩa resolved/closed/rejected hiện có. **Tất cả:** giữ nguyên scope quyền của `SupportCaseService`.
- **Công việc của tôi:** `SupportWorkAccess::query(actor, mine)`, lọc work.assigned_to theo actor thật và điều kiện quyền/bộ phận hiện có.
- **Hàng đợi:** bộ phận native của nhân viên, work chưa assigned, còn hoạt động và case chưa kết thúc. Không dùng Queue để xem các việc bị dừng/hoàn tất.
- **Tất cả công việc:** chỉ `isSuperAdmin` hoặc permission manage_all hiện có. Không còn tự áp department từ vai trò QA; bộ lọc người dùng chọn vẫn có hiệu lực. Đổi QA context không đổi native department hoặc actor.

Claim hồ sơ vẫn dùng service hiện có: lưu owner/status, `case_claimed.created_at` là thời điểm tiếp nhận và có audit. Frontend reload dữ liệu sau thành công nên chuyển ngay sang tab tôi phụ trách, không refresh trang thủ công. Không thêm cột accepted_at hoặc tạo Work Item khi claim.

Danh sách có CSKH, số công việc phối hợp chưa terminal, hạn/cập nhật, trạng thái, nhóm/tiêu đề/khách/Order. Work inbox có thống kê từ API, bộ lọc thu gọn, search mã `CV-ID`/tên việc, mã/ID hồ sơ, Order, bộ phận, người giao/nhận, trạng thái/quá hạn. Modal bổ sung nội dung yêu cầu, bộ phận nhận, người thực hiện, Order, deadline/status và bộ phận **hiện tại** của người yêu cầu; không giả đó là bản chụp bộ phận lịch sử.

## Điều hướng và tương thích

- Hồ sơ: `?case=ID&view=all|mine|unassigned|resolved`.
- Công việc: `/assigned-work?scope=mine|queue|all&work=ID`; giữ các bộ lọc trong query và phục hồi khi refresh.
- Từ hồ sơ mở modal work: `?case=ID&work=WORK_ID`; chỉ phục hồi work thuộc case hiện tại. Đóng work quay lại đúng hồ sơ và bỏ work khỏi URL.
- “Xem hồ sơ nguồn” dùng đúng case ID và chọn customer/incident theo nguồn hiện có.
- Bookmark `/customer-support?tab=mine|queue|all` hoặc `scope=...` chuyển sang trang Work, giữ query tương thích. Bộ lọc case nhận cả mã và ID. Bookmark cũ chỉ có `work` chuyển sang trang Work.
- Liên kết Incident chỉ xuất hiện khi có hồ sơ sự cố liên quan thật; giữ liên kết hai chiều hiện có, không chuyển việc xác minh hủy đơn thành Incident.

## Backend và database

Có thay đổi backend **chỉ ở đọc/serialize**: case scope và pending work count; work statistics/search ID; queue bỏ terminal cases/tasks; metadata tên người nhận/Order/bộ phận requester. Count Work Items được thêm sau aggregate thống kê để không gây lỗi SQL GROUP BY. Không đổi commands claim/update/complete/cooperate, permission grant, approval, source cancellation, ledger hoặc SePay.

**Không thay đổi schema, không migration, không ghi database thật.** Chỉ tạo fixture và thao tác QA trên `127.0.0.1:3311/logistics_system_test` với guard physical database/user/port, outbound HTTP bị chặn, SePay off, GHN preview, mail array. Không thực hiện hủy Order hoặc hoàn tiền trong task này.

## Kiểm thử và bằng chứng

- **429 backend tests PASS / 4.617 assertions**: Support, quyền/phạm vi, ownership, phối hợp, cancellation, wallet/SePay, kho/vận chuyển và intake. Sau bổ sung metadata modal đã chạy lại subset **27 tests / 475 assertions PASS**, không cộng trùng vào 429.
- **76 frontend tests PASS**: Support Center/Master/Redesign/SuperAdmin. Thêm regression hồ sơ có owner và 0 jobs; cập nhật kiểm tra All work không bị ép department khi đổi QA context; reset URL giữa test để không rò deep link của test trước.
- Build Admin, ESLint scoped và `git diff --check`: PASS. Customer Web source không đổi; không nhận đã chạy lại Customer tests trong task này.
- **15 kiểm tra browser và 7 DB assertions PASS**. [Browser checks](../.codex-artifacts/support-separation-20261207/reports/cases.json), [10 tiêu chí](../.codex-artifacts/support-separation-20261207/reports/acceptance.json), [DB assertions](../.codex-artifacts/support-separation-20261207/db-evidence/assertions.json), [logs](../.codex-artifacts/support-separation-20261207/logs/), [ảnh](../.codex-artifacts/support-separation-20261207/index.html).

Browser là Chromium context riêng, UI thực tại **http://localhost:5174**. Chỉ trong context kiểm thử, API được forward tới router QA `http://127.0.0.1:8031`; không gọi API production. Dùng tài khoản QA hợp lệ, không cookie/session Chrome cá nhân. Đây là **ảnh UI thật với dữ liệu QA**, không phải production hoặc mockup. Không dùng request `REQ-990F95B582EEBE16BD91` hay hồ sơ khách thật để nghiệm thu.

QA Order **21730**, case **14659**, Work Items **1587 (Mua hàng)** và **1588 (Kho VN)**, actual Admin **30847**, native operations giữ nguyên. Admin operations queue đúng là rỗng cho case này; task Mua hàng xuất hiện ở Admin All work. Queue Mua hàng dương tính và người thường bị chặn All đã được kiểm bằng native buyer trong backend tests, không gọi ảnh queue rỗng là bằng chứng nhân viên sales đã nhận việc.

Đã chạy UI: chưa tiếp nhận → claim → tab mine với 0 jobs → tạo Sales/VN song song → All → claim Sales → My work → upload chứng cứ QA → complete → source case nhận kết quả → mở work từ case/refresh/quay lại. Case vẫn verifying, VN pending. Chứng cứ upload là ảnh ứng dụng QA, không phải ảnh kiểm định hàng thật.

Snapshot trước/sau xác nhận: Order và buyer nguyên vẹn; ledger QA giữ nguyên bốn entries / 1.400.000đ từ run trước; không có refund trong case mới; chỉ một customer case trên Order mới, không Incident tự sinh; actor/timestamp/audit và kết quả/evidence được lưu. [Snapshot](../.codex-artifacts/support-separation-20261207/db-evidence/final.json).

| Test | Kết quả | Lớp kiểm thử và ghi chú |
|---|---|---|
| 01 — CSKH tiếp nhận | PASS | Browser + API + DB. Admin actual actor owns case, zero Work Item at intake. |
| 02 — Hồ sơ chưa có công việc | PASS | Browser + API. Owned case is listed immediately without creating a synthetic task. |
| 03 — CSKH giao Mua hàng | PASS | Browser + native staff backend tests. Admin sees sales task in All work; native sales queue membership proven by SupportFlexibleWorkTest. Admin operations queue is correctly empty, not disguised as sales queue. |
| 04 — Nhận việc | PASS | Browser + API + DB. Actual Admin claim appears in My work; case owner and Order buyer stay unchanged. |
| 05 — Trả kết quả | PASS | Browser + API + DB. Actual evidence, result and actor timestamp/audit; source case remains verifying. |
| 06 — Phối hợp song song | PASS | Browser + backend tests. Buyer and VN tasks created before either completes; independent work, no forced seven-step sequence. |
| 07 — Admin toàn quyền | PASS | Browser + backend tests. All work across departments with no implicit department filter; customer/incident lists remain distinct. |
| 08 — Nhân viên thường | PASS | Guarded MySQL backend tests. Native buyer queue/mine, global-view denial, forged query/payload and financial privacy checked by existing and new tests; no ordinary-employee browser login claimed. |
| 09 — Deep links | PASS | Browser. Standalone and compact work IDs survive refresh; source link opens exact case; old tab URLs redirect; filters restored. |
| 10 — Regression | PASS | Backend + frontend + browser. 429 backend + 76 frontend PASS; wallet/SePay/intake/incident regressions remain guarded tests, no real financial transaction in browser. |

## Responsive

Đã kiểm tra desktop 1440×900, laptop 1366×768 và mobile 390×844. Cả ba trang không có scroll ngang ở document trong kiểm tra; bảng/rail tab có scroll cục bộ theo thiết kế. Bộ lọc Work thu gọn và có thể mở lại. Modal Work có vùng nội dung cuộn trong viewport, nút đóng trong viewport:

| Viewport | Modal thực tế | Kết quả |
|---|---|---|
| 1440×900 | 980.0×828.0px | PASS |
| 1366×768 | 980.0×706.5px | PASS |
| 390×844 | 376.0×810.2px | PASS |

[Đo modal](../.codex-artifacts/support-separation-20261207/reports/layout-metrics.json) · [Đo các trang](../.codex-artifacts/support-separation-20261207/reports/page-layout-metrics.json). Không có pageerror trong luồng QA. Một lượt harness gặp lỗi cleanup khi route.fetch còn chạy; đã sửa handler và chờ bảng Incident tải xong rồi chạy lại, không thay code ứng dụng để che lỗi.

## Files thay đổi

13 source/test files, cộng báo cáo này và evidence:

- `admin-panel/src/pages/support-center/CustomerCaseWorkspace.tsx`.
- `admin-panel/src/pages/support-center/CustomerSupportList.tsx`.
- `admin-panel/src/pages/support-center/assigned-work.css`.
- `admin-panel/tests/supportRedesign.test.tsx`.
- `admin-panel/tests/supportSuperAdmin.test.tsx`.
- `logistics-backend/tests/Feature/SupportFlexibleWorkTest.php`.
- `admin-panel/src/pages/support-center/AssignedWorkInbox.tsx`.
- `admin-panel/src/pages/support-center/api.ts`.
- `admin-panel/src/pages/support-center/index.tsx`.
- `admin-panel/tests/supportCenter.test.tsx`.
- `logistics-backend/app/Http/Controllers/AssignedSupportWorkController.php`.
- `logistics-backend/app/Http/Controllers/SupportCaseController.php`.
- `logistics-backend/app/Services/Support/SupportWorkAccess.php`.

[Danh sách file](../.codex-artifacts/support-separation-20261207/reports/changed-files.json) · [Đối chiếu baseline](../.codex-artifacts/support-separation-20261207/reports/source-preservation.json).

## Giới hạn và ảnh hưởng

Không phát hiện lỗi chưa khắc phục trong phạm vi tách ba trang qua các kiểm tra trên. Source/background pending changes của người dùng được giữ nguyên. Không đổi buyer/cọc/VIP/risk/tỷ giá/order self-cancel/shop/kho/vận chuyển/wallet/SePay/Incident workflow. Không reset source hoặc DB; không commit/push.

Bộ phận requester hiển thị từ profile hiện tại và được ghi nhãn rõ; không có backfill bộ phận lịch sử. Department queue dùng native department thật; QA role là ngữ cảnh audit, không phải đổi danh tính. Tài khoản nhân viên thường kiểm bằng automated tests, không tạo ảnh giả staff-browser.

Nghiệm thu này dành cho **tách UI/phạm vi/điều hướng**. Không thay thế nghiệm thu các nhánh nghiệp vụ Support E2E còn BLOCKED/NOT TESTED từ báo cáo trước. Router QA riêng đã dừng; Admin localhost:5174 và Chrome cá nhân vẫn giữ nguyên. Private runtime/credentials không nằm trong evidence công khai.
