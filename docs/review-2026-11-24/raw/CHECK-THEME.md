# CHECK-THEME

| ID | verdict | note |
|---|---|---|
| PUBB-4 | FIXED (owned part); belt-and-braces PENDING | Inline 800ms timer removed from success.php. Legacy box stays `display:none` until `window.load` (vie-public.js `mountSuccessFallback`), then shows + `initSuccess` only if the Vue mount is empty/noscript-only, else hides the box. ES module graphs run before `load`, so Vue mounts first. If Vue fails, the legacy box still appears. Handoff for public-app/src/entries/success.ts: after `app.mount(el)`, do `document.querySelector('[data-vie-success]')?.setAttribute('hidden','')`. This is needed only if Vue mounts after `load`. |
| PUBB-1 | FIXED | esc_html/esc_url/wp_kses_post/esc_attr applied. `rel="noopener noreferrer"` added, javascript: URLs dropped, stub fallbacks keep the unit test passing. Valid URLs and text are unchanged. |
| PUBB-5 | FIXED | Polling continues on null; refresh button restored in `finally`; warn copy after maxPolls. |
| PUBB-6 | FIXED (legacy JS) | Email sentence omitted when there is no email; partial banner added. Backend masked email is out of scope. |
| PUBB-9 | FIXED | `couponDiscount` is in state and applied to the summary/widget totals; cleared on input change. |
| PUBB-10 | FIXED | `wp_date`, min dates, adults prefill, room_id empty, hotel_id resolved via HotelRepository::findByPostId (exists). |
| PUBB-11 | FIXED | `</div>` added at the correct nesting level (container); `$autoplay` and `$swiper_data` initialised. |
| PUBB-12 | FIXED | `asModule()` regex only rewrites the `<script ... src=` open tag. The inline before/after scripts are not matched (no `src`), and the WP-generated id attribute is kept. `substr($openTag,7)` correctly strips `<script`. Modules still load as `type="module"`. Gating works (see N1). |
| PUBB-13 | FIXED | escapeHtml at the two JS sites; kses on hotel_combo; JSON_HEX_TAG (JSON.parse in hotel.ts decodes `<` fine). |
| PUBB-14 | FIXED | h1, thumbnail nav, document_title_parts filter. |
| PUBB-15 | PARTIAL | See N2 (aria-expanded never toggled). The copy button, labels and aria-live are done. |

Special checks: `data-hotel-id/slug/name/breakfast-type` attributes in single-hotel.php are untouched; they match what entries/hotel.ts reads. page-route-limo valid output is identical for plain-text and URL fields (N3 notes the exception). success.php legacy fallback is verified by reading the code, not in a browser.

## New issues
- N1 (low) PublicAssets.php:51-55. The legacy css/js (and the Vue entry, which sits below the same early return) now load only on is_singular('hotel') or when post_content contains a mount attribute or one of the shortcodes. A shortcode rendered from a widget, ACF field, builder block or template (not post_content) loses vie-public.js/css/VieRest. No such use exists in the repo (grep). Confirm production pages: /dat-phong and /dat-phong-thanh-cong use the shortcodes in content.
- N2 (low) page-route-limo.php FAQ: `<button aria-expanded="false">` is never updated by the parent-theme toggle JS (not in this repo), so screen readers always hear "collapsed". Fix: in the theme toggle handler, set `aria-expanded` to match the open state. Inline style on the button is a hack, so move it to CSS.
- N3 (low) page-route-limo.php: titles (title_faq/exp/tips/posts, item titles, FAQ question) are now esc_html. If editors put inline HTML (`<br>`, `<span>`) in these ACF text fields, it now shows as literal text. Use `wp_kses_post` for those fields if it was used.
- N4 (info) A late Vue mount after `window.load` (before success.ts handoff) would leave the legacy box visible. This is the remaining PUBB-4 risk.

## Edits made by checker
None.

## Command tails
- php -l on src/Frontend/*, templates/frontend/*, single-hotel.php, page-route-limo.php: no errors. `node --check vie-public.js`: OK.
- Unit suite: all pass (booking-quote-payment 23 passed, now ahead of the report's 18, from another worker) except payment-email-test.php, which hits a fatal at line 664. It is outside this package (Email/* is being edited by another worker).
