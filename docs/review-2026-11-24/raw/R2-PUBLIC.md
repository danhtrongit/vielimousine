# R2-PUBLIC — Regression & Round-2 Review (Public SPA, Templates, Assets, Frontend, Email Templates)

### R2P-1. `SuccessApp` and legacy thank-you page show contradictory banners and broken payment CTAs for cancelled-paid, `no_show`, `refunded`, and `completed` orders
- Severity: medium
- Category: ux
- Location: vielimousine-child/public-app/src/components/SuccessApp.vue:155-186,204-208,362-366; vielimousine-child/inc/assets/js/vie-public.js:367-368,447,462-475
- Problem: `SuccessApp.vue` and the legacy fallback in `vie-public.js` have three state-handling defects against `OrderLookupController::lookup()` and `PublicOrderController::checkout()` (`PublicOrderController.php:120-136`):
  1. `banner` (`SuccessApp.vue:166-175`, `vie-public.js:462-465`) checks `payment_status === 'paid'` before `status === 'cancelled'` (whereas `heading` at `SuccessApp.vue:158` checks `status === 'cancelled'` first).
  2. For `status === 'no_show'` with `payment_status` in `['pending', 'partial']`, `isPendingOrder` / `shouldPoll` is `false` (so polling never runs and `pollingStopped` stays `false`), yet `heading` and `banner` still tell the customer the order is awaiting payment and the page will auto-update.
  3. Following the round-1 `PAY-5` fix (which sets `payment_status = 'refunded'` on a full refund even when `order.status` remains `'confirmed'` or `'pending'`), `paymentBlocked` (`SuccessApp.vue:204`) omits `'completed'` and `canPay` (`SuccessApp.vue:205`) only checks `payment_status !== 'paid'` (omitting `payment_status === 'refunded'` and `remaining > 0`), while `banner` falls through to the green `"Đặt phòng thành công!"` state.
- Failure scenario:
  - A paid order cancelled with a 100% penalty (`status = 'cancelled'`, `payment_status = 'paid'`) renders `<h1>Đơn đã bị hủy</h1>` directly above a green banner `"Thanh toán thành công. Cảm ơn Quý khách!"`.
  - A `confirmed` order that is fully refunded via the payment ledger (`status = 'confirmed'`, `payment_status = 'refunded'`, `paid_amount = 0`) displays a green `"Đặt phòng thành công!"` banner and an active `"Lấy thông tin chuyển khoản"` button; clicking it calls `POST /public/orders/checkout` and fails with HTTP 409 `"Đơn không ở trạng thái cần thanh toán."`.
  - A `no_show` order displays `"Đơn đã được ghi nhận, đang chờ thanh toán. Trang này sẽ tự cập nhật khi có kết quả."` even though polling is disabled and payment is blocked.
- Suggested fix: In `SuccessApp.vue` and `vie-public.js`, check `status === 'cancelled'` and `status === 'no_show'` before `payment_status` in `heading` and `banner`; add explicit banner/heading copy for `status === 'no_show'` and `payment_status === 'refunded'`; align `paymentBlocked`/`canPay` with `PublicOrderController::checkout()` (`['pending', 'confirmed'].includes(o.status) && !['paid', 'refunded'].includes(o.payment_status) && remaining.value > 0`).

### R2P-2. Deep-link `?room_id=` (`PUBA-4` fix) and `InlineCheckout.switchType` open the live order checkout form even when the quote request fails
- Severity: medium
- Category: logic
- Location: vielimousine-child/public-app/src/components/HotelDetailApp.vue:84-92; vielimousine-child/public-app/src/components/InlineCheckout.vue:46-52,87-94,253-276,321
- Problem: In the round-1 `PUBA-4` fix (`HotelDetailApp.vue:88-91`), `if (getQuote(id, bt)) { priceChecked.value = true; }` guards `priceChecked`, but `setSelection(id, bt)` on line 91 executes unconditionally outside the `if` even when both `refreshQuotes()` and `fetchQuoteForRoom(id, bt)` fail (`getQuote(id, bt)` is `undefined`). Likewise, `InlineCheckout.vue:87-94` (`switchType`) calls `setSelection(rid, type)` even if `fetchQuoteForRoom(rid, type)` fails. Because `InlineCheckout.vue:321` mounts on `v-if="room"` without checking `quote`, and `isSoldOut` / `isQuoteMode` (`InlineCheckout.vue:51-52`) both evaluate to `false` when `quote.value` is `undefined`, the component renders the live order payment form (`"Hoàn tất đặt phòng"`, `"Xác nhận & Thanh toán"`) with no price loaded (`MobileCta.vue:17` shows `"—"` and `BookingWidget.vue:86` shows `"Chọn phòng để xem giá chi tiết."`). In addition, if the user submits that form for a room/combo configuration that actually requires a quote, `PublicOrderController::create` (`PublicOrderController.php:79-88`) returns HTTP 422 `code: 'requires_quote'`, which `InlineCheckout.vue:253-275` does not catch to switch into inquiry mode.
- Failure scenario: A user opens a hotel page via `?room_id=12&booking_type=combo` while `/quote` returns an error (or switches from `"Chỉ phòng"` to `"Combo"` inside `InlineCheckout` when the combo quote request fails). `InlineCheckout` opens the full bank-transfer order form without any price; if the combo actually lacks a configured ticket price or exceeds capacity, submitting the form hits a dead-end 422 error instead of switching to the quote-inquiry form.
- Suggested fix: In `HotelDetailApp.vue:88-91`, only call `setSelection(id, bt)` inside `if (getQuote(id, bt))`. In `InlineCheckout.vue`, guard the order form when `!quote` (show a loading/retry state or fall back to inquiry mode), and handle `er.code === 'requires_quote'` in `submitOrder`'s catch block by switching the form into quote-inquiry mode just like `stock_unavailable`.

### R2P-3. Legacy `[vie_checkout]` shortcode offers `Combo (phòng + vé limousine)` without pickup/dropoff inputs required by `PublicOrderValidation`
- Severity: medium
- Category: validation
- Location: vielimousine-child/inc/templates/frontend/checkout.php:31-37; vielimousine-child/inc/assets/js/vie-public.js:258-274,896-920; vielimousine-child/inc/src/Validation/Schemas/PublicOrderValidation.php:80-103
- Problem: `PublicOrderValidation::crossValidate()` (`PublicOrderValidation.php:80-102`) rejects any `POST /public/orders` request containing a `booking_type === 'combo'` item unless non-empty `pickup.address` and `dropoff.address` are provided. However, `inc/templates/frontend/checkout.php:33-36` offers `<option value="combo">Combo (phòng + vé limousine)</option>` without rendering pickup or dropoff fields, and `vie-public.js` (`initCheckout` lines 264-273 and `initHotelDetail` lines 909-919) never sends `pickup` or `dropoff` in the request payload.
- Failure scenario: On a page using `[vie_checkout]`, a customer selects `"Combo (phòng + vé limousine)"`, fills in all visible required fields, and clicks `"Đặt phòng"`. The server responds with HTTP 422 `"Đơn combo cần nhập điểm đón. Đơn combo cần chọn điểm trả."`, and the customer has no inputs on the page to supply them.
- Suggested fix: Add conditional pickup address and dropoff selection fields to `inc/templates/frontend/checkout.php` when `booking_type === 'combo'` and include `pickup: { address }` and `dropoff: { address }` in `vie-public.js` `submit()` / `submitOrder()`.

### R2P-4. Invoice templates `receipt.php` and `tax-invoice.php` have inconsistent pre/post-discount item totals and unnormalized `unit_label`
- Severity: medium
- Category: data
- Location: vielimousine-child/inc/templates/invoice/receipt.php:127-142; vielimousine-child/inc/templates/invoice/tax-invoice.php:174-180,192-196
- Problem: In `OrderService::create()` (`OrderService.php:364-365`), `$item['line_total']` is persisted **after** subtracting `$item['line_discount']` (`$bd->subtotal - $lineDiscount`), whereas `$order['subtotal']` is the pre-discount sum of items:
  1. `receipt.php:128` prints the post-discount `$it['line_total']` in the item column `Thành tiền`, while `receipt.php:135-142` prints the pre-discount `$order['subtotal']` as `Tạm tính` and then subtracts `$order['discount']` (`Giảm giá`) again. (By contrast, `tax-invoice.php:174` reconstructs the pre-discount item amount via `(int) ($it['line_total'] ?? 0) + (int) ($it['line_discount'] ?? 0)`).
  2. `tax-invoice.php:177-180` defaults empty `unit_label` to `'Đêm'` and does not normalize legacy `unit_label = 'đêm'` on room/combo items to `'Phòng'` (unlike the round-1 `PAY-14` fix in `Email/Templates/_partials.php:14-61` and `OrderEmailService.php:538-586`). Because `$qty` (`quantity`) is `numRooms` rather than `nights`, any pre-`PAY-14` order (or item with empty `unit_label`) on a multi-night stay prints `ĐVT = đêm` / `Đêm` with `SL = <numRooms>` and `Đơn giá = <multi-night total per room>`.
- Failure scenario:
  - An order with a 3,800,000 ₫ room and a 200,000 ₫ coupon discount renders `Thành tiền: 3.600.000 ₫` in `receipt.php`'s item row, followed by `Tạm tính: 3.800.000 ₫`, `Giảm giá: −200.000 ₫`, `TỔNG CỘNG: 3.600.000 ₫` — the item table does not add up to `Tạm tính`.
  - A 2-night, 1-room order created before `PAY-14` (stored with `unit_label = 'đêm'`, `quantity = 1`, `line_total = 3800000`) renders on `tax-invoice.php` as `ĐVT: đêm`, `SL: 1`, `Đơn giá: 3.800.000 ₫` instead of `ĐVT: Phòng`.
- Suggested fix: In `receipt.php:128`, use `(int) ($it['line_total'] ?? 0) + (int) ($it['line_discount'] ?? 0)` for the item row `Thành tiền` so item rows sum to `Tạm tính`. In `tax-invoice.php:177-180`, normalize room/combo `unit_label` (`''` or `'đêm'`/`'dem'`) to `'Phòng'` using the same rule as `vie_email_resolve_unit_label()`.

### R2P-5. `_partials.php` double-escapes `coupon_code` in email totals table and `admin-quote-paid.php` renders an empty `<code>` badge when `transfer_memo` is empty
- Severity: low
- Category: ui
- Location: vielimousine-child/inc/src/Email/Templates/_partials.php:140,152; vielimousine-child/inc/src/Email/Templates/admin-quote-paid.php:25; vielimousine-child/inc/src/Email/QuoteEmailService.php:152-155,180
- Problem: In `vie_email_render_totals()` (`_partials.php:140`), the discount row label concatenates `esc_html($ctx['coupon_code'])`, and line 152 then passes `$r[0]` through `esc_html($r[0])` a second time, double-encoding any entities while leaving `$r[1]` unescaped. In `QuoteEmailService.php:152-155,180`, if both `memo` and `invoice` are empty strings, `$ctx['transfer_memo']` is `''` (not `null`), so `$ctx['transfer_memo'] ?? '—'` in `admin-quote-paid.php:25` evaluates to `''` and outputs an empty `<code ...></code>` pill instead of `'—'`.
- Failure scenario: If a quote payment is recorded without a memo or invoice code, the admin email row `"Nội dung chuyển khoản"` displays a blank gray `<code>` box instead of `—`.
- Suggested fix: Pass raw `(string) $ctx['coupon_code']` when building `$r[0]` at `_partials.php:140` (since line 152 escapes `$r[0]`), and use `($ctx['transfer_memo'] ?? '') !== '' ? $ctx['transfer_memo'] : '—'` in `admin-quote-paid.php:25`.

### R2P-6. `InlineCheckout` `stock_unavailable` fallback leaves bookable price and coupon state active in `BookingWidget` and `MobileCta`
- Severity: low
- Category: ux
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:50-56,268-273; vielimousine-child/public-app/src/components/BookingWidget.vue:64-68,109-130; vielimousine-child/public-app/src/components/MobileCta.vue:16-20
- Problem: When `POST /public/orders` fails with HTTP 409 `stock_unavailable`, `InlineCheckout.vue:268-272` flips its local `stockUnavailable` ref to `true` so the checkout form becomes a quote inquiry form. However, `watch(isQuoteMode)` (`InlineCheckout.vue:54-56`) only resets `vatEnabled.value = false` without calling `resetCoupon()`, and because `stockUnavailable` is local to `InlineCheckout.vue`, `BookingWidget.vue` and `MobileCta.vue` continue reading the cached `quote` (`requires_quote: false`, `unavailable_date: null`) and displaying the discounted order total and `"Đặt ngay"` CTA.
- Failure scenario: A customer applies a coupon and clicks `"Xác nhận & Thanh toán"` just after the last room is taken. `InlineCheckout` switches to `"Liên hệ đặt phòng"`, while the sticky `BookingWidget` and `MobileCta` still show the room price minus coupon discount as if instant booking were still active.
- Suggested fix: In `InlineCheckout.vue`, call `resetCoupon()` inside `watch(isQuoteMode)` when `qm` becomes `true`, and either mark the cached quote in `useBookingState.quotes` with `requires_quote: true` / `unavailable_date` on `stock_unavailable` or share `stockUnavailable` in `useBookingState.ts`.

---

## Summary

| Severity | Count |
|---|---|
| high | 0 |
| medium | 4 |
| low | 2 |
| **Total** | **6** |
