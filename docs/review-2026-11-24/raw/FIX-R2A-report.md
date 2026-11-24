# FIX-R2A Report

## Status per ID

| ID | Severity | Status | Summary |
|---|---|---|---|
| R2A-3 | high | FIXED | Structured `customer_vat` rendering + gross item prices/totals mirroring `tax-invoice.php` |
| R2A-1 | medium | FIXED | Inactive ticket fallback, room "Đóng bán" cell state, reopen on edit/range/menu |
| R2A-2 | medium | FIXED | `validateCoupon()` sends `user_email`, resets on email change, non-blocking Step-2 advance on failure |
| R2A-4 | medium | FIXED | Multi-sales filter client-side when >1 selected; `filteredPayments` uses payment `sales_user_id`/`source` and `paid_at` range |
| R2A-5 | low | FIXED | Clear stale `form.lines` when selection changes / repricing fails or dates invalid |
| R2A-6 | low | FIXED | Preserve `customer_id` and `draft_payload` quote metadata when saving/updating order drafts |

---

## Changes Made

### R2A-3 — `InvoicePreview.vue`
- `vielimousine-child/admin-app/src/components/InvoicePreview.vue:totalsRaw` — mirrored `inc/templates/invoice/tax-invoice.php` subtotal/discount invariants (`rawSubtotal > 0 && rawSubtotal >= total ? subtotal - total : total + rawDiscount`) and integer reverse VAT (`preTax = round(total * 100 / (100 + vatRate))`, `tax = total - preTax`).
- `vielimousine-child/admin-app/src/components/InvoicePreview.vue:customerVat` — normalized `order.customer_vat` (object, JSON string, or plain string; empty `{}` returns `null`) and rendered `Đơn vị mua hàng`, `MST khách hàng`, `Địa chỉ xuất hoá đơn` individually instead of raw JSON.
- `vielimousine-child/admin-app/src/components/InvoicePreview.vue:grossLine`, `displayLineTotal`, `unitPrice` — computed gross line `round(line_total + line_discount)` for `unitPrice()` and `tax_invoice` `Thành tiền` column while keeping net `line_total` on `receipt`.

### R2A-1 — `UnifiedMatrixView.vue`, `RowActionMenu.vue`
- `vielimousine-child/admin-app/src/views/pricing/UnifiedMatrixView.vue:getTicketPrice`, `hasTicketOverride` — treated `is_active === false` ticket rows as no override (falling back to `hotel.default_ticket_price`).
- `vielimousine-child/admin-app/src/views/pricing/UnifiedMatrixView.vue:isRoomClosed`, template — surfaced `is_active === false` on `room-price` and `room-stock` cells with `.cell.closed` and `"Đóng bán"` pill + legend entry.
- `vielimousine-child/admin-app/src/views/pricing/UnifiedMatrixView.vue:onTicketChange`, `setRoomPriceField`, `flush`, `applyRangeForRow`, `fillRowFromCell`, `reopenRow` — included `is_active: true` when editing ticket/room price/room stock, in `applyRangeForRow` payloads, and added `reopenRow()` (`roomPricesApi.bulk(..., { is_active: true })`); preserved `is_active` when only editing `extra_adult_price`.
- `vielimousine-child/admin-app/src/views/pricing/RowActionMenu.vue` — added optional `canReopen` prop and `"Mở bán khoảng ngày"` action emitting `reopen`.

### R2A-2 — `OrderCreateView.vue`
- `vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:validateCoupon`, `watch` — passed `user_email: wizard.value.customer.email.trim() || undefined`; added `() => wizard.value.customer.email` to the coupon reset watcher; added `couponRequiresEmailHint` message guiding staff to Step 1 when `"Mã yêu cầu email"` is returned; populated `couponMessages` on API error catch.
- `vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:nextStep`, `submit` — kept blocking only when `couponValid === null` (unvalidated); when `couponValid === false`, cleared the failed coupon and allowed advancing past Step 2 without hard-blocking; ensured `submit()` does not send failed `coupon_code`.

### R2A-4 — `ReportsView.vue`, `types/order.ts`
- `vielimousine-child/admin-app/src/types/order.ts:Payment` — added optional `sales_user_id`, `source`, `order_created_at`, and `hotel_ids` fields.
- `vielimousine-child/admin-app/src/views/reports/ReportsView.vue:reload` — sent `orderParams.sales_user_id` only when `selectedSalesUserIds.length === 1` (relying on `filteredOrders` client-side filter for multi-sales); switched `paymentParams` to `paid_at_from` / `paid_at_to`.
- `vielimousine-child/admin-app/src/views/reports/ReportsView.vue:filteredPayments` — read `p.sales_user_id` and `p.source` directly when defined (`!== undefined`), falling back to `ordersById` only when undefined.

### R2A-5 — `BookingQuoteDetailView.vue`
- `vielimousine-child/admin-app/src/views/booking-quotes/BookingQuoteDetailView.vue:syncSelection`, `runQuote` — cleared `form.value.lines = []` when the non-multi item selection changes or when `runQuote()` hits invalid dates / API failure, preventing stale amounts/preview lines and ensuring `validate(true)` blocks publishing until repriced.

### R2A-6 — `OrderCreateView.vue`
- `vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:createDefaultWizard`, `pickCustomer`, `buildDraftBody`, `onMounted` — tracked `wizard.customer.id` from `resp.data.customer_id` / payload on draft load and `pickCustomer(c)`, cleared it on manual phone `@input`, sent `customer_id` in `buildDraftBody()`, and merged `loadedDraftPayload` to preserve quote metadata.

---

## Tests Added

- `vielimousine-child/admin-app/src/components/InvoicePreview.spec.ts` (+2 tests): structured `customer_vat` without JSON braces, gross item price/total matching pre-discount subtotal, empty `{}` `customer_vat`, and `receipt` net `line_total`.
- `vielimousine-child/admin-app/src/views/pricing/UnifiedMatrixView.spec.ts` (+1 test): inactive ticket fallback to default, `"Đóng bán"` on inactive room cells, `extra_adult_price` preserving `is_active: false`, `price` edit / `applyRangeForRow` / `reopenRow` sending `is_active: true`.
- `vielimousine-child/admin-app/src/views/orders/OrderCreateView.spec.ts` (+2 tests): `user_email` sent in `validateCoupon()`, reset on email change, non-blocking Step-2 advance on failed coupon; `customer_id` and `draft_payload` metadata preserved in `saveDraft()`.
- `vielimousine-child/admin-app/src/views/reports/ReportsView.spec.ts` (+1 test): multi-sales omitting `sales_user_id` on `/orders`, `paid_at_from`/`paid_at_to` on `/payments`, and `filteredPayments` keeping prior-period order payments via payment `sales_user_id`/`source`.
- `vielimousine-child/admin-app/src/views/booking-quotes/BookingQuoteDetailView.spec.ts` (+1 test): stale `form.lines` cleared and publish blocked when selection changes and repricing fails.

---

## Verification

Command: `cd vielimousine-child/admin-app && npx vue-tsc --noEmit && npx vitest run`

```text
 Test Files  26 passed (26)
      Tests  92 passed (92)
   Start at  16:20:05
   Duration  4.50s (transform 2.96s, setup 0ms, collect 9.11s, tests 2.26s, environment 11.59s, prepare 1.66s)
```

---

## Blocked / Handoff

- **PHP backend (`OrderRepository::filterConfig`, `OrderDraftService::update`, `RoomPriceBulkService` PHP unit test)**: Per task rules, no PHP files were edited.
  - Optional backend optimization for R2A-4: changing `OrderRepository::filterConfig()['sales_user_id']` from `'exact'` to `'in'` would allow server-side multi-sales filtering; current admin-app works without it by filtering client-side when `selectedSalesUserIds.length > 1`.
  - Optional PHP test for R2A-1: add a PHP unit test asserting `RoomPriceBulkService::bulkUpsert` / `TicketPriceBulkService::bulkUpsert` with `is_active: true` + `price`/`ticket_price` reactivates a row previously set to `is_active = 0`.
