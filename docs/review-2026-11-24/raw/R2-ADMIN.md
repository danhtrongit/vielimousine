# R2-ADMIN — Regression Review (Round 2): `admin-app/src`

Scope: Every changed or new file under `vielimousine-child/admin-app/src`, cross-checked against the PHP REST controllers/services/repositories they call.

---

### R2A-1. Pricing matrix ticket reset and room close-sale (`is_active: false`) desynchronize UI from backend pricing and leave cells inactive after subsequent edits
- Severity: high
- Category: logic
- Location: vielimousine-child/admin-app/src/views/pricing/UnifiedMatrixView.vue:268-301, 315-329, 360-388, 500-540, 568-580
- Problem: To fix ADM2-14 and PRC-1, `resetRow()` now sends `{ is_active: false }` to `POST /ticket-prices/bulk` (for ticket rows) and `POST /room-prices/bulk` (for room price/stock rows), while `TicketPriceBulkService::bulkUpsert()` and `RoomPriceBulkService::bulkUpsert()` only update columns explicitly present in `values`. However, `PricingMatrixController::index()` (`findAllInDateRange`) returns both `is_active = 1` and `is_active = 0` rows, and `UnifiedMatrixView.vue` ignores `is_active` in `getTicketPrice()`, `hasTicketOverride()`, `getRoomPrice()`, `hasRoomPriceOverride()`, and `hasStockEntry()`. Furthermore, `applyRangeForRow()` (`{ ticket_price: value }`, `{ price: value }`, `{ stock: value }`) and `setRoomPriceField()` + `flush()` (`is_active: cur?.is_active ?? true`) do not set `is_active: true`, leaving previously deactivated rows with `is_active = 0` in the database after new prices or stock are saved.
- Failure scenario:
  1. Admin clicks "Đặt lại về mặc định" on a hotel's "Giá vé" row (`resetRow` sends `{ is_active: false }`). `TicketPriceBulkService` sets `is_active = 0` without changing `ticket_price`. After `loadAll()`, `UnifiedMatrixView` still displays the old overridden `ticket_price` and override indicator while `TicketCalculator::lookupPrice()` (`is_active = 1`) charges `hotel.default_ticket_price`. If the admin then uses "Áp giá cho cả dải" (`applyRangeForRow` sends `{ ticket_price: 500000 }` without `is_active: true`), `is_active` remains `0` in `vie_ticket_price`: the matrix displays `500.000 ₫`, but combo quotes/orders still charge `hotel.default_ticket_price`.
  2. Admin clicks "Đóng bán khoảng ngày" on a room row (`resetRow` sends `{ is_active: false }`). The matrix shows no closed indicator; when the admin later edits a price/stock cell and clicks "Cập nhật" (`flush()` preserves `cur.is_active === false`) or uses "Áp giá cho cả dải" (`applyRangeForRow` omits `is_active: true`), the new price and stock appear in the matrix, but `vie_room_price.is_active` stays `0` and `PriceCalculator::quote()` rejects all bookings on those dates as unavailable.
- Suggested fix: In `UnifiedMatrixView.vue`, treat `ticketPriceMap` entries with `is_active === false` as non-overridden in `getTicketPrice()` and `hasTicketOverride()`; surface `is_active === false` visually on room cells; and pass `is_active: true` whenever setting a price or stock in `setRoomPriceField()`, `onTicketChange()`, and `applyRangeForRow()`.

### R2A-2. Admin order wizard `validateCoupon()` omits `user_email`, blocking all coupons with `usage_limit_per_user > 0`
- Severity: high
- Category: logic
- Location: vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:230-258, 274-279
- Problem: In Step 2 ("Mã giảm giá") of `OrderCreateView.vue`, `validateCoupon()` calls `couponsApi.validate()` with `{ code, order_subtotal, room_id, booking_type }` but omits `user_email: wizard.value.customer.email`. On the backend (`CouponActionController::validateCoupon` → `CouponService::checkCouponLevelRules`, lines 370-381), any coupon with `usage_limit_per_user > 0` requires a non-empty `user_email` even when `$isStaff === true`, returning `valid: false` with `"Mã yêu cầu email"`. Because `nextStep()` (line 275) blocks advancing past Step 2 when `couponValid !== true`, staff cannot use any per-user limited coupon (including all bulk-generated coupons from `CouponBulkView.vue`, which default to `usage_limit_per_user: 1`). Additionally, the watcher at line 230 does not reset `couponValid` when `wizard.value.customer.email` is modified in Step 0.
- Failure scenario: Admin generates a batch of coupons in `CouponBulkView` (default `usage_limit_per_user = 1`) or creates a single coupon with `usage_limit_per_user = 1`. In `OrderCreateView`, admin fills customer phone, name, and email `khach@example.com` in Step 0, selects a room in Step 1, enters the coupon code in Step 2, and clicks "Kiểm tra". The API responds with `"Mã yêu cầu email"`, `couponValid` becomes `false`, and clicking "Tiếp" is blocked.
- Suggested fix: Pass `user_email: wizard.value.customer.email.trim() || undefined` in `validateCoupon()`, and include `() => wizard.value.customer.email` in the coupon reset watcher at line 231.

### R2A-3. `InvoicePreview.vue` renders `order.customer_vat` as raw JSON and displays post-discount line totals that mismatch `Tạm tính (trước giảm giá)`
- Severity: high
- Category: data
- Location: vielimousine-child/admin-app/src/components/InvoicePreview.vue:70-74, 133-135, 179-201
- Problem: Two defects exist in the Vue tax invoice preview (the primary print/PDF path via `window.print()`):
  1. `order.customer_vat` returned by `GET /orders/{id}/invoice/data` (`OrderRepository.php:59`) is a decoded JSON object (`{ company_name, tax_code, address, email }`), not a string. `InvoicePreview.vue:133-135` checks `v-if="isTax && order.customer_vat"` (which is truthy even for an empty object `{}`) and interpolates `{{ order.customer_vat }}`, printing raw JSON onto the invoice instead of rendering `company_name`, `tax_code`, and `address` as `tax-invoice.php:138-154` and `OrderDetailView.vue:71-75` do.
  2. In `vie_order_item` (`OrderService.php:364-365`), `it.line_total` is stored net of `it.line_discount`. Unlike `tax-invoice.php:174` (`$lineTotal = (int) $it['line_total'] + (int) $it['line_discount']`), `InvoicePreview.vue:70-74, 179-181` renders post-discount `it.line_total` in the item table while the totals table below displays `Tạm tính (trước giảm giá): order.subtotal` (pre-discount) and subtracts `Giảm giá: -order.discount`, making the item column sum disagree with `Tạm tính (trước giảm giá)`.
- Failure scenario: An order with subtotal `2.000.000 ₫`, coupon discount `200.000 ₫` (`it.line_discount = 200000`, `it.line_total = 1800000`, `order.total = 1800000`), and customer VAT info `{ company_name: "Công ty A", tax_code: "0312345678" }` is opened in `InvoiceDialog` with template "Hoá đơn bán hàng". The customer block prints `Mã số thuế khách hàng: { "company_name": "Công ty A", "tax_code": "0312345678" }`, while the item row shows `Thành tiền: 1.800.000 ₫` followed by `Tạm tính (trước giảm giá): 2.000.000 ₫` and `Giảm giá: −200.000 ₫`.
- Suggested fix: Normalize `order.customer_vat` as an object (checking `company_name || tax_code || address` and rendering those fields individually), and compute gross item total `Number(it.line_total ?? 0) + Number(it.line_discount ?? 0)` for `unitPrice(it)` and the `Thành tiền` column in `InvoicePreview.vue` to match `tax-invoice.php`.

### R2A-4. `ReportsView.vue` multi-sales filter breaks `/orders` query and "Thực thu" (`filteredPayments`) still drops prior-period order payments when filtered by sales or source
- Severity: medium
- Category: logic
- Location: vielimousine-child/admin-app/src/views/reports/ReportsView.vue:115-128, 166, 218-254
- Problem:
  1. When 2 or more sales staff are selected in the "Nhân viên sales" `MultiSelect`, `reload()` sets `orderParams.sales_user_id = selectedSalesUserIds.value.join(',')` (e.g. `"3,7"`). However, `OrderRepository::filterConfig()` (`OrderRepository.php:101`) defines `sales_user_id` with `'type' => 'exact'` (`WHERE sales_user_id = %s`), not `'in'`. Passing a comma-separated string causes MySQL to match only the leading integer (or none), silently dropping all orders belonging to the 2nd+ selected sales users.
  2. Although `PaymentLogRepository::all()` (`PaymentLogRepository.php:197, 319-376`) now attaches `sales_user_id` and `source` directly to each payment row to fix NEW-1, `ReportsView.vue:242-250` never reads `p.sales_user_id` or `p.source`. Instead, when `hasSalesFilter` or `hasSourceFilter` is active, `filteredPayments` looks up `ordersById.value.get(p.order_id)` (which only contains orders created within `[dateFrom, dateTo]`), dropping any payment collected in the report period for an order created before `dateFrom`.
- Failure scenario:
  1. Admin selects two sales staff (IDs 3 and 7) in Reports: `GET /orders?sales_user_id=3,7` executes `WHERE sales_user_id = '3,7'`, returning only user 3's orders; user 7's revenue, receivables, and sales breakdown disappear.
  2. An order created on `2026-10-25` by sales user 3 is paid on `2026-11-05`. Admin views Reports for `2026-11-01`..`2026-11-24` filtered by sales user 3: `ordersById` does not contain the October order, so `filteredPayments` drops the November payment from "Thực thu".
- Suggested fix: In `ReportsView.vue`, only send `orderParams.sales_user_id` when `selectedSalesUserIds.value.length === 1` (relying on `filteredOrders` client-side filtering when multiple sales IDs are selected, or change `OrderRepository` `sales_user_id` filter type to `'in'`), and in `filteredPayments` read `p.sales_user_id` and `p.source` first before falling back to `ordersById.value.get(p.order_id)`.

### R2A-5. `BookingQuoteDetailView.vue` keeps stale server `form.lines` when editing a saved draft and repricing fails, showing wrong totals and bypassing publish guard
- Severity: medium
- Category: logic
- Location: vielimousine-child/admin-app/src/views/booking-quotes/BookingQuoteDetailView.vue:120-145, 238-253, 279-323
- Problem: When an existing draft quote with saved `lines` is loaded, `form.value.lines` holds the server-generated lines from the previous save. When the user changes the room, dates, or guest counts in `selection`, `syncSelection()` updates `form.value.items` but leaves `form.value.lines` untouched. If `runQuote()` fails (e.g. `quoteApi.quote` returns an error) or the user enters invalid dates (`checkout <= checkin`), `pricing.value` is reset to `null`, causing `amounts` (line 121) and `previewLines` (line 144) to fall back to the stale `form.value.lines` from the previous room/dates. Moreover, `validate(true)` (line 309) only checks `form.value.items.length > 0 && form.value.lines.length === 0 && !pricing.value`, so the non-empty stale `form.value.lines` bypasses the client-side publish check.
- Failure scenario: Staff opens a saved draft quote for Room A (`subtotal = 3.000.000 ₫`, `form.lines` has 1 line for Room A). Staff switches the room dropdown to Room B on dates where `quoteApi.quote` fails with an error toast. `pricing.value` becomes `null`, but the sidebar "Tóm tắt báo giá", Section 2 "Chi tiết giá từ máy chủ", and "Xem trước" still display `3.000.000 ₫` and Room A's line, and clicking "Phát hành" is not blocked by `validate(true)`.
- Suggested fix: In `syncSelection()` (when `!multiItemQuote.value`), clear `form.value.lines = []` whenever `selection` changes away from the saved item, or require `pricing.value !== null` in `validate(true)` whenever `!multiItemQuote.value && form.value.items.length > 0`.

### R2A-6. Saving an order draft in `OrderCreateView.vue` drops `customer_id` and overwrites `draft_payload` quote metadata
- Severity: medium
- Category: data
- Location: vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:123-129, 307-346, 426-443
- Problem: When a draft order is created from a booking quote (`BookingQuoteService::orderDraftPayload`, lines 325-380), `vie_order.customer_id` is populated and `draft_payload` stores `customer_id`, `quote_code`, `quote_public_id`, and `quote_receipts`. When that draft is loaded in `OrderCreateView.vue` and the operator clicks "Lưu nháp" (`saveDraft()`), `buildDraftBody()` (lines 307-328) omits `customer_id` and replaces `draft_payload` with `{ wizard: w, stepIndex: stepIndex.value }`. Because `OrderDraftService::buildRow()` (`OrderDraftService.php:127`) sets `'customer_id' => isset($data['customer_id']) ... ? (int) $data['customer_id'] : null`, `PUT /orders/draft/{id}` overwrites `vie_order.customer_id` with `null` and strips the top-level quote metadata from `draft_payload`. Similarly, `pickCustomer()` (line 123) never records `c.id` when selecting an existing customer in Step 0.
- Failure scenario: Staff creates an order draft from a published quote linked to Customer #42 (the draft appears under Customer #42's order history in `CustomerDetailView`). Staff opens the draft in `OrderCreateView`, edits a note, and clicks "Lưu nháp". `PUT /orders/draft/{id}` sets `customer_id = NULL` on the draft row, so the draft vanishes from Customer #42's profile in `CustomerDetailView`.
- Suggested fix: Preserve `customer_id` (from `payload.customer_id ?? payload.wizard?.customer?.id ?? resp.data.customer_id` on load, and `c.id` in `pickCustomer()`, clearing it if `wizard.customer.phone` is manually changed) and include `customer_id` in `buildDraftBody()`, while merging existing `draft_payload` metadata instead of overwriting it.

---

## Summary

| Severity | Count |
|---|---|
| high | 3 |
| medium | 3 |
| low | 0 |
| **Total** | **6** |
