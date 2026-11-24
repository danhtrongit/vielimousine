# CHECK-ADMB

| ID | verdict | note |
|---|---|---|
| ADM2-14 | FIXED | extra-adult reset sends `{extra_adult_price:0}` (PriceCalculator.php:117-120 falls back to room default; RoomPriceBulkValidation allows min:0); room-price/stock become explicit "Đóng bán" with date-range confirm; only the target room row is touched. getRoomExtraAdult/hasExtraAdultOverride mirror the 0-fallback. |
| ADM2-17 | FIXED (after my edit) | Per-field pending, reconcile after range apply/QuickUpdate/reset, overlay after loadAll, 92-day cap, local-date parsing. BUT partial payload hit PRC-1 (PricingCellsService::upsertRooms still defaults omitted price/extra/stock to 0 and overwrites on duplicate key; not yet fixed in backend). See edits. |
| ADM2-1 | FIXED | Redirect only on ERR_NETWORK/ECONNABORTED or 502/503/504 for GET /health, /auth/me or X-Fatal-On-Down. 401 refresh branch untouched (still excludes /auth/ URLs). 503 maintenance flow still works for bootstrap calls; mid-session maintenance 503 on ordinary calls now toasts instead of redirecting (accepted trade-off per recipe). `from` validated to /vie-admin/ and retry honours it. Nothing sets X-Fatal-On-Down yet (fine). |
| ADM2-11 | FIXED | savePolicy no longer reloads; lookup.refresh after saveInfo/saveMedia; per-section dirty snapshot + route-leave/beforeunload guards. |
| ADM2-8 / DATA-10 FE | FIXED | preTax=round(T*100/(100+r)), vat=T-preTax; rows subtotal, discount, preTax, VAT, total are consistent (preTax+vat==T exactly). unit label ok. PHP template side belongs to backend worker. |
| PRC-9 / ADM2-19 | FIXED | toLocalMysql/parseLocalMysql (local getters, round-trip stable); backend schema is `nullable|string`, compared against current_time('mysql'), so local format matches. |
| ADM2-20, 21 | FIXED | watch on route.params.id, blank reset, scope tab enabled; quantity/randomLength/value null rejected. |
| ADM2-2..7,9,10,12,15,16,18,24,25 | FIXED (spot-checked) | per report; ADM2-13, 23 PARTIAL as stated (backend halves). |

## New issues
- HIGH (fixed by me, cross-package): UnifiedMatrixView partial `fields` + unfixed PRC-1 would zero price/stock on single-field edits. Backend worker should still fix PRC-1; the FE fill is harmless once fixed.
- LOW: UnifiedMatrixView `:min=1` for percentage coupon blocks fractional <1% (e.g. 0.5%); validation also rejects 0. Acceptable.
- LOW: mid-session maintenance 503 no longer redirects (see ADM2-1).

## Edits made (~20 lines)
- views/pricing/UnifiedMatrixView.vue flush(): merge untouched room_price columns (price, extra_adult_price, stock, is_active) from current cell state before saveCells.
- views/pricing/UnifiedMatrixView.spec.ts: first test now expects the filled payload (stock 5 server value, not stale 2).

## Commands
- `npx vue-tsc --noEmit`: clean. `npx vitest run`: 24 files, 72 tests passed (BackupView.spec passes; no Pinia failure present).
