# FIX-R2B Report

## Status per Finding

| ID | Status | Summary |
|---|---|---|
| **R2B-2** | **FIXED** | Capped quote `due_amount` and `checkout()` against the active converted order's remaining due (`order.total - order.paid_amount`) without circular DI or `FOR UPDATE` on `vie_order`; rejected settled converted-order checkouts with HTTP 409 `converted_order_settled`; set `can_checkout = false` and `next_purpose = null` in `publicView` / `adminView`; rendered `"Báo giá đã chuyển thành đơn hàng {code}"` and hid checkout CTAs in `public-app` when `can_checkout` is `false`. |
| **R2B-3** | **FIXED** | Updated `PaymentLedger::recordInTx()` unlogged baseline to `$unloggedBaseline = max(0, $orderPaidSnapshot - $beforeTotals['net_paid'])` so pre-ledger `paid_amount` on legacy/restored orders is preserved across subsequent deposits, payments, refunds, and voids while regular orders remain unchanged (`0`). |
| **R2B-7** | **FIXED** | Updated `BookingQuotePolicy::paymentStatus()` to return `'deposit_paid'` whenever `0 < paid < total` and there is no unresolved review; exposed `next_purpose` (`'deposit' \| 'balance' \| null`) on `BookingQuoteService::publicView()` and `adminView()`; hardened `BookingQuoteApp.vue` (`payNow`, `payLabel`, mobile CTA, transfer invalidation) to derive expected purpose from `next_purpose` instead of inferring from `payment_status`. |

---

## What Changed (`file:function`)

- `vielimousine-child/inc/src/Service/BookingQuote/BookingQuotePolicy.php`
  - `paymentStatus()`: replaced `$paid >= $deposit` check with `$paid > 0 && $paid < $total` when `!payment_review`, matching `dueAmount()` and checkout purpose rules (`R2B-7`).
  - `dueAmount()`, `canCheckout()`: added optional `?array $activeOrder = null` cap (`min($due, max(0, $orderTotal - $orderPaid))`) and disabled checkout when capped due `<= 0` (`R2B-2`).
  - `nextPurpose()`: added domain helper returning `'balance'` (`paid_amount > 0`), `'deposit'` (`paid_amount === 0`), or `null` when `!canCheckout(...)` (`R2B-2`, `R2B-7`).
- `vielimousine-child/inc/src/Service/BookingQuote/BookingQuotePaymentService.php` (`checkout()` only; `processWebhook()` and `resolveReview()` untouched)
  - `__construct()`: added optional `?OrderRepository $orderRepo = null` (zero circular DI).
  - `checkout()`: under the existing quote `FOR UPDATE` lock, looks up the active payable order (`pending`/`confirmed`/`completed`) without `FOR UPDATE` on `vie_order`, caps `$amount` via `BookingQuotePolicy::dueAmount($quote, $activeOrder)`, and throws `BookingQuoteException(..., 'converted_order_settled', 409)` in Vietnamese when `$activeOrder !== null && $amount <= 0` (`R2B-2`).
  - `findActivePayableOrder()`: private read-only lookup delegating to `OrderService::findActivePayableOrderInRepo(OrderRepository, $quoteId)` (`R2B-2`).
- `vielimousine-child/inc/src/Service/BookingQuote/BookingQuoteService.php`
  - `__construct()`: added optional `?OrderRepository $orders = null` (zero circular DI).
  - `adminView()`, `publicView()`, `findActivePayableOrderForQuote()`: applied active converted-order cap to `due_amount`, updated `can_checkout`, and added `next_purpose` (`R2B-2`, `R2B-7`).
- `vielimousine-child/inc/src/Service/Payment/PaymentLedger.php`
  - `recordInTx()`: replaced `gross_paid === 0` conditional baseline with `$unloggedBaseline = max(0, $orderPaidSnapshot - $beforeTotals['net_paid'])` (`R2B-3`).
- `vielimousine-child/public-app/src/api/bookingQuote.ts`
  - Added `BookingQuotePurpose` (`'deposit' | 'balance'`) and optional `next_purpose?: BookingQuotePurpose | null` and `converted_order_code?: string | null` on `PublicBookingQuote` (`R2B-2`, `R2B-7`).
- `vielimousine-child/public-app/src/components/BookingQuoteApp.vue`
  - Rendered notice `"Báo giá đã chuyển thành đơn hàng {code}"` when `converted_order_code` is present; hid desktop/mobile pay buttons and QR section whenever `!can_checkout` or `due_amount <= 0`; derived `expectedPurpose`, `payLabel`, and mobile CTA text from server `next_purpose` (with `paid_amount > 0` fallback); surfaced server message on 409 `converted_order_settled` (`R2B-2`, `R2B-7`).

---

## Caller & Label Audit for `paymentStatus` / `payment_status` (R2B-7)

- `BookingQuoteService::publicView` / `adminView` / `orderDraftPayload`: now consistently report `'deposit_paid'` whenever `0 < paid_amount < total` and `!payment_review`, matching `QuoteEmailService::buildContext()` (which already used `$paidTotal > 0 ? 'deposit_paid' : 'unpaid'`).
- `public-app` (`BookingQuoteApp.vue`): displays `'Đã nhận cọc'` for `'deposit_paid'` and now derives checkout purpose from `next_purpose`.
- `admin-app` (not edited, read-only audit):
  - `admin-app/src/types/bookingQuote.ts:3`: union `BookingQuotePaymentStatus` already includes `'deposit_paid'`.
  - `admin-app/src/views/booking-quotes/bookingQuoteForm.ts:157-159`: maps `deposit_paid` to `'Đã thanh toán cọc'`.
  - `admin-app/src/views/booking-quotes/BookingQuoteListView.vue:43,53-54` and `BookingQuoteDetailView.vue:167,581`: renders info badge `'Đã thanh toán cọc'` alongside exact `Đã thu` (`paid_amount`) and `Còn lại` (`remaining_amount`). No runtime or type breakage.

---

## Tests Added / Extended

- `vielimousine-child/inc/tests/unit/booking-quote-domain-test.php`:
  - `R2B-7`: `paymentStatus` returns `'deposit_paid'` for `1_000_000` paid against `3_000_000` deposit / `10_000_000` total; `nextPurpose` transitions `'deposit' -> 'balance' -> null`; `publicView` and `adminView` expose `payment_status = 'deposit_paid'`, `due_amount = 9_000_000`, `next_purpose = 'balance'`.
  - `R2B-2`: `BookingQuotePolicy::dueAmount`, `canCheckout`, and `nextPurpose` cap `7M -> 5M` with a `2M` order coupon and return `[0, false, null]` when the converted order is settled.
- `vielimousine-child/inc/tests/unit/booking-quote-payment-test.php`:
  - `R2B-7`: accepting an underpaid `1M` deposit receipt against a `3M` deposit (`10M` quote) yields `deposit_paid`, `dueAmount = 9M`, `nextPurpose = 'balance'`, and `checkout()` returns `9M` with `purpose = 'balance'`.
  - `R2B-2`: converted quote with `2M` order coupon offers `5M` instead of `7M`; paying `5M` on the order makes `checkout()` throw HTTP 409 `converted_order_settled` and roll back without creating an intent; `draft` linked rows do not cap or block checkout.
- `vielimousine-child/inc/tests/unit/payment-ledger-test.php`:
  - `R2B-3`: legacy order (`total = 10M`, `paid_amount = 2M`, zero `vie_payment_log` rows): `+3M -> 5M partial`, gateway `6M` overpayment rejected with `amount_mismatch`, `+5M -> 10M paid`, `refund 5M -> 5M partial`, `void 3M -> 2M partial`; regular order (`paid_amount = 0`) unchanged across deposit, payment, and refund.
- `vielimousine-child/inc/tests/unit/quote-payment-order-sync-test.php`:
  - `R2B-2` SQLite integration: `10M` quote (`3M` deposit paid) converted with `2M` coupon (`8M` order) exposes `due_amount = 5M`, `can_checkout = true`, `next_purpose = 'balance'`, and `checkout` offers `5M`; after paying `5M` on the order, `publicView` & `adminView` return `can_checkout = false`, `due_amount = 0`, `next_purpose = null`, and `PublicBookingQuoteController::checkout` returns HTTP `409` (`converted_order_settled`).
  - `R2B-7` SQLite integration: `10M` quote (`3M` deposit) with `1M` underpaid transfer accepted via `resolveReview` exposes `payment_status = 'deposit_paid'`, `due_amount = 9M`, `next_purpose = 'balance'` in public/admin views and `200` checkout with `amount = 9M`, `purpose = 'balance'`.

---

## Verification Tails

### 1. `php -l` on changed PHP files
```text
No syntax errors detected in vielimousine-child/inc/src/Service/BookingQuote/BookingQuotePaymentService.php
No syntax errors detected in vielimousine-child/inc/src/Service/BookingQuote/BookingQuotePolicy.php
No syntax errors detected in vielimousine-child/inc/src/Service/BookingQuote/BookingQuoteService.php
No syntax errors detected in vielimousine-child/inc/src/Service/Payment/PaymentLedger.php
No syntax errors detected in vielimousine-child/inc/tests/unit/booking-quote-domain-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/booking-quote-payment-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/payment-ledger-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/quote-payment-order-sync-test.php
```

### 2. Full PHP unit suite (`inc/tests/unit/*.php`)
```text
auth-rate-limit-and-sweep-test.php: --- Auth rate limit & SecuritySweep: 20 passed, 0 failed ---
auth-role-installer-test.php: --- Auth RoleInstaller: 10 passed, 0 failed ---
auth-session-revocation-test.php: --- Auth session & role restriction: 17 passed, 0 failed ---
backup-restore-and-repo-update-test.php: --- Backup, schema reset & repository update: 11 passed, 0 failed ---
booking-quote-domain-test.php: --- Booking quote domain: 115 passed, 0 failed ---
booking-quote-integration-test.php: --- Booking quote integration: 42 passed, 0 failed ---
booking-quote-payment-storage-test.php: --- Booking quote payment storage: 19 passed, 0 failed ---
booking-quote-payment-test.php: --- Booking quote payments: 34 passed, 0 failed ---
booking-quote-pricing-test.php: --- Booking quote pricing: 23 passed, 0 failed ---
booking-quote-workflow-test.php: --- Booking quote workflow: 42 passed, 0 failed ---
child-policy-test.php: --- ChildPolicy: 5 passed, 0 failed ---
coupon-bulk-test.php: --- Coupon bulk: 16 passed, 0 failed ---
coupon-fixes-test.php: --- Coupon fixes: 33 passed, 0 failed ---
fix-befinal-test.php: --- FIX-BEFINAL unit suite: 37 passed, 0 failed ---
hotel-fixes-test.php: --- Hotel & room fixes: 20 passed, 0 failed ---
invoice-numbering-and-vat-test.php: --- Invoice numbering & VAT: 23 passed, 0 failed ---
order-auth-and-public-test.php: --- Order auth & public controller: 25 passed, 0 failed ---
order-bq-and-cancel-test.php: --- Order BQ & cancel fixes: 25 passed, 0 failed ---
order-lifecycle-and-customer-test.php: --- Order lifecycle & customer: 23 passed, 0 failed ---
order-lookup-and-checkout-test.php: --- Order lookup & checkout: 20 passed, 0 failed ---
order-lookup-rate-limit-test.php: --- Order lookup rate limit: 14 passed, 0 failed ---
page-route-limo-missing-link-test.php: Page route tip link: 2 passed
payment-email-test.php: --- Payment email notifications: 19 passed, 0 failed ---
payment-ledger-test.php: --- Payment ledger & webhook fixes: 29 passed, 0 failed ---
phone-normalization-test.php: --- Phone normalization & migration: 16 passed, 0 failed ---
pricing-fixes-test.php: --- Pricing fixes: 20 passed, 0 failed ---
quote-payment-order-sync-test.php: --- Quote payment -> order sync (FIX-NEW9): 24 passed, 0 failed ---
report-scope-and-discount-test.php: --- Reports scope & discount: 10 passed, 0 failed ---
room-allocation-test.php: --- RoomAllocation: 8 passed, 0 failed ---
schema-manager-test.php: --- Schema manager: 18 passed, 0 failed ---
sepay-webhook-signature-test.php: SePay Webhook signature: 6 assertions, 0 failures
validator-test.php: --- Validator: 33 passed, 0 failed ---
```

### 3. `public-app` checks (`npx vue-tsc --noEmit && node --test tests/orderSuccessState.test.ts`)
```text
✔ R2P-1: never allows payment/QR/polling for cancelled, no_show, completed, or refunded across matrix (0.732708ms)
✔ R2P-1: zero remaining balance disables payment and shows success banner (0.078292ms)
✔ R2P-1: partial payment pollingStopped copy updates cleanly (0.117209ms)
ℹ tests 3
ℹ suites 0
ℹ pass 3
ℹ fail 0
ℹ cancelled 0
ℹ skipped 0
ℹ todo 0
ℹ duration_ms 78.727209
```

---

## Blocked / Handoff

1. **`BookingQuotePaymentService::processWebhook()` / `reviewReason()` (off-limits per task constraint: `checkout() only; do NOT touch resolveReview or processWebhook`):**
   - `reviewReason()` currently checks `$this->policy->dueAmount($quote) !== (int) $intent['expected_amount']` without passing `$activeOrder`. When `checkout()` caps an intent to the converted order's remaining due (e.g. `5M` instead of `7M` due to an order coupon), the incoming `5M` SePay webhook will be retained as `review_required` (`current_due_mismatch`) for staff acceptance rather than auto-accepted unless `reviewReason()` also passes `$this->findActivePayableOrder((int) $quote['id'])` to `$this->policy->dueAmount($quote, $activeOrder)`.
2. **`admin-app` quote types & badge copy (not owned; report only):**
   - `admin-app/src/types/bookingQuote.ts` can optionally declare `next_purpose?: 'deposit' | 'balance' | null`.
   - `admin-app/src/views/booking-quotes/bookingQuoteForm.ts:158` displays `'Đã thanh toán cọc'` for `deposit_paid` (including accepted underpaid deposits, alongside exact `Đã thu` / `Còn lại` figures); no change required unless UX wants a separate partial-deposit label.
