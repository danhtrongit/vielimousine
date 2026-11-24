# Verified: PUBB (server-rendered public pages + public REST controllers)

Roles read from `inc/src/Service/Auth/RoleInstaller.php`: `vie_sales` and `vie_hotel_manager` have only `read` + `vie_*` caps. They have no `edit_posts`, `edit_pages` or `unfiltered_html`. Only WP administrators and editors (who have `unfiltered_html` on single-site) can edit page/option ACF fields and hotel posts.

### PUBB-1. Unescaped ACF fields in `templates/page-route-limo.php`
- Verdict: ADJUSTED  · Final severity: low
- Location: vielimousine-child/templates/page-route-limo.php:73-93, 114-118, 138-150, 166, 180-195, 212-266, 286
- Evidence: Output is unescaped as claimed (e.g. `echo '<a href="'. $val['link_reviews'] ...`, `<?php echo $val['answer']; ?>`). The source fields are ACF option fields (need `manage_options`) and per-page fields (need `edit_pages`). Only admins and editors have those, and editors can already put `<script>` in post content through `unfiltered_html`. `vie_sales` and `vie_hotel_manager` cannot write them. `get_field()` only applies wpautop to WYSIWYG fields and does no kses. Post titles of `sl_posts` go through core `title_save_pre` kses for users without `unfiltered_html`, and `get_permalink()` and the thumbnail are core-escaped. So there is no privilege escalation, only a hygiene and `javascript:` URL gap.
- Fix recipe: Run text fields through `esc_html()`, URLs through `esc_url()` (`href`, `src`), and the rich fields (`cmt`, `answer`, `content`) through `wp_kses_post()`. Add `rel="noopener noreferrer"` to `target="_blank"` links. Test: a field value of `"><script>` renders inert, and a `javascript:` URL is dropped.
- Fix area: theme-php

### PUBB-2. Lookup/checkout generate VietQR for cancelled/no_show/draft/refunded orders
- Verdict: DUPLICATE (of ORD-10, final severity medium there)  · Final severity: medium
- Location: Http/Controllers/OrderLookupController.php:88-97; Http/Controllers/PublicOrderController.php:119
- Evidence: Same root cause as ORD-10. Lookup builds `bank_transfer` for any status that has a remainder, and checkout blocks only `paid` and `cancelled`. PUBB adds two details to fold into the ORD-10 fix. `draft` orders should return 404 from lookup. Checkout should also reject `payment_status = refunded`.
- Fix area: backend-php

### PUBB-3. `publicView()` leaks `pricing_snapshot.cost_total` on POST /public/orders
- Verdict: ADJUSTED  · Final severity: low
- Location: Http/Controllers/PublicOrderController.php:157-180
- Evidence: `pricing_snapshot` is indeed not stripped. But `PriceCalculator.php:178,229` always builds `costTotal: 0`, and `OrderService.php:245-247` stores `cost_total => 0`. `partner_name` and `supplier_booking_code` are empty at creation. No real cost leaks today. It is only a latent exposure if costing is ever computed at create time.
- Fix recipe: In `publicView()`, `unset($item['pricing_snapshot'], $item['partner_name'], $item['supplier_booking_code'])`, or map items through an allowlist. Test: the 201 response has no `pricing_snapshot` key.
- Fix area: backend-php

### PUBB-4. Inline 800ms timer in `success.php` unhides legacy box while Vue loads late
- Verdict: CONFIRMED  · Final severity: medium
- Location: inc/templates/frontend/success.php:15-31; inc/assets/js/vie-public.js:935-941
- Evidence: Vue is a `type=module` script. If it executes after 800ms, the timer sees the `<noscript>`-only mount and sets `display:''` on `[data-vie-success]`. Vue then mounts, `vueNotMounted` is false, `initSuccess` is skipped, and nothing ever hides the box. The customer is left with a permanent "Đang tải thông tin đơn hàng..." block under the Vue UI on a payment page.
- Fix recipe: Remove the inline timer. Show the legacy block from `vie-public.js` only on `window.load`, and only if the Vue mount is still empty. As a belt-and-braces step, have `entries/success.ts` set `[data-vie-success]` to `hidden` after mount. Test: throttle the network to slow 3G and confirm only one UI renders.
- Fix area: public-app

### PUBB-5. Legacy thank-you polling stops on first error / refresh button stuck
- Verdict: ADJUSTED  · Final severity: low
- Location: inc/assets/js/vie-public.js:327-367, 418-424
- Evidence: The behavior is real (`!next` clears the interval, and the refresh button is left disabled). But `initSuccess` runs only as a fallback when the Vue bundle is missing (`vie-public.js:935-941`), and the Vue `SuccessApp` is the primary path.
- Fix recipe: Do not clear the timer on a null result. Re-enable `[data-vie-refresh]` in a `finally` block. After the polls run out, change the banner copy to "bấm Kiểm tra trạng thái".
- Fix area: public-app

### PUBB-6. Lookup omits `customer_email`; legacy copy says "gửi đến số điện thoại"; partial banner
- Verdict: ADJUSTED  · Final severity: low
- Location: OrderLookupController.php:99-122; vie-public.js:467
- Evidence: Lookup never returns `customer_email`. The Vue `SuccessApp.vue:290` guards with `v-if="order.customer_email"`, so only the legacy fallback shows the odd copy. Returning a full email would add PII, so return it masked or leave the sentence out.
- Fix recipe: In legacy JS, omit the email sentence when no email is returned. Optionally add `customer_email_masked` to lookup. Add a "đã ghi nhận {paid}" banner for `partial`.
- Fix area: public-app

### PUBB-7. Lookup exposes `partner_name`/`supplier_booking_code`/`source`; weak failed-attempt limiting
- Verdict: ADJUSTED  · Final severity: low
- Location: OrderLookupController.php:23-25, 81-82, 103
- Evidence: The supplier fields are exposed, and neither the Vue app nor the legacy JS uses them. On brute force, order codes are `VIE{ymd}{seq4}{hex4}` (`OrderCodeGenerator.php`), so about 65k candidates per sequence number per day. The phone must also match. The limit is 10 requests per 15s per IP. Guessing code and phone together is infeasible from one IP, so this is not medium.
- Fix recipe: Drop `partner_name`, `supplier_booking_code` and `source` from `publicItems` and the response. Add a failure-only limiter, e.g. `RateLimiter::check('order_lookup_fail', 8, 900)` incremented only on 404, keyed on IP and on a hash of the normalized code. Test: a 9th wrong lookup returns 429.
- Fix area: backend-php

### PUBB-8. `PublicOrderController::create()` custom rate limiter uses raw REMOTE_ADDR
- Verdict: CONFIRMED  · Final severity: medium
- Location: Http/Controllers/PublicOrderController.php:26-35, 143-152
- Evidence: It uses `$_SERVER['REMOTE_ADDR']` and a raw transient. Every other public endpoint uses `RateLimiter::check()`, which goes through `ClientIp::clientIp()` and honours trusted proxies. The same raw IP is also stored on the order via `OrderRequest::fromArray($clean,..., $ip)`. Behind Cloudflare or any proxy, all visitors share one 5-per-5-minute bucket. `set_transient` also restarts the TTL on every hit, and the read-modify-write is not atomic. How much it matters depends on the deployment.
- Fix recipe: Use `RateLimiter::check('public_order_create', 5, 300)` and `ClientIp::clientIp()` for the stored IP. Delete `rateLimitExceeded()`. Test: with `X-Forwarded-For` and a trusted proxy configured, two different client IPs get separate buckets.
- Fix area: backend-php

### PUBB-9. Legacy checkout: coupon discount not reflected in total; stale badge
- Verdict: ADJUSTED  · Final severity: low
- Location: vie-public.js:191-238, 771-816
- Evidence: Confirmed. `applyCoupon` stores `appliedCoupon` but `renderSummary` uses only `quote.discount` from `/quote`. The server applies the coupon at order creation (`body.coupon_code`), so the customer is charged less, not more. The impact is a display mismatch, and only in the legacy shortcode flow.
- Fix recipe: Keep `couponDiscount` in state and show it in the summary. Clear `appliedCoupon` in `refreshQuote()`, or re-validate it there.
- Fix area: public-app

### PUBB-10. Legacy search/rooms/checkout shortcode UX issues
- Verdict: ADJUSTED  · Final severity: low
- Location: search-form.php:7-9; checkout.php:7-9, 43; room-card.php:10; vie-public.js:475-508
- Evidence: All are real. PHP `date()` runs in UTC under WordPress, `adults` is dropped, and the room id is a raw numeric input. These shortcodes are legacy and secondary to the Vue hotel page, and none of the issues cause data loss.
- Fix recipe: Use `wp_date()`, set `min=today`, prefill `adults` from `$_GET`, pass `adults` in `initRooms`, and resolve `hotel_id` from the current post via `HotelRepository`.
- Fix area: theme-php

### PUBB-11. Unclosed `<div>` and undefined `$autoplay` in `page-route-limo.php`
- Verdict: ADJUSTED  · Final severity: low
- Location: templates/page-route-limo.php:283-346, 297
- Evidence: `<div class="container">` is indeed never closed, but the HTML parser closes it implicitly at `</section>`, so the layout is not broken. `$autoplay` is undefined, which gives a PHP warning at line 297. `$swiper_data` can also be undefined if JSON encoding throws.
- Fix recipe: Add the missing `</div>`. Set `$autoplay = get_field('autoplay'); $swiper_data = '';` before use.
- Fix area: theme-php

### PUBB-12. `asModule()` drops inline script; assets enqueued site-wide
- Verdict: ADJUSTED  · Final severity: low
- Location: inc/src/Frontend/PublicAssets.php:42-70, 129-150
- Evidence: Both points are true. `asModule()` replaces the whole tag, so the `wp_add_inline_script(...'before')` output is lost. It is latent today, because `vie-public`'s `wp_localize_script` already defines `VieRest`. `frontend.css` and `vie-public.js` load on every front-end page. The nonce is for anonymous visitors, which is not sensitive.
- Fix recipe: In `asModule()`, only rewrite the main script tag and keep `$before_handle` and `$after_handle`. Enqueue legacy assets only when a booking shortcode or hotel template is present, using `pageHasMount()`.
- Fix area: theme-php

### PUBB-13. Raw error text in `innerHTML`; `hotel_combo` unescaped; "entity-encoded hotel name"
- Verdict: ADJUSTED  · Final severity: low
- Location: vie-public.js:159, 336; single-hotel.php:198, 214, 217-219
- Evidence: Error messages are server-authored, so this is hygiene only. `hotel_combo` is an ACF field editable only by administrators and editors (same analysis as PUBB-1). The JSON-in-`<script>` claim is wrong: `wp_json_encode` escapes `/` by default, so `</script>` becomes `<\/script>`. The `data-hotel-name` claim is also wrong: `esc_attr` keeps the `&#038;` entities and the browser decodes them in attribute values, so `dataset` receives the correct characters.
- Fix recipe: Use `escapeHtml()` or `textContent` at the two JS sites, and `wp_kses_post()` on `hotel_combo`. Optionally add `JSON_HEX_TAG`.
- Fix area: public-app

### PUBB-14. SEO/heading defects (`single-hotel.php` no h1, success `<title>`, duplicate large images)
- Verdict: ADJUSTED  · Final severity: low
- Location: single-hotel.php:112, 175-183; ShortcodeRegistry.php:14, 22-33
- Evidence: The title is a `<p>` (line 112), so there is no `<h1>`. The `<title>` of the success page is not filtered because only `the_title` is hooked. The "downloaded twice" claim is overstated: both galleries use the same URLs and the browser cache dedupes them.
- Fix recipe: Change the `<p>` to `<h1>`, filter `document_title_parts` or `pre_get_document_title` for the success page, and use `thumbnail` size for the nav.
- Fix area: theme-php

### PUBB-15. Accessibility / touch targets
- Verdict: ADJUSTED  · Final severity: low
- Location: frontend.css:135; checkout.php:77-83; vie-public.js:414-420; page-route-limo.php:142-153
- Evidence: Plausible and low-risk. The four items are the copy-button size, missing labels and `aria-live`, and the FAQ non-button headers.
- Fix recipe: Set `.vh-copy-btn` to `min-height:36px`. Add `aria-label` and `role=alert` / `aria-live`. Use a `<button aria-expanded>` for FAQ headers.
- Fix area: theme-php

### PUBB-16. BookingQuotePage non-autoloaded option, Vue on 404, AdminAppLoader rewrite flush
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Fix area: backend-php

### PUBB-17. PublicRoomPriceController over-fetch; QuoteInquiryController leaks exception message
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Fix area: backend-php

| ID | final severity | verdict | fix area |
|---|---|---|---|
| PUBB-1 | low | ADJUSTED | theme-php |
| PUBB-2 | medium | DUPLICATE (ORD-10) | backend-php |
| PUBB-3 | low | ADJUSTED | backend-php |
| PUBB-4 | medium | CONFIRMED | public-app |
| PUBB-5 | low | ADJUSTED | public-app |
| PUBB-6 | low | ADJUSTED | public-app |
| PUBB-7 | low | ADJUSTED | backend-php |
| PUBB-8 | medium | CONFIRMED | backend-php |
| PUBB-9 | low | ADJUSTED | public-app |
| PUBB-10 | low | ADJUSTED | theme-php |
| PUBB-11 | low | ADJUSTED | theme-php |
| PUBB-12 | low | ADJUSTED | theme-php |
| PUBB-13 | low | ADJUSTED | public-app |
| PUBB-14 | low | ADJUSTED | theme-php |
| PUBB-15 | low | ADJUSTED | theme-php |
| PUBB-16 | low | UNVERIFIED-LOW | backend-php |
| PUBB-17 | low | UNVERIFIED-LOW | backend-php |
