# R2-PUBLIC verified

### R2P-1. SuccessApp / legacy thank-you: contradictory banners and broken pay CTA for cancelled-paid, no_show, refunded, completed
- Verdict: CONFIRMED  · Final severity: medium
- Location: vielimousine-child/public-app/src/components/SuccessApp.vue:158,166-186,204-208 (and legacy vie-public.js banner logic)
- Evidence: `heading` tests `cancelled` before `paid` (l.158) but `banner` tests `ps==='paid'` first (l.168) so cancelled+paid shows "Đơn đã bị hủy" over a green success banner. `paymentBlocked` (l.204) lacks `completed`; `canPay` (l.205) only checks `!== 'paid'`, while `PublicOrderController::checkout` (l.120-136) returns 409 for status not in pending/confirmed, payment_status paid/refunded, or remaining<=0. refunded+confirmed falls to the green default banner with the pay button. no_show+pending: `isPendingOrder` false so no polling and `pollingStopped` stays false, so banner promises auto-update. Mostly PRE-EXISTING logic (paymentBlocked/canPay/banner order exist at HEAD); the uncommitted diff only changes polling/dispose, though the PAY-5 refunded status makes it reachable.
- Fix recipe: In SuccessApp.vue reorder `banner` and `heading` to check `cancelled`, `no_show` before payment_status, add copy for `no_show`, `refunded`, `completed`. Set `canPay = ['pending','confirmed'].includes(status) && !['paid','refunded'].includes(payment_status) && remaining>0`; make `paymentBlocked` use the same predicate. Mirror in vie-public.js. Test: vitest mounting with the four order fixtures asserting heading/banner text and absence of the pay button.
- Fix area: public-app

### R2P-2. Deep-link ?room_id= and InlineCheckout.switchType open order form when quote fetch fails
- Verdict: ADJUSTED  · Final severity: low
- Location: HotelDetailApp.vue:88-91; InlineCheckout.vue:87-94,253-276,321
- Evidence: Real: `setSelection` runs unconditionally (HotelDetailApp.vue:91), `quote` is undefined so isQuoteMode/isSoldOut are false and the order form renders; `requires_quote` 422 (PublicOrderController.php ~l.79-88) is not handled in submitOrder catch (only coupon_invalid, stock_unavailable). But it needs a /quote failure (network/server error; useQuotes.ts sets quoteErrors and deletes the quote), the user sees the server message on submit rather than silent loss, and setSelection was unconditional at HEAD too (PRE-EXISTING, previously via setTimeout). Not a regression.
- Fix recipe: In InlineCheckout submitOrder catch add `if (errs.some(e=>e.code==='requires_quote')) { quoteForcedInquiry.value = true; ... }` folded into `isQuoteMode`; render a retry/loading state when `!quote` (use quoteErrors). Optionally move `setSelection` inside the `if (getQuote)` in HotelDetailApp. Test: mock api.post 'quote' reject, mount, assert no "Xác nhận & Thanh toán" button; mock 422 requires_quote and assert inquiry form.
- Fix area: public-app

### R2P-3. Legacy [vie_checkout] offers Combo without pickup/dropoff fields
- Verdict: CONFIRMED  · Final severity: medium
- Location: inc/templates/frontend/checkout.php:33-36; inc/assets/js/vie-public.js (initCheckout payload); inc/src/Validation/Schemas/PublicOrderValidation.php:80-103
- Evidence: crossValidate rejects combo without `pickup.address` and `dropoff.address`; the template has no such inputs and the JS payload never sends them, so combo always 422s on this shortcode (shortcode registered in ShortcodeRegistry.php:12). PRE-EXISTING (checkout.php diff does not touch the combo option); the validation rule is newer.
- Fix recipe: Simplest: remove the combo `<option>` from checkout.php (the Vue app handles combo). Otherwise add pickup/dropoff inputs shown when booking_type=combo and send `pickup:{address}`, `dropoff:{address}` in vie-public.js. Test: JS unit/e2e selecting combo and asserting 201 or that the option is absent.
- Fix area: theme-php

### R2P-4. receipt.php / tax-invoice.php inconsistent item totals and unit_label
- Verdict: ADJUSTED  · Final severity: low
- Location: inc/templates/invoice/receipt.php:128,135-142; inc/templates/invoice/tax-invoice.php:174-180
- Evidence: receipt.php (unmodified at HEAD, PRE-EXISTING) prints `line_total`, which OrderService.php:363-364 stores after subtracting line_discount, next to pre-discount `subtotal`, so rows do not sum to Tạm tính; the total itself is correct, so cosmetic. tax-invoice.php already adds line_discount back (uncommitted fix). unit_label: new orders store 'phòng' (OrderService.php:373), which tax-invoice now prints; HEAD hardcoded "Đêm" for all, so legacy 'đêm' rows are no worse than before. The legacy-data claim is unproven and not a regression.
- Fix recipe: receipt.php:128 use `line_total + line_discount`. tax-invoice.php: map empty/'đêm'/'dem' on room/combo to 'Phòng'. Test: render both templates with a discounted fixture and assert row sums equal Tạm tính.
- Fix area: theme-php

### R2P-5. _partials.php double-escapes coupon_code; admin-quote-paid empty memo badge
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: as reported
- Fix area: theme-php

### R2P-6. InlineCheckout stock_unavailable leaves BookingWidget/MobileCta price state active
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: as reported
- Fix area: public-app

| ID | final severity | verdict | fix area |
|---|---|---|---|
| R2P-1 | medium | CONFIRMED | public-app |
| R2P-2 | low | ADJUSTED | public-app |
| R2P-3 | medium | CONFIRMED | theme-php |
| R2P-4 | low | ADJUSTED | theme-php |
| R2P-5 | low | UNVERIFIED-LOW | theme-php |
| R2P-6 | low | UNVERIFIED-LOW | public-app |
