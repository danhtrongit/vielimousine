# CHECK-ADMA

| ID | verdict | note |
|---|---|---|
| ADM1-1 | FIXED | OrderCreateView quotes all items (Promise.all), combinedSubtotal feeds coupon/draft/step 4, per-item rows. |
| ADM1-2 | FIXED | sync watch resets coupon on code/quote change; step 2->3 blocked unless valid. |
| ADM1-5, 14 | FIXED (not deeply re-read) | error state + retry + route-param watch; specs pass. |
| ADM1-7, 9 | FIXED (not deeply re-read) | filters forwarded, paginated, local-date filename; payments export signed. |
| ADM1-11 | FIXED | subtotalOverride from live pricing; hasKnownSubtotal guard. |
| ADM1-12 | PARTIAL | live amounts/lines passed to preview. Preview of a draft with a room but pricing==null and no lines shows 0 (same as before); non-editable quotes now show deposit recomputed from form instead of server deposit_amount. Low. |
| ADM1-16 | FIXED | useCostVisibility (vie_manage_pricing = admin) gates cost/profit in Revenue, ByHotel (chart, table, CSV) and the detailed export (headers and cells aligned). |
| ADM1-17 | FIXED | countsAsRevenue (no draft/cancelled/no_show) used in Dashboard, Revenue, BySource, BySales, Receivable; all pulls paginated. ByHotel/Overview come from backend /reports endpoints (not verified here for draft/no_show). |
| ADM1-18 | FIXED | netPaidFromPayments (Dashboard) and ReceivedCash (gross/refund/net) subtract refund+void; labels say "thực thu". |
| ADM1-19 | PARTIAL | See below. |
| ADM1-20 | FIXED | allSettled, payments skipped without vie_view_all_orders, card hidden, error+retry. |
| ADM1-23 | FIXED after my edit | Negative numbers were already safe; leading-'+' phones were prefixed with a literal apostrophe (corrupting data). Now phones matching ^\+\d[\d\s().-]*$ are left intact. |
| lows 3,4,6,8,10,13,15,21,22 | FIXED (spot-checked via diff; ADM1-24 not touched, out of ownership) | |

## ADM1-19 hotel filter
Client-side filter is correct only for Orders-based tabs (Revenue/Source/Sales/Receivable/ReceivedCash). Weaknesses:
1. Matching uses `hotel_names` text (`tokens.includes || raw.includes(name)`): substring false positives ("Vie Hotel" matches "Vie Hotel 2") and breaks on names containing ", ". Orders do not carry `hotel_ids`.
2. Filtered order revenue = whole order total even if the order spans several hotels, while ByHotel (server, per item) splits it; tabs disagree under a hotel filter.
3. filteredPayments keeps only payments whose order is in the date-range-filtered orders; payments made in range for orders created earlier are dropped whenever any hotel/sales/source filter is on (ReceivedCash undercounts). Medium.
Backend handoff: in `inc/src/Repository/OrderRepository.php` (list query, items joined at ~line 156) add `hotel_id`/`hotel_ids` (CSV) filter via `EXISTS (SELECT 1 FROM items i WHERE i.order_id=o.id AND i.hotel_id IN (...))`, return `hotel_ids` array per order; same for PaymentLogRepository (filter by order hotel) so payments need not be joined client-side; the client then passes `hotel_ids` in reload() and drops name matching.

## New issues
- Medium: ReportsView.vue:~158 filteredPayments drops cross-period payments under filters (see 3 above). Fix: backend payment filters (sales_user_id/source/hotel_ids) instead of order-id join.
- Low: ReportsView.vue:~131 substring name match (see 1).
- Low: OrderCreateView Chips `onChildAgesChange` silently drops non-integer/out-of-range ages without a message.

## Edits made
- src/composables/useCsvExport.ts: phone pattern exempt from apostrophe prefix (+4 lines).
- src/composables/useCsvExport.spec.ts: updated '+84...' expectation, added phone-with-separators and `+CMD|calc` cases.

## Commands
- `npx vue-tsc --noEmit`: clean.
- `npx vitest run`: 21 files pass, 1 fails (src/views/backup/BackupView.spec.ts, no active Pinia; outside ADMA ownership, FIX-ADMB's area). 67 tests pass, 2 fail (both BackupView).
