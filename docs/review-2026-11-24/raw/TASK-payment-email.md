# TASK FEAT-PAYMAIL — Payment notification emails (implementation spec)

Repo root: /Users/danhtrongit/Projects/vielimousine. Code in vielimousine-child/.
NEVER read/search archives/, node_modules/, dist/, vendor/. Do NOT git commit/push/branch. Do NOT run `npm run build` (it rewrites committed dist/).
Background analysis (read it first): docs/review-2026-11-24/raw/payment-email-investigation.md

## Problem
The owner gets an email when a customer books, but never learns a customer has PAID.
Root causes: (1) booking-quote payments (SePay memo `VQ*`, handled in inc/src/Service/BookingQuote/BookingQuotePaymentService.php) fire no hook and send no email;
(2) order payment mails are only queued via wp_schedule_single_event and a SePay webhook request may never trigger WP-cron;
(3) retries never happen because MailService::send returns false instead of throwing, and a retry re-sends the admin mail;
(4) money that lands in "review" states (amount_mismatch, account_mismatch, unknown_order, order_cancelled_manual_review in SepayWebhook.php, plus quote review path) notifies nobody;
(5) body overrides for hyphenated templates are ignored (key mismatch `admin-paid` vs `admin_paid`, OrderEmailService::sendByType / TemplateRenderer).

## Required changes
1. Hooks: in inc/src/.../HookRegistry.php add constants for `vie_quote_payment_received` (args: quote id, payment record array, quote array) and `vie_payment_needs_review` (args: context array: source 'order'|'quote', reason code, amount, memo/transfer content, reference id, matched order/quote id or null, gateway transaction id, received_at).
   Fire `vie_quote_payment_received` AFTER the DB commit when a quote payment is accepted (BookingQuotePaymentService). Fire `vie_payment_needs_review` after commit for every review/unmatched outcome in SepayWebhook.php and BookingQuotePaymentService. Never fire inside a transaction; never fire twice for an idempotent replay of the same gateway transaction.
2. New class inc/src/Email/QuoteEmailService.php (register like OrderEmailService, from the same bootstrap place, e.g. Plugin.php): on `vie_quote_payment_received` queue + send
   - admin email `admin_quote_paid` to settings adminRecipients(): subject like `[THU TIỀN] Báo giá #{quote_code} +{payment_amount}`; body: quote code, customer name/phone/email, hotel, stay dates, amount just paid, total paid so far, quote total, remaining balance, payment status label (Đã thanh toán / Thanh toán một phần), transfer memo, time received (Asia/Ho_Chi_Minh), link to admin quote detail (find the admin SPA route for booking quote detail).
   - customer email `quote_paid` when the quote/customer has a valid email: thank-you + amounts + remaining balance; NEVER include cost/profit/internal notes.
3. New class inc/src/Email/PaymentReviewNotifier.php: on `vie_payment_needs_review` send admin email `admin_payment_review` (subject like `[CẦN KIỂM TRA] Tiền vào chưa khớp: {payment_amount}`), body with reason in Vietnamese (map each reason code to a clear label), amount, memo, reference, matched entity if any, and a link to the payment ledger admin page.
4. Templates in inc/src/Email/Templates/: admin-quote-paid.php, quote-paid.php, admin-payment-review.php, following layout.php/_partials.php conventions and escaping exactly like existing templates. Vietnamese copy, VND formatted like existing templates.
5. Settings: add the 3 new keys to EmailSettings TEMPLATE_KEYS / DEFAULT_SUBJECTS (enabled by default), Fixtures.php preview data, and labels in admin-app settings view (admin-app/src/views/settings/SettingsView.vue or wherever template labels live) so staff can toggle/preview them.
6. Delivery reliability (apply to OrderEmailService AND the new services; extract a shared helper if it avoids duplication, e.g. inc/src/Email/EmailQueue.php):
   - after wp_schedule_single_event, call spawn_cron() (guard with function_exists and skip when wp_doing_cron()) so queued mails go out promptly even when the trigger was a server-to-server webhook.
   - treat a `false` result from MailService::send as a failure eligible for retry (bounded attempts, existing backoff style).
   - keep admin and customer sends independent: record which audience already succeeded in the scheduled event args (e.g. $extra['sent'] = ['admin']) so a retry only resends what failed.
7. Fix template key mismatch so body overrides work for every template, including the new ones (normalize hyphen/underscore in one place).
8. Remove the dead `deposit` branch in OrderEmailService::doPaymentLogged only if truly unreachable (verify payment_status values first).

## Tests (must pass with plain `php <file>`; follow the style of existing inc/tests/unit/*.php which stub WP functions)
- Extend inc/tests/unit/booking-quote-payment-test.php: accepted payment fires vie_quote_payment_received exactly once after commit; idempotent replay does not fire; review outcome fires vie_payment_needs_review.
- New inc/tests/unit/payment-email-test.php: QuoteEmailService sends admin + customer mail with correct amounts/labels; no customer mail when email missing; retry only resends failed audience; false send triggers reschedule; PaymentReviewNotifier sends admin alert with Vietnamese reason; template override key normalization works.
- Run ALL of: `for f in vielimousine-child/inc/tests/unit/*.php; do php $f | tail -1; done`, `php -l` on every changed PHP file, and in vielimousine-child/admin-app: `npx vue-tsc --noEmit` and `npx vitest run`.

## Report
Write docs/review-2026-11-24/raw/FEAT-PAYMAIL-report.md: files changed (path + 1 line each), design notes, exact verification command outputs (last lines). Keep the final reply short.
