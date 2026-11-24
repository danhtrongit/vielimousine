# FIX-PRICING Report

## Per-ID Status

| ID | Status | Summary |
| --- | --- | --- |
| PRC-5 | PARTIAL (engine FIXED; caller wiring in handoff) | Added `bool $enforceActive = false` to `PriceCalculator::quote()` returning `requires_quote = true` with `"Phòng tạm ngưng bán"` when room or hotel `is_active` is false; enforced `requires_quote = true` on all paths when `$isCombo && $ticket->ticketPrice() <= 0`. Wiring `$enforceActive = true` in non-owned `QuoteController` and `OrderService`/`PublicOrderController` is listed under Blocked / handoff. |
| PRC-7 | FIXED | Kept `ChildPolicy::__construct` 3-parameter contract intact (`child-policy-test.php` + `cases.php`). Added per-room round-robin `childIndex` splitting in `PriceCalculator::splitPayableChildrenAcrossRooms()` so payable child indices restart at 1 per room; updated `SurchargeCalculator` (`evaluateUnmatched()`, `requiresQuote()`, `messages()`) to flag `requires_quote` when rules exist for a room and a payable non-free child matches no active rule. |
| PRC-10 | FIXED (scoped; coupon-delete excluded per task) | Added `RoomDeleteService` + `RoomInUseException`, wired `RoomController::destroy()` to block active orders (`409 room_in_use`) and cascade-delete `vie_room_price`, `vie_surcharge_price`, `vie_surcharge`, and `vie_room` in a transaction with activity logging. Updated `SurchargeController::destroy()` to delete `vie_surcharge_price` + `vie_surcharge` in a transaction. (`CouponController::destroy` excluded per task assignment.) |
| PRC-11 | FIXED | Updated `HotelSyncService::createPost()` to accept `bool $isActive = true` (`publish` vs `draft`); updated `HotelController::store()` to pass `$isActive` and call `$sync->pushToPost($hotel)` after `$repo->create()`; updated `HotelSyncService::pushToPost()` to call `delete_post_thumbnail($postId)` when `thumbnail_id` key is present and empty; updated `HotelSyncService::pullFromPost()` to set `thumbnail_id` to `null` when `_thumbnail_id` is empty/0. |
| ORD-15 | FIXED | Added `HotelSyncService::runWithoutSync(callable)` loop-guard helper; updated `HotelDeleteService::delete()` after `COMMIT` to trash linked WP post (`wp_trash_post`) inside `runWithoutSync()` and log `trash_wp_post` to `ActivityLogRepository`, preventing post resurrection on save or `backfillAll()`. |
| AUTH-13 / PRC-6 | FIXED | Added `RoomPriceRepository::findActiveForRoomsInDateRange()` (`WHERE room_id IN (...) AND date BETWEEN %s AND %s AND is_active = 1 ORDER BY date ASC, room_id ASC LIMIT %d`); updated `PublicRoomPriceController::index()` to enforce `RateLimiter::check('public_room_prices', 60, 60)`, strict `Y-m-d` parsing, `$toTs < $fromTs` rejection (`422 invalid_date_range`), `MAX_ROOMS = 20` cap (`422 too_many_rooms`), active room + active hotel check, and direct SQL lookup without 500-row pagination truncation. |

## What Changed (`file:function`)

- `vielimousine-child/inc/src/Service/Pricing/PriceCalculator.php`: `quote()`, `splitPayableChildrenAcrossRooms()`
- `vielimousine-child/inc/src/Service/Pricing/SurchargeCalculator.php`: `__construct()`, `requiresQuote()`, `messages()`, `evaluateUnmatched()`
- `vielimousine-child/inc/src/Service/Hotel/HotelSyncService.php`: `runWithoutSync()`, `createPost()`, `pushToPost()`, `pullFromPost()`
- `vielimousine-child/inc/src/Service/Hotel/HotelDeleteService.php`: `__construct()`, `delete()`
- `vielimousine-child/inc/src/Service/Hotel/RoomDeleteService.php`: `delete()`, `execOrFail()` (new)
- `vielimousine-child/inc/src/Service/Hotel/RoomInUseException.php`: class definition (new)
- `vielimousine-child/inc/src/Http/Controllers/HotelController.php`: `store()`
- `vielimousine-child/inc/src/Http/Controllers/RoomController.php`: `destroy()`
- `vielimousine-child/inc/src/Http/Controllers/SurchargeController.php`: `destroy()`
- `vielimousine-child/inc/src/Http/Controllers/PublicRoomPriceController.php`: `index()`
- `vielimousine-child/inc/src/Repository/RoomPriceRepository.php`: `findActiveForRoomsInDateRange()`

## Tests Added

- `vielimousine-child/inc/tests/unit/pricing-fixes-test.php` (20 assertions): covers PRC-5 (inactive room/hotel with `enforceActive=true` vs `false`, 0-VND combo ticket on staff and public paths), PRC-7 (2 rooms with ages 7/8/9 and rules idx 1..2, uncovered child age -> `requires_quote`, explicit `is_free=1` rule, room with no surcharge rules), and AUTH-13/PRC-6 (20 rooms x 60 days = 1,200 rows returning all 60 dates for room 15, inverted date range, >20 rooms cap, inactive room/hotel filtering, 60/60s rate limit).
- `vielimousine-child/inc/tests/unit/hotel-fixes-test.php` (20 assertions): covers PRC-11 (`store()` with `is_active=false` creating `draft` WP post + `hotel_address` + `_thumbnail_id`, bidirectional thumbnail removal via `delete_post_thumbnail` and `null`), ORD-15 (`HotelDeleteService::delete()` trashing WP post inside `runWithoutSync` without `save_post` resurrection, `trash_wp_post` audit log, `backfillAll()` non-resurrection), and PRC-10 (`RoomController::destroy()` 409 `room_in_use` on active order, full cascade delete once cancelled, `SurchargeController::destroy()` cascading `vie_surcharge_price`).

## Verification Tails

### `php -l`
```text
No syntax errors detected in vielimousine-child/inc/src/Service/Pricing/PriceCalculator.php
No syntax errors detected in vielimousine-child/inc/src/Service/Pricing/SurchargeCalculator.php
No syntax errors detected in vielimousine-child/inc/src/Service/Hotel/HotelSyncService.php
No syntax errors detected in vielimousine-child/inc/src/Service/Hotel/HotelDeleteService.php
No syntax errors detected in vielimousine-child/inc/src/Service/Hotel/RoomDeleteService.php
No syntax errors detected in vielimousine-child/inc/src/Service/Hotel/RoomInUseException.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/HotelController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/RoomController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/SurchargeController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/PublicRoomPriceController.php
No syntax errors detected in vielimousine-child/inc/src/Repository/RoomPriceRepository.php
No syntax errors detected in vielimousine-child/inc/tests/unit/pricing-fixes-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/hotel-fixes-test.php
```

### Unit test suite (`inc/tests/unit/*.php`)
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
*(Note: `order-lifecycle-and-customer-test.php` is a concurrent worker's new test for ORD-1/ORD-14 unrelated to FIX-PRICING owned files.)*

## Blocked / Handoff

1. **PRC-5 caller wiring (non-owned files)**:
   - `vielimousine-child/inc/src/Http/Controllers/QuoteController.php:42` (`QuoteController::quote()`): pass `$enforceActive = !(current_user_can('vie_create_orders') || current_user_can('vie_create_booking_quotes'))` (true for public visitors, false for authenticated staff using `/quote` in admin-app) as the 3rd argument: `$calc->quote($req, true, $enforceActive)`.
   - `vielimousine-child/inc/src/Service/Order/OrderService.php:65` (`OrderService::create()`) / `PublicOrderController.php:66`: pass `$enforceActive = true` on public order creation (e.g. `bool $enforceActive = false` parameter on `OrderService::create()` set `true` in `PublicOrderController::create()`, or `!current_user_can('vie_create_orders')`), calling `$this->priceCalc->quote($qr, false, $enforceActive)`.
2. **PRC-10 coupon part**: `CouponController::destroy()` was explicitly excluded from FIX-PRICING scope and belongs to the coupon fix package.
