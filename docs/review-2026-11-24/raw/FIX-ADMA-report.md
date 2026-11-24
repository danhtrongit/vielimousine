# FIX-ADMA Report

## Status per ID

### Requested Medium / High-impact Findings
- **ADM1-1**: **FIXED** — `OrderCreateView.vue:runQuote`, `validateCoupon`, `totalAfterCoupon`, `buildDraftBody`, Step 1 & Step 4 template: quotes all `wizard.items` via `Promise.all`, computes `combinedSubtotal`, validates coupon against combined subtotal, renders per-item rows on Step 4.
- **ADM1-2**: **FIXED** — `OrderCreateView.vue` (`watch([() => wizard.couponCode, quote], ..., { flush: 'sync' })`, `nextStep`): resets `couponValid`, `couponDiscount`, `couponMessages` on code/quote change; blocks advancing past Step 2 if `couponCode` is non-empty and `couponValid !== true`.
- **ADM1-5**: **FIXED** — `OrderDetailView.vue:load`, `watch(orderId, load)`, template `v-else`: adds `loadError` state, error block with retry button and `/orders` link, and watches `orderId`.
- **ADM1-7**: **FIXED** — `OrderListView.vue:exportAll`: forwards `route.query` filters and sort, paginates via `fetchAllPaginated`, uses `ymdLocal(new Date())` filename.
- **ADM1-11**: **FIXED** — `bookingQuoteForm.ts:quoteAmounts`, `validateQuote`, `BookingQuoteDetailView.vue:validate`: adds `subtotalOverride` parameter; passes `pricing.value?.subtotal ?? null` so discounts on new/unsaved quotes validate against live pricing.
- **ADM1-12**: **FIXED** — `BookingQuotePreview.vue`, `BookingQuoteDetailView.vue:previewLines`: passes live `amounts` and synthesized `previewLines` from `pricing.value` into `BookingQuotePreview`.
- **ADM1-14**: **FIXED** — `CustomerDetailView.vue:load`, `watch(id, load)`, template: separates `customersApi.get` and `ordersApi.list` error handling, adds `v-else` error state with retry and `/customers` link, watches `id`, renders draft orders as `Nháp #<id>` linking to `/orders/new?draft=<id>`.
- **ADM1-16**: **FIXED** — `RevenueReport.vue`, `ByHotelReport.vue`, `ReportsView.vue:exportHeaders`, `rowToCells`: uses `useCostVisibility()` (`canViewCost`) to gate cost/profit KPI cards, bar chart dataset, table columns, and CSV headers/rows.
- **ADM1-17**: **FIXED** — `reportHelpers.ts:countsAsRevenue`, `countsAsActiveOrder`, `fetchAllPaginated`; `DashboardView.vue`, `RevenueReport.vue`, `BySourceReport.vue`, `BySalesReport.vue`, `ReceivableReport.vue`, `ReportsView.vue`: excludes `draft`, `cancelled`, `no_show` from revenue and `draft`/`cancelled` from daily order counts; paginates all list pulls.
- **ADM1-18**: **FIXED** — `reportHelpers.ts:netPaidFromPayments`, `DashboardView.vue:paid30d`, `ReceivedCashReport.vue:aggregated`: subtracts `refund` and `void` rows from cash inflows; `ReceivedCashReport.vue` shows gross, refunds/voids, and net (`amount`).
- **ADM1-19**: **FIXED (client-side)** — `ReportsView.vue:filteredOrders`, `filteredPayments`, `watch`: watches `selectedHotelIds`, filters `orders` client-side by hotel ID (if present) or decoded `hotel_names`, and restricts `payments` to `filteredOrders` IDs whenever order-level filters are active. (Backend `OrderRepository` `hotel_id` filter handed off below.)
- **ADM1-20**: **FIXED** — `DashboardView.vue:load`: uses `Promise.allSettled`, skips `paymentsApi.list` when lacking `vie_view_all_orders`, hides "Đã thu 30 ngày" when payments fail/403, and renders error state with retry if orders fail.
- **ADM1-23**: **FIXED** — `composables/useCsvExport.ts:escapeCsvCell`: prefixes cells matching `/^[=+\-@\t\r]/` (excluding plain numbers `/^-?\d+(\.\d+)?$/`) with `'` and quotes cells containing `\r`.

### Additional ADM1 Low Findings Fixed in Owned Files
- **ADM1-3**: **FIXED** — `OrderCreateView.vue:runQuote`, `onChildAgesChange`, `normalizeChildAges`, footer button: adds `quoteSeq` race guard, clears `quote`/`quotes` at start, disables "Tiếp" while `quoting`, coerces/validates `child_ages` (`0..17`), disables duplicate draft/submit clicks.
- **ADM1-4**: **FIXED** — `OrderCreateView.vue:parseLocalDate`, Step 4 template: uses `labelSource(wizard.source)`, `"Ghi chú:"` label, and local-midnight `Date` parsing (`T00:00:00`).
- **ADM1-6 (admin-app residual)**: **FIXED** — `OrderDetailView.vue:addPayment`, payment dialog: validates `amount <= order.paid_amount` for `refund`/`void`, disables "Ghi thanh toán" on `draft`, replaces raw `<input>` with `<InputText>` and `for`/`id` labels.
- **ADM1-8**: **FIXED** — `OrderListView.vue`: replaces draft `<a @click>` with `<RouterLink>` and adds `aria-label` + `title` on row action buttons.
- **ADM1-9**: **FIXED** — `PaymentLedgerView.vue:exportAll`: forwards `route.query` filters, paginates via `fetchAllPaginated`, exports signed amounts (negative for `refund`/`void`), uses `ymdLocal(new Date())` filename.
- **ADM1-10**: **FIXED** — `PaymentLedgerView.vue:filterSchema`: relabels `order_id` filter to `"ID đơn (số)"`.
- **ADM1-13**: **FIXED** — `BookingQuoteDetailView.vue:load`, Section 4 template: restores Section 4 inputs (`title`, `greeting`, `description`) and awaits `lookup.ensureLoaded()`.
- **ADM1-15**: **FIXED** — `CustomerListView.vue`: adds `aria-label="Xem hồ sơ khách hàng"` and `title="Xem chi tiết"`.
- **ADM1-21**: **FIXED** — `ByHotelReport.vue`, `BySalesReport.vue`, `BySourceReport.vue`, `ReceivedCashReport.vue`: adds `field="revenue"` / `field="amount"` to sortable columns.
- **ADM1-22**: **FIXED** — `ReceivableReport.vue`, `ReceivedCashReport.vue`, `RevenueReport.vue`, `ByHotelReport.vue`, `BySalesReport.vue`, `BySourceReport.vue`: compares `o.checkin < ymdLocal(new Date())` for overdue, uses `labelOrderStatus`/`labelPaymentMethod` in CSV exports, and uses `ymdLocal(new Date())` for CSV filenames.

## Tests Added / Extended
- `vielimousine-child/admin-app/src/composables/useCsvExport.spec.ts` (new, 3 tests)
- `vielimousine-child/admin-app/src/views/orders/OrderCreateView.spec.ts` (new, 2 tests)
- `vielimousine-child/admin-app/src/views/orders/OrderDetailView.spec.ts` (+1 test)
- `vielimousine-child/admin-app/src/views/orders/OrderListView.spec.ts` (+1 test)
- `vielimousine-child/admin-app/src/views/booking-quotes/bookingQuoteForm.spec.ts` (+1 test)
- `vielimousine-child/admin-app/src/views/booking-quotes/BookingQuoteDetailView.spec.ts` (+1 test)
- `vielimousine-child/admin-app/src/views/customers/CustomerDetailView.spec.ts` (new, 2 tests)
- `vielimousine-child/admin-app/src/views/dashboard/DashboardView.spec.ts` (new, 2 tests)
- `vielimousine-child/admin-app/src/views/reports/ReportsView.spec.ts` (new, 4 tests)

## Verification Tails
- `cd vielimousine-child/admin-app && npx vue-tsc --noEmit`: exited 0 (no errors).
- `cd vielimousine-child/admin-app && npx vitest run`:
```
 Test Files  14 passed (14)
      Tests  49 passed (49)
   Start at  14:04:19
   Duration  2.36s (transform 1.93s, setup 0ms, collect 5.23s, tests 575ms, environment 5.40s, prepare 856ms)
```

## Blocked / Handoff
- **ADM1-19 (backend `hotel_id` filter on `GET /orders`)**: `inc/src/Repository/OrderRepository.php` is outside FIX-ADMA ownership. Currently `OrderRepository` returns `hotel_names` (not `hotel_ids`) and does not support filtering `/orders` by `hotel_id`/`hotel_ids`; `ReportsView.vue` currently filters `orders` client-side via `hotel_ids` (if present) or decoded `hotel_names` fallback. Add `hotel_id` filter + `hotel_ids` aggregate in `OrderRepository` for exact ID filtering.
- **ADM1-24 (`stores/lookup.store.ts` & `composables/useFormat.ts`)**: Shared with non-owned views (`hotels`, `pricing`, `coupons`, `rooms`, `setup`), so not edited by FIX-ADMA (already listed/handled outside ADM1 owned scope).
- **ADM1-6 (backend refund/void upper bound)**: Per `ADM1.verified.md`, server-side enforcement belongs in `PaymentLedger` (PAY-4); client-side validation added in `OrderDetailView.vue`.
