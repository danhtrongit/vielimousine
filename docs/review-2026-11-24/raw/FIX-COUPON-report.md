# FIX-COUPON Report

## Status per Finding

- **ORD-9**: **FIXED**
  - `Service/Coupon/CouponService.php::releaseUsage` (L273-L299), `Repository/CouponUsageRepository.php::findByOrderId`, `deleteById` (L53-L95), `Repository/CouponRepository.php::decrementUsed` (L169-L185): Added idempotent coupon usage release that deletes `vie_coupon_usage` row(s) for the order and decrements `vie_coupon.used_count` via `CASE WHEN used_count >= 1 THEN used_count - 1 ELSE 0 END` only when a usage row was actually deleted.
  - `Service/Order/OrderService.php::cancel` (L468-L470) & `OrderService::transition` (L595-L597): Invoked `releaseUsage($orderId)` inside the DB transaction after the CAS status update succeeds (`cancelled` and `pending -> no_show`).
  - `Cron/NoShowSweep.php::run` (L109-L111): Invoked `CouponService::releaseUsage($id)` inside the per-order transaction after the CAS `no_show` update succeeds.
- **ORD-11**: **FIXED**
  - `Service/Coupon/CouponService.php::evaluateForOrder`, `isEligible`, `checkItemRestrictions` (L74-L202): Evaluated `hotel_ids`, `room_ids`, and `booking_types` restrictions against every item in a multi-item order; summed `eligible_subtotal` across eligible items only, rejected with `CouponException` when zero items are eligible, kept `min_order` against the full order subtotal, and computed discount strictly on `eligible_subtotal`.
  - `Service/Order/OrderService.php::create` (L139-L185, L273-L315): Rounded coupon discount via `Money::roundVND()` (clamped to `eligible_subtotal`) and prorated `line_discount` strictly across eligible items (last eligible item absorbs rounding remainder) so `SUM(line_discount) == discount` and `SUM(line_total) == total`.
- **PRC-2**: **FIXED**
  - `Service/Coupon/CouponService.php::normalizeEmail`, `validate`, `recordUsage`, `countUsageForEmail` (L17-L26, L228-L355) & `Repository/CouponRepository.php::findForUpdate` (L78-L86): Trimmed and lowercased emails in `validate()`, `recordUsage()`, `OrderService::create()`, and `CouponUsageController::store()`; rejected empty email with `"Mã yêu cầu email"` when `usage_limit_per_user > 0`; excluded `cancelled`, `no_show`, and `draft` orders in `countUsageForEmail()` (`LEFT JOIN vie_order` + `LOWER(TRIM(u.user_email)) = %s`); made check+redeem atomic by locking `vie_coupon` with `SELECT ... FOR UPDATE` inside `recordUsage()`, re-counting per-email usage under the lock, and calling `incrementUsedAtomic()`.
- **PRC-3 (and PRC-12)**: **FIXED**
  - `Service/Coupon/CouponService.php::validate`, `evaluateForOrder`, `checkCouponLevelRules`, `checkItemRestrictions` (L32-L202, L320-L368): Added `bool $isStaff = false`; rejected `sales_only` coupons for non-staff callers with `"Mã chỉ dành cho kênh sales"`; treated non-empty `hotel_ids`, `room_ids`, or `booking_types` restrictions with `null` context as ineligible; treated date-only `valid_to` (`YYYY-MM-DD`) as `23:59:59`.
  - `Http/Controllers/CouponActionController.php::validateCoupon` (L17-L74): Optionally authenticated Bearer JWT for admin wizard callers (`vie_create_orders` / `vie_manage_coupons`), resolved `hotel_id` from `room_id` via `RoomRepository` when omitted, and stripped internal coupon columns (`used_count`, `created_by`, restriction arrays) on public responses (`coupon: null` when invalid).
  - `Http/Controllers/PublicOrderController.php::create` (L61) & `Http/Controllers/OrderController.php::store` (L129): Passed explicit `isStaff = false` on public checkout and `isStaff = true` on staff order creation.
- **PRC-9 (backend half) + AUTH-17 + AUTH-1 (Coupon* & Order* schemas)**: **FIXED**
  - `Validation/Schemas/CouponValidation.php::createRules`, `updateRules`, `crossValidate` (L8-L185) & `Validation/Schemas/CouponBulkValidation.php::rules`, `crossValidate` (L15-L85): Enforced cross-field validation with Vietnamese messages (`percentage` in `1..100`, amounts `>= 0`, `usage_limit` / `usage_limit_per_user >= 0`, `usage_limit_per_user <= usage_limit`, `usage_limit >= used_count` on update, valid date/datetime strings, and `valid_to >= valid_from`); added wildcard rules for `hotel_ids.*`, `room_ids.*`, `booking_types.*`; dropped client-settable `created_by` from `createRules()`.
  - `Http/Controllers/CouponController.php::store`, `update` (L38-L100): Guarded non-array JSON bodies, stripped `created_by`/`used_count`, set `created_by = get_current_user_id() ?: null` server-side on create, and wired `CouponValidation::crossValidate()`.
  - `Validation/Schemas/CouponValidation.php`, `CouponBulkValidation.php`, `Service/Coupon/CouponBulkService.php::buildSharedColumns` (L158-L163), `Validation/Schemas/OrderValidation.php`, `Validation/Schemas/OrderItemValidation.php`: Dropped `nullable|` on `NOT NULL` DB columns per `CHECK-AUTH.md` (`min_order`, `is_active`, `sales_only`, update `code`/`type`/`value`, `template.is_active`, `template.sales_only`, and unused `OrderValidation::createRules` / `OrderItemValidation` `NOT NULL` fields) and changed `CouponBulkService` boolean defaults to `isset()` so `null` preserves defaults (`is_active = 1`, `sales_only = 0`).
- **PRC-10 (coupon delete part)**: **FIXED**
  - `Repository/CouponRepository.php::countReferences` (L190-L207) & `Http/Controllers/CouponController.php::destroy` (L102-L124): Checked references across both `vie_order.coupon_id` and `vie_coupon_usage.coupon_id`; returned HTTP `409` `coupon_in_use` (`"Không thể xóa mã giảm giá đã phát sinh đơn hàng — vui lòng chuyển sang trạng thái Vô hiệu."`) instead of orphaning order coupon references, while allowing `204` hard-delete on unused coupons.
- **PRC-5 (remaining caller wiring)**: **FIXED**
  - `Service/Order/OrderService.php::create`, `resolveCreateOptions` (L56-L120, L621-L702) & `Http/Controllers/PublicOrderController.php::create` (L61): Wired `$this->priceCalc->quote($qr, false, $resolvedEnforceActive)` with `enforceActive = true` for public (`PublicOrderController::create` and non-staff `website`) orders and `enforceActive = false` for staff (`OrderController::store`).
- **PAY-5 (remaining) & ORD-12**: **FIXED**
  - `Http/Controllers/OrderActionController.php::cancel` (L195-L265): Validated integer `refund_amount >= 0`, preserved `403` without `vie_manage_payments`, rejected `refund_amount > paid_amount` with HTTP `422` Vietnamese message (`"Số tiền hoàn vượt quá số tiền khách đã thanh toán"`), and mapped `PaymentException`/`OrderException` to `422`.
  - `Service/Order/OrderService.php::cancel` (L422-L545) & `Repository/OrderRepository.php::findForUpdate` (L275-L283): Locked `vie_order` via `SELECT ... FOR UPDATE` inside `START TRANSACTION`, threw `OrderNotPayableException` instead of silently clamping `refund_amount`, delegated manual refund recording to `PaymentLedger::recordInTx($paymentReq, true)` (setting `payment_status = 'refunded'` and `paid_at = null` on full refund, `'partial'` and `paid_at = null` on partial refund), and recorded post-refund `paid_amount` and `payment_status` in `after_json` and `refundCtx`.
- **NEW-1 (`CHECK-ORDER.md` — phone normalization equivalence & migration)**: **FIXED**
  - `Repository/CustomerRepository.php::findByPhone`, `phoneLookupCandidates` (L55-L108): Normalized input phone and matched against both indexed canonical/legacy variants (`0xxx`, `+84xxx`, `84xxx`) and SQL-stripped legacy punctuated/spaced `phone` values, preferring the canonical `0xxx` record when duplicates coexist.
  - `Http/Controllers/OrderLookupController.php::lookup` (L41-L46) & `Http/Controllers/PublicOrderController.php::checkout` (L111-L117): Normalized both input `phone` and stored `$order['customer_phone']` before comparison.
  - `Schema/SchemaManager.php::normalizeLegacyPhones`, `MIGRATION_OPTIONS` (L11-L20, L112-L119, L309-L416): Added option-guarded (`vie_normalize_phones_v1`) one-shot idempotent migration normalizing `vie_customer.phone` and `vie_order.customer_phone` to canonical form (`0xxx`), skipping auto-merge and logging conflicts via `error_log` whenever normalizing a customer phone collides with another existing customer row.
- **NEW-2 (`CHECK-ORDER.md` — `NoShowSweep` batch resilience)**: **FIXED**
  - `Cron/NoShowSweep.php::run` (L53-L144): Caught `\Throwable` per order, rolled back only the failing order's transaction, logged via `error_log`, and continued sweeping remaining orders in the batch; also guarded post-commit `ORDER_NO_SHOW` hook dispatch in `try/catch`.
- **BQ Handoff Contract (Item 11)**: **FIXED**
  - `Schema/OrderSchema.php` (`VERSION = '1.3.0'`, L8, L45, L71) & `Schema/SchemaManager.php::migrateOrderBookingQuoteId` (L275-L307): Added `booking_quote_id BIGINT UNSIGNED DEFAULT NULL` + `KEY idx_booking_quote_id (booking_quote_id)` with idempotent migration (`vie_order_booking_quote_id_v1`).
  - `Repository/OrderRepository.php::create`, `update`, `castRow`, `findActiveByBookingQuoteId` (L217-L359): Added `booking_quote_id` fillable/cast/filter support, dual-persisted `booking_quote_id` into `draft_payload` JSON with automatic fallback if a legacy/test table lacks the `booking_quote_id` column, and implemented `findActiveByBookingQuoteId(int $quoteId, ?int $excludeOrderId = null, bool $forUpdate = false)` checking both the `booking_quote_id` column and `draft_payload` JSON (`quote_id` / `booking_quote_id`) for any row with `status <> 'cancelled'`.
  - `Service/Order/DuplicateBookingQuoteOrderException.php` (new), `Service/Order/OrderDraftService.php::save`, `update` (L22-L82), `Service/Order/OrderService.php::create` (L56-L227, L234-L320), `Http/Controllers/OrderController.php::store`, `storeDraft`, `updateDraft` (L121-L156, L261-L308), `Validation/Schemas/OrderCreateValidation.php` (L30-L32), `Validation/Schemas/OrderDraftValidation.php` (L15, L31): Implemented staff-only `manual_discount`, `booking_quote_id`, and `draft_id` support plus 409 duplicate rejection.

## BQ Handoff Contract Specification

1. **PHP Service Signature (`Vie\Service\Order\OrderService::create`)**:
   - Supports positional, options-array, and PHP 8 named parameters (both `snake_case` and `camelCase`):
     - `$orderService->create($req, ['manual_discount' => 500_000, 'booking_quote_id' => 42, 'draft_id' => 7, 'is_staff' => true])`
     - `$orderService->create($req, false, true, $manualDiscount, $bookingQuoteId, $draftId)`
     - `$orderService->create($req, manual_discount: 500_000, booking_quote_id: 42, is_staff: true)` (or `manualDiscount:`, `bookingQuoteId:`, `draftId:`)
2. **REST Endpoint (`POST /vie/v1/orders` — staff-only, `vie_create_orders`)**:
   - Accepts optional `manual_discount` (`int >= 0`), `booking_quote_id` (`int >= 1`), and `draft_id` (`int >= 1`).
   - Public `POST /vie/v1/public/orders` does NOT accept these fields, and `OrderService::create()` throws `OrderException` if `manual_discount > 0` or `booking_quote_id !== null` is passed when `is_staff === false`.
3. **Discount & Totals Accounting**:
   - Coupon discount is calculated first on eligible items (`ORD-11`).
   - `manual_discount` (VND `>= 0`) is applied **after** coupon discount, capped at the post-coupon subtotal so `total` is never `< 0`, rounded consistently with `Money::roundVND()`, stored in `vie_order.discount` (`couponDiscount + effectiveManualDiscount`), and prorated into `vie_order_item.line_discount` (`SUM(line_discount) === vie_order.discount`, `SUM(line_total) === vie_order.total`) so `ReportsController` does not double-deduct or under-deduct.
4. **Draft & Order Deduplication (`409`)**:
   - Both `OrderDraftService::save(..., ?int $salesUserId = null)` and `OrderService::create()` check `OrderRepository::findActiveByBookingQuoteId($quoteId, $excludeDraftId, $forUpdate)` before and inside `START TRANSACTION`.
   - Any second non-cancelled (`status <> 'cancelled'`) order or draft for the same `booking_quote_id` throws `Vie\Service\Order\DuplicateBookingQuoteOrderException` (extends `OrderException`, HTTP code `409`, `$httpStatus = 409`, `$errorCode = 'booking_quote_already_converted'`, message: `"Báo giá này đã có đơn hàng hoặc đơn nháp đang hoạt động, không thể tạo trùng."`).
   - When promoting an existing quote draft via `OrderService::create`, pass `draft_id` to exclude that draft from the conflict check and atomically delete the draft inside the order creation transaction. Once an order is `cancelled`, re-converting the same `booking_quote_id` is allowed.

## Tests Added

- `vielimousine-child/inc/tests/unit/coupon-fixes-test.php` (33 assertions): Covers ORD-9, ORD-11, PRC-2, PRC-3, PRC-12, PRC-9 backend, AUTH-17, AUTH-1 (`Coupon*`), and PRC-10 (`CouponController::destroy`).
- `vielimousine-child/inc/tests/unit/order-bq-and-cancel-test.php` (19 assertions): Covers PRC-5 (`enforceActive`), PAY-5 & ORD-12 (cancel over-refund 422, full refund -> `refunded` + `paid_at = null`, partial refund -> `partial` + penalty), NEW-2 (`NoShowSweep` per-order error isolation), and Item 11 (BQ `manual_discount`, `booking_quote_id`, 409 duplicate order/draft, draft promotion, and non-staff rejection).
- `vielimousine-child/inc/tests/unit/phone-normalization-test.php` (16 assertions): Covers NEW-1 phone normalization equivalence across `CustomerRepository::findByPhone`/`findOrCreateByPhone`, `OrderLookupController::lookup`, `PublicOrderController::checkout`, and `SchemaManager` one-shot idempotent migration + non-merging duplicate logging.

## Verification Tails

### `php -l` (28 changed/added PHP files)
```text
No syntax errors detected in vielimousine-child/inc/src/Repository/CouponRepository.php
No syntax errors detected in vielimousine-child/inc/src/Repository/CouponUsageRepository.php
No syntax errors detected in vielimousine-child/inc/src/Repository/OrderRepository.php
No syntax errors detected in vielimousine-child/inc/src/Repository/CustomerRepository.php
No syntax errors detected in vielimousine-child/inc/src/Service/Coupon/CouponService.php
No syntax errors detected in vielimousine-child/inc/src/Service/Coupon/CouponBulkService.php
No syntax errors detected in vielimousine-child/inc/src/Service/Order/DuplicateBookingQuoteOrderException.php
No syntax errors detected in vielimousine-child/inc/src/Service/Order/OrderDraftService.php
No syntax errors detected in vielimousine-child/inc/src/Service/Order/OrderService.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/CouponValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/CouponBulkValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/OrderCreateValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/OrderDraftValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/OrderValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/OrderItemValidation.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/CouponController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/CouponActionController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/CouponUsageController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/OrderController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/OrderActionController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/OrderLookupController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/PublicOrderController.php
No syntax errors detected in vielimousine-child/inc/src/Schema/OrderSchema.php
No syntax errors detected in vielimousine-child/inc/src/Schema/SchemaManager.php
No syntax errors detected in vielimousine-child/inc/src/Cron/NoShowSweep.php
No syntax errors detected in vielimousine-child/inc/tests/unit/coupon-fixes-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/order-bq-and-cancel-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/phone-normalization-test.php
```

### Unit Test Suite (`inc/tests/unit/*.php` — 30 files, 0 failures)
```text
auth-rate-limit-and-sweep-test.php: --- Auth rate limit & SecuritySweep: 20 passed, 0 failed ---
auth-role-installer-test.php: --- Auth RoleInstaller: 10 passed, 0 failed ---
auth-session-revocation-test.php: --- Auth session & role restriction: 17 passed, 0 failed ---
backup-restore-and-repo-update-test.php: --- Backup, schema reset & repository update: 11 passed, 0 failed ---
booking-quote-domain-test.php: --- Booking quote domain: 106 passed, 0 failed ---
booking-quote-integration-test.php: --- Booking quote integration: 42 passed, 0 failed ---
booking-quote-payment-storage-test.php: --- Booking quote payment storage: 19 passed, 0 failed ---
booking-quote-payment-test.php: --- Booking quote payments: 30 passed, 0 failed ---
booking-quote-pricing-test.php: --- Booking quote pricing: 23 passed, 0 failed ---
booking-quote-workflow-test.php: --- Booking quote workflow: 42 passed, 0 failed ---
child-policy-test.php: --- ChildPolicy: 5 passed, 0 failed ---
coupon-bulk-test.php: --- Coupon bulk: 16 passed, 0 failed ---
coupon-fixes-test.php: --- Coupon fixes: 33 passed, 0 failed ---
hotel-fixes-test.php: --- Hotel & room fixes: 20 passed, 0 failed ---
invoice-numbering-and-vat-test.php: --- Invoice numbering & VAT: 23 passed, 0 failed ---
order-auth-and-public-test.php: --- Order auth & public controller: 25 passed, 0 failed ---
order-bq-and-cancel-test.php: --- Order BQ & cancel fixes: 19 passed, 0 failed ---
order-lifecycle-and-customer-test.php: --- Order lifecycle & customer: 23 passed, 0 failed ---
order-lookup-and-checkout-test.php: --- Order lookup & checkout: 20 passed, 0 failed ---
order-lookup-rate-limit-test.php: --- Order lookup rate limit: 14 passed, 0 failed ---
page-route-limo-missing-link-test.php: Page route tip link: 2 passed
payment-email-test.php: --- Payment email notifications: 19 passed, 0 failed ---
payment-ledger-test.php: --- Payment ledger & webhook fixes: 23 passed, 0 failed ---
phone-normalization-test.php: --- Phone normalization & migration: 16 passed, 0 failed ---
pricing-fixes-test.php: --- Pricing fixes: 20 passed, 0 failed ---
report-scope-and-discount-test.php: --- Reports scope & discount: 10 passed, 0 failed ---
room-allocation-test.php: --- RoomAllocation: 8 passed, 0 failed ---
schema-manager-test.php: --- Schema manager: 18 passed, 0 failed ---
sepay-webhook-signature-test.php: SePay Webhook signature: 6 assertions, 0 failures
validator-test.php: --- Validator: 33 passed, 0 failed ---
```

## Blocked / Handoff

1. **Admin Order Create Wizard (`vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue` — unowned `admin-app`)**:
   - In `validateCoupon()` (~L242-L247), pass `user_email: wizard.value.customer.email.trim() || undefined` so per-email limited coupons (`usage_limit_per_user > 0`) preview valid in Step 2 instead of returning `"Mã yêu cầu email"`.
   - In `submit()` (~L338-L357), when creating an order from a booking quote draft (`draftId.value` / `wizard.value.booking_quote_id`), include `booking_quote_id`, `manual_discount`, and `draft_id: draftId.value` in `ordersApi.create(body)` so `OrderService::create` applies the quote discount and atomically consumes the draft without hitting the 409 duplicate guard.
2. **Quote-to-Order Payment Credit (`OrderService` / `BookingQuote` follow-up)**:
   - As noted in `FIX-BQ-report.md`, `OrderService::create()` now persists `booking_quote_id` and `manual_discount`; if accepted quote receipts from `vie_booking_quote_payment_receipt` should also be auto-credited into `vie_payment_log` on confirmation, wire a dedicated `quote_transfer` gateway entry per accepted receipt so `(gateway='sepay', transaction_id)` webhook replay checks do not collide.
