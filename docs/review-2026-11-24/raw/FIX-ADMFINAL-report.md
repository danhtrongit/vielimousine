# FIX-ADMFINAL Report

## Status per Finding

- **BQ-6 (`admin-app` UI & API)**: **FIXED**
  - `vielimousine-child/admin-app/src/types/bookingQuote.ts`: widened `BookingQuotePayment['status']` to `'pending' | 'paid' | 'review' | 'cancelled' | 'dismissed'`, widened `BookingQuotePaymentReceipt['outcome']` to `'accepted' | 'review' | 'dismissed'`, and added `ResolvePaymentReviewPayload`.
  - `vielimousine-child/admin-app/src/api/bookingQuotes.api.ts` (`bookingQuotesApi.resolvePaymentReview`): added `POST /booking-quotes/{id}/payment-review/resolve` returning `Envelope<BookingQuoteDetail>`.
  - `vielimousine-child/admin-app/src/views/booking-quotes/BookingQuoteDetailView.vue` (`hasPendingReview`, `paymentRowStatusLabel`, `paymentRowStatusSeverity`, `requestResolveReview`, `resolvePaymentReview`): renders warning banner whenever `quote.payment_review` is true or `reviewReceipts.length > 0`, renders "Chấp nhận" / "Bỏ qua" buttons per `'review'` receipt when `canMutate` is true (disabling "Chấp nhận" on `'revoked'` quotes), prompts confirmation dialog, tracks per-receipt/action loading state, shows error toast on failure, and refreshes `quote` + `form` from the API response.
- **BQ-4 UI (`admin-app` OrderCreateView)**: **FIXED**
  - `vielimousine-child/admin-app/src/types/order.ts` & `vielimousine-child/admin-app/src/api/orders.api.ts`: added additive `booking_quote_id`, `OrderWizardItem`, `OrderDraftWizardPayload`, `OrderDraftPayload`, and `OrderCreatePayload` types; typed `ordersApi.create` with `OrderCreatePayload | Record<string, unknown>`.
  - `vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue` (`createDefaultWizard`, `postCouponSubtotal`, `rawManualDiscount`, `finalTotal`, `effectiveManualDiscount`, `buildDraftBody`, `submit`, `onMounted`): hydrates `booking_quote_id`, `manual_discount` (`quote_discount`), `quote_paid_amount`, and `sales_user_id` from `draft_payload.wizard` (with `draft_payload` fallback); computes `finalTotal` identically to `OrderService::create()` (`Money::roundVND(max(0, postCouponSubtotal - min(manual_discount, postCouponSubtotal)))`); displays "Giảm giá báo giá" (`-effectiveManualDiscount`) and "Đã thanh toán qua báo giá" (`quote_paid_amount`) on Step 4; sends `booking_quote_id`, `manual_discount`, `draft_id` (excluding the draft itself from duplicate check and letting the server delete it atomically), and `sales_user_id` to `ordersApi.create`; handles 409 duplicate-quote responses with a clear Vietnamese message and clickable link to `/orders/{existing_order_id}` when `meta.existing_order_id` is returned.

## Tests Added / Extended

- `vielimousine-child/admin-app/src/api/bookingQuotes.api.spec.ts` (1 test): verifies `bookingQuotesApi.resolvePaymentReview` posts `{ receipt_id, action }` to `/booking-quotes/{id}/payment-review/resolve` and unwraps `Envelope`.
- `vielimousine-child/admin-app/src/views/booking-quotes/BookingQuoteDetailView.spec.ts` (+2 tests, 9 total): verifies review warning banner, `canMutate` visibility gating on "Chấp nhận" / "Bỏ qua" buttons, confirm dialog, loading indicator, `quote` refresh on accept, dismiss flow, and error toast on API rejection.
- `vielimousine-child/admin-app/src/views/orders/OrderCreateView.spec.ts` (+3 tests, 5 total): verifies draft hydration and `ordersApi.create` payload (`booking_quote_id`, `manual_discount`, `draft_id`, `sales_user_id`), Step 4 display of manual discount + `"Đã thanh toán qua báo giá"` + `OrderService::create()` rounding/capping parity, and 409 duplicate quote handling with link navigation to existing order.

## Verification Tails

```text
$ cd vielimousine-child/admin-app && npx vue-tsc --noEmit && npx vitest run
 ✓ src/views/orders/OrderCreateView.spec.ts (5 tests) 111ms
 ✓ src/views/booking-quotes/BookingQuoteDetailView.spec.ts (9 tests) 216ms
 ✓ src/api/bookingQuotes.api.spec.ts (1 test) 3ms

 Test Files  26 passed (26)
      Tests  85 passed (85)
   Start at  15:11:18
   Duration  3.57s (transform 2.74s, setup 0ms, collect 7.76s, tests 1.19s, environment 8.98s, prepare 1.31s)
```

## Blocked / Handoff

- None for `admin-app` (`FIX-ADMFINAL`). Note: crediting accepted quote receipts into `vie_payment_log` inside `OrderService::create()` remains in the backend Order/Payment scope (per `FIX-BQ-report.md` handoff item 2).

## Recheck (final pass)
- Verified total formula matches OrderService::create() (coupon, then manual capped at post-coupon, roundVND, floor 0). Buttons gated by canMutate (vie_create_booking_quotes); resolve loading/double-click guarded; 409 handled. Added submitting guard in OrderCreateView.submit(). vue-tsc + vitest: 85/85 pass.
- Note: 409 fallback in OrderCreateView treats any 409 with a quote id (not stock_unavailable) as duplicate; acceptable. OrderService.php may be in flux (FIX-BEFINAL).
