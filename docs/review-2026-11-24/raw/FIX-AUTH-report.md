# Fix Report: FIX-AUTH

## Summary by Finding ID

- **AUTH-1** — **PARTIAL** (owned `Validator.php` + owned non-entity validation schemas **FIXED**; unowned domain validation schemas listed under **Blocked / handoff** below)
  - `vielimousine-child/inc/src/Support/Validator.php` (`run`, `hasNestedKey`): when a rule contains `nullable` and `$value === null || $value === ''`, checks `$this->hasNestedKey($this->data, $field)` and records `null` into `$this->validated` via `setNestedValue($this->validated, $field, null)` before `continue`. Absent keys (and child rules under an explicitly `null` parent array) remain omitted from `validated()`. Verified `AbstractRepository::update()` (`$wpdb->update`) and `OrderRepository::updateIfStatus()` emit SQL `NULL` literals when values are `null`.
  - `vielimousine-child/inc/src/Validation/Schemas/UserValidation.php` (`updateRules`): dropped `nullable|` from `email`, `display_name`, `role`, and `password` (`wp_users` columns are `NOT NULL`; omitted/`null` keys still skip via `!$isRequired && $value === null`, while `""` now returns 422 instead of pretending to clear).
  - `vielimousine-child/inc/src/Validation/Schemas/LoginValidation.php` (`rules`): dropped `nullable|` from boolean flag `remember`.
  - Audited `ActivityLogValidation`, `TokenValidation`, and `MediaValidation`: all `nullable` rules map to `DEFAULT NULL` columns (`vie_activity_log`, `vie_token`) or `MediaService::updateMeta()` `(string)` casts that safely clear `_wp_attachment_image_alt` / `post_excerpt`.

- **AUTH-4** — **FIXED**
  - `vielimousine-child/inc/src/Service/Auth/RoleInstaller.php` (`VERSION`, `OPTION_VERSION`, `install`): added `VERSION = '1.0.0'` and `OPTION_VERSION = 'vie_roles_version'`, documented bumping `VERSION` whenever capabilities or obsolete-role migrations change, returned early in `install()` when `get_option('vie_roles_version', '') === self::VERSION` unless forced, and stamped `update_option('vie_roles_version', self::VERSION, true)` (autoloaded, zero extra per-request queries) after installation. Accepted `mixed $force = false` and checked `doing_action('after_switch_theme')` / non-empty `$old_name` string argument so `[RoleInstaller::class, 'install']` hooked on `after_switch_theme` in `Plugin.php` forces re-installation without a `strict_types` `TypeError` and without editing `Plugin.php`.

- **AUTH-10** — **FIXED**
  - `vielimousine-child/inc/src/Service/Auth/AuthService.php` (`__construct`, `login`, `refresh`, `me`, `isAuthorizedStaff`): restricted `login()`, `refresh()`, and `me()` to users holding at least one `vie_*` capability or the `administrator` role/capability (`InvalidCredentialsException` on login -> 401; `InvalidTokenException('insufficient_role')` + `revokeAllForUser` on refresh -> 401; `revokeAllForUser` on `user_deleted`).
  - `vielimousine-child/inc/src/Service/Auth/TokenService.php` (`__construct`, `registerHooks`, `onPasswordReset`, `onWpSetPassword`, `onProfileUpdate`, `onSetUserRole`, `onDeleteUser`, `revokeAllForUser`): registered WordPress user-lifecycle hooks (`password_reset`, `after_password_reset`, `wp_set_password`, `profile_update` when password hash/input changed, `set_user_role`, `delete_user`) idempotently from inside the Auth service classes (invoked from `RoleInstaller::install()`, `TokenService::__construct()`, and `AuthService::__construct()`, without editing `Plugin.php`). Made `revokeAllForUser(int $userId, string $reason)` fire `HookRegistry::TOKEN_REVOKED` and record an audit log entry (`tokens_revoked_all`) when active tokens are revoked.
  - `vielimousine-child/inc/src/Http/Controllers/UserController.php` (`update`, `destroy`): explicitly invoked `TokenService::revokeAllForUser()` on `password` or `role` updates and on user deletion (idempotent alongside WP hooks).

- **AUTH-11** — **FIXED**
  - `vielimousine-child/inc/src/Http/Controllers/AuthController.php` (`login`, `refresh`, `checkUsernameRateLimit`): added synchronous fixed-window transient rate limiting on `/auth/login` per IP (`RateLimiter::check('auth_login', 10, 60)`, reusing `ClientIp::clientIp()` without modifying `ClientIp.php` or `RateLimiter.php`) and per normalized username (`vie_rl_` + `md5('auth_login_user|' . strtolower(trim($username)))`, 10 attempts / 60s with `Retry-After`, `X-RateLimit-Limit`, `X-RateLimit-Remaining` headers), plus `/auth/refresh` per IP (`RateLimiter::check('auth_refresh', 30, 60)`).

- **PAY-8** — **FIXED**
  - `vielimousine-child/inc/src/Cron/SecuritySweep.php` (`run`): replaced UTC `gmdate('Y-m-d H:i:s', time() - $window)` with `wp_date('Y-m-d H:i:s', $now - $window)` to match the site-local `current_time('mysql')` timestamps written by `ActivityLogRepository::create()`, and preserved existing unexpired block timestamps (`$existingExp <= $now`) instead of extending active 24h bans on subsequent cron runs.

## Tests Added

- `vielimousine-child/inc/tests/unit/validator-test.php` (17 assertions): nullable `""` / `null` clearing to `null`, absent keys untouched, nested/wildcard nullable handling, `null` parent array with child rules, and `UserValidation` / `LoginValidation` non-nullable optional rules.
- `vielimousine-child/inc/tests/unit/auth-role-installer-test.php` (10 assertions): initial role setup & obsolete migration, spy verification of 0 `get_role`/`add_cap`/`remove_cap`/`get_users` calls when `vie_roles_version` matches, re-run on version bump stripping rogue `vie_hotel_manager` caps, `after_switch_theme` forced re-install with string `$old_name`, and `TokenService` hook registration.
- `vielimousine-child/inc/tests/unit/auth-session-revocation-test.php` (17 assertions): subscriber rejected at `login()`, demoted user rejected at `refresh()` and `me()`, and active refresh tokens revoked on `password_reset`, `profile_update` (only when password changes, preserved on `display_name`-only update), `set_user_role`, `delete_user`, and `UserController::update` / `destroy`.
- `vielimousine-child/inc/tests/unit/auth-rate-limit-and-sweep-test.php` (15 assertions): `/auth/login` per-IP (10/60s via `ClientIp` trusted proxy) and per-username (10/60s across distributed IPs), `/auth/refresh` per-IP (30/60s), fixed-window `Retry-After` non-extension, and `SecuritySweep` `Asia/Ho_Chi_Minh` (+07:00) 1h-old vs 5m-old local rows plus non-extending active bans.

## Verification Tails

### `php -l` on all 13 changed/added PHP files
```text
No syntax errors detected in vielimousine-child/inc/src/Support/Validator.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/UserValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/LoginValidation.php
No syntax errors detected in vielimousine-child/inc/src/Service/Auth/RoleInstaller.php
No syntax errors detected in vielimousine-child/inc/src/Service/Auth/TokenService.php
No syntax errors detected in vielimousine-child/inc/src/Service/Auth/AuthService.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/UserController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/AuthController.php
No syntax errors detected in vielimousine-child/inc/src/Cron/SecuritySweep.php
No syntax errors detected in vielimousine-child/inc/tests/unit/validator-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/auth-role-installer-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/auth-session-revocation-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/auth-rate-limit-and-sweep-test.php
```

### Unit test suite (`cd vielimousine-child && for f in inc/tests/unit/*.php; ...`)
```text
auth-rate-limit-and-sweep-test.php: --- Auth rate limit & SecuritySweep: 15 passed, 0 failed ---
auth-role-installer-test.php: --- Auth RoleInstaller: 10 passed, 0 failed ---
auth-session-revocation-test.php: --- Auth session & role restriction: 17 passed, 0 failed ---
backup-restore-and-repo-update-test.php:   thrown in /Users/danhtrongit/Projects/vielimousine/vielimousine-child/inc/src/Schema/SepayWebhookEventSchema.php on line 10
booking-quote-domain-test.php: --- Booking quote domain: 100 passed, 0 failed ---
booking-quote-integration-test.php: --- Booking quote integration: 34 passed, 0 failed ---
booking-quote-payment-storage-test.php: --- Booking quote payment storage: 16 passed, 0 failed ---
booking-quote-payment-test.php: --- Booking quote payments: 23 passed, 0 failed ---
booking-quote-pricing-test.php: --- Booking quote pricing: 18 passed, 0 failed ---
booking-quote-workflow-test.php: --- Booking quote workflow: 26 passed, 0 failed ---
child-policy-test.php: --- ChildPolicy: 5 passed, 0 failed ---
coupon-bulk-test.php: --- Coupon bulk: 16 passed, 0 failed ---
hotel-fixes-test.php: --- Hotel & room fixes: 20 passed, 0 failed ---
invoice-numbering-and-vat-test.php:   thrown in /Users/danhtrongit/Projects/vielimousine/vielimousine-child/inc/src/Repository/OrderRepository.php on line 186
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

*(Note on unrelated in-progress concurrent worker test files: `backup-restore-and-repo-update-test.php` fails on `BackupRepoTestWpdb` vs `\wpdb` typehint in `SepayWebhookEventSchema::install`; `invoice-numbering-and-vat-test.php` fails on unstubbed `user_can()` in `OrderRepository::canUserViewOrder`; `order-lifecycle-and-customer-test.php` fails inside its SQLite `OrderLifecycleSqliteWpdb` stub during `OrderService::loadPayments`. None touch our owned Auth/Validator/SecuritySweep files.)*

## Blocked / Handoff

### AUTH-1 Schema Audit: Unowned `Validation/Schemas/*.php` rules marked `nullable` that map to `NOT NULL` DB columns or `array_key_exists` bulk writers

Because `Validator::run()` now emits `$field => null` into `validated()` when a `nullable` field is explicitly present as `null` or `""` (whereas non-`required`, non-`nullable` rules still skip `null` and omit the key without error, and reject `""` with 422), **drop `nullable|` ONLY on the `NOT NULL` / bulk-value fields listed below** (keep `nullable|` on all `DEFAULT NULL` columns so clearing works):

1. **`HotelValidation.php` (`vie_hotel` — `HotelSchema.php`)**:
   - **Drop `nullable|` in both `createRules()` and `updateRules()`**: `default_checkin`, `default_checkout`, `default_ticket_price`, `ticket_free_children_count`, `ticket_free_children_max_age`, `is_active`, `sort_order` (all `NOT NULL` in `HotelSchema`; sending `{"sort_order": null}` to `PUT /hotels/{id}` will then omit `sort_order` instead of issuing `SET sort_order = NULL`).
   - **Drop `nullable|` in `updateRules()` only**: `post_id`, `name`, `slug` (`NOT NULL` in `HotelSchema`; `createRules()` is safe because `HotelController::store` auto-creates `post_id` when `empty($clean['post_id'])` and `HotelRepository::create` auto-generates `slug` when `empty($data['slug'])`, whereas `update()` does neither).
   - *(Keep `nullable|` on `description`, `address`, `city`, `contact_phone`, `contact_email`, `star_rating`, `pricing_policy`, `cancellation_policy`, `thumbnail_id`, `gallery` — all `DEFAULT NULL`.)*

2. **`RoomValidation.php` (`vie_room` — `RoomSchema.php`)**:
   - **Drop `nullable|` in `createRules()`**: `free_children_max_age`, `is_active`, `sort_order` (`NOT NULL` with defaults).
   - **Drop `nullable|` in `updateRules()`**: `hotel_id`, `name`, `included_adults`, `max_adults`, `max_children`, `base_price`, `extra_adult_price`, `free_children_count`, `free_children_max_age`, `is_active`, `sort_order` (all `NOT NULL`).
   - *(Keep `nullable|` on `description`, `area`, `bed_type`, `bed_count`, `view`, `floor`, `amenities`, `thumbnail_id`, `gallery` — all `DEFAULT NULL`.)*

3. **`RoomPriceValidation.php` (`vie_room_price` — `RoomPriceSchema.php`)**:
   - **Drop `nullable|` in `createRules()`**: `is_active`, `source` (`NOT NULL`).
   - **Drop `nullable|` in `updateRules()`**: `room_id`, `date`, `price`, `extra_adult_price`, `stock`, `is_active`, `source` (all 7 columns in `vie_room_price` are `NOT NULL`).

4. **`RoomPriceBulkValidation.php` (`RoomPriceBulkService::bulkUpsert`)**:
   - **CRITICAL — Drop `nullable|` on `values.price`, `values.extra_adult_price`, `values.stock`, `values.is_active`, `values.source`** (or change `array_key_exists(..., $values)` to `isset($values[...])` in `RoomPriceBulkService::bulkUpsert`): `bulkUpsert` checks `array_key_exists('price', $values)` and casts `(int) $values['price']`, so if a client sends `{"values": {"stock": 5, "price": null}}`, keeping `nullable` on `values.price` would overwrite prices to `0`! *(Keep `nullable|` on `scope.weekdays`.)*

5. **`SurchargeValidation.php` (`vie_surcharge` — `SurchargeSchema.php`)**:
   - **Drop `nullable|` in `createRules()`**: `child_index_min`, `is_free`, `sort_order`, `is_active` (`NOT NULL`).
   - **Drop `nullable|` in `updateRules()`**: `room_id`, `guest_type`, `label`, `age_from`, `age_to`, `child_index_min`, `amount`, `is_free`, `sort_order`, `is_active` (all `NOT NULL`).
   - *(Keep `nullable|` on `child_index_max` — `DEFAULT NULL`.)*

6. **`SurchargePriceValidation.php` & `SurchargePriceBulkValidation.php` (`vie_surcharge_price`)**:
   - `SurchargePriceValidation`: **drop `nullable|`** on `is_active` in `createRules()`, and on `surcharge_id`, `date`, `amount`, `is_active` in `updateRules()` (all `NOT NULL`).
   - `SurchargePriceBulkValidation`: **drop `nullable|`** on `values.amount`, `values.is_active` (`SurchargePriceBulkService::bulkUpsert` uses `array_key_exists` + `(int)` cast). *(Keep `nullable|` on `scope.weekdays`.)*

7. **`TicketPriceValidation.php` & `TicketPriceBulkValidation.php` (`vie_ticket_price`)**:
   - `TicketPriceValidation`: **drop `nullable|`** on `route_id`, `is_active` in `createRules()`, and on `hotel_id`, `route_id`, `date`, `ticket_price`, `is_active` in `updateRules()` (all `NOT NULL`).
   - `TicketPriceBulkValidation`: **drop `nullable|`** on `values.ticket_price`, `values.is_active` (`TicketPriceBulkService::bulkUpsert` uses `array_key_exists` + `(int)` cast). *(Keep `nullable|` on `scope.weekdays`; `scope.route_id` uses `?? 0` so safe either way.)*

8. **`CustomerValidation.php` (`vie_customer` — `CustomerSchema.php`)**:
   - **Drop `nullable|` in `updateRules()`**: `phone`, `name` (`NOT NULL`).
   - *(Keep `nullable|` on `email`, `note`, `vat_company_name`, `vat_tax_code`, `vat_address`, `vat_email` — all `DEFAULT NULL`.)*

9. **`CouponValidation.php` & `CouponBulkValidation.php` (`vie_coupon` — `CouponSchema.php`)**:
   - `CouponValidation`: **drop `nullable|`** on `min_order`, `is_active`, `sales_only` in `createRules()`, and on `code`, `type`, `value`, `min_order`, `is_active`, `sales_only` in `updateRules()` (`NOT NULL`). *(Keep `nullable|` on `description`, `max_discount`, `usage_limit`, `usage_limit_per_user`, `valid_from`, `valid_to`, `hotel_ids`, `room_ids`, `booking_types`, `created_by` — all `DEFAULT NULL`.)*
   - `CouponBulkValidation`: **drop `nullable|`** on `template.is_active` and `template.sales_only` (`CouponBulkService::buildSharedColumns` lines 158–163 uses `array_key_exists('is_active', $template) ? ((bool) $template['is_active'] ? '1' : '0') : '1'`, so `is_active: null` would evaluate to `'0'` instead of default `'1'`!). Note: `inc/tests/unit/coupon-bulk-test.php:57` asserts the exact string of `rules()['random_length']`, and `CouponBulkService` handles `random_length`/`min_order` via `??`, so leave `random_length` unchanged unless updating that test assertion.

10. **`OrderValidation.php` & `OrderItemValidation.php` (`vie_order`, `vie_order_item`)**:
    - `OrderValidation::updateRules()`: **drop `nullable|`** on `customer_phone`, `customer_name`, `partner_payment_status`, `cost_total`, `profit_total` (all `NOT NULL` in `OrderSchema`). *(Keep `nullable|` on `customer_email`, `customer_vat`, `sales_user_id`, `customer_note`, `internal_note`, `pickup`, `dropoff`, `voucher_code` — all `DEFAULT NULL`.)*
    - `OrderValidation::createRules()` (currently unused by routes): `children`, `subtotal`, `discount`, `tax`, `total`, `cost_total`, `profit_total`, `currency`, `payment_status`, `partner_payment_status`, `status` are `NOT NULL`.
    - `OrderItemValidation` (currently unused by routes — `/order-items` is read-only): `children`, `room_subtotal`, `extra_adult_total`, `child_surcharge_total`, `ticket_count`, `ticket_subtotal`, `line_discount`, `line_total`, `cost_total`, `profit_total` (plus `name`, `quantity`, `status` in `updateRules`) are `NOT NULL`.
    - *(Already verified safe as-is: `OrderCreateValidation`, `PublicOrderValidation`, `OrderDraftValidation`, `PaymentEntryValidation`, `CouponUsageValidation`, `CouponValidateValidation`, `BookingQuoteValidation`, `QuoteInquiryValidation`, `QuoteValidation` — all either map to `DEFAULT NULL` columns or read via `isset`/`??` in DTOs/services.)*
