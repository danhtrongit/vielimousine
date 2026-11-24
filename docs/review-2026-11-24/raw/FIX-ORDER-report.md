# FIX-ORDER Report

## Status per Finding

- **AUTH-6**: **FIXED**
  - `Http/Controllers/OrderController.php::store` (L87-L115): strips client `sales_user_id` and forces `$validated['sales_user_id'] = (int) get_current_user_id() ?: null` unless `current_user_can('vie_view_all_orders')`.
  - `Http/Controllers/OrderController.php::update` (L153-L184): strips `sales_user_id` and `partner_payment_status` unless `current_user_can('vie_view_all_orders')`, coerces non-array JSON body, and runs `OrderValidation::crossValidate()`.
  - `Validation/Schemas/OrderValidation.php` (L8-L125) & `Validation/Schemas/OrderCreateValidation.php` (L17, L83-L85): added `PARTNER_PAYMENT_STATUSES` (`not_created,pending,partial,paid,cancelled,refunded`) `in:` whitelist on `partner_payment_status`, dropped `nullable` on `NOT NULL` update columns (`customer_phone`, `customer_name`, `partner_payment_status`, `cost_total`, `profit_total`), and added `validateSalesUserId()` verifying the target user exists in `wp_users` and holds a Vie staff role (`administrator`, `vie_sales`, `vie_hotel_manager`).
- **AUTH-7**: **PARTIAL** (backend FIXED; admin-app UI tweak handed off)
  - `Http/Controllers/OrderActionController.php::cancel` (L214-L218): rejects `$refundAmount > 0` with HTTP 403 `forbidden` (`"Chỉ quản trị viên được ghi hoàn tiền"`) when `!current_user_can('vie_manage_payments')`.
- **AUTH-12 / PUBB-8**: **FIXED**
  - `Http/Controllers/PublicOrderController.php::create` (L22-L46): replaced custom `REMOTE_ADDR` + sliding transient `rateLimitExceeded()` with `RateLimiter::check('public_order_create', 5, 300)` and `ClientIp::clientIp() ?: null` for stored order IP; deleted `rateLimitExceeded()`.
  - `Http/Controllers/OrderController.php::store` (L114): switched stored order IP to `ClientIp::clientIp() ?: null`.
- **ORD-1**: **FIXED** (coupon usage release part belongs to ORD-9 / coupon package)
  - `Service/Order/OrderService.php::cancel`, `transition`, `restoreStock` (L316, L444-L459, L637-L663): extracted `restoreStock(array $items, ?string $minDate = null)`; in `transition()` when `$current === 'pending' && $newStatus === 'no_show'`, restores room stock inside the transaction, marks active `vie_order_item` rows `status = 'no_show'`, and calls `customerRepo->recomputeBookingCount()`.
  - `Cron/NoShowSweep.php::run`, `futureNights` (L50-L157): wrapped per-order sweep in DB transaction, restores `vie_room_price.stock` for dates `>= $today`, sets active `vie_order_item.status = 'no_show'`, and recomputes customer `booking_count`.
  - `Repository/CustomerRepository.php::recomputeBookingCount`, `recomputeAllBookingCounts` (L120-L163): excluded `'no_show'` alongside `'cancelled'` and `'draft'`.
- **ORD-10 (covers PAY-6 & PUBB-2)**: **PARTIAL** (lookup & checkout FIXED; `SepayWebhook.php` handed off)
  - `Http/Controllers/OrderLookupController.php::lookup` (L41-L97): returns 404 for `draft` orders; forces `$remaining = 0` (`amount_due = 0`) and `bank_transfer = null` when `status` is in `['cancelled', 'no_show', 'completed', 'draft']` or `payment_status` is in `['paid', 'refunded']`.
  - `Http/Controllers/PublicOrderController.php::checkout` (L118-L128): allows only `status` in `['pending', 'confirmed']` and blocks `payment_status` in `['paid', 'refunded']`, returning HTTP 409 `invalid_state`.
- **ORD-14**: **FIXED**
  - `Repository/CustomerRepository.php::normalizePhone`, `countOrders` (L92-L119): canonicalizes `+84` / `84` + 9 digits to `0` + 9 digits while preserving non-VN `+<country>` numbers; added `countOrders(int $customerId)`.
  - `Http/Controllers/CustomerController.php::store`, `update`, `destroy`, `normalizePhoneInput` (L43-L113): normalizes valid phone strings before `Validator::validate()` so `unique` checks canonical phone; returns HTTP 409 `customer_in_use` in `destroy()` when `countOrders($id) > 0`.
  - `Validation/Schemas/CustomerValidation.php::updateRules` (L22-L34): dropped `nullable` on `NOT NULL` columns (`phone`, `name`).
- **PAY-9**: **FIXED**
  - `Cron/NoShowSweep.php::run` (L25-L76): added `AND payment_status <> 'paid' AND total > 0` to both candidate `SELECT` and CAS `UPDATE` so 0-VND (`payment_status = 'paid'`) and paid orders are never marked `no_show`.
- **PAY-14**: **PARTIAL** (`OrderService` FIXED; email rendering handed off)
  - `Service/Order/OrderService.php::create` (L230): changed saved `vie_order_item.unit_label` from `'đêm'` to `'phòng'` to match `quantity = $bd->numRooms`.
- **PUBA-11 (backend half)**: **FIXED**
  - `Http/Controllers/OrderLookupController.php::lookup`, `maskEmail` (L99-L152): returns masked `customer_email` (first 2 chars + `***@domain`, or 1 char + `***@domain` when local part <= 2 chars, or `null`), plus `customer_email_masked` and `has_customer_email`.

## Tests Added

- `vielimousine-child/inc/tests/unit/order-auth-and-public-test.php` (25 assertions: AUTH-6, AUTH-7, AUTH-12, PUBB-8)
- `vielimousine-child/inc/tests/unit/order-lookup-and-checkout-test.php` (20 assertions: ORD-10, PAY-6, PUBB-2, PUBA-11)
- `vielimousine-child/inc/tests/unit/order-lifecycle-and-customer-test.php` (23 assertions: ORD-1, ORD-14, PAY-9, PAY-14)

## Verification Tails

### `php -l` (14 changed/created PHP files)
```text
No syntax errors detected in vielimousine-child/inc/src/Service/Order/OrderService.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/OrderController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/OrderActionController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/OrderLookupController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/PublicOrderController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/CustomerController.php
No syntax errors detected in vielimousine-child/inc/src/Repository/CustomerRepository.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/OrderValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/OrderCreateValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/CustomerValidation.php
No syntax errors detected in vielimousine-child/inc/src/Cron/NoShowSweep.php
No syntax errors detected in vielimousine-child/inc/tests/unit/order-auth-and-public-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/order-lookup-and-checkout-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/order-lifecycle-and-customer-test.php
```

### Unit Test Suite (`inc/tests/unit/*.php`)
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
pricing-fixes-test.php: --- Pricing fixes: 20 passed, 0 failed ---
report-scope-and-discount-test.php: --- Reports scope & discount: 10 passed, 0 failed ---
room-allocation-test.php: --- RoomAllocation: 8 passed, 0 failed ---
schema-manager-test.php: --- Schema manager: 18 passed, 0 failed ---
sepay-webhook-signature-test.php: SePay Webhook signature: 6 assertions, 0 failures
validator-test.php: --- Validator: 17 passed, 0 failed ---
```

## Blocked / Handoff

1. **ORD-10 / PAY-6 / PUBB-2 (`SepayWebhook.php` part)**: `vielimousine-child/inc/src/Service/Payment/SepayWebhook.php` (and `PaymentLedger.php` under PAY-1) must route incoming transfers for `no_show`, `draft`, and `refunded` orders to manual review (`order_cancelled_manual_review` / non-payable review) instead of recording ledger payments, matching `cancelled`.
2. **PAY-14 (Email rendering part)**: `vielimousine-child/inc/src/Email/Templates/_partials.php` (line 26/40) and `vielimousine-child/inc/src/Email/OrderEmailService.php` (`formatItem` ~L488 and `buildOrderDescription`) need render-time override of legacy `unit_label === 'đêm'` to `'phòng'` for historical DB rows and summed `quantity` in `buildOrderDescription`.
3. **AUTH-7 (`admin-app` tweak)**: In `vielimousine-child/admin-app/src/views/orders/OrderDetailView.vue` (L80-L84, L115-L123, L582-L585), `openCancelDialog()` currently initializes `cancelRefundAmount.value = order.value?.paid_amount ?? 0`. For users without `vie_manage_payments` (e.g. `vie_sales`), `openCancelDialog()` and `doCancel()` must force `cancelRefundAmount = 0` and hide/disable the refund `InputNumber`, otherwise cancelling a paid/partially-paid order sends `refund_amount > 0` and hits the new 403 `forbidden` guard.
4. **ORD-9 / ORD-11 (Coupon release & multi-item coupon eligibility)**: Coupon-related paths in `OrderService` and `CouponService` were intentionally left untouched per task ownership constraints for the coupon package.
