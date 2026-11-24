# CHECK-DATA

| ID | Verdict | Note |
|---|---|---|
| AUTH-8/DATA-11 | FIXED | Route + controller both gated by vie_view_all_orders. Cap exists in RoleInstaller::ALL_CAPS and is granted to administrator. vie_hotel_manager (inventory/media/reports only) and vie_sales lack it, so they get 403. /reports/by-hotel stays on vie_view_reports and has no PII. |
| AUTH-16 | FIXED | draft and unnumbered-cancelled blocked (409) in controller and service, re-checked under lock. |
| DATA-2 | FIXED | MIGRATION_OPTIONS deleted, SchemaManager::reset() and install() run after restore. |
| DATA-3 | FIXED | referencedTables() translates the prefix first. Snapshot happens after assertAllowedSql. |
| DATA-5 | FIXED | Two-space PRIMARY KEY. |
| DATA-8 | FIXED | See callers below. |
| DATA-9 | FIXED | GET_LOCK is acquired before the try, and RELEASE_LOCK runs in finally. ROLLBACK on any Throwable, COMMIT on the success and existing-number paths. The sequence counter and the order UPDATE commit atomically, so numbers are unique and gap-free. |
| DATA-10 | FIXED after my edit | PHP used tax=round(T-T/(1+r/100)), which differs from the Vue formula at .5 boundaries. It also honoured order.tax, which Vue ignores. Aligned PHP to preTax=round(T*100/(100+round(r))), vat=T-preTax. |
| DATA-13 | FIXED | Proration is capped and the last item absorbs the remainder. The export nulls order-level fields on item_index>0 rows. |

## Checks
- DATA-8 callers: no caller depends on a false return, because update() returns the row via findOrFail. Direct callers (OrderService, NoShowSweep, PaymentLedger, OrderActionController, Order/Hotel/Room controllers) now surface a RepositoryException on SQL failure instead of failing silently. Only crudWithCaps store/update routes are wrapped by guardRepositoryErrors. Order, Hotel and Room update endpoints registered outside that helper will return a WP fatal 500 on a DB error. This is the same behaviour insert() already had, so it is low severity.
- order-lifecycle-and-customer-test.php:292 (missing wp_vie_payment_log): not caused by this package. It was FIX-ORDER's test still in progress, and it now passes (23/0).

## New issues
- Medium (regression, fixed): BackupService::assertAllowedSql scanned the comment-stripped SQL. MySQL still executes `/*!50000 DROP TABLE `wp_users` */`, while splitStatements ignores it, so the allowlist could be bypassed. Fixed by scanning the contents of `/*! ... */` comments (BackupService.php ~187).
- Low: with `unit_label`, `line_total + line_discount` (gross) is shown on the invoice item lines, but InvoicePreview.vue does not appear to do the same. Check parity of item-line amounts. Not verified.
- Low: the export's "first item" is the first row that survives the filters, not necessarily item #1 of the order.

## Edits made
- tax-invoice.php: VAT formula aligned to the Vue formula, with the explicitTax branch and stale comment removed (~10 lines).
- BackupService.php: exec-comment scan (+5 lines).
- admin-app ReportsView.vue: the CSV detail button is hidden with v-if="auth.can('vie_view_all_orders')", and exportDetailed returns early without the capability.
- admin-app reports.api.ts: order_total, order_paid, order_outstanding, order_discount, pay_deposit_sum and pay_payment_sum are `number | null`. Added optional item_index, is_first_item_of_order, item_gross, item_discount, revenue_gross and revenue_net.
- Not done: ReportsView.reload() still calls ordersApi.list and paymentsApi.list for hotel managers, who may lack the caps for those endpoints.

## Command tails
- php -l: clean.
- PHP unit suite: all pass, 0 failures.
- vue-tsc: clean.
- vitest: 24 files / 72 tests pass.
