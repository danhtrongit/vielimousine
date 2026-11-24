# R2-ADMIN verified

### R2A-1. Pricing matrix reset / close-sale leaves is_active=0 rows that the UI ignores
- Verdict: ADJUSTED  · Final severity: medium
- Location: vielimousine-child/admin-app/src/views/pricing/UnifiedMatrixView.vue:278-286 (getters), 500-540 (applyRangeForRow), 552-580 (resetRow); backend inc/src/Service/Pricing/TicketPriceBulkService.php:46-80, RoomPriceBulkService.php:46-80, Repository/*PriceRepository::findAllInDateRange (no is_active filter)
- Evidence: Real. Bulk upsert only updates columns present in `values`, so `{ticket_price}`/`{price}`/`{stock}` from applyRangeForRow never set is_active=1 on rows previously set to 0. `findAllInDateRange` returns inactive rows and getTicketPrice/hasTicketOverride/getRoomPrice/hasStockEntry ignore `is_active`, so the matrix shows an override that TicketCalculator/PriceCalculator (is_active=1 only) does not use. Mostly PRE-EXISTING: HEAD resetRow already sent `{is_active:false}` and applyRange omitted is_active. This round only added the confirm text ("Đóng bán...") and narrowed the room reset to the target row, so it is not a new regression. Downgraded to medium: admin-triggered with an explicit confirm, recoverable via BulkWizardView's is_active toggle (BulkWizardView.vue:117) or by editing a ticket cell (PricingCellsService defaults is_active=1 on upsert, line 47-68, so onTicketChange re-activates).
- Fix recipe: UnifiedMatrixView.vue: in getTicketPrice/hasTicketOverride treat `is_active === false` as no override (fall back to hotel.default_ticket_price); add a "đóng bán" visual state on room price/stock cells when `is_active === false`; in applyRangeForRow send `is_active: true` together with ticket_price/price/stock/extra_adult_price (not for the reset path); in setRoomPriceField/flush default `is_active` to true when the admin edits price or stock explicitly (keep only for untouched cells). Test: vitest on UnifiedMatrixView.spec.ts — with a mocked inactive ticket row, assert displayed price equals default and applyRange payload contains is_active:true; PHP test: bulkUpsert with is_active:true+price reactivates a row set to 0.
- Fix area: admin-app

### R2A-2. OrderCreateView validateCoupon() omits user_email; per-user-limited coupons cannot pass Step 2
- Verdict: ADJUSTED  · Final severity: medium
- Location: vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:230-258 (validateCoupon, reset watcher at 230-239), 274-279 (new gate in nextStep)
- Evidence: Real. CouponService::checkCouponLevelRules (inc/src/Service/Coupon/CouponService.php:370-381) appends "Mã yêu cầu email" for any coupon with usage_limit_per_user>0 and empty email regardless of $isStaff (CouponActionController.php:31-62 only forwards user_email; schema allows it, CouponValidateValidation.php:16). The client never sends it. The omission is pre-existing; the blocking is NEW this round (nextStep gate at 274-279 requires couponValid===true), so this is a regression that turns a cosmetic validate failure into a hard block. Also the watcher does not reset couponValid on email change. Severity medium: optional coupon, staff can still use manual discount, but bulk-generated coupons (usage_limit_per_user default 1) are unusable in the admin wizard.
- Fix recipe: validateCoupon(): pass `user_email: wizard.value.customer.email.trim() || undefined`; add `() => wizard.value.customer.email` to the reset watcher sources; if the coupon response is "Mã yêu cầu email" show a hint to fill the customer email in Step 0. Ensure submit sends customer_email (already at line 312/361). Test: OrderCreateView spec — validate call includes user_email; changing email resets couponValid to null.
- Fix area: admin-app

### R2A-3. InvoicePreview prints customer_vat as raw JSON and shows post-discount line totals under a pre-discount subtotal
- Verdict: CONFIRMED  · Final severity: high (line-total mismatch on a tax invoice, a money-bearing document); the customer_vat JSON part alone would be medium
- Location: vielimousine-child/admin-app/src/components/InvoicePreview.vue:70-74 (unitPrice), 133-135 (customer_vat), 179-181 (line_total cell), 189-196 (totals labels)
- Evidence: customer_vat is cast to JSON/object (OrderRepository.php:59, types/order.ts:36 `Record<string, unknown>`) and OrderDetailView.vue:72 / tax-invoice.php:138 render fields individually, while InvoicePreview.vue:134 interpolates the object (shows JSON; `{}` is truthy). OrderService.php:364-365 stores line_total = subtotal - line_discount, while tax-invoice.php:174 adds line_discount back; the Vue item column uses net line_total. The customer_vat rendering is PRE-EXISTING (line untouched in diff). The mismatch is partly NEW: this round relabeled the totals row "Tạm tính (trước giảm giá)" and rewrote preTax, but item rows were not updated, so Σ items != displayed subtotal when discount>0.
- Fix recipe: InvoicePreview.vue: add `grossLine(it) = Number(it.line_total ?? 0) + Number(it.line_discount ?? 0)`; use it in unitPrice() (round(gross/qty)) and in the Thành tiền cell (tax template only; for the sales template decide to keep net or align). Replace the customer_vat block with `v-if="isTax && (vat.company_name || vat.tax_code || vat.address)"` rendering company_name, tax_code, address as in tax-invoice.php:138-154 (copy the normalization from OrderDetailView.vue:72). Test: component spec with subtotal 2,000,000 / discount 200,000 / line_total 1,800,000 / line_discount 200,000 expects item 2.000.000 and customer_vat text without braces.
- Fix area: admin-app

### R2A-4. ReportsView multi-sales filter breaks /orders query; filteredPayments drops prior-period order payments
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/admin-app/src/views/reports/ReportsView.vue:115-120 (join), 218-254 (filteredPayments); backend inc/src/Repository/OrderRepository.php:101 (sales_user_id type exact), AbstractRepository.php:199-201; PaymentLogRepository.php:319-376
- Evidence: Part 1: `sales_user_id` is 'exact', so "3,7" becomes `= '3,7'` (MySQL numeric cast to 3) and orders of the 2nd+ user are lost server-side; PRE-EXISTING (join line is unchanged context in diff). Part 2: payments now carry sales_user_id/source from PaymentLogRepository (lines 369-370) but filteredPayments (242-250) still resolves via ordersById, which only holds orders created in [from,to]; payments in-period for earlier orders are dropped. Part 2 is NEW this round (filteredPayments added in this diff), a regression for "Thực thu" when filtering by sales/source.
- Fix recipe: ReportsView.vue: send `sales_user_id` only when exactly one is selected (rely on client filteredOrders for multiple) or change OrderRepository filterConfig sales_user_id to type 'in' (the controller allows it; check OrderController filter whitelist). In filteredPayments use `p.sales_user_id` / `p.source` first (when the key is present on the row), fall back to ordersById only if undefined. Add the two fields to the Payment type. Test: spec with order created before dateFrom, payment inside range, sales filter on that user -> payment counted; two sales ids -> both users' orders in /orders result.
- Fix area: admin-app (optionally backend-php for the 'in' filter)

### R2A-5. BookingQuoteDetailView shows stale form.lines when repricing fails and weakens publish guard
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/admin-app/src/views/booking-quotes/BookingQuoteDetailView.vue:120-145, 238-253, 279-323
- Evidence: The stale display on quote failure is real (amounts/previewLines fall back to form.lines when pricing is null), but it is cosmetic: BookingQuoteService::publish calls `reprice($quote, true)` (BookingQuoteService.php:145-146) and update/create reprice items server-side (reprice at ~507-592, lines regenerated from items), so stale client lines never reach the stored or published price; failures surface as 422. Display fallback is PRE-EXISTING (quoteAmounts(form) used at HEAD); previewLines is new but only mirrors that fallback.
- Fix recipe: (optional) In runQuote() failure/invalid-date branches and when selection.room_id/dates change on a non-multi quote, set `form.value.lines = []`; in validate(true) require `pricing.value` when `!multiItemQuote.value && items.length>0`.
- Fix area: admin-app

### R2A-6. Saving an order draft drops customer_id and overwrites draft_payload quote metadata
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue:123-129, 307-328; inc/src/Service/Order/OrderDraftService.php:127 (buildRow), update at 71-86
- Evidence: Real that update() rewrites customer_id to null (buildRow) and replaces draft_payload with `{wizard, stepIndex}`. Impact is small: booking_quote_id is preserved (OrderDraftService.php:73-75, extractBookingQuoteId), sales_user_id/manual_discount/quote_paid_amount live inside wizard, and quote_receipts/quote_paid_amount in draft_payload are deliberately ignored server-side (OrderService.php:815, 869; test BQ-4), with final customer_id resolved by phone (OrderService.php:291). Only effect: the draft stops appearing under the linked customer's order list (CustomerDetailView.vue:59) until submit. PRE-EXISTING (buildDraftBody never sent customer_id).
- Fix recipe: (optional) keep `customer_id` from resp.data.customer_id on load, set it in pickCustomer(c.id), clear when phone is edited, send it in buildDraftBody; or make OrderDraftService::update keep existing customer_id when the key is absent.
- Fix area: admin-app

| ID | final severity | verdict | fix area |
|---|---|---|---|
| R2A-1 | medium | ADJUSTED | admin-app |
| R2A-2 | medium | ADJUSTED | admin-app |
| R2A-3 | high | CONFIRMED | admin-app |
| R2A-4 | medium | CONFIRMED | admin-app |
| R2A-5 | low | ADJUSTED | admin-app |
| R2A-6 | low | ADJUSTED | admin-app |
