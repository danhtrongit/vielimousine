# CHECK-PAYMAIL: payment notification emails (independent check, 2026-11-24)

Inputs: raw/TASK-payment-email.md, raw/payment-email-investigation.md, raw/FEAT-PAYMAIL-report.md, ISSUES.md FEAT-1..5, `git diff` + untracked files in the owned paths.

## Verdicts

| ID | Verdict | Note |
|---|---|---|
| FEAT-1 | FIXED | `BookingQuotePaymentService::processWebhook` fires `vie_quote_payment_received(quoteId, paymentRecord, updatedQuote)` only after `commitTransaction()` on the accepted path. It fires `vie_payment_needs_review` after commit on the `review_required` path. Nothing fires on `duplicate_ignored`, `transaction_reused` or rollback. `QuoteEmailService` (registered in Plugin.php) queues `admin_quote_paid` to `adminRecipients()`, plus `quote_paid` when the customer email is valid. Admin link `/vie-admin/booking-quotes/{id}` and public link `/booking/{public_id}` match router.ts (`createWebHistory('/vie-admin/')`) and the BookingQuotePage rewrite. |
| FEAT-2 | FIXED (residual low risk) | `EmailQueue::enqueue` calls `wp_schedule_single_event`, then `spawn_cron()`, guarded by `function_exists` and skipped when `wp_doing_cron()`. Order mails (`admin_paid` through `vie_payment_logged` from PaymentLedger after commit) now go through it, so a webhook-only request spawns cron. Residual risk: WP `spawn_cron` does nothing while another cron run holds the `doing_cron` lock (60 s). See N1. |
| FEAT-3 | FIXED | `runAudiences` treats `false` and exceptions as failures and `null` (template disabled or no recipient) as a skip. It records successful audiences in `$extra['sent']`. A retry resends only the audience that failed. Retries are bounded: `attempt >= MAX_RETRY(3)` stops, so 1 send plus 3 retries at 300 s. The attempt number is in the args, so WP's 10-minute duplicate-event guard does not block retries. Applied to OrderEmailService (all 4 events), QuoteEmailService and PaymentReviewNotifier. |
| FEAT-4 | FIXED | SepayWebhook notifies after `markReview` in both `handleRaw` and `retryPending`. Order reasons covered: account_mismatch, unknown_order, order_cancelled_manual_review, amount_mismatch, missing_id, invalid_amount, unknown_code and payload_changed_on_replay (only once). Quote reasons covered: unknown_invoice, invalid_invoice, invalid_amount, account_mismatch and transaction_reused, with `source=quote`. `review_required` is skipped there because the quote service already fired it with the quote id. Inbox replays (`processed`/`review`) return `duplicate_ignored` without notifying. `PaymentReviewNotifier` maps every reason code to a Vietnamese label and links the matched order or quote plus `/vie-admin/payments-ledger`. |
| FEAT-5 | FIXED | `EmailSettings::normalizeKey` (`-`→`_`) is applied in `templateOverride`, which `isTemplateEnabled` also uses. `TemplateRenderer::includeTemplate` maps `_`→`-` for the file name. The test covers body and subject overrides for `admin-paid` and `admin-quote-paid`, including escaping. |
| Req 1 (hooks) | FIXED | Constants are in HookRegistry. Context keys match the spec (source, reason, amount, memo, reference_id, matched_id\|null, transaction_id, received_at, plus code, matched_code and webhook_event_id). |
| Req 2 (QuoteEmailService) | FIXED | Subject `[THU TIỀN] Báo giá #{quote_code} +{payment_amount}`. The body has every required field: amounts as `Money::vnd`, the labels Đã thanh toán / Thanh toán một phần, the memo and the time in Asia/Ho_Chi_Minh. The context has no cost, profit, pricing_snapshot or internal note, and the test asserts that. |
| Req 3 (PaymentReviewNotifier) | FIXED | Subject `[CẦN KIỂM TRA] Tiền vào chưa khớp: {payment_amount}`. |
| Req 4 (templates) | FIXED | Every dynamic value goes through `esc_html` or `esc_url`. The only unescaped output is a static literal (the quote-paid h2 ternary). The templates follow the layout and _partials conventions and the Vietnamese copy is correct. |
| Req 5 (settings) | FIXED | The 3 keys are in `TEMPLATE_KEYS` and `DEFAULT_SUBJECTS`, enabled by default through `defaults()`/`mergeDefaults`. SettingsView labels are added and the view iterates the server's `template_keys`. The test-mail button uses `Fixtures::sampleForTemplate($type)` and `OrderEmailService::sendByType`, which handles the new keys through the shared `DEFAULT_SUBJECTS` and `_`→`-` file mapping. Unit tests render previews for all 3. |
| Req 6 (reliability) | FIXED | See FEAT-2 and FEAT-3. The shared helper is `Email/EmailQueue.php`. |
| Req 7 (key normalization) | FIXED | See FEAT-5. |
| Req 8 (dead `deposit` branch) | FIXED | Removing it is correct: `OrderService::derivePaymentStatus` and `PaymentLedger::derivePaymentStatus` only produce pending, partial or paid. |
| Tests | FIXED | `booking-quote-payment-test.php` has +5 assertions: fired once after commit, no hook inside the transaction, replay silent, review hook fires, rollback silent. `payment-email-test.php` has 19 assertions covering every case the spec lists. |

### "FATAL around line 664" in payment-email-test.php
I could not reproduce it on the current tree. 3 consecutive runs and a run with `error_reporting=-1` all gave 19 passed, 0 failed, with no warnings or notices. Line 664 is `$webhook->handleRaw(...)`. The fatal was seen by CHECK-THEME while the FEAT worker was still editing: the test file's mtime of 14:01 is later than SepayWebhook/Email/* at 13:54-13:59. Most likely SepayWebhook and the test stubs were briefly out of sync. No change was needed.

## New issues

| # | Sev | Where | Problem | Suggested fix |
|---|---|---|---|---|
| N1 | low | Email/EmailQueue.php:47-56 | While another cron run holds the `doing_cron` transient (<60 s), WP `spawn_cron()` returns early. A mail queued by a lone webhook during that window waits for the next cron trigger. | Production: set a real system cron (`wp cron event run --due-now` every minute) or send `admin_*` payment mails synchronously after commit and keep cron for retries. Check `DISABLE_WP_CRON` on the live site. |
| N2 | low | QuoteEmailService.php:116, PaymentReviewNotifier.php:104 | The quote id or matched id is passed to MailService as `order_id`, so `vie_activity_log` mail rows store a quote id in `entity_id`, and it reads like an order id. | Add `entity` (quote/review) to the mail meta, or log `quote_id` separately. |
| N3 | low | SepayWebhook.php (`unknown_code`) | Every unrelated incoming transfer to the bank account (no VIE/VQ code) now produces an admin "Tiền vào chưa khớp" email. That matches the spec but may be noisy. | Monitor. If noisy, add a toggle or skip `unknown_code` (it is already a separate template key that can be disabled). |
| N4 | low | Templates/quote-paid.php:11,41 | "Vielimousine" is hard-coded rather than taken from `{site_name}`/brand. Dates are shown as Y-m-d, consistent with the existing order emails. | Optional: use `$ctx['site_name']` and format dates as d/m/Y. |
| N5 | info | QuoteEmailService::dispatchScheduled | The quote is reloaded at send time, so "Đã thu lũy kế" and "Còn lại" show the state at send time. If two payments land before cron runs, both mails show the later total. | Acceptable. Snapshotting `paid_amount` into `$extra` would make each mail exact. |

No high or medium regressions found.

## Edits made by this check (≈15 lines)
1. `inc/src/Service/BookingQuote/BookingQuotePaymentService.php` `fireHook()`: wrapped `do_action` in try/catch. Before, a throwing listener after commit landed in the `catch` block (ROLLBACK no-op, then `findTransactionUsage`) and returned `duplicate_ignored`. SepayWebhook then marked a review event `processed` instead of `review`.
2. `inc/src/Service/Payment/SepayWebhook.php` `notifyNeedsReview()`: wrapped `do_action` in try/catch. Before, a throwing listener sent `handleRaw` into its catch, overwrote the persisted `review` status with `failed`, and caused retries that sent duplicate alerts.
3. `inc/src/Email/Templates/admin-payment-review.php`: button text changed from "Mở sổ phụ thanh toán →" to "Mở Sổ thanh toán →" to match the admin menu label (DefaultLayout.vue:47).

## Command tails (after edits)
```
php -l <all 20 changed/new PHP files>        -> No syntax errors detected (all)
booking-quote-domain-test.php: --- Booking quote domain: 100 passed, 0 failed ---
booking-quote-integration-test.php: --- Booking quote integration: 34 passed, 0 failed ---
booking-quote-payment-storage-test.php: --- Booking quote payment storage: 16 passed, 0 failed ---
booking-quote-payment-test.php: --- Booking quote payments: 23 passed, 0 failed ---
booking-quote-pricing-test.php: --- Booking quote pricing: 18 passed, 0 failed ---
booking-quote-workflow-test.php: --- Booking quote workflow: 26 passed, 0 failed ---
child-policy-test.php: --- ChildPolicy: 5 passed, 0 failed ---
coupon-bulk-test.php: --- Coupon bulk: 16 passed, 0 failed ---
order-lookup-rate-limit-test.php: --- Order lookup rate limit: 14 passed, 0 failed ---
page-route-limo-missing-link-test.php: Page route tip link: 2 passed
payment-email-test.php: --- Payment email notifications: 19 passed, 0 failed ---
room-allocation-test.php: --- RoomAllocation: 8 passed, 0 failed ---
schema-manager-test.php: --- Schema manager: 18 passed, 0 failed ---
sepay-webhook-signature-test.php: SePay Webhook signature: 6 assertions, 0 failures
admin-app: npx vue-tsc --noEmit  -> exit 0
admin-app: npx vitest run        -> Test Files 24 passed (24), Tests 72 passed (72)
```

Still to check on production (not verifiable from code): `vie_email_settings.admin_recipients` and the `templates.*.enabled` flags, `DISABLE_WP_CRON` and whether a real cron exists, and any stuck `vie_send_order_email` events.
