# DATA Review Report (REV-DATA)

Scope: Repository (`AbstractRepository` & non-order/quote repositories), Schema (incl. `SchemaManager` & Seeders), Backup, Media, Invoice (+ templates), Settings, `Service/*.php`, `inc/seed/**`, and REST Controllers for backup, media, invoice, settings, reports/dashboard, activity log.

### DATA-1. Database restore returns HTTP 200 success even when SQL execution fails mid-restore
- Severity: high
- Category: data
- Location: vielimousine-child/inc/src/Http/Controllers/BackupController.php:64-66, vielimousine-child/inc/src/Service/Backup/BackupService.php:180-204
- Problem: `BackupService::restore()` executes the entire dump via `mysqli_multi_query($dbh, $full)` and collects any MySQL error into `$res['errors']`, stopping execution at the first failing statement. However, `BackupController::restore()` never inspects `$res['errors']` and unconditionally returns `ResponseEnvelope::success($res)` (HTTP 200). Moreover, when `mysqli_next_result()` stops on an error, the trailing `SET FOREIGN_KEY_CHECKS=1;` statement in `$full` is never executed on `$wpdb->dbh`, leaving foreign key checks disabled for the remainder of the request and the database in a partially dropped/restored state while reporting success.
- Failure scenario: An admin restores a SQL backup where a `CREATE TABLE` or `INSERT INTO` statement fails partway through (e.g., malformed row, duplicate key, or packet limit) after `DROP TABLE IF EXISTS` has already run. The table is dropped or only partially populated, later tables in the file are skipped, and the API returns HTTP 200 `{ ok: true, data: { errors: [...] } }` so the caller treats the broken restore as successful.
- Suggested fix: In `BackupService::restore()`, always run `mysqli_query($dbh, 'SET FOREIGN_KEY_CHECKS=1')` after draining `mysqli_multi_query()`. In `BackupController::restore()`, check `!empty($res['errors'])` and return `ResponseEnvelope::error(...)` with a 422/500 status (and surface the snapshot path for recovery) instead of `ResponseEnvelope::success()`.

### DATA-2. Restoring a database backup does not reset schema version and one-shot migration options
- Severity: high
- Category: data
- Location: vielimousine-child/inc/src/Service/Backup/BackupService.php:131-205, vielimousine-child/inc/src/Schema/SchemaManager.php:44-102
- Problem: `BackupService` exports and restores only `{$wpdb->prefix}vie_*` tables (`DROP TABLE IF EXISTS` + `CREATE TABLE`), leaving `wp_options` untouched. `SchemaManager::install()` relies on `wp_options` keys (`vie_schema_versions`, `vie_drop_product_code_v1`, `vie_backfill_customer_booking_count_v1`, `vie_order_draft_columns_v1`, `vie_booking_quote_customer_id_v1`) and skips `dbDelta()` whenever the stored version matches `VERSION` and the table exists (`SchemaManager.php:61-63`), as well as skipping all four one-shot `ALTER TABLE`/backfill migrations when their option equals `'done'`. After restoring a backup created on an older schema version, `SchemaManager` assumes all tables are already migrated and never applies the newer columns, indexes, or nullability changes.
- Failure scenario: An admin restores a backup taken before `vie_order_draft_columns_v1` or `BookingQuoteSchema` v1.2.0. The restored `vie_order` table lacks `draft_payload` and has `NOT NULL` on `code`/`customer_id`, and `vie_booking_quote` lacks `customer_id`, but `wp_options` still has the current versions and `'done'` flags. Subsequent requests fail to run `dbDelta()` or the `ALTER TABLE` migrations, breaking draft orders and quote creation.
- Suggested fix: At the end of `BackupService::restore()`, delete `vie_schema_versions`, `vie_drop_product_code_v1`, `vie_backfill_customer_booking_count_v1`, `vie_order_draft_columns_v1`, and `vie_booking_quote_customer_id_v1` options, reset `SchemaManager` state, and invoke `SchemaManager::install()` so restored tables are immediately upgraded to the current schema.

### DATA-3. Auto-snapshot before cross-prefix restore exports an empty backup file before dropping local tables
- Severity: high
- Category: data
- Location: vielimousine-child/inc/src/Http/Controllers/BackupController.php:51-57, vielimousine-child/inc/src/Service/Backup/BackupService.php:137-141
- Problem: `BackupService::restore()` supports cross-site backups by translating `<source_prefix>vie_*` table names to the local `$wpdb->prefix . 'vie_'` via `translateViePrefix()`. However, `BackupController::restore()` extracts `$refTables` from the raw `$sql` *before* prefix translation and filters them with `BackupService::isAllowed()` (which requires the local `$wpdb->prefix . 'vie_'`). Additionally, the regex in `BackupController.php:52` only matches `DROP TABLE IF EXISTS`, `CREATE TABLE`, and `INSERT INTO` (missing `CREATE TABLE IF NOT EXISTS`, `INSERT IGNORE INTO`, and `TRUNCATE TABLE`). When restoring a backup from a site with a different WordPress table prefix, `$refTables` evaluates to `[]`, `BackupService::export([])` writes a header-only SQL file with zero tables (which returns a non-false byte count from `file_put_contents`), and `BackupService::restore()` then translates the prefix and drops/overwrites all local `vie_*` tables with no usable snapshot.
- Failure scenario: An admin restores a backup from staging (`wpte_vie_order`, `wpte_vie_hotel`, etc.) onto production (`wp_vie_*`). `BackupController` filters `['wpte_vie_order', ...]` against `wp_vie_`, gets `[]`, writes a 110-byte empty snapshot file, and proceeds to drop and replace all `wp_vie_*` tables. If the restore needs to be rolled back, the auto-snapshot contains no data.
- Suggested fix: Either snapshot all existing local tables via `array_column(BackupService::listTables(), 'name')` before restoring, or run prefix translation / table extraction via a shared `BackupService` helper before calling `BackupService::export()`.

### DATA-4. Restore SQL allowlist can be bypassed via unquoted non-vie tables in `INSERT ... SELECT` or `CREATE TABLE ... SELECT`
- Severity: high
- Category: security
- Location: vielimousine-child/inc/src/Service/Backup/BackupService.php:147-179,242-265
- Problem: `BackupService::restore()` validates table names in three ways: (a) the table immediately following the leading verb of each statement (`$verbRe`), (b) `RENAME TABLE ... TO ...`, and (c) backtick-quoted identifiers starting with `$wpPrefix` (`preg_match_all('/`(' . preg_quote($wpPrefix, '/') . '[A-Za-z0-9_]+)`/i', $sql, $m3)`). Meanwhile, `assertStatementsAllowed()` only checks that each statement starts with `SET NAMES`, `SET FOREIGN_KEY_CHECKS`, `DROP TABLE IF EXISTS`, `CREATE TABLE`, `INSERT [IGNORE] INTO`, or `TRUNCATE`. If an `INSERT INTO` or `CREATE TABLE` statement includes a `SELECT ... FROM` referencing a non-`vie_*` table without backticks (e.g. `wp_users` or `wp_options`), step (a) only sees the target `wp_vie_*` table, step (c) ignores the unquoted `wp_users` identifier, and `assertStatementsAllowed()` permits the statement. Conversely, because step (c) scans raw `$sql` without stripping string literals, any valid backup whose row data contains `` `wp_posts` `` or `` `wp_options` `` inside a string literal is falsely rejected.
- Failure scenario: A crafted restore payload containing `INSERT INTO wp_vie_activity_log (entity_type, action, after_json) SELECT 'leak', user_login, user_pass FROM wp_users;` passes all allowlist checks and copies WordPress user password hashes or options into a `vie_*` table readable via the admin API/export.
- Suggested fix: Reject any `SELECT` keyword outside string literals in `assertStatementsAllowed()` (requiring `INSERT [IGNORE] INTO <table_name> (<cols>) VALUES ...`), and run identifier scanning on tokenized statements with string literals stripped rather than assuming non-`vie_*` tables are always backtick-quoted.

### DATA-5. `SepayWebhookEventSchema` single-space `PRIMARY KEY (id)` breaks `dbDelta` upgrades and halts `SchemaManager::install()`
- Severity: high
- Category: data
- Location: vielimousine-child/inc/src/Schema/SepayWebhookEventSchema.php:25, vielimousine-child/inc/src/Schema/SchemaManager.php:74-96
- Problem: Every schema class except `SepayWebhookEventSchema` formats its primary key definition as `PRIMARY KEY  (id)` with two spaces, as required by WordPress's `dbDelta()` parser (`wp-admin/includes/upgrade.php` constructs `"PRIMARY KEY  (" . ... . ")"` when diffing existing indexes). `SepayWebhookEventSchema.php:25` uses a single space (`PRIMARY KEY (id)`). When `wp_vie_sepay_webhook_event` already exists in the database and `dbDelta()` runs (e.g., on upgrade to version `1.1.0` or when `vie_schema_versions` is refreshed), `dbDelta()` fails to match the existing primary key and executes `ALTER TABLE ... ADD PRIMARY KEY (id)`. MySQL rejects this with `Multiple primary key defined`, setting `$wpdb->last_error`. `SchemaManager::install()` treats non-empty `$wpdb->last_error` as a fatal install failure (`SchemaManager.php:75-84`), unsets `$stored['vie_sepay_webhook_event']`, sets `$failed = true`, and returns early at line 94—preventing all subsequent one-shot migrations (`dropProductCode`, `backfillCustomerBookingCount`, `migrateOrderDraftColumns`, `migrateBookingQuoteCustomerId`) from running and retrying the failing `dbDelta()` on every request.
- Failure scenario: An existing installation that already has `wp_vie_sepay_webhook_event` updates to the current code where `SepayWebhookEventSchema::VERSION` is `'1.1.0'`. On every page load, `dbDelta()` fails with `Multiple primary key defined`, logs an error, and aborts `SchemaManager::install()` before running the order/quote column migrations.
- Suggested fix: Change line 25 of `SepayWebhookEventSchema.php` to `PRIMARY KEY  (id),` (two spaces) to satisfy `dbDelta()`.

### DATA-6. `CustomerRepository` configures `has_vat` as a boolean `= 1` / `= 0` comparison on `VARCHAR` column `vat_tax_code`
- Severity: medium
- Category: logic
- Location: vielimousine-child/inc/src/Repository/CustomerRepository.php:48, vielimousine-child/inc/src/Repository/AbstractRepository.php:201-207
- Problem: `CustomerRepository::filterConfig()` maps `'has_vat' => ['type' => 'bool', 'column' => 'vat_tax_code']`. In `AbstractRepository::applyFilters()`, `'type' => 'bool'` emits `WHERE vat_tax_code = 1` (for `true`) or `WHERE vat_tax_code = 0` (for `false`). Because `vat_tax_code` is a nullable `VARCHAR(50)` storing 10- to 13-digit Vietnamese tax codes (e.g., `'0312345678'`), MySQL casts `vat_tax_code` to a number when comparing against `1` or `0`. Almost no valid tax code numerically equals `1`, and `NULL = 0` evaluates to `UNKNOWN` (excluding all customers with `vat_tax_code IS NULL` when filtering `has_vat=false`).
- Failure scenario: Staff filters the Customers list in admin with `has_vat=true` to find customers who provided VAT details; the query runs `WHERE vat_tax_code = 1` and returns 0 customers even when dozens have valid tax codes. Filtering with `has_vat=false` runs `WHERE vat_tax_code = 0` and excludes every customer whose `vat_tax_code` is `NULL`.
- Suggested fix: Support a `'not_empty'` filter type in `AbstractRepository::applyFilters()` (or override `applyFilters()` in `CustomerRepository`) that checks `(vat_tax_code IS NOT NULL AND vat_tax_code != '')` for `true` and `(vat_tax_code IS NULL OR vat_tax_code = '')` for `false`.

### DATA-7. `AbstractRepository::applyFilters()` only activates `?q=` search if `filterConfig()` includes a `'search'` entry, breaking search on four repositories
- Severity: medium
- Category: logic
- Location: vielimousine-child/inc/src/Repository/AbstractRepository.php:178-186, vielimousine-child/inc/src/Repository/ActivityLogRepository.php:33-58, vielimousine-child/inc/src/Repository/CouponUsageRepository.php:30-51, vielimousine-child/inc/src/Repository/PaymentLogRepository.php:47-72, vielimousine-child/inc/src/Repository/QuoteInquiryRepository.php:39-64
- Problem: `AbstractRepository::applyFilters()` only checks `$params['q']` and `searchableColumns()` inside the `foreach ($this->filterConfig() as $key => $def)` loop when `$def['type'] === 'search'`. `ActivityLogRepository` (`['entity_type', 'action']`), `CouponUsageRepository` (`['user_email']`), `PaymentLogRepository` (`['transaction_id']`), and `QuoteInquiryRepository` (`['customer_name', 'customer_phone', 'customer_email']`) all define non-empty `searchableColumns()` but omit `'q' => ['type' => 'search']` from `filterConfig()`, so keyword searches (`?q=...`) on those four repositories are silently ignored and return unfiltered results. Additionally, `AbstractRepository.php:181` builds `$pattern = '%' . $params['q'] . '%'` without calling `$wpdb->esc_like((string) $params['q'])`, allowing literal `%` and `_` in user search terms to act as SQL wildcards.
- Failure scenario: An admin searches quote inquiries by customer phone/name (`GET /vie/v1/quote-inquiries?q=0901234567`) or searches payment logs by transaction ID (`GET /vie/v1/payment-logs?q=TXN123`). `applyFilters()` never executes the search branch and returns all records regardless of `q`.
- Suggested fix: Handle `$params['q']` directly in `AbstractRepository::applyFilters()` whenever `$this->searchableColumns() !== []` (independent of `filterConfig()`), and escape the search term with `'$wpdb->esc_like((string) $params['q'])'` before wrapping in `%...%`.

### DATA-8. `AbstractRepository::update()` ignores `$wpdb->update()` failures and returns stale data as if the update succeeded
- Severity: medium
- Category: data
- Location: vielimousine-child/inc/src/Repository/AbstractRepository.php:123-139
- Problem: Unlike `AbstractRepository::create()` which checks `$wpdb->insert_id === 0` and throws `RepositoryException`, `AbstractRepository::update()` calls `$wpdb->update($this->table(), $update, ['id' => $id])` at line 136 without checking if the return value is `false`. If MySQL rejects the `UPDATE` (for example, a unique key constraint violation on `vie_customer.phone`, `vie_coupon.code`, `vie_room_price.(room_id, date)`, or data truncation), `update()` silently swallows the database error and returns the unmodified row via `$this->findOrFail($id)`.
- Failure scenario: An admin updates a customer's phone number to a phone number that already belongs to another customer (`UNIQUE KEY uniq_phone`). `$wpdb->update()` fails and returns `false`, but `AbstractRepository::update()` returns the customer's old record with HTTP 200 OK instead of raising an error.
- Suggested fix: Check `$result = $wpdb->update(...)` and throw `new RepositoryException("Update failed: {$wpdb->last_error}")` when `$result === false`.

### DATA-9. `InvoiceService::getOrAssignNumber()` holds `LOCK TABLES vie_order WRITE` while updating `wp_options`, causing MySQL Error 1100 and duplicate invoice numbers
- Severity: high
- Category: data
- Location: vielimousine-child/inc/src/Service/Invoice/InvoiceService.php:45-69, vielimousine-child/inc/src/Service/Settings/InvoiceSettings.php:119-150
- Problem: `InvoiceService::getOrAssignNumber()` executes `$wpdb->query("LOCK TABLES {$table} WRITE")` (locking only `{$wpdb->prefix}vie_order`) and then calls `$this->settings->allocateNumber()` inside the lock. `allocateNumber()` reads and writes `wp_options` via `get_option('vie_invoice_settings')` and `update_option('vie_invoice_settings', ...)`. In MySQL/MariaDB, once a session holds a `LOCK TABLES` lock, any query touching a table not included in the `LOCK TABLES` statement fails with `Error 1100: Table 'wp_options' was not locked with LOCK TABLES`. Consequently, `update_option()` inside `allocateNumber()` fails and returns `false` (which `allocateNumber()` does not check), so `next_seq` is never persisted in `wp_options`, while the `UPDATE {$table} SET invoice_number = %s` on the locked `vie_order` table succeeds. Furthermore, `getOrAssignNumber()` allocates invoice numbers even for `draft` or `cancelled` orders on a `GET` request.
- Failure scenario: Staff previews or downloads an invoice for Order #101. `LOCK TABLES wp_vie_order WRITE` is acquired, `allocateNumber()` formats `HD-2026-00001` and calls `update_option()`, which MySQL rejects because `wp_options` is not locked. Order #101 is saved with `HD-2026-00001`, but `next_seq` remains `1`. When staff later generates an invoice for Order #102, it is also assigned `HD-2026-00001`, producing duplicate invoice numbers across orders.
- Suggested fix: Replace `LOCK TABLES {$table} WRITE` with a MySQL advisory lock (`SELECT GET_LOCK('vie_invoice_alloc', 5)` / `RELEASE_LOCK('vie_invoice_alloc')`) or lock both `{$table} WRITE, {$wpdb->options} WRITE`, check the return value of `update_option()`, and refuse to allocate new invoice numbers for `draft` or `cancelled` orders.

### DATA-10. Tax invoice template (`tax-invoice.php`) miscalculates reverse VAT and double-subtracts order discount in the totals table
- Severity: high
- Category: logic
- Location: vielimousine-child/inc/templates/invoice/tax-invoice.php:20-32,177-184
- Problem: `tax-invoice.php` states that `$order['total']` is already VAT-inclusive (`Trên total đã bao gồm VAT → tách ngược`), where `$order['total'] = $order['subtotal'] - $order['discount']` when `$order['tax'] == 0`. However:
  1. At lines 28-29, instead of reverse-extracting VAT from the VAT-inclusive total (`round($total * $vatRate / (100 + $vatRate))`), it multiplies `$base * $vatRate / 100`, overstating VAT and understating the pre-tax amount (`$preTax * (1 + $vatRate/100) != $total`).
  2. At line 31, `$preTax = max(0, $total - $taxInTotal)` is derived from `$total`, which is *already* net of `$discount`. Then the totals table (lines 178-183) displays `Cộng tiền hàng: $preTax`, followed by `Giảm giá: −$discount`, `Thuế GTGT: $taxInTotal`, and `TỔNG CỘNG THANH TOÁN: $total`. Because `$preTax` already had `$discount` deducted, the displayed rows do not sum to `$total` (`$preTax - $discount + $taxInTotal = $total - $discount`).
  3. Line 167 hardcodes `ĐVT` (unit) as `Đêm` even though `$qty` (`$it['quantity']`) is the room count (`phòng`) and `$unitPrice` (`$lineTotal / $qty`) is the multi-night total per room.
- Failure scenario: An order has `subtotal = 2,000,000`, `discount = 200,000`, `total = 1,800,000`, `tax = 0`, and `vat_rate = 10%`. The printed VAT invoice shows: Cộng tiền hàng `1.620.000 ₫`, Giảm giá `−200.000 ₫`, Thuế GTGT (10%) `180.000 ₫`, TỔNG CỘNG `1.800.000 ₫` (even though `1,620,000 - 200,000 + 180,000 = 1,600,000`, and 10% of `1,620,000` is `162,000`, not `180,000`).
- Suggested fix: Reverse-extract VAT from the VAT-inclusive net total as `$taxInTotal = (int) round($total - ($total / (1 + $vatRate / 100)))`. Either show `Cộng tiền hàng` before discount (`$subtotal - $taxInTotal`) so `Cộng tiền hàng - Giảm giá + Thuế GTGT = TỔNG CỘNG`, or show `preTax = $total - $taxInTotal` after discount without subtracting `$discount` a second time, and use `$it['unit_label']` instead of hardcoding `Đêm`.

### DATA-11. `ReportsController` lacks user ownership scoping, exposing all orders and customer PII to users without `vie_view_all_orders`
- Severity: high
- Category: security
- Location: vielimousine-child/inc/src/Http/Controllers/ReportsController.php:16-116,123-342, vielimousine-child/inc/src/Repository/OrderRepository.php:181-213
- Problem: `OrderRepository::applyUserScope()` enforces that users without `vie_view_all_orders` (such as `vie_sales` users who only hold `vie_view_own_orders`) can only query orders where `sales_user_id = get_current_user_id()`. `ReportsController::byHotel()` and `ReportsController::ordersDetailedExport()` query `{$wpdb->prefix}vie_order` directly via `$wpdb` and never check `current_user_can('vie_view_all_orders')` or constrain `sales_user_id` to the current user.
- Failure scenario: A `vie_sales` user without `vie_view_all_orders` calls `GET /vie/v1/reports/orders-detailed?date_from=2026-01-01&date_to=2026-12-31` (or `/reports/by-hotel`) and downloads the complete customer names, phone numbers, internal notes, and revenue figures for all orders across all sales staff.
- Suggested fix: In both `ReportsController::byHotel()` and `ReportsController::ordersDetailedExport()`, check `current_user_can('vie_view_all_orders')`; if false, require `current_user_can('vie_view_own_orders')` and force filtering to the current user ID ( otherwise return 403).

### DATA-12. `ReportsController` filter parsing mishandles comma-separated strings, empty strings, zero values, and `created_by` fallback
- Severity: medium
- Category: logic
- Location: vielimousine-child/inc/src/Http/Controllers/ReportsController.php:57-78,165-186,208,236
- Problem: Both `byHotel()` and `ordersDetailedExport()` parse `sources`, `sales_user_ids`, and `hotel_ids` using `array_slice((array) $request->get_param(...), 0, self::MAX_FILTER_LEN)`:
  1. In PHP, casting an empty string `''` to `(array)` produces `['']` (a non-empty 1-element array, unlike `(array) null` which is `[]`). Passing `?sources=` or `?hotel_ids=` or `?sales_user_ids=0` executes `o.source IN ('')`, `i.hotel_id IN (0)`, or `o.sales_user_id IN (0)`, returning 0 results instead of treating the filter as unset.
  2. Passing comma-separated query parameters (e.g., `?sources=website,admin` or `?hotel_ids=1,2`, the standard format supported by `AbstractRepository` `'in'` filters) is not split on commas: `sources` queries literal `'website,admin'`, and `(int) '1,2'` truncates to `1`, silently dropping `2`.
  3. While `ordersDetailedExport()` selects `COALESCE(o.sales_user_id, o.created_by) AS sales_user_id` (lines 208, 236), the `WHERE` filter at lines 70 and 179 checks `o.sales_user_id IN (...)`, excluding orders created by that user where `o.sales_user_id IS NULL` and `o.created_by` holds their user ID.
- Failure scenario: A client calls `GET /vie/v1/reports/by-hotel?date_from=2026-01-01&date_to=2026-12-31&hotel_ids=1,2` or passes an empty `sources=` parameter; hotel `#2` is silently dropped or the report returns zero rows.
- Suggested fix: Normalize each filter parameter by splitting string values on commas, trimming, and filtering out empty strings (for `sources`) or values `<= 0` after `intval` (for `sales_user_ids` and `hotel_ids`), and filter sales users with `COALESCE(o.sales_user_id, o.created_by) IN (...)`.

### DATA-13. Report aggregations overstate hotel revenue when order-level coupons are used and repeat order-level totals on every item row in CSV export
- Severity: medium
- Category: logic
- Location: vielimousine-child/inc/src/Http/Controllers/ReportsController.php:61-95,203-205,298-301,328-329
- Problem: In `ReportsController`:
  1. `byHotel()` computes `SUM(i.line_total) AS revenue` and `SUM(i.profit_total) AS profit` without accounting for order-level coupon discounts (`o.discount`), which are stored on `vie_order.discount` while `vie_order_item.line_discount` remains `0`. It also filters by `o.checkin` (`byHotel` line 61) whereas `ordersDetailedExport` filters by `o.created_at` (line 169) for the same `date_from`/`date_to` parameters.
  2. `ordersDetailedExport()` outputs one row per `vie_order_item`, but populates order-level fields (`order_total`, `order_paid`, `order_outstanding`, `order_discount`, `pay_deposit_sum`, `pay_payment_sum`) on every item row of the same order. Summing those columns in the exported CSV inflates order totals and payment amounts by the number of items in each multi-item order.
- Failure scenario: An order with 2 room items (`line_total = 1,500,000` each) and a `300,000` coupon has `order_total = 2,700,000` and `order_paid = 2,700,000`. `byHotel()` reports `3,000,000` revenue instead of `2,700,000`, and `ordersDetailedExport()` emits two rows each showing `order_total = 2,700,000` and `order_paid = 2,700,000` (summing to `5,400,000` in Excel).
- Suggested fix: Prorate order-level `o.discount` across items (or report gross vs net revenue explicitly) in `byHotel()`, and in `ordersDetailedExport()` either zero out order-level totals on secondary item rows (`item_index > 0`) or prorate/clearly separate item-level vs order-level columns.

### DATA-14. `MediaService` ignores image re-encode failures, skips GIF validation, and fails on empty-string `gallery` JSON in `isUsed()`
- Severity: medium
- Category: security
- Location: vielimousine-child/inc/src/Service/Media/MediaService.php:58-63,86-97,119-146, vielimousine-child/inc/src/Http/Controllers/MediaController.php:85-91
- Problem: Several validation and error-handling gaps exist in `MediaService`:
  1. At lines 58-63, `wp_get_image_editor($upload['file'])` is used to strip EXIF/embedded payloads and re-encode uploads, but if `wp_get_image_editor()` or `$editor->save()` returns a `WP_Error` (e.g., a polyglot file with valid magic bytes but invalid/malicious body), the error is ignored and the un-sanitized file remains in `uploads/`. `image/gif` is excluded from image-editor verification altogether.
  2. In `isUsed()` (lines 131, 134), `JSON_CONTAINS(COALESCE(gallery,'[]'), %s)` only replaces `NULL` with `'[]'`. If `gallery` is an empty string `''` or contains stringified attachment IDs (`["12"]`), MySQL's `JSON_CONTAINS` either errors with `Invalid JSON text in argument 1` (for `''`) or fails to match integer `%d` against string elements.
  3. In `MediaController::destroy()` (lines 87-91), every exception from `MediaService::delete()` is mapped to HTTP 409 `code: 'in_use'`, even when `wp_delete_attachment()` failed due to filesystem/DB error rather than the attachment being in use.
- Failure scenario: Uploading a file starting with `\xFF\xD8\xFF` (JPEG magic bytes) followed by non-image payload passes `finfo_file()`, `wp_get_image_editor()` returns `WP_Error`, the error is ignored, and the raw file is kept on disk and registered as a media attachment.
- Suggested fix: In `MediaService::upload()`, verify image dimensions with `wp_getimagesize($upload['file'])` and delete the uploaded file + throw `RuntimeException` if `wp_get_image_editor()` or `$editor->save()` fails for JPEG/PNG/WebP. In `isUsed()`, use `COALESCE(NULLIF(gallery, ''), '[]')`. In `MediaController::destroy()`, distinguish in-use conflicts (409) from deletion failures (500).

### DATA-15. `EmailSettings::fromHeader()` does not quote `from_name` and settings updates silently drop invalid emails
- Severity: low
- Category: validation
- Location: vielimousine-child/inc/src/Service/Settings/EmailSettings.php:77-86,141-147, vielimousine-child/inc/src/Service/Settings/InvoiceSettings.php:90-93
- Problem: `EmailSettings::fromHeader()` formats the `From` header via `sprintf('%s <%s>', $name, $email)` without quoting `$name` or stripping characters like commas or angle brackets. In `wp_mail()` (PHPMailer), an unquoted display name containing a comma (e.g., a site title like `"Vielimousine - Khách sạn, Xe Limousine"`) is split on `,` as a list of multiple addresses, causing `From` header parsing to fail. Additionally, `EmailSettings::update()` (lines 78-85) and `InvoiceSettings::update()` (lines 90-93) pass user-supplied email addresses through `sanitize_email()` and silently discard invalid addresses (leaving the old value or setting `''`) while returning HTTP 200 OK instead of a 422 validation error.
- Failure scenario: An admin sets `from_name` to `"Vielimousine, Vũng Tàu"` or enters a typo in `from_email` (`booking@vielimousine`); `updateEmail` returns 200 OK without warning, and outgoing emails fail to send or use stale sender details.
- Suggested fix: Quote and escape the display name in `fromHeader()` (`sprintf('"%s" <%s>', addcslashes($name, '"\\'), $email)`), and return a validation error (`WP_Error` -> 422) when a non-empty `from_email`, `reply_to`, or `company_email` fails `is_email()`.

### DATA-16. Hotel names in invoice PDF and JSON preview are not HTML-entity-decoded before escaping
- Severity: low
- Category: ui
- Location: vielimousine-child/inc/src/Service/Invoice/InvoiceService.php:126-148, vielimousine-child/inc/src/Http/Controllers/InvoiceController.php:60-84
- Problem: As noted in `HotelRepository::castRow()` (`HotelRepository.php:43-54`), hotel names synced from WordPress `post_title` can contain stored HTML entities such as `&amp;` (e.g., `"The Cap Hotel &amp; Spa Vung Tau"`). Both `InvoiceService::fetchHotelMap()` and `InvoiceController::data()` query `{$wpdb->prefix}vie_hotel` directly via `$wpdb->get_results()` instead of `HotelRepository`, skipping `html_entity_decode()`. When the invoice templates or Vue preview escape `hotel_name`, `&amp;` is double-encoded and rendered literally as `&amp;` on printed receipts and tax invoices.
- Failure scenario: Printing an invoice for a booking at `"The Cap Hotel & Spa"` (stored as `"The Cap Hotel &amp; Spa"` from WP `post_title`) displays `"The Cap Hotel &amp; Spa"` on the PDF and print preview.
- Suggested fix: Apply `html_entity_decode((string) ($r['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')` when building `$hotelMap` in `InvoiceService::fetchHotelMap()` and `InvoiceController::data()` (or share a helper method on `HotelRepository`).

## Summary

| Severity | Count |
| --- | --- |
| High | 7 |
| Medium | 7 |
| Low | 2 |
| **Total** | **16** |




