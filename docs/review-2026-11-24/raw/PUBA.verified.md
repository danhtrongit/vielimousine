# PUBA verified (public booking Vue SPA)

Verifier notes: paths relative to repo root; SPA = vielimousine-child/public-app/src.

### PUBA-1. Sold-out display in BookingWidget/MobileCta; MobileCta ignores coupon discount
- Verdict: ADJUSTED  · Final severity: medium
- Location: vielimousine-child/public-app/src/components/MobileCta.vue:11-15 (coupon part only)
- Evidence: Part A is FALSE. `PriceCalculator::emptyBreakdown` (inc/src/Service/Pricing/PriceCalculator.php:137-148,~240) always sets `requiresQuote: true` together with `unavailable_date`, so `requires_quote===false` with `unavailable_date` set never happens; BookingWidget.vue:66,109 and MobileCta.vue:13 already show "Liên hệ" for sold-out rooms. Part B is TRUE: MobileCta.vue:14 shows `formatVND(quote.total)` without `appliedCoupon.discount`, while BookingWidget.vue:58-68 deducts it; main.css:1320 hides `.vh-sidebar` (BookingWidget, mounted from entries/hotel.ts:36) at <=768px and InlineCheckout has no total, so mobile users never see the discounted total (display only; server charges the discounted amount).
- Fix recipe: In MobileCta.vue import `appliedCoupon`; compute `couponDiscount = Math.min(appliedCoupon.discount, quote.total)` and show `Math.max(0, quote.total - couponDiscount)` (same as BookingWidget.vue:58-68). Optionally extract a shared `useDiscountedTotal(quote)` composable. Drop the "unavailable_date" part of the suggestion. Test: apply coupon on a 375px viewport, assert sticky bar total = total - discount; reset coupon -> total returns to undiscounted.
- Fix area: public-app

### PUBA-2. Quote API errors swallowed into priceChecked = true with blank prices and enabled buttons
- Verdict: ADJUSTED  · Final severity: medium
- Location: vielimousine-child/public-app/src/composables/useQuotes.ts:27-35 ; components/RoomCard.vue:89,239,244,248,275,284
- Evidence: `refreshQuotes` always sets `priceChecked=true` after `Promise.all` (fetchQuoteForRoom catches errors into `quoteErrors`). RoomCard `buildOption` returns `total:''` for errors and the hint is rendered only for `state==='quote'` (lines 239/275), buttons are `:disabled="!priceChecked || loading"` so remain enabled; SearchBar.vue:151 shows green "Giá đã cập nhật". Triggers: 422 `checkout phải sau checkin` (QuoteValidation::crossValidate), 429 from `RateLimiter::check('quote',30,60)` (QuoteController.php:17; each click sends 2 x rooms requests, so >=8 rooms and a second click within a minute hits it). Impact is confusing UX, not wrong money (server re-validates at order time), so medium not high.
- Fix recipe: (1) in `refreshQuotes` set `priceChecked = true` only if at least one quote succeeded, else expose `quoteErrors` summary; (2) RoomCard: render error hint for `state==='error'` and show "Không tính được giá — thử lại"; disable pick buttons when `state==='error'`; (3) SearchBar: show an error banner (red) when all quotes failed; (4) reduce request volume (lazy-fetch combo, or raise/exempt limit for `/quote` per IP). Test: mock 422/429 and assert banner is not green, buttons disabled, error text visible.
- Fix area: public-app

### PUBA-3. SearchBar allows checkout <= checkin and does not advance checkout
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/public-app/src/components/SearchBar.vue:19-22,76-96 ; composables/useBookingState.ts:132-149
- Evidence: checkout DatePicker has `:min-date="today"` and the watchers only mirror values; moving checkin past the default checkout (tomorrow) leaves checkout earlier, and `/quote` returns 422 (QuoteValidation.php:33). prefillFromQuery also does not validate.
- Fix recipe: checkout `:min-date="addDays(checkin,1)"`; in `watch(checkin)` set `checkout = addDays(v,1)` when `v >= checkout`; in `prefillFromQuery` validate `^\d{4}-\d{2}-\d{2}$`, `ci >= today`, `co > ci` else fall back to defaults. Test: set checkin = today+7 and assert checkout = today+8; prefill with `?checkin=2026-12-10&checkout=2026-12-09` yields defaults.
- Fix area: public-app

### PUBA-4. Deep-link ?room_id= selects room without fetching quotes
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/public-app/src/components/HotelDetailApp.vue:65-80
- Evidence: onMounted calls `setSelection` after 700ms; `refreshQuotes` is only called from SearchBar.vue:59, so `getQuote` is undefined: InlineCheckout `isQuoteMode` false (InlineCheckout.vue:45-51), MobileCta '—', widget empty, `applyCoupon` errors at InlineCheckout.vue:78-80. Also the timer is not cleared on unmount.
- Fix recipe: in onMounted when `room_id` valid: `await refreshQuotes()` (or `fetchQuoteForRoom(id, bt)`) then set `priceChecked=true` and `setSelection(id,bt)`; replace the 700ms timeout; keep the search watcher in useQuotes.ts:14 from clearing it (run after prefill settles, e.g. `await nextTick()`). Test: load page with `?room_id=X&booking_type=combo&checkin=..&checkout=..` and assert quote present, widget filled, coupon applies.
- Fix area: public-app

### PUBA-5. PriceCalendar disables stock===0 dates for checkout selection
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/public-app/src/components/PriceCalendar.vue:124-140,170
- Evidence: Real but narrow. Clicking a start date auto-sets checkout = start+1 (line 130), so a 1-night stay works with no second click; spanning a sold-out night produces an `unavailable_date` quote that degrades gracefully to "Liên hệ báo giá" (PriceCalculator.php:106-110). Resetting `priceChecked` after calendar edits is the intended design of useQuotes.ts:14-19 (search edit = stale prices), so "no refresh on Xác nhận" is not a bug.
- Fix recipe: In pickDay, in `end` mode allow clicking the first stock===0 date as checkout (disabled only if a sold-out night lies strictly before it); optionally call `refreshQuotes()` on dialog confirm. Test: night 11/12 stock 0 -> 10/12 -> 11/12 selectable; 10/12 -> 12/12 disabled.
- Fix area: public-app

### PUBA-6. BookingWidget ticketPerSeat averages adult and child
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/public-app/src/components/BookingWidget.vue:22-57
- Evidence: Copied from reviewer: breakdown intermediate lines can be skewed when child ticket rate differs; totals unaffected.
- Fix recipe: n/a (low).
- Fix area: public-app

### PUBA-7. Combo quote inquiries blocked by hidden pickup/dropoff validation
- Verdict: CONFIRMED  · Final severity: high
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:114-126,132-134,225-227,346,368
- Evidence: `submitOrder` -> `submitInquiry` (isQuoteMode) -> `validateContact()` which requires pickup/dropoff when `isCombo` and VAT fields when `vatEnabled`, but pickup fieldset renders only for `!isQuoteMode && isCombo` and VAT for `!isQuoteMode`. A sold-out/over-capacity combo inquiry therefore fails with "Đơn combo cần nhập điểm đón..." on invisible fields (only workaround: switch to "Chỉ phòng"). Inquiry is the designated sold-out path, so core flow broken.
- Fix recipe: Split `validateContact(forOrder)`: base name/phone check always; pickup/dropoff and VAT checks only when `!isQuoteMode.value`. Also reset `vatEnabled=false` when entering quote mode. Test: combo + `requires_quote` quote, fill name/phone only, submit -> POST public/quote-inquiries is sent.
- Fix area: public-app

### PUBA-8. Enter in coupon input submits order without coupon; stale coupon UI
- Verdict: CONFIRMED  · Final severity: high
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:74-107,160,317,397-407 ; composables/useBookingState.ts:82-86
- Evidence: coupon `InputText` is inside `<form @submit="submitOrder">` with a type=submit button, so Enter triggers implicit submission; `body.coupon_code` is added only when `appliedCoupon.code` (line 160), so an unapplied typed code is silently dropped and the order is created at full price. `setSelection` calls `resetCoupon()` (useBookingState.ts:85) but InlineCheckout never clears `couponStatus`/`form.coupon_code` when selection changes via RoomCard.pick/changeRoom (only `switchType` does), leaving a green "Đã áp dụng" badge. Point (3): `coupons/validate` is called without hotel_id so hotel-restricted coupons (CouponService.php:72-73) pass preview and are rejected only at order time (handled by the `coupon_invalid` branch at line 202) - minor.
- Fix recipe: `@keydown.enter.prevent="applyCoupon"` on coupon input; in submit, if `form.coupon_code.trim()` differs from `appliedCoupon.code`, await `applyCoupon()` first and abort submit unless valid or field empty; `watch(() => appliedCoupon.code, c => { if(!c){ couponStatus=null; form.coupon_code='' } })` or watch selection/search; pass `hotel_id: hotel.id`; add a "Bỏ mã" button; add loading state. Test: type code + Enter -> coupon validated, no POST orders; change room -> badge and input cleared.
- Fix area: public-app

### PUBA-9. inquirySent and idemKey never reset in InlineCheckout
- Verdict: ADJUSTED  · Final severity: high
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:25,29,109-112,250,268-274
- Evidence: InlineCheckout is mounted once (HotelDetailApp.vue:100); `inquirySent` is set at line 250 and never reset (changeRoom only clears selection), and the template renders the thank-you branch whenever `room` is truthy, so after any inquiry every later room selection (including bookable rooms) shows "Đã gửi yêu cầu..." until page reload, while the thank-you's own button says "Chọn phòng khác". Realistic path on a sold-out date -> core booking flow blocked, hence high. idemKey part: server returns the existing order for the same key regardless of payload (OrderService.php:45-49), but orders only persist on success and success redirects away, so only a bfcache/back-navigation edge; low impact.
- Fix recipe: in `changeRoom()` and a `watch([selection.roomId, selection.bookingType, search.checkin, search.checkout])` set `inquirySent=false; errorMsg=''`; make `idemKey` a `ref` regenerated after a successful create or when items change. Test: send inquiry, click "Chọn phòng khác", pick another room -> form shows.
- Fix area: public-app

### PUBA-10. No in-flight guard in submitOrder/submitInquiry
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:128-139,225-262
- Evidence: Real (no `if (submitting.value) return`; Button `loading` does not stop Enter in inputs), but orders carry an idempotency key (line 176) and the inquiry endpoint is rate-limited to 10/5min (QuoteInquiryController.php:20); worst case is a duplicate inquiry row/email.
- Fix recipe: `if (submitting.value) return;` at top of submitOrder and submitInquiry; set `submitting=true` before first await. Test: dispatch two submit events synchronously, assert one POST.
- Fix area: public-app

### PUBA-11. OrderLookupController omits customer_email; SuccessApp always says email sent "đến số điện thoại"
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/inc/src/Http/Controllers/OrderLookupController.php:99-122 ; public-app/src/components/SuccessApp.vue:288-293
- Evidence: Payload has customer_name/phone but no customer_email, so `order.customer_email` is always undefined and the fallback "số điện thoại của bạn" sentence always renders, even when no email was given.
- Fix recipe: Backend: add `has_customer_email` (bool) and optionally masked `customer_email_masked` (e.g. `a***@gmail.com`) to the lookup response (do not expose the full address on a code+phone lookup). SuccessApp: show "Email xác nhận đã gửi đến {masked}" only when present; otherwise "Vie Limo sẽ liên hệ qua số điện thoại/Zalo {phone}". Update api/types.ts OrderLookup. Test: lookup of order with/without email asserts both messages.
- Fix area: backend-php

### PUBA-12. SuccessApp polling stops after 2 minutes while banner promises auto-update
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/public-app/src/components/SuccessApp.vue:21,164,186-200,210-215,274
- Evidence: MAX_POLLS=15 x 8s = 120s then `clearInterval` silently; banner (line 164) and bank box (line 274) keep saying the page auto-updates; manual refresh()/payNow() never restart polling. Bank transfer + webhook can exceed 2 minutes, leaving "Chờ thanh toán" stale (manual "Kiểm tra trạng thái" does still work). The missing code/phone case is only reachable via hand-edited URLs (low).
- Fix recipe: Extend window (e.g. backoff 8s->30s up to 10 min) and track `pollingStopped` ref; when stopped, change banner text to "Bấm Kiểm tra trạng thái để cập nhật"; restart polling from `refresh()` if order still pending; hide "Thử lại" when `!code||!phone`. Test: fake timers, advance >120s with pending order -> text changes / polling continues; paid response stops polling.
- Fix area: public-app

### PUBA-13. SuccessApp hides discount breakdown, undefined :key, redundant button
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/public-app/src/components/SuccessApp.vue:244,267-271,273-304
- Evidence: Copied from reviewer.
- Fix recipe: n/a (low).
- Fix area: public-app

### PUBA-14. Meta Pixel InitiateCheckout never fired; hotel_slug unused
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:190-197
- Evidence: Copied from reviewer.
- Fix recipe: n/a (low).
- Fix area: public-app

### PUBA-15. Checkout inputs lack label association; aria-pressed on divs; lightbox a11y; 7px dots
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:321-402 ; SearchBar.vue:133-146 ; RoomCard.vue:132-140,223,259,295-311 ; styles/main.css:422-431
- Evidence: Bare `<label>` siblings with no `for`/`input-id` (InlineCheckout 322-391; coupon input 400 has no label at all; SearchBar 134), `aria-pressed` on `<div class="vh-opt">`, role=button zoom only handles Enter, lightbox has no focus move/trap, `.vh-room-dot` is 7x7px. All verified.
- Fix recipe: Add `input-id`/`id` + `<label :for>` for every field and `aria-label="Mã giảm giá"`; remove aria-pressed from divs (or move to the buttons); add `@keydown.space.prevent` on zoom; focus close button on lightbox open and restore on close (aria-modal needs trap); enlarge dot hit area via padding/`::after` to >=24px. Test: axe-core run on checkout form; click label focuses input.
- Fix area: public-app

### PUBA-16. BookingQuoteApp error alerts styled green
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/public-app/src/styles/booking-quote.css:131 ; components/BookingQuoteApp.vue:541-542
- Evidence: `.bq-alert` (color #006b35 on #eefaf3) is used only for refreshError/payError (lines 541-542), i.e. error messages appear in the success palette. The empty-`lines` header claim is speculative and not verified; ignore it.
- Fix recipe: Restyle `.bq-alert` to danger colors (e.g. #b42318 on #fef3f2 with 1px #fecdca border); keep role="alert". Test: visual/snapshot of payError state.
- Fix area: public-app

### PUBA-17. Brand typo "Vie Lim" and hover style on static payment box
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/public-app/src/components/InlineCheckout.vue:271,313,314,411
- Evidence: Copied from reviewer (typo lines 271/313/314 do exist).
- Fix recipe: n/a (low).
- Fix area: public-app

### PUBA-18. safeSameOriginImage blocks CDN images
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/public-app/src/components/BookingQuoteApp.vue:170-180
- Evidence: Copied from reviewer.
- Fix recipe: n/a (low).
- Fix area: public-app

| ID | final severity | verdict | fix area |
| --- | --- | --- | --- |
| PUBA-1 | medium | ADJUSTED | public-app |
| PUBA-2 | medium | ADJUSTED | public-app |
| PUBA-3 | medium | CONFIRMED | public-app |
| PUBA-4 | medium | CONFIRMED | public-app |
| PUBA-5 | low | ADJUSTED | public-app |
| PUBA-6 | low | UNVERIFIED-LOW | public-app |
| PUBA-7 | high | CONFIRMED | public-app |
| PUBA-8 | high | CONFIRMED | public-app |
| PUBA-9 | high | ADJUSTED | public-app |
| PUBA-10 | low | ADJUSTED | public-app |
| PUBA-11 | medium | CONFIRMED | backend-php |
| PUBA-12 | medium | CONFIRMED | public-app |
| PUBA-13 | low | UNVERIFIED-LOW | public-app |
| PUBA-14 | low | UNVERIFIED-LOW | public-app |
| PUBA-15 | medium | CONFIRMED | public-app |
| PUBA-16 | medium | CONFIRMED | public-app |
| PUBA-17 | low | UNVERIFIED-LOW | public-app |
| PUBA-18 | low | UNVERIFIED-LOW | public-app |
