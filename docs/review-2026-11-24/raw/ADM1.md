# ADM1 Review Report — Admin SPA (Sales Operations)

Scope: `vielimousine-child/admin-app/src/views/orders/**`, `views/payments/**`, `views/booking-quotes/**`, `views/customers/**`, `views/dashboard/**`, `views/reports/**`, plus `api/`, `types/`, `stores/`, `composables/` used by those views.

---

### ADM1-1. Multi-item quote draft loses items 2..N in price preview, coupon validation, and confirmation step
- Severity: high
- Category: logic
- Location: vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:69-75,135-165,173-190,213-238,259-285,495-520
- Problem: When a draft order originates from a multi-room booking quote, `wizard.items` holds all room selections while `wizard.item` mirrors only the first selection. However, `runQuote()` only prices `wizard.item`, `validateCoupon()` validates against that single item's subtotal, `buildDraftBody()` saves only that single item's subtotal/total to the draft record, and Step 4 ("Xác nhận đơn") displays only the first room and single-item total. When the user clicks "Tạo đơn", `submit()` sends all items in `wizard.items` to `ordersApi.create()`, creating an order whose actual server total is much higher than the confirmed preview.
- Failure scenario: Convert a 2-room Booking Quote (e.g. Room A 3,000,000đ + Room B 4,000,000đ) into an order draft and open it in `/orders/new?draft=<id>`. Step 1 and Step 4 show only Room A and a total of 3,000,000đ, but clicking "Tạo đơn" submits both Room A and Room B, charging the customer 7,000,000đ.
- Suggested fix: Quote and display all items in `wizard.items` (or sum per-item quotes), validate coupons against the combined subtotal, and render every item on the confirmation card.

### ADM1-2. Stale or unvalidated coupon state causes confirmation total to diverge from created order
- Severity: high
- Category: logic
- Location: vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:135-190,213-216,259-285,454-472,510-516
- Problem: `couponDiscount` and `couponValid` are only updated when the user explicitly clicks "Kiểm tra" in Step 2. Editing or clearing `wizard.couponCode`, or going back to Step 1 and changing rooms/dates/guests (`runQuote()`), does not reset or re-validate `couponDiscount`. Consequently, `totalAfterCoupon` on Step 4 can subtract a stale discount that no longer applies (or send an unvalidated `coupon_code` on submit).
- Failure scenario: Validate a 500,000đ coupon on Step 2, then clear the coupon input (or go back to Step 1 and switch to a cheaper 1-night stay) without clicking "Kiểm tra". Step 4 still displays `-500.000đ` in `totalAfterCoupon`, whereas `submit()` sends `coupon_code: null` (or a now-invalid coupon), producing a different server total or an unexpected creation error.
- Suggested fix: Watch `wizard.couponCode` and `quote` to reset `couponValid = null` and `couponDiscount = 0` whenever the code or quote changes, and block advancing past Step 2 if `wizard.couponCode.trim()` is non-empty but `couponValid !== true`.

### ADM1-3. "Tiếp" button on order wizard allows advancing while quote request is in-flight or racing
- Severity: medium
- Category: logic
- Location: vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:135-165,200-205,410-420,531-537
- Problem: `runQuote()` does not clear `quote.value` before starting a new async request, has no request sequence guard against out-of-order responses (e.g. rapid `@input="runQuote"` on `InputNumber`), and the "Tiếp" button is not disabled while `quoting` is `true`. In addition, `<Chips v-model="wizard.item.child_ages">` pushes raw string tokens into `child_ages` (`number[]`) without numeric coercion or age range (0–17) validation.
- Failure scenario: Select a valid room/date (quote succeeds), then change check-out to an unavailable date and immediately click "Tiếp" while the spinner is active. `nextStep()` sees the previous non-null `quote.value` and advances to Step 2 with an invalid/unavailable selection.
- Suggested fix: Clear `quote.value = null` at the start of `runQuote()`, guard with a monotonic request counter, disable the "Tiếp" button while `quoting` is `true`, and coerce/validate `child_ages` entries as integers in `0..17`.

### ADM1-4. Order confirmation step shows raw source slug, English "Note:" label, and UTC-parsed DatePicker values
- Severity: low
- Category: ui
- Location: vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:395-406,517-518
- Problem: On Step 4 ("Xác nhận đơn"), line 517 renders the raw `wizard.source` slug (e.g. `admin`, `walkin`) instead of using `labelSource(wizard.source)`, and line 518 uses the English label `"Note:"` instead of `"Ghi chú:"`. Additionally, lines 395 and 403 pass `new Date(wizard.item.checkin)` to `DatePicker`, which parses `YYYY-MM-DD` strings as UTC midnight rather than local time.
- Failure scenario: Create an order with source "Khách vãng lai" (`walkin`) and a customer note; Step 4 displays `Nguồn: walkin` and `Note: ...`.
- Suggested fix: Use `labelSource(wizard.source)` on line 517, change `"Note:"` to `"Ghi chú:"` on line 518, and parse `YYYY-MM-DD` strings in local time (e.g. `new Date(str + 'T00:00:00')`).

### ADM1-5. OrderDetailView has no error state on load failure and ignores route param changes
- Severity: medium
- Category: ux
- Location: vielimousine-child/admin-app/src/views/orders/OrderDetailView.vue:90-108,305-310
- Problem: The template only branches on `v-if="loading"` and `v-else-if="order"`, with no `v-else` error/empty state when `ordersApi.get()` fails. Furthermore, `load()` is only called in `onMounted` without watching `route.params.id`, so navigating directly from one order detail URL to another leaves stale order data on screen.
- Failure scenario: Open `/orders/999999` (non-existent or unauthorized order). After the toast disappears, the main content area is completely blank with no explanation, retry button, or back navigation.
- Suggested fix: Add an error ref and a `v-else` block with an error message, retry button, and link back to `/orders`, plus `watch(() => route.params.id, load)`.

### ADM1-6. Payment dialog in OrderDetailView lacks refund upper-bound validation, uses wrong capability gate, and renders unlabelled raw input
- Severity: medium
- Category: validation
- Location: vielimousine-child/admin-app/src/views/orders/OrderDetailView.vue:136-160,323-331,594-646
- Problem: `addPayment()` only checks `amount <= 0` and does not validate that a `refund` or `void` amount does not exceed `order.paid_amount` (unlike `doCancel()`). The "Ghi thanh toán" button is gated by `<Can :cap-any="['vie_manage_payments', 'vie_view_all_orders']">`, exposing the mutation button to read-only users who have `vie_view_all_orders` but not `vie_manage_payments` (and allowing it on `draft` orders). Inside the dialog, `transaction_id` uses a raw `<input type="text">` instead of PrimeVue `InputText` and form labels lack `for`/`id` bindings.
- Failure scenario: Staff selects "Hoàn tiền" (`refund`) on an order with `paid_amount = 1,000,000đ` and enters `5,000,000đ`; the UI submits the over-refund without client-side warning. Or a user with only `vie_view_all_orders` clicks "Ghi thanh toán" and receives a 403 error on save.
- Suggested fix: Gate "Ghi thanh toán" strictly on `vie_manage_payments` and `order.status !== 'cancelled' && order.status !== 'draft'`, validate `amount <= order.paid_amount` when `type` is `refund` or `void`, and replace `<input type="text">` with `<InputText>` linked to its `<label>`.

### ADM1-7. OrderListView CSV export silently truncates at 100 rows and ignores active table filters
- Severity: high
- Category: data
- Location: vielimousine-child/admin-app/src/views/orders/OrderListView.vue:66-82
- Problem: `exportAll()` calls `ordersApi.list({ per_page: 5000 })` in a single request and passes no filter parameters from `route.query`. Because the backend repository clamps `per_page` to a maximum of 100 (`AbstractRepository::pagination`, as documented in `lookup.store.ts:12-15`), any dataset with more than 100 orders is silently truncated to the first 100 rows while the toast claims `"Đã xuất CSV: 100 dòng"`. It also ignores the user's active status, date range, source, and search filters, and uses UTC `new Date().toISOString().slice(0, 10)` for the filename date.
- Failure scenario: Filter orders by month of November (350 matching orders out of 2,000 total) and click "Xuất CSV". The downloaded CSV contains only the 100 newest unfiltered orders across all dates.
- Suggested fix: Pass active filter query params to `ordersApi.list`, paginate through all pages (using `meta.pagination.total_pages` in batches of 100), and use `ymdLocal(new Date())` for the filename.

### ADM1-8. OrderListView draft link and action buttons lack keyboard and screen-reader accessibility
- Severity: low
- Category: a11y
- Location: vielimousine-child/admin-app/src/views/orders/OrderListView.vue:109,154-159
- Problem: Draft order links are rendered as `<a class="link link-draft" @click="rowClick(data)">` without an `href`, `role="button"`, or `tabindex="0"`, making them unreachable via keyboard Tab/Enter. In the actions column, the view button (`<Button v-else icon="pi pi-eye" text rounded @click="rowClick(data)" />`) has neither `title` nor `aria-label`.
- Failure scenario: A keyboard or screen-reader user navigating the orders table cannot focus or activate draft order links and hears an unlabelled button in the action column.
- Suggested fix: Use `<RouterLink :to="{ path: '/orders/new', query: { draft: String(data.id) } }">` for drafts and add `aria-label="Xem chi tiết"` / `title="Xem chi tiết"` to the icon buttons.

### ADM1-9. PaymentLedgerView CSV export truncates at 100 rows, ignores active filters, and exports unsigned refund amounts
- Severity: high
- Category: data
- Location: vielimousine-child/admin-app/src/views/payments/PaymentLedgerView.vue:62-88
- Problem: `exportAll()` calls `paymentsApi.list({ per_page: 5000 })` without passing active filter parameters from `route.query`, and without paginating beyond the backend's 100-row `per_page` cap. In addition, line 73 exports `p.amount` as a positive number for `refund` and `void` entries (whereas the table renders `−`), making spreadsheet sums of the exported "Số tiền" column overstate net cash received.
- Failure scenario: Filter the payment ledger to a specific date range or payment method with 250 transactions including refunds, then click "Xuất CSV". Only the 100 most recent unfiltered transactions are exported, and refunds appear as positive amounts.
- Suggested fix: Forward active filter params from `route.query`, fetch all pages via pagination metadata, negate `p.amount` (or include a signed column) for `refund`/`void`, and use `ymdLocal(new Date())` for the filename.

### ADM1-10. PaymentLedgerView filter labels numeric `order_id` as "Mã đơn" and only displays internal DB ID
- Severity: medium
- Category: ux
- Location: vielimousine-child/admin-app/src/views/payments/PaymentLedgerView.vue:21-22,109-113
- Problem: The filter schema binds `key: 'order_id'` with label `"Mã đơn"`, which across the rest of the admin app refers to the human-readable booking code (e.g. `VL-20260618-001`), while the table column `"Đơn hàng"` only renders `#{{ data.order_id }}` (the internal database integer ID). Staff searching by booking code in the `"Mã đơn"` filter get no results.
- Failure scenario: A sales agent copies order code `VL-20261124-015` from the order list and pastes it into the `"Mã đơn"` filter on Sổ thanh toán; no payments match because the parameter expects a numeric `order_id`.
- Suggested fix: Either support searching by booking code (`q` / `order_code`) and display `order_code` in the table, or clearly label the filter `"ID đơn (số)"`.

### ADM1-11. BookingQuoteDetailView blocks saving or publishing any new quote with a discount
- Severity: high
- Category: logic
- Location: vielimousine-child/admin-app/src/views/booking-quotes/bookingQuoteForm.ts:97-105,129-135
- Problem: In `BookingQuoteDetailView.vue:111-121`, the live summary computes `subtotal` from `pricing.value?.subtotal` and sets `:max="amounts.subtotal"` on the discount input. However, `persistDraft()` and `requestPublish()` call `validateQuote(form.value)`, which computes `amounts = quoteAmounts(payload)`solely from `payload.lines`. Because `payload.lines` is server-generated on save and is still empty (`[]`) on a new quote (or holds stale lines from the previous save when room/dates are changed on a draft), `quoteAmounts(form.value).subtotal` evaluates to `0` (or the old subtotal) and `payload.discount > amounts.subtotal` falsely fails validation.
- Failure scenario: Open `/booking-quotes/new`, select a room and dates so `Tạm tính` is 5,000,000đ, enter a discount of 200,000đ, and click "Lưu nháp" or "Phát hành". Validation rejects with toast `"Giảm giá không được vượt quá tạm tính."` because `form.lines` is still empty (`subtotal = 0`).
- Suggested fix: Pass the active `pricing.value?.subtotal` into `quoteAmounts()` / `validateQuote()` (or synthesize preview lines from `pricing.value`) when validating before save.

### ADM1-12. BookingQuotePreview shows 0đ / empty lines on unsaved quotes and stale server totals on edited drafts
- Severity: high
- Category: ux
- Location: vielimousine-child/admin-app/src/views/booking-quotes/BookingQuotePreview.vue:13-15,58-75
- Problem: When switching to preview mode (`viewMode === 'preview'`) while creating or editing a draft quote, `BookingQuotePreview` computes `amounts` from `props.quote` if present (ignoring unsaved edits to room, dates, discount, or deposit) or from `quoteAmounts(props.model)` if `props.quote` is null (which sums `model.lines`, still `[]` before the first save). Furthermore, line 71 renders the edited `model.discount` while `amounts.total` renders the unedited `props.quote.total`, so the displayed summary math does not add up.
- Failure scenario: On `/booking-quotes/new`, select a room (5,000,000đ) and click "Xem trước" as instructed by the header subtitle. The preview table has zero rows and shows `Tạm tính: 0đ`, `Tổng cộng: 0đ`, `Tiền cọc cần thanh toán: 0đ`.
- Suggested fix: Pass live computed `amounts` and preview lines (derived from `pricing.value` when dirty/unsaved) from `BookingQuoteDetailView` into `BookingQuotePreview`.

### ADM1-13. BookingQuoteDetailView is missing form fields for title, greeting, and description (Section 4 omitted)
- Severity: medium
- Category: ui
- Location: vielimousine-child/admin-app/src/views/booking-quotes/BookingQuoteDetailView.vue:226-248,484-580
- Problem: The edit form jumps directly from Section `3` ("Nội dung & điều kiện") to Section `5` ("Người phụ trách"), with no Section `4` and no input controls for `form.title`, `form.greeting`, `form.description`, or `form.image_url`. Staff cannot customize the quote title, greeting, or room description shown in `BookingQuotePreview`. Moreover, `form.title` is required for publishing (`bookingQuoteForm.ts:110`) and is only populated as a side effect of `applyRoomDefaults()`; if `lookup.rooms` had not finished loading when the room was selected (since `void lookup.ensureLoaded()` is not awaited in `load()`), `form.title` remains empty and publishing fails with `"Vui lòng nhập tên dịch vụ hoặc chuyến đi."` for a field that does not exist in the UI.
- Failure scenario: Open `/booking-quotes/new` on a cold cache and quickly select a room before all lookup pages finish loading, or load a draft whose `title` was blank without changing the room. Clicking "Phát hành" fails with `"Vui lòng nhập tên dịch vụ hoặc chuyến đi."` and there is no title input to fix it.
- Suggested fix: Restore Section 4 with editable inputs for `title`, `greeting`, and `description`, and await `lookup.ensureLoaded()` before initializing room selection.

### ADM1-14. CustomerDetailView has no error state, fails completely if order history request errors, and renders blank links for draft orders
- Severity: medium
- Category: ux
- Location: vielimousine-child/admin-app/src/views/customers/CustomerDetailView.vue:28-50,70-75
- Problem: `CustomerDetailView.vue` only renders `v-if="loading"` and `v-else-if="customer"` with no `v-else` error state when loading fails. It also wraps `customersApi.get` and `ordersApi.list` in a single `Promise.all`, so an error fetching orders prevents the customer profile card from rendering, and it does not watch `route.params.id`. In the orders table (lines 71-74), `<RouterLink :to="`/orders/${data.id}`">{{ data.code }}</RouterLink>` renders an empty anchor for draft orders where `data.code` is `null` and links to `/orders/:id` instead of `/orders/new?draft=:id`.
- Failure scenario: Navigate to `/customers/99999` (invalid ID) or experience a 500/403 on `ordersApi.list`; after the toast dismisses, the page is completely blank. If a customer has a draft order, the "Mã" cell is blank and cannot be clicked to resume the draft.
- Suggested fix: Add a `v-else` error state with retry/back actions, handle `ordersApi.list` errors independently from `customersApi.get`, watch `route.params.id`, and render `Nháp #${data.id}` linking to `/orders/new?draft=${data.id}` when `data.status === 'draft'`.

### ADM1-15. CustomerListView action button lacks accessible label
- Severity: low
- Category: a11y
- Location: vielimousine-child/admin-app/src/views/customers/CustomerListView.vue:48-52
- Problem: The view-customer icon button (`<Button icon="pi pi-eye" text rounded @click="router.push(\`/customers/\${data.id}\`)" />`) has no `aria-label` or `title`.
- Failure scenario: Screen-reader users tabbing through the customer table hear an unlabelled button on every row.
- Suggested fix: Add `aria-label="Xem hồ sơ khách hàng"` and `title="Xem chi tiết"`.

### ADM1-16. Cost and profit are exposed to non-admin roles in Reports and falsified when backend redacts cost
- Severity: high
- Category: security
- Location: vielimousine-child/admin-app/src/views/reports/RevenueReport.vue:25-34,83-85,109-114; vielimousine-child/admin-app/src/views/reports/ByHotelReport.vue:59-63,80-81,114-121; vielimousine-child/admin-app/src/views/reports/ReportsView.vue:168,198-199
- Problem: Unlike `OrderListView.vue` and `OrderDetailView.vue`, none of the report components check `useCostVisibility()`. `RevenueReport.vue` unconditionally renders the "Chi phí" and "Lợi nhuận" KPI cards and exports them to CSV; `ByHotelReport.vue` unconditionally plots "Lợi nhuận" in the bar chart, renders "Giá vốn" and "Lợi nhuận" table columns, and exports them; `ReportsView.vue` unconditionally exports `'CHI PHÍ GIÁ VỐN'` and `'LỢI NHUẬN'` in the detailed CSV. Worse, `RevenueReport.vue:26` computes `const profit = revenue - cost` client-side, so when `cost_total` is `0` or omitted for unauthorized roles, "Lợi nhuận" is displayed as 100% of revenue.
- Failure scenario: A hotel manager or sales user without `vie_manage_pricing` opens `/reports`. They see "Chi phí" and "Lợi nhuận" cards, charts, table columns, and CSV columns, with "Lợi nhuận" erroneously equal to total revenue whenever cost is hidden/zero.
- Suggested fix: Import `useCostVisibility()` in `RevenueReport.vue`, `ByHotelReport.vue`, and `ReportsView.vue`, and gate all cost/profit cards, chart datasets, table columns, and CSV export columns on `canViewCost`.

### ADM1-17. Dashboard and Reports silently truncate datasets at 100 rows and include draft orders in revenue
- Severity: high
- Category: data
- Location: vielimousine-child/admin-app/src/views/dashboard/DashboardView.vue:28-56,75-79; vielimousine-child/admin-app/src/views/reports/ReportsView.vue:89-110; vielimousine-child/admin-app/src/views/reports/RevenueReport.vue:16-35; vielimousine-child/admin-app/src/views/reports/BySourceReport.vue:20-31; vielimousine-child/admin-app/src/views/reports/BySalesReport.vue:21-32
- Problem: `DashboardView.vue` requests `per_page: 200` / `500` and `ReportsView.vue` requests `per_page: 10000` in a single unpaginated call, but the backend clamps `per_page` to 100 (`lookup.store.ts:12-15`). Any period with >100 orders or >100 payments produces silently truncated KPI totals and charts. Additionally, `DashboardView`, `RevenueReport`, `BySourceReport`, and `BySalesReport` only exclude `o.status === 'cancelled'` (and `DashboardView.todayOrdersCount` does not even exclude `cancelled` or `draft`), counting unfinished `draft` (and `no_show`) orders as real revenue.
- Failure scenario: A busy month has 300 orders and 15 unsaved wizard drafts worth 80,000,000đ. Dashboard and Reports only aggregate the 100 newest orders, and include the 80,000,000đ of drafts in "Doanh thu", "Còn phải thu", "Theo nguồn", and "Theo nhân viên sales".
- Suggested fix: Paginate through all pages when loading report/dashboard datasets (or use a dedicated backend aggregation endpoint), and exclude `status === 'draft'` (and `no_show` where appropriate) from order count and revenue calculations.

### ADM1-18. Dashboard "Đã thu 30 ngày" and Reports "Thực thu" ignore refunds and voided payments
- Severity: high
- Category: logic
- Location: vielimousine-child/admin-app/src/views/dashboard/DashboardView.vue:48-52; vielimousine-child/admin-app/src/views/reports/ReceivedCashReport.vue:19-40
- Problem: Both `paid30d` in `DashboardView.vue` and `inflows` in `ReceivedCashReport.vue` filter strictly for `p.type === 'payment' || p.type === 'deposit'` and sum `p.amount`, without subtracting `refund` or `void` transactions.
- Failure scenario: A customer pays a 4,000,000đ deposit and is subsequently refunded 4,000,000đ (or a duplicate manual entry is voided). Both Dashboard "Đã thu 30 ngày" and Reports "Thực thu" still count the 4,000,000đ as net cash collected.
- Suggested fix: Subtract `refund` and `void` payment amounts (or report gross inflows, refunds/voids, and net cash separately).

### ADM1-19. ReportsView "Khách sạn" filter is disconnected from order/payment queries and sibling report tabs
- Severity: medium
- Category: logic
- Location: vielimousine-child/admin-app/src/views/reports/ReportsView.vue:43,86-137,322-352
- Problem: `selectedHotelIds` is not watched by line 137 (`watch([dateFrom, dateTo, selectedSalesUserIds, selectedSources], scheduleReload)`), is not sent to `ordersApi.list` in `reload()`, and is not applied in `filteredOrders`. Furthermore, `payments` in `reload()` (lines 102-106) is not filtered by `selectedHotelIds`, `selectedSalesUserIds`, or `selectedSources`. As a result, selecting a hotel only updates the `ByHotelReport` child component while `RevenueReport`, `BySourceReport`, `BySalesReport`, `ReceivableReport`, `ReceivedCashReport`, and the summary banner continue showing unfiltered data across all hotels.
- Failure scenario: Select a single hotel in the Reports filter bar to inspect its revenue, receivables, or sales performance. The top KPI cards ("Số đơn", "Doanh thu", "Đã thu"), "Theo nguồn", "Theo nhân viên sales", "Công nợ", and "Thực thu" all remain unchanged and show company-wide totals.
- Suggested fix: Include `selectedHotelIds` in the watcher and order/payment filtering (or filter client-side against order items/hotel names and matching `order_id`s for payments).

### ADM1-20. DashboardView swallows fetch errors without feedback and renders zeroed KPIs on failure
- Severity: medium
- Category: ux
- Location: vielimousine-child/admin-app/src/views/dashboard/DashboardView.vue:25-36,153-193
- Problem: The `onMounted` loader wraps `Promise.all([ordersApi.list(...), paymentsApi.list(...)])` in a `try { ... } finally { loading.value = false; }` without a `catch` block or error state. If either request fails (e.g. 403 or transient error), the promise rejects unhandled and the dashboard renders `0` orders and `0đ` revenue as if there were no business activity.
- Failure scenario: A user without `vie_view_payments` or experiencing an API failure loads `/dashboard`; the skeleton disappears and the dashboard displays `Đơn hôm nay: 0`, `Doanh thu 30 ngày: 0đ`, `Đã thu 30 ngày: 0đ` with no error message.
- Suggested fix: Catch errors in `onMounted`, display an error state with a retry button (or notify via `useNotify().apiError`), and load orders and payments independently so a permission error on one does not blank out the other.

### ADM1-21. Sortable revenue/amount columns in report tables lack `field` prop and fail to sort
- Severity: medium
- Category: ui
- Location: vielimousine-child/admin-app/src/views/reports/ByHotelReport.vue:111; vielimousine-child/admin-app/src/views/reports/BySalesReport.vue:95; vielimousine-child/admin-app/src/views/reports/BySourceReport.vue:93; vielimousine-child/admin-app/src/views/reports/ReceivedCashReport.vue:138
- Problem: In `ByHotelReport.vue`, `BySalesReport.vue`, and `BySourceReport.vue`, `<Column header="Doanh thu" sortable>` is declared without `field="revenue"`. In `ReceivedCashReport.vue`, `<Column header="Số tiền" sortable>` is declared without `field="amount"`. PrimeVue `DataTable` requires `field` (or `sortField`) to perform column sorting; without it, clicking the sort header icon has no effect.
- Failure scenario: Click the "Doanh thu" column header in "Theo khách sạn", "Theo nhân viên sales", or "Theo nguồn", or the "Số tiền" header in "Thực thu" to sort ascending/descending; the table order does not change.
- Suggested fix: Add `field="revenue"` to the "Doanh thu" columns and `field="amount"` to the "Số tiền" column.

### ADM1-22. ReceivableReport marks today's check-ins as overdue and exports raw status slugs
- Severity: low
- Category: logic
- Location: vielimousine-child/admin-app/src/views/reports/ReceivableReport.vue:26,41-51; vielimousine-child/admin-app/src/views/reports/ReceivedCashReport.vue:98
- Problem: `ReceivableReport.vue:26` computes `is_overdue: o.checkin ? new Date(o.checkin) < new Date() : false`. Because `new Date('YYYY-MM-DD')` is parsed as UTC midnight (07:00 AM Vietnam time), any order checking in today is flagged as "Đã quá hạn" after 07:00 AM. Additionally, `ReceivableReport.vue:49` exports raw `o.status` slugs (e.g. `pending`) instead of `labelOrderStatus(o.status)`, and `ReceivedCashReport.vue:98` exports raw `r.method` slugs (e.g. `bank_transfer`) instead of `labelPaymentMethod(r.method)`.
- Failure scenario: At 09:00 AM on 2026-11-24, an order with `checkin = '2026-11-24'` (guest has not checked in yet) is counted in "Đã quá hạn (đã checkin): đơn cần thu gấp" and highlighted in red.
- Suggested fix: Compare `o.checkin < ymdLocal(new Date())` (or `o.checkin <= ymdLocal(new Date())` if intended to include today, with matching label), and use `labelOrderStatus` / `labelPaymentMethod` in CSV exports.

### ADM1-23. Shared CSV exporter is vulnerable to formula injection and unescaped carriage returns
- Severity: medium
- Category: security
- Location: vielimousine-child/admin-app/src/composables/useCsvExport.ts:2-9
- Problem: `escape(cell)` in `useCsvExport.ts` does not sanitize leading formula characters (`=`, `+`, `-`, `@`, `\t`, `\r`) and does not quote cells containing `\r` without `\n`. Because customer names, phone numbers (e.g. `+84...`), and free-text customer notes are exported across Orders, Payments, and Reports, opening the CSV in Excel or Google Sheets can execute injected formulas or corrupt phone numbers/notes into `#NAME?` errors.
- Failure scenario: A public booking customer enters `=HYPERLINK("http://evil.tld", "Click")` in `customer_note` or a phone number `+84901234567`; when admin staff exports Orders CSV and opens it in Excel, the formula is evaluated.
- Suggested fix: Prefix cells matching `/^[=+\-@\t\r]/` (excluding plain negative numbers) with a single quote `'` or tab, and include `s.includes('\r')` in the quoting condition.

### ADM1-24. Shared lookup store returns early while loading, and `useFormat` mishandles HTML entities and UTC dates
- Severity: medium
- Category: logic
- Location: vielimousine-child/admin-app/src/stores/lookup.store.ts:61-80; vielimousine-child/admin-app/src/composables/useFormat.ts:22-27,46-55
- Problem: In `lookup.store.ts:61-62`, `ensureLoaded()` checks `if (this.loaded || this.loading) return;` without storing and awaiting the in-flight Promise. If two components call `ensureLoaded()` concurrently, the second caller resolves immediately while `hotels`, `rooms`, and `users` are still empty. In `useFormat.ts:46-55`, `decodeEntities()` replaces `&amp;` first (causing double-unescaping of `&amp;lt;`) and ignores numeric entities like `&#8211;` (en-dash) produced by WordPress `wptexturize`. In `useFormat.ts:22-27`, `formatDate()` passes date-only strings (`YYYY-MM-DD`) to `new Date(value)`, which parses as UTC midnight and shifts dates backward by one day in negative UTC offsets.
- Failure scenario: `ensureLoaded()` is triggered by an earlier component and is still in flight when `ReportsView` awaits `await lookup.ensureLoaded()`; `ensureLoaded()` returns immediately before `users` and `hotels` arrive. Meanwhile, hotel names with WordPress en-dashes render literal `&#8211;` in dropdowns.
- Suggested fix: Cache and return the in-flight load Promise in `lookup.store.ts`, decode numeric entities (`&#(\d+);` / `&#x([0-9a-f]+);`) while replacing `&amp;` last in `decodeEntities()`, and parse `YYYY-MM-DD` strings in local time in `formatDate()`.

---

## Summary Table

| Severity | Count |
| :--- | :---: |
| High | 8 |
| Medium | 12 |
| Low | 4 |
| **Total** | **24** |
