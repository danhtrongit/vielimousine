# FIX-R2P Report

## Status per ID

- **R2P-1**: **FIXED**
- **R2P-2**: **FIXED**
- **R2P-3**: **FIXED**
- **R2P-4**: **PARTIAL** (fixed owned `receipt.php`; unowned `tax-invoice.php` noted under Blocked / handoff)

## Changes

### R2P-1 (`SuccessApp.vue` & legacy `vie-public.js` order success state)
- `vielimousine-child/public-app/src/composables/orderSuccessState.ts`: Added pure helper functions `getRemainingAmount`, `isPaymentBlocked`, `canPayOrder`, `shouldPollOrder`, and `resolveOrderSuccessState` covering the full `order.status` (`pending`, `confirmed`, `completed`, `cancelled`, `no_show`, `draft`) × `payment_status` (`pending`, `partial`, `paid`, `refunded`) matrix with Vietnamese copy.
  - Precedence: `cancelled` → `no_show` → `refunded` → `completed` → `paid` → `pending`/`partial` (with `remaining > 0` check).
  - `canPayOrder` enforces `['pending', 'confirmed'].includes(status) && !['paid', 'refunded'].includes(payment_status) && remaining > 0`.
  - `shouldPollOrder` only polls when `canPayOrder` is true and `payment_status` is `pending`/`partial`.
- `vielimousine-child/public-app/src/components/SuccessApp.vue`: Updated `payNow`, `refresh`, `heading`, `banner`, `canPay`, `schedulePoll`, `onMounted`, QR bank-transfer box (`v-if="transfer && canPay"`), and action buttons (`v-if="canPay"`) to use `orderSuccessState.ts`; added `'partial'` to `vh-tag-warn`.
- `vielimousine-child/inc/assets/js/vie-public.js` (`initSuccess`, `resolveLegacySuccessState`, `renderSuccessSummary`): Mirrored the same state precedence, `canPay`/`shouldPoll` predicates, QR/refresh suppression for `refunded`/`cancelled`/`no_show`/`completed`, and synced legacy `<h1>` heading.

### R2P-2 (`HotelDetailApp.vue` & `InlineCheckout.vue` missing-quote / `requires_quote` handling)
- `vielimousine-child/public-app/src/components/HotelDetailApp.vue` (`onMounted`): Moved `setSelection(id, bt)` inside `if (getQuote(id, bt))` so failed deep-link quote fetches do not open the order form without a quote.
- `vielimousine-child/public-app/src/components/InlineCheckout.vue`:
  - Added `quoteBusy`, `quoteLoadError`, `quoteMissing`, `retryQuote`, and `quoteForcedInquiry`.
  - Template renders a loading/retry notice instead of the live payment `<form>` when `!quote && !isQuoteMode`.
  - `submitOrder` guards against `!quote.value` when not in quote mode and handles HTTP 422 `requires_quote` by switching `quoteForcedInquiry` into inquiry mode.

### R2P-3 (Legacy `[vie_checkout]` combo pickup/dropoff)
- `vielimousine-child/inc/templates/frontend/checkout.php`: Added conditional `<fieldset data-combo-fields>` with `Điểm đón *` (`name="pickup_address"`) and `Điểm trả *` (`name="dropoff_address"` matching `DROPOFF_OPTIONS` in `useBookingState.ts`), toggled by `booking_type` (`?booking_type=combo` supported).
- `vielimousine-child/inc/assets/js/vie-public.js` (`initCheckout`): Added `syncComboFields()` to toggle visibility/disabled/required states on `booking_type` change, prefill from query param, validate non-empty `pickup_address` & `dropoff_address` for `combo`, and send `pickup: { address }` and `dropoff: { address }` in `POST public/orders`.

### R2P-4 (`receipt.php` pre-discount row total)
- `vielimousine-child/inc/templates/invoice/receipt.php:128`: Changed item row `Thành tiền` from `$money((int) ($it['line_total'] ?? 0))` to `$money((int) ($it['line_total'] ?? 0) + (int) ($it['line_discount'] ?? 0))` so item rows sum to `Tạm tính`.

## Tests Added
- `vielimousine-child/public-app/tests/orderSuccessState.test.ts`: Node test suite (3 tests) covering all 20 `status × payment_status` combinations, zero-remaining-balance handling, and `partial` + `pollingStopped` copy.

## Verification Tails
- `cd vielimousine-child/public-app && npx vue-tsc --noEmit`: exit code 0 (no errors).
- `node --test vielimousine-child/public-app/tests/orderSuccessState.test.ts`: `tests 3, pass 3, fail 0`.
- `node --check vielimousine-child/inc/assets/js/vie-public.js`: exit code 0.
- `php -l vielimousine-child/inc/templates/frontend/checkout.php`: `No syntax errors detected in vielimousine-child/inc/templates/frontend/checkout.php`.
- `php -l vielimousine-child/inc/templates/invoice/receipt.php`: `No syntax errors detected in vielimousine-child/inc/templates/invoice/receipt.php`.
- `cd vielimousine-child && for f in inc/tests/unit/*.php; do printf '%s: ' $(basename $f); php $f 2>&1 | tail -1; done`: all 31 unit test files passed with 0 failures (including `order-lookup-and-checkout-test.php: --- Order lookup & checkout: 20 passed, 0 failed ---`).

## Blocked / Handoff
- **R2P-4 (`vielimousine-child/inc/templates/invoice/tax-invoice.php`)**: Not in owned files (`inc/templates/invoice/receipt.php` only was owned). `tax-invoice.php:177-180` still defaults empty `unit_label` to `'Đêm'` and does not normalize legacy `'đêm'`/`'dem'` on room/combo items to `'Phòng'`. Hand off to the PHP/invoice template owner if normalization is desired.
- **Note on `dist/`**: Per `FIX-SPEC.md`, `npm run build` was not run (`public-app/dist/` remains untouched until final release build).

## Independent check
See CHECK-R2P.md: R2P-1/2/3 FIXED, R2P-4 PARTIAL (tax-invoice.php unit_label unowned). Test run: `cd vielimousine-child/public-app && node --test tests/orderSuccessState.test.ts` (Node 24 type stripping, 3 pass).
