# FIX-R2B2 — R2B-2 webhook remainder and quote→order lookup performance

Context: CHECK-R2B.md, new issues #1 (R2B-2 follow-up) and #2 (performance).

## Verdicts

| ID | Verdict | Summary |
|---|---|---|
| R2B-2 remainder (webhook cap) | **FIXED** | `reviewReason()` compares the intent against the same capped due as `checkout()`. A converted quote paid for exactly the capped amount is auto-accepted. |
| Perf (findActiveByBookingQuoteId LIKE scan) | **FIXED** | A one-shot batched backfill copies the quote link from `draft_payload` into `booking_quote_id`. The full-table `draft_payload LIKE` fallback now runs only when the column lookup fails or the backfill flag is not `'done'`. |

## Changes

### A. `inc/src/Service/BookingQuote/BookingQuotePaymentService.php` : `reviewReason()`
- The `current_due_mismatch` check now uses `$this->policy->dueAmount($quote, $this->findActivePayableOrder((int) $quote['id']))`. This is the same capped due that `checkout()` uses.
- The webhook transaction and lock order are unchanged: the quote row is locked first, then the intent. The order lookup is the existing plain read through `findActivePayableOrder` → `OrderService::findActivePayableOrderInRepo`, with no FOR UPDATE on `vie_order` (NEW-7). It runs only after every earlier review check has passed.
- Side effect, predicted by CHECK-R2B: a stale intent created before conversion, larger than the capped due, now goes to review as `current_due_mismatch` instead of auto-accept plus overflow. The CapB test was updated to match (see Tests).

### B1. `inc/src/Schema/SchemaManager.php`
- New `public const ORDER_BOOKING_QUOTE_BACKFILL_OPTION = 'vie_order_booking_quote_id_backfill_v1'`.
  - It is registered in `MIGRATION_OPTIONS`, so `BackupService` restore resets it and the backfill re-runs.
- New `backfillOrderBookingQuoteId()` runs in `install()` right after `migrateOrderBookingQuoteId()`.
  - Skips when its own flag is `'done'`, or when `vie_order_booking_quote_id_v1` is not `'done'` (the column must exist first).
  - Uses keyset batches of 500: `SELECT id, draft_payload … WHERE booking_quote_id IS NULL AND id > %d AND draft_payload LIKE '%quote_id%' ORDER BY id LIMIT %d`.
  - Parses JSON in PHP (`draftPayloadQuoteId()`, top-level `booking_quote_id` then `quote_id`, positive int or digit string). No JSON SQL functions.
  - Writes with `UPDATE … SET booking_quote_id = %d WHERE id = %d AND booking_quote_id IS NULL`.
  - Error handling: `last_error` is cleared before every query and checked after. A non-array SELECT result, an UPDATE that returns `false`, a non-empty `last_error`, or keyset pagination that does not advance throws.
  - The catch block logs and does **not** mark the flag done, so the next request retries. Error suppression is restored in `finally`.
  - The flag is set with `update_option(…, 'done', false)` only after the full run succeeds.
- Background: main never linked orders to quotes. `git grep quote_id main -- inc/src` finds only the quote payment tables, and main's `OrderSchema` has no `booking_quote_id`. Payload-only links can therefore exist only on rows written by earlier builds of this branch, or by `OrderRepository::create/update` when the column was missing. The backfill covers both.

### B2. `inc/src/Repository/OrderRepository.php` : `findActiveByBookingQuoteId()`
- The column lookup now detects failure in two ways:
  - an exception (stubs), or
  - a non-empty `$wpdb->last_error` after `get_row` (real wpdb returns null plus `last_error` for an unknown column).
- On a failed lookup, the caller's previous `last_error` is restored so the expected schema error does not leak.
- New guard: `if (!$columnLookupFailed && self::bookingQuoteBackfillDone()) return null;`. The LIKE scan therefore runs only when the column is missing or broken, or the backfill is not done.
  - `bookingQuoteBackfillDone()` = `function_exists('get_option') && get_option(SchemaManager::ORDER_BOOKING_QUOTE_BACKFILL_OPTION) === 'done'`.
  - The option is not autoloaded, so it costs one query per request and is then cached.
- NEW-7 is kept: no FOR UPDATE on `vie_order`. `$forUpdate` still locks only the quote row by primary key.

## Tests added or updated
- `inc/tests/unit/quote-payment-order-sync-test.php`
  - **New scenario 9b**: a 10M quote with a 3M deposit is converted with a 2M coupon (order total 8M).
    - Checkout gives **5M** (capped). The webhook for exactly 5M returns `accepted / reason null`, the receipt is `accepted`, and no `PAYMENT_NEEDS_REVIEW` fires.
    - A replay returns `duplicate_ignored`. The quote is paid 8M with no review flag. The order is 8M/8M, `paid`, with 2 payments (the second is 5M, so it is **credited once**) and 0 overflow logs.
    - The public view shows `can_checkout=false` and `due_amount=0`.
  - **CapB (5b–5d) updated**: the pre-conversion 1.5M intent paid after conversion (capped due 1M) now returns `review_required`, with receipt reason `current_due_mismatch`, one quote-source review alert, and the order still at 1M.
    - Staff then `resolveReview(accept)`, which drives the same NEW-9 overflow assertions: the order is capped at 2M and the 500k overflow is logged and alerted once.
    - The quote-paid mail assertion changed from 1 to 0, because `resolveReview` deliberately does not re-queue it.
  - Mutation check: with the fix reverted, the CapB review receipt never appears (the stale intent is auto-accepted again) and the test aborts.
- `inc/tests/unit/order-bq-and-cancel-test.php`. The `get_option` stub now reads `OrderBqCancelTestEnv::$options`; the default behaviour is unchanged. 4 new assertions:
  - flag not done: a payload-only link is found via LIKE (1 LIKE query);
  - flag done and column backfilled: hit, miss and exclude-only lookups issue **0 LIKE queries** and no FOR UPDATE;
  - legacy table without the column: still falls back to LIKE even when the flag is done;
  - wpdb-style failure (null plus `last_error`): falls back and restores the previous `last_error`.
- `inc/tests/unit/schema-manager-test.php`. Adds a SQLite-backed `wpdb` subclass and 11 new assertions:
  - the flag is in `MIGRATION_OPTIONS`;
  - top-level `booking_quote_id`/`quote_id` are copied, with `booking_quote_id` winning;
  - nested, null, invalid-JSON and non-positive payloads stay NULL, and an already linked row is unchanged;
  - 1,105 candidate rows are paged in 3 keyset batches (`id > 502`, `id > 1002`);
  - no `JSON_` SQL;
  - the flag is set to done with autoload false, and there is no re-run;
  - a failed UPDATE does not mark done, restores error suppression, and a retry completes;
  - a failed SELECT does not mark done;
  - a missing column (real SQL error) does not mark done;
  - the backfill waits for the column migration flag.

## Verification tails
- `php -l`: no syntax errors in BookingQuotePaymentService.php, OrderRepository.php, SchemaManager.php, quote-payment-order-sync-test.php, order-bq-and-cancel-test.php or schema-manager-test.php.
- PHP unit loop (`for f in inc/tests/unit/*.php …`): **all 32 files report 0 failures.** Relevant tails:
  - `booking-quote-payment-test.php: --- Booking quote payments: 34 passed, 0 failed ---`
  - `quote-payment-order-sync-test.php: --- Quote payment -> order sync (FIX-NEW9): 26 passed, 0 failed ---`
  - `order-bq-and-cancel-test.php: --- Order BQ & cancel fixes: 29 passed, 0 failed ---`
  - `schema-manager-test.php: --- Schema manager: 31 passed, 0 failed ---`
  - `backup-restore-and-repo-update-test.php: --- Backup, schema reset & repository update: 11 passed, 0 failed ---`
  - `booking-quote-domain-test.php: 115 passed`, `booking-quote-integration-test.php: 42 passed`, `booking-quote-workflow-test.php: 42 passed`, `payment-ledger-test.php: 29 passed` (all 0 failed)
- `npm run build` was not run. No git write operations were performed.

## Blocked / handoff
- None needed for these two items.
- Optional follow-ups from CHECK-R2B #2, not in scope here:
  - batch-load the active order per page in `BookingQuoteService::list()`;
  - reuse `$activeOrder` for `converted_order_code` in `publicView`, to avoid the second lookup in the controller.

  After this fix each lookup is a single indexed query once the backfill is done, so these are minor.
- Note: `migrateOrderBookingQuoteId()` (existing code, not changed) marks its flag done without checking that its ALTER succeeded. The new backfill does not trust it blindly: if the column is missing, its SELECT fails and the backfill flag stays unset.
