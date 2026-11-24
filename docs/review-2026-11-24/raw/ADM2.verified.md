# ADM2 verified report (VERIFY of ADM2.md)

Notes: all paths under `vielimousine-child/admin-app/src` unless stated. Backend checked: `inc/src/Service/Pricing/RoomPriceBulkService.php`, `PriceCalculator.php`, `OrderService.php`, `Http/Controllers/SettingsController.php`. Settings views judged on current code (EmailTemplateEditor.vue unchanged by the concurrent worker at verification time).

### ADM2-1. Global Axios 5xx/network interceptor forces hard redirect to `/503`
- Verdict: ADJUSTED  · Final severity: medium
- Location: api/client.ts:46-55
- Evidence: Confirmed: any status >=500 (except 501) or ERR_NETWORK on any call runs `location.assign('/vie-admin/503...')`. Backend returns 500 for ordinary business failures, e.g. `SettingsController::testEmail` returns 500 `mail_failed` (SettingsController.php:~80), so one failed test mail ejects the admin from the page and drops unsaved state (matrix `pendingMap`, forms). Reviewer's claim about "Tải lại trang" is only half right: the 503 view also has a retry that probes `/vie/v1/health` and returns to dashboard. No persisted data is corrupted, and it is a deliberate design (comment at line 42), so medium.
- Fix recipe: In `api/client.ts` redirect only for network failure/502/503/504 on GET bootstrap calls (or when `config.headers['X-Fatal-On-Down']` is set), and let 500 reach callers' `notify.apiError`. Optionally pass the previous route in `?from=` so the 503 retry returns there. Backend: `testEmail` mail_failed should be 502/422 rather than 500. Test: mock a 500 from `testEmail`; assert no `location.assign` and a toast shows.
- Fix area: admin-app

### ADM2-2. Stale-chunk error handler redirects outside `/vie-admin/` base path
- Verdict: ADJUSTED  · Final severity: low
- Location: router.ts:139-157 (history base at router.ts:5)
- Evidence: Real: `to.fullPath` is router-relative (`/pricing`), so `window.location.href = targetPath` goes to the WP root path and shows a public 404. Impact is only after a deploy with a stale cache, and the user loses nothing but a click.
- Fix recipe: `reloadOnce(router.resolve(to.fullPath).href)` in the `onError` handler (resolve includes the `/vie-admin` base). Test: unit test with a mocked chunk error asserting `location.href` starts with `/vie-admin/`.
- Fix area: admin-app

### ADM2-3. Concurrent `lookup.ensureLoaded()` calls resolve prematurely
- Verdict: ADJUSTED  · Final severity: low
- Location: stores/lookup.store.ts:61-80
- Evidence: Guard `if (this.loaded || this.loading) return;` does let a second caller return before data arrives. But the reviewer's ordering is backwards: on first load the child view's `onMounted` runs before the layout's (DefaultLayout.vue:111), so the child is the one doing the fetch and the layout's call is the one that returns early without being awaited. The race only hits a view mounted while load is still in flight (fast navigation), e.g. UnifiedMatrixView.vue:184-190 would then prune persisted `selectedHotelIds` against an empty `lookup.hotels`.
- Fix recipe: Keep a module-level `let inflight: Promise<void> | null`; `ensureLoaded()` returns `inflight` when loading; clear it in `finally`; `refresh()` awaits the new promise. Test: call `ensureLoaded()` twice concurrently with a delayed mock and assert both resolve after `hotels` is populated.
- Fix area: admin-app

### ADM2-4. Responsive sidebar at <=1024px hides labels via CSS without collapsed state
- Verdict: ADJUSTED  · Final severity: low
- Location: layouts/DefaultLayout.vue:416-422
- Evidence: Real cosmetic mismatch: the media query hides text via CSS but `.sidebar.collapsed` layout rules and tooltips (`v-tooltip` bound to `ui.sidebarCollapsed`) are not applied, and the toggle cannot expand. Admin is a desktop-first tool, no functional loss.
- Fix recipe: Add a `matchMedia('(max-width:1024px)')` listener in `ui.store` that forces `sidebarCollapsed = true` (without persisting), or duplicate the `.collapsed` rules inside the media query.
- Fix area: admin-app

### ADM2-5. Topbar notification bell button is a dead control
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/admin-app/src/layouts/DefaultLayout.vue:175-181
- Evidence: Copied through from reviewer: bell button has no handler. Remove or wire it up.
- Fix area: admin-app

### ADM2-6. `DataTablePanel` hides loading state during pagination/sort/filter when rows exist
- Verdict: ADJUSTED  · Final severity: low
- Location: components/DataTablePanel.vue:59-82
- Evidence: Confirmed: `:loading="false"` and the skeleton only render in `#empty`; `useApiList.fetchData` (composables/useApiList.ts:65-75) keeps the old `data` while fetching, so no indicator shows on subsequent fetches. Pure UX nuisance.
- Fix recipe: Bind `:loading="loading && data.length > 0"` on `DataTable` (keep skeleton for the empty case). Test: mount with rows and `loading=true`, assert the PrimeVue loading overlay is present.
- Fix area: admin-app

### ADM2-7. `FilterBar` shows chips for unsubmitted draft input
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/admin-app/src/components/FilterBar.vue:33-65
- Evidence: Copied through from reviewer.
- Fix area: admin-app

### ADM2-8. Tax invoice (`InvoicePreview`) computes inconsistent pre-tax/VAT and mislabels unit
- Verdict: DUPLICATE (of DATA-10)  · Final severity: high (as tracked under DATA-10)
- Location: components/InvoicePreview.vue:37-43,168-199
- Evidence: Code confirmed (`taxAmount = round((subtotal-discount)*rate/100)` then `preTax = total - taxAmount`, plus hardcoded "Đêm" unit with room quantity). Same root cause as DATA-10 (tax-invoice.php), which is the server-rendered copy. The SPA preview is a second implementation of the same wrong formula and must be fixed together.
- Fix recipe: Apply DATA-10's recipe: `taxAmount = order.tax || round(total - total/(1+rate/100))`, `preTax = total - taxAmount`, and render rows consistent with the discount row (or fold discount into the line); use `it.unit_label` fallback `Phòng`/`Đêm` for the unit. Best: have the backend return computed `pre_tax`/`vat` once and have both the PHP template and `InvoicePreview` display them. Test: subtotal 2,000,000, discount 200,000, vat 10% gives pre-tax 1,636,364, VAT 163,636, total 1,800,000 in both outputs.
- Fix area: backend-php + admin-app

### ADM2-9. `MediaThumb` lacks keyboard accessibility and ARIA semantics
- Verdict: ADJUSTED  · Final severity: low
- Location: components/media/MediaThumb.vue:30-50
- Evidence: Confirmed: clickable div has no tabindex/role/key handlers, so picker and library are mouse-only. Real a11y gap, but internal admin tool, no business risk.
- Fix recipe: When `clickable`, add `tabindex="0"`, `role="button"`, `:aria-pressed="selected"`, `@keydown.enter.prevent` and `@keydown.space.prevent` emitting `click`. Test: Tab to thumb, press Enter, assert `click` emitted.
- Fix area: admin-app

### ADM2-10. `MediaListView` detail dialog hides loading state
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/admin-app/src/views/media/MediaListView.vue:63-78,175-183
- Evidence: Copied through from reviewer.
- Fix area: admin-app

### ADM2-11. `HotelDetailView.savePolicy` reloads the hotel, discarding unsaved Info/Media edits; lookup not refreshed
- Verdict: CONFIRMED  · Final severity: medium
- Location: views/hotels/HotelDetailView.vue:179-196 (load() at 118-148, template v-if="loading" at 200)
- Evidence: `savePolicy()` calls `await load()`, which sets `loading=true` (unmounts the whole `Tabs` view, resetting the active tab to "info") and re-fetches `hotel.value`, wiping unsaved edits to other tabs. `saveInfo`/`saveMedia` also never call `lookup.refresh()`, so hotel names and ticket prices in `useLookupStore` stay stale (RoomDetailView does call `lookup.refresh()` after its saves).
- Fix recipe: Remove `await load()` from `savePolicy()`; update only `pricing_policy`/`cancellation_policy` from the response. Call `await lookup.refresh()` after `saveInfo()` (and `saveMedia()` if names/thumbs are cached). Add a dirty-state guard via `onBeforeRouteLeave`. Test: edit phone, save policy, assert phone input still shows the edit and `hotelsApi.get` was called once.
- Fix area: admin-app

### ADM2-12. Hotel/Room detail views render blank on load failure; hardcoded light colors
- Verdict: ADJUSTED  · Final severity: low
- Location: views/hotels/HotelDetailView.vue:200-201,401,408-409; views/rooms/RoomDetailView.vue:240-241
- Evidence: Confirmed: `v-if="loading"` / `v-else-if="hotel|room"` with no `v-else`, so a bad id leaves a blank content area after the toast; no link from the hotel rooms table to `/rooms/:id` (HotelDetailView.vue:325-329); hardcoded `#4b5563`, `#dcfce7`, `#f3f4f6`. A dark mode does exist (`.dark-mode`, composables/useTheme.ts), so the colors are a real but cosmetic issue.
- Fix recipe: Add `<EmptyState>` `v-else` with a back button; wrap room name in `RouterLink`; replace hex with `--p-text-muted-color`/app tint tokens. Test: mock a 404 and assert the empty state renders.
- Fix area: admin-app

### ADM2-13. Room create/edit and child surcharge editor lack range/consistency validation
- Verdict: ADJUSTED  · Final severity: low
- Location: views/rooms/RoomListView.vue:54-81; views/rooms/RoomDetailView.vue:60-105; backend inc/src/Validation/Schemas/RoomValidation.php, SurchargeValidation.php
- Evidence: Confirmed that neither SPA nor backend validators check `included_adults <= max_adults`, `free_children_count <= max_children`, `age_from <= age_to`, or `child_index_min <= child_index_max` (rules only have per-field `min`). The live `childRules` sort causes row jumping while editing indexes. Staff-entered config error with limited blast radius (`RoomAllocation` uses `max_adults` as capacity), so low.
- Fix recipe: Add cross-field checks server-side in `RoomService`/`SurchargeService` (422) and mirror in the SPA before save; sort `surcharges` only after load/save rather than in the computed; gate surcharge editing behind `canEditPricing`. Test: PUT room with included 4 / max 2 returns 422; surcharge with age_from 12 / age_to 5 returns 422.
- Fix area: backend-php + admin-app

### ADM2-14. Pricing matrix per-row reset deactivates the whole `room_prices` record
- Verdict: CONFIRMED  · Final severity: high
- Location: views/pricing/UnifiedMatrixView.vue:374-396 (backend inc/src/Service/Pricing/RoomPriceBulkService.php:46-90; PriceCalculator.php:104; OrderService.php:583,617)
- Evidence: `resetRow` sends `{is_active:false}` for `room-price`, `extra-adult` and `room-stock` rows alike. Backend `bulkUpsert` runs `INSERT ... ON DUPLICATE KEY UPDATE is_active = VALUES(is_active)` only; price/extra/stock values remain in the row but the row is inactive. `PriceCalculator` treats `is_active != 1` as `noPrice` and returns "Hết phòng đêm X", and `OrderService` stock lock requires `is_active = 1`. So the real effect is worse than described: resetting one row (even just "PT NL") closes the room for sale for every date in the visible range, rather than restoring defaults. Also, the row menu's "Đặt lại về mặc định" label and the confirm text "Tắt tất cả override" are misleading, and for dates with no row the room is also unavailable (there is no implicit default), so "reset to default" is not a valid concept for price/stock.
- Fix recipe: In `resetRow`, make the action row-specific: `extra-adult` -> `{ extra_adult_price: 0 }` (PriceCalculator.php:117-120 falls back to the room default when 0); for `room-price`/`room-stock` replace with an explicit "Đóng bán" action (keep `is_active:false`, relabel and confirm with the actual consequence and date range), or drop reset for those rows. Keep the ticket row as is only after checking `TicketPrice` semantics. Test: bulk reset on an extra-adult row leaves `is_active=1`, `price` and `stock` unchanged (backend-visible via the matrix endpoint); price check on those dates still succeeds.
- Fix area: admin-app

### ADM2-15. `RowActionMenu` trigger permanently invisible due to broken scoped `:deep(.row:hover)`
- Verdict: ADJUSTED  · Final severity: low
- Location: views/pricing/RowActionMenu.vue:133-135 (parent `.row` at UnifiedMatrixView.vue:575)
- Evidence: Confirmed: `.row` is an ancestor in the parent, and scoped `:deep(.row:hover)` compiles to `[data-v-x] .row:hover ...`, which cannot match; the button stays `opacity:0` unless focused. Per-row apply/reset menu is effectively hidden (also on touch). Bulk updates remain available via `QuickUpdateDialog`/`BulkWizardView`, so low; note it incidentally limits the exposure of ADM2-14.
- Fix recipe: Move the rule to the parent: `.row:hover :deep(.row-menu-btn), .row:focus-within :deep(.row-menu-btn) { opacity: 1 }`, and use `opacity: .5` as the base state for touch. Test: Playwright hover over the row and assert the button is visible.
- Fix area: admin-app

### ADM2-16. Pricing matrix falsely says changes auto-save after 600ms
- Verdict: ADJUSTED  · Final severity: low
- Location: views/pricing/UnifiedMatrixView.vue:460,696
- Evidence: Confirmed: saving only occurs in `flush()` via the "Cập nhật" button (line 513); no debounce exists. Mitigated by the visible pending badge and the `beforeunload`/route-leave guards (lines 168-178).
- Fix recipe: Change the toast and legend copy to "Nhấn Cập nhật để lưu" (or implement debounce). Test: snapshot of the legend/toast text.
- Fix area: admin-app

### ADM2-17. `UnifiedMatrixView` reloads data without reconciling `pendingMap`
- Verdict: CONFIRMED  · Final severity: medium
- Location: views/pricing/UnifiedMatrixView.vue:139-164,238-299,336-396
- Evidence: `loadAll()` replaces the price maps (dropping optimistic values) but never touches `pendingMap`/`errorKeys`. Worse than reported: `setRoomPriceField` enqueues the full snapshot `{price, extra_adult_price, stock, is_active}` of the edited cell, so a later "Cập nhật" after a QuickUpdate/range apply/reset on that room silently overwrites the newer stock/extra price with stale values, and reset (is_active:false) is overwritten with `is_active:true`. Reviewer's `VirtualScroller` fixed `item-size=40` vs 48/64px headers is real but cosmetic; `dateRange` has no cap.
- Fix recipe: Before `applyRangeForRow`, `resetRow` and QuickUpdate apply, either require flushing pending edits first (block with a confirm) or drop pending keys in the affected room/date range; in `loadAll()` after a bulk operation, clear `errorKeys`. In `setRoomPriceField`, enqueue only the changed field (the backend upsert already only updates sent fields). Cap the date range (e.g. 92 days). Test: edit cell A, run range apply on that room's stock, click Cập nhật, assert the stock is not reverted.
- Fix area: admin-app

### ADM2-18. `BulkWizardView` overwrites price, extra adult price and stock together with hardcoded defaults
- Verdict: ADJUSTED  · Final severity: low
- Location: views/pricing/BulkWizardView.vue:48-54,99-107,118-140
- Evidence: Confirmed: `values` defaults to 1,500,000 / 300,000 / 10 and all three are always sent, so a user wanting only stock changes prices too. Mitigated because the wizard's confirm step (lines 259-261) displays all three values, and the page is explicitly "set values". Date-order check is only via `cellCount === 0`, which covers `from > to`.
- Fix recipe: Initialise to null and add per-field "áp dụng" toggles; include only checked fields in the payload (backend `bulkUpsert` already supports partial fields); require non-null before leaving step 2. Test: toggle only stock and assert payload keys are `stock` and `source` only.
- Fix area: admin-app

### ADM2-19. Coupon validity dates use UTC `toISOString()`
- Verdict: DUPLICATE (of PRC-9)  · Final severity: medium (as tracked under PRC-9)
- Location: views/coupons/CouponDetailView.vue:58-69; views/coupons/CouponBulkView.vue:72-74
- Evidence: Same root cause and same lines as PRC-9's SPA-side bug (UTC serialisation vs. local `current_time('mysql')`). PRC-9 sets final severity medium; do not fix separately.
- Fix recipe: As in PRC-9: a `toLocalMysql(d)` helper using local getters in both views, and a getter that parses the string as local time.
- Fix area: admin-app

### ADM2-20. Single coupon creation: "Phạm vi" tab disabled, validation, no reload after `router.replace`
- Verdict: ADJUSTED  · Final severity: low
- Location: views/coupons/CouponDetailView.vue:71-75,104-127,147
- Evidence: Validation part (percentage > 100, date order, null value) is the same missing-validation root cause as PRC-9/AUTH-17 and is tracked there. Unique remainder: route `coupons/:id` is shared by `new` and numeric ids (router.ts:75), so after `router.replace` the same instance stays mounted with no `watch(route.params.id)`; `coupon.value.id` stays undefined, breadcrumb stays "Tạo mới", usage tab is empty (subsequent saves still use the route id so function is intact). New coupons default `is_active: true` and the scope tab is disabled until after creation, so a hotel-specific coupon is briefly site-wide.
- Fix recipe: Add `watch(() => route.params.id, load)` (or `:key="route.fullPath"` on the view); default new coupons to `is_active: false` or enable the "Phạm vi" tab on create; validation via the PRC-9/AUTH-17 fix. Test: create a coupon, assert breadcrumb shows the code and `coupon.id` is set.
- Fix area: admin-app

### ADM2-21. `CouponBulkView` allows `null` quantity / discount value
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/admin-app/src/views/coupons/CouponBulkView.vue:107-114,195,235,319; vielimousine-child/admin-app/src/views/coupons/couponBulkForm.ts:29-51
- Evidence: Copied through from reviewer.
- Fix area: admin-app

### ADM2-22. Email template editor test send uses saved server state; dark mode and chips issues
- Verdict: ADJUSTED  · Final severity: low
- Location: views/settings/EmailTemplateEditor.vue:29-39,75; views/settings/SettingsView.vue:294
- Evidence: Confirmed: `testEmail(templateKey, to)` sends only the template key and recipient; `SettingsController::testEmail` renders from the saved option with `Fixtures::sampleOrder()`, so draft edits are not previewed. `.tpl-editor` has `background:#fff` (dark-mode issue), and `Chips` has no `add-on-blur`. UX only.
- Fix recipe: Pass the draft `subject`/`body` in the test request (backend uses the override when provided) or auto-save/warn before test; replace `#fff` with `var(--p-content-background)`; set `add-on-blur` on the Chips. Test: send test with an unsaved draft and assert the mail body contains the draft text.
- Fix area: admin-app + backend-php

### ADM2-23. `SetupView` N+1 `GET /users/:id` and missing entity decoding
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/admin-app/src/views/setup/SetupView.vue:49-77,177-188
- Evidence: Copied through from reviewer.
- Fix area: admin-app

### ADM2-24. `BackupView` restore leaves stale state; no file size check; errors in a transient toast
- Verdict: ADJUSTED  · Final severity: low
- Location: views/backup/BackupView.vue:69-96,106-115
- Evidence: Confirmed: after `doRestore()` neither `backupApi.tables()` nor `lookup.refresh()` runs, no `reader.onerror`/size guard, and errors are shown via a 6s toast (`useNotify.apiError`, composables/useNotify.ts:25). Administrator-only (`vie_manage_backup`), rare operation, and the user is told errors exist plus snapshot name; the API-contract part (HTTP 200 with `errors`) is DATA-1.
- Fix recipe: After restore, `await Promise.all([loadTables(), lookup.refresh()])`; render `errs` in a persistent `Message severity="error"`; add `reader.onerror` and a file-size check consistent with PHP `upload_max_filesize`/`post_max_size`. Test: restore mock with errors keeps the message visible after 10s and calls `lookup.refresh`.
- Fix area: admin-app

### ADM2-25. `ActivityLogView` shows raw `actor_user_id`, no entity links
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: vielimousine-child/admin-app/src/views/activity/ActivityLogView.vue:27,77-84,104
- Evidence: Copied through from reviewer.
- Fix area: admin-app

## Summary table

| ID | Final severity | Verdict | Fix area |
| --- | --- | --- | --- |
| ADM2-1 | medium | ADJUSTED | admin-app |
| ADM2-2 | low | ADJUSTED | admin-app |
| ADM2-3 | low | ADJUSTED | admin-app |
| ADM2-4 | low | ADJUSTED | admin-app |
| ADM2-5 | low | UNVERIFIED-LOW | admin-app |
| ADM2-6 | low | ADJUSTED | admin-app |
| ADM2-7 | low | UNVERIFIED-LOW | admin-app |
| ADM2-8 | high | DUPLICATE (DATA-10) | backend-php + admin-app |
| ADM2-9 | low | ADJUSTED | admin-app |
| ADM2-10 | low | UNVERIFIED-LOW | admin-app |
| ADM2-11 | medium | CONFIRMED | admin-app |
| ADM2-12 | low | ADJUSTED | admin-app |
| ADM2-13 | low | ADJUSTED | backend-php + admin-app |
| ADM2-14 | high | CONFIRMED | admin-app |
| ADM2-15 | low | ADJUSTED | admin-app |
| ADM2-16 | low | ADJUSTED | admin-app |
| ADM2-17 | medium | CONFIRMED | admin-app |
| ADM2-18 | low | ADJUSTED | admin-app |
| ADM2-19 | medium | DUPLICATE (PRC-9) | admin-app |
| ADM2-20 | low | ADJUSTED | admin-app |
| ADM2-21 | low | UNVERIFIED-LOW | admin-app |
| ADM2-22 | low | ADJUSTED | admin-app + backend-php |
| ADM2-23 | low | UNVERIFIED-LOW | admin-app |
| ADM2-24 | low | ADJUSTED | admin-app |
| ADM2-25 | low | UNVERIFIED-LOW | admin-app |
