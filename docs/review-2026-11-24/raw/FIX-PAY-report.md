# FIX-PAY Report

## Status per ID

- **PAY-1**: **FIXED**
  - `vielimousine-child/inc/src/Service/Payment/OrderNotPayableException.php` (`__construct`): Added `PaymentException` subclass carrying `reasonCode` for non-payable order states and gateway balance mismatches.
  - `vielimousine-child/inc/src/Service/Payment/PaymentLedger.php` (`record`, `recordInTx`, `lockOrderForUpdate`, `computeLedgerTotals`): Acquired row lock on `vie_order` (`SELECT * FROM {$wpdb->prefix}vie_order WHERE id = %d FOR UPDATE`, or delegating to `OrderRepository::findForUpdate` if present) inside the active transaction; ran idempotency check before status/balance validation so replays stay `duplicate_ignored`; rejected `deposit`/`payment` on `cancelled`/`no_show`/`draft` and gateway overpayments (`amount > remaining`) with `OrderNotPayableException`; switched auto-confirm to CAS `OrderRepository::updateIfStatus($id, 'pending', ...)` to prevent duplicate `ORDER_CONFIRMED` hooks.
  - `vielimousine-child/inc/src/Service/Payment/SepayWebhook.php` (`processOrder`): Caught `OrderNotPayableException` from `PaymentLedger::record()` and mapped it to review reasons (`amount_mismatch` / `order_cancelled_manual_review`), persisting `status = 'review'` and firing `vie_payment_needs_review` instead of 500 retryable errors.
- **PAY-4**: **FIXED**
  - `vielimousine-child/inc/src/Validation/Schemas/PaymentEntryValidation.php` (`rules`, `normalizePaidAt`): Capped `paid_at` length and added strict `Asia/Ho_Chi_Minh` MySQL/ISO datetime normalization defaulting omitted/blank `paid_at` to `current_time('mysql')`.
  - `vielimousine-child/inc/src/Http/Controllers/PaymentLogController.php` (`store`): Validated/normalized `paid_at` (422 on invalid format) and injected `$clean['created_by'] = get_current_user_id()` (`> 0`).
  - `vielimousine-child/inc/src/Service/Payment/PaymentService.php` (`manualEntry`): Ensured direct service calls also default `paid_at` and `created_by` and mark ledger execution as manual (`isManual: true`).
  - `vielimousine-child/inc/src/Service/Payment/PaymentLedger.php` (`recordInTx`): Rejected `draft` orders for all manual/gateway entries and capped `refund`/`void` at refundable net paid amount (`422` via `PaymentException` in `PaymentLogController::store`).
- **PAY-5**: **PARTIAL (PaymentLedger owned part FIXED; OrderActionController/OrderService handed off per task scope)**
  - `vielimousine-child/inc/src/Service/Payment/PaymentLedger.php` (`recordInTx`, `computeLedgerTotals`, `derivePaymentStatus`): Computed `gross_paid`, `refund_total`, and `void_total` separately; derived `payment_status = 'refunded'` when `total > 0`, `paid <= 0`, and `refund_total > 0` (`'pending'` on pure void); cleared stale `paid_at` (`NULL`) whenever `payment_status !== 'paid'`.
- **PAY-11**: **FIXED**
  - `vielimousine-child/inc/src/Email/OrderEmailService.php` (`register`, `onOrderCompleted`, `dispatchScheduled`, `doOrderCompleted`): Subscribed to `HookRegistry::ORDER_COMPLETED`, enqueued `order_completed` via shared `EmailQueue::enqueue()` (with `spawn_cron()` nudge), and dispatched `completed.php` to `customer_email` with `EmailQueue::runAudiences()` retry support.
- **PAY-14**: **PARTIAL (Email owned half FIXED; OrderService/UI halves owned elsewhere)**
  - `vielimousine-child/inc/src/Email/OrderEmailService.php` (`formatItem`, `resolveItemUnitLabel`, `buildOrderDescription`): Resolved item unit labels so room/combo lines render `"đêm"` only when the pricing/item unit is explicitly nights (`booking_type` in `night`/`nights`/`room_night` or `unit`/`pricing_unit` = nights), `"phòng"` for room/combo lines (overriding legacy DB `unit_label='đêm'`), and per-type labels (`"vé"`, `"ngày"`, `"gói"`, `"suất"`) otherwise; summed item `quantity` per unit in `buildOrderDescription()` instead of counting line rows.
  - `vielimousine-child/inc/src/Email/Templates/_partials.php` (`vie_email_resolve_unit_label`, `vie_email_render_items`): Applied the same unit-label resolution at render time for direct template/fixture callers.
- **ORD-10**: **PARTIAL (Webhook owned half FIXED; OrderLookupController/PublicOrderController owned elsewhere)**
  - `vielimousine-child/inc/src/Service/Payment/SepayWebhook.php` (`processOrder`): Moved idempotency check ahead of status checks and routed `no_show` and `draft` orders to `order_cancelled_manual_review` (persisting `review` status and notifying `PaymentReviewNotifier`) identically to `cancelled`.
- **ADM1-19**: **PARTIAL (Payments backend half FIXED; OrderRepository/ReportsView owned elsewhere)**
  - `vielimousine-child/inc/src/Repository/PaymentLogRepository.php` (`parseHotelIds`, `all`, `applyFilters`, `findOrderIdsByHotelIds`, `attachOrderHotelIds`): Added validated `hotel_ids` CSV/array positive-integer filter via `vie_order_item` lookup and attached sorted distinct `hotel_ids` (`list<int>`) per payment row in `all()`.
  - `vielimousine-child/inc/src/Http/Controllers/PaymentLogController.php` (`index`): Validated `hotel_ids` query param and returned HTTP `422` `validation_error` on malformed values.

## Tests Added

- `vielimousine-child/inc/tests/unit/payment-ledger-test.php` (new, 23 assertions): Covers `SELECT ... FOR UPDATE` inside TX, concurrent webhook overpayment & concurrent cancel races, CAS auto-confirm, `no_show`/`draft` webhook review routing, manual `created_by` & `paid_at` default/ISO normalization/422 validation, `refund`/`void` upper-bound 422, `refunded` status & `paid_at = null` clearing on partial/full refund and void, `ORDER_COMPLETED` email queueing & rendering, multi-room/night/ticket unit labels & `order_description` quantity sums, and `PaymentLogRepository` `hotel_ids` filtering + per-row `hotel_ids` attachment.

## Verification Tails

### `php -l` on all 10 changed/new PHP files
```text
No syntax errors detected in vielimousine-child/inc/src/Service/Payment/OrderNotPayableException.php
No syntax errors detected in vielimousine-child/inc/src/Service/Payment/PaymentLedger.php
No syntax errors detected in vielimousine-child/inc/src/Service/Payment/PaymentService.php
No syntax errors detected in vielimousine-child/inc/src/Service/Payment/SepayWebhook.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/PaymentEntryValidation.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/PaymentLogController.php
No syntax errors detected in vielimousine-child/inc/src/Repository/PaymentLogRepository.php
No syntax errors detected in vielimousine-child/inc/src/Email/OrderEmailService.php
No syntax errors detected in vielimousine-child/inc/src/Email/Templates/_partials.php
No syntax errors detected in vielimousine-child/inc/tests/unit/payment-ledger-test.php
```

### `cd vielimousine-child && for f in inc/tests/unit/*.php; do printf '%s: ' $(basename $f); php $f 2>&1 | tail -1; done`
```text
auth-rate-limit-and-sweep-test.php: --- Auth rate limit & SecuritySweep: 15 passed, 0 failed ---
auth-role-installer-test.php: --- Auth RoleInstaller: 10 passed, 0 failed ---
auth-session-revocation-test.php: --- Auth session & role restriction: 17 passed, 0 failed ---
backup-restore-and-repo-update-test.php: --- Backup, schema reset & repository update: 11 passed, 0 failed ---
booking-quote-domain-test.php: --- Booking quote domain: 100 passed, 0 failed ---
booking-quote-integration-test.php: --- Booking quote integration: 34 passed, 0 failed ---
booking-quote-payment-storage-test.php: --- Booking quote payment storage: 16 passed, 0 failed ---
booking-quote-payment-test.php: --- Booking quote payments: 23 passed, 0 failed ---
booking-quote-pricing-test.php: --- Booking quote pricing: 18 passed, 0 failed ---
booking-quote-workflow-test.php: --- Booking quote workflow: 26 passed, 0 failed ---
child-policy-test.php: --- ChildPolicy: 5 passed, 0 failed ---
coupon-bulk-test.php: --- Coupon bulk: 16 passed, 0 failed ---
hotel-fixes-test.php: --- Hotel & room fixes: 20 passed, 0 failed ---
invoice-numbering-and-vat-test.php: --- Invoice numbering & VAT: 23 passed, 0 failed ---
order-auth-and-public-test.php: --- Order auth & public controller: 25 passed, 0 failed ---
order-lifecycle-and-customer-test.php: --- Order lifecycle & customer: 23 passed, 0 failed ---
order-lookup-and-checkout-test.php: --- Order lookup & checkout: 20 passed, 0 failed ---
order-lookup-rate-limit-test.php: --- Order lookup rate limit: 14 passed, 0 failed ---
page-route-limo-missing-link-test.php: Page route tip link: 2 passed
payment-email-test.php: --- Payment email notifications: 19 passed, 0 failed ---
payment-ledger-test.php: --- Payment ledger & webhook fixes: 23 passed, 0 failed ---
pricing-fixes-test.php: --- Pricing fixes: 20 passed, 0 failed ---
report-scope-and-discount-test.php: --- Reports scope & discount: 10 passed, 0 failed ---
room-allocation-test.php: --- RoomAllocation: 8 passed, 0 failed ---
schema-manager-test.php: --- Schema manager: 18 passed, 0 failed ---
sepay-webhook-signature-test.php: SePay Webhook signature: 6 assertions, 0 failures
validator-test.php: --- Validator: 17 passed, 0 failed ---
```

## Blocked / Handoff

- **PAY-5 (`OrderActionController::cancel` & `OrderService::cancel`)**: Owned by the ORD worker (`inc/src/Http/Controllers/OrderActionController.php`, `inc/src/Service/Order/OrderService.php`). Needs integer & `refund_amount <= order.paid_amount` validation returning HTTP `422` in `OrderActionController::cancel` instead of silent `min($refundAmount, $paidAmount)` clamping in `OrderService::cancel`, plus locking `vie_order` inside `cancel()` TX and recording post-refund `paid_amount` in `after_json` (ORD-12). Note: `PaymentLedger::recordInTx()` now enforces `refund <= refundable` under `FOR UPDATE` and sets `payment_status = 'refunded'` + `paid_at = null` on full refund.
- **PAY-1 (`OrderRepository::findForUpdate`)**: `inc/src/Repository/OrderRepository.php` is outside FIX-PAY ownership; `PaymentLedger::lockOrderForUpdate()` executes `SELECT * FROM {$wpdb->prefix}vie_order WHERE id = %d FOR UPDATE` directly and automatically delegates to `$this->orderRepo->findForUpdate()` if added by the ORD worker.
- **ORD-10 (Public lookup/checkout half)**: `OrderLookupController::lookup()` and `PublicOrderController::checkout()` are owned outside FIX-PAY.
- **ADM1-19 (Orders backend & frontend wiring)**: `OrderRepository` (`hotel_ids` filter + `hotel_ids` aggregate) and `ReportsView.vue` passing `hotel_ids` to `paymentsApi.list` are owned outside FIX-PAY.
