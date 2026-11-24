# PRC verification (pricing, coupons, hotel/room config)

Paths are relative to vielimousine-child/ unless noted. Intended pricing behavior was checked against inc/tests/cases.php and inc/tests/unit/*.

### PRC-1. PricingCellsService::save() overwrites untouched fields with zeros
- Verdict: ADJUSTED  · Final severity: low
- Location: inc/src/Service/Pricing/PricingCellsService.php:38-73, 90-171
- Evidence: The defect is real: omitted `price`, `stock` and `extra_adult_price` become 0 and `ON DUPLICATE KEY UPDATE` rewrites them. The only client, admin-app/src/views/pricing/UnifiedMatrixView.vue:271-297 (`setRoomPriceField`), always sends the full field set (price, extra_adult_price, stock, is_active, source) and defaults new rows from room/hotel/surcharge values. The route is limited to `vie_manage_pricing` (RestRouter.php:257-261). It is latent API-contract fragility, not a reachable data-loss path.
- Fix recipe: In `save()`, keep the set of keys present in `$fields` for each row. Group rows by key mask and build `ON DUPLICATE KEY UPDATE` only from the provided columns. For rows that do not exist yet, take `base_price`, `extra_adult_price`, `amount` and `default_ticket_price` from the entity. Test: POST `{kind:'room_price', room_id, date, fields:{stock:5}}` against an existing row and assert `price` is unchanged.
- Fix area: backend-php

### PRC-2. Per-email coupon limit: race, email optional/unnormalized, cancelled orders counted
- Verdict: ADJUSTED  · Final severity: medium
- Location: inc/src/Service/Coupon/CouponService.php:64-70, 132-155; inc/src/Validation/Schemas/PublicOrderValidation.php:14
- Evidence: `customer.email` is `nullable|email` in both PublicOrderValidation and OrderCreateValidation. A caller who omits the email skips the per-user check, and `recordUsage()` never re-checks it (CouponService.php:132-144). The `countUsageForEmail` query does not normalize email case or whitespace. The "cancelled orders still counted" part is the same root cause as ORD-9 (usage is never released on cancel), so it is DUPLICATE of ORD-9 and should be fixed there. The concurrent same-email race is real but narrow.
- Fix recipe: (a) In `CouponService::validate()` and `recordUsage()`, lowercase and trim the email. When `usage_limit_per_user > 0` and the email is empty, return the message "Mã yêu cầu email". (b) In `recordUsage()`, after `incrementUsedAtomic()` has locked the coupon row, re-count usage for that email and throw `CouponException` when the count is at or over the limit. The surrounding order transaction then rolls back. (c) Make `countUsageForEmail` join `vie_order` and exclude `cancelled`/`no_show`, together with the ORD-9 release fix. Tests: two sequential `recordUsage` calls with the same email and limit 1 (the second must throw); validate with empty email and limit 1 (must be invalid).
- Fix area: backend-php

### PRC-3. CouponService::validate() skips hotel/room/booking_type restrictions on null context and never enforces sales_only
- Verdict: CONFIRMED  · Final severity: medium
- Location: inc/src/Service/Coupon/CouponService.php:72-85; callers inc/src/Service/Order/OrderService.php:93, public-app/src/components/InlineCheckout.vue:85, admin-app/src/views/orders/OrderCreateView.vue:173
- Evidence: `sales_only` is stored (CouponSchema.php:32) but is never read in any service, so a public customer who knows a sales-only code gets the discount at checkout. Both preview clients send `room_id` and `booking_type` but not `hotel_id`. A hotel-restricted coupon therefore previews as valid and then fails at checkout. OrderService does pass the hotel, so the hotel/room/type gap is mostly a preview-versus-checkout mismatch. `sales_only` is the real money exposure.
- Fix recipe: Add a `bool $isStaff = false` parameter to `validate()`. Reject with "Mã chỉ dành cho kênh sales" when `sales_only` is set and the caller is not staff (OrderService passes `current_user_can('vie_create_order')` or the equivalent capability; the public path passes false). Resolve `hotel_id` from `room_id` inside `CouponActionController::validateCoupon` when it is missing. Treat a non-empty restriction with a null context as a failure. Test: the public validate endpoint with a sales_only coupon returns invalid; a hotel-restricted coupon with room_id only is evaluated against the room's hotel.
- Fix area: backend-php

### PRC-4. child_ticket_subtotal subtracts raw adults instead of effective adults
- Verdict: ADJUSTED  · Final severity: low
- Location: inc/src/Service/Pricing/PriceCalculator.php:62-64
- Evidence: `TicketCalculator` is built from raw `adults` and `childAges`, so a 13-year-old counts as an "over" seat and is billed at the full adult ticket. The total is correct. Only the display split (`child_ticket_subtotal` vs adult ticket in public-app/src/components/BookingWidget.vue:31,56) puts one adult ticket in the child bucket. This is cosmetic labeling. cases.php and booking-quote-pricing-test.php:199 do not cover aged-12+ children.
- Fix recipe: Compute `$childTicketSubtotal = max(0, billableSeats - guest->effectiveAdults()) * ticketPrice`. Add a unit case: adults=2, child_ages=[13] on a combo gives child_ticket_subtotal 0.
- Fix area: backend-php

### PRC-5. quote() ignores room/hotel is_active and allows a 0 VND combo ticket
- Verdict: ADJUSTED  · Final severity: medium
- Location: inc/src/Service/Pricing/PriceCalculator.php:35-36, 62, 152; inc/src/Service/Pricing/TicketCalculator.php:72-89; inc/src/Http/Controllers/HotelController.php:55
- Evidence: No `is_active` check on room or hotel exists in QuoteController, PublicOrderController or OrderService. Only the theme page filters rooms (single-hotel.php:41), so a stale page or a direct API call still prices and books an inactive room. A combo whose hotel has no ticket price configured returns `ticket_subtotal = 0` with `requires_quote=false`. The tests (cases.php `assert_ticket_positive`) show that a positive ticket is intended for combos. Staff may legitimately sell inactive rooms, so the active gate belongs on public paths.
- Fix recipe: Add a `bool $enforceActive` argument to `quote()` (true from the public quote and public order paths). Return `emptyBreakdown(..., requiresQuote: true)` with the message "Phòng tạm ngưng bán" when the room or hotel is inactive. For combos with `ticketPrice() <= 0`, return `requiresQuote: true` on every path. Test: an inactive room with price rows gives requires_quote true; a combo with no default ticket price gives requires_quote true.
- Fix area: backend-php

### PRC-6. PublicRoomPriceController::index() paginates all rooms and drops prices past 500 rows
- Verdict: DUPLICATE  · Final severity: high
- Location: inc/src/Http/Controllers/PublicRoomPriceController.php:71-97
- Evidence: Same root cause as AUTH-13 (unfiltered `RoomPriceRepository::all()` with the per_page clamp and the 5-page loop; inverted range not rejected). Duplicate of AUTH-13; fix there.
- Fix area: backend-php

### PRC-7. ChildPolicy booking-wide childIndex misaligned for multi-room; unmatched payable child charged 0
- Verdict: ADJUSTED  · Final severity: medium
- Location: inc/src/Service/Pricing/ChildPolicy.php:28-50; inc/src/Service/Pricing/SurchargeCalculator.php:31-45, 84-100
- Evidence: Sub-claim (2) is intended behavior. child-policy-test.php asserts that the charged child gets `childIndex` 1, so `child_index` is the payable order. Sub-claims (1) and (3) are real. With `numRooms>1` the booking-wide payable counter exceeds a per-room `child_index_max`, and `findRule()` returning null silently charges 0 for a non-free child. cases.php:246 (Case 11, 2 rooms) covers only free-quota scaling, not surcharge indices.
- Fix recipe: Confirm the semantics with the business: `child_index` is per room. In `PriceCalculator`, split the payable children across `numRooms` in round-robin order or by `max_children`, and restart the index in each room. In `SurchargeCalculator`, when a non-free, non-adult child matches no active rule and rules exist for the room, flag `requires_quote` (or add a message) instead of charging 0. Tests: 2 rooms with ages 7, 8, 9 and rules idx 1..2 give a charge for every child; an uncovered age gives requires_quote.
- Fix area: backend-php

### PRC-8. Missing cross-field validation on room capacities and surcharge ranges
- Verdict: DUPLICATE  · Final severity: medium
- Location: inc/src/Validation/Schemas/RoomValidation.php:14-46; inc/src/Validation/Schemas/SurchargeValidation.php:12-34
- Evidence: Same root cause as AUTH-17 item 3 (no `included_adults<=max_adults`, `age_from<=age_to` or `child_index_min<=child_index_max` check). The `guest_type=adult` rule that the calculator ignores (SurchargeCalculator.php loadRules hardcodes 'child') is an extra detail to fold into the AUTH-17 fix. Duplicate of AUTH-17.
- Fix area: backend-php

### PRC-9. Coupon CRUD cross-field validation, and coupon valid_to/valid_from timezone handling
- Verdict: ADJUSTED  · Final severity: medium
- Location: admin-app/src/views/coupons/CouponDetailView.vue:58-69; admin-app/src/views/coupons/CouponBulkView.vue:72-74; inc/src/Validation/Schemas/CouponValidation.php:8-50; inc/src/Service/Coupon/CouponService.php:46-52
- Evidence: The percentage cap, date-order and array-element checks missing from `CouponValidation` are the same root cause as AUTH-17 item 2 (DUPLICATE; fix there). The reviewer's date-only-string scenario is hypothetical, because the SPA always sends a time. The real unique bug is on the SPA side. DatePicker uses `show-time`, and the setter writes `v.toISOString().slice(0,19)`, which is UTC, while the server compares against `current_time('mysql')`, which is local Asia/Ho_Chi_Minh time. Every `valid_from`/`valid_to` is stored 7 hours early. The getter then does `new Date(str)` as local time, so every re-save shifts it another 7 hours. `valid_to` set to 23:59 on 30/11 expires at 16:59.
- Fix recipe: Add a `toLocalMysql(d)` helper in admin-app that formats with local getters (`getFullYear`, `getMonth` and so on) instead of `toISOString`, and use it in CouponDetailView and CouponBulkView. The getter must parse the string as local time (`str.replace(' ', 'T')` with no Z). Server side (optional): in `CouponService`, treat a date-only `valid_to` as the end of that day (append 23:59:59). Test: pick 2026-11-30 23:59 and assert the payload is '2026-11-30 23:59:00'; reopen and re-save and assert it is unchanged.
- Fix area: admin-app

### PRC-10. Orphaned records on room/surcharge/coupon delete and hotel post resurrection
- Verdict: ADJUSTED  · Final severity: medium
- Location: inc/src/Http/Controllers/RoomController.php:99-111; inc/src/Http/Controllers/SurchargeController.php:74-86; inc/src/Http/Controllers/CouponController.php:74-86; inc/src/Service/Hotel/HotelDeleteService.php:55-109
- Evidence: The hotel-post resurrection is the same root cause as ORD-15 (DUPLICATE; fix there). `HotelDeleteService` blocks deletion when active orders exist and cascades prices, but `RoomController::destroy` and `SurchargeController::destroy` do a bare `$repo->delete()` with no active-order guard and no cascade (no FK constraints exist in Schema/). This leaves orphan `vie_room_price`, `vie_surcharge` and `vie_surcharge_price` rows and order items pointing at a missing room. The impact is on data integrity and the admin order views, and it needs a deliberate admin delete.
- Fix recipe: Extract a `RoomDeleteService` that mirrors `HotelDeleteService`. In one transaction it checks for active `vie_order_item` rows (non-cancelled, non-no_show, non-draft) and throws a 409 `room_in_use`, then deletes `vie_room_price`, `vie_surcharge_price`, `vie_surcharge` and finally the room. `SurchargeController::destroy` also deletes `vie_surcharge_price`. For `CouponController::destroy`, either block deletion when usage rows exist (and tell the admin to deactivate instead) or soft-delete. Tests: delete a room that has an active order and expect 409; delete a room without orders and expect no orphan rows.
- Fix area: backend-php

### PRC-11. HotelController::store() does not push fields to the WP post; thumbnail removal is not synced
- Verdict: CONFIRMED  · Final severity: medium
- Location: inc/src/Http/Controllers/HotelController.php:58-70; inc/src/Service/Hotel/HotelSyncService.php:28-47, 84-86, 124-126
- Evidence: `createPost()` always uses `'post_status' => 'publish'`, and `store()` never calls `pushToPost`. A hotel created as inactive therefore has a published public WP post, with no address or thumbnail. `pushToPost` and `pullFromPost` both skip empty `thumbnail_id`, so a thumbnail removed on one side is restored from the other.
- Fix recipe: In `store()`, after `$repo->create()`, call `pushToPost($hotel)`. `createPost` should accept `is_active` and create the post as `draft` when inactive. In `pushToPost`, when `array_key_exists('thumbnail_id')` and the value is empty, call `delete_post_thumbnail`. In `pullFromPost`, set `$data['thumbnail_id'] = $thumb > 0 ? $thumb : null`. Test: create a hotel with is_active=false and assert the post status is draft with the address meta set.
- Fix area: backend-php

### PRC-12. POST /coupons/validate leaks the full coupon record; POST /coupon-usage bypasses used_count
- Verdict: ADJUSTED  · Final severity: low
- Location: inc/src/Http/Controllers/CouponActionController.php:32-43; inc/src/Service/Coupon/CouponService.php:87-104; inc/src/Http/Controllers/CouponUsageController.php:26-39
- Evidence: The public endpoint (`permission_callback __return_true`, RestRouter.php:66-70, rate limited to 20/min) returns the whole coupon row, including `created_by`, `used_count` and the restriction lists. This is information disclosure with no direct money impact. `CouponUsageController::store` is behind `vie_manage_coupons` (RestRouter.php:190), so it is an admin-only manual insert, and the SPA does not use it.
- Fix recipe: In `validateCoupon`, return only `{code, type, value, max_discount, min_order, description}` when the coupon is valid, and `coupon: null` otherwise. Optionally make `CouponUsageController::store` call `CouponService::recordUsage`.
- Fix area: backend-php

### PRC-13. POST /quote ignores coupon_code and allows past check-in dates
- Verdict: ADJUSTED  · Final severity: low
- Location: inc/src/Service/Pricing/PriceCalculator.php:154-158; inc/src/Validation/Schemas/QuoteValidation.php:12-45; inc/src/Validation/Schemas/PublicOrderValidation.php:22
- Evidence: Coupons are applied at checkout by OrderService (OrderService.php:89-108) and previewed via /coupons/validate, so the stub `$discount = 0` in the quote is harmless today. No server-side `checkin >= today` check exists in any validation schema. Only the SearchBar sets `min-date`. A direct API call can create an order for past dates, which is unrealistic abuse and low impact.
- Fix recipe: Add `checkin >= wp_date('Y-m-d')` to `PublicOrderValidation::crossValidate` and `QuoteValidation::crossValidate` (the admin order path stays unrestricted). Either remove `coupon_code` from `QuoteRequest` or document that it is unused.
- Fix area: backend-php

### PRC-14. BookingQuoteValidation: route_id, max nights, deposit percent > 100, HTTP image URLs
- Verdict: ADJUSTED  · Final severity: low
- Location: inc/src/Validation/Schemas/BookingQuoteValidation.php:157-173, 280-365
- Evidence: No client sends a `route_id` other than 0 (admin-app and public-app grep), so route-specific tickets are not in use. `assertPublishable` already rejects a deposit above the total (line 223), so a percent value over 100 can only exist in drafts. The HTTPS-only image rule is correct for production. The missing night cap is staff-only.
- Fix recipe: Preserve `route_id` in `normalizeItems`. Cap nights at 30. Reject `deposit_value > 100` when `deposit_type = 'percent'`.
- Fix area: backend-php

### PRC-15. Weekday validation, matrix range, duplicate-key 500s in price CRUD
- Verdict: ADJUSTED  · Final severity: low
- Location: inc/src/Validation/Schemas/SurchargePriceBulkValidation.php:16, 23-48; inc/src/Validation/Schemas/TicketPriceBulkValidation.php:17; inc/src/Http/Controllers/RoomPriceController.php:38-50
- Evidence: Weekday elements are validated only in RoomPriceBulkValidation (:58-64), so `weekdays:[0]` on the surcharge and ticket bulk endpoints silently matches nothing. The unbounded `PricingMatrixController` range is the same root cause as AUTH-18 (DUPLICATE; fix there). A duplicate `(room_id, date)` through single-row `POST /room-prices` throws an uncaught `RepositoryException` (AbstractRepository.php:117). The SPA uses matrix, cells and bulk endpoints, so this is an API-only path.
- Fix recipe: Copy the weekday loop (values 1..7) from RoomPriceBulkValidation into the surcharge and ticket bulk schemas. In the three price CRUD controllers, wrap `create`/`update` in try/catch for `RepositoryException` and return 409 `duplicate_date`.
- Fix area: backend-php

### PRC-16. Inconsistent VND integer vs float validation and unrounded percentage coupon discount
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: inc/src/Service/Coupon/CouponService.php:106-121; inc/src/Validation/Schemas/RoomValidation.php:17-18; inc/src/Validation/Schemas/RoomPriceValidation.php:13-14; inc/src/Validation/Schemas/SurchargeValidation.php:18; inc/src/Validation/Schemas/CouponValidation.php:15-16
- Evidence: Copied through unchanged from PRC.md. Low-severity findings are not verified.
- Fix area: backend-php

## Summary

| ID | Final severity | Verdict | Fix area |
| --- | --- | --- | --- |
| PRC-1 | low | ADJUSTED | backend-php |
| PRC-2 | medium | ADJUSTED | backend-php |
| PRC-3 | medium | CONFIRMED | backend-php |
| PRC-4 | low | ADJUSTED | backend-php |
| PRC-5 | medium | ADJUSTED | backend-php |
| PRC-6 | high | DUPLICATE (AUTH-13) | backend-php |
| PRC-7 | medium | ADJUSTED | backend-php |
| PRC-8 | medium | DUPLICATE (AUTH-17) | backend-php |
| PRC-9 | medium | ADJUSTED | admin-app |
| PRC-10 | medium | ADJUSTED (hotel part DUPLICATE of ORD-15) | backend-php |
| PRC-11 | medium | CONFIRMED | backend-php |
| PRC-12 | low | ADJUSTED | backend-php |
| PRC-13 | low | ADJUSTED | backend-php |
| PRC-14 | low | ADJUSTED | backend-php |
| PRC-15 | low | ADJUSTED (matrix part DUPLICATE of AUTH-18) | backend-php |
| PRC-16 | low | UNVERIFIED-LOW | backend-php |
