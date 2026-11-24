# Issue phát sinh trong quá trình sửa (phát hiện bởi agent kiểm chứng)

### NEW-1. ReportsView filteredPayments bỏ các khoản thu trong kỳ của đơn tạo trước kỳ → "Thực thu" bị thiếu
- Verdict: CONFIRMED · Final severity: medium
- Location: vielimousine-child/admin-app/src/views/reports/ReportsView.vue (filteredPayments) — phát hiện ở CHECK-ADMA.md
- Fix area: admin-app

### NEW-2. Giới hạn đăng nhập theo username đếm cả lần thành công, chỉ khoá theo username → người ngoài có thể khoá tài khoản admin
- Verdict: CONFIRMED · Final severity: medium
- Location: vielimousine-child/inc/src/Http/Controllers/AuthController.php / Service/Auth — phát hiện ở CHECK-AUTH.md
- Fix area: backend-php

### NEW-3. Validator ghi null cho key nullable trong khi nhiều schema đánh dấu nullable cho cột NOT NULL (hệ quả của AUTH-1)
- Verdict: CONFIRMED · Final severity: medium
- Location: vielimousine-child/inc/src/Validation/Schemas/* (Hotel, Room, RoomPrice*, Surcharge*, TicketPrice*, Customer, Coupon*, Order) — CHECK-AUTH.md
- Fix area: backend-php

### NEW-4. Chuẩn hoá SĐT 84/+84 → 0 làm khách/đơn cũ lưu +84 không tra cứu được, findByPhone tạo trùng khách
- Verdict: CONFIRMED · Final severity: medium
- Location: vielimousine-child/inc/src/Repository/CustomerRepository.php, OrderLookupController.php — phát hiện ở CHECK-ORDER.md
- Fix area: backend-php

### NEW-5. NoShowSweep dừng cả lô khi một đơn lỗi
- Verdict: CONFIRMED · Final severity: low
- Location: vielimousine-child/inc/src/Cron/NoShowSweep.php — CHECK-ORDER.md
- Fix area: backend-php

### NEW-6. manual_discount được tin từ client: sales có thể giảm tới 100% dù không có báo giá; đơn 0đ tự đánh dấu đã thanh toán
- Verdict: CONFIRMED · Final severity: medium
- Location: vielimousine-child/inc/src/Service/Order/OrderService.php create() — phát hiện ở CHECK-COUPON.md
- Fix area: backend-php

### NEW-7. OrderRepository::findActiveByBookingQuoteId quét bảng order dưới row lock → chặn mọi insert đơn (kể cả checkout public) đến khi chuyển báo giá commit
- Verdict: CONFIRMED · Final severity: medium
- Location: vielimousine-child/inc/src/Repository/OrderRepository.php — CHECK-COUPON.md
- Fix area: backend-php

### NEW-8. Tạo đơn kèm draft_id xoá nháp của nhân viên khác không kiểm tra quyền sở hữu
- Verdict: CONFIRMED · Final severity: medium
- Location: vielimousine-child/inc/src/Http/Controllers/OrderController.php — CHECK-COUPON.md (đã sửa bởi agent kiểm chứng)
- Fix area: backend-php

### NEW-9. Tiền khách trả qua link báo giá SAU khi báo giá đã chuyển thành đơn (đơn đã xác nhận) không được ghi vào đơn
- Verdict: CONFIRMED · Final severity: medium
- Location: vielimousine-child/inc/src/Service/BookingQuote/BookingQuotePaymentService.php (accept path) ↔ OrderService::creditQuotePaymentsInTx — CHECK-BEFINAL.md
- Fix area: backend-php
