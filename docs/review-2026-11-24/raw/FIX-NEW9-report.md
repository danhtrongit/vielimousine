# FIX-NEW9 Report

Scope: NEW-9 (raw/NEW.verified.md), which is bullet 1 of "New issues / follow-ups" in raw/CHECK-BEFINAL.md. Quote receipts accepted after the order was created or confirmed were never credited to the order.

## Verdict

| ID | Status | Summary |
|---|---|---|
| NEW-9 | FIXED (webhook path) / handoff (admin review-accept path) | A post-commit `QUOTE_PAYMENT_RECEIVED` listener (`QuotePaymentOrderSync`, priority 10) credits accepted quote receipts to the ACTIVE linked order (`pending`/`confirmed`/`completed`). It runs in its own TX under the order row lock and goes through the same `creditQuotePaymentsInTx` that create and confirm use. Each receipt has one idempotency key (`quote_transfer` / `quote_receipt:<id>`). The order's total transfer credit is capped at what the quote received, and each credit is capped at the order's remaining due. Any overpayment goes to review: it is logged and the admins are alerted, so it no longer disappears silently. |

## Money invariants (how each is met)

- **Runs after commit only**: `BookingQuotePaymentService::processWebhook` fires the hook after `commitTransaction()` (checked). The sync opens its own TX: `findForUpdate(order)`, then re-checks linkage and active status under the lock, then credits.
- **Exactly once across paths**: create, confirm (`transition`) and the listener all call `creditQuotePaymentsInTx`. A receipt is skipped when its key already exists (`hasQuoteTransferTransaction`). `PaymentLedger` also has a UNIQUE(gateway, transaction_id) safety net (`IdempotencyConflictException` → no-op). The concurrent paths are serialized:
  - create locks the quote PK, the same lock the webhook takes.
  - transition and sync lock the order row.
- **Caps**: `amount = min(raw, quoteCap − alreadyCredited, order.total − paid)`. `quoteCap = max(quote.paid_amount, Σ accepted receipts)`.
- **Overpayment / already fully paid (NEW in this pass)**: in `OrderService::creditQuotePaymentsInTx` (L1003+), the part that is capped only by the order's remaining due (`overflow`) is handled inside the TX as follows:
  - It is written once per ledger key as an append-only `quote_payment_overflow` activity row (receipt, amounts, SePay tx).
  - An internal note line `[Cần đối soát] …` is added.
  - The overflow is returned in `overflows`.
  - After commit, the callers (`create` L478, `transition` L721, `syncQuotePaymentsForQuote` L971) fire `PAYMENT_NEEDS_REVIEW` through `fireQuoteOverflowAlerts` (L1263): `source=order`, `reason=amount_mismatch`, `amount=overflow`, `matched_id=order`. `PaymentReviewNotifier` sends the admin email.
  - A flagged key is never alerted again and never auto-credited later (`loadQuoteOverflowKeys`, L1236). This avoids a double count if an admin has already handled it by hand.
- **Exceptions**: `QuotePaymentOrderSync::handleQuotePaymentReceived` catches every Throwable, so the webhook response and the priority-20 `QuoteEmailService` quote-paid email are unaffected. On failure the TX is rolled back and the new `alertSyncFailure` fires `PAYMENT_NEEDS_REVIEW` (`source=quote`, `review_required`, receipt amount/tx), so the money is not lost track of. The post-commit `ORDER_CONFIRMED` dispatch inside the sync is now wrapped, so a listener error there does not cause a false "sync failed" alert. `PAYMENT_LOGGED` is still suppressed for `quote_transfer`, so the customer does not get a second "paid" email.
- **No circular DI**: `QuotePaymentOrderSync` depends on `OrderService` only. The test auto-wires the full graph.
- **Public `converted_order_code`**: `PublicBookingQuoteController::show` adds it only after `getPublic($publicId)` succeeds, which still returns 404 for an unknown, unpublished or revoked token. It is resolved by that same token and returns only the active order's `code` (no other order data). A draft, cancelled or no-show order gives `null`.

## Files changed (this pass, on top of the earlier NEW-9 work)

- `inc/src/Service/Order/OrderService.php`: overflow tracking, logging, notes and dedupe in `creditQuotePaymentsInTx`. New `loadQuoteOverflowKeys` and `fireQuoteOverflowAlerts`. `create`, `transition` and `syncQuotePaymentsForQuote` fire the alerts after commit. `syncQuotePaymentsForQuote` returns `overflow_amount` and wraps its `ORDER_CONFIRMED` dispatch.
- `inc/src/Service/Order/QuotePaymentOrderSync.php`: `alertSyncFailure` (admin alert when the sync throws).
- `inc/tests/unit/quote-payment-order-sync-test.php`: 4 new assertions (16 → 20):
  - 5c: a partial overflow of 500k is alerted once and post-commit, logged and noted, and the quote email is still queued.
  - 5d: an order that is already fully paid plus an extra 200k receipt gives 0 credited, one alert, no re-alert or auto-credit on replay, and `paid_amount` stays at the total.
  - 6: the ledger table is broken only while the listener runs. The webhook still returns `accepted`, the quote email is queued, the admin is alerted, the order is unchanged and there is no open TX. A later sync credits the receipt exactly once.
  - 7: `converted_order_code` is scoped to its own token, and an unknown token gives 404 with a null payload.
  - Mutation check: making `loadQuoteOverflowKeys` return `[]` makes 5d fail.
- `Plugin.php` and `PublicBookingQuoteController.php`: unchanged in this pass. They were already wired: `QuotePaymentOrderSync::register()` is in `Plugin::boot`, and `show` exposes the field.

## Verification

- `php -l`: no syntax errors in all 5 owned files.
- Full PHP unit suite (32 files): every file reports 0 failed. quote-payment-order-sync 20/0, order-bq-and-cancel 25/0, fix-befinal 37/0, payment-ledger 23/0, booking-quote-payment 30/0, booking-quote-integration 42/0, payment-email 19/0. sepay prints "6 assertions, 0 failures" and page-route prints "2 passed".

## Handoff / remaining

1. **Admin review-accept path (MEDIUM, not owned)**: after `BookingQuotePaymentService::resolveReview(..., 'accept')` commits, no hook fires. A receipt accepted through review on an order that is already confirmed is therefore still not credited. Create and confirm do pick it up. Follow-up for the owner of `BookingQuotePaymentService` / `BookingQuoteController`: after the commit, call `\Vie\Service\Order\QuotePaymentOrderSync::handleQuotePaymentReceived($quoteId, $receipt, $updatedQuote)`. Do not re-fire `QUOTE_PAYMENT_RECEIVED`, so the quote-paid emails are not sent again.
2. A webhook replay (`duplicate_ignored`) does not re-run the listener. If the first sync failed, the admin alert is what surfaces it. Recovery happens at the next confirm or sync, or by a manual entry.
3. Overflow receipts are left for manual handling (refund, or a manual payment if the order total later goes up). They are never auto-credited.
4. The LOW item from CHECK-BEFINAL is unchanged: reconverting after a cancel gives no transfer credit, because the receipt keys are global.
5. public-app does not render `converted_order_code` yet. This needs a UI owner.
