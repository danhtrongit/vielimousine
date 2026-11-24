# Order Lifecycle Code Review (REV-ORD)

### ORD-1. Transitioning a `pending` order to `no_show` never releases locked room stock
- Severity: high
- Category: logic
- Location: vielimousine-child/inc/src/Service/Order/OrderService.php:432-489
- Problem: `OrderService::create()` immediately decrements `vie_room_price.stock` for all nights when a `pending` order is created (`OrderService.php:123`). However, `OrderService::transition()` for `pending -> no_show` only updates `vie_order.status = 'no_show'` (`OrderService.php:449-461`) without restoring `vie_room_price.stock`, updating `vie_order_item.status`, or recomputing the customer's `booking_count`. As a result, any `pending` order marked `no_show` permanently leaks room inventory for all booked dates.
- Failure scenario: A customer creates a `pending` order for the last 2 rooms on 2026-12-01 (`stock` becomes 0). The order is later transitioned to `no_show` (by staff or cron). The order status is `no_show`, but `vie_room_price.stock` stays 0, permanently blocking future bookings for those rooms on 2026-12-01.
- Suggested fix: In `OrderService::transition()` when `$newStatus === 'no_show'`, restore `vie_room_price.stock` for all active order items, update `vie_order_item.status` (e.g. to `cancelled` or `no_show`), and recompute customer `booking_count` inside the transaction.

### ORD-2. `OrderStateMachine` forbids `confirmed -> no_show` transition
- Severity: medium
- Category: logic
- Location: vielimousine-child/inc/src/Service/Order/OrderStateMachine.php:8-14
- Problem: `OrderStateMachine::TRANSITIONS` only allows `no_show` from `pending` (`'pending' => ['confirmed', 'cancelled', 'no_show']`) and restricts `confirmed` to `['cancelled', 'completed']`. In hotel operations, a true no-show happens when a guest with a `confirmed` reservation does not arrive on check-in day. Staff cannot mark a confirmed order as `no_show` without cancelling it instead.
- Failure scenario: An order is paid and `confirmed`. On the check-in date, the customer does not arrive. Staff attempts to transition the order to `no_show`, which fails with `IllegalTransitionException` ("Không thể chuyển trạng thái đơn hàng từ 'confirmed' sang 'no_show'").
- Suggested fix: Allow `'no_show'` in `OrderStateMachine::TRANSITIONS['confirmed']` and define the stock release / item status behavior when transitioning a confirmed order to `no_show`.

### ORD-3. `OrderCodeGenerator::next()` generates duplicate daily sequence numbers under concurrency and resets counter after 9,999 orders
- Severity: medium
- Category: data
- Location: vielimousine-child/inc/src/Service/Order/OrderCodeGenerator.php:24-53
- Problem: `OrderCodeGenerator::next()` reads `SELECT MAX(SUBSTRING(code, 10, 4))` without locking and appends a random 4-char hex suffix (`XXXX`) before checking `findByCode($candidate)`. Because the random suffix differs between concurrent transactions, two concurrent `OrderService::create()` calls read the same `MAX(SUBSTRING(code, 10, 4))` and both succeed in inserting two different order codes that share the same 4-digit daily sequence number `NNNN`. Additionally, when `$counter > 9999` (line 38), the fallback generates `$prefix . bin2hex(random_bytes(3))` (putting hex letters A–F in positions 10–13); subsequent `MAX(SUBSTRING(code, 10, 4))` calls return a hex string such as `'F2A1' > '9999'`, which PHP casts via `(int) $max` to `0`, resetting the daily sequence counter back to `1`.
- Failure scenario: Two orders created concurrently after `VIE2611240005AAAA` both read `$max = '0005'` and commit `VIE261124000611AA` and `VIE261124000622BB` with duplicate sequence `0006`.
- Suggested fix: Use an atomic sequence table (or `FOR UPDATE` lock checking the sequence prefix `VIE{ymd}{NNNN}%` rather than the random suffix), and keep >9999 fallback codes identifiable so `SUBSTRING(code, 10, 4)` only evaluates numeric sequence segments.

### ORD-4. Draft orders leak into `OrderRepository::all()` and `GET /orders` listings/reports when no status filter is passed
- Severity: high
- Category: data
- Location: vielimousine-child/inc/src/Repository/OrderRepository.php:92-128, vielimousine-child/inc/src/Service/Order/OrderDraftService.php:21-41
- Problem: `OrderDraftService::save()` inserts incomplete wizard drafts directly into `vie_order` with `status = 'draft'` (without an order `code`, `customer_id`, or `vie_order_item` rows). However, `OrderRepository::all()` does not exclude `status = 'draft'` by default. Whenever `GET /orders` (`OrderController::index`) is queried without an explicit `status` filter—including the default "All orders" admin listing and bulk report pulls (`per_page > 100`)—draft rows are returned and aggregated alongside real orders. Furthermore, `OrderDraftService` has no "convert draft to order" flow, so submitting a wizard order via `POST /orders` (`OrderService::create()`) creates a brand-new `vie_order` row and leaves the saved `draft` row orphaned in `vie_order` unless the client manually calls `DELETE /orders/drafts/{id}`.
- Failure scenario: A salesperson saves a draft with `total = 15,000,000` in the wizard and then submits the order. The draft remains in `vie_order` with `status = 'draft'` and appears in unfiltered `GET /orders` queries and client-side report aggregations that pull all orders via `OrderController::index`.
- Suggested fix: Exclude `status = 'draft'` by default in `OrderRepository::all()` unless `status` explicitly requests `'draft'`, and accept an optional `draft_id` in `OrderService::create()` to delete or convert the draft atomically inside the order-creation transaction.

### ORD-5. `OrderController::update()`, `show()`, and `destroy()` do not guard against `status = 'draft'` orders
- Severity: medium
- Category: logic
- Location: vielimousine-child/inc/src/Http/Controllers/OrderController.php:65-84,145-187
- Problem: While `OrderActionController::transition()` and `cancel()` explicitly call `rejectIfDraft($id)` (`OrderActionController.php:44-53`), `OrderController::show()`, `OrderController::update()`, and `OrderController::destroy()` only check `ensureCanAccess($id)`. As a result, calling `PUT /orders/{id}` on a draft order bypasses `OrderDraftService::update()`, and calling `DELETE /orders/{id}` (`OrderController::destroy()`) invokes `OrderService::cancel($id, ...)` instead of `OrderDraftService::delete($id)`, which fails with a 409 `IllegalTransitionException` ("Không thể chuyển trạng thái đơn hàng từ 'draft' sang 'cancelled'") instead of deleting the draft.
- Failure scenario: A client calls `DELETE /orders/{id}` on a draft order row returned in `GET /orders`; the request fails with 409 `illegal_transition` instead of removing the draft or directing the caller to the draft endpoint.
- Suggested fix: Guard `OrderController::show()`, `update()`, and `destroy()` against `status === 'draft'` (or delegate `destroy()` to `OrderDraftService::delete()` when the order is a draft).

### ORD-6. `vie_sales` users can spoof or reassign `sales_user_id` on order creation and update
- Severity: high
- Category: security
- Location: vielimousine-child/inc/src/Http/Controllers/OrderController.php:86-162, vielimousine-child/inc/src/Service/Order/OrderService.php:167, vielimousine-child/inc/src/Validation/Schemas/OrderCreateValidation.php:17, vielimousine-child/inc/src/Validation/Schemas/OrderValidation.php:60
- Problem: Both `OrderCreateValidation::rules()` and `OrderValidation::updateRules()` allow any caller to submit an arbitrary integer for `sales_user_id` (without even checking `exists:users,ID`). In `OrderService::create()` (`OrderService.php:167`), `$req->salesUserId` is trusted directly (`$req->salesUserId ?? (get_current_user_id() ?: null)`), and in `OrderController::update()` (`OrderController.php:160`), `sales_user_id` is updated directly without checking whether the current user has `vie_view_all_orders` / manager privileges. A user with only the `vie_sales` role (`vie_view_own_orders`) can attribute newly created orders to other salespeople or reassign their own orders to arbitrary user IDs (including non-existent user IDs), corrupting sales attribution and locking themselves out of the order.
- Failure scenario: A `vie_sales` user sends `PUT /orders/123` with `{"sales_user_id": 999}`. The update succeeds, reassigning the order to user 999, and immediately causes subsequent access by that salesperson to fail with 403 Forbidden.
- Suggested fix: Strip or ignore client-supplied `sales_user_id` in `OrderController::store()` and `OrderController::update()` unless `current_user_can('vie_view_all_orders')`, and validate that `sales_user_id` references an existing WordPress user.

### ORD-7. Updating `cost_total` via `PUT /orders/{id}` leaves `profit_total` stale and writes no activity log
- Severity: high
- Category: data
- Location: vielimousine-child/inc/src/Http/Controllers/OrderController.php:145-162, vielimousine-child/inc/src/Validation/Schemas/OrderValidation.php:46-70
- Problem: `OrderService::create()` initializes `cost_total = 0` and `profit_total = $total` (`OrderService.php:182-183`). When staff later updates `cost_total` via `PUT /orders/{id}` (`OrderController::update()`), the controller writes `$v->validated()` directly to `OrderRepository::update()` without recalculating `profit_total = total - cost_total` (unless the client manually computes and submits `profit_total`, which itself is not validated against `total - cost_total`). In addition, `OrderController::update()` records no entry in `ActivityLogRepository` when financial or ownership fields (`cost_total`, `profit_total`, `sales_user_id`, `partner_payment_status`, `voucher_code`) are modified.
- Failure scenario: An order is created with `total = 5000000`, `cost_total = 0`, `profit_total = 5000000`. Staff sends `PUT /orders/{id}` with `{"cost_total": 3500000}`. The database now stores `total = 5000000`, `cost_total = 3500000`, and `profit_total = 5000000`, overstating profit by 3,500,000 VND in reports.
- Suggested fix: In `OrderController::update()` (or a dedicated `OrderService::updateMetadata()` method), automatically recompute `profit_total = (int) $order['total'] - (int) $newCostTotal` whenever `cost_total` changes, disallow arbitrary independent `profit_total` overrides, and record an audit log entry in `ActivityLogRepository`.

### ORD-8. Updating customer phone/details on `PUT /orders/{id}` skips phone normalization and desynchronizes `customer_id`, breaking public lookup
- Severity: high
- Category: data
- Location: vielimousine-child/inc/src/Http/Controllers/OrderController.php:145-162, vielimousine-child/inc/src/Http/Controllers/OrderLookupController.php:36-43, vielimousine-child/inc/src/Http/Controllers/PublicOrderController.php:105-117
- Problem: When `OrderService::create()` creates an order, it normalizes the customer phone via `CustomerRepository::findOrCreateByPhone()`, stores the normalized digits in `vie_order.customer_phone`, links `vie_order.customer_id`, and recomputes `booking_count`. By contrast, `OrderController::update()` (`PUT /orders/{id}`) writes `customer_phone`, `customer_name`, and `customer_email` directly to `vie_order` without calling `CustomerRepository::normalizePhone()`, without re-linking `customer_id` (via `findOrCreateByPhone`), and without recomputing `booking_count`. Because `OrderLookupController::lookup()` (`OrderLookupController.php:36,41`) and `PublicOrderController::checkout()` (`PublicOrderController.php:105,115`) compare `$order['customer_phone'] !== CustomerRepository::normalizePhone($phone)`, any phone updated via `PUT /orders/{id}` containing spaces or separators (e.g. `090 123 4567`) can never match the normalized lookup phone (`0901234567`).
- Failure scenario: Staff edits an order's phone via `PUT /orders/10` to `"090 123 4567"`. The customer later visits the public order lookup page and enters `"090 123 4567"` (or `"0901234567"`). `OrderLookupController::lookup()` normalizes the query input to `"0901234567"`, compares it against `"090 123 4567"` in `vie_order.customer_phone`, and returns 404 Not Found.
- Suggested fix: Normalize `customer_phone` with `CustomerRepository::normalizePhone()` in `OrderController::update()`, re-link `customer_id` via `CustomerRepository::findOrCreateByPhone()`, and recompute `booking_count` for both the old and new customer records.

### ORD-9. `OrderService::cancel()` never releases coupon usage when cancelling an order
- Severity: high
- Category: logic
- Location: vielimousine-child/inc/src/Service/Order/OrderService.php:298-424, vielimousine-child/inc/src/Http/Controllers/OrderController.php:164-177
- Problem: `OrderService::create()` records coupon usage via `$this->couponService->recordUsage(...)` (`OrderService.php:255-262`). Although `OrderController::destroy()`'s docblock (`OrderController.php:165-166`) explicitly states that `OrderService::cancel` restores stock and releases coupon usage, `OrderService::cancel()` (and `OrderService::transition()` to `no_show`) never calls `CouponService` to release or decrement the coupon's usage count / delete the `vie_coupon_usage` record. Consequently, cancelled or no-show orders permanently consume limited-use coupons.
- Failure scenario: A customer applies a single-use (or 1-per-customer) coupon code to an order, then staff cancels the order (or the customer re-books after a cancellation). When the customer tries to use the coupon again on a new order, `CouponService::validate()` rejects the coupon as already used.
- Suggested fix: Inside the `OrderService::cancel()` (and `no_show` transition) transaction, release the coupon usage for `$orderId` when `!empty($order['coupon_id'])`.

### ORD-10. `OrderLookupController::lookup()` exposes active bank-transfer QR/payment instructions for cancelled and no-show orders, and `PublicOrderController::checkout()` allows paying `no_show` orders
- Severity: high
- Category: logic
- Location: vielimousine-child/inc/src/Http/Controllers/OrderLookupController.php:88-122, vielimousine-child/inc/src/Http/Controllers/PublicOrderController.php:119-140
- Problem: In `OrderLookupController::lookup()`, bank transfer instructions and `amount_due` are generated whenever `$remaining = max(0, (int) $order['total'] - (int) $order['paid_amount']) > 0` (`OrderLookupController.php:89-97`), without checking `$order['status']`. If an unpaid or partially paid order is `cancelled` or `no_show`, the public lookup endpoint still returns `amount_due > 0` and a live `bank_transfer` QR payload. Similarly, `PublicOrderController::checkout()` (`PublicOrderController.php:119`) only blocks `payment_status === 'paid'` or `status === 'cancelled'`, allowing a customer with a `no_show` order to request fresh bank transfer instructions and transfer money for an expired booking.
- Failure scenario: A customer's unpaid `pending` order is cancelled (releasing its room stock). The customer opens the order lookup link; `GET /orders/lookup` returns `amount_due` and a VietQR code, prompting the customer to transfer money for a cancelled order whose rooms are no longer held.
- Suggested fix: In `OrderLookupController::lookup()`, set `$remaining = 0` and `$bankTransfer = null` when `in_array($order['status'], ['cancelled', 'no_show', 'completed', 'draft'], true)`. In `PublicOrderController::checkout()`, reject orders whose `status` is not in `['pending', 'confirmed']`.

### ORD-11. Multi-item orders validate coupons against only the first item's hotel/room/booking_type while discounting the full order subtotal
- Severity: high
- Category: logic
- Location: vielimousine-child/inc/src/Service/Order/OrderService.php:89-108,204-223
- Problem: `OrderCreateValidation` and `PublicOrderValidation` allow up to 5 items per order (`max_items:5`), which can span different rooms, hotels, or `booking_type` values (`room` vs `combo`). However, `OrderService::create()` (`OrderService.php:89-106`) validates `$req->couponCode` using only `$itemQuotes[0]`'s `hotelId`, `roomId`, and `bookingType`, while passing the combined `$subtotal` of all items into `$this->couponService->validate()`. A percentage coupon restricted to Item 1's hotel, room, or `combo` booking type is therefore applied to the entire subtotal of ineligible items in positions 2–5; conversely, an eligible item in position 2 fails validation if Item 1 is ineligible. In addition, the per-item proportional discount split (`OrderService.php:212-222`) does not clamp `$totalDiscount` to `$subtotal` or apply `Money::roundVND()`, unlike header `$total` (`OrderService.php:108`), so `SUM(line_total)` can diverge from `vie_order.total`.
- Failure scenario: A coupon gives 20% off only for Hotel A (`combo`). An order has Item 1 (Hotel A combo, 1,000,000 VND) and Item 2 (Hotel B room-only, 10,000,000 VND). `OrderService::create()` checks only Item 1 against the coupon rules and grants 20% off the full 11,000,000 VND subtotal (2,200,000 VND discount instead of 200,000 VND).
- Suggested fix: Validate coupon eligibility per item and compute the discount only against the subtotal of eligible items, then clamp `$totalDiscount = min($subtotal, $totalDiscount)` so `SUM(line_total)` always equals `vie_order.total`.

### ORD-12. `OrderService::cancel()` reads `paid_amount` outside the transaction without locking and silently clamps over-refunds
- Severity: medium
- Category: logic
- Location: vielimousine-child/inc/src/Service/Order/OrderService.php:298-405
- Problem: `OrderService::cancel()` reads `$order = $this->orderRepo->find($orderId)` and `$paidAmount = (int) ($order['paid_amount'] ?? 0)` before `START TRANSACTION` (`OrderService.php:300-313`), and then silently clamps `$refundAmount = max(0, min($refundAmount, $paidAmount))` (`OrderService.php:310`) instead of rejecting `$refundAmount > $paidAmount`. Because the CAS query `updateIfStatus()` (`OrderService.php:340`) only checks `status` and not `paid_amount`, any concurrent payment change between the initial unlocked read and the transaction is ignored when computing `$refundCtx` (`remaining_held`, `penalty_amount`). Furthermore, the activity log's `after_json` (`OrderService.php:396`) records `'paid_amount' => $paidAmount` (the pre-refund amount) instead of the post-refund paid amount (`$paidAmount - $refundAmount`).
- Failure scenario: An admin intends to refund 3,000,000 VND on an order where only 2,000,000 VND was recorded as paid. Instead of returning a 422 validation error so the admin can verify the payment state, `cancel()` silently clamps the refund to 2,000,000 VND, cancels the order, and logs `after_json.paid_amount = 2000000` despite the 2,000,000 VND refund.
- Suggested fix: Lock and re-read the order row inside the transaction (`SELECT ... FOR UPDATE`), throw a validation/domain exception if `$refundAmount > $paidAmount`, and log `'paid_amount' => $paidAmount - $refundAmount` in `after_json`.

### ORD-13. `OrderActionController::sendCheckinCode()` overwrites `checkin_code` in DB even when email sending fails and allows sending on `no_show` orders
- Severity: medium
- Category: data
- Location: vielimousine-child/inc/src/Http/Controllers/OrderActionController.php:123-163
- Problem: `OrderActionController::sendCheckinCode()` checks `($order['status'] ?? '') === 'cancelled'` (`OrderActionController.php:128`) but does not block `status === 'no_show'` or `status === 'draft'`. Worse, on line 150 it persists `$repo->update($id, ['checkin_code' => $code])` before calling `$emailSvc->sendCheckinCode($id)`. If `$emailSvc->sendCheckinCode($id)` returns `false` (lines 155-159), the controller returns HTTP 500 without reverting `checkin_code` to `$previousCode`. If the order previously had a sent code (`checkin_code_sent_at` non-null), the database now stores the new unsent `checkin_code` alongside the old `checkin_code_sent_at` timestamp, falsely indicating the new code was emailed.
- Failure scenario: An order already has `checkin_code = "ABC"` sent at 10:00. Staff updates the code to `"XYZ"` and clicks send, but SMTP fails and returns 500. Reloading the order shows `checkin_code = "XYZ"` with `checkin_code_sent_at = 10:00`, misleading staff into believing `"XYZ"` was delivered to the customer.
- Suggested fix: Reject `sendCheckinCode` when `status` is `no_show` or `draft`, and if `$emailSvc->sendCheckinCode($id)` fails, restore `checkin_code` to `$previousCode` (or pass `$code` directly to the mailer before persisting both `checkin_code` and `checkin_code_sent_at` together).

### ORD-14. `CustomerController` fails to normalize phone numbers on create/update and allows deleting customers referenced by existing orders
- Severity: medium
- Category: data
- Location: vielimousine-child/inc/src/Http/Controllers/CustomerController.php:43-91, vielimousine-child/inc/src/Repository/CustomerRepository.php:65-98, vielimousine-child/inc/src/Validation/Schemas/CustomerValidation.php:8-34
- Problem: While `OrderService::create()` normalizes phone numbers via `CustomerRepository::normalizePhone()` inside `findOrCreateByPhone()`, `CustomerController::store()` and `CustomerController::update()` validate `unique:vie_customer,phone` and persist `$v->validated()` without calling `CustomerRepository::normalizePhone()`. This allows duplicate customer records with formatted phone strings (e.g. `"090 123 4567"` vs `"0901234567"`) and prevents future orders from matching the customer in `findOrCreateByPhone()`. Additionally, `CustomerRepository::normalizePhone()` does not canonicalize `+84` to `0` (`+84901234567` vs `0901234567`), and `CustomerController::destroy()` (`CustomerController.php:79-91`) hard-deletes a customer without checking whether `vie_order` rows reference `customer_id`, leaving orphaned `customer_id` foreign keys on orders.
- Failure scenario: Staff creates a customer via `POST /customers` with phone `"090 123 4567"`, then places an order for `"0901234567"`. `findOrCreateByPhone()` creates a second customer row for `"0901234567"`. Later, deleting the customer via `DELETE /customers/{id}` leaves `vie_order.customer_id` pointing to a non-existent customer (`order.customer = null`).
- Suggested fix: Normalize `phone` (including canonicalizing leading `+84`/`84` to `0`) before running validation in `CustomerController::store()` and `update()`, and block `CustomerController::destroy()` when `vie_order` rows reference the customer.

### ORD-15. `HotelDeleteService::delete()` leaves the linked WordPress `hotel` post published, allowing `HotelSyncService` to resurrect deleted hotels
- Severity: medium
- Category: data
- Location: vielimousine-child/inc/src/Service/Hotel/HotelDeleteService.php:30-109, vielimousine-child/inc/src/Service/Hotel/HotelSyncService.php:95-179
- Problem: When a hotel is created in the admin SPA, `HotelController::store()` automatically creates a published WordPress post (`post_type = 'hotel'`) via `HotelSyncService::createPost()` (`HotelController.php:59-66`). However, when the hotel is deleted via `HotelDeleteService::delete()`, it only deletes rows from the custom `vie_*` tables (`vie_room_price`, `vie_surcharge_price`, `vie_ticket_price`, `vie_surcharge`, `vie_room`, `vie_hotel`) and never trashes or deletes the linked WordPress post (`$hotel['post_id']`). The deleted hotel remains publicly visible on the WordPress frontend, and any subsequent `save_post_hotel` hook or `HotelSyncService::backfillAll()` call (`HotelSyncService.php:128-130`) sees `$existing === null` and re-inserts the deleted hotel back into `vie_hotel`.
- Failure scenario: An admin creates a test hotel (which creates WP post #500 and `vie_hotel` #10), then deletes `vie_hotel` #10 via `DELETE /hotels/10`. Post #500 remains published on the site, and running hotel sync (`backfillAll()`) recreates the deleted hotel in `vie_hotel`.
- Suggested fix: In `HotelDeleteService::delete()`, after committing the `vie_*` deletions, trash or delete the linked WordPress post (`wp_trash_post((int) $hotel['post_id'])`) while `HotelSyncService` loop protection is active.

### ORD-16. `CustomerRepository` `has_vat` filter compares `vat_tax_code` VARCHAR column against `1` or `0`, breaking VAT customer filtering
- Severity: medium
- Category: logic
- Location: vielimousine-child/inc/src/Repository/CustomerRepository.php:45-53, vielimousine-child/inc/src/Repository/AbstractRepository.php:201-207
- Problem: `CustomerRepository::filterConfig()` defines `'has_vat' => ['type' => 'bool', 'column' => 'vat_tax_code']`. In `AbstractRepository::applyFilters()`, `'type' => 'bool'` generates `WHERE vat_tax_code = 1` (for `has_vat=true`) or `WHERE vat_tax_code = 0` (for `has_vat=false`). Because `vat_tax_code` is a nullable string column containing 10–13 digit Vietnamese tax codes (e.g. `'0312345678'`), MySQL numeric coercion evaluates `'0312345678' = 1` as false, so `has_vat=true` returns almost no VAT customers, while `has_vat=false` (`vat_tax_code = 0`) excludes all rows where `vat_tax_code IS NULL`.
- Failure scenario: An admin filters the customer list with `GET /customers?has_vat=true` to find customers with VAT tax codes like `"0312345678"`. The query runs `WHERE vat_tax_code = 1` and returns 0 results.
- Suggested fix: Handle `has_vat` with a dedicated filter rule checking `(vat_tax_code IS NOT NULL AND vat_tax_code != '')` when `true` and `(vat_tax_code IS NULL OR vat_tax_code = '')` when `false`.

### ORD-17. `OrderRepository::attachItemAggregates()` and `OrderLookupController::lookup()` do not decode HTML entities in hotel and room names
- Severity: low
- Category: ui
- Location: vielimousine-child/inc/src/Repository/OrderRepository.php:149-168, vielimousine-child/inc/src/Http/Controllers/OrderLookupController.php:68-71
- Problem: Hotel and room names synced from WordPress `post_title` can contain HTML entities such as `&amp;` (noted in `HotelRepository.php:43-54` and `OrderService.php:521-522`). However, `OrderRepository::attachItemAggregates()` queries `GROUP_CONCAT(DISTINCT h.name ...)` directly via raw SQL without calling `html_entity_decode()`, so `hotel_names` on every order row in `GET /orders` and `GET /orders/{id}` contains raw HTML entities. Likewise, `OrderLookupController::lookup()` returns `$room['name'] ?? $item['name']` without decoding HTML entities (because `RoomRepository::castRow()` does not decode `name`).
- Failure scenario: A hotel named `"Melia & Resort"` (stored as `"Melia &amp; Resort"` in WP `post_title`) displays as `"Melia &amp; Resort"` in the admin order list `hotel_names` column.
- Suggested fix: Decode HTML entities on `hotel_names` in `OrderRepository::attachItemAggregates()` and on `name` in `RoomRepository::castRow()` / `OrderLookupController::lookup()` using `html_entity_decode(..., ENT_QUOTES | ENT_HTML5, 'UTF-8')`.

### ORD-18. Validation schema mismatches: `OrderItemValidation` uses `night,day` instead of `room,combo`, and `OrderCreateValidation` omits combo pickup/dropoff checks
- Severity: low
- Category: validation
- Location: vielimousine-child/inc/src/Validation/Schemas/OrderItemValidation.php:15, vielimousine-child/inc/src/Validation/Schemas/OrderCreateValidation.php:35-84, vielimousine-child/inc/src/Validation/Schemas/OrderValidation.php:42
- Problem: `OrderItemValidation::createRules()` validates `'booking_type' => 'required|string|in:night,day'`, whereas the codebase exclusively uses `'room'` and `'combo'` (`OrderCreateValidation.php:23`, `PublicOrderValidation.php:21`). Similarly, `OrderValidation::createRules()` (`OrderValidation.php:42`) omits `'no_show'` and `'draft'` from allowed statuses, and `OrderCreateValidation::crossValidate()` lacks the `combo` pickup/dropoff address validation that `PublicOrderValidation::crossValidate()` enforces (`PublicOrderValidation.php:80-102`).
- Failure scenario: Any caller validating item payloads against `OrderItemValidation::createRules()` with `booking_type = "room"` or `"combo"` fails with 422 validation error, and admin-created combo orders via `POST /orders` can be submitted with empty `pickup`/`dropoff` addresses.
- Suggested fix: Align `OrderItemValidation::createRules()` to `in:room,combo`, update `OrderValidation::createRules()` status enum, and share the combo pickup/dropoff cross-validation between `PublicOrderValidation` and `OrderCreateValidation`.

## Summary

| Severity | Count |
| --- | --- |
| High | 8 |
| Medium | 8 |
| Low | 2 |
| **Total** | **18** |
