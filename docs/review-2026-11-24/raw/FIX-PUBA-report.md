# FIX-PUBA Report — Public Booking SPA Fixes

## Changes by Finding ID

- **PUBA-1** (`vielimousine-child/public-app/src/components/MobileCta.vue:4,11-19`)
  - Imported `appliedCoupon` from `@/composables/useBookingState`.
  - Computed `couponDiscount = Math.min(appliedCoupon.discount, quote.value.total)` and updated `totalText` to render `formatVND(Math.max(0, quote.value.total - couponDiscount.value))`, matching `BookingWidget.vue`.

- **PUBA-2** (`vielimousine-child/public-app/src/composables/useQuotes.ts:27-35`, `vielimousine-child/public-app/src/composables/useBookingState.ts:126-131`, `vielimousine-child/public-app/src/components/RoomCard.vue:139,268-339`, `vielimousine-child/public-app/src/components/SearchBar.vue:7,174-190`, `vielimousine-child/public-app/src/styles/main.css:136-142`)
  - In `refreshQuotes()`, set `priceChecked.value = quotes.size > 0` so `priceChecked` is only enabled when at least one quote succeeds.
  - Exported `quoteErrorSummary` from `useBookingState.ts` when all quotes fail.
  - In `RoomCard.vue`, updated `buildOption()` to display `'Không tính được giá — thử lại'` with `hint: e` on `state === 'error'`, rendered hints for `'quote'`, `'unavailable'`, and `'error'`, and disabled the room/combo pick buttons when `state === 'error'`.
  - In `SearchBar.vue` and `main.css`, rendered a danger error banner (`.vh-search-hint-err`, `role="alert"`) when `!priceChecked && quoteErrorSummary`.

- **PUBA-3** (`vielimousine-child/public-app/src/components/SearchBar.vue:18-48,111-121`, `vielimousine-child/public-app/src/composables/useBookingState.ts:138-167`)
  - Computed `minCheckout = addDays(checkin, 1)` and bound `:min-date="minCheckout"` on the checkout `DatePicker`.
  - Updated the `checkin` and `checkout` watchers in `SearchBar.vue` to auto-advance `checkout` to `addDays(checkin, 1)` whenever `checkin >= checkout`.
  - In `prefillFromQuery()`, validated `checkin` and `checkout` against `^\d{4}-\d{2}-\d{2}$` (and valid calendar date), `ci >= today`, and `co > ci`, falling back to `defaultDates()` when invalid.

- **PUBA-4** (`vielimousine-child/public-app/src/components/HotelDetailApp.vue:65-99`)
  - Replaced the uncleaned 700ms `setTimeout` in `onMounted` with an async flow that awaits `nextTick()` (so `prefillFromQuery()` watchers settle without clearing quotes), awaits `refreshQuotes()` (and `fetchQuoteForRoom(id, bt)` if needed), sets `priceChecked.value = true` when the quote is available, calls `setSelection(id, bt)`, and guards against unmount with `disposed`.

- **PUBA-7** (`vielimousine-child/public-app/src/components/InlineCheckout.vue:54-56,154-166,178,281`)
  - Parameterized `validateContact(forOrder = !isQuoteMode.value)` so pickup/dropoff and VAT fields are only validated for order creation (`forOrder === true`), allowing combo quote inquiries (`isQuoteMode === true`) to submit with name and phone while pickup/dropoff and VAT fieldsets are hidden.
  - Added a watcher on `isQuoteMode` to reset `vatEnabled.value = false` when entering quote mode.

- **PUBA-8** (`vielimousine-child/public-app/src/components/InlineCheckout.vue:27,58-77,99-145,183-195,456-486`)
  - Added `@keydown.enter.prevent="applyCoupon"` on the coupon `InputText` so pressing Enter validates the coupon instead of submitting the form.
  - In `submitOrder()`, if `form.coupon_code.trim()` differs from `appliedCoupon.code`, awaited `applyCoupon()` first and aborted order submission when the code is invalid.
  - Cleared `couponStatus` and `form.coupon_code` when `appliedCoupon.code` is reset or when room/bookingType/dates change.
  - Passed `hotel_id: hotel.id || undefined` to `POST coupons/validate`, added `couponLoading` state, and added a `"Bỏ mã"` button (`removeCoupon()`).

- **PUBA-9** (`vielimousine-child/public-app/src/components/InlineCheckout.vue:25,68-78,147-152,231-232`)
  - Converted `idemKey` to `ref(uuidv4())` and regenerated it on selection/date changes, in `changeRoom()`, and after a successful order creation.
  - Reset `inquirySent.value = false` and `errorMsg.value = ''` in `changeRoom()` and in the watcher on `[selection.roomId, selection.bookingType, search.checkin, search.checkout]`.

- **PUBA-10** (`vielimousine-child/public-app/src/components/InlineCheckout.vue:170,181,279-282,500-510`)
  - Added `if (submitting.value) return;` at the top of `submitOrder()` and `submitInquiry()`, set `submitting.value = true` before the first `await`, and bound `:disabled="submitting"` on the submit `<Button>`.

- **PUBA-11 (Frontend half)** (`vielimousine-child/public-app/src/components/SuccessApp.vue:193-196,354-360`, `vielimousine-child/public-app/src/api/types.ts:156-158`)
  - Computed `customerEmail` from `order.value?.customer_email || order.value?.customer_email_masked`.
  - Displayed `"Email xác nhận đã gửi đến {customerEmail}. Vui lòng kiểm tra hộp thư (cả Spam)."` only when `customerEmail` is non-empty, and fell back to neutral confirmation wording (`"Thông tin xác nhận đơn đặt phòng đã được ghi nhận trên hệ thống. Vui lòng lưu lại mã đơn {order.code} để tra cứu khi cần."`) without claiming any delivery channel when absent.

- **PUBA-12** (`vielimousine-child/public-app/src/components/SuccessApp.vue:18-27,109-142,176-184,210-268,275,339`)
  - Extended polling window using backoff (`15 × 8s` then `16 × 30s`, ~10 minutes total) and tracked `pollingStopped = ref(false)`.
  - Updated the pending warning banner and bank transfer subtitle to instruct the user to click `"Kiểm tra trạng thái"` when `pollingStopped` is true.
  - Restarted polling from `refresh()` and `payNow()` when the order is still pending.
  - Hid the `"Thử lại"` button when `code` or `phone` query params are missing (`v-if="error && !order && code && phone"`).

- **PUBA-15** (`vielimousine-child/public-app/src/components/InlineCheckout.vue:377-486`, `vielimousine-child/public-app/src/components/SearchBar.vue:159-161`, `vielimousine-child/public-app/src/components/RoomCard.vue:50-124,180-191,269-362`, `vielimousine-child/public-app/src/styles/main.css:419-451`)
  - Associated all 10 checkout form labels with their controls via `for` and `id`/`input-id`, added `id="vh-coupon-code"` and `aria-label="Mã giảm giá"` on the coupon input, and added `:for`/`input-id` (`vh-child-age-${i}`) on child-age `InputNumber` controls in `SearchBar.vue`.
  - Removed invalid `:aria-pressed` from `<div class="vh-opt">` containers and placed `:aria-pressed` on the interactive `<Button>` elements in `RoomCard.vue`.
  - Added `@keydown.space.prevent="openLightbox()"` on the room thumbnail zoom trigger, focused the close button on lightbox open, trapped `Tab`/`Shift+Tab` focus inside the modal lightbox, and restored focus to the trigger on close.
  - Enlarged `.vh-room-dot` hit targets to `24×24px` while rendering the `7×7px` visual dot via `::after`.

- **PUBA-16** (`vielimousine-child/public-app/src/styles/booking-quote.css:131`)
  - Restyled `.bq-alert` from green success colors to danger colors (`color: #b42318; border: 1px solid #fecdca; background: #fef3f2;`).

## Verification Output

Command:
```bash
cd vielimousine-child/public-app && npx vue-tsc --noEmit
```

Output (last lines):
```text
(no errors — exited with code 0)
EXIT_CODE=0
```

## PUBB-4 handoff (this pass)
- `vielimousine-child/public-app/src/entries/success.ts`: after `app.mount(el)`, sets `hidden` on `[data-vie-success]` so the legacy fallback block stays hidden once Vue mounted.
- Backend contract: `SuccessApp.vue` handles `customer_email`, `customer_email_masked`, and absent email (neutral wording, no false "email sent" claim). `api/types.ts` types both as optional.
- Re-verified `npx vue-tsc --noEmit`: clean.
