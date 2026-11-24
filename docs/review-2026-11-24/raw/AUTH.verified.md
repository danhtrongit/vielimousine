# AUTH verification (roles in code: administrator, vie_sales, vie_hotel_manager; see RoleInstaller.php)

### AUTH-1. Validator drops null/'' on nullable fields, so optional fields cannot be cleared
- Verdict: ADJUSTED  · Final severity: medium
- Location: vielimousine-child/inc/src/Support/Validator.php:77-79
- Evidence: Confirmed: `if ($isNullable && ($value === null || $value === '')) { continue; }` skips line 99, so `validated()` omits the key and update endpoints return 200 while the DB keeps the old value. Silent, but only affects clearing optional fields (not a security or money issue), so medium rather than high.
- Fix recipe: In `Validator::run()` at the nullable branch, if the key is actually present in input (`array_key_exists` on the nested path; add a `hasNestedKey()` helper), call `setNestedValue($this->validated, $field, null)` before `continue` ('' normalised to null). CAUTION: some `nullable` columns are NOT NULL in the schema (e.g. `sort_order`, `is_active`, `min_order`, `name` on update rules, `customer_name`/`customer_phone`). Before shipping, either (a) drop `nullable` on those rules or (b) make repositories coerce null to the column default (or skip null for NOT NULL columns). Also check OrderRepository/AbstractRepository::update handles null (use NULL literal, not `%s`). Test: PUT /orders/{id} `{"customer_note": ""}` clears the note; PUT /hotels/{id} `{"sort_order": null}` does not 500; absent keys remain untouched.
- Fix area: backend-php

### AUTH-2. Validator copies unvalidated nested keys into validated() when parent array rule is combined with child rules
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/inc/src/Support/Validator.php:98-99
- Evidence: The mechanics are real (parent `array` value is copied wholesale), but no current consumer is exploitable: `CouponBulkService::buildSharedColumns` (Service/Coupon/CouponBulkService.php:142-165) reads an explicit key list and takes `created_by` from the actor, and `OrderRequest::fromArray` reads explicit keys. Latent mass-assignment hazard only.
- Fix recipe: In `run()`, when the parent rule has child rules (any rule key starting with `$field.`), set the parent to `[]` in `validated` and let child rules populate leaves; keep wholesale copy for parents with no child rules. Test: bulk-generate with `template.created_by` -> absent from `validated()['template']`.
- Fix area: backend-php

### AUTH-3. validateInt accepts floats / decimal strings / scientific notation
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/inc/src/Support/Validator.php:145-152
- Evidence: Confirmed (`is_numeric`), but downstream code `(int)`-casts so the effect is truncation of a malformed input from an authenticated or public caller, with no money/security consequence.
- Fix recipe: Accept `is_int($v)` or string matching `/^-?\d+$/` (and optionally float with zero fraction); store the cast int in `validated`. Test: `adults: 2.9`, `"1e3"` -> 422; `"3"` -> int 3.
- Fix area: backend-php

### AUTH-4. RoleInstaller::install() runs on every request
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/inc/src/Plugin.php:11, Service/Auth/RoleInstaller.php:58-150
- Evidence: Plugin::boot() calls install() unconditionally (no version gate, unlike SchemaManager); each request performs ~45 add_cap/remove_cap (each does an option compare) plus two `get_users(['role'=>...])` meta-LIKE queries in migrateObsoleteRoles().
- Fix recipe: Add `RoleInstaller::VERSION` const and option `vie_roles_version`; in `install()` return early when equal; update option at end. Keep the `after_switch_theme` hook calling a forced install. Bump VERSION whenever the caps lists change (document this in the class docblock). Test: with option set, no get_users/add_cap calls (spy); after bumping VERSION, hotel_manager loses non-allowed caps.
- Fix area: backend-php

### AUTH-5. Logout logs actor 0 and clears refresh cookie with different Secure/SameSite attributes
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/inc/src/Http/Controllers/AuthController.php:85-97,158-176; Service/Auth/AuthService.php:48-52
- Evidence: Actor 0 in the audit log is real (`get_current_user_id()` is 0 because logout never calls authenticate; logout() already has the token row's user_id available). The cookie claim is overstated: the token is revoked server-side regardless, and a Set-Cookie for a deletion from an HTTPS origin matches on name/domain/path, so Secure/SameSite mismatch does not stop the browser deleting it.
- Fix recipe: In `TokenService::revokeOneByRaw` return the row's user_id; `AuthService::logout` logs with that id (fall back to param). Align `clearRefreshCookie()` with `respondWithTokens()` (`ClientIp::isSecure()`, 'Strict') for tidiness. Test: logout writes activity row with the token owner's id.
- Fix area: backend-php

### AUTH-6. vie_sales can set sales_user_id / partner_payment_status / voucher_code / internal_note via order create/update
- Verdict: ADJUSTED  · Final severity: medium
- Location: vielimousine-child/inc/src/Http/Controllers/OrderController.php:86-116,145-162; Validation/Schemas/OrderValidation.php:60-66; OrderCreateValidation.php:17,30; Service/Order/OrderService.php:167
- Evidence: Confirmed sales_user_id is client-controlled on create (`$req->salesUserId ?? current user`) and on update, so a sales user can attribute an order to another salesperson (affects BySalesReport) or hand an order away; `partner_payment_status` has no `in:` list. Overstated parts: sales may only touch orders where sales_user_id is themself (ensureCanAccess), `internal_note` and `voucher_code` edits on own orders are normal business use, and the admin-app never sends these fields.
- Fix recipe: In `OrderController::store`, if `!current_user_can('vie_view_all_orders')` force `$validated['sales_user_id'] = get_current_user_id()`; additionally validate sales_user_id with an `exists` check against wp_users with a vie role. In `update`, unless `current_user_can('vie_view_all_orders')` (administrator), unset `sales_user_id` and `partner_payment_status`. Add `in:not_created,pending,paid,...` (use the real enum from OrderService/partner flow) to `partner_payment_status`. Leave internal_note/voucher_code editable. Test: sales PUT with sales_user_id=1 -> field ignored; sales POST with other sales_user_id -> stored as self; admin unchanged.
- Fix area: backend-php

### AUTH-7. cancel() lets vie_sales record refunds without vie_manage_payments
- Verdict: CONFIRMED  · Final severity: high
- Location: vielimousine-child/inc/src/Http/Controllers/OrderActionController.php:195-216; Http/RestRouter.php:199-203; Service/Order/OrderService.php:310,367-380
- Evidence: Route needs only `vie_cancel_orders` (granted to vie_sales); body `refund_amount` flows to `OrderService::cancel`, which records a `refund` row in the PaymentLedger (reduces paid_amount). It is clamped to paid_amount, so the reviewer's "5,000,000 on any order" only holds for orders actually paid, but sales still bypass the payments permission.
- Fix recipe: In `OrderActionController::cancel`, if `$refundAmount > 0 && !current_user_can('vie_manage_payments')` return 403 `forbidden` ("Chỉ quản trị viên được ghi hoàn tiền"); admin-app OrderDetailView.vue:77-123 should hide/zero the refund input for users lacking `vie_manage_payments` (small admin-app follow-up). Test: sales cancel with refund_amount>0 -> 403 and order unchanged; sales cancel with 0 -> 200; admin with refund -> ledger row.
- Fix area: backend-php

### AUTH-8. GET /reports/orders-export exposes all-order PII and payments to vie_hotel_manager
- Verdict: CONFIRMED  · Final severity: high
- Location: vielimousine-child/inc/src/Http/RestRouter.php:309-313; Http/Controllers/ReportsController.php:123-342; Service/Auth/RoleInstaller.php:19-23
- Evidence: hotel_manager holds only inventory/media/vie_view_reports, explicitly stripped of order/customer/payment caps, yet the export route is gated by vie_view_reports alone and returns per-order customer name/phone, invoice/voucher/coupon codes, internal notes and payment sums for all orders in the range. The admin-app Reports page (ReportsView.vue:219-274) exposes this as a button.
- Fix recipe: Change route permission to `vie_view_all_orders` (administrator only in practice); hide the export button in ReportsView.vue unless the user has that cap. Keep `/reports/by-hotel` on vie_view_reports. Test: hotel_manager token -> 403 on orders-export, 200 on by-hotel; administrator -> 200.
- Fix area: backend-php

### AUTH-9. TypeError (HTTP 500) in 18 store/update actions when body is empty/non-JSON
- Verdict: ADJUSTED  · Final severity: low
- Location: Controllers: OrderController.php:152; CouponController.php:40,62; CouponUsageController.php:28; CustomerController.php:45,67; HotelController.php:44,84; RoomController.php:52,81; RoomPriceController.php:40,62; SurchargeController.php:40,62; SurchargePriceController.php:40,62; TicketPriceController.php:40,62 (all under vielimousine-child/inc/src/Http/Controllers/)
- Evidence: Confirmed all 18 sites pass `get_json_params()` (null when body empty/not JSON) into `Validator::validate(array ...)` under strict_types, producing a TypeError. Only authenticated staff with the right cap can reach these routes, there is no data effect; it is an ugly 500 instead of 422 for a malformed request.
- Fix recipe: Simplest and central: change `Validator::validate(mixed $data, ...)` to coerce non-array to `[]` (then required rules return 422). Optionally add a helper `Request::jsonBody($request): array` and use it in all 18 sites. Test: PUT with empty body -> 422 not 500.
- Fix area: backend-php

### AUTH-10. Login accepts any WP user; refresh tokens survive password/role change and deletion
- Verdict: ADJUSTED  · Final severity: medium
- Location: vielimousine-child/inc/src/Http/Controllers/UserController.php:111-237; Service/Auth/AuthService.php:21-46,120-133; Service/Auth/TokenService.php:100-109
- Evidence: Part 1 is low impact: a non-staff WP user gets a JWT but no `vie_*` caps, and `current_user_can` is evaluated from DB so no staff endpoint opens. Part 2 is real: neither update() (password change) nor destroy() calls `revokeAllForUser`; refresh keeps working for up to 30 days (default `vie_auth_refresh_ttl` 2592000). Role demotion takes effect immediately because refresh rebuilds caps and permission checks use DB caps; deleted users already fail with `user_deleted`.
- Fix recipe: In `UserController::update`, when `password` or `role` is in `$clean`, call `Container::get(TokenService::class)->revokeAllForUser($id)` (also revoke on destroy for tidiness and log it). In `AuthService::login()` reject users whose `extractCaps()` is empty (throw InvalidCredentialsException) and apply the same check in `refresh()`. Test: after PUT password, old refresh cookie -> 401 invalid_token; subscriber login -> 401.
- Fix area: backend-php

### AUTH-11. No synchronous rate limiting on /auth/login and /auth/refresh
- Verdict: ADJUSTED  · Final severity: medium
- Location: vielimousine-child/inc/src/Http/Controllers/AuthController.php:21-83; Cron/SecuritySweep.php:9-10,58-64; Http/RateLimiter.php:33
- Evidence: Confirmed: login only consults `SecuritySweep::isBlocked`, which is populated by a 15-minute cron (>10 login_failed per 15 min per IP), so a burst before the next sweep is unthrottled. Mitigated somewhat by bcrypt/phpass cost and the sweep, so medium rather than high.
- Fix recipe: At the start of `login()` add `if ($denied = RateLimiter::check('auth_login', 10, 60)) return $denied;` and in `refresh()` `RateLimiter::check('auth_refresh', 30, 60)`. Optionally add a per-username counter (transient keyed by md5(lowercase username)) so distributed IPs cannot target one account. Test: 11th login in a minute from same IP -> 429 with Retry-After.
- Fix area: backend-php

### AUTH-12. PublicOrderController rate limiter uses raw REMOTE_ADDR and refreshes TTL on each allowed request
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/inc/src/Http/Controllers/PublicOrderController.php:26-35,143-152
- Evidence: `$_SERVER['REMOTE_ADDR']` ignores ClientIp trusted-proxy handling (other public endpoints use `RateLimiter::check`), so behind Cloudflare/nginx all customers share one bucket (5 orders per 5 min site-wide blocks real bookings). Also `set_transient($key, $count+1, WINDOW)` restarts the window on each allowed request. (The blocked branch does not extend the TTL, contrary to the report's title.)
- Fix recipe: Replace `rateLimitExceeded()` with `RateLimiter::check('public_order_create', 5, 300)` (fixed-window state already preserves remaining TTL) and drop the REMOTE_ADDR logic; pass `ClientIp::clientIp()` where the order records ip (also OrderController::store:104, which stores `$_SERVER['REMOTE_ADDR']`). Ensure `vie_trusted_proxies` is configured in production. Test: two clients with different X-Forwarded-For via trusted proxy do not share a bucket; window expires 5 min after first request.
- Fix area: backend-php

### AUTH-13. PublicRoomPriceController queries all rooms unfiltered, truncates at 500 rows, no rate limit
- Verdict: ADJUSTED  · Final severity: medium
- Location: vielimousine-child/inc/src/Http/Controllers/PublicRoomPriceController.php:71-96
- Evidence: Confirmed: `AbstractRepository::maxPerPage()` is 100 (AbstractRepository.php:271) so `per_page=2000` becomes 100, loop stops after 5 pages (500 rows), and `room_id` is never passed even though RoomPriceRepository::filterConfig supports it (RoomPriceRepository.php:51). With more than ~500 price rows across all rooms in the window (e.g. >15 rooms x 35 days), the PriceCalendar (public-app PriceCalendar.vue:99) shows base_price fallback / missing stock. Display-only: actual order pricing uses `findByDateRange`, hence medium not high. Also no `$toTs >= $fromTs` check and no RateLimiter.
- Fix recipe: Query `vie_room_price` directly with `WHERE room_id IN (...) AND date BETWEEN %s AND %s AND is_active=1 ORDER BY date` (bounded by 180 days x rooms, add LIMIT as safety), reject `$toTs < $fromTs`, cap number of room ids (e.g. 20), add `RateLimiter::check('public_room_prices', 60, 60)`. Test: 20 rooms x 60 days of rows, request room 15 -> all 60 dates returned.
- Fix area: backend-php

### AUTH-14. Raw exception messages returned in HTTP 500/422 responses
- Verdict: CONFIRMED  · Final severity: medium
- Location: Controllers QuoteInquiryController.php:73-77 (public, unauthenticated), CouponBulkController.php:42-46, InvoiceController.php:140-144, PricingCellsController.php:32-36, RoomPriceBulkController.php:39-43, SettingsController.php:226-230, SurchargePriceBulkController.php:36-40, TicketPriceBulkController.php:36-40
- Evidence: Catch-all `\Throwable` returns `$e->getMessage()`; AbstractRepository::create throws `RepositoryException("Insert failed: {$wpdb->last_error}")` (AbstractRepository.php:117), so the public quote-inquiry endpoint can echo SQL error text to anonymous visitors. The other seven are admin-gated (effectively low).
- Fix recipe: In each catch, `error_log('[vie] ' . $e->getMessage())` and return a generic Vietnamese message ("Không thể lưu, vui lòng thử lại"); keep specific messages only for domain exceptions (CouponBulkException, InvalidArgumentException). Prioritise QuoteInquiryController. Test: force repository failure -> response body contains no "Insert failed".
- Fix area: backend-php

### AUTH-15. TokenController exposes token hash and hard-deletes tokens without audit
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/inc/src/Http/Controllers/TokenController.php:12-48; Http/RestRouter.php:193
- Evidence: Route requires `vie_view_audit` (administrator only). The hash is SHA-256 of 96 hex chars of random_bytes(48), not usable to forge a token. A hard-deleted token replayed at /auth/refresh gets `not_found` (401), so access is still denied; only the reuse-detection family revoke and an audit entry are lost. Admin hygiene issue.
- Fix recipe: Unset `hash` in index/show rows; in `destroy()` call the repo `revoke($id)` (and `revokeFamily` optionally) instead of delete, and write an ActivityLog row `token_revoked` with actor. Test: DELETE then replay old refresh -> token_reuse_detected path; log row exists; list response has no `hash`.
- Fix area: backend-php

### AUTH-16. Invoice data/pdf assign permanent invoice numbers to draft/cancelled orders
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/inc/src/Http/Controllers/InvoiceController.php:22-100,172-190; Service/Invoice/InvoiceService.php:32-70
- Evidence: `ensureOrderAccessible` checks only ownership; neither `data()` nor `pdf()` checks status, and `getOrAssignNumber` allocates the next sequential number on first call, so a draft or cancelled (never-invoiced) order consumes a number, leaving gaps in a legally sequential series. The `OrderController::destroy` part of the report is NOT a bug: `OrderStateMachine` has no `draft` transitions, so cancel on a draft throws IllegalTransition (409).
- Fix recipe: In `InvoiceController::data()` and `pdf()` after access check, load the order and return 409 `invoice_not_allowed` if status is `draft`, or `cancelled` with empty `invoice_number`; allow re-print of cancelled orders that already have a number. Test: GET invoice/data for draft -> 409 and invoice counter unchanged; for confirmed order -> number assigned once.
- Fix area: backend-php

### AUTH-17. Validation schema gaps (Hotel/Coupon/Room/Surcharge, validateAfter)
- Verdict: ADJUSTED  · Final severity: low
- Location: Validation/Schemas/HotelValidation.php:11,38; CouponValidation.php:8-49; RoomValidation.php; SurchargeValidation.php; Support/Validator.php:326-341
- Evidence: All gaps are real but admin-only input: `breakfast_type` lacks `nullable` (422 on ''), coupon percentage >100 and inverted dates are accepted (CouponService::calc clamps discount to subtotal, so a 250% coupon equals 100%, not a negative), `created_by` is client-settable on create, `validateAfter` treats the param as a literal date (no rule currently uses `after:`, grep of Validation/ found none), range cross-checks missing.
- Fix recipe: Add `nullable` to `breakfast_type`; add `crossValidate()` to CouponValidation (percentage value<=100, valid_to>=valid_from, hotel_ids.*/room_ids.* ints with exists, booking_types.* in room,combo) and call from CouponController::store/update; drop `created_by` from createRules and set it server-side; add max_adults>=included_adults and age_to>=age_from checks; make `validateAfter` resolve `$this->data[$param]` when it is a field name. Test: percentage 250 -> 422; valid_to<valid_from -> 422.
- Fix area: backend-php

### AUTH-18. PricingMatrixController no range cap; refreshCookiePath hardcodes /wp-json/
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/inc/src/Http/Controllers/PricingMatrixController.php:14-44, vielimousine-child/inc/src/Service/Settings/AuthSettings.php:63-66
- Evidence: Copied through unchanged from the report.
- Fix area: backend-php

| ID | final severity | verdict | fix area |
|---|---|---|---|
| AUTH-1 | medium | ADJUSTED | backend-php |
| AUTH-2 | low | ADJUSTED | backend-php |
| AUTH-3 | low | ADJUSTED | backend-php |
| AUTH-4 | medium | CONFIRMED | backend-php |
| AUTH-5 | low | ADJUSTED | backend-php |
| AUTH-6 | medium | ADJUSTED | backend-php |
| AUTH-7 | high | CONFIRMED | backend-php |
| AUTH-8 | high | CONFIRMED | backend-php |
| AUTH-9 | low | ADJUSTED | backend-php |
| AUTH-10 | medium | ADJUSTED | backend-php |
| AUTH-11 | medium | ADJUSTED | backend-php |
| AUTH-12 | medium | CONFIRMED | backend-php |
| AUTH-13 | medium | ADJUSTED | backend-php |
| AUTH-14 | medium | CONFIRMED | backend-php |
| AUTH-15 | low | ADJUSTED | backend-php |
| AUTH-16 | medium | CONFIRMED | backend-php |
| AUTH-17 | low | ADJUSTED | backend-php |
| AUTH-18 | low | UNVERIFIED-LOW | backend-php |
