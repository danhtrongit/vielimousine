# CHECK-AUTH

| ID | verdict | note |
|---|---|---|
| AUTH-1 | PARTIAL | Validator now writes null for present nullable keys (absent keys untouched, tested). Owned schemas (User, Login, Activity, Token, Media) OK. NOT-NULL columns still carrying `nullable` in other schemas are a live regression window: explicit null/"" on update now reaches the DB. See list below. |
| AUTH-4 | FIXED | VERSION gate + `vie_roles_version` autoloaded option; fresh install (option empty) and version bump both run full install; `after_switch_theme` (string arg) forces reinstall; hooks registered before gate. Caveat: gate skips recreating a manually deleted role until VERSION bump. |
| AUTH-10 | FIXED | login/refresh/me reject users without any vie_* cap or administrator. vie_sales and vie_hotel_manager both hold vie_* caps (RoleInstaller defines only these two staff roles) so neither is locked out. Hooks (password_reset, after_password_reset, wp_set_password, profile_update on pass change, set_user_role, delete_user) plus explicit calls in UserController update/destroy fire revokeAllForUser. |
| AUTH-11 | FIXED (minor design note) | Per-IP 10/60s via RateLimiter (ClientIp trusted helper), refresh 30/60s, Vietnamese 429 + Retry-After. Single typo is fine. |
| PAY-8 | FIXED | `wp_date()` is site-local, same basis as `current_time('mysql')` in ActivityLogRepository::create. Active bans no longer extended. Correct. |

## New issues
- MEDIUM AuthController.php `checkUsernameRateLimit`: keyed by username only (not IP+username) and counts successful logins too. Anyone can send 10 bad requests/min for "admin" and lock the real admin out of login for the window (sustained DoS). Fix: key `md5(ip|username)` (or count failures only, via a separate lower-threshold counter keyed per ip+username and incremented only on InvalidCredentialsException).
- LOW TokenService::onWpSetPassword: WP 6.8+ rehashes passwords via wp_set_password during login, so a user's other sessions are revoked once after upgrade. Harmless, just noted.
- MEDIUM (blocked, handoff) AUTH-1 follow-ups. I re-derived the list from DDL (all match FIX-AUTH-report "Blocked / Handoff" sections 1-10). Files still needing `nullable|` dropped (rule -> NOT NULL column):
  - HotelValidation: create+update default_checkin, default_checkout, default_ticket_price, ticket_free_children_count, ticket_free_children_max_age, is_active, sort_order; update also post_id, name, slug.
  - RoomValidation: create free_children_max_age, is_active, sort_order; update hotel_id, name, included_adults, max_adults, max_children, base_price, extra_adult_price, free_children_count, free_children_max_age, is_active, sort_order.
  - RoomPriceValidation: create is_active, source; update room_id, date, price, extra_adult_price, stock, is_active, source.
  - RoomPriceBulkValidation values.price/extra_adult_price/stock/is_active/source (array_key_exists + (int) null->0 would zero prices: HIGH if hit).
  - SurchargeValidation: create child_index_min, is_free, sort_order, is_active; update room_id, guest_type, label, age_from, age_to, child_index_min, amount, is_free, sort_order, is_active (keep child_index_max).
  - SurchargePriceValidation: create is_active; update surcharge_id, date, amount, is_active. SurchargePriceBulkValidation values.amount/is_active.
  - TicketPriceValidation: create route_id, is_active; update hotel_id, route_id, date, ticket_price, is_active. TicketPriceBulkValidation values.ticket_price/is_active.
  - CustomerValidation update: phone, name.
  - CouponValidation: create min_order, is_active, sales_only; update code, type, value, min_order, is_active, sales_only. CouponBulkValidation template.is_active/sales_only (null -> '0' instead of default 1).
  - OrderValidation update: customer_phone, customer_name, partner_payment_status, cost_total, profit_total (create/OrderItem rules unused by routes).
  - Safe: OrderDraft (service uses ??), BookingQuote (own normalize), PublicOrder, OrderCreate, PaymentEntry, Quote*, Coupon usage/validate.

## Edits made
None.

## Commands
- php -l on all owned changed/new files: clean.
- Unit suite: all 26 files pass, 0 failures (auth-rate-limit-and-sweep 15, auth-role-installer 10, auth-session-revocation 17, validator 17; earlier reported failures in other workers' tests now pass).
