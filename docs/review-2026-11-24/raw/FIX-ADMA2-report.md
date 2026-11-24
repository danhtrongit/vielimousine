# FIX-ADMA2 Report

## Items

### 1. ADM1-12 remainder — FIXED
- **What changed:**
  - `vielimousine-child/admin-app/src/views/booking-quotes/BookingQuotePreview.vue:15-54, 92-119, 159-168`:
    - Added `isServerLocked` (`props.quote && (props.quote.status !== 'draft' || props.quote.payment_status !== 'unpaid')`) so non-editable (published/expired/revoked/paid) quotes display server-stored `subtotal`, `total`, `deposit_amount`, `remaining_amount`, `discount`, and `lines` instead of recomputed form/prop values.
    - Added `needsPricing` (`!isServerLocked && model.items.length > 0 && displayLines.length === 0 && resolvedAmounts.subtotal === 0`) and rendered `.pricing-empty-state` ("Chưa có giá, bấm Tính giá để xem tạm tính và tiền cọc.") instead of `0đ` totals.
- **Tests added:**
  - `vielimousine-child/admin-app/src/views/booking-quotes/BookingQuotePreview.spec.ts` (2 tests: unpriced draft with room selected shows "Chưa có giá, bấm Tính giá" without `0đ`; published/paid quote displays server-stored totals/deposit instead of recomputed values).

### 2. NEW-1 (medium) — FIXED
- **What changed:**
  - `vielimousine-child/admin-app/src/views/reports/ReportsView.vue:103-163, 209-253` (`reload`, `ordersById`, `filteredPayments`):
    - Verified backend field names in `inc/src/Repository/PaymentLogRepository.php` (`hotel_ids` query param + `attachOrderHotelIds()` returning `hotel_ids: number[]` per row) and `inc/src/Http/Controllers/PaymentLogController.php` (`hotel_ids` comma-separated positive int validation).
    - Forwarded `hotel_ids: selectedHotelIds.value.join(',')` to `paymentsApi.list` in `reload()`.
    - Updated `filteredPayments` to filter by each payment's own `(p.paid_at || p.created_at).slice(0, 10)` within `[dateFrom, dateTo]` and by `p.hotel_ids` directly when present (falling back to `ordersById` only when `p.hotel_ids` is absent or when sales/source filters are active), preserving in-range payments for older orders.
- **Tests added:**
  - `vielimousine-child/admin-app/src/views/reports/ReportsView.spec.ts`: added test verifying in-range `paid_at` payments of older orders with `hotel_ids` are retained under hotel filter and out-of-range `paid_at` rows are excluded.

### 3. ADM1-19 UI — FIXED
- **What changed:**
  - `vielimousine-child/admin-app/src/views/reports/ReportsView.vue:165-199` (`orderMatchesHotels`, `filteredOrders`):
    - Matched orders by `o.hotel_ids` when `Array.isArray(o.hotel_ids)`.
    - Removed substring `raw.includes(name)` fallback; when `hotel_ids` is absent on order rows, splits `decodeEntities(o.hotel_names)` by comma and matches by exact trimmed equality (`raw === name || tokens.includes(name)`), with a `TODO(backend)` comment referencing `OrderRepository::attachItemAggregates`.
- **Tests added:**
  - `vielimousine-child/admin-app/src/views/reports/ReportsView.spec.ts`: added test verifying `"Vie Hotel"` matches `"Vie Hotel"` and `"Vie Hotel, Vie Hotel 2"` but does NOT match `"Vie Hotel 2"`, and explicit `hotel_ids` takes precedence over `hotel_names`.

### 4. ReportsView 403 handling — FIXED
- **What changed:**
  - `vielimousine-child/admin-app/src/views/reports/ReportsView.vue:47-53, 98-163, 455-505` (`isForbiddenError`, `reload`, template):
    - Replaced `Promise.all` with `Promise.allSettled` + `reloadSeq` guard.
    - Tracks `ordersForbidden` / `paymentsForbidden` and `ordersError` / `paymentsError` per endpoint; 403 responses do not trigger `notify.apiError` (no global error toast).
    - Shows summary counts only for endpoints that loaded, and renders inline Vietnamese `<Message>` notices for restricted/errored tabs while keeping loaded tabs (e.g. `ByHotelReport`) visible.
  - `vielimousine-child/admin-app/src/views/reports/OverviewReport.vue:2-53`:
    - Added optional `ordersRestricted` / `ordersError` props to show an inline notice for order-dependent sections while keeping `ByHotelReport` rendered.
- **Tests added:**
  - `vielimousine-child/admin-app/src/views/reports/ReportsView.spec.ts`: added test mocking 403 on `/orders` and `/payments` with `/reports/by-hotel` succeeding; verified `notify.apiError` is not called, inline Vietnamese notices render, and "Theo khách sạn" stays visible.

### 5. AUTH-7 UX — FIXED
- **What changed:**
  - `vielimousine-child/admin-app/src/views/orders/OrderDetailView.vue:38, 82-86, 122-135, 592-612` (`canManagePayments`, `openCancelDialog`, `doCancel`, cancel dialog template):
    - Added `canManagePayments = computed(() => auth.can('vie_manage_payments'))`.
    - When lacking `vie_manage_payments`, `openCancelDialog()` initializes `cancelRefundAmount = 0`, the dialog hides the "Số tiền hoàn (VND)" `InputNumber` and displays "Hoàn tiền do kế toán/quản trị xử lý.", and `doCancel()` forces `refund = 0`.
- **Tests added:**
  - `vielimousine-child/admin-app/src/views/orders/OrderDetailView.spec.ts`: added 2 tests verifying cancel dialog behavior with and without `vie_manage_payments`.

## Verification Tails
- `cd vielimousine-child/admin-app && npx vue-tsc --noEmit` -> exit 0 (clean).
- `cd vielimousine-child/admin-app && npx vitest run`:
  ```
   Test Files  25 passed (25)
        Tests  79 passed (79)
     Start at  14:58:59
     Duration  3.98s (transform 2.73s, setup 0ms, collect 8.41s, tests 1.39s, environment 10.17s, prepare 1.42s)
  ```

## Blocked / handoff
- `OrderRepository::attachItemAggregates` (`vielimousine-child/inc/src/Repository/OrderRepository.php`) does not yet return `hotel_ids[]` per order row or filter orders by `hotel_ids` server-side; `ReportsView.vue` currently keeps the exact-name split fallback with a `TODO(backend)` comment.
- `PaymentLogRepository` (`vielimousine-child/inc/src/Repository/PaymentLogRepository.php`) supports `hotel_ids`, `date_from`/`date_to` (`created_at`), but does not yet filter/return `sales_user_id` or `source` on payment rows; when sales/source filters are active in `ReportsView.vue`, payments still match via `ordersById`.
