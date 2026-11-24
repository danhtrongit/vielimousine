# Fix Report: FIX-THEME

## Summary by Finding ID

- **PUBB-4** — **PARTIAL** (owned theme/JS parts **FIXED**; optional belt-and-braces in `public-app/src/entries/success.ts` is unowned — see Blocked / handoff)
  - `vielimousine-child/inc/templates/frontend/success.php`: removed the inline 800ms `setTimeout` fallback script so `[data-vie-success]` stays `display:none` while deferred Vue module scripts download.
  - `vielimousine-child/inc/assets/js/vie-public.js` (`mountSuccessFallback`): moved the Vue mount check from `DOMContentLoaded` to `window.load` (or immediate if `document.readyState === 'complete'`), unhiding `[data-vie-success]` and calling `initSuccess()` only when `[data-vie-public-success]` is empty or still holds `<noscript>`, and keeping it hidden when Vue mounted.
- **PUBB-1** — **FIXED**
  - `vielimousine-child/templates/page-route-limo.php`: escaped all ACF and post outputs in HTML/attribute/URL/rich-text contexts (`esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`, with `function_exists` fallbacks so the minimal stub unit test continues passing), dropped `javascript:`/`data:`/`vbscript:` URLs (and removed the `javascript:void(0)` fallback on `lists_banner_promotion`), and added `rel="noopener noreferrer"` on `target="_blank"` links.
- **PUBB-5** — **FIXED**
  - `vielimousine-child/inc/assets/js/vie-public.js` (`initSuccess`): kept the polling interval running across transient `null` results instead of clearing on first failure, updated `.vh-success-banner-warn` copy when `maxPolls` expires to prompt clicking "Kiểm tra trạng thái", and restored `[data-vie-refresh]` in a `finally` block (with an inline error notice when `hasLoadedOrder` is true).
- **PUBB-6** — **PARTIAL** (legacy JS **FIXED**; optional `customer_email_masked` in `OrderLookupController.php` is unowned)
  - `vielimousine-child/inc/assets/js/vie-public.js` (`renderSuccessSummary`): omitted the `"Email xác nhận đã được gửi đến số điện thoại của bạn"` sentence when neither `order.customer_email` nor `order.customer_email_masked` is present, and added a dedicated partial-payment banner (`✓ Đã ghi nhận thanh toán {paid}. Còn lại {remaining} — trang này sẽ tự cập nhật.`).
- **PUBB-9** — **FIXED**
  - `vielimousine-child/inc/assets/js/vie-public.js` (`initCheckout`, `initHotelDetail`): tracked `couponDiscount` in state, included it in summary/widget discount rows and net totals, and cleared `appliedCoupon`/`couponDiscount` + status badge when inputs change (`refreshQuote` / `refreshAllQuotes`) or when `coupon_invalid` returns on submit.
- **PUBB-10** — **FIXED**
  - `vielimousine-child/inc/templates/frontend/search-form.php`: switched `date()` to `wp_date()` and added `min` attributes to `checkin` / `checkout`.
  - `vielimousine-child/inc/templates/frontend/checkout.php`: switched `date()` to `wp_date()`, added `min` attributes, prefilled `adults` from `$_GET['adults']` (clamped 1..20), and left `room_id` empty instead of `0` when absent.
  - `vielimousine-child/inc/templates/frontend/room-card.php`: resolved `$hotelId` from `get_the_ID()` via `HotelRepository::findByPostId()` when `atts['hotel_id']` is omitted.
  - `vielimousine-child/inc/assets/js/vie-public.js` (`initCheckout`, `initRooms`): passed `adults` in `initRooms` links on `vie:search:apply` and prefilled `adults` from query params in `initCheckout`.
- **PUBB-11** — **FIXED**
  - `vielimousine-child/templates/page-route-limo.php`: initialized `$autoplay = get_field('autoplay');` and `$swiper_data = '';` before line 297, and added the missing closing `</div>` for `<div class="container">` before `</section>`.
- **PUBB-12** — **FIXED**
  - `vielimousine-child/inc/src/Frontend/PublicAssets.php` (`enqueue`, `asModule`, `hasBookingMount`, `pageHasMount`): gated `vie-public` CSS/JS enqueue on `is_singular('hotel') || self::hasBookingMount()` across all booking shortcodes/mount attributes, and updated `asModule()` to inject `type="module"` only on the external `<script src=...>` tag while preserving `$before_handle`/`$after_handle` inline scripts.
- **PUBB-13** — **FIXED**
  - `vielimousine-child/inc/assets/js/vie-public.js`: escaped API error messages with `escapeHtml()` at lines 159 and 336 (`initCheckout` and `initSuccess`).
  - `vielimousine-child/single-hotel.php`: wrapped `get_field('hotel_combo')` with `wp_kses_post()` and added `JSON_HEX_TAG` to `wp_json_encode($roomsData, ...)`.
- **PUBB-14** — **FIXED**
  - `vielimousine-child/single-hotel.php`: changed `<p class="heading-title hotel_single-title">` to `<h1>`, and switched `.hotel_gallery-nav` thumbnails from `'large'` to `'thumbnail'`.
  - `vielimousine-child/inc/src/Frontend/ShortcodeRegistry.php` (`register`, `neutralSuccessDocumentTitle`): hooked `document_title_parts` so pages with `[vie_order_success]` use `'Thông tin đơn đặt phòng'` in `<title>`.
- **PUBB-15** — **FIXED**
  - `vielimousine-child/inc/assets/css/frontend.css`: increased `.vh-copy-btn` touch target to `min-height: 36px` with larger padding.
  - `vielimousine-child/inc/templates/frontend/checkout.php`: added `aria-label="Mã giảm giá"` on `coupon_code`, `role="status" aria-live="polite"` on `[data-coupon-status]`, and `role="alert" aria-live="assertive"` on `[data-error]`.
  - `vielimousine-child/inc/assets/js/vie-public.js`: added `role="status" aria-live="polite"` to `.vh-success-banner`.
  - `vielimousine-child/templates/page-route-limo.php`: converted FAQ `.tab-title` header from `<p class="title">` to `<button type="button" class="title" aria-expanded="false">`.
- **Skipped PUBB findings**:
  - **PUBB-2**, **PUBB-3**, **PUBB-7**, **PUBB-8**, **PUBB-17**: unowned `backend-php` files (`OrderLookupController.php`, `PublicOrderController.php`, `PublicRoomPriceController.php`, `QuoteInquiryController.php`).
  - **PUBB-16**: marked `UNVERIFIED-LOW` in `PUBB.verified.md` (no verified fix recipe).

## Tests Added

- None (unit test files under `vielimousine-child/inc/tests/unit/` are outside owned files; existing `page-route-limo-missing-link-test.php` and all unit tests remain untouched and passing).

## Verification Tails

- `php -l` on all 8 modified PHP files: `No syntax errors detected` on all 8.
- `node --check vielimousine-child/inc/assets/js/vie-public.js`: `vie-public.js syntax OK`.
- Unit suite (`cd vielimousine-child && for f in inc/tests/unit/*.php; do ...`):
  - `booking-quote-domain-test.php: --- Booking quote domain: 100 passed, 0 failed ---`
  - `booking-quote-integration-test.php: --- Booking quote integration: 34 passed, 0 failed ---`
  - `booking-quote-payment-storage-test.php: --- Booking quote payment storage: 16 passed, 0 failed ---`
  - `booking-quote-payment-test.php: --- Booking quote payments: 18 passed, 0 failed ---`
  - `booking-quote-pricing-test.php: --- Booking quote pricing: 18 passed, 0 failed ---`
  - `booking-quote-workflow-test.php: --- Booking quote workflow: 26 passed, 0 failed ---`
  - `child-policy-test.php: --- ChildPolicy: 5 passed, 0 failed ---`
  - `coupon-bulk-test.php: --- Coupon bulk: 16 passed, 0 failed ---`
  - `order-lookup-rate-limit-test.php: --- Order lookup rate limit: 14 passed, 0 failed ---`
  - `page-route-limo-missing-link-test.php: Page route tip link: 2 passed`
  - `room-allocation-test.php: --- RoomAllocation: 8 passed, 0 failed ---`
  - `schema-manager-test.php: --- Schema manager: 18 passed, 0 failed ---`
  - `sepay-webhook-signature-test.php: SePay Webhook signature: 6 assertions, 0 failures`
- Inline PHP smoke assertions: `asModule OK`, `page-route-limo XSS+DOM OK (divs=29)`.

## Blocked / Handoff

- **PUBB-4 (belt-and-braces)**: `vielimousine-child/public-app/src/entries/success.ts` (not owned by `FIX-THEME`) can additionally set `document.querySelector('[data-vie-success]')?.setAttribute('hidden', '')` after `app.mount(el)`.
- **PUBB-6 (optional backend)**: `vielimousine-child/inc/src/Http/Controllers/OrderLookupController.php` (not owned) may optionally return `customer_email_masked`; `vie-public.js` already supports both `customer_email` and `customer_email_masked` and omits the sentence if absent.
