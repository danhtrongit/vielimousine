# DATA verified report (VERIFY of DATA.md)

Notes: roles checked in `Service/Auth/RoleInstaller.php`. `vie_sales` has only create/view-own/cancel orders, price check, print, own quotes (NO `vie_view_reports`). `vie_hotel_manager` has `vie_manage_inventory`, `vie_manage_media`, `vie_view_reports`. `vie_manage_backup` is administrator only. WordPress core is not in the repo, so dbDelta behaviour (DATA-5) is judged from dbDelta's source as known (index-definition regex normalised with `\s+`).

### DATA-1. Database restore returns HTTP 200 even when SQL fails mid-restore
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/inc/src/Http/Controllers/BackupController.php:64-66; Service/Backup/BackupService.php:180-204
- Evidence: Controller indeed returns `success($res)` regardless of `$res['errors']`, and `SET FOREIGN_KEY_CHECKS=1` is skipped after a mid-stream failure. But the endpoint is administrator-only, the admin UI reads `resp.data.errors` (admin-app/src/views/backup/BackupView.vue:84) so the failure is surfaced to the user, and FK-checks state is session-scoped (the request ends right after). Remaining defect is the wrong HTTP/envelope contract.
- Fix recipe: In `BackupController::restore()`, after `BackupService::restore()`, if `!empty($res['errors'])` return `ResponseEnvelope::error([...code 'restore_failed', message joined errors...], 500)` and include `snapshot_file` in the error payload/message so the UI can offer recovery. In `BackupService::restore()` after the drain loop (and on error) run `mysqli_query($dbh,'SET FOREIGN_KEY_CHECKS=1')`, after consuming remaining results. Update `BackupView.vue` to handle the error envelope. Test: restore a dump whose 2nd INSERT violates a unique key; assert non-2xx, errors present, FK checks = 1 afterwards (`SELECT @@foreign_key_checks`).
- Fix area: backend-php

### DATA-2. Restore does not reset schema version / one-shot migration options
- Verdict: ADJUSTED  · Final severity: medium
- Location: vielimousine-child/inc/src/Service/Backup/BackupService.php:131-205; Schema/SchemaManager.php:44-102 (skip logic at 61-63; one-shot migrations at ~100-103)
- Evidence: Restore does DROP+CREATE from the dump's (old) DDL but leaves `vie_schema_versions` and the `*_v1 = 'done'` options in wp_options; `SchemaManager::install()` then skips dbDelta (version matches, tables exist) and skips the ALTER migrations. Needs a backup older than the current schema (e.g. pre `draft_payload`, pre booking-quote `customer_id`), so medium rather than high.
- Fix recipe: At the end of `BackupService::restore()` (even on partial errors): `delete_option('vie_schema_versions')`, `vie_drop_product_code_v1`, `vie_backfill_customer_booking_count_v1`, `vie_order_draft_columns_v1`, `vie_booking_quote_customer_id_v1`; reset `SchemaManager::$ran` (add a `SchemaManager::reset()` static) and call `SchemaManager::install()`; return `schema_upgraded: true` in the result. Test: restore a dump with a `vie_order` table lacking `draft_payload`; afterwards assert the column exists and `vie_schema_versions` is current.
- Fix area: backend-php

### DATA-3. Auto-snapshot before cross-prefix restore is empty
- Verdict: ADJUSTED  · Final severity: medium
- Location: vielimousine-child/inc/src/Http/Controllers/BackupController.php:51-57; Service/Backup/BackupService.php:137-141 (translateViePrefix), 20-21 (isAllowed)
- Evidence: `$refTables` is extracted from the raw SQL and filtered with `isAllowed()` (local prefix `wp_vie_`) before `translateViePrefix()` runs, so a dump with `wpte_vie_*` yields `[]`; `export([])` returns a header-only file, which `file_put_contents` reports as success, and the restore then drops the local tables. Real, but only breaks the safety net in the cross-prefix case (restore itself works), hence medium.
- Fix recipe: Make `translateViePrefix` public (or add `BackupService::referencedTables(string $sql): array` that translates first, then extracts DROP/CREATE/INSERT/TRUNCATE targets incl. `IF NOT EXISTS`/`IGNORE`). Use it in the controller; additionally, if the resulting list is empty abort with 422 instead of writing an empty snapshot (or snapshot all `listTables()`). Test: with local prefix `wp_`, post a dump using `wpte_vie_order`; assert the snapshot file contains `DROP TABLE IF EXISTS \`wp_vie_order\``.
- Fix area: backend-php

### DATA-4. Restore allowlist bypass via unquoted non-vie tables in INSERT...SELECT / CREATE TABLE...SELECT
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/inc/src/Service/Backup/BackupService.php:147-179, 242-265
- Evidence: Logic gap is real: only the first table after the verb is checked, check (c) needs backticks, `assertStatementsAllowed` only checks the leading verb, so `INSERT INTO wp_vie_x ... SELECT ... FROM wp_users` passes (and a backticked name inside a string literal is falsely rejected). But the route requires `vie_manage_backup` (administrator only, RestRouter.php:246-248); an administrator already has full DB/user access in WordPress, so there is no privilege gain. Defence-in-depth only.
- Fix recipe: In `assertStatementsAllowed()` strip string literals/comments (reuse the tokenizer in `splitStatements`) and reject any statement containing `\bSELECT\b`, `\bINTO\s+(OUTFILE|DUMPFILE)\b`, or `CREATE TABLE ... (AS|LIKE|SELECT)`; run check (c) on the literal-stripped text. Test: INSERT...SELECT FROM wp_users rejected; valid dump with `` `wp_posts` `` inside a string literal accepted.
- Fix area: backend-php

### DATA-5. SepayWebhookEventSchema single-space `PRIMARY KEY (id)` breaks dbDelta
- Verdict: REJECTED  · Final severity: low
- Location: vielimousine-child/inc/src/Schema/SepayWebhookEventSchema.php:25
- Evidence: Line 25 is the only single-space `PRIMARY KEY (id)`; all 18 other schema definitions use two spaces. However, modern `dbDelta()` (WP 4.x+, wp-admin/includes/upgrade.php) parses index lines with a whitespace-tolerant regex (`\s+`/`\s*`), normalises them to `PRIMARY KEY  (id)` before diffing against `SHOW INDEX`, so the single-space form matches the existing key and no `ADD PRIMARY KEY` is issued. The "exactly two spaces" rule is old Codex folklore for pre-4.x parsing. The reviewer's failure chain (Multiple primary key defined on every request) is therefore not expected; the WP core file is not in the repo so this rests on known dbDelta source, not an in-repo run. Optional hygiene: change to two spaces for consistency (zero risk), but no bug fix is needed.
- Fix recipe: none required (optional cosmetic: `PRIMARY KEY  (id),`; verify with `dbDelta` on a staging DB that `$wpdb->last_error` stays empty on a second run).
- Fix area: backend-php

### DATA-6. CustomerRepository `has_vat` compares VARCHAR `vat_tax_code` with 1/0
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/inc/src/Repository/CustomerRepository.php:48; Repository/AbstractRepository.php:201-207
- Evidence: Bug is real (`vat_tax_code = 1` / `= 0` on a VARCHAR; NULLs excluded). But no consumer: `has_vat` appears nowhere in admin-app/public-app, only in the repository config, so currently unreachable from the UI.
- Fix recipe: Add filter type `not_empty` in `AbstractRepository::applyFilters()` (true: `col IS NOT NULL AND col <> ''`; false: `col IS NULL OR col = ''`) via QueryBuilder raw where, and switch `has_vat` to it. Test: customers with NULL, '', and '0312345678' tax codes under both values.
- Fix area: backend-php

### DATA-7. `?q=` search silently ignored on four repositories
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/inc/src/Repository/AbstractRepository.php:178-186; ActivityLogRepository.php:48-58; CouponUsageRepository.php:45-51; PaymentLogRepository.php:62-72; QuoteInquiryRepository.php:54-64
- Evidence: Confirmed: none of the four `filterConfig()` arrays has a `'type' => 'search'` entry, so `searchableColumns()` is dead there; also `$pattern` is not passed through `esc_like` (QueryBuilder::whereOrLike takes the raw pattern, Support/QueryBuilder.php:52). Severity low: the admin UI does not send `q` to these endpoints (activityLog.api/ActivityLogView have no search param; quote-inquiries has no admin list route visible in RestRouter), so impact is API-only.
- Fix recipe: In `applyFilters()`, handle `$params['q']` outside the config loop whenever `searchableColumns() !== []`, with `'%' . $wpdb->esc_like((string)$params['q']) . '%'`; remove the per-config `search` special-case duplication. Test: payment logs `?q=TXN123` returns only matching rows; `q=%` matches only literal `%`.
- Fix area: backend-php

### DATA-8. `AbstractRepository::update()` ignores `$wpdb->update()` failure
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/inc/src/Repository/AbstractRepository.php:136
- Evidence: `create()` throws on failure (line 117-119) but `update()` discards the return value and returns `findOrFail()` (stale row); unique keys exist on `vie_customer.phone` (CustomerSchema.php:29), `vie_coupon.code` (CouponSchema.php:37), room/ticket/surcharge price keys, so duplicate updates would answer 200 with the old data. No controller/service pre-checks uniqueness (no `findByPhone`/`exists` in Http/Service).
- Fix recipe: `$r = $wpdb->update(...); if ($r === false) throw new RepositoryException("Update failed: {$wpdb->last_error}");` and map duplicate-key errors (`Duplicate entry`) in the controllers' exception handler to a 422/409 validation envelope (e.g. field phone/code). Test: update customer phone to an existing phone -> 409/422 and DB unchanged.
- Fix area: backend-php

### DATA-9. InvoiceService::getOrAssignNumber holds `LOCK TABLES vie_order WRITE` while touching wp_options
- Verdict: CONFIRMED  · Final severity: high
- Location: vielimousine-child/inc/src/Service/Invoice/InvoiceService.php:45-69; Service/Settings/InvoiceSettings.php:119-150
- Evidence: Under `LOCK TABLES {vie_order} WRITE`, `allocateNumber()` calls `get_option`/`update_option('vie_invoice_settings')` (autoload false, so a DB query on `wp_options`), which MySQL rejects with error 1100; `update_option` return is unchecked, so `next_seq` is never persisted and the same number is re-issued for different orders. Duplicate legal invoice numbers = high.
- Fix recipe: Replace table lock with `SELECT GET_LOCK('vie_invoice_alloc', 5)` / `RELEASE_LOCK` (fail with 503 if not acquired), re-check number inside, then allocate. In `allocateNumber()` check `update_option()` result and throw on failure. Optionally refuse numbering for `draft`/`cancelled` orders in `getOrAssignNumber()`. Test: integration test that two orders get HD-...-00001 and -00002 and `next_seq` becomes 3; concurrent requests produce unique numbers.
- Fix area: backend-php

### DATA-10. Tax invoice template miscalculates reverse VAT and shows totals that do not add up
- Verdict: CONFIRMED  · Final severity: high
- Location: vielimousine-child/inc/templates/invoice/tax-invoice.php:20-32, 177-184 (and 167 for unit)
- Evidence: With `total` already net of discount and VAT-inclusive, code computes `$taxInTotal = ($subtotal-$discount) * rate/100` (forward VAT on an inclusive amount, e.g. 180,000 instead of 163,636), then `$preTax = $total - $taxInTotal` (already after discount) and still prints a separate "Giảm giá" row, so rows cannot sum to TỔNG CỘNG. Wrong figures on an official VAT invoice. Hardcoded `Đêm` unit at line 167 is a lesser point (`i.unit_label` exists in the export query).
- Fix recipe: `$taxInTotal = $order['tax'] ?: (int) round($total - $total / (1 + $vatRate/100))`. Show rows as: Cộng tiền hàng (trước thuế, trước giảm) = `$subtotal - taxOnSubtotal` consistently, Giảm giá, Thuế GTGT, Tổng, so that pre-tax - discount + VAT = total; or drop the discount row and fold it into the line. Use `$it['unit_label']` with fallback `Đêm`. Confirm with the business whether prices are VAT-inclusive. Test: subtotal 2,000,000, discount 200,000, vat 10% -> pre-tax 1,636,364, VAT 163,636, total 1,800,000.
- Fix area: backend-php

### DATA-11. ReportsController lacks ownership scoping, exposing all orders to users without `vie_view_all_orders`
- Verdict: DUPLICATE (of AUTH-8)  · Final severity: high (as tracked under AUTH-8)
- Location: vielimousine-child/inc/src/Http/RestRouter.php:304-313; Http/Controllers/ReportsController.php:123-342
- Evidence: Root cause identical to AUTH-8: `/reports/orders-export` (and by-hotel) are gated only by `vie_view_reports`. The reviewer's named actor is wrong: `vie_sales` does not hold `vie_view_reports` (RoleInstaller.php:82-91), so the only non-admin affected role is `vie_hotel_manager`, exactly AUTH-8's scenario. `by-hotel` returns aggregates (intended for hotel managers per RoleInstaller.php:14-23).
- Fix recipe: Fix once under AUTH-8: require `vie_view_all_orders` (or a new order-export cap) on `/reports/orders-export`; leave `/reports/by-hotel` on `vie_view_reports`.
- Fix area: backend-php

### DATA-12. ReportsController filter parsing (empty strings, comma lists, created_by fallback)
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/inc/src/Http/Controllers/ReportsController.php:57-78, 165-186
- Evidence: `(array)''` giving `['']` and no comma splitting are real, but the admin app sends array params (axios omits empty arrays), so the defect only shows for hand-built URLs. The `sales_user_id` filter vs `COALESCE(o.sales_user_id, o.created_by)` mismatch (WHERE at 178-180 vs SELECT at 208) is real but small.
- Fix recipe: Add a private `intList(mixed $v, bool $int): array` helper (accept array or comma string, trim, drop empty/<=0), use it in both methods; filter on `COALESCE(o.sales_user_id, o.created_by)`. Test: `hotel_ids=1,2`, `sources=`, `sales_user_ids[]=`.
- Fix area: backend-php

### DATA-13. Report revenue ignores order-level discount; export repeats order-level totals on every item row
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/inc/src/Http/Controllers/ReportsController.php:61-95, 203-205, 298-301
- Evidence: `byHotel()` sums `i.line_total` while coupon discounts live in `o.discount`, so revenue/profit are gross of coupons; the export repeats `order_total`, `order_paid`, `order_discount` per item row, so spreadsheet sums are multiplied for multi-item orders. Date basis also differs (`o.checkin` vs `o.created_at`), which may be intentional but is undocumented.
- Fix recipe: Prorate `o.discount` across items by `line_total/SUM(line_total)` (compute in SQL via a subquery or in PHP) and expose `revenue_gross` and `revenue_net`; in the export blank order-level columns on rows where `item_index > 0` (or add `is_first_item_of_order` flag) and document the date basis in the UI label. Test: order of 2x1,500,000 with 300,000 coupon -> by-hotel revenue 2,700,000; CSV order_total summed = 2,700,000.
- Fix area: backend-php

### DATA-14. MediaService ignores re-encode failures, no GIF validation, JSON_CONTAINS on empty string, all delete errors mapped to 409
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/inc/src/Service/Media/MediaService.php:58-63, 119-146; Http/Controllers/MediaController.php:85-91
- Evidence: Real but low impact: `finfo` plus `wp_handle_upload` mime/extension allowlist already constrain the file to an image extension (not executable from uploads), and the editor failure only leaves an un-stripped image; uploader roles are admin/hotel manager. `MediaController::destroy` really maps every `\Throwable` to 409 `in_use` (line 87-91).
- Fix recipe: In `upload()`, if `wp_get_image_editor`/`save` returns WP_Error for jpeg/png/webp, `wp_delete_file($upload['file'])` and throw; use `COALESCE(NULLIF(gallery,''),'[]')`; in `destroy()` catch a dedicated `MediaInUseException` for 409 and return 500 for other errors. Test: upload JPEG-magic text file -> rejected and file removed.
- Fix area: backend-php

### DATA-15. EmailSettings::fromHeader() does not quote from_name; invalid emails silently dropped
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/inc/src/Service/Settings/EmailSettings.php:77-86,141-147, vielimousine-child/inc/src/Service/Settings/InvoiceSettings.php:90-93
- Evidence: Copied through unchanged from DATA.md.
- Fix area: backend-php

### DATA-16. Hotel names in invoice PDF / JSON preview not HTML-entity-decoded
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/inc/src/Service/Invoice/InvoiceService.php:126-148, vielimousine-child/inc/src/Http/Controllers/InvoiceController.php:60-84
- Evidence: Copied through unchanged from DATA.md.
- Fix area: backend-php

## Summary table

| ID | Final severity | Verdict | Fix area |
| --- | --- | --- | --- |
| DATA-1 | low | ADJUSTED | backend-php |
| DATA-2 | medium | ADJUSTED | backend-php |
| DATA-3 | medium | ADJUSTED | backend-php |
| DATA-4 | low | ADJUSTED | backend-php |
| DATA-5 | low | REJECTED | backend-php |
| DATA-6 | low | ADJUSTED | backend-php |
| DATA-7 | low | ADJUSTED | backend-php |
| DATA-8 | medium | CONFIRMED | backend-php |
| DATA-9 | high | CONFIRMED | backend-php |
| DATA-10 | high | CONFIRMED | backend-php |
| DATA-11 | high | DUPLICATE (AUTH-8) | backend-php |
| DATA-12 | low | ADJUSTED | backend-php |
| DATA-13 | medium | CONFIRMED | backend-php |
| DATA-14 | low | ADJUSTED | backend-php |
| DATA-15 | low | UNVERIFIED-LOW | backend-php |
| DATA-16 | low | UNVERIFIED-LOW | backend-php |
