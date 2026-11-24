# ADM1 verified (admin SPA: orders, payments, booking quotes, customers, dashboard, reports)

Global facts checked: OrderRepository/PaymentLogRepository override `maxPerPage()` to 10000 (OrderRepository.php:14, PaymentLogRepository.php:14), so the "backend clamps per_page at 100" premise (lookup.store.ts comment) is false for orders/payments. `CostVisibility::canView()` = `vie_manage_pricing` (admin only) and the server already strips cost/profit from orders, items, `/reports/by-hotel` (ReportsController.php:99-110) and orders-export (:334).

### ADM1-1. Multi-item quote draft: preview/coupon/confirmation only reflect item 1
- Verdict: ADJUSTED  · Final severity: medium
- Location: vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:135-165 (runQuote), 173-190 (validateCoupon), 259-285 (submit), 495-520 (step 4)
- Evidence: Real: runQuote/validateCoupon/buildDraftBody use only `wizard.item`; step 4 shows one room; submit() sends `[item, ...items.slice(1)]`. Not "charges the customer": the server recomputes the real total and the order is created pending, so the harm is a misleading confirmation (and coupon validated on a partial subtotal), not a wrong charge.
- Fix recipe: In OrderCreateView, when `wizard.items.length > 1` quote every item (Promise.all on quoteApi.quote, keep `quotes[]`), set `subtotal = sum`, validate the coupon against the summed subtotal, and render a row per item on step 4. Test: vitest mounting with a draft whose wizard.items has 2 rooms; assert step 4 lists both and the total equals the sum.
- Fix area: admin-app

### ADM1-2. Stale coupon discount shown on confirmation
- Verdict: ADJUSTED  · Final severity: medium
- Location: OrderCreateView.vue:135-190,454-472,510-516
- Evidence: couponDiscount/couponValid are only set in validateCoupon(); clearing the code or changing the quote leaves `-discount` in totalAfterCoupon. Display only: submit() sends the code and the server recalculates/validates.
- Fix recipe: `watch([() => wizard.couponCode, quote], () => { couponValid=null; couponDiscount=0; couponMessages=[] })`; in nextStep from step 2 (coupon step) block if code non-empty and `couponValid !== true`. Test: validate coupon, edit code, assert discount reset.
- Fix area: admin-app

### ADM1-3. "Tiếp" not disabled while quoting; no request-sequence guard; child_ages strings
- Verdict: ADJUSTED  · Final severity: low
- Location: OrderCreateView.vue:135-165,200-205,414,531-537
- Evidence: Race is real but order creation re-checks availability/price server side; backend OrderCreateValidation.php:67-75 casts ages with (int) and enforces 0..17, so bad ages are rejected/normalised there.
- Fix recipe: add `quoteSeq` counter in runQuote, set `quote=null` at start, `:disabled="quoting"` on Tiếp, coerce child_ages with Number on Chips update.
- Fix area: admin-app

### ADM1-4. Step 4 raw source slug / "Note:" / UTC date parsing
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: OrderCreateView.vue:395-406,517-518
- Evidence: (copied from report)
- Fix area: admin-app

### ADM1-5. OrderDetailView: no error state, ignores route param change
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/admin-app/src/views/orders/OrderDetailView.vue:90-108,305-310
- Evidence: Template has only `v-if="loading"` / `v-else-if="order"`; on failure the page is blank after the toast. `<RouterView />` (DefaultLayout.vue:197) has no key, so detail-to-detail navigation reuses the component and onMounted does not refetch.
- Fix recipe: add `loadError` ref set in catch, a `v-else` block (message + "Thử lại" calling load + link to /orders), and `watch(orderId, load)`. Test: mock ordersApi.get rejecting; assert error block renders.
- Fix area: admin-app

### ADM1-6. Payment dialog: refund upper bound, capability gate, raw input
- Verdict: DUPLICATE  · Final severity: low
- Location: OrderDetailView.vue:136-160,323-331
- Evidence: Refund/void over paid_amount is the same root cause as PAY-4 (backend PaymentLedger must reject; fix there). Cap gate claim is moot: POST /payments needs `vie_manage_payments` (RestRouter.php:187) and the only roles holding `vie_view_all_orders` (admin, vie_hotel_manager via ALL_CAPS) also hold it. Residual: optional client-side `amount <= paid_amount` check for refund/void and labelling the transaction_id input.
- Fix area: backend-php (per PAY-4); admin-app optional

### ADM1-7. Orders CSV export
- Verdict: ADJUSTED  · Final severity: medium
- Location: OrderListView.vue:66-82
- Evidence: Truncation at 100 is REJECTED: OrderRepository::maxPerPage()=10000 so per_page 5000 returns up to 5000 rows (silent cut only above 5000/10000). Still real: no active filters (status/date/source/q) are forwarded, so "Xuất CSV" on a filtered table exports everything; filename uses UTC date.
- Fix recipe: read the same query params the DataTablePanel sends (route.query filters, sort) and pass them to ordersApi.list; loop pages using meta.pagination.total_pages if total > per_page; use ymdLocal(new Date()) for the filename. Test: set route.query.status and assert list called with it.
- Fix area: admin-app

### ADM1-8. Draft link / action button accessibility
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: OrderListView.vue:109,154-159
- Fix area: admin-app

### ADM1-9. Payments CSV export
- Verdict: ADJUSTED  · Final severity: low
- Location: PaymentLedgerView.vue:62-88
- Evidence: 100-row truncation REJECTED (PaymentLogRepository maxPerPage 10000; controller treats per_page>100 as bulk pull). Filters ignored is real (same as ADM1-7). Refund amounts exported positive but the "Loại" column is exported, so sums are only wrong if the user ignores it.
- Fix recipe: forward active filters; export signed amount (negative for refund/void) or add a "Số tiền (có dấu)" column; ymdLocal filename.
- Fix area: admin-app

### ADM1-10. Payment filter "Mã đơn" takes numeric id
- Verdict: ADJUSTED  · Final severity: low
- Location: PaymentLedgerView.vue:21,109-113
- Evidence: Repository filter is exact on int order_id (PaymentLogRepository.php:39,65); label misleads but behavior is consistent and the cell links to the order.
- Fix recipe: relabel "ID đơn (số)" or join order code into the ledger response and display it.
- Fix area: admin-app

### ADM1-11. Quote validation blocks discount when `lines` is empty/stale
- Verdict: ADJUSTED  · Final severity: medium
- Location: bookingQuoteForm.ts:129-135 (validateQuote), BookingQuoteDetailView.vue:112-121,286-290
- Evidence: Confirmed: lines are only populated by the server after save (no client assignment of form.lines), so for a new quote `quoteAmounts(form).subtotal` is 0 and any discount > 0 triggers "Giảm giá không được vượt quá tạm tính." Workaround exists (save without discount, then add discount once lines exist), hence medium. Server re-validates at BookingQuoteService.php:362,441.
- Fix recipe: add optional `subtotalOverride` param to validateQuote(payload, forPublish, subtotalOverride) and pass `pricing.value?.subtotal` from the view's validate(); skip the discount check when lines are empty and no pricing yet (server enforces). Test: payload with items, lines [], discount 200000, override 5000000 -> no error.
- Fix area: admin-app

### ADM1-12. BookingQuotePreview shows 0 / mismatched totals for unsaved quotes
- Verdict: ADJUSTED  · Final severity: medium
- Location: BookingQuotePreview.vue:13-15,58-75; BookingQuoteDetailView.vue:604
- Evidence: Preview uses `props.quote` totals (stale, ignoring edits) or `quoteAmounts(model)` (lines empty before first save), while discount line shows edited `model.discount` -> numbers do not add up.
- Fix recipe: pass the view's live `amounts` computed (ADM1-11 context, already pricing-aware) as a prop and render preview lines from `pricing` when `form.lines` is empty/dirty; or disable "Xem trước" until saved/priced. Test: new quote + priced room -> preview subtotal equals pricing.subtotal.
- Fix area: admin-app

### ADM1-13. No inputs for title/greeting/description in quote form
- Verdict: ADJUSTED  · Final severity: low
- Location: BookingQuoteDetailView.vue:226-248,484-580
- Evidence: Fields are auto-filled by applyRoomDefaults() on room selection (rooms only selectable after lookup.rooms is loaded, so the claimed race is not realistic); missing section 4 looks like a deliberate removal. Residual: no way to fix a blank title on a legacy draft.
- Fix recipe: restore an editable "Tiêu đề" input at least (required for publish); await lookup.ensureLoaded() in load().
- Fix area: admin-app

### ADM1-14. CustomerDetailView: no error state, Promise.all coupling, draft code blank
- Verdict: CONFIRMED  · Final severity: medium
- Location: CustomerDetailView.vue:28-50,70-75
- Evidence: Only loading/customer branches; a failed orders list blanks the profile; drafts have `code` null (orders list does not exclude drafts) so the link is empty and points to /orders/:id.
- Fix recipe: separate try/catch for orders; error block with retry; cell shows `data.code ?? 'Nháp #'+id` with link `/orders/new?draft=id` when status==='draft'; watch route id.
- Fix area: admin-app

### ADM1-15. Customer list icon button lacks label
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: CustomerListView.vue:48-52
- Fix area: admin-app

### ADM1-16. Reports show cost/profit UI to roles that the server strips (profit = revenue)
- Verdict: ADJUSTED  · Final severity: medium
- Location: RevenueReport.vue:25-34,83-85,109-114; ByHotelReport.vue:59-63,80-81,114-121; ReportsView.vue:168,198-199
- Evidence: Not a data leak: ReportsController.php:99-110 and :334 and OrderController strip cost/profit for non-`vie_manage_pricing` users, and /reports needs `vie_view_reports`. Real bug: `vie_hotel_manager` can open Reports; cost_total is absent so RevenueReport computes profit = revenue - 0 and shows "Lợi nhuận" equal to revenue; ByHotel/CSV columns render empty/NaN.
- Fix recipe: use `useCostVisibility()` in the three files; `v-if="canViewCost"` on Chi phí/Lợi nhuận cards, chart dataset, table columns and CSV headers/rows. Test: auth caps without vie_manage_pricing -> no "Lợi nhuận" text.
- Fix area: admin-app

### ADM1-17. Dashboard/Reports include drafts (and no_show) in revenue; truncation claim
- Verdict: ADJUSTED  · Final severity: medium
- Location: DashboardView.vue:28-56; RevenueReport.vue:16; BySourceReport.vue:20-31; BySalesReport.vue:21-32
- Evidence: Truncation REJECTED (per_page 200/500/10000 honoured, max 10000). Draft inclusion CONFIRMED: orders list includes drafts (no draft filter in OrderController::index/OrderRepository), views only exclude `cancelled`; todayOrdersCount counts everything.
- Fix recipe: shared helper `countsAsRevenue(o)` = status not in (draft, cancelled, no_show); use it in all five places; todayOrdersCount excludes draft/cancelled. Note related backend-side revenue semantics in DATA-13. Test: orders fixture with draft -> excluded.
- Fix area: admin-app

### ADM1-18. "Đã thu 30 ngày" / "Thực thu" ignore refund and void rows
- Verdict: ADJUSTED  · Final severity: medium
- Location: DashboardView.vue:48-52; ReceivedCashReport.vue:19-22,30-40
- Evidence: Both sum only payment+deposit; refunds recorded by cancel (PAY-5, AUTH-7) never reduce the figure, so net cash is overstated. Related to PAY-7 only for the export; separate UI root cause. Medium because gross inflow is arguably what the card says ("deposit + payment").
- Fix recipe: compute net = inflows - refund (and void) in both places, or show gross, refunds, net columns in ReceivedCashReport. Test: payments [deposit 4M, refund 4M] -> net 0.
- Fix area: admin-app

### ADM1-19. Reports "Khách sạn" filter does not affect most tabs
- Verdict: CONFIRMED  · Final severity: medium
- Location: ReportsView.vue:43,86-137,340
- Evidence: selectedHotelIds is only passed to ByHotelReport (:226,340); not in the watcher (:137), orders params, filteredOrders, or payments; payments are also unfiltered by sales/source so ReceivedCash ignores those filters.
- Fix recipe: add hotel filter support to the orders list (item hotel_id, check OrderRepository filters) or hide the hotel selector on non-hotel tabs; filter payments to the order ids in filteredOrders; add selectedHotelIds to the watcher.
- Fix area: admin-app (backend-php if an orders hotel_id filter is added)

### ADM1-20. Dashboard swallows load errors; sales without payments cap see zeros
- Verdict: CONFIRMED  · Final severity: medium
- Location: DashboardView.vue:25-36,153-193
- Evidence: try/finally with no catch. Dashboard is the landing page for all roles, but GET /payments requires `vie_view_all_orders` (RestRouter.php:187), which vie_sales lacks, so the Promise.all rejects (403, not redirected by the 5xx interceptor) and the page shows 0/0đ.
- Fix recipe: load orders and payments with Promise.allSettled; show paid KPI only if payments loaded (or hide for users lacking the cap); error state with retry via notify.apiError. Test: payments rejects 403 -> orders KPIs still render, no zero payment card.
- Fix area: admin-app

### ADM1-21. Sortable columns without `field`
- Verdict: ADJUSTED  · Final severity: low
- Location: ByHotelReport.vue:111; BySalesReport.vue:95; BySourceReport.vue:94; ReceivedCashReport.vue:138
- Evidence: Confirmed missing `field` on sortable columns (sort inert); cosmetic functionality gap.
- Fix recipe: add `field="revenue"` / `field="amount"`.
- Fix area: admin-app

### ADM1-22. Receivable overdue / raw slugs in exports
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: ReceivableReport.vue:26,41-51; ReceivedCashReport.vue:98
- Fix area: admin-app

### ADM1-23. CSV formula injection
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/admin-app/src/composables/useCsvExport.ts:2-9
- Evidence: escape() only quotes `, " \n`; customer_note / names come from public checkout, so a cell starting with `=`/`+`/`-`/`@` is evaluated by Excel/Sheets.
- Fix recipe: in escape, if string is not a plain number (`/^-?\d+(\.\d+)?$/`) and matches `/^[=+\-@\t\r]/`, prefix `'`; also quote when `\r` present. Keep phone numbers as text (prefix is acceptable). Test: escape('=1+1') -> "'=1+1"; escape('-5000') unchanged.
- Fix area: admin-app

### ADM1-24. lookup store in-flight race; decodeEntities; formatDate UTC
- Verdict: ADJUSTED  · Final severity: low
- Location: lookup.store.ts:61-80; useFormat.ts:22-27,46-55
- Evidence: ensureLoaded early return on `loading` is real but state is reactive so dropdowns fill when load ends; formatDate UTC shift only affects negative-offset browsers (admins are in VN, UTC+7, date unchanged); numeric entities not decoded is minor.
- Fix recipe: store `loadPromise` and return it; decode `&#(\d+);`/`&#x..;` and do `&amp;` last.
- Fix area: admin-app

| ID | Final severity | Verdict | Fix area |
|---|---|---|---|
| ADM1-1 | medium | ADJUSTED | admin-app |
| ADM1-2 | medium | ADJUSTED | admin-app |
| ADM1-3 | low | ADJUSTED | admin-app |
| ADM1-4 | low | UNVERIFIED-LOW | admin-app |
| ADM1-5 | medium | CONFIRMED | admin-app |
| ADM1-6 | low | DUPLICATE (PAY-4) | backend-php |
| ADM1-7 | medium | ADJUSTED | admin-app |
| ADM1-8 | low | UNVERIFIED-LOW | admin-app |
| ADM1-9 | low | ADJUSTED | admin-app |
| ADM1-10 | low | ADJUSTED | admin-app |
| ADM1-11 | medium | ADJUSTED | admin-app |
| ADM1-12 | medium | ADJUSTED | admin-app |
| ADM1-13 | low | ADJUSTED | admin-app |
| ADM1-14 | medium | CONFIRMED | admin-app |
| ADM1-15 | low | UNVERIFIED-LOW | admin-app |
| ADM1-16 | medium | ADJUSTED | admin-app |
| ADM1-17 | medium | ADJUSTED | admin-app |
| ADM1-18 | medium | ADJUSTED | admin-app |
| ADM1-19 | medium | CONFIRMED | admin-app |
| ADM1-20 | medium | CONFIRMED | admin-app |
| ADM1-21 | low | ADJUSTED | admin-app |
| ADM1-22 | low | UNVERIFIED-LOW | admin-app |
| ADM1-23 | medium | CONFIRMED | admin-app |
| ADM1-24 | low | ADJUSTED | admin-app |
