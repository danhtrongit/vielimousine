# FEAT-PAYMAIL — Payment Notification Emails Implementation Report

## Files Changed

- `vielimousine-child/inc/src/Service/HookRegistry.php` — Added `QUOTE_PAYMENT_RECEIVED` (`vie_quote_payment_received`) and `PAYMENT_NEEDS_REVIEW` (`vie_payment_needs_review`) constants.
- `vielimousine-child/inc/src/Service/BookingQuote/BookingQuotePaymentService.php` — Fired `vie_quote_payment_received` and `vie_payment_needs_review` strictly after DB `COMMIT`, skipping idempotent replays and rollbacks.
- `vielimousine-child/inc/src/Service/Payment/SepayWebhook.php` — Fired `vie_payment_needs_review` after `markReview` for unmatched/review order & quote webhook events without double-firing on replay or quote receipt review.
- `vielimousine-child/inc/src/Email/EmailQueue.php` — Added shared WP-cron queue helper with `spawn_cron()` nudge, bounded retry on `false`/exception, per-audience `sent` state isolation, and `Asia/Ho_Chi_Minh` timestamp formatting.
- `vielimousine-child/inc/src/Email/QuoteEmailService.php` — Added async email dispatcher for `vie_quote_payment_received` sending `admin_quote_paid` to admin recipients and `quote_paid` to customers with valid emails (zero cost/profit/internal note exposure).
- `vielimousine-child/inc/src/Email/PaymentReviewNotifier.php` — Added async admin alert dispatcher for `vie_payment_needs_review` (`admin_payment_review`) with Vietnamese reason mapping, matched entity link, and payment ledger link.
- `vielimousine-child/inc/src/Email/OrderEmailService.php` — Adopted `EmailQueue` (cron nudge, retry on `false`, per-audience retry isolation), shared `EmailSettings::DEFAULT_SUBJECTS`, and removed unreachable `deposit` branch in `doPaymentLogged`.
- `vielimousine-child/inc/src/Email/TemplateRenderer.php` — Normalized template file lookup (`_` to `-`) alongside `EmailSettings::normalizeKey` so body/subject overrides work for both hyphenated and underscored template keys.
- `vielimousine-child/inc/src/Service/Settings/EmailSettings.php` — Registered `admin_quote_paid`, `quote_paid`, `admin_payment_review` in `TEMPLATE_KEYS` and `DEFAULT_SUBJECTS` (enabled by default) and normalized hyphen/underscore keys in `templateOverride()`.
- `vielimousine-child/inc/src/Email/Fixtures.php` — Added quote and payment-review preview data plus `sampleForTemplate(string $type)`.
- `vielimousine-child/inc/src/Http/Controllers/SettingsController.php` — Updated `testEmail()` to use `Fixtures::sampleForTemplate($type)` so all 3 new templates preview accurately.
- `vielimousine-child/inc/src/Plugin.php` — Registered `QuoteEmailService::register()` and `PaymentReviewNotifier::register()` alongside `OrderEmailService::register()`.
- `vielimousine-child/inc/src/Email/Templates/admin-quote-paid.php` — Added Vietnamese HTML template for admin quote payment notifications with link to `/vie-admin/booking-quotes/{id}`.
- `vielimousine-child/inc/src/Email/Templates/quote-paid.php` — Added customer-safe Vietnamese HTML payment confirmation template for booking quotes.
- `vielimousine-child/inc/src/Email/Templates/admin-payment-review.php` — Added Vietnamese HTML alert template for un-reconciled incoming transfers linking to `/vie-admin/payments-ledger`.
- `vielimousine-child/admin-app/src/views/settings/SettingsView.vue` — Added Vietnamese labels and placeholders for `quote_paid`, `admin_quote_paid`, and `admin_payment_review` (plus `checkin_code`).
- `vielimousine-child/inc/tests/unit/booking-quote-payment-test.php` — Extended unit suite to verify post-commit firing of `vie_quote_payment_received` and `vie_payment_needs_review`, replay silence, and rollback silence.
- `vielimousine-child/inc/tests/unit/payment-email-test.php` — Added comprehensive offline unit suite covering `QuoteEmailService`, `PaymentReviewNotifier`, `SepayWebhook` review idempotency, `OrderEmailService` retry isolation, `spawn_cron()`, and template override key normalization.

## Design Notes

1. **Post-Commit & Replay Safety:**
   - `BookingQuotePaymentService::processWebhook()` fires `vie_quote_payment_received` or `vie_payment_needs_review` only after `$this->commitTransaction()` succeeds. Idempotent replays (`duplicate_ignored`) exit before receipt creation and fire nothing; rolled-back transactions (`storage_error`) fire nothing.
   - `SepayWebhook` fires `vie_payment_needs_review` after `$events->markReview(...)` persists `status = 'review'` in `vie_sepay_webhook_event`. Replays of reviewed events hit the inbox duplicate guard (`in_array($status, ['processed', 'review'], true)`) and return `duplicate_ignored` without re-notifying. Quote receipts that already fired `vie_payment_needs_review` inside `BookingQuotePaymentService` return `'reason' => 'review_required'`, which `SepayWebhook::notifyNeedsReview()` skips to avoid double alerts.
2. **Delivery Reliability (`EmailQueue`):**
   - `EmailQueue::enqueue()` schedules `wp_schedule_single_event(time(), ...)` and immediately calls `spawn_cron()` (when `function_exists('spawn_cron')` and not `wp_doing_cron()`) so isolated server-to-server SePay webhook requests trigger prompt background delivery.
   - `EmailQueue::runAudiences()` executes `'admin'` and `'customer'` senders independently, treating disabled templates or empty recipients as `null` (skipped, non-failing) and `false`/exception from `MailService::send()` as retryable up to `MAX_RETRY = 3` (`RETRY_DELAY = 300s`). Succeeded audiences are persisted in `$extra['sent']` so retries only re-send failed audiences.
3. **Template Key Normalization & Dead Code Cleanup:**
   - `EmailSettings::normalizeKey()` normalizes `-` to `_` inside `templateOverride()` (which also backs `isTemplateEnabled()`), while `TemplateRenderer::includeTemplate()` maps `_` to `-` for template filenames. Custom body/subject overrides now work consistently across all hyphenated templates.
   - Verified `OrderService::derivePaymentStatus()`, `PaymentLedger::derivePaymentStatus()`, and `OrderValidation`: `order.payment_status` only ever takes `pending`, `partial`, `paid`, or `refunded` (`deposit` is a `payment_log.type`, never an `order.payment_status`), so the unreachable `deposit` condition in `OrderEmailService::doPaymentLogged()` was removed.

## Verification Command Outputs (Last Lines)

### `php -l` on all 17 changed/new PHP files
```text
No syntax errors detected in vielimousine-child/inc/src/Plugin.php
...
No syntax errors detected in vielimousine-child/inc/tests/unit/payment-email-test.php
```

### `for f in vielimousine-child/inc/tests/unit/*.php; do php $f | tail -1; done`
```text
--- Booking quote domain: 100 passed, 0 failed ---
--- Booking quote integration: 34 passed, 0 failed ---
--- Booking quote payment storage: 16 passed, 0 failed ---
--- Booking quote payments: 23 passed, 0 failed ---
--- Booking quote pricing: 18 passed, 0 failed ---
--- Booking quote workflow: 26 passed, 0 failed ---
--- ChildPolicy: 5 passed, 0 failed ---
--- Coupon bulk: 16 passed, 0 failed ---
--- Order lookup rate limit: 14 passed, 0 failed ---
Page route tip link: 2 passed
--- Payment email notifications: 19 passed, 0 failed ---
--- RoomAllocation: 8 passed, 0 failed ---
--- Schema manager: 18 passed, 0 failed ---
SePay Webhook signature: 6 assertions, 0 failures
```

### `npx vue-tsc --noEmit` (in `vielimousine-child/admin-app`)
```text
(exit code 0, 0 errors)
```

### `npx vitest run` (in `vielimousine-child/admin-app`)
```text
 Test Files  9 passed (9)
      Tests  32 passed (32)
```
