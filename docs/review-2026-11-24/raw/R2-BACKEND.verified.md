# R2-BACKEND — verified

Verifier: checked against the CURRENT tree (after FIX-NEW9 and CHECK-NEW9). Paths are under `vielimousine-child/`.

### R2B-1. resolveReview(accept) never credits the converted order and sends no confirmation email
- Verdict: ADJUSTED  · Final severity: low
- Location: inc/src/Service/BookingQuote/BookingQuotePaymentService.php:431-439 (money part, now fixed); :201-244 and inc/src/Email/QuoteEmailService.php:35-55 (the email part that is still open)
- Evidence:
  - **Money part: already fixed by NEW-9.** After commit, `resolveReview` now calls `QuotePaymentOrderSync::handleQuotePaymentReceived($quoteId, $receipt, $updatedQuote)` when the action is `accept` (L431-439).
    - That sync credits the active linked order through `OrderService::creditQuotePaymentsInTx`. This is idempotent per `quote_receipt:<id>` and capped.
    - CHECK-NEW9 test 8 proves this. A mutation that removes the call makes the test fail.
  - **Still open: the customer never gets a payment email.**
    - The webhook review branch fires only `PAYMENT_NEEDS_REVIEW` (an admin mail, L229-243). It never fires `QUOTE_PAYMENT_RECEIVED`.
    - `resolveReview` deliberately does not fire the hook either.
    - So for a receipt accepted through review, the customer `quote_paid` mail and the `admin_quote_paid` mail are never sent, not even once.
    - FIX-NEW9 said it skipped the hook "so the quote-paid emails are not sent again". That reasoning is wrong: they were never sent the first time.
  - Impact is cosmetic or communication only: no money is lost. Staff accepted the receipt by hand, and the public page shows the new status.
- Fix recipe:
  - In `resolveReview`, after the sync call, when the action is `accept` and `$receipt !== null`: call `QuoteEmailService::onQuotePaymentReceived($quoteId, $paymentRecord, $updatedQuote)` directly, resolved from the Container and wrapped in try/catch. Do not re-fire the whole hook, so the sync does not run twice.
  - Build `$paymentRecord` the same way `processWebhook` does at L265-271:
    - `amount` = `received_amount`;
    - `purpose` and `expected_amount` from the intent (load it with `intent_id`);
    - `memo` = invoice.
  - Optionally include a `resolved_by_review` flag in `$extra`, so the template can say "đã đối soát".
  - Test: extend quote-payment-order-sync test 8. Assert exactly one `vie_send_quote_email` queue job (or whatever QuoteEmailService::QUEUE_HOOK is) after accept, and none after dismiss. A replayed resolve returns 409 and queues nothing.
- Fix area: backend-php

### R2B-2. Quote checkout stays open after conversion; receipts above the order's remaining due were silently dropped
- Verdict: ADJUSTED  · Final severity: medium
- Location: inc/src/Service/BookingQuote/BookingQuotePaymentService.php:40-74 (checkout); inc/src/Service/BookingQuote/BookingQuotePolicy.php:64-76 (canCheckout); inc/src/Service/BookingQuote/BookingQuoteService.php:400,429 (`can_checkout` in the views)
- Evidence:
  - **Silent truncation: already fixed by NEW-9.** In `OrderService::creditQuotePaymentsInTx`, any overflow (L1100-1139) now does the following:
    - writes a `quote_payment_overflow` activity row and a `[Cần đối soát]` internal note;
    - returns the overflow in `overflows`;
    - fires `PAYMENT_NEEDS_REVIEW` after commit (`fireQuoteOverflowAlerts`, L1265-1297);
    - is never re-credited or re-alerted (`loadQuoteOverflowKeys`).
    - Tests 5c and 5d cover this.
  - **Still open: the double-pay prompt.**
    - `canCheckout()` and `checkout()` look only at `vie_booking_quote`. After conversion, if the customer pays on the order (VIE code) or a coupon lowers the order total, the quote page still asks for the full quote balance (`dueAmount` = quote total − quote paid).
    - The excess now goes to review with an alert, so the money is tracked. But the customer is invited to overpay, and staff must refund by hand.
    - FIX-NEW9 adds `converted_order_code` to the public view (PublicBookingQuoteController.php:25-26), but public-app does not render it (FIX-NEW9 handoff #5), and `can_checkout` is not affected by it.
  - This is a realistic edge case, so medium rather than high.
- Fix recipe:
  - In `BookingQuotePaymentService::checkout()`, under the quote lock:
    - Resolve the active linked order with `OrderRepository::findActiveByBookingQuoteId($quoteId)`, keeping only status pending/confirmed/completed, the same filter as `OrderService::findActivePayableOrderInRepo`.
    - If one exists, cap `$amount = min(policy due, order.total − order.paid_amount)`.
    - If the cap is ≤ 0, throw `BookingQuoteException('…đã chuyển thành đơn…', 'converted_order_settled', 409)`.
  - Apply the same cap and `can_checkout=false` in `BookingQuoteService` publicView/adminView (L397-429), so the UI matches.
  - Inject the order lookup as an optional dependency, or reuse a static helper on `QuotePaymentOrderSync`, to avoid circular DI.
  - public-app: render `converted_order_code` ("Báo giá đã chuyển thành đơn …") and hide the pay button when `can_checkout` is false.
  - Test: a quote has a 3M deposit and is converted. Pay 5M on the order; then the quote checkout returns 409. With a 2M order coupon, quote checkout offers 5M, not 7M.
- Fix area: backend-php

### R2B-3. PaymentLedger::recordInTx drops the unlogged paid_amount baseline after the first logged payment
- Verdict: ADJUSTED  · Final severity: medium
- Location: inc/src/Service/Payment/PaymentLedger.php:74-79, 141
- Evidence:
  - `$unloggedBaseline` is non-zero only while `gross_paid === 0` (L76-78). Once any deposit or payment row exists, the pre-ledger `paid_amount` drops out of `$currentNetPaid` (L79) and out of the recomputed `$paidAmount` (L141).
  - This is a real money bug. It underpays the order, or blocks a refund with `exceeds_refundable_amount`.
  - It is reachable only for orders whose `paid_amount` was written outside the ledger:
    - Every current write path goes through PaymentLedger. `OrderService::create` inserts `paid_amount = 0` (L319). OrderRepository and OrderValidation forbid client writes.
    - There is no backfill migration (grep of Schema/Service/Payment).
    - So the bug needs legacy pre-ledger rows, or a partial backup restore of `vie_order` without `vie_payment_log`.
  - Rare, so medium rather than high.
- Fix recipe:
  - Replace L76-78 with `$unloggedBaseline = max(0, $orderPaidSnapshot - $beforeTotals['net_paid']);`. Keep L79 and L141 as they are.
  - For normal orders the snapshot equals `net_paid`, so the baseline is 0 and nothing changes. For legacy orders, the baseline is carried across every later payment, refund and void.
  - Optional: write an `activityRepo` note the first time a non-zero baseline is detected, for audit.
  - Tests in payment-ledger-test:
    - A legacy order: total 10M, `paid_amount` 2M, no log rows. Pay 3M → 5M; pay 5M → 10M and status `paid`. Refunding 5M then succeeds and leaves 5M.
    - A regular order without a baseline is unchanged.
- Fix area: backend-php

### R2B-4. Missing capability/ownership checks: quote payment-review resolve and quote-linked order drafts
- Verdict: ADJUSTED  · Final severity: low
- Location: inc/src/Http/RestRouter.php:369,386-390; inc/src/Service/BookingQuote/BookingQuotePaymentService.php:317-343; inc/src/Http/Controllers/OrderController.php:261-287; inc/src/Service/Order/OrderDraftService.php:22-30,67-80
- Evidence:
  - **Part 1 (resolve with `vie_create_booking_quotes`) is by design. Rejected.**
    - The BQ-6 fix recipe that was verified (BQ.verified.md:42) chose this capability on purpose: "same ownership/capability as quote write".
    - `resolveReview` also enforces `canUserAccess` (L341). So a `vie_sales` user can only touch their own quotes; `vie_view_all_booking_quotes` is admin-only per RoleInstaller.php:47-66 and 115-124.
    - Accepting a receipt only acknowledges a real SePay transfer at its real `received_amount`. It cannot create money.
  - **Part 2 is real.**
    - `storeDraft`, `OrderDraftService::save` and `update` accept any `booking_quote_id` with no existence, `published` or `canUserAccess` check.
    - A `vie_sales` user can therefore squat on another user's quote, and conversion then returns 409.
    - Impact is limited:
      - No money or discount leaks: `OrderService::create` re-checks the quote's existence, published status and access (NEW-6, `loadLinkableQuote`).
      - An admin can see and delete the squatting draft.
      - Only an insider can do this.
- Fix recipe:
  - In `OrderDraftService::save()` and `update()`, when `$quoteId !== null`:
    - load the quote (inject `BookingQuoteRepository`);
    - throw 422 `booking_quote_invalid` if it is missing or not `published`;
    - throw 403 if `!canUserAccess($userId, $quote)`.
  - In `update()`, skip the check when the quote id is unchanged from the existing draft.
  - Map the new exceptions in `OrderController::storeDraft` and `updateDraft`.
  - Test: sales B saving a draft on A's quote gets 403. A revoked quote gets 422. The owner still succeeds, and so does an admin.
- Fix area: backend-php

### R2B-5. Re-converting after cancel loses the quote credit; no_show counted as an active conversion
- Verdict: DUPLICATE  · Final severity: low
- Location: inc/src/Service/Order/OrderService.php (hasQuoteTransferTransaction, creditQuotePaymentsInTx L1082-1085); inc/src/Repository/OrderRepository.php:366-441
- Evidence:
  - **Part 1 is a duplicate** of the known LOW in CHECK-BEFINAL.md, "New issues" bullet 2 (reconvert after cancel gets no transfer credit because the receipt keys are global). FIX-NEW9 handoff #4 re-lists it as unchanged.
    - It is safe: there is no double count.
    - The reviewer's "high/medium money loss" framing overstates it. The money stays on the cancelled order's ledger, so it needs a manual entry.
  - **Part 2 (no_show) is low:**
    - `no_show` is reached only from `pending` (OrderService.php:675) or via NoShowSweep. NoShowSweep requires `paid_amount = 0` and a check-in date in the past.
    - Re-converting the same quote, with dates already in the past, is unusual. And "converted" is arguably the right meaning.
- Fix recipe: (tracked in CHECK-BEFINAL) when an order is cancelled with no refund, void its `quote_transfer` rows and re-key the next credit per order (`quote_order:<orderId>:receipt:<id>`). Optionally exclude `no_show` in `findActiveByBookingQuoteId` (both SQL branches) so a fresh order can be created.
- Fix area: backend-php

### R2B-6. EmailQueue::enqueue calls spawn_cron per event, so later mails in the same request race or miss cron
- Verdict: ADJUSTED  · Final severity: low
- Location: inc/src/Email/EmailQueue.php:20-26, 47-56
- Evidence: in WordPress:
  - `spawn_cron()` is non-blocking: a `wp_remote_post` with `blocking=false` and a 0.01s timeout.
  - It sets the `doing_cron` lock and returns false while `lock + WP_CRON_LOCK_TIMEOUT (60s) > now`.
  - `wp-cron.php` deletes that lock when its run ends.
  - Each `wp_schedule_single_event` stores one event per hook+args (a different `$args` per mail, so the dedup does not collapse them).

  That gives two outcomes for the second `enqueue` in a request:
  - **Normal case.** The `update_option('cron')` lands milliseconds later, before the spawned `wp-cron.php` has finished bootstrapping (tens to hundreds of ms). That run then sends both mails.
  - **Worst likely case.** `wp-cron.php` loaded its ready-jobs snapshot first. The event then stays in the `cron` option and runs on the next spawn: any later HTTP request (front, admin or REST via `_wp_cron` on `wp_loaded`) after the lock clears. So the mail is delayed, not lost.

  Actual loss needs the core lost-update race: `wp-cron.php` unschedules from a stale `cron` snapshot taken before the second write. That race exists between any two WP requests. This code only widens it by a few milliseconds of post-commit hook dispatch.
- Fix recipe:
  - In `EmailQueue::nudgeCron()`, do not call `spawn_cron()` immediately. Set a static flag and `add_action('shutdown', [self::class, 'spawnOnShutdown'])` once per request.
    - `spawnOnShutdown` keeps the current guards (`wp_doing_cron`) and calls `spawn_cron()` once, after every schedule write in the request.
    - Fall back to an immediate call when `did_action('shutdown')` is true.
  - Deployment docs: recommend `DISABLE_WP_CRON` plus a system cron hitting `wp-cron.php` every minute.
  - Test (unit with WP stubs): two `enqueue` calls register one shutdown callback, and `spawn_cron` is called 0 times before shutdown and once after.
- Fix area: backend-php

### R2B-7. Accepting an underpaid deposit receipt: intent `paid`, status `unpaid`, due jumps to the full balance, and the public checkout breaks
- Verdict: CONFIRMED  · Final severity: medium
- Location: inc/src/Service/BookingQuote/BookingQuotePolicy.php:25-43 (paymentStatus), 51-62 (dueAmount); inc/src/Service/BookingQuote/BookingQuotePaymentService.php:66 (purpose); inc/src/Repository/BookingQuotePaymentRepository.php:410-433; public-app/src/components/BookingQuoteApp.vue:204-214, 264-268
- Evidence:
  - **How the state arises.** Accepting a 1M `amount_mismatch` receipt against a 3M deposit intent marks the intent `paid` (repo L421-423, no amount check) and sets `paid_amount` to 1M. The policy then disagrees with itself:
    - `paymentStatus` returns `unpaid`, because `paid < deposit` and the review flag is cleared.
    - `dueAmount` returns the full remaining 9M, because `paid > 0`.
    - `checkout()` returns `purpose='balance'`, again because `paid > 0` (L66).
  - **It is worse than reported: the customer cannot pay at all.**
    - In the public app, `payNow` derives `expectedPurpose = 'deposit'` from `payment_status !== 'deposit_paid'` (L205). It then rejects the server's `purpose='balance'` response with "Trạng thái hoặc số tiền đã thay đổi…" (L207-214) on every attempt.
    - The button reads "Đặt cọc 9.000.000".
    - So after staff accept an underpaid deposit, the customer can never pay online.
- Fix recipe:
  - **Backend.** In `BookingQuotePolicy::paymentStatus()`, return `deposit_paid` whenever `0 < paid < total` and there is no review. Replace the `paid >= deposit` condition with `paid > 0`. This matches `dueAmount()` and the checkout purpose rule (paid > 0 → balance). The public label "Đã nhận cọc" is acceptable.
  - Optionally record the underpayment in the resolve activity log (expected vs received).
  - **public-app (hardening).** Take the expected purpose from `due_amount` and a server-provided `next_purpose` field instead of inferring it from `payment_status`. Add `next_purpose` to the public and admin views in BookingQuoteService L397-429.
  - **Tests:**
    - booking-quote-domain: `paymentStatus(['total'=>10M,'deposit_amount'=>3M,'paid_amount'=>1M])` returns `deposit_paid`.
    - Integration: after an underpaid deposit is accepted, the view shows `payment_status=deposit_paid`, `due_amount=9M`, and checkout returns `purpose=balance` with 9M.
- Fix area: backend-php

### R2B-8. One-shot schema migrations mark done without checking ALTER errors; ReportsController does not exclude no_show
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/inc/src/Schema/SchemaManager.php:218-308, vielimousine-child/inc/src/Http/Controllers/ReportsController.php:61,227
- Evidence (reviewer, unchanged):
  1. In `SchemaManager::migrateOrderDraftColumns()`, `migrateBookingQuoteCustomerId()` and `migrateOrderBookingQuoteId()`, the `$wpdb->query("ALTER TABLE ...")` result and `$wpdb->last_error` are not checked before `update_option(..., 'done', false)`. If an `ALTER TABLE` fails because of a transient lock timeout or a DB permission error, the migration option is still marked `'done'` for good.
  2. `ReportsController::byHotel()` (line 61) and `ReportsController::ordersDetailedExport()` (line 227) filter `o.status NOT IN ('cancelled', 'draft')` without `'no_show'`, unlike `CustomerRepository`, `CouponService`, `HotelDeleteService` and `RoomDeleteService`. Any legacy `no_show` order whose `vie_order_item.status` was still `'active'` before `ORD-1` is still counted in hotel revenue and CSV exports.
- Fix recipe (reviewer):
  - Call `update_option(..., 'done', false)` only when `$wpdb->query(...) !== false && $wpdb->last_error === ''`.
  - Add `'no_show'` to `o.status NOT IN ('cancelled', 'draft', 'no_show')` in `byHotel()` and `ordersDetailedExport()`.
- Fix area: backend-php

---

| ID | Final severity | Verdict | Fix area |
|---|---|---|---|
| R2B-1 | low | ADJUSTED (money part already fixed by NEW-9; only the review-accept email gap remains) | backend-php |
| R2B-2 | medium | ADJUSTED (silent truncation already fixed by NEW-9; checkout-after-conversion remains) | backend-php |
| R2B-3 | medium | ADJUSTED (legacy/unlogged baseline only) | backend-php |
| R2B-4 | low | ADJUSTED (part 1 by design; part 2 draft quote-access check) | backend-php |
| R2B-5 | low | DUPLICATE (CHECK-BEFINAL LOW reconvert-after-cancel / FIX-NEW9 handoff #4) | backend-php |
| R2B-6 | low | ADJUSTED (delay, not loss, under WP cron semantics) | backend-php |
| R2B-7 | medium | CONFIRMED (also blocks public checkout) | backend-php |
| R2B-8 | low | UNVERIFIED-LOW | backend-php |
