# ORD verified report

Paths below are relative to vielimousine-child/inc/src unless noted.

### ORD-1. Transitioning a `pending` order to `no_show` never releases locked room stock
- Verdict: CONFIRMED  · Final severity: high
- Location: Service/Order/OrderService.php:432-489 (transition), Cron/NoShowSweep.php:36-81
- Evidence: `create()` decrements `vie_room_price.stock` for a pending order. `transition()` only runs a CAS status update and an activity log, with no stock restore, no item status change and no booking_count recompute. The admin UI exposes a "No-show" button on every pending order (admin-app/src/views/orders/OrderDetailView.vue:~275) with no date gate, so future-dated stock leaks. NoShowSweep only picks `checkin < today`, so the cron path leaks only past-date stock and is harmless. The manual path is the real bug.
- Fix recipe: In `OrderService::transition()`, when `$newStatus === 'no_show'` and `$current === 'pending'`, inside the existing transaction and before COMMIT, extract the stock-restore loop from `cancel()` into a private `restoreStock(array $items)` and call it. Then set active `vie_order_item.status` to `no_show` (or `cancelled`) and call `customerRepo->recomputeBookingCount`. Do the same in `Cron/NoShowSweep.php`, but only restore stock for dates >= today. Release the coupon usage as well (see ORD-9). Test: create a pending order for the last room, transition it to no_show, and assert `stock` is restored and the item status is not `active`.
- Fix area: backend-php

### ORD-2. `OrderStateMachine` forbids `confirmed -> no_show` transition
- Verdict: ADJUSTED  · Final severity: low
- Location: Service/Order/OrderStateMachine.php:8-14
- Evidence: This is a deliberate design. Paid, confirmed no-shows are handled via `cancel()` (penalty/`remaining_held` in `refundCtx`) or `completed`. NoShowSweep only auto-flags unpaid pending orders (`paid_amount = 0`). The UI offers only `completed` for confirmed orders. It is a feature request, not a defect.
- Fix recipe: Only if the business wants it, add `no_show` to `TRANSITIONS['confirmed']`, define the stock/penalty policy, and add the button in OrderDetailView. Otherwise document it.
- Fix area: backend-php

### ORD-3. `OrderCodeGenerator::next()` duplicate daily sequence numbers / counter reset after 9,999
- Verdict: ADJUSTED  · Final severity: low
- Location: Service/Order/OrderCodeGenerator.php:24-53
- Evidence: Two concurrent orders can share the same NNNN, but the random 4-hex suffix keeps the codes unique, and `findByCode` is checked. The effect is cosmetic: NNNN is a "debug" counter by design (see docblock). The >9999 orders/day counter reset is unrealistic for this business.
- Fix recipe: Optional. Make the sequence an atomic counter (e.g. `INSERT ... ON DUPLICATE KEY UPDATE seq = LAST_INSERT_ID(seq+1)` in an options/sequence table), or just document that NNNN is not guaranteed unique. Ensure a UNIQUE index on `vie_order.code`.
- Fix area: backend-php

### ORD-4. Draft orders leak into `OrderRepository::all()` / `GET /orders` listings
- Verdict: REJECTED  · Final severity: low
- Location: Repository/OrderRepository.php:109-128; admin-app/src/views/orders/OrderListView.vue:156
- Evidence: Showing drafts in the order list is intentional. The create wizard toasts "Có thể tiếp tục sau trong danh sách đơn", the list has a "Xóa nháp" button, and `applyUserScope` limits sales to their own drafts. The orphan-draft claim is also false: `OrderCreateView.vue:286-288` calls `deleteDraft` after `ordersApi.create` succeeds (and the e2e test covers "draft deleted after promote"). ReportsController already excludes `draft` (ReportsController.php:61,169). Only residual: a client-side aggregation of raw `GET /orders` pulls should filter `status != draft`, which is a UI concern.
- Fix area: backend-php

### ORD-5. `OrderController::update()/show()/destroy()` do not guard against `status = 'draft'`
- Verdict: ADJUSTED  · Final severity: low
- Location: Http/Controllers/OrderController.php:65-84,145-187
- Evidence: The UI uses the `/orders/draft/*` endpoints for drafts. `DELETE /orders/{id}` on a draft returns a 409 `illegal_transition` and no data is corrupted. `show` working on a draft is harmless. `update` on a draft only edits metadata. The `destroy` part overlaps AUTH-16 (the `rejectIfDraft` in `OrderController::destroy()` item).
- Fix recipe: In `OrderController::update()` and `destroy()`, return the same 409 `draft_not_supported` as `OrderActionController::rejectIfDraft` (extract it into a shared helper). Coordinate with the AUTH-16 fix.
- Fix area: backend-php

### ORD-6. `vie_sales` users can spoof or reassign `sales_user_id` on order creation and update
- Verdict: DUPLICATE (of AUTH-6)  · Final severity: high
- Location: Http/Controllers/OrderController.php:86-162; Validation/Schemas/OrderValidation.php:60; Validation/Schemas/OrderCreateValidation.php:17
- Evidence: Same root cause as AUTH-6 (`vie_sales` holds `vie_create_orders` and the `sales_user_id` field is accepted without a capability check or user-exists check). The ORD-6 failure scenario (lock-out after reassigning) is a consequence. Fix it in AUTH-6: on create, force `sales_user_id = get_current_user_id()` unless the caller has `vie_manage_orders`/`vie_view_all_orders`; on update, strip it unless that cap is held; add `exists` validation.
- Fix area: backend-php

### ORD-7. Updating `cost_total` via `PUT /orders/{id}` leaves `profit_total` stale and writes no activity log
- Verdict: ADJUSTED  · Final severity: low
- Location: Http/Controllers/OrderController.php:145-162; admin-app/src/views/orders/OrderDetailView.vue:258-270
- Evidence: Only administrators (`vie_manage_pricing`) can write `cost_total`/`profit_total` (`CostVisibility::stripWritable`, Support/CostVisibility.php:67). The admin UI always sends `profit_total = total - cost_total` itself. Reports aggregate item-level `vie_order_item.cost_total/profit_total` (ReportsController.php:87-88), not the order header. Remaining valid points: the server trusts a client-computed profit, and there is no audit log.
- Fix recipe: In `OrderController::update()`, if `cost_total` is present, ignore any client `profit_total` and set `profit_total = (int) $order['total'] - $cost_total`. Write an `ActivityLogRepository` row (action `update_financial`) with the before and after of the changed financial/ownership fields. Test: PUT `cost_total` only, then assert `profit_total` is recomputed and a log row exists.
- Fix area: backend-php

### ORD-8. Updating customer phone on `PUT /orders/{id}` skips normalization and `customer_id` re-link
- Verdict: ADJUSTED  · Final severity: low
- Location: Http/Controllers/OrderController.php:145-162; Validation/Schemas/OrderValidation.php:52 (`phone` rule allows spaces); Http/Controllers/OrderLookupController.php:36-43
- Evidence: The bug is real at the API level: validated phone is stored raw, so lookup (which compares normalized input to the raw column, OrderLookupController.php:41) fails. But no admin UI calls `ordersApi.update` with a phone (the only caller is `saveCost`), so it needs a direct API call.
- Fix recipe: In `OrderController::update()`, if `customer_phone` is present, set it to `CustomerRepository::normalizePhone()`, re-link `customer_id` via `findOrCreateByPhone`, and recompute `booking_count` for the old and new customer. Test: PUT phone "090 123 4567", then assert the stored value is "0901234567" and lookup succeeds.
- Fix area: backend-php

### ORD-9. `OrderService::cancel()` never releases coupon usage
- Verdict: ADJUSTED  · Final severity: medium
- Location: Service/Order/OrderService.php:298-424; Service/Coupon/CouponService.php:131-143; Repository/CouponRepository.php:129-143
- Evidence: Grep confirms `used_count` is only ever incremented (`incrementUsedAtomic`) and never decremented. `cancel()` and `no_show` never touch `vie_coupon_usage`. The `OrderController::destroy` docblock claims otherwise. The effect is that cancelled orders permanently consume `usage_limit` and per-email limits. It causes no direct money loss and has a manual workaround, so medium rather than high.
- Fix recipe: Add `CouponService::releaseUsage(int $orderId)` that deletes the `vie_coupon_usage` row for the order and runs `UPDATE vie_coupon SET used_count = GREATEST(used_count-1,0) WHERE id=%d`, only if a usage row existed (idempotent). Call it inside the `cancel()` transaction when `!empty($order['coupon_id'])`, and in the pending-to-no_show path (ORD-1). Test: a coupon with limit 1, create, cancel, and assert a second order can apply the coupon.
- Fix area: backend-php

### ORD-10. Lookup exposes live payment QR for cancelled/no_show orders; checkout allows `no_show`
- Verdict: ADJUSTED  · Final severity: medium
- Location: Http/Controllers/OrderLookupController.php:88-97; Http/Controllers/PublicOrderController.php:119
- Evidence: Confirmed that lookup builds `bank_transfer`/`amount_due` for any status with a remainder. `checkout` blocks only `paid` and `cancelled`, not `no_show`/`completed`/`draft`. SePay webhook already routes cancelled-order payments to "manual review" (Service/Payment/SepayWebhook.php:158), so the damage is a misdirected customer transfer and a refund chore, not a lost booking. Medium.
- Fix recipe: In `OrderLookupController::lookup()`, set `$remaining = 0` and `$bankTransfer = null` when status is in `[cancelled, no_show, completed, draft]`. In `PublicOrderController::checkout()`, allow only `pending`/`confirmed` and return 409 `invalid_state` otherwise. Also reject `no_show` in `SepayWebhook`, as it does for `cancelled`. Test: a cancelled order returns `amount_due = 0` and no `bank_transfer`; checkout returns 409.
- Fix area: backend-php

### ORD-11. Multi-item orders validate coupons against only the first item
- Verdict: CONFIRMED  · Final severity: high
- Location: Service/Order/OrderService.php:89-108,204-223; Service/Coupon/CouponService.php:80-105
- Evidence: `$first = $itemQuotes[0]` is the only hotel/room/booking_type passed to `validate()`, while the full `$subtotal` is discounted by `calc()`. The public endpoint allows 5 mixed items (PublicOrderValidation.php:19), so a hotel/room/booking-type-restricted coupon can be applied to ineligible items. This is wrong-price. The rounding claim is minor: the line discounts sum to `$totalDiscount`, and header `total` is `roundVND`-ed.
- Fix recipe: In `OrderService::create()`, loop over the items. For each item, call a `CouponService::isEligible($coupon, $hotelId, $roomId, $bookingType)`, and compute `eligibleSubtotal`. If none are eligible, throw `CouponException`. Apply `calc($coupon, $eligibleSubtotal)` and distribute the discount only across eligible items (last eligible item absorbs the rounding). Keep the min-order check against the full subtotal as business rules dictate. Apply the same `roundVND` to the discount so `SUM(line_total) == total`. Test: a Hotel-A-only coupon on a Hotel A + Hotel B order discounts only the Hotel A line.
- Fix area: backend-php

### ORD-12. `OrderService::cancel()` reads `paid_amount` outside the transaction and silently clamps over-refunds
- Verdict: ADJUSTED  · Final severity: low
- Location: Service/Order/OrderService.php:298-405
- Evidence: Real but low-impact: `paid_amount` is read before START TRANSACTION and refund is clamped with `min()` (line 310). The CAS only checks status. The after_json `paid_amount` is the pre-refund amount (lines 391-397), which is misleading in the audit log. The cancel is performed by staff on a single order, and a concurrent webhook payment on a cancelled order goes to manual review.
- Fix recipe: Re-read the order with `SELECT ... FOR UPDATE` after START TRANSACTION and compute the refund from it. If `$refundAmount > $paidAmount`, throw a validation exception and have `OrderActionController::cancel` return 422. Log `after_json.paid_amount = $paidAmount - $refundAmount`.
- Fix area: backend-php

### ORD-13. `sendCheckinCode()` overwrites `checkin_code` before the email succeeds; allows `no_show`
- Verdict: ADJUSTED  · Final severity: low
- Location: Http/Controllers/OrderActionController.php:123-163
- Evidence: Confirmed: `update(['checkin_code'=>$code])` runs before `sendCheckinCode`, and on failure returns 500 without reverting, leaving the old `checkin_code_sent_at`. `no_show`/`draft` are not rejected (a draft cannot be `paid`, so it is blocked anyway). Staff-only, and the admin retries.
- Fix recipe: On `!$sent`, restore `$previousCode` via `$repo->update($id, ['checkin_code' => $previousCode])`. Reject `no_show` alongside `cancelled`. Test: with a mailer stub returning false, assert the stored code is unchanged.
- Fix area: backend-php

### ORD-14. `CustomerController` skips phone normalization; allows deleting customers referenced by orders
- Verdict: CONFIRMED  · Final severity: medium
- Location: Http/Controllers/CustomerController.php:43-91; Repository/CustomerRepository.php:92-98; Validation/Schemas/CustomerValidation.php:10,24
- Evidence: `store`/`update` persist the validated phone raw (so "090 123 4567" and "0901234567" can coexist and `findOrCreateByPhone` will not match the first). `normalizePhone` also keeps `+84...` distinct from `0...`. `destroy` hard-deletes with no check on `vie_order.customer_id` (no FK; only a KEY in OrderSchema.php:67), leaving orphans (`buildDetail` then returns `customer = null`).
- Fix recipe: In `normalizePhone`, canonicalize `+84`/`84` + 9 digits to `0` + digits. In `CustomerController::store/update`, normalize `phone` before validation (so `unique` checks the canonical value). In `destroy`, return 409 `customer_in_use` when `COUNT(vie_order WHERE customer_id=?) > 0`. Also consider a one-off migration to merge existing duplicates. Test: POST "090 123 4567" then POST "0901234567" gives a 422 unique; DELETE a customer with orders gives 409.
- Fix area: backend-php

### ORD-15. `HotelDeleteService::delete()` leaves the linked WP `hotel` post published
- Verdict: CONFIRMED  · Final severity: medium
- Location: Service/Hotel/HotelDeleteService.php:30-109; Service/Hotel/HotelSyncService.php:95-179
- Evidence: Deletion removes only `vie_*` rows and never touches `$hotel['post_id']`. `pullFromPost` skips only `trash`/`auto-draft`, and `backfillAll()` includes publish/draft/private posts. So the post stays public, and a later save or backfill re-creates the deleted hotel in `vie_hotel`.
- Fix recipe: After COMMIT in `HotelDeleteService::delete()`, if `post_id` is set, trash the post (`wp_trash_post`) inside the `HotelSyncService` loop-protection scope (expose a `runWithoutSync(callable)` helper that sets `self::$syncing`). Log the action. Test: delete a hotel, then assert the post status is `trash` and `backfillAll()` does not re-create it.
- Fix area: backend-php

### ORD-16. `CustomerRepository` `has_vat` filter compares `vat_tax_code` against 1/0
- Verdict: ADJUSTED  · Final severity: low
- Location: Repository/CustomerRepository.php:48; Repository/AbstractRepository.php:201-207
- Evidence: Confirmed bug: `vat_tax_code = 1` never matches a string like "0312345678" and `= 0` mismatches NULL. But `has_vat` is not used anywhere in admin-app/src (grep returned nothing), so there is no current user impact.
- Fix recipe: Add a `'type' => 'not_empty'` filter kind in `AbstractRepository::applyFilters`, or special-case `has_vat` in `CustomerRepository` to `vat_tax_code IS NOT NULL AND vat_tax_code <> ''` (true) or its negation (false). Test: `GET /customers?has_vat=true` returns only customers with a tax code.
- Fix area: backend-php

### ORD-17. Hotel and room names not HTML-entity decoded in order aggregates / lookup
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/inc/src/Repository/OrderRepository.php:149-168, vielimousine-child/inc/src/Http/Controllers/OrderLookupController.php:68-71
- Evidence: Copied through unchanged from the reviewer. Severity: low (ui). Suggested fix: decode HTML entities on `hotel_names` in `OrderRepository::attachItemAggregates()` and on `name` in `RoomRepository::castRow()` / `OrderLookupController::lookup()` using `html_entity_decode(..., ENT_QUOTES | ENT_HTML5, 'UTF-8')`.
- Fix area: backend-php

### ORD-18. Validation schema mismatches (`OrderItemValidation` `night,day`; combo pickup/dropoff cross-validation missing)
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/inc/src/Validation/Schemas/OrderItemValidation.php:15, vielimousine-child/inc/src/Validation/Schemas/OrderCreateValidation.php:35-84, vielimousine-child/inc/src/Validation/Schemas/OrderValidation.php:42
- Evidence: Copied through unchanged from the reviewer. Severity: low (validation). Suggested fix: align `OrderItemValidation::createRules()` to `in:room,combo`, update the `OrderValidation::createRules()` status enum, and share the combo pickup/dropoff cross-validation between `PublicOrderValidation` and `OrderCreateValidation`.
- Fix area: backend-php

## Summary table

| ID | Final severity | Verdict | Fix area |
|---|---|---|---|
| ORD-1 | high | CONFIRMED | backend-php |
| ORD-2 | low | ADJUSTED | backend-php |
| ORD-3 | low | ADJUSTED | backend-php |
| ORD-4 | low | REJECTED | backend-php |
| ORD-5 | low | ADJUSTED | backend-php |
| ORD-6 | high | DUPLICATE (AUTH-6) | backend-php |
| ORD-7 | low | ADJUSTED | backend-php |
| ORD-8 | low | ADJUSTED | backend-php |
| ORD-9 | medium | ADJUSTED | backend-php |
| ORD-10 | medium | ADJUSTED | backend-php |
| ORD-11 | high | CONFIRMED | backend-php |
| ORD-12 | low | ADJUSTED | backend-php |
| ORD-13 | low | ADJUSTED | backend-php |
| ORD-14 | medium | CONFIRMED | backend-php |
| ORD-15 | medium | CONFIRMED | backend-php |
| ORD-16 | low | ADJUSTED | backend-php |
| ORD-17 | low | UNVERIFIED-LOW | backend-php |
| ORD-18 | low | UNVERIFIED-LOW | backend-php |
