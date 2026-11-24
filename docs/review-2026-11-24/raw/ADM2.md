# ADM2 Review Report — Admin SPA (Config, Shell & Views)

### ADM2-1. Global Axios 5xx/network interceptor forces hard redirect to `/503`, destroying unsaved form work
- Severity: high
- Category: ux
- Location: vielimousine-child/admin-app/src/api/client.ts:46-55
- Problem: The Axios response interceptor treats any HTTP status `>= 500` (except `501`) or transient network error (`ERR_NETWORK`, `ECONNABORTED`) on any API request as a fatal system outage and immediately executes `location.assign('/vie-admin/503?reason=...')`. Because this triggers a full browser navigation on any failed request—including form saves, background lookups, media uploads, or test-email/test-connection actions—the user immediately loses all unsaved edits in memory. Furthermore, on `ServiceUnavailableView.vue:29-31`, clicking "Tải lại trang" calls `location.reload()`, which simply reloads `/vie-admin/503` instead of returning to the previous route.
- Failure scenario: Staff spends 10 minutes editing a hotel/room description, pricing matrix, or email template and clicks "Lưu"; a transient network hiccup or a single endpoint returning HTTP 500 immediately navigates the browser to `/vie-admin/503`, wiping all unsaved work with no way to recover or retry the save.
- Suggested fix: Remove the unconditional `location.assign('/vie-admin/503')` from `api/client.ts` (or restrict it strictly to initial app bootstrap/health checks) and let action callers surface 5xx/network errors via `notify.apiError` so users stay on their page and can retry saving.

### ADM2-2. Stale-chunk error handler redirects outside `/vie-admin/` base path to public site 404
- Severity: medium
- Category: logic
- Location: vielimousine-child/admin-app/src/router.ts:139-157
- Problem: The router is configured with `history: createWebHistory('/vie-admin/')`, so `to.fullPath` in `router.onError((err, to) => reloadOnce(to.fullPath))` contains the router-relative path (e.g. `/orders` or `/pricing`) without the `/vie-admin` base prefix. Inside `reloadOnce`, `window.location.href = targetPath` navigates the browser to `/orders` at the WordPress root instead of `/vie-admin/orders`.
- Failure scenario: After a new deployment invalidates Vite chunk hashes, an admin clicking "Bảng giá" (`/pricing`) triggers `router.onError`, which sets `window.location.href = '/pricing'` and lands the user on a public WordPress 404 page instead of reloading `/vie-admin/pricing`.
- Suggested fix: Resolve the full browser URL via `router.resolve(to).href` (or prefix with `import.meta.env.BASE_URL` / `/vie-admin`) before assigning `window.location.href`.

### ADM2-3. Concurrent `lookup.ensureLoaded()` calls resolve prematurely while fetch is still in flight
- Severity: medium
- Category: logic
- Location: vielimousine-child/admin-app/src/stores/lookup.store.ts:61-80
- Problem: `ensureLoaded()` guards concurrent calls with `if (this.loaded || this.loading) return;` instead of storing and returning the in-flight Promise. Because `DefaultLayout.vue` calls `lookup.ensureLoaded()` in `onMounted` and child views also call `await lookup.ensureLoaded()` in their own `onMounted` hooks (which run before the parent's `onMounted` in Vue 3), the second caller sees `this.loading === true` and `await lookup.ensureLoaded()` resolves immediately with empty `lookup.hotels` / `lookup.rooms` arrays before the network requests complete.
- Failure scenario: When opening a view that awaits `lookup.ensureLoaded()` and then reads `lookup.hotels` (e.g. auto-selecting the first hotel or building lookup maps on mount), the second caller proceeds while `lookup.hotels` is still `[]`.
- Suggested fix: Store the in-flight `Promise<void> | null` in a module variable and return that same promise whenever `this.loading` is true.

### ADM2-4. Responsive sidebar at `<= 1024px` hides labels via CSS without updating collapsed state, breaking layout and tooltips
- Severity: medium
- Category: ui
- Location: vielimousine-child/admin-app/src/layouts/DefaultLayout.vue:116-159,416-427
- Problem: At `@media (max-width: 1024px)`, CSS forces `.sidebar { width: var(--sidebar-width-collapsed); }` and hides `.brand-text`, `.nav-link span`, `.nav-group-label`, and `.sidebar-footer` via `display: none`. However, `ui.sidebarCollapsed` remains `false` by default, so `.sidebar.collapsed` rules (centering icons, stacking `.sidebar-brand` vertically) do not apply—leaving the 38px brand icon and toggle button cramped horizontally in a 72px rail, disabling icon tooltips (`v-tooltip.right="ui.sidebarCollapsed ? m.label : ''"`), and making it impossible for tablet/mobile users to expand the sidebar menu.
- Failure scenario: On an iPad or 1024px laptop window with default settings (`sidebarCollapsed === false`), the sidebar renders as a narrow 72px strip with off-center icons, no tooltips on hover, a overflowing header brand row, and a "Thu gọn menu" toggle button that cannot expand the menu.
- Suggested fix: Either synchronize `ui.sidebarCollapsed` with a `matchMedia('(max-width: 1024px)')` listener / mobile drawer overlay, or apply all `.sidebar.collapsed` layout rules inside `@media (max-width: 1024px)` and enable tooltips whenever collapsed visually.

### ADM2-5. Topbar notification bell button is a non-functional dead control
- Severity: low
- Category: ux
- Location: vielimousine-child/admin-app/src/layouts/DefaultLayout.vue:175-181
- Problem: The topbar renders a notification bell `<Button icon="pi pi-bell" aria-label="Thông báo" />` with no `@click` handler, popover, or route target. Clicking it produces no action or feedback.
- Failure scenario: Admin clicks the "Thông báo" bell expecting to see recent order/payment notifications and nothing happens.
- Suggested fix: Remove or hide the button until a notification center is implemented, or wire it to the activity log / notifications popover.

### ADM2-6. `DataTablePanel` hides loading state during pagination, sorting, and filtering when rows already exist
- Severity: medium
- Category: ux
- Location: vielimousine-child/admin-app/src/components/DataTablePanel.vue:59-82
- Problem: `DataTablePanel` passes `:loading="false"` to PrimeVue `DataTable` and only renders `<LoadingState v-if="loading">` inside `<template #empty>`. Because `useApiList.ts:65-75` keeps existing `data.value` populated while fetching the next page, sort order, or filter query, `<template #empty>` is not rendered after the initial load, leaving the table completely static with stale rows and zero loading indicator during subsequent fetches.
- Failure scenario: Staff on page 1 (20 rows) switches to page 2 or clicks "Lọc" over a slow connection; the table continues showing page 1 rows with no spinner or skeleton until the response returns.
- Suggested fix: Pass `:loading="loading && data.length > 0"` to `DataTable` (or render a loading overlay bar above the table when `loading` is true).

### ADM2-7. `FilterBar` displays "Bộ lọc đang áp dụng" chips for unsubmitted draft input and never clears `localStorage` on reset
- Severity: low
- Category: ux
- Location: vielimousine-child/admin-app/src/components/FilterBar.vue:33-65
- Problem: `activeFilters` is computed from the local mutable `state` reactive object rather than `route.query`. As soon as the user types into a text field or changes a dropdown—before clicking "Lọc" or pressing Enter—the chip bar labeled `aria-label="Bộ lọc đang áp dụng"` immediately displays the unapplied draft value as if the table were already filtered by it. Additionally, `useApiList`'s `clearStored()` is never called on reset.
- Failure scenario: User types `"Sheraton"` into a filter input without pressing Enter; the chip `"Khách sạn: Sheraton"` appears under "Bộ lọc đang áp dụng" while the table still shows unfiltered results.
- Suggested fix: Compute `activeFilters` from applied `route.query` values rather than unapplied draft `state`.

### ADM2-8. Tax invoice (`InvoicePreview`) computes mathematically inconsistent pre-tax and VAT amounts and mislabels room quantity as "Đêm"
- Severity: high
- Category: logic
- Location: vielimousine-child/admin-app/src/components/InvoicePreview.vue:37-43,168-199
- Problem: In `InvoicePreview.vue`, when `template === 'tax_invoice'` and `order.tax === 0` with `vatRate > 0`, `taxAmount` is calculated as `Math.round((base * vatRate) / 100)` (as if `base` were pre-tax) and then subtracted from `total` (`preTax = total - taxAmount`, as if `total` were tax-inclusive). As a result, `taxAmount` is not `vatRate%` of `preTax` (e.g. for a 10,000,000đ order at 10% VAT, it prints "Cộng tiền hàng: 9.000.000đ" and "Thuế GTGT (10%): 1.000.000đ", which is 11.11% of 9,000,000đ, while the line-item "Thành tiền" column sums to 10.000.000đ). Furthermore, line 168 hardcodes "Đơn vị tính" as `"Đêm"` while line 169 outputs `it.quantity` (number of rooms), so a 1-room, 3-night booking prints "Đơn vị tính: Đêm | Số lượng: 1".
- Failure scenario: Issuing a "Hoá đơn bán hàng" (`tax_invoice`) with `vat_rate = 10` for a 10,000,000đ order (1 room, 3 nights) produces an invalid invoice showing Quantity = 1 Đêm, Line Total = 10,000,000đ, Pre-tax = 9,000,000đ, and 10% VAT = 1,000,000đ.
- Suggested fix: If `total` is VAT-inclusive, compute `preTax = Math.round(total / (1 + vatRate / 100))` and `taxAmount = total - preTax` (and adjust line-item pre-tax amounts accordingly); change "Đơn vị tính" from `"Đêm"` to `"Phòng"`.

### ADM2-9. Media thumbnails (`MediaThumb`) lack keyboard accessibility and ARIA semantics
- Severity: medium
- Category: a11y
- Location: vielimousine-child/admin-app/src/components/media/MediaThumb.vue:30-50
- Problem: `MediaThumb` renders a plain `<div class="thumb" @click.stop="clickable && emit('click')">` without `tabindex`, `role`, `aria-label`, `aria-selected`/`aria-checked`, or keyboard event handlers (`@keydown.enter`, `@keydown.space`). Consequently, keyboard and screen-reader users cannot select images in `MediaPickerDialog` or open image details in `MediaListView`.
- Failure scenario: An admin navigating `MediaPickerDialog` or `MediaListView` via Tab key skips over every image in the grid and cannot pick a hotel/room thumbnail without a mouse.
- Suggested fix: When `clickable` is true, add `tabindex="0"`, `role="button"` (or `checkbox`/`option`), `:aria-pressed="selected"`, and `@keydown.enter.prevent="emit('click')"` / `@keydown.space.prevent="emit('click')"`.

### ADM2-10. `MediaListView` detail dialog hides loading state because visibility is bound to `!!detail`
- Severity: low
- Category: ux
- Location: vielimousine-child/admin-app/src/views/media/MediaListView.vue:63-78,175-183
- Problem: `openDetail(id)` sets `detailLoading.value = true` before calling `await mediaApi.get(id)`, and only assigns `detail.value = resp.data` after the request finishes. Because the `Dialog` binds `:visible="!!detail"`, the dialog stays closed while `detailLoading` is true, rendering `<div v-if="detailLoading">` unreachable on initial open and giving no visual feedback when an image is clicked.
- Failure scenario: User clicks an image in "Thư viện ảnh" over a slow connection; nothing happens on screen until `GET /media/:id` completes.
- Suggested fix: Bind `:visible="detailLoading || !!detail"` so the dialog opens immediately with its spinner while fetching.

### ADM2-11. `HotelDetailView` policy save reloads the entire hotel from server, overwriting unsaved Info/Media tab edits, and never refreshes `lookupStore`
- Severity: medium
- Category: data
- Location: vielimousine-child/admin-app/src/views/hotels/HotelDetailView.vue:102-116,152-196
- Problem: `HotelDetailView` splits a single `hotel` reactive object across the "Thông tin", "Hình ảnh", and "Chính sách" tabs with separate save buttons per tab. Clicking "Lưu chính sách" (`savePolicy`) calls `await load()` on line 190, which re-fetches `/hotels/:id` and overwrites `hotel.value`, silently discarding any unsaved changes the user made in the "Thông tin" or "Hình ảnh" tabs. Additionally, neither `saveInfo()`, `saveMedia()`, nor `savePolicy()` calls `lookup.refresh()`, leaving stale hotel names and default ticket prices in `useLookupStore` across the app.
- Failure scenario: Admin edits the hotel phone/address on the "Thông tin" tab, switches to "Chính sách" to update cancellation text, and clicks "Lưu chính sách"; `load()` runs and wipes out the phone/address edits on the "Thông tin" tab.
- Suggested fix: Do not call `load()` inside `savePolicy()` (only update `hotel.value.pricing_policy` and `cancellation_policy` from the response), call `await lookup.refresh()` after `saveInfo()`, and warn before leaving with unsaved changes.

### ADM2-12. `HotelDetailView` and `RoomDetailView` render a blank screen on load failure or invalid ID and lack dark-mode token support
- Severity: medium
- Category: ui
- Location: vielimousine-child/admin-app/src/views/hotels/HotelDetailView.vue:118-148,200-201,320-356,401-409; vielimousine-child/admin-app/src/views/rooms/RoomDetailView.vue:184-208,240-241
- Problem: Both `HotelDetailView` and `RoomDetailView` use `<div v-if="loading">...</div><div v-else-if="hotel/room">...</div>` without a `v-else` fallback. If `GET /hotels/:id` or `GET /rooms/:id` fails (e.g. deleted or non-existent ID), `loading` becomes `false` and the view renders an empty blank page with no error state or back button. In addition, the rooms table in `HotelDetailView.vue:325-329` has no link/action to open `/rooms/:id`, and `HotelDetailView.vue:401,408-409` / `RoomListView.vue:235` hardcode light-mode colors (`#4b5563`, `#dcfce7`, `#f3f4f6`) that lose contrast in dark mode.
- Failure scenario: Navigating to `/hotels/99999` or `/rooms/99999` shows a toast that disappears after 6 seconds, leaving a completely blank content area.
- Suggested fix: Add a `v-else` `<EmptyState>` with a button to return to `/hotels` or `/rooms`, wrap room names in `<RouterLink :to="`/rooms/${data.id}`">`, and replace hardcoded hex colors with adaptive tokens (`--p-text-muted-color`, `--app-tint-success`).

### ADM2-13. Room create/edit and child surcharge editor lack range/consistency validation and re-sort rows live while editing
- Severity: medium
- Category: validation
- Location: vielimousine-child/admin-app/src/views/rooms/RoomListView.vue:54-81; vielimousine-child/admin-app/src/views/rooms/RoomDetailView.vue:60-105,212-236,318-334
- Problem: Neither `RoomListView.submitCreate()` nor `RoomDetailView.save()` validates that `included_adults <= max_adults`, `free_children_count <= max_children`, or (on edit) that `room.name.trim()` is non-empty. In `RoomDetailView`'s child surcharge table (`saveRule`, lines 78-105), there is no check that `age_from <= age_to`, `child_index_min <= child_index_max`, or that rules do not overlap; `rule.amount` remains editable even when `rule.is_free` is enabled; and the surcharge section is visible to users without `canEditPricing`. Worse, `childRules` (lines 60-64) sorts in a live `computed` by `child_index_min` and `age_from`, causing table rows to jump positions mid-edit as the user changes those numbers.
- Failure scenario: Staff sets `included_adults = 4` and `max_adults = 2` (or `age_from = 12, age_to = 5` on a child surcharge rule) and clicks "Lưu"; invalid capacity/age bounds are persisted without warning, and editing `child_index_min` causes the active row to jump to another row position while typing.
- Suggested fix: Validate `included_adults <= max_adults`, `free_children_count <= max_children`, `age_from <= age_to`, and `child_index_max === null || child_index_min <= child_index_max` before saving; sort `surcharges` only on initial load and after save rather than in a live computed property; and gate surcharge price editing with `canEditPricing`.

### ADM2-14. Pricing matrix row reset on any room row (`room-price`, `extra-adult`, or `room-stock`) deactivates the entire `room_prices` record
- Severity: high
- Category: data
- Location: vielimousine-child/admin-app/src/views/pricing/UnifiedMatrixView.vue:374-396
- Problem: In `UnifiedMatrixView.vue`, daily room price (`price`), extra adult surcharge (`extra_adult_price`), and room inventory (`stock`) are stored as columns on the same `room_prices` record. However, `resetRow(row)` exposes a per-row "Đặt lại về mặc định" action on all three rows (`room-price`, `extra-adult`, and `room-stock`) and executes `roomPricesApi.bulk({ room_ids: [row.room.id], ...scope }, { is_active: false })` regardless of which row was clicked. Resetting "PT NL" (`extra-adult`) or "Số lượng" (`room-stock`) therefore marks the entire `room_prices` record `is_active: false` for the date range, wiping out the room's price, extra-adult surcharge, and stock availability simultaneously.
- Failure scenario: An admin wants to reset only the "PT NL" (extra adult price) row back to the room's default for a 14-day period and clicks "Đặt lại về mặc định" on the "PT NL" row; the room's custom daily selling prices and room stock for all 14 days are deactivated too.
- Suggested fix: When resetting a single row kind, only reset that specific column (`{ price: room.base_price }`, `{ extra_adult_price: room.extra_adult_price }`, or `{ stock: 0 }`) instead of setting `is_active: false` on the whole `room_prices` row.

### ADM2-15. `RowActionMenu` trigger button is permanently invisible (`opacity: 0`) due to broken scoped `:deep(.row:hover)` selector
- Severity: medium
- Category: ui
- Location: vielimousine-child/admin-app/src/views/pricing/RowActionMenu.vue:133-135
- Problem: `RowActionMenu.vue` hides its ellipsis trigger button with `.row-menu-btn { opacity: 0; }` and attempts to reveal it on row hover using `:deep(.row:hover) .row-menu-btn`. In Vue 3 scoped CSS, `:deep()` only matches descendants of the component, whereas `.row` lives in the parent component (`UnifiedMatrixView.vue`). Because `.row` is an ancestor rather than a descendant and there is no `.row-menu-btn:hover` rule, the selector never matches and the row action button remains invisible (`opacity: 0`) on hover and on touch devices.
- Failure scenario: Admin hovers over "Giá phòng", "PT NL", or "Số lượng" rows in the pricing matrix looking for the row bulk-apply/reset menu; the `...` button stays completely invisible (`opacity: 0`) unless focused via keyboard Tab or clicked blindly.
- Suggested fix: Add `.row-menu-btn:hover { opacity: 1; }` in `RowActionMenu.vue` and move the `.row:hover :deep(.row-menu-btn) { opacity: 1; }` rule to the parent `UnifiedMatrixView.vue` (or keep the button visible at `opacity: 0.6`).

### ADM2-16. Pricing matrix falsely tells users changes auto-save after 600ms when saving is strictly manual
- Severity: medium
- Category: ux
- Location: vielimousine-child/admin-app/src/views/pricing/UnifiedMatrixView.vue:64-66,459-461,696
- Problem: Cell edits in `UnifiedMatrixView.vue` are queued into `pendingMap` and are only persisted when the user explicitly clicks the "Cập nhật" button (`flush()`). However, both the double-click row-fill toast (`line 460: "sẽ tự lưu sau 600ms"`) and the matrix footer legend (`line 696: "Sửa giá rồi Tab/Enter · Tự lưu sau 600ms"`) tell the user that edits are automatically saved after 600ms.
- Failure scenario: Staff edits prices or double-clicks to fill a row, sees the toast saying "sẽ tự lưu sau 600ms", waits a second without clicking "Cập nhật", and assumes the prices are already live on the website.
- Suggested fix: Update the toast and legend copy in `UnifiedMatrixView.vue:460,696` to instruct the user to click **"Cập nhật"** to save changes (or implement the debounced auto-save).

### ADM2-17. `UnifiedMatrixView` reloads matrix data without clearing or reconciling `pendingMap`, causing stale pending edits and mismatched cell displays
- Severity: medium
- Category: logic
- Location: vielimousine-child/admin-app/src/views/pricing/UnifiedMatrixView.vue:139-164,181,272-299,336-396
- Problem: When `loadAll()` runs (triggered by changing `dateFrom`/`dateTo`, clicking "Tải lại", running `applyRangeForRow`/`resetRow`, or applying `QuickUpdateDialog`), it replaces `roomPriceMap`, `surchargePriceMap`, and `ticketPriceMap` with server data but leaves `pendingMap` untouched. As a result, cells revert visually to server values while still showing the yellow `pending` indicator, and clicking "Cập nhật" (`flush()`) later re-applies stale `pendingMap` entries over the newly bulk-updated or reloaded data. Furthermore, `VirtualScroller` (`line 542-546`) is configured with a fixed `:item-size="40"` even though `hotel-header` rows are `48px` and `room-header` rows are `64px`, causing virtual scroll height calculations to drift.
- Failure scenario: Admin edits cell A (queued in `pendingMap`), then uses "Cập nhật nhanh" (`QuickUpdateDialog`) to update that room's prices; `loadAll()` refreshes the grid, but `pendingMap` still holds the old edit for cell A and overwrites the bulk update when "Cập nhật" is clicked.
- Suggested fix: Clear (or prune affected keys from) `pendingMap` and `errorKeys` when `loadAll()`, `applyRangeForRow()`, `resetRow()`, or `QuickUpdateDialog` applies changes, and cap `dateRange` (e.g. max 90/365 days) so multi-year ranges cannot freeze the DOM.

### ADM2-18. `BulkWizardView` (`/pricing/bulk`) unconditionally overwrites price, extra adult price, and stock together and allows `null` numeric values
- Severity: medium
- Category: ux
- Location: vielimousine-child/admin-app/src/views/pricing/BulkWizardView.vue:48-54,99-107,118-140
- Problem: Unlike `QuickUpdateDialog` (which lets the admin choose whether to update room price, extra-adult surcharge, or stock individually), `BulkWizardView` pre-fills all three fields with hardcoded defaults (`price: 1500000, extra_adult_price: 300000, stock: 10`) and sends all three in `roomPricesApi.bulk(..., values.value)`. An admin using `/pricing/bulk` to change only room stock or only weekend price will overwrite the other two fields across all selected rooms and dates. In addition, Step 1 (`nextStep`) does not validate that `date_from <= date_to` explicitly or that cleared `InputNumber` fields (`null`) are non-null before advancing to Step 2.
- Failure scenario: Admin opens "Cập nhật hàng loạt" (`/pricing/bulk`) to set `stock = 5` for 10 rooms over 30 days and leaves the pre-filled price fields untouched; all 10 rooms have their selling prices overwritten to 1,500,000đ and extra adult prices overwritten to 300,000đ.
- Suggested fix: Add per-field checkboxes/toggles (or reuse `QuickUpdateDialog`'s single-target selector) so only selected fields are included in the bulk payload, and validate non-null numeric values before submission.

### ADM2-19. Coupon validity dates (`valid_from` / `valid_to`) use UTC `toISOString()`, shifting timestamps back by 7 hours on every selection
- Severity: high
- Category: logic
- Location: vielimousine-child/admin-app/src/views/coupons/CouponDetailView.vue:58-69; vielimousine-child/admin-app/src/views/coupons/CouponBulkView.vue:72-87
- Problem: Both `CouponDetailView.vue` and `CouponBulkView.vue` serialize `DatePicker` selections using `v.toISOString().slice(0, 19).replace('T', ' ')` (which converts the local `Date` to UTC and strips the `'Z'` timezone marker) and parse it back in the getter via `new Date(str)` (which interprets a timezone-less `'YYYY-MM-DD HH:mm:ss'` string as local time). In Vietnam (`UTC+7`), selecting `2026-11-25 00:00` immediately writes `'2026-11-24 17:00:00'` into `valid_from`/`valid_to`, causing the `DatePicker` display to jump backwards by 7 hours immediately and causing the backend (which compares against WordPress local `current_time('mysql')`) to activate and expire coupons 7 hours early.
- Failure scenario: Admin selects `valid_from = 2026-12-01 00:00` and `valid_to = 2026-12-31 23:59` (UTC+7); the form immediately shifts them to `2026-11-30 17:00:00` and `2026-12-31 16:59:00`, so the coupon expires at 16:59 on New Year's Eve instead of 23:59.
- Suggested fix: Format local date-time components (`getFullYear()`, `getMonth() + 1`, `getDate()`, `getHours()`, `getMinutes()`, `getSeconds()`) instead of `toISOString()`.

### ADM2-20. Single coupon creation (`CouponDetailView`) disables the "Phạm vi" tab, skips validation, and fails to reload after `router.replace`
- Severity: medium
- Category: logic
- Location: vielimousine-child/admin-app/src/views/coupons/CouponDetailView.vue:71-75,104-127,147
- Problem: On `/coupons/new` (`isNew === true`), `<Tab value="scope" :disabled="isNew">Phạm vi</Tab>` is disabled, preventing the admin from restricting `hotel_ids`, `room_ids`, or `booking_types` until after the coupon is created and already active (`is_active: true`) site-wide. Furthermore, `save()` lacks client-side validation for `percentage > 100`, `value === null` (cleared `InputNumber`), or `valid_to < valid_from`; changing `hotel_ids` does not prune incompatible `room_ids`; and after creation, `router.replace('/coupons/' + resp.data.id)` reuses the same `CouponDetailView` component instance without a `watch(() => route.params.id, load)`, leaving `coupon.value.id` undefined and the breadcrumb stuck on `"Tạo mới"`.
- Failure scenario: Admin creates a hotel-specific 20% coupon at `/coupons/new`; because "Phạm vi" is disabled, the coupon is saved as active for all hotels first, and after `router.replace('/coupons/42')` the view does not reload the newly created record.
- Suggested fix: Enable the "Phạm vi" tab during creation (`:disabled="false"`), watch `() => route.params.id` to reload, prune `room_ids` when `hotel_ids` changes, and apply the same validation rules as `validateBulkForm`.

### ADM2-21. `CouponBulkView` allows `null` quantity / discount value when `InputNumber` fields are cleared
- Severity: low
- Category: validation
- Location: vielimousine-child/admin-app/src/views/coupons/CouponBulkView.vue:107-114,195,235,319; vielimousine-child/admin-app/src/views/coupons/couponBulkForm.ts:29-51
- Problem: When a user clears the `InputNumber` for `quantity`, `randomLength`, or `template.value`, PrimeVue sets the bound ref to `null`. `validateBulkForm` does not receive `quantity`, treats `null` `value` as `Number(null ?? 0) === 0`, and returns `null` (valid), leaving the submit button enabled with label `"Sinh null mã"` and allowing generation of 0-value coupons or sending `quantity: null` to `/coupons/bulk-generate`.
- Failure scenario: Admin clears the discount value input or quantity input before typing a new number and presses Enter; the button reads `"Sinh null mã"` or submits `value: null` to the server.
- Suggested fix: Pass `quantity` into `validateBulkForm` and reject `quantity == null || quantity < 1 || quantity > MAX_QUANTITY`, `randomLength == null`, and `value == null || value <= 0`.

### ADM2-22. Settings email template editor (`EmailTemplateEditor`) sends test emails using saved server state instead of current draft and breaks in dark mode
- Severity: medium
- Category: ux
- Location: vielimousine-child/admin-app/src/views/settings/EmailTemplateEditor.vue:29-39,75; vielimousine-child/admin-app/src/views/settings/SettingsView.vue:293-295
- Problem: In `EmailTemplateEditor.vue`, clicking "Gửi thử" calls `settingsApi.testEmail(props.templateKey, testTo.value)` without saving or sending the edited `modelValue.subject` and `modelValue.body`. An admin who edits a template and clicks "Gửi thử" before clicking "Lưu cài đặt email" at the bottom of the page receives a test email rendered from the old saved template in the database. In addition, `.tpl-editor` (`line 75`) hardcodes `background: #fff`, rendering white dark-mode text invisible against a white background, and `<Chips v-model="emailConfig.admin_recipients">` (`SettingsView.vue:294`) lacks `add-on-blur` and email validation, silently dropping any typed recipient if the user does not press Enter before clicking Save.
- Failure scenario: Admin edits the "Khách: Đã xác nhận" email body, enters their address, and clicks "Gửi thử"; the received email does not contain any of their edits, and in dark mode the entire template editor card has white text on a `#fff` background.
- Suggested fix: Replace `background: #fff` with `background: var(--app-card-bg)` in `EmailTemplateEditor.vue:75`, warn or auto-save before `sendTest()`, and add `:add-on-blur="true"` plus email format validation on `emailConfig.admin_recipients`, `from_email`, and `reply_to`.

### ADM2-23. `SetupView` fires N+1 `GET /users/:id` requests on load and skips HTML entity decoding on order source labels
- Severity: low
- Category: perf
- Location: vielimousine-child/admin-app/src/views/setup/SetupView.vue:49-77,177-188
- Problem: `loadStaff()` calls `usersApi.list()` and then fires a separate `usersApi.show(u.id)` HTTP request for every staff member to fetch `user_login` and `created`. Additionally, `loadSources()` (`line 181`) copies `resp.data.sources` without calling `decodeEntities(s.label)` (unlike `lookup.store.ts:108`), so HTML entities such as `&amp;` appear encoded in the input fields and get double-encoded on save.
- Failure scenario: With 25 staff accounts, opening `/setup` triggers 26 concurrent REST requests on mount.
- Suggested fix: Include `user_login` and `created` in the `GET /users` list response and decode `s.label` with `decodeEntities` in `loadSources()`.

### ADM2-24. `BackupView` restore does not refresh lookup/table state, lacks file size validation, and shows partial SQL restore errors only in a transient toast
- Severity: medium
- Category: ux
- Location: vielimousine-child/admin-app/src/views/backup/BackupView.vue:69-96,106-115
- Problem: In `BackupView.vue`, `onFile()` reads the entire selected file into memory (`restoreSql.value`) and sends it as a JSON string (`{ sql, confirm }`) without checking file size or handling `FileReader.onerror`. When `doRestore()` finishes overwriting `vie_*` tables, it neither refreshes the table row counts (`backupApi.tables()`) nor invalidates `useLookupStore().refresh()` / `loadOrderSources(true)`, leaving stale hotels, rooms, surcharges, and order sources cached in the SPA. Moreover, if `resp.data.errors` is non-empty, the SQL errors are passed as the `summary` of a 6-second auto-closing toast (`line 86`) instead of being displayed in a persistent inline message.
- Failure scenario: Admin restores a `.sql` backup containing updated hotels/rooms and 2 failed statements; the error summary disappears after 6 seconds, the table row counts on `/backup` stay outdated, and navigating to `/pricing` or `/orders` still shows pre-restore hotels/rooms from `lookupStore`.
- Suggested fix: Call `await Promise.all([backupApi.tables(), lookup.refresh(), loadOrderSources(true)])` after restore, render `resp.data.errors` in a persistent `<Message severity="error">` block, and add a "Chọn tất cả" header checkbox to the backup table.

### ADM2-25. `ActivityLogView` displays raw numeric `actor_user_id` instead of user display names and lacks entity links for non-order entities
- Severity: low
- Category: ux
- Location: vielimousine-child/admin-app/src/views/activity/ActivityLogView.vue:27,77-84,104
- Problem: `ActivityLogView` renders raw numeric `actor_user_id` in the "User" column and detail dialog instead of resolving user names via `useLookupStore().displayUser(data.actor_user_id)`, and its filter bar asks for a raw text `"User ID thực hiện"` instead of a user dropdown. In addition, only `entity_type === 'order'` links to its detail page while `customer`, `coupon`, `hotel`, and `room` IDs are plain text.
- Failure scenario: Admin auditing changes in `/activity-log` sees `User: 7` and `User: 12` with no indication of which staff member performed the action unless they cross-reference IDs manually.
- Suggested fix: Call `lookup.ensureLoaded()` on mount, render `lookup.displayUser(data.actor_user_id)` in the table/dialog, use an `enum` filter with `lookup.users`, and link `customer`, `coupon`, `hotel`, and `room` entity IDs to their detail routes.

## Summary

| Severity | Count |
| --- | --- |
| High | 4 |
| Medium | 15 |
| Low | 6 |
| **Total** | **25** |






