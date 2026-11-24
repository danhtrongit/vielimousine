# Auth, HTTP Layer, Validation & Bootstrap Review (AUTH)

### AUTH-1. Validator silently drops `null` and empty-string values on `nullable` fields, preventing users from clearing optional fields on update
- Severity: high
- Category: validation
- Location: vielimousine-child/inc/src/Support/Validator.php:77-79,98-100
- Problem: In `Validator::run()`, when a field has the `nullable` rule and the input value is `null` or `''`, lines 77–79 execute `continue;` before line 99 (`$this->setNestedValue($this->validated, $field, $value)`). As a result, any `nullable` field sent as `null` or `""` is completely omitted from `$v->validated()` as if the client had never sent the key at all. Every update endpoint that persists `$v->validated()` (`OrderController::update`, `CustomerController::update`, `HotelController::update`, `RoomController::update`, `CouponController::update`, etc.) therefore ignores attempts to clear existing values.
- Failure scenario: An admin or sales user edits an existing order or customer to clear `customer_note`, `internal_note`, `voucher_code`, `email`, or `valid_to` by sending `{"customer_note": ""}` or `{"customer_note": null}` via `PUT /wp-json/vie/v1/orders/{id}`. `Validator::validated()` returns `[]`, and the database retains the old non-empty value while the API returns HTTP 200.
- Suggested fix: When `array_key_exists` (or nested path exists in `$this->data`) and `$isNullable && ($value === null || $value === '')`, record `null` (or `$value`) into `$this->validated` via `$this->setNestedValue($this->validated, $field, $value === '' ? null : $value)` before `continue;`.

### AUTH-2. Validator copies unvalidated nested keys into `validated()` when parent `array` rule is combined with wildcard/dot rules
- Severity: medium
- Category: validation
- Location: vielimousine-child/inc/src/Support/Validator.php:63-101
- Problem: When a schema defines both a parent rule like `'items' => 'required|array'` (or `'template' => 'required|array'`, `'scope' => 'required|array'`, `'customer' => 'required|array'`) and child rules (`'items.*.room_id'`, `'template.type'`, etc.), `Validator::run()` processes the parent `'items'` rule first and calls `$this->setNestedValue($this->validated, 'items', $value)`. This copies the entire raw input sub-array—including any unexpected or unvalidated keys—into `$this->validated['items']`. Subsequent child rules only overwrite the validated child keys without stripping unknown sibling keys.
- Failure scenario: A client sends `POST /wp-json/vie/v1/coupons/bulk-generate` with `template: { type: "fixed", value: 10000, created_by: 999, used_count: -100 }` or `items: [{ room_id: 1, ..., injected_key: "..." }]`. `$v->validated()['template']` retains `created_by` and `used_count` even though `CouponBulkValidation::rules()` never whitelisted them.
- Suggested fix: When a parent `array` field also has dot/wildcard child rules in `$this->rules`, initialize the parent in `$this->validated` as an empty array `[]` (or only populate leaf paths matched by explicit rules) rather than copying the raw `$value` array wholesale.

### AUTH-3. `Validator::validateInt()` accepts floating-point numbers and scientific notation strings
- Severity: medium
- Category: validation
- Location: vielimousine-child/inc/src/Support/Validator.php:145-152
- Problem: `Validator::validateInt()` checks `if (!is_int($value) && !is_numeric($value))`, which returns `true` for floats (`1.5`), decimal strings (`"3.9"`), and scientific notation (`"1e3"`), and stores the raw uncast value in `$this->validated`. Downstream code that expects integer quantities, ages, or VND amounts either receives a float/string or silently truncates decimals when casting with `(int)`.
- Failure scenario: A client sends `{"adults": 2.9, "quantity": "1.5"}` to an endpoint validated by `Validator::validate()`. The `int` rule passes without error, and downstream `(int)` casts silently turn `2.9` into `2` or `1.5` into `1` instead of returning a 422 validation error.
- Suggested fix: Validate integers with `is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1)` (or `filter_var($value, FILTER_VALIDATE_INT) !== false`).

### AUTH-4. `RoleInstaller::install()` runs unconditionally on every WordPress HTTP request, executing user-role queries and capability updates on every page load
- Severity: medium
- Category: perf
- Location: vielimousine-child/inc/src/Plugin.php:10-11, vielimousine-child/inc/src/Service/Auth/RoleInstaller.php:58-150
- Problem: `Plugin::boot()` calls `Service\Auth\RoleInstaller::install()` synchronously on every request (invoked directly from `functions.php:24`). Unlike `SchemaManager::install()`, `RoleInstaller::install()` has no version option check: on every single frontend page view, REST request, or AJAX call, it calls `add_cap()`/`remove_cap()` ~45 times across three roles and runs `migrateObsoleteRoles()`, which executes two `get_users(['role' => ...])` database queries against `wp_users`/`wp_usermeta`.
- Failure scenario: Under normal traffic (e.g., 50 concurrent public visitors or SPA API calls), every request redundantly queries `wp_usermeta` with `LIKE '%"vie_manager"%'` and `LIKE '%"vie_accountant"%'` and repeatedly re-evaluates `wp_user_roles` option updates, adding unnecessary DB load to every request.
- Suggested fix: Gate `RoleInstaller::install()` behind a versioned option (e.g. `get_option('vie_roles_version') === self::VERSION`) and update the option once installation/migration succeeds.

### AUTH-5. Logout endpoint never authenticates JWT Bearer token (logging `actor_user_id = 0`) and clears refresh cookie with mismatched `Secure`/`SameSite` attributes
- Severity: medium
- Category: security
- Location: vielimousine-child/inc/src/Http/RestRouter.php:119-123, vielimousine-child/inc/src/Http/Controllers/AuthController.php:85-97,125-136,158-176
- Problem: First, `/auth/logout` is registered with `'permission_callback' => '__return_true'` and `AuthController::logout()` never calls `AuthMiddleware::authenticate($request)`. Because SPA authentication uses JWT Bearer tokens rather than WP login cookies, `get_current_user_id()` in `AuthController::logout()` is always `0`, so `AuthService::logout()` always writes `actor_user_id = 0` to `vie_activity_log` (and `TokenService::revokeOneByRaw()` never uses `$actorUserId` or falls back to `$row['user_id']` for audit logging). Second, `respondWithTokens()` sets the refresh cookie with `'secure' => ClientIp::isSecure()` and `'samesite' => 'Strict'`, whereas `clearRefreshCookie()` uses `'secure' => is_ssl()` and `'samesite' => 'Lax'`.
- Failure scenario: When WordPress runs behind an HTTPS reverse proxy (`X-Forwarded-Proto: https` where `is_ssl()` is `false`), `respondWithTokens()` sets a `Secure; SameSite=Strict` cookie (`ClientIp::isSecure() === true`), while `clearRefreshCookie()` emits a non-`Secure`, `SameSite=Lax` deletion cookie that browsers may ignore; simultaneously, every logout event in `vie_activity_log` is attributed to user ID `0`.
- Suggested fix: In `clearRefreshCookie()`, use `'secure' => ClientIp::isSecure()` and `'samesite' => 'Strict'` to match `respondWithTokens()`. In `AuthService::logout()` / `TokenService::revokeOneByRaw()`, resolve the user ID from the refresh token row (or call `AuthMiddleware::authenticate($request)` in `AuthController::logout()`) before recording the `logout` activity log.

### AUTH-6. `OrderController` and `OrderValidation` allow `vie_sales` to modify `sales_user_id`, `partner_payment_status`, `voucher_code`, and `internal_note`
- Severity: high
- Category: security
- Location: vielimousine-child/inc/src/Http/RestRouter.php:145, vielimousine-child/inc/src/Http/Controllers/OrderController.php:86-116,145-162, vielimousine-child/inc/src/Validation/Schemas/OrderValidation.php:46-70, vielimousine-child/inc/src/Validation/Schemas/OrderCreateValidation.php:17,30
- Problem: `RestRouter::register()` registers `orders` CRUD with `$manageCap = 'vie_create_orders'`, which is granted to `vie_sales`. In `OrderController::update()`, the controller only checks object ownership (`ensureCanAccess($id)`) and strips `cost_total`/`profit_total` via `CostVisibility::stripWritable()`, passing all other fields validated by `OrderValidation::updateRules()` directly to `OrderRepository::update()`. Consequently, a `vie_sales` user can modify privileged admin/accounting fields (`sales_user_id`, `partner_payment_status`, `voucher_code`, `internal_note`) on any order they can access, and can also inject an arbitrary `sales_user_id` or `voucher_code` on order creation via `OrderCreateValidation::rules()`. Furthermore, `partner_payment_status` in `OrderValidation::updateRules()` lacks an `in:` whitelist rule and `sales_user_id` lacks user existence/role validation.
- Failure scenario: A `vie_sales` staff member sends `PUT /wp-json/vie/v1/orders/42` with `{"partner_payment_status": "paid", "sales_user_id": 1, "voucher_code": "FAKE-123", "internal_note": "approved"}`. The endpoint accepts and persists all four fields, corrupting partner settlement tracking and reassigning order ownership to user ID 1.
- Suggested fix: In `OrderController::store()` and `OrderController::update()`, strip `sales_user_id`, `partner_payment_status`, `voucher_code`, and `internal_note` unless `current_user_can('vie_manage_orders')` (or force `sales_user_id = get_current_user_id()` for sales users on create), and add an `in:` rule for `partner_payment_status`.

### AUTH-7. `OrderActionController::cancel()` lets `vie_sales` record arbitrary refund amounts without `vie_manage_payments` capability
- Severity: high
- Category: security
- Location: vielimousine-child/inc/src/Http/RestRouter.php:199-203, vielimousine-child/inc/src/Http/Controllers/OrderActionController.php:185-225, vielimousine-child/inc/src/Service/Auth/RoleInstaller.php:82-91
- Problem: `POST /wp-json/vie/v1/orders/{id}/cancel` requires only `vie_cancel_orders`, which is granted to `vie_sales` (whereas payment ledger operations require `vie_manage_payments`, restricted to administrators). `OrderActionController::cancel()` reads `refund_amount` from the request body (line 200) and passes it directly to `OrderService::cancel($id, $reason, $userId, $refundAmount)` without verifying `current_user_can('vie_manage_payments')`.
- Failure scenario: A `vie_sales` user cancels one of their paid orders via `POST /wp-json/vie/v1/orders/42/cancel` with `{"reason": "khách hủy", "refund_amount": 5000000}`. Even though `vie_sales` has no payment management permission (`vie_manage_payments`), the system executes the refund flow for 5,000,000 VND.
- Suggested fix: In `OrderActionController::cancel()`, if `$refundAmount > 0 && !current_user_can('vie_manage_payments')`, return a 403 `forbidden` response (or force `$refundAmount = 0` for callers without `vie_manage_payments`).

### AUTH-8. `GET /reports/orders-export` leaks all orders, customer PII, payment details, and internal notes to `vie_hotel_manager`
- Severity: high
- Category: security
- Location: vielimousine-child/inc/src/Http/RestRouter.php:309-313, vielimousine-child/inc/src/Http/Controllers/ReportsController.php:123-342, vielimousine-child/inc/src/Service/Auth/RoleInstaller.php:15-23,102-113
- Problem: `RoleInstaller` explicitly restricts `vie_hotel_manager` to hotel/room content, media, and aggregate revenue reports (`ROLE_HOTEL_MANAGER_CAPS = ['vie_manage_inventory', 'vie_manage_media', 'vie_view_reports']`), removing all order, customer, and payment capabilities (`vie_view_all_orders`, `vie_view_own_orders`, `vie_manage_customers`, `vie_manage_payments`). However, `GET /wp-json/vie/v1/reports/orders-export` is gated only by `vie_view_reports`, and `ReportsController::ordersDetailedExport()` returns every active order and item in the system—including `customer_name`, `customer_phone`, `order_code`, `invoice_number`, `voucher_code`, `coupon_code`, `internal_note`, `supplier_booking_code`, and aggregated payment data (`pay_deposit_sum`, `pay_payment_sum`, `pay_methods`).
- Failure scenario: A `vie_hotel_manager` user (who is blocked from `/orders`, `/customers`, and `/payments`) calls `GET /wp-json/vie/v1/reports/orders-export?date_from=2026-01-01&date_to=2026-12-31` and downloads the full customer phone list, internal staff notes, voucher codes, and payment records for every order.
- Suggested fix: Require `vie_view_all_orders` (or `vie_manage_orders`) on `/reports/orders-export`, or restrict `vie_hotel_manager` to aggregate `by-hotel` metrics without order-level PII and payment fields.

### AUTH-9. Unhandled `TypeError` (HTTP 500) across 18 controller actions when request body is empty or non-JSON
- Severity: high
- Category: validation
- Location: vielimousine-child/inc/src/Http/Controllers/OrderController.php:152-153, vielimousine-child/inc/src/Http/Controllers/CouponController.php:40-41,62-63, vielimousine-child/inc/src/Http/Controllers/CouponUsageController.php:28-29, vielimousine-child/inc/src/Http/Controllers/CustomerController.php:45-46,67-68, vielimousine-child/inc/src/Http/Controllers/HotelController.php:44-45,84-85, vielimousine-child/inc/src/Http/Controllers/RoomController.php:52-53,81-82, vielimousine-child/inc/src/Http/Controllers/RoomPriceController.php:40-41,62-63, vielimousine-child/inc/src/Http/Controllers/SurchargeController.php:40-41,62-63, vielimousine-child/inc/src/Http/Controllers/SurchargePriceController.php:40-41,62-63, vielimousine-child/inc/src/Http/Controllers/TicketPriceController.php:40-41,62-63
- Problem: In 18 `store`/`update` methods across 10 controllers, `$data = $request->get_json_params();` is passed directly to `Validator::validate($data, ...)` without checking `is_array($data)`. In WordPress REST API, `$request->get_json_params()` returns `null` when the body is empty, invalid JSON, or sent without `Content-Type: application/json` (and returns a scalar if the JSON body is a primitive like `"foo"` or `123`). Because `Validator::validate(array $data, array $rules)` uses `declare(strict_types=1)`, passing `null` or a scalar triggers a fatal PHP `TypeError` (HTTP 500).
- Failure scenario: A client sends `PUT /wp-json/vie/v1/orders/1` or `POST /wp-json/vie/v1/customers` with an empty body or missing `Content-Type: application/json` header. Instead of returning a 422 validation error, PHP crashes with an uncaught `TypeError: Vie\Support\Validator::validate(): Argument #1 ($data) must be of type array, null given`.
- Suggested fix: Normalize `$data = $request->get_json_params(); if (!is_array($data)) { $data = []; }` in every controller (or widen `Validator::validate(mixed $data, array $rules)` to coerce non-arrays to `[]`).

### AUTH-10. `AuthService::login()` issues JWT and refresh tokens to any WordPress user regardless of role, and `UserController` never revokes tokens on password/role change or deletion
- Severity: high
- Category: security
- Location: vielimousine-child/inc/src/Service/Auth/AuthService.php:21-36,120-133, vielimousine-child/inc/src/Http/Controllers/UserController.php:111-237, vielimousine-child/inc/src/Service/Auth/TokenService.php:100-109
- Problem: First, `AuthService::authenticateUser()` authenticates any WordPress user in `wp_users` by username/email and password without checking that the user holds an allowed staff role (`administrator`, `vie_sales`, `vie_hotel_manager`) or any `vie_*` capability. Any non-staff WP account (e.g., `subscriber`) can log in via `/auth/login`, create persistent refresh tokens, and access endpoints using `AuthMiddleware::requireLogin()` (`/auth/me`, `/settings/order-sources`). Second, although `TokenService::revokeAllForUser()` exists, `UserController::update()` (on password or role change) and `UserController::destroy()` never call it, leaving existing 30-day refresh tokens active after an admin resets a staff member's password or demotes their role.
- Failure scenario: An admin changes a compromised `vie_sales` employee's password and role via `PUT /wp-json/vie/v1/users/{id}`. The attacker holding the old `vie_refresh` cookie continues calling `POST /wp-json/vie/v1/auth/refresh` for up to 30 days (`refreshTtl = 2592000`) to mint fresh access JWTs without knowing the new password.
- Suggested fix: In `AuthService::login()` and `refresh()`, reject users who lack any `vie_*` capability (`$this->extractCaps($user) === []`). In `UserController::update()` (when `password` or `role` changes) and `UserController::destroy()`, call `Container::get(TokenService::class)->revokeAllForUser($id)`.

### AUTH-11. `AuthController::login()` and `AuthController::refresh()` have no real-time rate limiting
- Severity: high
- Category: security
- Location: vielimousine-child/inc/src/Http/Controllers/AuthController.php:21-83
- Problem: `AuthController::login()` only checks `SecuritySweep::isBlocked($ip)`, which relies on a background WP-Cron sweep job to aggregate failed logins from `vie_activity_log` and write a transient block. There is no synchronous `RateLimiter::check()` on `/auth/login` or `/auth/refresh`. Because WP-Cron only runs on scheduled intervals (and can be delayed or disabled), an attacker can execute thousands of credential-stuffing or brute-force login attempts in a single burst before `SecuritySweep` ever runs.
- Failure scenario: An attacker sends 5,000 concurrent `POST /wp-json/vie/v1/auth/login` requests within 30 seconds before the next WP-Cron tick. None of the requests are throttled by `RateLimiter`, allowing rapid password brute-forcing and flooding `vie_activity_log` with `login_failed` rows.
- Suggested fix: Add synchronous `RateLimiter::check('auth_login', 10, 60)` at the start of `AuthController::login()` (in addition to `SecuritySweep::isBlocked($ip)`) and `RateLimiter::check('auth_refresh', 30, 60)` in `AuthController::refresh()`.

### AUTH-12. `PublicOrderController::create()` rate limiter ignores `ClientIp` trusted proxies and resets the 5-minute lockout window on every blocked attempt
- Severity: medium
- Category: security
- Location: vielimousine-child/inc/src/Http/Controllers/PublicOrderController.php:26-35,143-152
- Problem: Unlike `RateLimiter::check()` (which resolves client IPs via `ClientIp::clientIp()` to honor `vie_trusted_proxies`), `PublicOrderController::create()` reads `$_SERVER['REMOTE_ADDR'] ?? 'unknown'` directly. Behind a reverse proxy or Cloudflare, all visitors share the proxy's `REMOTE_ADDR`, so 5 orders across the entire site within 5 minutes blocks all customers. In addition, `rateLimitExceeded()` calls `set_transient($key, $count + 1, self::RATE_LIMIT_WINDOW)` on every allowed request, resetting the full 5-minute TTL on each increment instead of preserving the window's remaining TTL.
- Failure scenario: Behind Cloudflare or Nginx reverse proxy, 5 legitimate customers place orders within 4 minutes. All subsequent customers receive HTTP 429 `Quá nhiều yêu cầu` because `$_SERVER['REMOTE_ADDR']` is the proxy IP.
- Suggested fix: Replace `PublicOrderController::rateLimitExceeded()` with `RateLimiter::check('public_order_create', self::RATE_LIMIT_MAX, self::RATE_LIMIT_WINDOW)` and use `ClientIp::clientIp()` for `$ip` (as well as in `OrderController::store()`, `OrderActionController::sendCheckinCode()`, and `UserController`).

### AUTH-13. `PublicRoomPriceController::index()` queries all rooms without SQL room filtering, lacks rate limiting, and silently drops prices beyond 500 rows
- Severity: high
- Category: logic
- Location: vielimousine-child/inc/src/Http/Controllers/PublicRoomPriceController.php:13-96
- Problem: `GET /wp-json/vie/v1/public/room-prices` has no `RateLimiter::check()`, does not verify `$toTs >= $fromTs`, and calls `RoomPriceRepository::all()` with `'per_page' => 2000` but **without** passing `room_id` or `room_ids` to the repository query. Because `AbstractRepository::all()` clamps `per_page` to 100 and `RoomPriceRepository` fetches rows across all rooms in the database before PHP filters by `$activeIds`, the `while ($hasNext && $page <= 5)` loop inspects at most 500 rows total across the entire site. When the table has more than 500 active room-price rows in the requested date range across all hotels, matching rows on page 6+ are never fetched.
- Failure scenario: The site has 15 active rooms across hotels with daily price overrides over a 60-day range (900 rows in `vie_room_price`). A public visitor requests `GET /wp-json/vie/v1/public/room-prices?room_id=15&date_from=2026-12-01&date_to=2027-01-29`. The 5-page loop scans only the first 500 rows (belonging to other rooms) and returns missing/empty override dates for room 15, causing the public calendar to display fallback `base_price` instead of the configured daily/holiday prices.
- Suggested fix: Add `RateLimiter::check('public_room_prices', 60, 60)`, reject `$toTs < $fromTs`, and query `vie_room_price` directly with `WHERE room_id IN (...) AND date BETWEEN %s AND %s AND is_active = 1` instead of paginating unfiltered `RoomPriceRepository::all()` in PHP.

### AUTH-14. Raw internal exception messages (`$e->getMessage()`) leaked in HTTP 500 responses on public and admin endpoints
- Severity: medium
- Category: security
- Location: vielimousine-child/inc/src/Http/Controllers/QuoteInquiryController.php:73-77, vielimousine-child/inc/src/Http/Controllers/CouponBulkController.php:42-46, vielimousine-child/inc/src/Http/Controllers/InvoiceController.php:140-144, vielimousine-child/inc/src/Http/Controllers/PricingCellsController.php:32-36, vielimousine-child/inc/src/Http/Controllers/RoomPriceBulkController.php:39-43, vielimousine-child/inc/src/Http/Controllers/SettingsController.php:226-230, vielimousine-child/inc/src/Http/Controllers/SurchargePriceBulkController.php:36-40, vielimousine-child/inc/src/Http/Controllers/TicketPriceBulkController.php:36-40
- Problem: Catch-all `catch (\Throwable $e)` blocks in eight controllers—including the unauthenticated public endpoint `POST /wp-json/vie/v1/public/quote-inquiries` (`QuoteInquiryController::create()`)—return `$e->getMessage()` directly in the JSON error response with status 500. If a database query, filesystem operation, or Dompdf call throws an unexpected exception, internal table names, SQL details, or server file paths are exposed to the client.
- Failure scenario: A database error occurs during `POST /wp-json/vie/v1/public/quote-inquiries`; the public visitor receives HTTP 500 containing the raw exception message instead of a generic Vietnamese error message while logging the details server-side.
- Suggested fix: Log `$e->getMessage()` via `error_log()` and return a generic user-facing Vietnamese error message in `catch (\Throwable $e)` blocks (matching `BookingQuoteController::internalError()`).

### AUTH-15. `TokenController` exposes token hashes and hard-deletes refresh tokens, breaking token-reuse detection and audit logging
- Severity: medium
- Category: security
- Location: vielimousine-child/inc/src/Http/Controllers/TokenController.php:12-48, vielimousine-child/inc/src/Service/Auth/TokenService.php:57-65
- Problem: `TokenController::index()` and `show()` return raw `vie_auth_tokens` rows including the SHA-256 `hash` column. Furthermore, `TokenController::destroy()` (`DELETE /wp-json/vie/v1/tokens/{id}`) calls `$repo->delete($id)` to hard-delete the database row instead of setting `revoked_at`, and writes no entry to `vie_activity_log`. Because `TokenService::rotateRefresh()` detects token theft/reuse by checking `if (!empty($row['revoked_at']))` on an existing row to revoke the entire token family, hard-deleting a token prevents reuse detection from ever firing if that token is replayed.
- Failure scenario: An admin revokes a suspicious token via `DELETE /wp-json/vie/v1/tokens/15`. The row is hard-deleted without an audit log entry; if the token is subsequently replayed at `/auth/refresh`, `TokenService::rotateRefresh()` returns `not_found` instead of triggering `token_reuse_detected` and revoking sibling tokens in the same family.
- Suggested fix: Strip `hash` from `TokenController::index()`/`show()` responses, and change `TokenController::destroy()` to call `$repo->revoke($id)` and log a `token_revoked` event in `ActivityLogRepository`.

### AUTH-16. `InvoiceController::data()` and `pdf()` allow generating and assigning permanent invoice numbers to `draft` or `cancelled` orders
- Severity: medium
- Category: logic
- Location: vielimousine-child/inc/src/Http/Controllers/InvoiceController.php:22-172, vielimousine-child/inc/src/Http/Controllers/OrderController.php:168-187
- Problem: Unlike `OrderActionController::transition()` and `cancel()` (which call `rejectIfDraft($id)`), `InvoiceController::data()` and `InvoiceController::pdf()` do not check whether the order's `status` is `draft` or `cancelled`. Calling `GET /wp-json/vie/v1/orders/{id}/invoice/data` on a draft or cancelled order invokes `InvoiceService::getOrAssignNumber($orderId)`, consuming and persisting a permanent sequential `invoice_number` on an unsubmitted draft or cancelled order. Similarly, `OrderController::destroy()` (`DELETE /orders/{id}`) calls `OrderService::cancel()` without calling `rejectIfDraft($id)`.
- Failure scenario: A `vie_sales` user or admin calls `GET /wp-json/vie/v1/orders/{draft_id}/invoice/data` on an order with `status = 'draft'`. `InvoiceService::getOrAssignNumber()` permanently assigns the next sequential invoice number to the draft order.
- Suggested fix: Reject `status === 'draft'` (and `status === 'cancelled'` if no invoice number was previously assigned) in `InvoiceController::data()` and `InvoiceController::pdf()`, and add `rejectIfDraft($id)` to `OrderController::destroy()`.

### AUTH-17. Validation schema gaps in `HotelValidation`, `CouponValidation`, `RoomValidation`, `SurchargeValidation`, and `Validator::validateAfter()`
- Severity: medium
- Category: validation
- Location: vielimousine-child/inc/src/Validation/Schemas/HotelValidation.php:11,38, vielimousine-child/inc/src/Validation/Schemas/CouponValidation.php:8-49, vielimousine-child/inc/src/Validation/Schemas/RoomValidation.php:8-58, vielimousine-child/inc/src/Validation/Schemas/SurchargeValidation.php:8-40, vielimousine-child/inc/src/Support/Validator.php:326-341
- Problem: Multiple validation schemas have concrete rule gaps:
  1. `HotelValidation::createRules()` and `updateRules()` define `'breakfast_type' => 'string|in:buffet,breakfast'` without `nullable`, causing a 422 error whenever a form submits `"breakfast_type": ""`.
  2. Unlike `CouponBulkValidation`, single-coupon `CouponValidation::createRules()` and `updateRules()` lack cross-validation to cap `percentage` coupons at `<= 100`, do not validate `valid_to >= valid_from` or array elements (`hotel_ids.*`, `room_ids.*`, `booking_types.*`), and allow client-injected `created_by` on creation.
  3. `RoomValidation` does not enforce `max_adults >= included_adults`, and `SurchargeValidation` does not enforce `age_to >= age_from` or `child_index_max >= child_index_min`.
  4. `Validator::validateAfter()` passes `$param` directly to `strtotime($param)` without looking up `$this->data[$param]` and returns `true` when `strtotime($param)` is `false`, making field-referenced `after:` rules a no-op.
- Failure scenario: An admin creates a coupon via `POST /wp-json/vie/v1/coupons` with `{"code": "SALE", "type": "percentage", "value": 250, "valid_from": "2026-12-10", "valid_to": "2026-12-01"}`. `CouponController::store()` accepts the 250% discount and inverted date range without error.
- Suggested fix: Add `nullable` to `breakfast_type` in `HotelValidation`; apply `CouponBulkValidation`'s percentage/date/element checks and server-side `created_by` to `CouponValidation`/`CouponController`; add cross-field range checks to `RoomValidation` and `SurchargeValidation`; and resolve `$this->getNestedValue($this->data, $param)` in `Validator::validateAfter()`.

### AUTH-18. `PricingMatrixController::index()` has no date-range cap or `date_from <= date_to` validation, and `AuthSettings::refreshCookiePath()` hardcodes `/wp-json/`
- Severity: low
- Category: validation
- Location: vielimousine-child/inc/src/Http/Controllers/PricingMatrixController.php:14-44, vielimousine-child/inc/src/Service/Settings/AuthSettings.php:63-66
- Problem: First, unlike `ReportsController` and `PublicRoomPriceController`, `PricingMatrixController::index()` checks only the `YYYY-MM-DD` regex on `date_from` and `date_to` without verifying `date_from <= date_to` or bounding the date span, allowing a single request to load unbounded multi-year rows from three pricing tables at once. Second, `AuthSettings::refreshCookiePath()` hardcodes `'/wp-json/' . VIE_API_NAMESPACE . '/auth/'` instead of deriving the path from `rest_url()`, which breaks refresh cookie scoping if WordPress is hosted in a subdirectory.
- Failure scenario: Calling `GET /wp-json/vie/v1/pricing/matrix?date_from=2000-01-01&date_to=2099-12-31` executes three unpaginated `findAllInDateRange()` queries across the entire tables; or deploying the site under `https://example.com/booking/` causes the browser not to send the `vie_refresh` cookie (scoped to `/wp-json/...`) to `/booking/wp-json/vie/v1/auth/refresh`.
- Suggested fix: Enforce `$dateFrom <= $dateTo` and a maximum range (e.g. 366 days) in `PricingMatrixController::index()`, and compute `refreshCookiePath()` via `wp_parse_url(rest_url(VIE_API_NAMESPACE . '/auth/'), PHP_URL_PATH)`.

## Summary

| Severity | Count |
|---|---|
| high | 8 |
| medium | 9 |
| low | 1 |
| **Total** | **18** |
