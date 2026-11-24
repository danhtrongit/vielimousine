# Fix Report: FIX-AUTH2

## Summary by Finding ID

- **AUTH-1 (follow-up — Hotel, Room, RoomPrice, RoomPriceBulk, Surcharge, SurchargePrice, SurchargePriceBulk, TicketPrice, TicketPriceBulk schemas)** — **FIXED** (for all 9 owned schemas; `Customer*`, `Order*`, `Coupon*` schemas left untouched per ownership boundary)
  - `vielimousine-child/inc/src/Validation/Schemas/HotelValidation.php` (`createRules`, `updateRules`): verified against `HotelSchema` (`vie_hotel`). Dropped `nullable|` in both `createRules()` and `updateRules()` on `default_checkin`, `default_checkout` (with `min:1`), `default_ticket_price`, `ticket_free_children_count`, `ticket_free_children_max_age`, `is_active`, and `sort_order`. Dropped `nullable|` in `updateRules()` on `post_id`, `name` (`min:1`), and `slug` (`min:1`) while keeping `post_id`/`slug` nullable in `createRules()` where `HotelController::store()` / `HotelRepository::create()` auto-populate them when empty. Kept `nullable|` on all `DEFAULT NULL` columns (`description`, `address`, `city`, `contact_phone`, `contact_email`, `star_rating`, `pricing_policy`, `cancellation_policy`, `thumbnail_id`, `gallery`).
  - `vielimousine-child/inc/src/Validation/Schemas/RoomValidation.php` (`createRules`, `updateRules`): verified against `RoomSchema` (`vie_room`). Dropped `nullable|` in `createRules()` on `free_children_max_age`, `is_active`, `sort_order`, and in `updateRules()` on `hotel_id`, `name` (`min:1`), `included_adults`, `max_adults`, `max_children`, `base_price`, `extra_adult_price`, `free_children_count`, `free_children_max_age`, `is_active`, `sort_order`. Kept `nullable|` on `DEFAULT NULL` columns (`description`, `area`, `bed_type`, `bed_count`, `view`, `floor`, `amenities`, `thumbnail_id`, `gallery`).
  - `vielimousine-child/inc/src/Validation/Schemas/RoomPriceValidation.php` (`createRules`, `updateRules`): verified against `RoomPriceSchema` (`vie_room_price`, all 7 domain columns `NOT NULL`). Dropped `nullable|` on `is_active`, `source` (`min:1`) in `createRules()` and on `room_id`, `date`, `price`, `extra_adult_price`, `stock`, `is_active`, `source` (`min:1`) in `updateRules()`.
  - `vielimousine-child/inc/src/Validation/Schemas/RoomPriceBulkValidation.php` (`rules`, `crossValidate`): dropped `nullable|` on `values.price`, `values.extra_adult_price`, `values.stock`, `values.is_active`, and `values.source` (keeping `scope.weekdays` nullable). Additionally hardened `crossValidate()` to reject `null` / `''` on any present `values.*` key with a field-level `validation_error` (`values.<key>`) because `Validator::run()` copies the parent `'values' => 'required|array'` array wholesale before skipping `null` child leaves — preventing `values.price = null` from ever reaching `RoomPriceBulkService::bulkUpsert()` (`array_key_exists` + `(int) null -> 0`).
  - `vielimousine-child/inc/src/Validation/Schemas/SurchargeValidation.php` (`createRules`, `updateRules`): verified against `SurchargeSchema` (`vie_surcharge`). Dropped `nullable|` on `child_index_min`, `is_free`, `sort_order`, `is_active` in `createRules()`, and on `room_id`, `guest_type`, `label` (`min:1`), `age_from`, `age_to`, `child_index_min`, `amount`, `is_free`, `sort_order`, `is_active` in `updateRules()`. Kept `nullable|` on `child_index_max` (`DEFAULT NULL`).
  - `vielimousine-child/inc/src/Validation/Schemas/SurchargePriceValidation.php` (`createRules`, `updateRules`) & `SurchargePriceBulkValidation.php` (`rules`, `crossValidate`): verified against `SurchargePriceSchema` (`vie_surcharge_price`). Dropped `nullable|` on `is_active` (`createRules`) and `surcharge_id`, `date`, `amount`, `is_active` (`updateRules`), and on `values.amount`, `values.is_active` in `SurchargePriceBulkValidation::rules()` plus rejected `null` / `''` in `crossValidate()`.
  - `vielimousine-child/inc/src/Validation/Schemas/TicketPriceValidation.php` (`createRules`, `updateRules`) & `TicketPriceBulkValidation.php` (`rules`, `crossValidate`): verified against `TicketPriceSchema` (`vie_ticket_price`). Dropped `nullable|` on `route_id`, `is_active` (`createRules`) and `hotel_id`, `route_id`, `date`, `ticket_price`, `is_active` (`updateRules`), and on `values.ticket_price`, `values.is_active` in `TicketPriceBulkValidation::rules()` plus rejected `null` / `''` in `crossValidate()`.

- **AUTH-11 (CHECK-AUTH medium — login username lockout DoS)** — **FIXED**
  - `vielimousine-child/inc/src/Http/Controllers/AuthController.php` (`login`, `checkLoginFailureLimit`, `recordLoginFailure`, `clearLoginFailures`, `loginFailureKey`, `normalizeUsername`):
    - Kept the separate per-IP cap (`RateLimiter::check('auth_login', 10, 60)` using trusted `ClientIp::clientIp()`).
    - Replaced the global username-only counter (`checkUsernameRateLimit`) with a failure-only limiter keyed on `vie_rl_` + `md5('auth_login_fail|' . $ip . '|' . $normalizedUsername)` (`LOGIN_USER_FAIL_MAX_ATTEMPTS = 5`, `LOGIN_USER_FAIL_WINDOW_SECONDS = 60`).
    - Pre-auth check (`checkLoginFailureLimit`) blocks `(ip, username)` with HTTP 429, Vietnamese message (`Bạn thao tác quá nhanh. Vui lòng thử lại sau <N> giây.`), and `Retry-After` / `X-RateLimit-Limit` / `X-RateLimit-Remaining` headers without extending the fixed window.
    - Increments (`recordLoginFailure`) ONLY inside `catch (InvalidCredentialsException)`.
    - Resets (`clearLoginFailures` via `delete_transient` when present) on successful login for both the submitted identifier and resolved `user.username`.

## Tests Added / Extended

- `vielimousine-child/inc/tests/unit/auth-rate-limit-and-sweep-test.php` (20 assertions):
  - Per-IP cap (`10/60s` via `ClientIp` trusted proxy) + non-extending `Retry-After` + window reset.
  - Per-`(IP + normalized username)` failure cap (`5/60s`): 5 failed attempts return 401, 6th returns 429 with Vietnamese message + `Retry-After`, while another username on the same IP below the per-IP cap still reaches auth.
  - Anti-DoS: 5 attacker IPs each exhausting failures for `"admin"` get locked out on their own IPs while the real `"admin"` on a clean IP logs in with 200 OK.
  - Successful logins never increment the failure counter (8 consecutive 200 logins pass), and a successful login after 4 failures clears the `(IP, username)` failure counter.
- `vielimousine-child/inc/tests/unit/validator-test.php` (33 assertions):
  - Added 16 assertions covering `HotelValidation`, `RoomValidation`, `RoomPriceValidation`, `RoomPriceBulkValidation` (including `values.price = null` alongside `stock = 5`, `values.price = null` alone, `values.price = ""`, and valid `stock`-only bulk payload omitting `price`), `SurchargeValidation` (preserving nullable `child_index_max`), `SurchargePriceValidation`, `SurchargePriceBulkValidation`, `TicketPriceValidation`, and `TicketPriceBulkValidation`.

## Verification Tails

### `php -l` on all 12 changed PHP files
```text
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/HotelValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/RoomValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/RoomPriceValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/RoomPriceBulkValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/SurchargeValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/SurchargePriceValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/SurchargePriceBulkValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/TicketPriceValidation.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/TicketPriceBulkValidation.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/AuthController.php
No syntax errors detected in vielimousine-child/inc/tests/unit/auth-rate-limit-and-sweep-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/validator-test.php
```

### Unit test suite (`cd vielimousine-child && for f in inc/tests/unit/*.php; ...`)
```text
auth-rate-limit-and-sweep-test.php: --- Auth rate limit & SecuritySweep: 20 passed, 0 failed ---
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
validator-test.php: --- Validator: 33 passed, 0 failed ---
```

## Blocked / Handoff

- Unowned `Customer*`, `Order*`, and `Coupon*` validation schemas listed in `CHECK-AUTH.md` were intentionally not modified per task instructions (assigned to other workers).
- Latent note (already tracked as `AUTH-2` low): `Validator::run()` copies parent `array` values wholesale before running child leaf rules; `RoomPriceBulkValidation`, `SurchargePriceBulkValidation`, and `TicketPriceBulkValidation` now explicitly reject `null`/`''` leaf values in `crossValidate()`, so bulk pricing services are fully protected without touching unowned `Validator.php` or `*BulkService.php`.
