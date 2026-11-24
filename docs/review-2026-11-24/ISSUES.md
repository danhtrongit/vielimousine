# Nhật ký issue — Email thanh toán + Review toàn dự án (2026-11-24)

**Nhánh:** `feat/payment-email-full-review`
**Mục tiêu:** hoàn thiện email thông báo khi khách thanh toán; review toàn bộ dự án (logic, bảo mật, dữ liệu, UX/UI) và xử lý hết mọi issue mức **high** và **medium**.

## Quy trình

1. **Review:** 9 reviewer chạy qua cascade (Gemini), mỗi reviewer phụ trách một mảng: PAY, ORD, BQ, PRC, AUTH, DATA, PUB, ADM1, ADM2. Báo cáo gốc nằm ở `raw/<MẢNG>.md`.
2. **Xác minh:** mỗi finding high/medium được đọc lại đúng `file:line` để loại false-positive.
3. **Sửa:** chia theo cụm file không chồng nhau.
4. **Kiểm chứng:** chạy typecheck (vue-tsc), vitest, unit test PHP, rồi review lại vòng sau.

## Mức độ

- **high:** sai tiền/giá/tồn kho, mất hoặc hỏng dữ liệu, lỗ hổng bảo mật/phân quyền, luồng chính hỏng.
- **medium:** sai ở edge-case thực tế, thiếu validation, lỗi UX gây nhầm lẫn hoặc chặn người dùng, thiếu trạng thái loading/lỗi, lỗi a11y/responsive đáng kể.
- **low:** chi tiết nhỏ (ghi nhận, không bắt buộc sửa).

## Trạng thái

`OPEN` · `FIXED` · `REJECTED` (false-positive, kèm lý do) · `WONTFIX-LOW`

---

## Baseline (trước khi sửa)

- admin-app: `vue-tsc` OK, vitest 32/32 pass
- public-app: `vue-tsc` OK
- PHP unit (`inc/tests/unit/*.php`): 13/13 file pass

---

## Tính năng: Email thông báo khi khách thanh toán

Báo cáo điều tra đầy đủ: `raw/payment-email-investigation.md`. Spec triển khai: `raw/TASK-payment-email.md`.

| ID | Mức | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|
| FEAT-1 | high | Thanh toán báo giá (mã CK `VQ*`) không phát hook và không gửi email nào, nên admin không biết khách đã trả tiền | `Service/BookingQuote/BookingQuotePaymentService.php:89-240`, `SepayWebhook.php:131-138` | FIXED |
| FEAT-2 | high | Email thanh toán đơn hàng chỉ được đưa vào hàng đợi WP-cron; webhook SePay là request server-to-server nên cron có thể không chạy, email bị kẹt | `OrderEmailService.php:101` | FIXED |
| FEAT-3 | medium | Không bao giờ retry vì `MailService::send` trả `false` chứ không ném exception; khi retry lại gửi trùng email admin | `OrderEmailService.php:134`, `MailService.php:48-58` | FIXED |
| FEAT-4 | high | Tiền vào cần kiểm tra tay (lệch số tiền, sai tài khoản, không khớp đơn, đơn đã huỷ) không báo cho ai | `SepayWebhook.php:150-176` | FIXED |
| FEAT-5 | medium | Nội dung template tuỳ chỉnh bị bỏ qua với các template tên có gạch ngang (`admin_paid`, …) do lệch khoá | `OrderEmailService.php:215`, `TemplateRenderer.php:21-26` | FIXED |

**Kết quả:** đã triển khai `QuoteEmailService` (email admin + khách khi báo giá được thanh toán), `PaymentReviewNotifier` (cảnh báo admin khi tiền vào chưa khớp), `EmailQueue` (spawn_cron sau khi xếp hàng, retry tối đa 3 lần chỉ cho nhóm người nhận gửi lỗi), 3 template mới (`admin-quote-paid`, `quote-paid`, `admin-payment-review`) bật mặc định và có thể bật/tắt trong Cài đặt. Kiểm chứng độc lập: `raw/CHECK-PAYMAIL.md` (14/14 file unit test PHP pass, vitest pass).

**Low còn lại (ghi nhận):** email có thể trễ tối đa 1 chu kỳ cron nếu cron khác đang chạy (khuyến nghị dùng cron thật của server); log mail của báo giá lưu quote id vào cột order id; mọi giao dịch chuyển khoản không khớp đều gửi cảnh báo (có thể nhiều).

**Cần kiểm tra trên production (không xác minh được từ code):** giá trị `vie_email_settings.templates.admin_paid.enabled`, `DISABLE_WP_CRON`/cron thật, các event `vie_send_order_email` bị kẹt.

---

## Kết quả cuối (2026-11-24)

- **Tổng issue đã xác minh:** 212.
  - High: 16, gồm 15 FIXED và 1 trùng gốc.
  - Medium: 83, gồm 82 FIXED và 1 trùng gốc.
  - Low: 113, phần lớn ghi nhận, 25 đã sửa kèm.
- **Không còn issue high hoặc medium nào ở trạng thái OPEN hay PARTIAL.** Mỗi gói sửa đều được một agent khác với agent sửa kiểm chứng độc lập (`raw/CHECK-*.md`).
- **Đã chạy 2 vòng review:**
  - Vòng 1 review 10 mảng.
  - Vòng 2 review hồi quy trên toàn bộ diff (admin, public, backend).
- **Kiểm tra cuối:**
  - PHP unit: 32/32 file pass (baseline là 13 file).
  - `php -l` sạch trên mọi file PHP đã đổi.
  - admin-app: `vue-tsc` OK, vitest 26 file / 92 test pass.
  - public-app: `vue-tsc` OK, `node --test` 3/3 pass.
  - `dist/` của cả 2 app đã build lại.

**Việc cần làm trên production sau khi deploy:**
1. Vào Cài đặt → Email, kiểm tra người nhận admin và các template `admin_quote_paid`, `quote_paid`, `admin_payment_review` (mặc định bật).
2. Nên dùng cron thật của server (`DISABLE_WP_CRON` cùng crontab gọi `wp-cron.php` mỗi phút). `spawn_cron` chỉ là cơ chế dự phòng.
3. Các migration một lần tự chạy ở request admin đầu tiên. Kiểm tra trong `wp_options` thấy giá trị `done`:
   - chuẩn hoá số điện thoại;
   - cột `booking_quote_id` (`vie_order_booking_quote_id_v1`);
   - backfill `vie_order_booking_quote_id_backfill_v1`.
4. Thử một giao dịch SePay thật cho cả báo giá (`VQ…`) và đơn hàng (`VIE…`), xác nhận admin và khách đều nhận được email.

---

## Danh sách issue (đã xác minh)

Nguồn: `raw/<MẢNG>.md` (reviewer) → `raw/<MẢNG>.verified.md` (verifier đọc lại code). Mức độ dưới đây là **mức sau xác minh**.

Trạng thái: `OPEN` · `FIXED` · `REJECTED` (false-positive) · `DUP X` (trùng gốc với X) · `LOW` (mức thấp, ghi nhận) · `FIXED-LOW`.


### Tổng hợp

| Mảng | High | Medium | Low |
|---|---|---|---|
| PAY — Thanh toán / webhook / email / cron | 0 | 7 | 8 |
| ORD — Vòng đời đơn hàng | 2 | 4 | 10 |
| BQ — Báo giá (booking quote) | 1 | 6 | 7 |
| PRC — Giá / coupon / khách sạn | 0 | 7 | 7 |
| AUTH — Xác thực / phân quyền / HTTP | 2 | 9 | 7 |
| DATA — Dữ liệu / backup / hoá đơn / báo cáo | 2 | 4 | 8 |
| PUBA — Public SPA đặt phòng | 3 | 8 | 7 |
| PUBB — Trang public render server | 0 | 2 | 14 |
| ADM1 — Admin: đơn/thanh toán/báo giá/báo cáo | 0 | 13 | 10 |
| ADM2 — Admin: cấu hình/khung/auth | 1 | 3 | 19 |
| NEW — Phát sinh trong quá trình sửa | 0 | 8 | 1 |
| R2-ADMIN — Review hồi quy vòng 2 — admin-app | 1 | 3 | 2 |
| R2-PUBLIC — Review hồi quy vòng 2 — public/theme/email | 0 | 2 | 4 |
| R2-BACKEND — Review hồi quy vòng 2 — backend | 0 | 3 | 4 |

### PAY — Thanh toán / webhook / email / cron

| ID | Mức | Xác minh | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|---|
| PAY-1 | medium | ADJUSTED | Missing row lock on vie_order in PaymentLedger/SepayWebhook (over-payment, payment on cancelled order, duplicate ORDER_CONFIRMED) | `Service/Payment/PaymentLedger.php:48-99 (recordInTx), Service/Payment/SepayWebhook.php processOrder (findByCode + `$amount > $remaining` che` | FIXED |
| PAY-4 | medium | ADJUSTED | Manual payment entries: created_by lost, refund/void not capped, paid_at not defaulted | `Http/Controllers/PaymentLogController.php:50-68; Validation/Schemas/PaymentEntryValidation.php:8-20; Service/Payment/PaymentService.php:21-3` | FIXED |
| PAY-5 | medium | ADJUSTED | Full refund leaves payment_status `pending`; stale paid_at; cancel() silently clamps refund_amount | `Service/Payment/PaymentLedger.php:84-96,178-191; Http/Controllers/OrderActionController.php:200-217; Service/Order/OrderService.php:~309-310` | FIXED |
| PAY-6 | medium | DUPLICATE | Lookup/checkout/webhook accept payments on no_show/cancelled orders | `OrderLookupController.php:88-97; PublicOrderController.php:119-123; SepayWebhook.php processOrder (only `cancelled` -> review)` | FIXED |
| PAY-8 | medium | ADJUSTED | SecuritySweep compares UTC gmdate() with local-time activity_log.created_at | `Cron/SecuritySweep.php:20 (`gmdate`), Repository/ActivityLogRepository.php:66 (`current_time('mysql')` = site local time)` | FIXED |
| PAY-9 | medium | CONFIRMED | NoShowSweep marks 0-VND (payment_status=paid) pending orders no_show | `Cron/NoShowSweep.php:24-36,50-58; Service/Order/OrderService.php:187-194` | FIXED |
| PAY-11 | medium | CONFIRMED | OrderEmailService never subscribes to ORDER_COMPLETED | `Email/OrderEmailService.php register() (~55-65) and dispatchScheduled() switch (~116-133); Service/Order/OrderService.php:481` | FIXED |
| PAY-14 | medium | CONFIRMED | unit_label saved as 'đêm' -> emails render "× N đêm"; description counts line items | `Service/Order/OrderService.php:230-231; Email/OrderEmailService.php:447 and buildOrderDescription (~482-495); Email/Templates/_partials.php:` | FIXED |
| PAY-2 | low | ADJUSTED | Concurrent duplicate SePay webhooks / sweep retries bypass idempotency while event status is `pending` | `Service/Payment/SepayWebhook.php:55-66; Repository/SepayWebhookEventRepository.php `pending()` (`updated_at <= UTC_TIMESTAMP()`, no age thre` | LOW |
| PAY-3 | low | ADJUSTED | SepayWebhook ignores `vie_sepay_enabled` | `Service/Payment/SepayWebhook.php:31-38; Service/Settings/SepaySettings.php:8-10` | LOW |
| PAY-7 | low | REJECTED | ordersDetailedExport payment aggregation fails under ONLY_FULL_GROUP_BY / ignores refund+void | `Http/Controllers/ReportsController.php ~248-268` | REJECTED |
| PAY-10 | low | UNVERIFIED-LOW | TokenCleanup compares local-time columns against NOW() | `vielimousine-child/inc/src/Cron/TokenCleanup.php:13-25` | LOW |
| PAY-12 | low | ADJUSTED | doOrderCreated sends "Chờ thanh toán" even for already-paid/0-VND orders | `Email/OrderEmailService.php doOrderCreated (~147-154)` | LOW |
| PAY-13 | low | ADJUSTED | Async reload uses latest order state; duplicate paid+confirmed emails | `Email/OrderEmailService.php dispatchScheduled/doPaymentLogged (~111,156-168); Email/Templates/paid.php:6-9, partial.php` | LOW |
| PAY-15 | low | ADJUSTED | Money::vnd(0) truthy "0 ₫" -> zero refund/penalty/cost rows rendered | `Email/Templates/cancelled.php:4-22; Email/Templates/_partials.php:57-68,89-92; Email/OrderEmailService.php:546-566` | LOW |
| PAY-16 | low | UNVERIFIED-LOW | MailService::send never captures wp_mail_failed; Fixtures::sampleOrder incomplete | `Email/MailService.php:46-57, Email/Fixtures.php:13-90` | LOW |
| PAY-17 | low | UNVERIFIED-LOW | Unescaped money fields, missing html_entity_decode, incomplete partial.php | `Email/Templates/_partials.php:82-98, Email/OrderEmailService.php:422-423,455, Email/Templates/partial.php:1-12` | LOW |

### ORD — Vòng đời đơn hàng

| ID | Mức | Xác minh | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|---|
| ORD-1 | high | CONFIRMED | Transitioning a `pending` order to `no_show` never releases locked room stock | `Service/Order/OrderService.php:432-489 (transition), Cron/NoShowSweep.php:36-81` | FIXED |
| ORD-6 | high | DUPLICATE | `vie_sales` users can spoof or reassign `sales_user_id` on order creation and update | `Http/Controllers/OrderController.php:86-162; Validation/Schemas/OrderValidation.php:60; Validation/Schemas/OrderCreateValidation.php:17` | FIXED |
| ORD-11 | high | CONFIRMED | Multi-item orders validate coupons against only the first item | `Service/Order/OrderService.php:89-108,204-223; Service/Coupon/CouponService.php:80-105` | FIXED |
| ORD-9 | medium | ADJUSTED | `OrderService::cancel()` never releases coupon usage | `Service/Order/OrderService.php:298-424; Service/Coupon/CouponService.php:131-143; Repository/CouponRepository.php:129-143` | FIXED |
| ORD-10 | medium | ADJUSTED | Lookup exposes live payment QR for cancelled/no_show orders; checkout allows `no_show` | `Http/Controllers/OrderLookupController.php:88-97; Http/Controllers/PublicOrderController.php:119` | FIXED |
| ORD-14 | medium | CONFIRMED | `CustomerController` skips phone normalization; allows deleting customers referenced by orders | `Http/Controllers/CustomerController.php:43-91; Repository/CustomerRepository.php:92-98; Validation/Schemas/CustomerValidation.php:10,24` | FIXED |
| ORD-15 | medium | CONFIRMED | `HotelDeleteService::delete()` leaves the linked WP `hotel` post published | `Service/Hotel/HotelDeleteService.php:30-109; Service/Hotel/HotelSyncService.php:95-179` | FIXED |
| ORD-2 | low | ADJUSTED | `OrderStateMachine` forbids `confirmed -> no_show` transition | `Service/Order/OrderStateMachine.php:8-14` | LOW |
| ORD-3 | low | ADJUSTED | `OrderCodeGenerator::next()` duplicate daily sequence numbers / counter reset after 9,999 | `Service/Order/OrderCodeGenerator.php:24-53` | LOW |
| ORD-4 | low | REJECTED | Draft orders leak into `OrderRepository::all()` / `GET /orders` listings | `Repository/OrderRepository.php:109-128; admin-app/src/views/orders/OrderListView.vue:156` | REJECTED |
| ORD-5 | low | ADJUSTED | `OrderController::update()/show()/destroy()` do not guard against `status = 'draft'` | `Http/Controllers/OrderController.php:65-84,145-187` | LOW |
| ORD-7 | low | ADJUSTED | Updating `cost_total` via `PUT /orders/{id}` leaves `profit_total` stale and writes no activity log | `Http/Controllers/OrderController.php:145-162; admin-app/src/views/orders/OrderDetailView.vue:258-270` | LOW |
| ORD-8 | low | ADJUSTED | Updating customer phone on `PUT /orders/{id}` skips normalization and `customer_id` re-link | `Http/Controllers/OrderController.php:145-162; Validation/Schemas/OrderValidation.php:52 (`phone` rule allows spaces); Http/Controllers/Order` | LOW |
| ORD-12 | low | ADJUSTED | `OrderService::cancel()` reads `paid_amount` outside the transaction and silently clamps over-refunds | `Service/Order/OrderService.php:298-405` | LOW |
| ORD-13 | low | ADJUSTED | `sendCheckinCode()` overwrites `checkin_code` before the email succeeds; allows `no_show` | `Http/Controllers/OrderActionController.php:123-163` | LOW |
| ORD-16 | low | ADJUSTED | `CustomerRepository` `has_vat` filter compares `vat_tax_code` against 1/0 | `Repository/CustomerRepository.php:48; Repository/AbstractRepository.php:201-207` | LOW |
| ORD-17 | low | UNVERIFIED-LOW | Hotel and room names not HTML-entity decoded in order aggregates / lookup | `vielimousine-child/inc/src/Repository/OrderRepository.php:149-168, vielimousine-child/inc/src/Http/Controllers/OrderLookupController.php:68-` | LOW |
| ORD-18 | low | UNVERIFIED-LOW | Validation schema mismatches (`OrderItemValidation` `night,day`; combo pickup/dropoff cross-validation missing) | `vielimousine-child/inc/src/Validation/Schemas/OrderItemValidation.php:15, vielimousine-child/inc/src/Validation/Schemas/OrderCreateValidatio` | LOW |

### BQ — Báo giá (booking quote)

| ID | Mức | Xác minh | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|---|
| BQ-4 | high | CONFIRMED | Quote -> order draft drops manual discount and paid amount; no dedup | `Service/BookingQuote/BookingQuoteService.php:199-269; Service/Order/OrderService.php:87-105,179` | FIXED |
| BQ-3 | medium | CONFIRMED | all() misclassifies expired quotes with pending payment review; no payment_review/customer_id filters | `Repository/BookingQuoteRepository.php:111-126; Service/BookingQuote/BookingQuotePolicy.php:15-20` | FIXED |
| BQ-5 | medium | ADJUSTED | orderDraftPayload drops customer_id, uses first item only, overwrites sales_user_id | `Service/BookingQuote/BookingQuoteService.php:199-247; Http/Controllers/BookingQuoteController.php:101-103; Service/Order/OrderDraftService.p` | FIXED |
| BQ-6 | medium | ADJUSTED | No way to resolve payment_review; extra receipt downgrades paid status | `Service/BookingQuote/BookingQuotePaymentService.php:177-196; Service/BookingQuote/BookingQuotePolicy.php:25-35,64-67` | FIXED |
| BQ-10 | medium | CONFIRMED | revoke() allows revoking paid quotes | `Service/BookingQuote/BookingQuoteService.php:160-176` | FIXED |
| BQ-12 | medium | CONFIRMED | Draft ops enforce strict pricing; duplicate of expired quote can fail; stale lines when items cleared | `Service/BookingQuote/BookingQuoteService.php:81,118,179-190,393-398,408-413` | FIXED |
| BQ-14 | medium | CONFIRMED | processWebhook never extracts VQ code from content; findByInvoice outside try | `Service/BookingQuote/BookingQuotePaymentService.php:94-97,122; Service/Payment/SepayWebhook.php:115-131` | FIXED |
| BQ-2 | low | ADJUSTED | Unformatted boolean `payment_review` in create() | `Repository/BookingQuoteRepository.php:240; Service/BookingQuote/BookingQuoteService.php:85` | FIXED |
| BQ-7 | low | ADJUSTED | publicView returns brand null / unnormalized items, crashing public page | `Service/BookingQuote/BookingQuoteService.php:146,275,281-318` | FIXED |
| BQ-8 | low | ADJUSTED | ticket_count uses seatCount rather than billableSeats | `Service/BookingQuote/BookingQuoteService.php:431,480-485; Service/Pricing/TicketCalculator.php:37-38` | FIXED |
| BQ-9 | low | ADJUSTED | pricing_snapshot stripped wholesale for vie_sales; orderDraft leaks cost/profit | `Service/BookingQuote/BookingQuoteService.php:486-490; Http/Controllers/BookingQuoteController.php:101-104` | FIXED |
| BQ-11 | low | ADJUSTED | updateDraft/duplicate always re-apply customerSnapshot | `Service/BookingQuote/BookingQuoteService.php:115-118,179-190,328-348` | FIXED |
| BQ-13 | low | ADJUSTED | reprice ignores stock/is_active; validation misses 30-night cap, customer_phone at publish, URL checks | `Service/BookingQuote/BookingQuoteService.php:407; Validation/Schemas/BookingQuoteValidation.php:183-190` | FIXED |
| BQ-15 | low | UNVERIFIED-LOW | BookingQuotePage uppercase id, CSP nonce, img-src (UNVERIFIED-LOW) | `Frontend/BookingQuotePage.php:59-64,92-96` | LOW |
| BQ-1 | n | REJECTED | Backticked `lines`/`items` break dbDelta upgrades | `Schema/BookingQuoteSchema.php:37-38` | REJECTED |

### PRC — Giá / coupon / khách sạn

| ID | Mức | Xác minh | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|---|
| PRC-6 | high | DUPLICATE | PublicRoomPriceController::index() paginates all rooms and drops prices past 500 rows | `inc/src/Http/Controllers/PublicRoomPriceController.php:71-97` | DUP AUTH-13 |
| PRC-2 | medium | ADJUSTED | Per-email coupon limit: race, email optional/unnormalized, cancelled orders counted | `inc/src/Service/Coupon/CouponService.php:64-70, 132-155; inc/src/Validation/Schemas/PublicOrderValidation.php:14` | FIXED |
| PRC-3 | medium | CONFIRMED | CouponService::validate() skips hotel/room/booking_type restrictions on null context and never enforces sales_only | `inc/src/Service/Coupon/CouponService.php:72-85; callers inc/src/Service/Order/OrderService.php:93, public-app/src/components/InlineCheckout.` | FIXED |
| PRC-5 | medium | ADJUSTED | quote() ignores room/hotel is_active and allows a 0 VND combo ticket | `inc/src/Service/Pricing/PriceCalculator.php:35-36, 62, 152; inc/src/Service/Pricing/TicketCalculator.php:72-89; inc/src/Http/Controllers/Hot` | FIXED |
| PRC-7 | medium | ADJUSTED | ChildPolicy booking-wide childIndex misaligned for multi-room; unmatched payable child charged 0 | `inc/src/Service/Pricing/ChildPolicy.php:28-50; inc/src/Service/Pricing/SurchargeCalculator.php:31-45, 84-100` | FIXED |
| PRC-8 | medium | DUPLICATE | Missing cross-field validation on room capacities and surcharge ranges | `inc/src/Validation/Schemas/RoomValidation.php:14-46; inc/src/Validation/Schemas/SurchargeValidation.php:12-34` | DUP AUTH-17 |
| PRC-9 | medium | ADJUSTED | Coupon CRUD cross-field validation, and coupon valid_to/valid_from timezone handling | `admin-app/src/views/coupons/CouponDetailView.vue:58-69; admin-app/src/views/coupons/CouponBulkView.vue:72-74; inc/src/Validation/Schemas/Cou` | FIXED |
| PRC-10 | medium | ADJUSTED | Orphaned records on room/surcharge/coupon delete and hotel post resurrection | `inc/src/Http/Controllers/RoomController.php:99-111; inc/src/Http/Controllers/SurchargeController.php:74-86; inc/src/Http/Controllers/CouponC` | FIXED |
| PRC-11 | medium | CONFIRMED | HotelController::store() does not push fields to the WP post; thumbnail removal is not synced | `inc/src/Http/Controllers/HotelController.php:58-70; inc/src/Service/Hotel/HotelSyncService.php:28-47, 84-86, 124-126` | FIXED |
| PRC-1 | low | ADJUSTED | PricingCellsService::save() overwrites untouched fields with zeros | `inc/src/Service/Pricing/PricingCellsService.php:38-73, 90-171` | FIXED |
| PRC-4 | low | ADJUSTED | child_ticket_subtotal subtracts raw adults instead of effective adults | `inc/src/Service/Pricing/PriceCalculator.php:62-64` | LOW |
| PRC-12 | low | ADJUSTED | POST /coupons/validate leaks the full coupon record; POST /coupon-usage bypasses used_count | `inc/src/Http/Controllers/CouponActionController.php:32-43; inc/src/Service/Coupon/CouponService.php:87-104; inc/src/Http/Controllers/CouponU` | LOW |
| PRC-13 | low | ADJUSTED | POST /quote ignores coupon_code and allows past check-in dates | `inc/src/Service/Pricing/PriceCalculator.php:154-158; inc/src/Validation/Schemas/QuoteValidation.php:12-45; inc/src/Validation/Schemas/Public` | LOW |
| PRC-14 | low | ADJUSTED | BookingQuoteValidation: route_id, max nights, deposit percent > 100, HTTP image URLs | `inc/src/Validation/Schemas/BookingQuoteValidation.php:157-173, 280-365` | LOW |
| PRC-15 | low | ADJUSTED | Weekday validation, matrix range, duplicate-key 500s in price CRUD | `inc/src/Validation/Schemas/SurchargePriceBulkValidation.php:16, 23-48; inc/src/Validation/Schemas/TicketPriceBulkValidation.php:17; inc/src/` | LOW |
| PRC-16 | low | UNVERIFIED-LOW | Inconsistent VND integer vs float validation and unrounded percentage coupon discount | `inc/src/Service/Coupon/CouponService.php:106-121; inc/src/Validation/Schemas/RoomValidation.php:17-18; inc/src/Validation/Schemas/RoomPriceV` | LOW |

### AUTH — Xác thực / phân quyền / HTTP

| ID | Mức | Xác minh | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|---|
| AUTH-7 | high | CONFIRMED | cancel() lets vie_sales record refunds without vie_manage_payments | `vielimousine-child/inc/src/Http/Controllers/OrderActionController.php:195-216; Http/RestRouter.php:199-203; Service/Order/OrderService.php:3` | FIXED |
| AUTH-8 | high | CONFIRMED | GET /reports/orders-export exposes all-order PII and payments to vie_hotel_manager | `vielimousine-child/inc/src/Http/RestRouter.php:309-313; Http/Controllers/ReportsController.php:123-342; Service/Auth/RoleInstaller.php:19-23` | FIXED |
| AUTH-1 | medium | ADJUSTED | Validator drops null/'' on nullable fields, so optional fields cannot be cleared | `vielimousine-child/inc/src/Support/Validator.php:77-79` | FIXED |
| AUTH-4 | medium | CONFIRMED | RoleInstaller::install() runs on every request | `vielimousine-child/inc/src/Plugin.php:11, Service/Auth/RoleInstaller.php:58-150` | FIXED |
| AUTH-6 | medium | ADJUSTED | vie_sales can set sales_user_id / partner_payment_status / voucher_code / internal_note via order create/update | `vielimousine-child/inc/src/Http/Controllers/OrderController.php:86-116,145-162; Validation/Schemas/OrderValidation.php:60-66; OrderCreateVal` | FIXED |
| AUTH-10 | medium | ADJUSTED | Login accepts any WP user; refresh tokens survive password/role change and deletion | `vielimousine-child/inc/src/Http/Controllers/UserController.php:111-237; Service/Auth/AuthService.php:21-46,120-133; Service/Auth/TokenServic` | FIXED |
| AUTH-11 | medium | ADJUSTED | No synchronous rate limiting on /auth/login and /auth/refresh | `vielimousine-child/inc/src/Http/Controllers/AuthController.php:21-83; Cron/SecuritySweep.php:9-10,58-64; Http/RateLimiter.php:33` | FIXED |
| AUTH-12 | medium | CONFIRMED | PublicOrderController rate limiter uses raw REMOTE_ADDR and refreshes TTL on each allowed request | `vielimousine-child/inc/src/Http/Controllers/PublicOrderController.php:26-35,143-152` | FIXED |
| AUTH-13 | medium | ADJUSTED | PublicRoomPriceController queries all rooms unfiltered, truncates at 500 rows, no rate limit | `vielimousine-child/inc/src/Http/Controllers/PublicRoomPriceController.php:71-96` | FIXED |
| AUTH-14 | medium | CONFIRMED | Raw exception messages returned in HTTP 500/422 responses | `Controllers QuoteInquiryController.php:73-77 (public, unauthenticated), CouponBulkController.php:42-46, InvoiceController.php:140-144, Prici` | FIXED |
| AUTH-16 | medium | CONFIRMED | Invoice data/pdf assign permanent invoice numbers to draft/cancelled orders | `vielimousine-child/inc/src/Http/Controllers/InvoiceController.php:22-100,172-190; Service/Invoice/InvoiceService.php:32-70` | FIXED |
| AUTH-2 | low | ADJUSTED | Validator copies unvalidated nested keys into validated() when parent array rule is combined with child rules | `vielimousine-child/inc/src/Support/Validator.php:98-99` | LOW |
| AUTH-3 | low | ADJUSTED | validateInt accepts floats / decimal strings / scientific notation | `vielimousine-child/inc/src/Support/Validator.php:145-152` | LOW |
| AUTH-5 | low | ADJUSTED | Logout logs actor 0 and clears refresh cookie with different Secure/SameSite attributes | `vielimousine-child/inc/src/Http/Controllers/AuthController.php:85-97,158-176; Service/Auth/AuthService.php:48-52` | LOW |
| AUTH-9 | low | ADJUSTED | TypeError (HTTP 500) in 18 store/update actions when body is empty/non-JSON | `Controllers: OrderController.php:152; CouponController.php:40,62; CouponUsageController.php:28; CustomerController.php:45,67; HotelControlle` | LOW |
| AUTH-15 | low | ADJUSTED | TokenController exposes token hash and hard-deletes tokens without audit | `vielimousine-child/inc/src/Http/Controllers/TokenController.php:12-48; Http/RestRouter.php:193` | LOW |
| AUTH-17 | low | ADJUSTED | Validation schema gaps (Hotel/Coupon/Room/Surcharge, validateAfter) | `Validation/Schemas/HotelValidation.php:11,38; CouponValidation.php:8-49; RoomValidation.php; SurchargeValidation.php; Support/Validator.php:` | FIXED |
| AUTH-18 | low | UNVERIFIED-LOW | PricingMatrixController no range cap; refreshCookiePath hardcodes /wp-json/ | `vielimousine-child/inc/src/Http/Controllers/PricingMatrixController.php:14-44, vielimousine-child/inc/src/Service/Settings/AuthSettings.php:` | LOW |

### DATA — Dữ liệu / backup / hoá đơn / báo cáo

| ID | Mức | Xác minh | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|---|
| DATA-9 | high | CONFIRMED | InvoiceService::getOrAssignNumber holds `LOCK TABLES vie_order WRITE` while touching wp_options | `vielimousine-child/inc/src/Service/Invoice/InvoiceService.php:45-69; Service/Settings/InvoiceSettings.php:119-150` | FIXED |
| DATA-10 | high | CONFIRMED | Tax invoice template miscalculates reverse VAT and shows totals that do not add up | `vielimousine-child/inc/templates/invoice/tax-invoice.php:20-32, 177-184 (and 167 for unit)` | FIXED |
| DATA-11 | high | DUPLICATE | ReportsController lacks ownership scoping, exposing all orders to users without `vie_view_all_orders` | `vielimousine-child/inc/src/Http/RestRouter.php:304-313; Http/Controllers/ReportsController.php:123-342` | FIXED |
| DATA-2 | medium | ADJUSTED | Restore does not reset schema version / one-shot migration options | `vielimousine-child/inc/src/Service/Backup/BackupService.php:131-205; Schema/SchemaManager.php:44-102 (skip logic at 61-63; one-shot migratio` | FIXED |
| DATA-3 | medium | ADJUSTED | Auto-snapshot before cross-prefix restore is empty | `vielimousine-child/inc/src/Http/Controllers/BackupController.php:51-57; Service/Backup/BackupService.php:137-141 (translateViePrefix), 20-21` | FIXED |
| DATA-8 | medium | CONFIRMED | `AbstractRepository::update()` ignores `$wpdb->update()` failure | `vielimousine-child/inc/src/Repository/AbstractRepository.php:136` | FIXED |
| DATA-13 | medium | CONFIRMED | Report revenue ignores order-level discount; export repeats order-level totals on every item row | `vielimousine-child/inc/src/Http/Controllers/ReportsController.php:61-95, 203-205, 298-301` | FIXED |
| DATA-1 | low | ADJUSTED | Database restore returns HTTP 200 even when SQL fails mid-restore | `vielimousine-child/inc/src/Http/Controllers/BackupController.php:64-66; Service/Backup/BackupService.php:180-204` | LOW |
| DATA-4 | low | ADJUSTED | Restore allowlist bypass via unquoted non-vie tables in INSERT...SELECT / CREATE TABLE...SELECT | `vielimousine-child/inc/src/Service/Backup/BackupService.php:147-179, 242-265` | LOW |
| DATA-5 | low | REJECTED | SepayWebhookEventSchema single-space `PRIMARY KEY (id)` breaks dbDelta | `vielimousine-child/inc/src/Schema/SepayWebhookEventSchema.php:25` | FIXED |
| DATA-6 | low | ADJUSTED | CustomerRepository `has_vat` compares VARCHAR `vat_tax_code` with 1/0 | `vielimousine-child/inc/src/Repository/CustomerRepository.php:48; Repository/AbstractRepository.php:201-207` | LOW |
| DATA-7 | low | ADJUSTED | `?q=` search silently ignored on four repositories | `vielimousine-child/inc/src/Repository/AbstractRepository.php:178-186; ActivityLogRepository.php:48-58; CouponUsageRepository.php:45-51; Paym` | LOW |
| DATA-12 | low | ADJUSTED | ReportsController filter parsing (empty strings, comma lists, created_by fallback) | `vielimousine-child/inc/src/Http/Controllers/ReportsController.php:57-78, 165-186` | LOW |
| DATA-14 | low | ADJUSTED | MediaService ignores re-encode failures, no GIF validation, JSON_CONTAINS on empty string, all delete errors mapped to 409 | `vielimousine-child/inc/src/Service/Media/MediaService.php:58-63, 119-146; Http/Controllers/MediaController.php:85-91` | LOW |
| DATA-15 | low | UNVERIFIED-LOW | EmailSettings::fromHeader() does not quote from_name; invalid emails silently dropped | `vielimousine-child/inc/src/Service/Settings/EmailSettings.php:77-86,141-147, vielimousine-child/inc/src/Service/Settings/InvoiceSettings.php` | LOW |
| DATA-16 | low | UNVERIFIED-LOW | Hotel names in invoice PDF / JSON preview not HTML-entity-decoded | `vielimousine-child/inc/src/Service/Invoice/InvoiceService.php:126-148, vielimousine-child/inc/src/Http/Controllers/InvoiceController.php:60-` | LOW |

### PUBA — Public SPA đặt phòng

| ID | Mức | Xác minh | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|---|
| PUBA-7 | high | CONFIRMED | Combo quote inquiries blocked by hidden pickup/dropoff validation | `vielimousine-child/public-app/src/components/InlineCheckout.vue:114-126,132-134,225-227,346,368` | FIXED |
| PUBA-8 | high | CONFIRMED | Enter in coupon input submits order without coupon; stale coupon UI | `vielimousine-child/public-app/src/components/InlineCheckout.vue:74-107,160,317,397-407 ; composables/useBookingState.ts:82-86` | FIXED |
| PUBA-9 | high | ADJUSTED | inquirySent and idemKey never reset in InlineCheckout | `vielimousine-child/public-app/src/components/InlineCheckout.vue:25,29,109-112,250,268-274` | FIXED |
| PUBA-1 | medium | ADJUSTED | Sold-out display in BookingWidget/MobileCta; MobileCta ignores coupon discount | `vielimousine-child/public-app/src/components/MobileCta.vue:11-15 (coupon part only)` | FIXED |
| PUBA-2 | medium | ADJUSTED | Quote API errors swallowed into priceChecked = true with blank prices and enabled buttons | `vielimousine-child/public-app/src/composables/useQuotes.ts:27-35 ; components/RoomCard.vue:89,239,244,248,275,284` | FIXED |
| PUBA-3 | medium | CONFIRMED | SearchBar allows checkout <= checkin and does not advance checkout | `vielimousine-child/public-app/src/components/SearchBar.vue:19-22,76-96 ; composables/useBookingState.ts:132-149` | FIXED |
| PUBA-4 | medium | CONFIRMED | Deep-link ?room_id= selects room without fetching quotes | `vielimousine-child/public-app/src/components/HotelDetailApp.vue:65-80` | FIXED |
| PUBA-11 | medium | CONFIRMED | OrderLookupController omits customer_email; SuccessApp always says email sent "đến số điện thoại" | `vielimousine-child/inc/src/Http/Controllers/OrderLookupController.php:99-122 ; public-app/src/components/SuccessApp.vue:288-293` | FIXED |
| PUBA-12 | medium | CONFIRMED | SuccessApp polling stops after 2 minutes while banner promises auto-update | `vielimousine-child/public-app/src/components/SuccessApp.vue:21,164,186-200,210-215,274` | FIXED |
| PUBA-15 | medium | CONFIRMED | Checkout inputs lack label association; aria-pressed on divs; lightbox a11y; 7px dots | `vielimousine-child/public-app/src/components/InlineCheckout.vue:321-402 ; SearchBar.vue:133-146 ; RoomCard.vue:132-140,223,259,295-311 ; sty` | FIXED |
| PUBA-16 | medium | CONFIRMED | BookingQuoteApp error alerts styled green | `vielimousine-child/public-app/src/styles/booking-quote.css:131 ; components/BookingQuoteApp.vue:541-542` | FIXED |
| PUBA-5 | low | ADJUSTED | PriceCalendar disables stock===0 dates for checkout selection | `vielimousine-child/public-app/src/components/PriceCalendar.vue:124-140,170` | LOW |
| PUBA-6 | low | UNVERIFIED-LOW | BookingWidget ticketPerSeat averages adult and child | `vielimousine-child/public-app/src/components/BookingWidget.vue:22-57` | LOW |
| PUBA-10 | low | ADJUSTED | No in-flight guard in submitOrder/submitInquiry | `vielimousine-child/public-app/src/components/InlineCheckout.vue:128-139,225-262` | FIXED |
| PUBA-13 | low | UNVERIFIED-LOW | SuccessApp hides discount breakdown, undefined :key, redundant button | `vielimousine-child/public-app/src/components/SuccessApp.vue:244,267-271,273-304` | LOW |
| PUBA-14 | low | UNVERIFIED-LOW | Meta Pixel InitiateCheckout never fired; hotel_slug unused | `vielimousine-child/public-app/src/components/InlineCheckout.vue:190-197` | LOW |
| PUBA-17 | low | UNVERIFIED-LOW | Brand typo "Vie Lim" and hover style on static payment box | `vielimousine-child/public-app/src/components/InlineCheckout.vue:271,313,314,411` | LOW |
| PUBA-18 | low | UNVERIFIED-LOW | safeSameOriginImage blocks CDN images | `vielimousine-child/public-app/src/components/BookingQuoteApp.vue:170-180` | LOW |

### PUBB — Trang public render server

| ID | Mức | Xác minh | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|---|
| PUBB-2 | medium | DUPLICATE | Lookup/checkout generate VietQR for cancelled/no_show/draft/refunded orders | `Http/Controllers/OrderLookupController.php:88-97; Http/Controllers/PublicOrderController.php:119` | FIXED |
| PUBB-4 | medium | CONFIRMED | Inline 800ms timer in `success.php` unhides legacy box while Vue loads late | `inc/templates/frontend/success.php:15-31; inc/assets/js/vie-public.js:935-941` | FIXED |
| PUBB-8 | medium | CONFIRMED | `PublicOrderController::create()` custom rate limiter uses raw REMOTE_ADDR | `Http/Controllers/PublicOrderController.php:26-35, 143-152` | FIXED |
| PUBB-1 | low | ADJUSTED | Unescaped ACF fields in `templates/page-route-limo.php` | `vielimousine-child/templates/page-route-limo.php:73-93, 114-118, 138-150, 166, 180-195, 212-266, 286` | FIXED |
| PUBB-3 | low | ADJUSTED | `publicView()` leaks `pricing_snapshot.cost_total` on POST /public/orders | `Http/Controllers/PublicOrderController.php:157-180` | LOW |
| PUBB-5 | low | ADJUSTED | Legacy thank-you polling stops on first error / refresh button stuck | `inc/assets/js/vie-public.js:327-367, 418-424` | FIXED |
| PUBB-6 | low | ADJUSTED | Lookup omits `customer_email`; legacy copy says "gửi đến số điện thoại"; partial banner | `OrderLookupController.php:99-122; vie-public.js:467` | FIXED |
| PUBB-7 | low | ADJUSTED | Lookup exposes `partner_name`/`supplier_booking_code`/`source`; weak failed-attempt limiting | `OrderLookupController.php:23-25, 81-82, 103` | LOW |
| PUBB-9 | low | ADJUSTED | Legacy checkout: coupon discount not reflected in total; stale badge | `vie-public.js:191-238, 771-816` | FIXED |
| PUBB-10 | low | ADJUSTED | Legacy search/rooms/checkout shortcode UX issues | `search-form.php:7-9; checkout.php:7-9, 43; room-card.php:10; vie-public.js:475-508` | FIXED |
| PUBB-11 | low | ADJUSTED | Unclosed `<div>` and undefined `$autoplay` in `page-route-limo.php` | `templates/page-route-limo.php:283-346, 297` | FIXED |
| PUBB-12 | low | ADJUSTED | `asModule()` drops inline script; assets enqueued site-wide | `inc/src/Frontend/PublicAssets.php:42-70, 129-150` | FIXED |
| PUBB-13 | low | ADJUSTED | Raw error text in `innerHTML`; `hotel_combo` unescaped; "entity-encoded hotel name" | `vie-public.js:159, 336; single-hotel.php:198, 214, 217-219` | FIXED |
| PUBB-14 | low | ADJUSTED | SEO/heading defects (`single-hotel.php` no h1, success `<title>`, duplicate large images) | `single-hotel.php:112, 175-183; ShortcodeRegistry.php:14, 22-33` | FIXED |
| PUBB-15 | low | ADJUSTED | Accessibility / touch targets | `frontend.css:135; checkout.php:77-83; vie-public.js:414-420; page-route-limo.php:142-153` | PARTIAL (low) |
| PUBB-16 | low | UNVERIFIED-LOW | BookingQuotePage non-autoloaded option, Vue on 404, AdminAppLoader rewrite flush | `` | LOW |
| PUBB-17 | low | UNVERIFIED-LOW | PublicRoomPriceController over-fetch; QuoteInquiryController leaks exception message | `` | LOW |

### ADM1 — Admin: đơn/thanh toán/báo giá/báo cáo

| ID | Mức | Xác minh | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|---|
| ADM1-1 | medium | ADJUSTED | Multi-item quote draft: preview/coupon/confirmation only reflect item 1 | `vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:135-165 (runQuote), 173-190 (validateCoupon), 259-285 (submit), 495-520 (s` | FIXED |
| ADM1-2 | medium | ADJUSTED | Stale coupon discount shown on confirmation | `OrderCreateView.vue:135-190,454-472,510-516` | FIXED |
| ADM1-5 | medium | CONFIRMED | OrderDetailView: no error state, ignores route param change | `vielimousine-child/admin-app/src/views/orders/OrderDetailView.vue:90-108,305-310` | FIXED |
| ADM1-7 | medium | ADJUSTED | Orders CSV export | `OrderListView.vue:66-82` | FIXED |
| ADM1-11 | medium | ADJUSTED | Quote validation blocks discount when `lines` is empty/stale | `bookingQuoteForm.ts:129-135 (validateQuote), BookingQuoteDetailView.vue:112-121,286-290` | FIXED |
| ADM1-12 | medium | ADJUSTED | BookingQuotePreview shows 0 / mismatched totals for unsaved quotes | `BookingQuotePreview.vue:13-15,58-75; BookingQuoteDetailView.vue:604` | FIXED |
| ADM1-14 | medium | CONFIRMED | CustomerDetailView: no error state, Promise.all coupling, draft code blank | `CustomerDetailView.vue:28-50,70-75` | FIXED |
| ADM1-16 | medium | ADJUSTED | Reports show cost/profit UI to roles that the server strips (profit = revenue) | `RevenueReport.vue:25-34,83-85,109-114; ByHotelReport.vue:59-63,80-81,114-121; ReportsView.vue:168,198-199` | FIXED |
| ADM1-17 | medium | ADJUSTED | Dashboard/Reports include drafts (and no_show) in revenue; truncation claim | `DashboardView.vue:28-56; RevenueReport.vue:16; BySourceReport.vue:20-31; BySalesReport.vue:21-32` | FIXED |
| ADM1-18 | medium | ADJUSTED | "Đã thu 30 ngày" / "Thực thu" ignore refund and void rows | `DashboardView.vue:48-52; ReceivedCashReport.vue:19-22,30-40` | FIXED |
| ADM1-19 | medium | CONFIRMED | Reports "Khách sạn" filter does not affect most tabs | `ReportsView.vue:43,86-137,340` | FIXED |
| ADM1-20 | medium | CONFIRMED | Dashboard swallows load errors; sales without payments cap see zeros | `DashboardView.vue:25-36,153-193` | FIXED |
| ADM1-23 | medium | CONFIRMED | CSV formula injection | `vielimousine-child/admin-app/src/composables/useCsvExport.ts:2-9` | FIXED |
| ADM1-3 | low | ADJUSTED | "Tiếp" not disabled while quoting; no request-sequence guard; child_ages strings | `OrderCreateView.vue:135-165,200-205,414,531-537` | LOW |
| ADM1-4 | low | UNVERIFIED-LOW | Step 4 raw source slug / "Note:" / UTC date parsing | `OrderCreateView.vue:395-406,517-518` | LOW |
| ADM1-6 | low | DUPLICATE | Payment dialog: refund upper bound, capability gate, raw input | `OrderDetailView.vue:136-160,323-331` | DUP |
| ADM1-8 | low | UNVERIFIED-LOW | Draft link / action button accessibility | `OrderListView.vue:109,154-159` | LOW |
| ADM1-9 | low | ADJUSTED | Payments CSV export | `PaymentLedgerView.vue:62-88` | LOW |
| ADM1-10 | low | ADJUSTED | Payment filter "Mã đơn" takes numeric id | `PaymentLedgerView.vue:21,109-113` | LOW |
| ADM1-13 | low | ADJUSTED | No inputs for title/greeting/description in quote form | `BookingQuoteDetailView.vue:226-248,484-580` | LOW |
| ADM1-15 | low | UNVERIFIED-LOW | Customer list icon button lacks label | `CustomerListView.vue:48-52` | LOW |
| ADM1-21 | low | ADJUSTED | Sortable columns without `field` | `ByHotelReport.vue:111; BySalesReport.vue:95; BySourceReport.vue:94; ReceivedCashReport.vue:138` | LOW |
| ADM1-22 | low | UNVERIFIED-LOW | Receivable overdue / raw slugs in exports | `ReceivableReport.vue:26,41-51; ReceivedCashReport.vue:98` | LOW |
| ADM1-24 | low | ADJUSTED | lookup store in-flight race; decodeEntities; formatDate UTC | `lookup.store.ts:61-80; useFormat.ts:22-27,46-55` | LOW |

### ADM2 — Admin: cấu hình/khung/auth

| ID | Mức | Xác minh | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|---|
| ADM2-8 | high | DUPLICATE | Tax invoice (`InvoicePreview`) computes inconsistent pre-tax/VAT and mislabels unit | `components/InvoicePreview.vue:37-43,168-199` | FIXED |
| ADM2-14 | high | CONFIRMED | Pricing matrix per-row reset deactivates the whole `room_prices` record | `views/pricing/UnifiedMatrixView.vue:374-396 (backend inc/src/Service/Pricing/RoomPriceBulkService.php:46-90; PriceCalculator.php:104; OrderS` | FIXED |
| ADM2-1 | medium | ADJUSTED | Global Axios 5xx/network interceptor forces hard redirect to `/503` | `api/client.ts:46-55` | FIXED |
| ADM2-11 | medium | CONFIRMED | `HotelDetailView.savePolicy` reloads the hotel, discarding unsaved Info/Media edits; lookup not refreshed | `views/hotels/HotelDetailView.vue:179-196 (load() at 118-148, template v-if="loading" at 200)` | FIXED |
| ADM2-17 | medium | CONFIRMED | `UnifiedMatrixView` reloads data without reconciling `pendingMap` | `views/pricing/UnifiedMatrixView.vue:139-164,238-299,336-396` | FIXED |
| ADM2-19 | medium | DUPLICATE | Coupon validity dates use UTC `toISOString()` | `views/coupons/CouponDetailView.vue:58-69; views/coupons/CouponBulkView.vue:72-74` | FIXED |
| ADM2-2 | low | ADJUSTED | Stale-chunk error handler redirects outside `/vie-admin/` base path | `router.ts:139-157 (history base at router.ts:5)` | LOW |
| ADM2-3 | low | ADJUSTED | Concurrent `lookup.ensureLoaded()` calls resolve prematurely | `stores/lookup.store.ts:61-80` | LOW |
| ADM2-4 | low | ADJUSTED | Responsive sidebar at <=1024px hides labels via CSS without collapsed state | `layouts/DefaultLayout.vue:416-422` | LOW |
| ADM2-5 | low | UNVERIFIED-LOW | Topbar notification bell button is a dead control | `vielimousine-child/admin-app/src/layouts/DefaultLayout.vue:175-181` | LOW |
| ADM2-6 | low | ADJUSTED | `DataTablePanel` hides loading state during pagination/sort/filter when rows exist | `components/DataTablePanel.vue:59-82` | LOW |
| ADM2-7 | low | UNVERIFIED-LOW | `FilterBar` shows chips for unsubmitted draft input | `vielimousine-child/admin-app/src/components/FilterBar.vue:33-65` | LOW |
| ADM2-9 | low | ADJUSTED | `MediaThumb` lacks keyboard accessibility and ARIA semantics | `components/media/MediaThumb.vue:30-50` | LOW |
| ADM2-10 | low | UNVERIFIED-LOW | `MediaListView` detail dialog hides loading state | `vielimousine-child/admin-app/src/views/media/MediaListView.vue:63-78,175-183` | LOW |
| ADM2-12 | low | ADJUSTED | Hotel/Room detail views render blank on load failure; hardcoded light colors | `views/hotels/HotelDetailView.vue:200-201,401,408-409; views/rooms/RoomDetailView.vue:240-241` | LOW |
| ADM2-13 | low | ADJUSTED | Room create/edit and child surcharge editor lack range/consistency validation | `views/rooms/RoomListView.vue:54-81; views/rooms/RoomDetailView.vue:60-105; backend inc/src/Validation/Schemas/RoomValidation.php, SurchargeV` | LOW |
| ADM2-15 | low | ADJUSTED | `RowActionMenu` trigger permanently invisible due to broken scoped `:deep(.row:hover)` | `views/pricing/RowActionMenu.vue:133-135 (parent `.row` at UnifiedMatrixView.vue:575)` | LOW |
| ADM2-16 | low | ADJUSTED | Pricing matrix falsely says changes auto-save after 600ms | `views/pricing/UnifiedMatrixView.vue:460,696` | LOW |
| ADM2-18 | low | ADJUSTED | `BulkWizardView` overwrites price, extra adult price and stock together with hardcoded defaults | `views/pricing/BulkWizardView.vue:48-54,99-107,118-140` | LOW |
| ADM2-20 | low | ADJUSTED | Single coupon creation: "Phạm vi" tab disabled, validation, no reload after `router.replace` | `views/coupons/CouponDetailView.vue:71-75,104-127,147` | FIXED |
| ADM2-21 | low | UNVERIFIED-LOW | `CouponBulkView` allows `null` quantity / discount value | `vielimousine-child/admin-app/src/views/coupons/CouponBulkView.vue:107-114,195,235,319; vielimousine-child/admin-app/src/views/coupons/coupon` | FIXED |
| ADM2-22 | low | ADJUSTED | Email template editor test send uses saved server state; dark mode and chips issues | `views/settings/EmailTemplateEditor.vue:29-39,75; views/settings/SettingsView.vue:294` | LOW |
| ADM2-23 | low | UNVERIFIED-LOW | `SetupView` N+1 `GET /users/:id` and missing entity decoding | `vielimousine-child/admin-app/src/views/setup/SetupView.vue:49-77,177-188` | LOW |
| ADM2-24 | low | ADJUSTED | `BackupView` restore leaves stale state; no file size check; errors in a transient toast | `views/backup/BackupView.vue:69-96,106-115` | LOW |
| ADM2-25 | low | UNVERIFIED-LOW | `ActivityLogView` shows raw `actor_user_id`, no entity links | `vielimousine-child/admin-app/src/views/activity/ActivityLogView.vue:27,77-84,104` | LOW |

### NEW — Phát sinh trong quá trình sửa

| ID | Mức | Xác minh | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|---|
| NEW-1 | medium | CONFIRMED | ReportsView filteredPayments bỏ các khoản thu trong kỳ của đơn tạo trước kỳ → "Thực thu" bị thiếu | `vielimousine-child/admin-app/src/views/reports/ReportsView.vue (filteredPayments) — phát hiện ở CHECK-ADMA.md` | FIXED |
| NEW-2 | medium | CONFIRMED | Giới hạn đăng nhập theo username đếm cả lần thành công, chỉ khoá theo username → người ngoài có thể khoá tài khoản admin | `vielimousine-child/inc/src/Http/Controllers/AuthController.php / Service/Auth — phát hiện ở CHECK-AUTH.md` | FIXED |
| NEW-3 | medium | CONFIRMED | Validator ghi null cho key nullable trong khi nhiều schema đánh dấu nullable cho cột NOT NULL (hệ quả của AUTH-1) | `vielimousine-child/inc/src/Validation/Schemas/* (Hotel, Room, RoomPrice*, Surcharge*, TicketPrice*, Customer, Coupon*, Order) — CHECK-AUTH.m` | FIXED |
| NEW-4 | medium | CONFIRMED | Chuẩn hoá SĐT 84/+84 → 0 làm khách/đơn cũ lưu +84 không tra cứu được, findByPhone tạo trùng khách | `vielimousine-child/inc/src/Repository/CustomerRepository.php, OrderLookupController.php — phát hiện ở CHECK-ORDER.md` | FIXED |
| NEW-6 | medium | CONFIRMED | manual_discount được tin từ client: sales có thể giảm tới 100% dù không có báo giá; đơn 0đ tự đánh dấu đã thanh toán | `vielimousine-child/inc/src/Service/Order/OrderService.php create() — phát hiện ở CHECK-COUPON.md` | FIXED |
| NEW-7 | medium | CONFIRMED | OrderRepository::findActiveByBookingQuoteId quét bảng order dưới row lock → chặn mọi insert đơn (kể cả checkout public) đến khi chuyển báo giá commit | `vielimousine-child/inc/src/Repository/OrderRepository.php — CHECK-COUPON.md` | FIXED |
| NEW-8 | medium | CONFIRMED | Tạo đơn kèm draft_id xoá nháp của nhân viên khác không kiểm tra quyền sở hữu | `vielimousine-child/inc/src/Http/Controllers/OrderController.php — CHECK-COUPON.md (đã sửa bởi agent kiểm chứng)` | FIXED |
| NEW-9 | medium | CONFIRMED | Tiền khách trả qua link báo giá SAU khi báo giá đã chuyển thành đơn (đơn đã xác nhận) không được ghi vào đơn | `vielimousine-child/inc/src/Service/BookingQuote/BookingQuotePaymentService.php (accept path) ↔ OrderService::creditQuotePaymentsInTx — CHECK` | FIXED — QuotePaymentOrderSync (webhook + review-accept), CHECK-NEW9.md |
| NEW-5 | low | CONFIRMED | NoShowSweep dừng cả lô khi một đơn lỗi | `vielimousine-child/inc/src/Cron/NoShowSweep.php — CHECK-ORDER.md` | FIXED |

### R2-ADMIN — Review hồi quy vòng 2 — admin-app

| ID | Mức | Xác minh | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|---|
| R2A-3 | high | CONFIRMED | InvoicePreview prints customer_vat as raw JSON and shows post-discount line totals under a pre-discount subtotal | `vielimousine-child/admin-app/src/components/InvoicePreview.vue:70-74 (unitPrice), 133-135 (customer_vat), 179-181 (line_total cell), 189-196` | FIXED |
| R2A-1 | medium | ADJUSTED | Pricing matrix reset / close-sale leaves is_active=0 rows that the UI ignores | `vielimousine-child/admin-app/src/views/pricing/UnifiedMatrixView.vue:278-286 (getters), 500-540 (applyRangeForRow), 552-580 (resetRow); back` | FIXED |
| R2A-2 | medium | ADJUSTED | OrderCreateView validateCoupon() omits user_email; per-user-limited coupons cannot pass Step 2 | `vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:230-258 (validateCoupon, reset watcher at 230-239), 274-279 (new gate in n` | FIXED |
| R2A-4 | medium | CONFIRMED | ReportsView multi-sales filter breaks /orders query; filteredPayments drops prior-period order payments | `vielimousine-child/admin-app/src/views/reports/ReportsView.vue:115-120 (join), 218-254 (filteredPayments); backend inc/src/Repository/OrderR` | FIXED |
| R2A-5 | low | ADJUSTED | BookingQuoteDetailView shows stale form.lines when repricing fails and weakens publish guard | `vielimousine-child/admin-app/src/views/booking-quotes/BookingQuoteDetailView.vue:120-145, 238-253, 279-323` | FIXED-LOW |
| R2A-6 | low | ADJUSTED | Saving an order draft drops customer_id and overwrites draft_payload quote metadata | `vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:123-129, 307-328; inc/src/Service/Order/OrderDraftService.php:127 (buildRo` | FIXED-LOW |

### R2-PUBLIC — Review hồi quy vòng 2 — public/theme/email

| ID | Mức | Xác minh | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|---|
| R2P-1 | medium | CONFIRMED | SuccessApp / legacy thank-you: contradictory banners and broken pay CTA for cancelled-paid, no_show, refunded, completed | `vielimousine-child/public-app/src/components/SuccessApp.vue:158,166-186,204-208 (and legacy vie-public.js banner logic)` | FIXED |
| R2P-3 | medium | CONFIRMED | Legacy [vie_checkout] offers Combo without pickup/dropoff fields | `inc/templates/frontend/checkout.php:33-36; inc/assets/js/vie-public.js (initCheckout payload); inc/src/Validation/Schemas/PublicOrderValidat` | FIXED |
| R2P-2 | low | ADJUSTED | Deep-link ?room_id= and InlineCheckout.switchType open order form when quote fetch fails | `HotelDetailApp.vue:88-91; InlineCheckout.vue:87-94,253-276,321` | FIXED-LOW |
| R2P-4 | low | ADJUSTED | receipt.php / tax-invoice.php inconsistent item totals and unit_label | `inc/templates/invoice/receipt.php:128,135-142; inc/templates/invoice/tax-invoice.php:174-180` | PARTIAL-LOW |
| R2P-5 | low | UNVERIFIED-LOW | _partials.php double-escapes coupon_code; admin-quote-paid empty memo badge | `as reported` | LOW |
| R2P-6 | low | UNVERIFIED-LOW | InlineCheckout stock_unavailable leaves BookingWidget/MobileCta price state active | `as reported` | LOW |

### R2-BACKEND — Review hồi quy vòng 2 — backend

| ID | Mức | Xác minh | Vấn đề | Vị trí | Trạng thái |
|---|---|---|---|---|---|
| R2B-2 | medium | ADJUSTED | Quote checkout stays open after conversion; receipts above the order's remaining due were silently dropped | `inc/src/Service/BookingQuote/BookingQuotePaymentService.php:40-74 (checkout); inc/src/Service/BookingQuote/BookingQuotePolicy.php:64-76 (can` | FIXED — checkout/view/UI cap + webhook reviewReason capped (FIX-R2B2), CHECK-R2B.md |
| R2B-3 | medium | ADJUSTED | PaymentLedger::recordInTx drops the unlogged paid_amount baseline after the first logged payment | `inc/src/Service/Payment/PaymentLedger.php:74-79, 141` | FIXED — PaymentLedger baseline, CHECK-R2B.md |
| R2B-7 | medium | CONFIRMED | Accepting an underpaid deposit receipt: intent `paid`, status `unpaid`, due jumps to the full balance, and the public checkout breaks | `inc/src/Service/BookingQuote/BookingQuotePolicy.php:25-43 (paymentStatus), 51-62 (dueAmount); inc/src/Service/BookingQuote/BookingQuotePayme` | FIXED — BookingQuotePolicy deposit_paid + next_purpose, CHECK-R2B.md |
| R2B-1 | low | ADJUSTED | resolveReview(accept) never credits the converted order and sends no confirmation email | `inc/src/Service/BookingQuote/BookingQuotePaymentService.php:431-439 (money part, now fixed); :201-244 and inc/src/Email/QuoteEmailService.ph` | LOW |
| R2B-4 | low | ADJUSTED | Missing capability/ownership checks: quote payment-review resolve and quote-linked order drafts | `inc/src/Http/RestRouter.php:369,386-390; inc/src/Service/BookingQuote/BookingQuotePaymentService.php:317-343; inc/src/Http/Controllers/Order` | LOW |
| R2B-5 | low | DUPLICATE | Re-converting after cancel loses the quote credit; no_show counted as an active conversion | `inc/src/Service/Order/OrderService.php (hasQuoteTransferTransaction, creditQuotePaymentsInTx L1082-1085); inc/src/Repository/OrderRepository` | DUP |
| R2B-6 | low | ADJUSTED | EmailQueue::enqueue calls spawn_cron per event, so later mails in the same request race or miss cron | `inc/src/Email/EmailQueue.php:20-26, 47-56` | LOW |
| R2B-8 | low | UNVERIFIED-LOW | One-shot schema migrations mark done without checking ALTER errors; ReportsController does not exclude no_show | `vielimousine-child/inc/src/Schema/SchemaManager.php:218-308, vielimousine-child/inc/src/Http/Controllers/ReportsController.php:61,227` | LOW |
