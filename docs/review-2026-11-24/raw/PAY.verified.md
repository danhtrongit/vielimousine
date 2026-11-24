# PAY verified (payments, SePay webhook, cron, email)

Note: judged against code as it stands (FEAT-PAYMAIL may be mid-edit; cited lines in SepayWebhook.php/OrderEmailService.php re-located by symbol).

### PAY-1. Missing row lock on vie_order in PaymentLedger/SepayWebhook (over-payment, payment on cancelled order, duplicate ORDER_CONFIRMED)
- Verdict: ADJUSTED  · Final severity: medium
- Location: Service/Payment/PaymentLedger.php:48-99 (recordInTx), Service/Payment/SepayWebhook.php processOrder (findByCode + `$amount > $remaining` check, outside any TX)
- Evidence: `recordInTx()` does a plain `orderRepo->find()` (no FOR UPDATE anywhere for vie_order; the only FOR UPDATE uses are room stock and quote repos), never re-checks status/balance, and derives auto-confirm from that snapshot. Real race, but needs two simultaneous transfers or webhook-vs-cancel within milliseconds; unique(gateway,transaction_id) already protects duplicate deliveries. Hence medium, not high.
- Fix recipe: Add `OrderRepository::findForUpdate(int $id)` (`SELECT ... WHERE id=%d FOR UPDATE`) and use it in `PaymentLedger::recordInTx()`. After the lock, for `deposit`/`payment` types reject (throw a new `PaymentException` subclass, e.g. `OrderNotPayableException`) when status is `cancelled`/`no_show`/`draft`, and when `paid + amount > total` for gateway (non-manual) requests; do NOT block `refund`/`void` (OrderService::cancel records the refund after setting cancelled). In `SepayWebhook::processOrder` catch that exception and return a review reason (`order_cancelled_manual_review` / `amount_mismatch`) rather than retryable. Auto-confirm via `updateIfStatus($id,'pending',...)` CAS. Test: two concurrent 2,000,000 payments on a 3,000,000 order -> second goes to review; payment on cancelled order -> review, no ledger row.
- Fix area: backend-php

### PAY-2. Concurrent duplicate SePay webhooks / sweep retries bypass idempotency while event status is `pending`
- Verdict: ADJUSTED  · Final severity: low
- Location: Service/Payment/SepayWebhook.php:55-66; Repository/SepayWebhookEventRepository.php `pending()` (`updated_at <= UTC_TIMESTAMP()`, no age threshold)
- Evidence: Claim is accurate (duplicate with status `pending` re-dispatches; sweep has no age gate or claim). But timestamps are consistently UTC (`current_time('mysql', true)` vs `UTC_TIMESTAMP()`), and the money path is guarded by the UNIQUE(gateway, transaction_id) + `IdempotencyConflictException` -> `duplicate_ignored`. Residual impact: duplicate activity-log rows / duplicate review marking.
- Fix recipe: In `pending()` add `AND updated_at < UTC_TIMESTAMP() - INTERVAL 2 MINUTE`; in `handleRaw` treat duplicate `pending` with recent `updated_at` as `duplicate_ignored`. Test: insert pending event updated 5s ago -> sweep skips it.
- Fix area: backend-php

### PAY-3. SepayWebhook ignores `vie_sepay_enabled`
- Verdict: ADJUSTED  · Final severity: low
- Location: Service/Payment/SepayWebhook.php:31-38; Service/Settings/SepaySettings.php:8-10
- Evidence: Confirmed that `enabled()` is read nowhere in SepayWebhookController/SepayWebhook/Cron. However, the endpoint is HMAC-authenticated and an incoming transfer is real money already in the bank account; recording it is arguably the safer behavior. Only an operator-expectation gap.
- Fix recipe: Decide intent; if "disabled" must mean no auto-confirm, in `handleRaw` after signature verify and event persist, return `['accepted'=>true,'reason'=>'review_required']` (park event in review) when `!$this->settings->enabled()`. Do not return 5xx (SePay would retry forever).
- Fix area: backend-php

### PAY-4. Manual payment entries: created_by lost, refund/void not capped, paid_at not defaulted
- Verdict: ADJUSTED  · Final severity: medium
- Location: Http/Controllers/PaymentLogController.php:50-68; Validation/Schemas/PaymentEntryValidation.php:8-20; Service/Payment/PaymentService.php:21-34; Service/Payment/PaymentLedger.php:70-80
- Evidence: Confirmed: `PaymentRequest::fromArray` reads `$data['created_by']` (DTO/PaymentRequest.php:34) but rules() has no such key and store() never injects it, so `created_by` NULL / actor 0 on every manual entry (audit gap). Refund/void is never capped; `computePaidAmount` can go negative while order.paid_amount is clamped to 0 (real corruption). `paid_at` stays NULL when omitted. Sub-claim 4 (cost fields leak) is moot: `vie_manage_payments` is held only by administrator (RoleInstaller ALL_CAPS; sales/hotel_manager lack it), and admins pass CostVisibility.
- Fix recipe: In `PaymentLogController::store`, set `$clean['created_by'] = get_current_user_id()` and default `paid_at` to `current_time('mysql')` (validate with `date_format:Y-m-d H:i:s` or normalise via `strtotime`). In `PaymentLedger::recordInTx` (after row lock from PAY-1) reject `refund`/`void` when `amount > computePaidAmount()` with 422 (map PaymentException in controller), and reject payments on `draft`. Test: refund 5,000,000 on order with 1,000,000 paid -> 422; manual entry stores created_by = current user id.
- Fix area: backend-php

### PAY-5. Full refund leaves payment_status `pending`; stale paid_at; cancel() silently clamps refund_amount
- Verdict: ADJUSTED  · Final severity: medium
- Location: Service/Payment/PaymentLedger.php:84-96,178-191; Http/Controllers/OrderActionController.php:200-217; Service/Order/OrderService.php:~309-310 (`max(0,min($refundAmount,$paidAmount))`)
- Evidence: Confirmed: `derivePaymentStatus` only yields pending/partial/paid; `'refunded'` appears only as an email label (OrderEmailService.php:533). `paid_at` is only stamped, never cleared. `cancel()` clamps silently. Impact is reporting/labeling (cancelled order shown "Chờ thanh toán", stale paid_at), no money loss -> medium.
- Fix recipe: Add `refunded` handling: in recordInTx compute gross payments vs refunds; if `paid==0 && refundSum>0` set `payment_status='refunded'` (confirm the column/enum and admin-app badges accept it) and set `paid_at=null` whenever status != 'paid'. In `OrderActionController::cancel` validate `refund_amount` is integer and `<= order.paid_amount` else 422 (read order first). Test: cancel paid order with full refund -> payment_status refunded, paid_at null; refund_amount > paid -> 422.
- Fix area: backend-php (plus admin-app label check)

### PAY-6. Lookup/checkout/webhook accept payments on no_show/cancelled orders
- Verdict: DUPLICATE  · Final severity: medium
- Location: OrderLookupController.php:88-97; PublicOrderController.php:119-123; SepayWebhook.php processOrder (only `cancelled` -> review)
- Evidence: Same root cause as ORD-10 (ADJUSTED medium, ORD.verified.md) and PUBB-2 (PUBB.md). ORD-10's recipe already covers lookup `bank_transfer=null`, checkout 409 for non pending/confirmed, and rejecting `no_show` in SepayWebhook. The webhook `no_show`/`draft` -> manual review piece is also covered by PAY-1's fix. Track under ORD-10.
- Fix area: backend-php

### PAY-7. ordersDetailedExport payment aggregation fails under ONLY_FULL_GROUP_BY / ignores refund+void
- Verdict: REJECTED  · Final severity: low (no defect for the SQL-error claim)
- Location: Http/Controllers/ReportsController.php ~248-268
- Evidence: Query is `SELECT order_id, SUM(CASE WHEN type='deposit'...) AS deposit_sum, SUM(CASE WHEN type='payment'...) AS payment_sum, MAX(paid_at) AS last_paid_at, GROUP_CONCAT(DISTINCT method ORDER BY paid_at DESC SEPARATOR ', ') AS methods FROM payment WHERE order_id IN (...) AND type IN ('deposit','payment') GROUP BY order_id`. The only non-aggregate column is the GROUP BY key, so ONLY_FULL_GROUP_BY is satisfied; error 3065 applies to `SELECT DISTINCT ... ORDER BY`, not to an ORDER BY inside GROUP_CONCAT, which MySQL 5.7/8.0 and MariaDB accept. The silent-zero scenario therefore does not occur. Secondary point (columns deliberately named deposit_sum/payment_sum exclude refunds, so they may not reconcile with `order_paid`) is a minor export-design note, not a bug.
- Fix area: backend-php

### PAY-8. SecuritySweep compares UTC gmdate() with local-time activity_log.created_at
- Verdict: ADJUSTED  · Final severity: medium
- Location: Cron/SecuritySweep.php:20 (`gmdate`), Repository/ActivityLogRepository.php:66 (`current_time('mysql')` = site local time)
- Evidence: Confirmed mismatch: writes are site-local (`current_time('mysql')`), cutoff is UTC. With site TZ Asia/Ho_Chi_Minh (NoShowSweep.php comments assume this) the window becomes 15m + 7h; threshold is `HAVING c > 10` (THRESHOLD=10), and each run re-sets the block to now+24h. Impact: false IP lockouts (office NAT) and extended bans; not an auth bypass -> medium. (If site TZ were UTC it would be harmless; it is fixed by using the same clock regardless.)
- Fix recipe: In `SecuritySweep::run` use `$since = wp_date('Y-m-d H:i:s', time() - $window)` (same basis as `current_time('mysql')`), keep `time()` for block expiry. Also don't extend an existing unexpired block (`$blocked[$ip] = max($blocked[$ip] ?? 0, ...)` only if absent). Test: seed login_failed rows with local timestamps 1h old (>10 of them) -> no block; rows 5 min old -> block.
- Fix area: backend-php

### PAY-9. NoShowSweep marks 0-VND (payment_status=paid) pending orders no_show
- Verdict: CONFIRMED  · Final severity: medium
- Location: Cron/NoShowSweep.php:24-36,50-58; Service/Order/OrderService.php:187-194
- Evidence: Create sets total 0 -> `payment_status='paid'`, `paid_amount=0`, status `pending`, bypassing PaymentLedger (no auto-confirm). Both the SELECT and CAS UPDATE test only `paid_amount = 0`, so a fully-covered coupon order not manually confirmed is turned into no_show. The stock-release sub-claim is speculative (checkin already passed) and is not part of the fix.
- Fix recipe: Add `AND payment_status <> 'paid'` (or `AND total > 0`) to both SELECT and UPDATE in `NoShowSweep::run`. Consider auto-confirming 0-VND orders at create when `autoConfirmOnPaid` is on (separate decision). Test: pending 0-VND order with past checkin stays pending; unpaid 1,000,000 order becomes no_show.
- Fix area: backend-php

### PAY-10. TokenCleanup compares local-time columns against NOW()
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/inc/src/Cron/TokenCleanup.php:13-25
- Evidence: copied unchanged from report.
- Fix area: backend-php

### PAY-11. OrderEmailService never subscribes to ORDER_COMPLETED
- Verdict: CONFIRMED  · Final severity: medium
- Location: Email/OrderEmailService.php register() (~55-65) and dispatchScheduled() switch (~116-133); Service/Order/OrderService.php:481
- Evidence: `ORDER_COMPLETED` is fired but a repo-wide search finds no listener; register() hooks only CREATED/PAYMENT_LOGGED/CONFIRMED/CANCELLED and the switch has no `order_completed` case, while the `completed` template/subject/setting key exist. (FEAT-PAYMAIL may touch this file; re-check before applying.)
- Fix recipe: Add `add_action(HookRegistry::ORDER_COMPLETED,[$self,'onOrderCompleted'],20,2)`, `onOrderCompleted` -> `enqueue($id,'order_completed',[])`, a `case 'order_completed'` calling `doOrderCompleted` that sends `completed` template to `customer_email` if non-empty and the template is enabled. Test: transition confirmed -> completed queues one event and sends one mail.
- Fix area: backend-php

### PAY-12. doOrderCreated sends "Chờ thanh toán" even for already-paid/0-VND orders
- Verdict: ADJUSTED  · Final severity: low
- Location: Email/OrderEmailService.php doOrderCreated (~147-154)
- Evidence: Confirmed: only `source==='website'` and email present are checked; order is reloaded so a 0-VND (paid) or instantly paid order still gets pending_payment. Rare (100% coupon, or payment before cron). The "sales-created orders get no customer email" part is a product choice, not a defect.
- Fix recipe: Gate the customer send on `($order['payment_status'] ?? '') === 'pending' && (int)($order['total'] ?? 0) > 0`. Test: 0-VND website order -> only admin_notification sent.
- Fix area: backend-php

### PAY-13. Async reload uses latest order state; duplicate paid+confirmed emails
- Verdict: ADJUSTED  · Final severity: low
- Location: Email/OrderEmailService.php dispatchScheduled/doPaymentLogged (~111,156-168); Email/Templates/paid.php:6-9, partial.php
- Evidence: Confirmed that cron reloads current order, so two payments logged before cron both render final state; and with autoConfirmOnPaid a customer gets `paid` plus `confirmed`. Cumulative paid_amount in the template is acceptable wording; the edge case needs two payments inside one cron window. UX duplication, no data harm.
- Fix recipe: In doPaymentLogged, derive status from payments with `id <= $paymentId` (or put paid_amount/payment_status snapshot into the enqueue `extra`); when the order has `auto_confirmed` skip sending the `paid` customer mail or merge into `confirmed`. Test: auto-confirm payment -> exactly one customer email.
- Fix area: backend-php

### PAY-14. unit_label saved as 'đêm' -> emails render "× N đêm"; description counts line items
- Verdict: CONFIRMED  · Final severity: medium
- Location: Service/Order/OrderService.php:230-231; Email/OrderEmailService.php:447 and buildOrderDescription (~482-495); Email/Templates/_partials.php:40
- Evidence: Item rows get `unit_label='đêm'`, `quantity=numRooms`; `formatItem` passes it through and _partials prints `" × {$qty} {$unit}"`, giving "× 2 đêm" on every multi-room email. `buildOrderDescription` uses `count($items)` instead of summed quantity.
- Fix recipe: In `_partials.php` (and any admin UI using it) print `phòng` for room items (or set unit_label 'phòng' in OrderService::create for room booking types; keep existing rows via render-time override); in `buildOrderDescription` use `array_sum(array_map(fn($i)=>(int)($i['quantity']??1), $items))`. Test: 2 rooms x 3 nights renders "(3 đêm) × 2 phòng" and "2× phòng — 3 đêm".
- Fix area: backend-php

### PAY-15. Money::vnd(0) truthy "0 ₫" -> zero refund/penalty/cost rows rendered
- Verdict: ADJUSTED  · Final severity: low
- Location: Email/Templates/cancelled.php:4-22; Email/Templates/_partials.php:57-68,89-92; Email/OrderEmailService.php:546-566
- Evidence: Confirmed: refundAmount()/penaltyAmount() return "0 ₫" (never ''), so cancelled.php always shows Phí hủy/Hoàn lại, and `!empty("0 ₫")` is always true for internal rows. Cosmetic; internals appear only in admin emails.
- Fix recipe: Expose raw ints in ctx (`refund_amount_raw`, `penalty_amount_raw`, per-item raw surcharges) and test `> 0` in templates; hide refund table when both are 0 and paid_amount is 0. Test: cancelling an unpaid order shows no refund table.
- Fix area: backend-php

### PAY-16. MailService::send never captures wp_mail_failed; Fixtures::sampleOrder incomplete
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: Email/MailService.php:46-57, Email/Fixtures.php:13-90
- Fix area: backend-php

### PAY-17. Unescaped money fields, missing html_entity_decode, incomplete partial.php
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: Email/Templates/_partials.php:82-98, Email/OrderEmailService.php:422-423,455, Email/Templates/partial.php:1-12
- Fix area: backend-php

| ID | final severity | verdict | fix area |
|---|---|---|---|
| PAY-1 | medium | ADJUSTED | backend-php |
| PAY-2 | low | ADJUSTED | backend-php |
| PAY-3 | low | ADJUSTED | backend-php |
| PAY-4 | medium | ADJUSTED | backend-php |
| PAY-5 | medium | ADJUSTED | backend-php |
| PAY-6 | medium (see ORD-10) | DUPLICATE | backend-php |
| PAY-7 | low | REJECTED | backend-php |
| PAY-8 | medium | ADJUSTED | backend-php |
| PAY-9 | medium | CONFIRMED | backend-php |
| PAY-10 | low | UNVERIFIED-LOW | backend-php |
| PAY-11 | medium | CONFIRMED | backend-php |
| PAY-12 | low | ADJUSTED | backend-php |
| PAY-13 | low | ADJUSTED | backend-php |
| PAY-14 | medium | CONFIRMED | backend-php |
| PAY-15 | low | ADJUSTED | backend-php |
| PAY-16 | low | UNVERIFIED-LOW | backend-php |
| PAY-17 | low | UNVERIFIED-LOW | backend-php |
