# Payment email notification investigation (read-only, 2026-11-24)

Paths are relative to /Users/danhtrongit/Projects/vielimousine/vielimousine-child/inc/src unless noted. Findings come from static reading only. No runtime or DB access, so the live-site checks in section 5 are still needed.

## 1. Every path that records a customer payment

| # | Path | Entry point | Hook fired | Email? |
|---|------|-------------|-----------|--------|
| A | SePay webhook, order code `VIE*` | Http/RestRouter.php:102 -> Http/Controllers/SepayWebhookController.php -> Service/Payment/SepayWebhook.php `handleRaw` -> `processOrder` (144-201) -> `PaymentLedger::record` (192) | `vie_payment_logged` (id, payment, order) via `fireHooksAfterCommit`, Service/Payment/PaymentLedger.php:37 and :133; plus `vie_order_confirmed` when auto-confirmed (:139) | Yes, async (see below) |
| B | Cron retry of failed webhook events | Cron/SepayWebhookSweep.php -> `SepayWebhook::retryPending` (88) -> same `dispatch` | Same as A | Same as A |
| C | Manual admin/sales entry for an order | POST payments: Http/Controllers/PaymentLogController.php:67 -> `PaymentService::manualEntry` (Service/Payment/PaymentService.php:21-34) -> `PaymentLedger::record` | Same as A | Yes, but only for type `deposit` or `payment` |
| D | Refund when an order is cancelled | Service/Order/OrderService.php:382 `recordInTx`, hooks fired at :408 | `vie_payment_logged` (type `refund`) | No. `onPaymentLogged` filters to deposit/payment (OrderEmailService.php:79). Cancellation has its own `admin_cancelled` and `cancelled` emails. |
| E | SePay webhook, booking-quote code `VQ*` | SepayWebhook.php:131-137 -> Service/BookingQuote/BookingQuotePaymentService.php `processWebhook` (89-240) | **None.** There is no `do_action` anywhere in that class. Success returns at :213 and the review branch at :195. | **No email at all, to admin or customer.** |
| F | Order creation (public booking) | OrderService.php:292 | Only `vie_order_created`. No payment is recorded at creation (payment_status starts pending, :188). | Order-created emails only |

Handling of A, B and C:
- `PaymentLedger::recordInTx` (45-126) inserts the payment_log row, recomputes `paid_amount` from the ledger and derives `payment_status`: pending, partial or paid (178-191). It auto-confirms a pending order when paid and the `auto_confirm_on_paid` setting is on (88-92).
- The hook is registered at Email/OrderEmailService.php:60 with priority 20 and 3 args. The signature matches (`onPaymentLogged(int, ?array, ?array)`, :75). Args are correct and the listener is registered: `Plugin::boot` calls `OrderEmailService::register()` at Plugin.php:21.
- Registration is the same for `order_created` and `payment_logged`, so wiring is not the difference between them.
- `onPaymentLogged` (75-83) only enqueues. `enqueue()` (99-102) calls `wp_schedule_single_event(time(), 'vie_send_order_email', [orderId, 'payment_logged', ['payment_id'=>..], 0])`.
- `dispatchScheduled` (108-143) reloads the order and payment, then calls `doPaymentLogged` (156-168).
- `doPaymentLogged` sends `admin_paid` to `settings->adminRecipients()` for every deposit or payment, partial or full. It always sends this one first, regardless of the customer email.
- If the order has a `customer_email`:
  - `payment_status == 'paid'` sends the customer `paid`.
  - `partial` or `deposit` sends the customer `partial`.
  - The `deposit` value is never produced by `derivePaymentStatus`, so it is dead code. `pending` sends nothing.
- Both templates exist (Email/Templates/admin-paid.php, paid.php, partial.php) and render the expected `$ctx` keys (`payment_amount`, `payment_method`, `paid_amount`, ...).
- Auto-confirm also enqueues `order_confirmed`, which sends the customer `confirmed`. The admin gets nothing for confirmation.

Conclusion: for order payments (A, B, C) the plumbing exists and looks correct on paper. The completely missing part is E, quote payments.

## 2. Why the owner sees booking notifications but not payment notifications

Two kinds of "booking notification" reach the owner today:
- The `order_created` -> `admin_notification` email.
- The synchronous quote-inquiry email in Http/Controllers/QuoteInquiryController.php:87-145, which uses `MailService` directly and does not go through cron.

### Root cause 1 (certain): booking-quote payments send nothing
- `BookingQuotePaymentService::processWebhook` (Service/BookingQuote/BookingQuotePaymentService.php:89-240) commits the payment (:198-211) and returns (:213) with no hook, no email and no notification.
- The accepted path at :198-213 and the `review_required` path at :177-196 are both silent.
- `SepayWebhook.php:131-138` routes every `VQ*` code there.
- The class docblock says it deliberately never touches orders. That means the `vie_payment_logged` hook can never fire for it. Quote payments are stored in the `BookingQuotePayment*` tables, not `vie_payment_log`.
- `OrderEmailService` is keyed on `orderRepo->find(orderId)`, so it cannot serve quotes without new code.
- If the customer pays through the quotation page (`/bao-gia`, `BookingQuotePage`), the owner will never hear about it. This is the strongest explanation for "we never find out".

### Root cause 2 (likely contributor): payments that need review are completely silent
- `SepayWebhook::processOrder` returns `account_mismatch` (:150-152), `unknown_order` (:155-157), `order_cancelled_manual_review` (:158-160), `missing_id` and `amount_mismatch` (:170-176, which covers `amount > remaining` or an already fully paid order) and `unknown_code` (:126-129). It logs only to `vie_activity_log` and the SePay event inbox.
- No email goes out. The money arrived but no admin hears of it. Typical case: a customer pays more than the remaining amount, or the wrong bank account is configured. The quote path has the same gap (`review_required`, :195).

### Root cause 3 (design weakness, probable cause of delay or loss): delivery depends on WP-cron
- `enqueue` uses `wp_schedule_single_event(time(), ...)` (OrderEmailService.php:101).
- In the webhook request, the schedule happens after `init`, when WordPress has already decided whether to spawn cron. The mail therefore waits for the next page hit that spawns `wp-cron.php`. With LiteSpeed full-page caching (the theme calls litespeed_control_set_nocache), `DISABLE_WP_CRON`, or a blocked loopback, it can be delayed indefinitely.
- `order_created` has exactly the same weakness. It is hidden because customers browse the site while booking, so cron gets spawned by their follow-up requests (the success-page lookup).
- A SePay webhook is an isolated, server-to-server request with no follow-up traffic. This is the one asymmetry between order-created and payment-logged that is not in the code: the first is a user-driven burst, the second is a lone background POST.
- No `DISABLE_WP_CRON` setting appears in the repo, so the production value is unknown.

### Root cause 4 (bug): retries do not work
- `dispatchScheduled` retries only on a thrown `\Throwable` (OrderEmailService.php:134-142).
- `sendByType` -> `MailService::send` never throws. It returns false and writes an activity row `mail/fail` (Email/MailService.php:48-58).
- A failed `wp_mail` (for example SMTP down) is therefore never retried, despite the `MAX_RETRY` constants (:23, :26) and the docblock (:106).
- The `admin_paid` send also happens before the customer sends, with no isolation. A thrown error in the customer send retries the whole event and re-sends `admin_paid` (duplicate).

### Root cause 5 (bug, minor): per-template overrides for hyphenated types are ignored
- `sendByType` (OrderEmailService.php:215-217) passes `templateFileName($type)` (`admin-paid`, `pending-payment`, `checkin-code`, `admin-notification`, `admin-cancelled`) to `TemplateRenderer::render` (Email/TemplateRenderer.php:21-26).
- `render` looks up `settings->templateOverride('admin-paid')`, but the settings keys are underscored (Service/Settings/EmailSettings.php:10-21).
- Body overrides for those five types are never applied, while subject overrides work because `renderSubject` is given `$type`. Single-word keys (`paid`, `partial`) are unaffected.

### Causes checked and ruled out
- Listener not registered: it is (Plugin.php:21, OrderEmailService.php:60).
- Wrong arg count: it is 3 and matches `fireHooksAfterCommit`.
- Hook not fired: it fires after commit in `record()` (PaymentLedger.php:37).
- Templates missing or broken: all three exist and render.
- Settings default off: `EmailSettings::defaults()` enables every template, `admin_paid` included (:60-64). `isTemplateEnabled` defaults to true.
- Admin recipients empty: the default is the WP `admin_email` (:56). An explicit empty list saved in the admin UI (`admin_recipients: []`) would silence all admin emails. It would also silence `admin_notification`, so it is not the differentiator. `mergeDefaults` keeps a saved empty array, so check the live option `vie_email_settings`.
- Type filter: `deposit` and `payment` pass (OrderEmailService.php:79), including the webhook `payment` type.

Still, `admin_paid` can be disabled separately in Settings -> Email (SettingsView.vue:89 lists it as a toggle). Check the live `templates.admin_paid.enabled`. This is the only per-template difference that could explain "booking yes, payment no" for orders. Static analysis cannot rule it out.

## 3. How "booking created" notification works (the pattern to mirror)

- `OrderService::create` commits, then `do_action('vie_order_created', $orderId, order)` (OrderService.php:292).
- `OrderEmailService::register` (:59) adds `onOrderCreated`, which calls `enqueue($orderId,'order_created',[])`.
- `wp_schedule_single_event(time(), 'vie_send_order_email', [orderId,event,extra,attempt])` (:101) is picked up by WP-cron and calls `dispatchScheduled` (:64, :108).
- `dispatchScheduled` reloads the order, then `doOrderCreated` (:147-154):
  - `pending_payment` goes to the customer only if `source == 'website'` and the email is present.
  - `admin_notification` goes to `EmailSettings::adminRecipients()`.
- `sendByType` (:210-223) checks `isTemplateEnabled`, renders the template file with `TemplateRenderer` (layout wrapper), builds the subject from `DEFAULT_SUBJECTS` and sends via `MailService::send` (wp_mail, HTML, From and Reply-To from settings). The result is logged to `vie_activity_log` as entity `mail` with action `sent` or `fail`.
- Retry: `MAX_RETRY=3`, `RETRY_DELAY=300s`, re-scheduled only on exception (see cause 4).
- The quote-inquiry email (QuoteInquiryController.php:87) is separate: synchronous `MailService::send` inside a try/catch, using `adminRecipients()`, with an ad-hoc inline HTML body and no template.

The payment email for orders already mirrors this pattern. The quote path does not exist.

## 4. What a complete fix needs

1. Add the hook constant `QUOTE_PAYMENT_RECEIVED = 'vie_quote_payment_received'` in Service/HookRegistry.php. Add `QUOTE_PAYMENT_REVIEW` as well if review events are to be notified.
2. In Service/BookingQuote/BookingQuotePaymentService.php:
   - After `commitTransaction()` at :211 and before `return` at :213, fire `do_action(QUOTE_PAYMENT_RECEIVED, $quote['id'], $intent, receiptSummary)`.
   - Pass IDs, amount, purpose (deposit or balance), invoice, transaction id and the new `paid_amount`.
   - Re-fetch the quote from `quoteRepo` so the listener sees the new `paid_amount`.
   - Never fire inside the transaction. Do not fire on duplicate replays.
   - Fire a separate review hook at :195, after the commit at :194.
3. In Email/OrderEmailService.php, or in a new `Email/QuoteEmailService.php` registered next to it in Plugin.php:21:
   - Subscribe to the new hook, `enqueue` with a distinct event or hook name, reload from the DB in the dispatcher, and send `admin_quote_paid` to `adminRecipients()` plus an optional customer `quote_paid` if `customer_email` is present.
   - Add a `buildQuoteContext` with: quote code, customer name, phone and email, hotel and room, amount received, purpose (deposit or balance), total, paid_amount, remaining, and an admin URL to the quote screen. The URL pattern is `home_url('/vie-admin/...')`. Check the admin route for quotes in admin-app/src/router.ts.
   - Put the quote context in a separate method rather than overloading `buildContext`. `buildContext` expects an order and order_items.
4. Templates: new Email/Templates/admin-quote-paid.php and quote-paid.php, copying admin-paid.php and paid.php. Add the keys `admin_quote_paid` and `quote_paid` to `EmailSettings::TEMPLATE_KEYS` (Service/Settings/EmailSettings.php:10), to `DEFAULT_SUBJECTS` (OrderEmailService.php:28-39) and to the label map at admin-app/src/views/settings/SettingsView.vue:~85-92 so admins can toggle and edit them. The subject might be `[THU TIỀN BÁO GIÁ] #{quote_code} +{payment_amount}`. Add `Fixtures` samples (Email/Fixtures.php) so the "send test mail" button works.
5. Fix delivery reliability (shared by both flows):
   - Spawn cron right after enqueue. After `wp_schedule_single_event`, call `spawn_cron()` or `wp_remote_post(site_url('wp-cron.php?doing_wp_cron'), ['blocking'=>false,'timeout'=>0.01])`. Better: send admin payment mail synchronously after the DB commit inside the same request (try/catch, as QuoteInquiryController does) and keep cron only as the retry queue.
   - Make retry real. Have `sendByType`/`MailService::send` failures trigger the reschedule: `dispatchScheduled` should check the return of `doPaymentLogged`, `doOrderCreated` and so on. Throw or reschedule when the admin send returns false, up to MAX_RETRY.
   - Isolate the sends in `doPaymentLogged` so a customer-send failure does not resend the admin mail. Track per-recipient success in `$extra` or retry only the failed one.
6. Cover review-required money (root cause 2): send an `admin_payment_review` mail from `SepayWebhook::processOrder` for `amount_mismatch`, `account_mismatch`, `unknown_order` and `order_cancelled_manual_review`, and from the quote path for `review_required`. Rate-limit it per event id. These events are persisted in the SePay event inbox (`markReview` at SepayWebhook.php:72), so `markReview` is a convenient place to notify.
7. Fix the key mismatch (root cause 5): in `sendByType` call `renderer->render($templateFile, $ctx)` with the underscored `$type` for the override lookup but the hyphenated name for the file include. That means a separate parameter or a `templateOverride($type)` call in `TemplateRenderer::render`.
8. Remove or implement the dead `deposit` payment_status branch (OrderEmailService.php:165) and decide what a customer-facing full payment of a quote should say.
9. Admin UI: if payment email gets its own recipients or enable switch, add them in SettingsView.vue. Otherwise reuse `admin_recipients`.

## 5. Verify on the live site before shipping

1. `vie_email_settings` option: `admin_recipients`, `templates.admin_paid.enabled`, `templates.admin_notification.enabled`.
2. Table `vie_activity_log` where `entity_type='mail'`: look for rows with `type=admin_paid`. Rows with action `fail` mean an SMTP problem. Rows missing entirely mean the cron never ran or the event never fired.
3. `wp cron event list` for `vie_send_order_email` entries stuck in the past. Also check `DISABLE_WP_CRON` in wp-config.php.
4. `vie_sepay_webhook_event` and `vie_activity_log` with `entity_type='sepay_webhook'` for review reasons (`amount_mismatch`, `unknown_order`, ...), and check whether real customer payments use `VQ*` (quote) memos.

## 6. Test harnesses to extend

- `inc/tests/unit/*.php` run with plain `php <file>`. They use in-memory doubles and a stub WP surface (see unit/booking-quote-payment-test.php: stubbed `get_option`, `current_time`, `home_url`, fake `$wpdb` transaction counters). Extend `booking-quote-payment-test.php` with these assertions:
  - An accepted receipt fires `vie_quote_payment_received` exactly once, after the commit.
  - A duplicate replay does not fire.
  - A review receipt fires the review hook, or none.
  - `storage_error` fires nothing.
  Add stubs for `do_action` and `add_action` to capture the calls.
- Add a new unit test, `inc/tests/unit/order-email-service-test.php`, with stubbed `wp_schedule_single_event`, `wp_mail`, repositories and `TemplateRenderer`. It should cover:
  - `onPaymentLogged` ignores refund and void, and enqueues deposit and payment.
  - `doPaymentLogged` sends `admin_paid` for a partial payment and for a full payment.
  - The customer gets `partial` or `paid` according to `payment_status`.
  - A disabled template sends nothing.
  - An empty recipients list sends nothing.
  - A `wp_mail` failure reschedules (once fixed).
- `inc/tests/payment-e2e.php` (needs WordPress; `PaymentService::manualEntry` at lines 81-138): add assertions that `vie_payment_logged` fires and that a `vie_send_order_email` event is scheduled with the payment id. A new check is needed for webhook auto-match through `SepayWebhook::handleRaw` (existing unit test: unit/sepay-webhook-signature-test.php only covers the signature).
- `inc/tests/unit/booking-quote-payment-storage-test.php` covers storage and could carry a regression for the post-commit hook ordering.
- The existing tests contain no coverage of `OrderEmailService`. grep for `dispatchScheduled`, `admin_paid` and `vie_payment_logged` in inc/tests returns nothing.
