# Public Booking SPA Review (PUBA)

Scope: `vielimousine-child/public-app/src/**` (checked against `vielimousine-child/inc/src/Http/Controllers/` contracts)

### PUBA-1. Sold-out rooms (`unavailable_date`) display `0đ` (or partial price) in `BookingWidget` and `MobileCta`, and `MobileCta` never deducts applied coupon discount
- Severity: high
- Category: logic
- Location: vielimousine-child/public-app/src/components/BookingWidget.vue:64-68,109-141
- Problem: When a room has `unavailable_date` set on its quote (sold out or unpriced date) while `requires_quote` is `false`, `RoomCard.vue` switches the CTA to `"Liên hệ báo giá"` and `InlineCheckout.vue` switches to inquiry mode (`isSoldOut`). However, both `BookingWidget.vue` (lines 66, 109) and `MobileCta.vue` (line 13) only check `quote.value.requires_quote` and ignore `quote.value.unavailable_date`. Furthermore, `MobileCta.vue` (line 14) renders `formatVND(quote.value.total)` without subtracting `appliedCoupon.discount`, and since `.vh-sidebar` (`BookingWidget`) is hidden on viewports `<= 768px` (`main.css:1320`) and `InlineCheckout.vue` has no price summary, mobile users never see their discounted total anywhere on the page.
- Failure scenario: (1) Customer checks prices on a date where a room has 0 stock (`unavailable_date` is non-null, `requires_quote` is `false`, `total` is `0` or partial) and clicks `"Liên hệ báo giá"`. The sidebar widget and mobile sticky bar both display `Tổng cộng: 0đ` (or partial nights' price) with a `"Đặt ngay"` button. (2) On mobile (`<= 768px`), customer applies a valid 200.000đ coupon in `InlineCheckout`; the sticky bottom bar still displays the full undiscounted `quote.total`.
- Suggested fix: In both `BookingWidget.vue` and `MobileCta.vue`, treat `quote.value.unavailable_date !== null` the same as `quote.value.requires_quote` (display `"Liên hệ"` and hide the price breakdown lines). In `MobileCta.vue`, subtract `Math.min(appliedCoupon.discount, quote.value.total)` from `quote.value.total` just like `BookingWidget.vue:60-68`.

### PUBA-2. Quote API errors are swallowed into `priceChecked = true` with blank prices and enabled booking buttons
- Severity: high
- Category: ux
- Location: vielimousine-child/public-app/src/composables/useQuotes.ts:27-35,60-65
- Problem: `refreshQuotes()` runs `fetchQuoteForRoom()` for all rooms and unconditionally sets `priceChecked.value = true` even when requests fail (e.g., 422 invalid date range, network error, or 429 rate limit from `QuoteController::quote` which limits `/quote` to 30 requests/min while each click fires `2 × rooms.length` requests). In `RoomCard.vue:89,235-253,271-289`, when `state === 'error'`, `buildOption()` returns `total: ''` and `hint: e`, but the template only renders `hint` when `state === 'quote'` (`v-if="roomOpt.hint && roomOpt.state === 'quote'"`). As a result, the error message (as well as the `unavailable` hint on line 92) is never rendered, the price box is completely blank, `SearchBar.vue:151` shows `"Giá đã cập nhật — bạn có thể chọn phòng bên dưới"`, and the `"Chọn phòng"` / `"Chọn combo"` buttons become enabled.
- Failure scenario: Customer selects `checkin` after `checkout` (or triggers a 429/network error) and clicks `"Kiểm tra giá"`. Every quote fails, but the banner turns green, all room cards show blank price areas with no error message, and the customer can click `"Chọn phòng"` to open `InlineCheckout` with `quote = null`.
- Suggested fix: Render `roomOpt.hint` / `comboOpt.hint` when `state === 'error'` or `state === 'unavailable'`, disable the `"Chọn phòng"` / `"Chọn combo"` buttons when `roomOpt.state === 'error'` (or `!getQuote(room.id, type)`), and only set `priceChecked.value = true` if at least one quote succeeded without error.

### PUBA-3. `SearchBar` allows `checkout <= checkin` and does not advance `checkout` when `checkin` moves past it
- Severity: medium
- Category: validation
- Location: vielimousine-child/public-app/src/components/SearchBar.vue:16-23,76-95
- Problem: Both the `checkin` and `checkout` DatePickers use `:min-date="today"`. When the user picks a `checkin` date on or after the current `checkout` date (which defaults to tomorrow), `checkout` is neither auto-advanced to `checkin + 1 day` nor constrained via `:min-date="addDays(checkin, 1)"`. Similarly, `prefillFromQuery()` in `useBookingState.ts:132-149` accepts arbitrary `checkin`/`checkout` strings from URL query params without validating format or `checkout > checkin`.
- Failure scenario: Customer opens the page (default `checkin` = today, `checkout` = tomorrow), changes `checkin` to next week, and clicks `"Kiểm tra giá"` without touching `checkout` (or selects the same date for both). `checkout` remains tomorrow (`checkout < checkin`), causing all `/quote` requests to fail with 422.
- Suggested fix: Bind `:min-date="addDays(checkin, 1)"` on the `checkout` DatePicker, and in the `watch(checkin)` handler automatically set `checkout.value = addDays(v, 1)` whenever `v >= checkout.value`. Validate dates in `prefillFromQuery()`.

### PUBA-4. Deep-linking with `?room_id=` selects a room without fetching quotes, leaving checkout and widgets without pricing state
- Severity: medium
- Category: logic
- Location: vielimousine-child/public-app/src/components/HotelDetailApp.vue:65-80
- Problem: On mount, `HotelDetailApp.vue` parses `?room_id=` from the URL and calls `setTimeout(() => setSelection(id, bt), 700)` without calling `refreshQuotes()`. Because `quotes` is empty and `priceChecked` is `false`, `getQuote(id, bt)` returns `undefined`.
- Failure scenario: User opens a hotel link with `?room_id=12&booking_type=combo`. After 700ms, `InlineCheckout` opens with `quote = null` (`isQuoteMode` is `false` even if the room is sold out or over capacity), `MobileCta` displays `'—'` as total price, `BookingWidget` stays in its empty state `"Chọn phòng để xem giá chi tiết"`, and applying a coupon fails with `"Chọn phòng + chờ tính giá trước."`.
- Suggested fix: In `HotelDetailApp.vue` `onMounted`, await `refreshQuotes()` before calling `setSelection(id, bt)` when `room_id` is present in query parameters (or trigger `fetchQuoteForRoom` when `setSelection` is called without a cached quote).

### PUBA-5. `PriceCalendar` blocks sold-out dates from being chosen as a checkout date and allows ranges spanning sold-out nights
- Severity: medium
- Category: logic
- Location: vielimousine-child/public-app/src/components/PriceCalendar.vue:124-140,165-177
- Problem: Every day button in `PriceCalendar.vue` is disabled when `stockForDate(d) === 0` (`:disabled="ymd(d) < todayStr || stockForDate(d) === 0"`). However, `stock` on date `D` represents room inventory for the night of `D` (guests checking out on morning `D` do not consume night `D`'s stock). Disabling `stock === 0` prevents guests from selecting `D` as their checkout date when `pickMode === 'end'`. Conversely, `pickDay()` allows picking a checkout date after a sold-out date, creating a multi-night range that spans `stock === 0` nights, and closing the dialog with `"Xác nhận"` (`RoomCard.vue:215`) resets `priceChecked` to `false` without refreshing quotes.
- Failure scenario: Night 10/12 has stock 2, night 11/12 has stock 0. A guest who wants to stay 1 night (10/12 → 11/12) clicks 10/12, entering `pickMode = 'end'`, but cannot click 11/12 to confirm checkout because 11/12 is disabled; yet they can click 12/12 to select an invalid 10/12 → 12/12 stay across the sold-out night.
- Suggested fix: When `pickMode === 'end'` and `d > parseYmd(search.checkin)`, allow clicking the first date with `stock === 0` as a checkout date, and disallow any date beyond that first sold-out night. When the user clicks `"Xác nhận"` in the calendar dialog, trigger `refreshQuotes()`.

### PUBA-6. `BookingWidget` combo breakdown miscalculates `ticketPerSeat` when child ticket pricing differs from adult ticket pricing
- Severity: low
- Category: logic
- Location: vielimousine-child/public-app/src/components/BookingWidget.vue:22-57
- Problem: `BookingWidget.vue` computes `ticketPerSeat` as `q.ticket_subtotal / q.billable_seats` (which averages adult and child ticket subtotals together) and multiplies it by `q.extra_adult_beds` to split `adultTicketsTotal` (`q.ticket_subtotal - q.child_ticket_subtotal`) between the base combo line and the extra adult surcharge line. If child seats have a different rate than adult seats, `ticketPerSeat` is not the adult per-seat ticket cost.
- Failure scenario: A combo booking has included adults, extra adult beds, and billable children with a discounted child ticket rate. The breakdown lines `"phòng × đêm (combo)"` and `"Phụ thu người lớn"` display skewed intermediate amounts (even though their sum equals `total`).
- Suggested fix: Compute the adult per-seat ticket cost directly from adult seats: `adultTicketsTotal / q.effective_adults` (when `q.effective_adults > 0`).

### PUBA-7. Combo quote inquiries are completely blocked by hidden pickup/dropoff validation
- Severity: high
- Category: validation
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:114-126,225-228,346-365
- Problem: In `InlineCheckout.vue`, the pickup and dropoff fieldset is only rendered when `!isQuoteMode && isCombo` (line 346), and the VAT fieldset is only rendered when `!isQuoteMode` (line 368). However, `submitInquiry()` (called when `isQuoteMode` is `true`) calls the shared `validateContact()` function (line 226), which enforces `if (isCombo.value && (!form.pickupAddress.trim() || !form.dropoffAddress.trim()))` (line 119) and `if (vatEnabled.value && ...)` (line 122) unconditionally regardless of `isQuoteMode`.
- Failure scenario: Customer selects `"Liên hệ báo giá"` on the Combo option of a sold-out or over-capacity room (so `isQuoteMode === true` and `isCombo === true`). The pickup and dropoff fields are hidden, so the customer fills in their name and phone and clicks `"Gửi yêu cầu báo giá"`. Submission fails with `"Đơn combo cần nhập điểm đón và chọn điểm trả."` for hidden fields that the customer cannot fill.
- Suggested fix: In `validateContact()`, gate the pickup/dropoff and VAT checks with `!isQuoteMode.value` (i.e. `if (!isQuoteMode.value && isCombo.value && ...)` and `if (!isQuoteMode.value && vatEnabled.value && ...)`).

### PUBA-8. Pressing Enter in the coupon input submits the order at full price instead of applying the coupon, and stale coupon UI persists across room changes
- Severity: high
- Category: ux
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:74-107,160,397-407
- Problem: (1) The coupon `<InputText v-model="form.coupon_code">` sits inside `<form @submit="submitOrder">` without `@keydown.enter.prevent="applyCoupon"`. If a customer types a coupon code and presses Enter (or clicks `"Xác nhận & Thanh toán"` without first clicking `"Áp dụng"`), the form submits immediately with `appliedCoupon.code === null`, creating the order at full price. (2) When the customer changes rooms via `RoomCard.vue` or `"Đổi phòng"`, `setSelection()` calls `resetCoupon()` (`useBookingState.ts:85`), resetting `appliedCoupon.code = null`, but `InlineCheckout.vue` stays mounted and never clears `couponStatus` or `form.coupon_code`. The UI continues displaying the green `"Đã áp dụng: −..."` badge even though the coupon has been stripped from the order. (3) `InlineCheckout.vue:85-91` omits `hotel_id: hotel.id` when calling `POST coupons/validate` (unlike `CouponActionController::validateCoupon` which accepts `hotel_id`), and there is no button to remove an applied coupon or loading state while validating.
- Failure scenario: (1) Customer fills contact info, types `SALE200` into the coupon input, and presses Enter. The order is created immediately without the discount. (2) Customer applies `SALE200` on Room A, then clicks `"Chọn phòng"` on Room B; `InlineCheckout` still shows `"✓ Đã áp dụng: −200.000đ"` while `appliedCoupon.code` is `null`, so submitting charges the full price.
- Suggested fix: Add `@keydown.enter.prevent="applyCoupon"` to the coupon `InputText`, block order submission (or auto-validate) if `form.coupon_code.trim() !== (appliedCoupon.code || '')`, watch `() => appliedCoupon.code` in `InlineCheckout.vue` to clear `couponStatus` and `form.coupon_code` when reset, pass `hotel_id: hotel.id || undefined` to `coupons/validate`, and add a clear/remove coupon button.

### PUBA-9. `inquirySent` and `idemKey` are never reset in `InlineCheckout`, permanently blocking subsequent bookings after an inquiry
- Severity: medium
- Category: logic
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:25,29,109-112,250,268-274
- Problem: `<InlineCheckout :rooms="rooms" />` is mounted once in `HotelDetailApp.vue:100` and never unmounts (only its inner `<section v-if="room">` toggles). Once a customer submits a quote inquiry, `inquirySent.value` is set to `true` (line 250) and is never reset when `selection.roomId`, `selection.bookingType`, or search dates change, nor when clicking `"Chọn phòng khác"` (`changeRoom()`). Additionally, `const idemKey = uuidv4()` (line 25) is generated only once per page load rather than per order attempt/selection.
- Failure scenario: Customer submits a quote inquiry for a sold-out room, clicks `"Chọn phòng khác"`, and then selects an available room to book online. Instead of the checkout form, `InlineCheckout` immediately renders the `"Đã gửi yêu cầu báo giá"` thank-you message, making it impossible to book any other room without a full page reload.
- Suggested fix: Reset `inquirySent.value = false` and `errorMsg.value = ''` in `changeRoom()` and inside the watcher on `[selection.roomId, selection.bookingType, search.checkin, search.checkout]`. Regenerate `idemKey` when selection or form parameters change.

### PUBA-10. Missing in-flight guard in `submitOrder` / `submitInquiry` allows duplicate inquiry submissions via keyboard Enter
- Severity: medium
- Category: logic
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:128-139,225-262
- Problem: Neither `submitOrder()` nor `submitInquiry()` checks `if (submitting.value) return;` at entry, and `POST public/quote-inquiries` does not use an idempotency key. While the submit `<Button>` has `:loading="submitting"`, pressing Enter repeatedly inside any form `<InputText>` dispatches native form `submit` events that invoke `submitOrder()` / `submitInquiry()` concurrently.
- Failure scenario: Customer presses Enter twice quickly while focused in the phone input on an inquiry form; two parallel `POST public/quote-inquiries` requests are sent, creating duplicate database records and sending duplicate admin notification emails.
- Suggested fix: Add `if (submitting.value) return;` at the very beginning of both `submitOrder()` and `submitInquiry()`, and bind `:disabled="submitting"` on the submit `<Button>`.

### PUBA-11. `OrderLookupController` omits `customer_email`, causing `SuccessApp` to always display `"Email xác nhận đã gửi đến số điện thoại của bạn"`
- Severity: medium
- Category: ux
- Location: vielimousine-child/public-app/src/components/SuccessApp.vue:288-293
- Problem: `SuccessApp.vue:289-293` checks `v-if="order.customer_email"` to show the recipient email, falling back to `<span>số điện thoại của bạn</span>` inside the sentence `"Email xác nhận đã gửi đến ... Vui lòng kiểm tra hộp thư (cả Spam)."`. However, `OrderLookupController::lookup` (`vielimousine-child/inc/src/Http/Controllers/OrderLookupController.php:99-122`) returns `customer_name` and `customer_phone` but never includes `customer_email` in the response payload. Consequently, `order.customer_email` is always `undefined`, and when the customer did not provide an email (email is optional in `InlineCheckout.vue:330`), no confirmation email was sent in the first place.
- Failure scenario: Any customer completes an order (with or without entering an email address) and lands on `/dat-phong-thanh-cong/`. The page always reads: `"Email xác nhận đã gửi đến số điện thoại của bạn. Vui lòng kiểm tra hộp thư (cả Spam)."` ("Confirmation email was sent to your phone number. Please check your inbox (including Spam).").
- Suggested fix: Either return a masked `customer_email` (or boolean `has_customer_email`) from `OrderLookupController::lookup`, and in `SuccessApp.vue` only show the email confirmation notice when an email was actually provided; otherwise show a message stating that Vie Limo will confirm via phone/Zalo (`order.customer_phone`).

### PUBA-12. `SuccessApp` stops polling after 2 minutes while still claiming auto-update, never restarts polling on retry/refresh, and offers no manual lookup form
- Severity: medium
- Category: ux
- Location: vielimousine-child/public-app/src/components/SuccessApp.vue:18-21,72-77,103-126,160-166,186-200,210-215
- Problem: (1) `SuccessApp.vue` polls `orders/lookup` at most `MAX_POLLS = 15` times every 8 seconds (2 minutes total). Bank transfer via QR + OTP + webhook frequently takes longer than 2 minutes. When `pollCount >= MAX_POLLS`, polling stops silently, but the warning banner (line 164) and transfer box (line 274) continue telling the customer `"Trang này sẽ tự cập nhật khi có kết quả"`. (2) Unlike `BookingQuoteApp.vue:165-167`, `SuccessApp.vue` only starts `pollTimer` once in `onMounted`: if the initial `fetchOnce()` fails and the customer clicks `"Thử lại"`, or if the customer clicks `"Kiểm tra trạng thái"` after `MAX_POLLS` expires, polling is never started or resumed. (3) If `?code=` or `?phone=` is missing from the URL, `SuccessApp.vue` has no form inputs for the customer to enter their order code and phone number, yet renders a `"Thử lại"` button (lines 210-215) that re-runs `fetchOnce()` with the same empty constants.
- Failure scenario: Customer takes 2.5 minutes to complete a bank transfer on their phone. Polling has already terminated at 2 minutes, so the page stays stuck on `"Chờ thanh toán"` indefinitely despite saying `"Trang này sẽ tự cập nhật khi có kết quả"`.
- Suggested fix: Increase the polling window (or use backoff up to ~10 minutes), update the banner text when auto-polling stops to prompt clicking `"Kiểm tra trạng thái"`, restart `pollTimer` inside `refresh()` / `payNow()` when the order is still pending, and hide `"Thử lại"` (or provide code/phone inputs) when `code` or `phone` query params are missing.

### PUBA-13. `SuccessApp` hides order discount breakdown, keys items by `undefined` `it.id`, and shows a redundant `"Hiện lại thông tin chuyển khoản"` button
- Severity: low
- Category: ui
- Location: vielimousine-child/public-app/src/components/SuccessApp.vue:244,267-271,273-304
- Problem: (1) `OrderLookupController::lookup` returns `subtotal`, `discount`, and `total`, and each item's `line_total` is before order-level coupon discount. `SuccessApp.vue:267-271` only renders `order.total` and `order.paid_amount` without `subtotal` or `discount`, so when a coupon was applied, the item `line_total` and `Tổng cộng` do not add up. (2) Line 244 uses `v-for="it in order.items" :key="it.id"`, but `OrderLookupController::lookup` (lines 68-85) does not return `id` on items, making `:key` always `undefined`. (3) When `transfer` is already visible on screen (returned by `orders/lookup`), line 296 still renders a primary button `"Hiện lại thông tin chuyển khoản"` that calls `POST public/orders/checkout` to fetch the same transfer details already displayed above it.
- Failure scenario: Customer books a 2.000.000đ room with a 300.000đ coupon. On the success page, the item line shows `2.000.000đ` and `Tổng cộng` shows `1.700.000đ` with no discount line, and below the already-visible QR code sits a prominent orange button `"Hiện lại thông tin chuyển khoản"`.
- Suggested fix: Display `Tạm tính` (`order.subtotal`) and `Giảm giá` (`−order.discount`) when `order.discount > 0`, use `(it, idx)` with `:key="idx"` (or return `id` from `OrderLookupController`), and hide the `payNow` button when `transfer` is already populated.

### PUBA-14. Meta Pixel `InitiateCheckout` is never fired, and `hotel_slug` passed to `SuccessApp` is unused in `Purchase` tracking
- Severity: low
- Category: logic
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:190-197
- Problem: `SuccessApp.vue:24` and `useFbPixel.ts:6` both document that Meta Pixel `InitiateCheckout` fires when the customer enters checkout (with `ttlMs` in `useFbPixel.ts` built specifically for `InitiateCheckout`), but `fbTrack('InitiateCheckout', ...)` is never called anywhere in `public-app/src`. Furthermore, `InlineCheckout.vue:190-195` appends `hotel_slug` to the `/dat-phong-thanh-cong/` redirect URL specifically so the success page can identify the product for tracking, but `SuccessApp.vue:25-41` never reads `hotel_slug` and instead sets `content_ids: [o.code]` (the unique order code rather than the hotel/room identifier).
- Failure scenario: Marketing funnel reports in Meta Ads Manager receive `Purchase` and `Lead` events without any `InitiateCheckout` events, and `Purchase` events carry unique order codes in `content_ids` instead of product/hotel slugs.
- Suggested fix: Call `fbTrack('InitiateCheckout', ...)` when a room is selected into `InlineCheckout` (or when submitting an order), and include `params.get('hotel_slug')` in `SuccessApp.vue`'s tracking payload.

### PUBA-15. Checkout form inputs and child-age steppers lack `<label for>` / `input-id` associations, and `RoomCard` has invalid `aria-pressed` and 7×7px touch targets
- Severity: medium
- Category: a11y
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:321-402
- Problem: (1) In `InlineCheckout.vue:321-402`, all 10 text/textarea/select fields (Họ và tên, Số điện thoại, Email, Ghi chú, Điểm đón, Điểm trả, Tên công ty, Mã số thuế, Địa chỉ công ty, Email nhận hóa đơn) use bare `<label>` elements without `for` or `input-id` on the PrimeVue components, and the coupon `InputText` (line 400) has no `<label>` or `aria-label` at all. Similarly, the child-age `InputNumber` controls in `SearchBar.vue:133-146` have bare `<label>` tags without `for`/`input-id`. (2) In `RoomCard.vue:223,259`, `:aria-pressed` is placed on non-interactive `<div class="vh-opt">` wrappers rather than buttons. (3) In `RoomCard.vue:132-140,295-311`, the zoom trigger only listens to `keydown.enter` (missing `keydown.space` for `role="button"`), the custom teleported lightbox (`role="dialog" aria-modal="true"`) neither moves focus into the dialog on open nor traps/restores focus on close, and `.vh-room-dot` pagination buttons (`main.css:422-431`) are 7×7px with zero padding (far below the 44×44px mobile touch target requirement).
- Failure scenario: Screen reader users tabbing through the checkout form or child-age inputs hear unlabeled edit fields; clicking any field label fails to focus its input; keyboard users opening the photo lightbox keep tabbing through background page controls behind the modal overlay.
- Suggested fix: Assign deterministic `id` / `input-id` attributes and matching `<label for="...">` (plus `aria-label="Mã giảm giá"` on the coupon input), remove `aria-pressed` from `<div class="vh-opt">`, add `@keydown.space.prevent="openLightbox()"` and focus management to the lightbox, and expand `.vh-room-dot` hit areas to at least 24×24px (or 44×44px via `::after` / padding).

### PUBA-16. `BookingQuoteApp` styles error alerts (`refreshError`, `payError`) in success green and renders an empty pricing table when `quote.lines` is empty
- Severity: medium
- Category: ui
- Location: vielimousine-child/public-app/src/styles/booking-quote.css:131
- Problem: (1) In `BookingQuoteApp.vue:541-542`, `refreshError` and `payError` are rendered with `class="bq-alert" role="alert"`. However, `.bq-alert` in `booking-quote.css:131` is styled with `color: #006b35; background: #eefaf3;` (dark green text on light green background, identical to the positive `.bq-notice-primary` / `.bq-status-success` palette). (2) In `BookingQuoteApp.vue:439-455`, the `"Bảng giá"` table (`<div class="bq-lines" role="table">`) renders its column header row unconditionally even when `quote.lines` is empty (e.g., quotes whose breakdown lives in `quote.items`).
- Failure scenario: Customer clicks `"Đặt cọc"` on a quotation when bank transfer configuration is unavailable (503) or rate-limited (429). The error message appears in a green success-colored pill box above the button.
- Suggested fix: Style `.bq-alert` with error/danger colors (e.g., `color: #b42318; background: #fef3f2; border: 1px solid #fecdca;`) and guard `<div v-if="quote.lines.length" class="bq-lines" role="table">` in `BookingQuoteApp.vue:439`.

### PUBA-17. Brand name typo `"Vie Lim"` in `InlineCheckout` inquiry copy and misleading interactive hover styling on static payment banner
- Severity: low
- Category: ui
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:271,313,314,411
- Problem: (1) Three user-facing Vietnamese messages in `InlineCheckout.vue` (lines 271, 313, 314) refer to the brand as `"Vie Lim"` (`"Vie Lim sẽ liên hệ lại số..."`, `"Vie Lim sẽ liên hệ sắp xếp..."`, `"Vie Lim sẽ liên hệ báo giá phù hợp."`) instead of `"Vie Limo"` (used in `BookingQuoteApp.vue`) or `"Vie Limousine"`. (2) `.vh-pay-option` (`main.css:917,924-927`) uses `cursor: pointer` and hover border/background states on a non-interactive `<div role="status">` (`InlineCheckout.vue:411`).
- Failure scenario: Customer viewing the inquiry form or thank-you message sees the truncated brand name `"Vie Lim"`, and hovering over the single payment method box suggests it can be clicked/toggled when it cannot.
- Suggested fix: Replace `"Vie Lim"` with `"Vie Limo"` in `InlineCheckout.vue:271,313,314`, and remove `cursor: pointer` and `:hover` highlight from `.vh-pay-option` (or only apply them when multiple selectable payment options exist).

### PUBA-18. `BookingQuoteApp` blocks valid external/CDN cover and logo images via strict `sameOrigin` check
- Severity: low
- Category: logic
- Location: vielimousine-child/public-app/src/components/BookingQuoteApp.vue:170-180,253-254
- Problem: `safeSameOriginImage()` rejects any `quote.image_url` or `quote.brand.logo_url` whose origin differs from `window.location.origin` (line 174). Additionally, line 175 (`if (url.protocol !== 'https:' && url.origin !== window.location.origin)`) is unreachable dead code because line 174 already returns `''` when origins differ. If WordPress offloads media to a CDN, S3/R2 bucket, or media subdomain, cover and brand logo images silently fail to render.
- Failure scenario: Admin configures a CDN or external HTTPS URL for a quotation cover image or company logo; `safeSameOriginImage()` returns `''` and the cover image disappears on the public quotation page.
- Suggested fix: Allow any valid `https:` URL (or same-origin `http:` in local dev) in `safeSameOriginImage()` rather than requiring `url.origin === window.location.origin`.

## Summary

| Severity | Count |
| --- | --- |
| High | 4 |
| Medium | 9 |
| Low | 5 |
| **Total** | **18** |
