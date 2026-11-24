# CHECK-R2B — independent fix check

Scope: the owned files of FIX-R2B (BookingQuotePolicy, BookingQuotePaymentService checkout/ctor, BookingQuoteService, PaymentLedger, public-app bookingQuote.ts and BookingQuoteApp.vue, and four unit tests). The working tree also holds earlier packages' uncommitted changes in the same files; only the R2B hunks were judged.

## Verdicts

| ID | Verdict | Note |
|---|---|---|
| R2B-2 | **PARTIAL** | The checkout, view and UI cap is correct and live in production. `Container::get` autowires every class-typed parameter, nullable included (Container.php:24-28), so `?OrderRepository` is injected, never null. `OrderRepository` has no service dependencies, so there is no DI cycle. The integration test resolves the full graph through `Container::get` (quote-payment-order-sync-test.php:923-931). **Gap:** the webhook path is not aligned with the cap. `reviewReason()` (BookingQuotePaymentService.php:637) still compares `dueAmount($quote)` without the active order. So the capped intent this fix creates (for example 5M instead of 7M) is always retained as `review_required / current_due_mismatch`, fires PAYMENT_NEEDS_REVIEW and needs a staff accept. The customer is no longer invited to overpay, but auto-acceptance of the capped amount is lost. The fixer flagged this as handoff #1. No test pays a capped intent. The CapB test (L1413-1416) was changed to pay a pre-conversion 1.5M intent instead. |
| R2B-3 | **FIXED** | `baseline = max(0, snapshot − net_paid_before)` (PaymentLedger.php:76). For normal orders snapshot equals net_paid, so the baseline is 0 and nothing changes. `net_paid` is not clamped (L292), so refunds and voids of baseline money stay consistent with no double count. Trace: legacy 2M, refund 2M gives net −2M and paid 0; the next call gives baseline 2M and current 0. The quote-credit path also goes through `recordInTx` (OrderService.php:1187). No other `paid_amount` writer exists outside the ledger. |
| R2B-7 | **FIXED** | `paymentStatus`: 0 gives `unpaid`, `0<paid<total` gives `deposit_paid`, `paid>=total` gives `paid`. Domain-test assertions L112-127 cover all three plus overpayment. Every consumer was checked. `orderDraftPayload.quote_payment_status` is only typed in admin `types/order.ts:138`, never rendered. QuoteEmailService builds its own label from `paidTotal` and is unaffected. Admin list and detail map `deposit_paid` to the info badge "Đã thanh toán cọc", and the type union already includes it. No SQL filter uses `deposit_paid`. In public-app, `payNow`, `payLabel` and the mobile CTA all derive from `next_purpose`, so the "Trạng thái hoặc số tiền đã thay đổi" lockout is gone. |

## New issues

1. **Medium (R2B-2 follow-up)**: BookingQuotePaymentService.php:637. Change it to `$this->policy->dueAmount($quote, $this->findActivePayableOrder((int) $quote['id']))`.
   - Add a test to scenario 9 of quote-payment-order-sync: pay the 5M capped intent via webhook. Expect `accepted` with reason `null`, quote paid 8M, the order settled, and `can_checkout=false`.
   - After this change, a stale pre-conversion intent (CapB, L1416) becomes `current_due_mismatch` review instead of auto-accept plus overflow. That is arguably better, but the CapB assertion must be updated.
   - It was not edited here: `processWebhook`/`reviewReason` are outside this package's scope ("checkout and constructor" only), and other workers may own that region.
2. **Low, medium on large `vie_order` tables (performance)**: every call to `adminView`/`publicView` now runs `findActivePayableOrderForQuote`. The list endpoint maps `adminView` over every row (BookingQuoteService.php:42). For an unconverted published quote with due > 0, which is the common case, `findActiveByBookingQuoteId` misses on the indexed column and falls back to a `draft_payload LIKE '%…%'` full scan of `vie_order` (OrderRepository.php:411-426). That is N scans per list page.
   - Public `show` performs the lookup twice: in `publicView`, then again through `findConvertedOrderCodeByPublicId` in the controller.
   - Fix: skip the order lookup in `list()`, or batch-load with `booking_quote_id IN (…)`. Use a column-only lookup for views. In `publicView`, set `converted_order_code` from the `$activeOrder` already loaded.
3. **Low (copy)**: admin-app `bookingQuoteForm.ts:158` labels an accepted underpaid deposit (for example 1M of 3M) "Đã thanh toán cọc". The exact Đã thu / Còn lại figures sit beside it, so this is optional, for example "Đã thanh toán một phần". `admin-app/src/types/bookingQuote.ts` could also declare `next_purpose?: 'deposit' | 'balance' | null` (optional).
4. **Nit**: the inline fallback in `findActivePayableOrder` (PaymentService L108-160) and `findActivePayableOrderForQuote` (QuoteService L444-500) duplicates `OrderService::findActivePayableOrderInRepo`. It is harmless.

The public-app UX checks found no issues:
- The notice "Báo giá đã chuyển thành đơn hàng {code}" and the settled notice have correct diacritics.
- `bq-notice-primary` exists (booking-quote.css:106).
- The desktop button, the mobile CTA (CSS-gated at L135/L178-179) and the QR section are all `v-if`-gated on `isCheckoutAllowed` (`can_checkout && due_amount > 0`).
- The stale-transfer invalidation still fires on `!can_checkout`, `due<=0`, a due change, a `payment_status` change, or a `next_purpose` change.
- Polling stops once checkout is closed, unless the quote is in review.
- `converted_order_code` only refers to pending, confirmed or completed orders.

## Edits made
None.

## Command tails
- `php -l`: the 4 source files and 4 tests all report "No syntax errors detected".
- PHP unit loop: all 32 files pass with 0 failures, including booking-quote-domain 115, booking-quote-payment 34, payment-ledger 29, quote-payment-order-sync 24, booking-quote-integration 42 and booking-quote-workflow 42.
- public-app: `npx vue-tsc --noEmit` is clean; `node --test tests/orderSuccessState.test.ts` gives 3 pass, 0 fail.
- admin-app: `npx vue-tsc --noEmit` is clean; `npx vitest run` gives 26 files and 92 tests passed.
