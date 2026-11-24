# FIX-DATA Report

## Per-Finding Status

| ID | Status | Summary |
|---|---|---|
| AUTH-8 (DATA-11) | FIXED | Gated `GET /reports/orders-export` with `vie_view_all_orders` in both `RestRouter` and `ReportsController::ordersDetailedExport()`; kept `/reports/by-hotel` on `vie_view_reports` (with `CostVisibility` hiding cost/profit for non-admin). |
| AUTH-16 | FIXED | Blocked invoice generation/numbering (`409 invoice_not_allowed`) for `draft` orders and `cancelled` orders without an existing `invoice_number`, while permitting re-prints of previously numbered cancelled orders. |
| DATA-2 | FIXED | Added `SchemaManager::MIGRATION_OPTIONS` and `SchemaManager::reset()`, and updated `BackupService::restore()` to clear schema/one-shot migration options and re-run `SchemaManager::install()`, returning `schema_upgraded: true`. |
| DATA-3 | FIXED | Made `BackupService::translateViePrefix()` public (token-aware outside string literals/comments), added `BackupService::referencedTables()` + `BackupService::assertAllowedSql()`, and updated `BackupController::restore()` to translate prefixes and validate before snapshotting (aborting with `422` if no `vie_*` tables are referenced). |
| DATA-5 | FIXED | Aligned `SepayWebhookEventSchema::install()` to two-space `PRIMARY KEY  (id),` for consistency across all schemas. |
| DATA-8 | FIXED | Checked `$wpdb->update()` === `false` (and `$wpdb->insert()` === `false`) in `AbstractRepository`, throwing `RepositoryException` while keeping `0` affected rows as success; wrapped CRUD `store`/`update` callbacks in `RestRouter::guardRepositoryErrors()` to map `Duplicate entry` to HTTP `409 duplicate_entry` (with inferred field `phone`/`code`/`slug`/`email`). |
| DATA-9 | FIXED | Replaced broken `LOCK TABLES vie_order WRITE` + `wp_cache_add` sleep loop with MySQL `GET_LOCK('vie_invoice_alloc', 5)` / `RELEASE_LOCK` + InnoDB transaction (`START TRANSACTION` / `COMMIT` / `ROLLBACK`) + `SELECT ... FOR UPDATE` on `vie_order` and `wp_options`, checking `update_option()` return and returning `503` on lock timeout. |
| DATA-10 | FIXED | Fixed reverse-VAT calculation and summary table in `inc/templates/invoice/tax-invoice.php` so `subtotal - discount === total` and `preTax + taxInTotal === total` in exact integer VND; documented formula in comment and rendered `$it['unit_label']` with `'Đêm'` fallback. |
| DATA-13 | FIXED | Added `ReportsController::computeOrderExtraDiscounts()` to prorate unallocated `o.discount` across active order items without double-subtracting pre-prorated `OrderService` discounts; exposed `revenue` (net), `revenue_gross`, and `revenue_net` in `byHotel()`; blanked order-level monetary columns (`null`) on `item_index > 0` rows in `ordersDetailedExport()` and added `item_index` / `is_first_item_of_order`. |

## Changes by File & Function

- `vielimousine-child/inc/src/Http/RestRouter.php`
  - `register()`: changed `/reports/orders-export` `permission_callback` from `vie_view_reports` to `vie_view_all_orders`.
  - `crudWithCaps()`, `guardRepositoryErrors()`: wrapped `store`/`update` routes to catch `RepositoryException`, mapping `Duplicate entry` to `409 duplicate_entry` and other DB failures to `500 database_error`.
- `vielimousine-child/inc/src/Http/Controllers/ReportsController.php`
  - `byHotel()`: prorates unallocated `o.discount` across active items, adjusts `profit`, and returns `revenue` (net), `revenue_gross`, and `revenue_net`.
  - `ordersDetailedExport()`: enforces `current_user_can('vie_view_all_orders')` (`403`), prorates unallocated item discounts, adds `item_index`, `is_first_item_of_order`, `item_gross`, `item_discount`, and sets `order_total`, `order_paid`, `order_outstanding`, `order_discount`, `pay_deposit_sum`, `pay_payment_sum` to `null` when `item_index > 0`.
  - `computeOrderExtraDiscounts()`: integer VND proportional splitter across all active items per order with last-item rounding remainder absorption.
- `vielimousine-child/inc/src/Http/Controllers/InvoiceController.php`
  - `data()`, `pdf()`, `ensureOrderAccessible()`: rejects `draft` and unnumbered `cancelled` orders with `409 invoice_not_allowed` before allocation, maps `InvoiceLockException` to `503`, and logs unexpected exceptions without leaking raw SQL errors.
- `vielimousine-child/inc/src/Service/Invoice/InvoiceService.php`
  - `assertOrderInvoiceable()`: validates status/existing number invariant.
  - `getOrAssignNumber()`, `renderPdf()`: replaced `LOCK TABLES` with `GET_LOCK('vie_invoice_alloc', 5)` + `START TRANSACTION` + `SELECT ... FOR UPDATE` + `ROLLBACK` (with option cache invalidation on rollback) + `RELEASE_LOCK`.
- `vielimousine-child/inc/src/Service/Invoice/InvoiceLockException.php` & `InvoiceNotAllowedException.php`
  - Added typed exceptions for 503 lock contention and 409 status guard.
- `vielimousine-child/inc/src/Service/Settings/InvoiceSettings.php`
  - `allocateNumber()`: ensures option row exists, clears stale option cache, row-locks option in `wp_options` (`FOR UPDATE`), increments `next_seq`, and throws `\RuntimeException` if `update_option()` or `$wpdb` fails.
- `vielimousine-child/inc/templates/invoice/tax-invoice.php`
  - Documented and implemented integer VND reverse-VAT & discount reconciliation (`subtotal`, `discount`, `preTax`, `taxInTotal`, `total`), gross line display before coupon, and `$it['unit_label'] ?: 'Đêm'`.
- `vielimousine-child/inc/src/Repository/AbstractRepository.php`
  - `create()`, `update()`: throws `RepositoryException` when `$wpdb->update()` / `$wpdb->insert()` returns `false`, preserving `0` affected rows as success.
- `vielimousine-child/inc/src/Schema/SchemaManager.php`
  - Added `MIGRATION_OPTIONS` constant and `reset(): void`.
- `vielimousine-child/inc/src/Schema/SepayWebhookEventSchema.php`
  - `install()`: changed `PRIMARY KEY (id),` to `PRIMARY KEY  (id),`.
- `vielimousine-child/inc/src/Service/Backup/BackupService.php` & `Http/Controllers/BackupController.php`
  - `BackupService::translateViePrefix()`, `referencedTables()`, `assertAllowedSql()`, `restore()`: token-aware cross-prefix `vie_*` translation, pre-snapshot table extraction, `SET FOREIGN_KEY_CHECKS=1` recovery, and post-restore `SchemaManager` option reset + `install()`.
  - `BackupController::restore()`: validates allowlist and non-empty `referencedTables($sql)` (`422`) before writing auto-snapshot.

## Tests Added

- `vielimousine-child/inc/tests/unit/invoice-numbering-and-vat-test.php` (23 assertions: AUTH-16, DATA-9, DATA-10)
- `vielimousine-child/inc/tests/unit/report-scope-and-discount-test.php` (10 assertions: AUTH-8/DATA-11, DATA-13)
- `vielimousine-child/inc/tests/unit/backup-restore-and-repo-update-test.php` (11 assertions: DATA-2, DATA-3, DATA-5, DATA-8)

## Verification Tails

### `php -l` (all 16 touched/added PHP files)
```text
No syntax errors detected in vielimousine-child/inc/src/Http/RestRouter.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/ReportsController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/InvoiceController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/BackupController.php
No syntax errors detected in vielimousine-child/inc/src/Service/Invoice/InvoiceService.php
No syntax errors detected in vielimousine-child/inc/src/Service/Invoice/InvoiceLockException.php
No syntax errors detected in vielimousine-child/inc/src/Service/Invoice/InvoiceNotAllowedException.php
No syntax errors detected in vielimousine-child/inc/src/Service/Settings/InvoiceSettings.php
No syntax errors detected in vielimousine-child/inc/src/Service/Backup/BackupService.php
No syntax errors detected in vielimousine-child/inc/templates/invoice/tax-invoice.php
No syntax errors detected in vielimousine-child/inc/src/Repository/AbstractRepository.php
No syntax errors detected in vielimousine-child/inc/src/Schema/SchemaManager.php
No syntax errors detected in vielimousine-child/inc/src/Schema/SepayWebhookEventSchema.php
No syntax errors detected in vielimousine-child/inc/tests/unit/invoice-numbering-and-vat-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/report-scope-and-discount-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/backup-restore-and-repo-update-test.php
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
order-lifecycle-and-customer-test.php:   thrown in /Users/danhtrongit/Projects/vielimousine/vielimousine-child/inc/tests/unit/order-lifecycle-and-customer-test.php on line 292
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
*(Note: `order-lifecycle-and-customer-test.php` is a concurrent worker's new test failing on `SQLSTATE[HY000]: no such table: wp_vie_payment_log` inside `OrderService::loadPayments()`, unrelated to `FIX-DATA`.)*

## Blocked / Handoff (Unowned Files)

- **`vielimousine-child/admin-app/src/views/reports/ReportsView.vue` & `src/api/reports.api.ts` (AUTH-8 / DATA-13):**
  1. Hide the "Xuất CSV chi tiết" button (`ReportsView.vue:268-275`) unless the logged-in user has `vie_view_all_orders` (also guard `ordersApi.list` / `paymentsApi.list` calls on mount at `ReportsView.vue:100-107` for `vie_hotel_manager`).
  2. Update `OrderExportRow` in `reports.api.ts:32-65` so `order_total`, `order_paid`, `order_outstanding`, `order_discount`, `pay_deposit_sum`, `pay_payment_sum` have type `number | null` (plus optional `item_index: number`, `is_first_item_of_order: boolean`, `revenue_gross?: number`, `revenue_net?: number` on `ByHotelRow`), and clarify date-filter labels (`checkin` for `by-hotel` vs `created_at` for `orders-export`). Note: `useCsvExport.ts` already serializes `null` as `''`, so runtime CSV export works immediately.
- **`vielimousine-child/admin-app/src/components/InvoicePreview.vue` (DATA-10):**
  - Mirror the PHP `tax-invoice.php` reverse-VAT formula (`taxAmount = Math.round(total - total / (1 + vatRate / 100))`, `preTax = total - taxAmount`, show `Tạm tính` row above `Giảm giá`, and use `it.unit_label || 'Đêm'`).
- **Direct controller invocations outside `RestRouter` (DATA-8):**
  - REST requests to CRUD `store`/`update` endpoints are already protected by `RestRouter::guardRepositoryErrors()` (returning `409 duplicate_entry`). If unit tests invoke `CustomerController::update()` / `CouponController::update()` directly without going through `RestRouter`, catching `RepositoryException` inside those controllers is optional hygiene for their owner.
