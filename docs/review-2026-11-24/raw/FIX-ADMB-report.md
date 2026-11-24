# FIX-ADMB Report

## Status per Finding

### Assigned Primary Findings
- **ADM2-14 (High) — FIXED**: `UnifiedMatrixView.vue:resetRow,rowResetMeta,getRoomExtraAdult,hasExtraAdultOverride` + `RowActionMenu.vue:open`.
  - `extra-adult` row reset sends `{ extra_adult_price: 0 }` (which `PriceCalculator` treats as fallback to `room.extra_adult_price`), keeping `is_active`, `price`, and `stock` untouched; `getRoomExtraAdult`/`hasExtraAdultOverride` mirror the `0 -> room.extra_adult_price` fallback.
  - `room-price` and `room-stock` replace misleading "Đặt lại về mặc định" with explicit "Đóng bán khoảng ngày" (`pi-ban`, `{ is_active: false }`) and a confirmation warning detailing the room name and date range.
  - `ticket` row reset preserves `{ is_active: false }` (verified against `TicketCalculator::lookupPrice`).
- **ADM2-17 (Medium) — FIXED**: `UnifiedMatrixView.vue:setRoomPriceField,hasPendingRoomField,reconcilePending,applyRangeForRow,onQuickApplied,resetRow,loadAll,overlayPendingOntoMaps,dateRange` + `QuickUpdateDialog.vue:doSubmit`.
  - `setRoomPriceField` now merges only the edited field (`price`, `extra_adult_price`, or `stock`) + `source: 'manual'` into `pendingMap` instead of snapshotting all fields.
  - `applyRangeForRow`, `onQuickApplied`, and `resetRow` reconcile/strip affected field(s) in `pendingMap` within the matching entity/date/weekday scope so later `flush()` does not overwrite bulk updates or closed sales.
  - `loadAll()` overlays remaining `pendingMap` edits after fetching server data and clears `errorKeys` when `opts.clearErrors` is set (bulk/manual reload).
  - Date range capped at `MAX_RANGE_DAYS = 92` days with `parseYmdLocal` avoiding UTC date-shift.
- **ADM2-1 (Medium) — FIXED**: `api/client.ts:isFatalOnDown` (response/request interceptors) + `views/errors/ServiceUnavailableView.vue:retry`.
  - Only redirects to `/vie-admin/503` on network failure (`ERR_NETWORK`/`ECONNABORTED`) or `502/503/504` when the request is a GET bootstrap call (`/health`, `/auth/me`) or carries `X-Fatal-On-Down` header. Passes `?from=` (validated to `/vie-admin/*` excluding `/503`) so retry returns to the originating route.
  - HTTP `500` and regular view/form operations reject normally so callers surface errors via `notify.apiError`.
- **ADM2-11 (Medium) — FIXED**: `views/hotels/HotelDetailView.vue:savePolicy,saveInfo,saveMedia,load,isDirty,beforeUnloadHandler`.
  - Removed `await load()` from `savePolicy()`; updates only `pricing_policy` / `cancellation_policy` in-place so unsaved Info/Media edits and active tab state are preserved.
  - Added `await lookup.refresh()` to `saveInfo()` and `saveMedia()`.
  - Added per-section dirty snapshot tracking with `onBeforeRouteLeave` and `beforeunload` guards.
- **ADM2-8 = DATA-10 frontend half (High) — FIXED**: `components/InvoicePreview.vue:totalsRaw,unitLabel`.
  - Uses exact integer-VND formula for tax invoices (`vatRate = Math.max(0, Math.round(cfg.vat_rate ?? 0))`): `preTax = Math.round((total * 100) / (100 + vatRate))`, `tax = total - preTax`.
  - Totals table (wrapped in `<tbody>`) renders `Tạm tính (trước giảm giá)` (`subtotal`), `Giảm giá` (when `> 0`), `Cộng tiền hàng (chưa VAT)` (`preTax`), `Thuế GTGT (r%)` (`tax`), and `TỔNG CỘNG THANH TOÁN` (`total`) so rows add up consistently.
  - `unitLabel()` renders `"Vé"` for ticket items, `"Đêm"` for night lines (or explicit `unit_label` on room lines), and `"Phòng"` for combo/room items when `unit_label` is missing or `"đêm"` on a combo line.
- **PRC-9 / ADM2-19 frontend half (Medium) — FIXED**: `views/coupons/couponBulkForm.ts:toLocalMysql,parseLocalMysql,validateCouponFields` + `views/coupons/CouponDetailView.vue` + `views/coupons/CouponBulkView.vue`.
  - Replaced `toISOString()` / UTC parsing with `toLocalMysql(d)` (`YYYY-MM-DD HH:mm:ss` using local getters) and `parseLocalMysql(s)` in both views; fixed CSV export filename in `CouponBulkView` to use `ymdLocal(new Date())`.
  - Added shared `validateCouponFields` checking percentage `1..100`, fixed `> 0`, non-negative `min_order`/`max_discount`/`usage_limit`/`usage_limit_per_user`, `usage_limit_per_user <= usage_limit`, and `valid_to >= valid_from`, enforced in both `CouponDetailView.save()` and `CouponBulkView.formError`.

### ADM2 Low Findings Fixed in Owned Files
- **ADM2-2 (Low) — FIXED**: `router.ts:onError` uses `reloadOnce(router.resolve(to.fullPath).href)` so `/vie-admin/` base path is preserved.
- **ADM2-3 (Low) — FIXED**: `stores/lookup.store.ts:ensureLoaded,refresh` deduplicates concurrent `ensureLoaded()` calls via module-level `inflight` promise; `refresh()` awaits any `inflight` load before re-fetching.
- **ADM2-4 & ADM2-5 (Low) — FIXED**: `stores/ui.store.ts:effectiveSidebarCollapsed,setAutoCollapsed` + `layouts/DefaultLayout.vue` add `matchMedia('(max-width: 1024px)')` auto-collapse without clobbering persisted desktop preference, and remove the dead notification bell button.
- **ADM2-6 (Low) — FIXED**: `components/DataTablePanel.vue` binds `:loading="loading && data.length > 0"` so pagination/sort/filter over existing rows shows PrimeVue's loading overlay while empty state keeps the skeleton.
- **ADM2-7 (Low) — FIXED**: `components/FilterBar.vue:activeFilters,hasDraft` computes active filter chips from `route.query` rather than unsubmitted draft `state`.
- **ADM2-9 (Low) — FIXED**: `components/media/MediaThumb.vue` adds `tabindex="0"`, `role="button"`, `:aria-pressed="selected"`, `:aria-label`, `@keydown.enter.prevent`, `@keydown.space.prevent`, and `:focus-visible` styling when `clickable`.
- **ADM2-10 (Low) — FIXED**: `views/media/MediaListView.vue:openDetail,closeDetail,doDelete` decouples dialog visibility (`detailVisible`) from `detail` so the loading spinner renders while `mediaApi.get(id)` is in flight.
- **ADM2-12 (Low) — FIXED**: `views/hotels/HotelDetailView.vue`, `views/rooms/RoomDetailView.vue`, `views/rooms/RoomListView.vue` add `<EmptyState>` `v-else` with back button on load failure, link hotel room names to `/rooms/:id`, and replace hardcoded hex colors with design tokens.
- **ADM2-13 (Low) — PARTIAL (frontend half)**: `views/rooms/RoomDetailView.vue:save,saveRule,sortSurcharges,load` & `views/rooms/RoomListView.vue:submitCreate` add client-side cross-field validation (`included_adults <= max_adults`, `free_children_count <= max_children`, `age_from <= age_to`, `child_index_min <= child_index_max`), sort `surcharges` only on load/save, and gate surcharge fetch/UI behind `canEditPricing`. (Backend schema validation is owned by another worker.)
- **ADM2-15 (Low) — FIXED**: `views/pricing/UnifiedMatrixView.vue` + `views/pricing/RowActionMenu.vue` move `.row:hover :deep(.row-menu-btn), .row:focus-within :deep(.row-menu-btn)` into parent and set base `opacity: 0.5` for touch accessibility.
- **ADM2-16 (Low) — FIXED**: `views/pricing/UnifiedMatrixView.vue:fillRowFromCell` & legend copy updated from "600ms auto-save" to `"Nhấn Cập nhật để lưu"`.
- **ADM2-18 (Low) — FIXED**: `views/pricing/BulkWizardView.vue` initializes `price`, `extra_adult_price`, `stock` as `null` with per-field apply toggles (`applyFields`), validates before step 2, and sends only enabled fields (+ `source`).
- **ADM2-20 (Low) — FIXED**: `views/coupons/CouponDetailView.vue` adds `watch(() => route.params.id, ...)` to reload after `router.replace` on create, resets `blankCoupon()` for `new`, and enables the "Phạm vi" tab on create.
- **ADM2-21 (Low) — FIXED**: `views/coupons/couponBulkForm.ts:validateBulkForm` + `views/coupons/CouponBulkView.vue` reject `null`/invalid `quantity`, `randomLength`, and `value`.
- **ADM2-23 (Low) — PARTIAL (frontend entity decoding)**: `views/setup/SetupView.vue:loadSources` applies `decodeEntities(s.label)`. (Eliminating N+1 `usersApi.show()` requires backend `UserController::index` to include `user_login`/`created`.)
- **ADM2-24 (Low) — FIXED**: `views/backup/BackupView.vue:onFile,doRestore,loadTables` adds 20 MB size limit + `reader.onerror`, refreshes tables + `lookup.refresh()` + `loadOrderSources(true)` after restore, and displays SQL/restore errors in a persistent `<Message severity="error">`.
- **ADM2-25 (Low) — FIXED**: `views/activity/ActivityLogView.vue` calls `lookup.ensureLoaded()`, displays `lookup.displayUser(actor_user_id)`, filters actors with user dropdown, and links `customer`, `coupon`, `hotel`, `room` IDs in addition to `order`.

## Tests Added / Extended
- `src/api/client.spec.ts` (4 tests — ADM2-1)
- `src/router.spec.ts` (1 test — ADM2-2)
- `src/stores/lookup.store.spec.ts` (1 test — ADM2-3)
- `src/components/DataTablePanel.spec.ts` (2 tests — ADM2-6)
- `src/components/InvoicePreview.spec.ts` (2 tests — ADM2-8 / DATA-10)
- `src/components/media/MediaThumb.spec.ts` (1 test — ADM2-9)
- `src/views/hotels/HotelDetailView.spec.ts` (3 tests — ADM2-11, ADM2-12)
- `src/views/pricing/UnifiedMatrixView.spec.ts` (3 tests — ADM2-14, ADM2-16, ADM2-17)
- `src/views/pricing/BulkWizardView.spec.ts` (1 test — ADM2-18)
- `src/views/coupons/couponBulkForm.spec.ts` (extended to 10 tests — PRC-9, ADM2-21)
- `src/views/coupons/CouponDetailView.spec.ts` (1 test — PRC-9, ADM2-20)
- `src/views/backup/BackupView.spec.ts` (extended to 3 tests — ADM2-24)

## Verification Tails
- `cd vielimousine-child/admin-app && npx vue-tsc --noEmit`: exit code `0` (no output / 0 errors).
- `cd vielimousine-child/admin-app && npx vitest run`:
```
 Test Files  24 passed (24)
      Tests  72 passed (72)
   Start at  14:06:45
   Duration  13.71s (transform 9.70s, setup 0ms, collect 29.40s, tests 3.56s, environment 39.56s, prepare 5.19s)
```

## Blocked / Handoff (Backend & Other Workers)
1. **PRC-1 (`inc/src/Service/Pricing/PricingCellsService.php:save`)**: `UnifiedMatrixView` (`ADM2-17`) now sends only changed fields in `fields` to `/pricing/cells`. Currently `PricingCellsService::upsertRooms()` defaults omitted `price`/`extra_adult_price`/`stock` to `0` and overwrites all columns on duplicate key. Backend worker must fix PRC-1 so omitted keys in `$fields` are preserved on existing rows and defaulted from room/hotel on insert.
2. **DATA-10 (`inc/templates/invoice/tax-invoice.php`)**: Owned by backend worker; must use the same integer-VND formula (`preTax = round(T * 100 / (100 + r))`, `vat = T - preTax`) and item `unit_label` so PDF output matches `InvoicePreview.vue`.
3. **ADM2-1 (`inc/src/Http/Controllers/SettingsController.php::testEmail`)**: `mail_failed` currently returns HTTP 500; should return 502/422 (frontend already stops redirecting 500s to `/503`).
4. **PRC-8 / PRC-9 / AUTH-17 (`RoomValidation.php`, `SurchargeValidation.php`, `CouponValidation.php`)**: Backend cross-field validation (`included_adults <= max_adults`, `age_from <= age_to`, `valid_to >= valid_from`, percentage `<= 100`) belongs to backend worker.
5. **DATA-1 (`inc/src/Http/Controllers/BackupController.php::restore`)**: Owned by backend worker; `BackupView.vue` already handles both `resp.data.errors` and non-2xx error responses.
6. **ADM2-23 (`inc/src/Http/Controllers/UserController.php::index`)**: Eliminating the N+1 `GET /users/:id` calls in `SetupView.loadStaff()` requires backend `/users` list to include `user_login` and `created`.
