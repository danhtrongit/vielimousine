# CHECK-NEW9 — independent fix check

Package: FIX-NEW9 (raw/FIX-NEW9-report.md). Target: NEW-9 (raw/NEW.verified.md) = CHECK-BEFINAL "New issues" bullet 1.
Files judged (paths under vielimousine-child/inc/):
- src/Service/Order/QuotePaymentOrderSync.php (new)
- src/Service/Order/OrderService.php: create/transition call sites, `syncQuotePaymentsForQuote` L881, `creditQuotePaymentsInTx` L1005, `loadQuoteOverflowKeys` L1238, `fireQuoteOverflowAlerts` L1265
- src/Http/Controllers/PublicBookingQuoteController.php
- src/Plugin.php
- src/Service/BookingQuote/BookingQuotePaymentService.php: only the post-commit block at the end of `resolveReview()` (L431)
- tests/unit/quote-payment-order-sync-test.php

## Verdict

| ID | Verdict | Note |
|---|---|---|
| NEW-9 | FIXED | Every way a receipt can be accepted now reaches the linked active order (pending/confirmed/completed). **Webhook:** the `QUOTE_PAYMENT_RECEIVED` listener (priority 10) runs after commit. **Admin review-accept:** `resolveReview` calls `QuotePaymentOrderSync::handleQuotePaymentReceived` directly after commit, without re-firing the hook. **Create and confirm:** they credit inside their own TX. All paths credit through the same `creditQuotePaymentsInTx`, which keys each credit per receipt and caps it twice. The new test 8 proves the review path, and a mutation that removes the call makes it fail. |

## Money invariants verified

- **Exactly once.** A credit goes through only if all three checks pass:
  - The key `quote_transfer`/`quote_receipt:<id>` does not already exist (`hasQuoteTransferTransaction`).
  - The flagged-overflow key is absent.
  - `PaymentLedger::recordInTx` passes its gateway+txid pre-check under the order `FOR UPDATE`. A duplicate raises `IdempotencyConflictException`, which is a no-op.
  - Concurrent paths serialize on a lock:
    - sync↔sync, sync↔confirm: the order row (`findForUpdate` / CAS `UPDATE`).
    - create↔webhook, create↔review-accept: the quote PK.
  - Snapshots are fresh. In each TX the first consistent read happens after the lock is acquired, so the RR read view is created after the competing TX has committed. This holds in create (the quote `FOR UPDATE` is the first statement), in sync (`findForUpdate` is first) and in transition (the CAS `UPDATE` is first).
  - Losing a race is harmless. If the webhook's listener runs before the order exists, it is a no-op, and create then sees the receipt. If confirm misses a receipt committed just after its read view, the waiting sync credits it once confirm commits.
- **Caps.** `amount = min(raw, max(quote.paid_amount, Σaccepted) − Σquote_transfer(order), order.total − paid)`. For a review-accept, `quote.paid_amount` comes from `sumPaid` before commit, so the cap includes the newly accepted receipt.
- **Lock order / deadlocks.** No path holds both a quote lock and an existing order's lock:
  - webhook and review: quote → intent/receipt, then commit.
  - sync: order only.
  - transition: order only (quote and receipts are read without locks).
  - create: quote → stock → its own new order.

  The sync runs only after the quote TX has committed, so there is no lock cycle.
- **Nothing fires in a TX.** `recordInTx` fires no hooks (`fireHooksAfterCommit` is never called for `quote_transfer`, so no `PAYMENT_LOGGED` and no second customer "paid" mail). `ORDER_CONFIRMED`, `PAYMENT_NEEDS_REVIEW` and the overflow alerts all fire after `COMMIT`. Test 8 asserts `txStarts == 2` (review TX + sync TX) and `!inTransaction()`.
- **Overflow.** The part capped only by the order's remaining due goes into a `quote_payment_overflow` activity row and a `[Cần đối soát]` internal note, both inside the TX. One `PAYMENT_NEEDS_REVIEW` fires after commit. The key is never re-alerted or auto-credited (tests 5c/5d).
- **Review-accept sends no quote-paid email.** Test 8 asserts:
  - no `QUOTE_PAYMENT_RECEIVED` and no `PAYMENT_NEEDS_REVIEW` hook;
  - no `QuoteEmailService` queue job;
  - no `wp_mail`;
  - the order is credited 1,200,000 exactly once (`paid_amount` 2,200,000, partial).

  A second `resolveReview` returns 409 `receipt_already_resolved`. Calling `handleQuotePaymentReceived` and `onQuotePaymentReceived` again credits 0, overflow is 0, and the ledger still has exactly one row for the key.
- **Public endpoint leaks nothing.** `converted_order_code` is added only after `getPublic` passes (status `published`, else 404). It is resolved from the same token and returns only `code`. The public view does not include `customer_phone`, so the code alone cannot open `/orders/lookup` (that needs code + phone). Unknown tokens return 404 with a null payload. The new `internalError` adds a correlation id and logs only the message.
- **Registration.** `Plugin::boot` registers `QuoteEmailService`, `PaymentReviewNotifier` and `QuotePaymentOrderSync` exactly once each (grepped `inc/src` + `functions.php`), so there are no duplicate listeners.

## New issues

| Sev | Where | Issue / fix |
|---|---|---|
| LOW (fixed by me) | OrderService.php create L473, transition L713 | `fireQuoteOverflowAlerts` ran after unwrapped `do_action(ORDER_CREATED/CONFIRMED/…)`. A throwing listener skipped the alert, and because flagged keys are never re-alerted, it was lost for good (only the activity row and note remained). I moved the alert before the order hooks. |
| LOW | OrderRepository.php L411 (not owned) | `findActiveByBookingQuoteId` falls back to a `LIKE` scan of `draft_payload` over `vie_order` whenever the column lookup finds nothing. This now runs on every public quote view and every webhook for an unconverted quote. Performance only; the endpoint is rate-limited. Follow-up: skip the fallback once schema ≥ 1.3.0. |
| LOW | OrderService.php L849 | `findActivePayableOrderInRepo` looks at only 2 non-cancelled candidates. Today that is enough because the duplicate guard allows at most one non-cancelled order plus one draft. If that guard changes, query `status IN (pending,confirmed,completed)` directly. |
| INFO | QuotePaymentOrderSync | As the report's handoff #2 says: a webhook replay (`duplicate_ignored`) does not re-run the sync. If the first sync failed, the admin alert is the only signal, and recovery comes at the next confirm, a manual sync or a review-accept. |

No REGRESSION found. Handoffs #3–#5 in the report (overflow handled by hand, reconvert-after-cancel LOW, public-app UI for `converted_order_code`) are still open as documented.

## Edits I made

1. `inc/src/Service/Order/OrderService.php`: in `create` (L473) and `transition` (L713), `fireQuoteOverflowAlerts` now runs before the `ORDER_*` hooks (2 moves + 2 comments, ~4 net lines).
2. `inc/tests/unit/quote-payment-order-sync-test.php`: added test 8 (`CHECK-NEW9 review accept…`, L1591–1677). Steps:
   - A quote is paid a 1M deposit, the order is created and confirmed, and the customer underpays the balance (1.2M of 1.5M), so the receipt goes to review.
   - `resolveReview(accept)` credits the order once (2.2M), using 2 TXs and sending no emails or quote hooks.
   - A second resolve returns 409, and replaying the sync credits 0 (ledger key count stays 1).
   - Mutation check: commenting out the `resolveReview` call made test 8 fail (paid stayed 1,000,000, 20/1). The file was restored, byte-identical per `cmp`.

## Command tails

- `php -l`: no syntax errors in QuotePaymentOrderSync.php, OrderService.php, PublicBookingQuoteController.php, Plugin.php, BookingQuotePaymentService.php or quote-payment-order-sync-test.php.
- Unit suite (32 files): all 0 failed, before and after my OrderService edit.
  - quote-payment-order-sync **21/0** (was 20)
  - order-bq-and-cancel 25/0, fix-befinal 37/0, payment-ledger 23/0
  - booking-quote-payment 30/0, booking-quote-integration 42/0, payment-email 19/0
  - booking-quote-domain 106/0
  - page-route prints "2 passed"; sepay prints "6 assertions, 0 failures".
- vue-tsc/vitest were not run: the package touches no frontend app (PHP only).
