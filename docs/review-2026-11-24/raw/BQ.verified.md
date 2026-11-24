# BQ verified (REV-BQ). Paths relative to vielimousine-child/inc/src unless noted.

### BQ-1. Backticked `lines`/`items` break dbDelta upgrades
- Verdict: REJECTED  · Final severity: n/a
- Location: Schema/BookingQuoteSchema.php:37-38
- Evidence: WordPress core dbDelta extracts the column name with `preg_match('|^([^ ]*)|', trim($cfield))` then `trim($fvals[1], '`')` before lowercasing and comparing to DESCRIBE, so backticked names match existing columns (many core/plugin tables use backticked reserved-ish names). SchemaManager::install (Schema/SchemaManager.php:36-100) does run dbDelta on version mismatch, but no failure arises from the backticks. `lines` is also a plain MySQL non-reserved word, so backticks are harmless; the claimed "Duplicate column name" is not produced. (WP core is not in the repo; judged from core dbDelta source behaviour.) Existing tests (inc/tests/unit/schema-manager-test.php, booking-quote-payment-storage-test.php) do not cover this path, but nothing indicates breakage.
- Fix recipe: none. Optional: add a schema-manager test that runs install twice on SQLite/MySQL if a real DB harness is ever available.
- Fix area: backend-php

### BQ-2. Unformatted boolean `payment_review` in create()
- Verdict: ADJUSTED  · Final severity: low
- Location: Repository/BookingQuoteRepository.php:240; Service/BookingQuote/BookingQuoteService.php:85
- Evidence: `$wpdb->insert($table, $insert)` has no $format, so `false` is bound as `%s` -> `''` (AbstractRepository::encodeJsonFields at Repository/AbstractRepository.php:311-319 only encodes json casts; no bool normalization). However wpdb::set_sql_mode() removes STRICT_TRANS_TABLES/STRICT_ALL_TABLES from the session by default, so on a stock WordPress connection `''` into TINYINT becomes 0 with a warning and the insert succeeds. It only fails if a mu-plugin/`incompatible_sql_modes` filter re-enables strict mode. The test fake wpdb (booking-quote-payment-storage-test.php:126) maps bool to PDO INT, so tests would never catch it.
- Fix recipe: In BookingQuoteService::createDraft use `'payment_review' => 0`; in BookingQuoteRepository::create (or AbstractRepository) cast cast-type `bool` fields to int 0/1 before insert. Test: repository create with `payment_review=false` asserts the stored value is int 0 using a wpdb stub that records the prepared values.
- Fix area: backend-php

### BQ-3. all() misclassifies expired quotes with pending payment review; no payment_review/customer_id filters
- Verdict: CONFIRMED  · Final severity: medium
- Location: Repository/BookingQuoteRepository.php:111-126; Service/BookingQuote/BookingQuotePolicy.php:15-20
- Evidence: effectiveStatus() only skips expiry when paid_amount > 0; a quote with `payment_review=1` and paid_amount 0 (e.g. quote_expired / amount_mismatch receipt in BookingQuotePaymentService.php:177-195) becomes `expired` after valid_until and vanishes from the `published` filter. Missing filters are a feature gap, not a defect.
- Fix recipe: Treat `payment_review=1` like paid in both effectiveStatus() and the SQL expired/published clauses in all() (keep as `published`). Add optional `payment_review` and `customer_id` filters to all()/list controller (idx_customer_id exists). Test: policy test with published, paid 0, review 1, past valid_until -> `published`; repository filter test.
- Fix area: backend-php

### BQ-4. Quote -> order draft drops manual discount and paid amount; no dedup
- Verdict: CONFIRMED  · Final severity: high
- Location: Service/BookingQuote/BookingQuoteService.php:199-269; Service/Order/OrderService.php:87-105,179
- Evidence: OrderService::create derives `discount` only from a coupon (couponCode is forced to ''), so the quote's manual discount is lost on confirmation; draft_payload carries only quote_id/code, nothing about paid_amount or receipts, and no order_id/quote link is stored or checked, so repeated clicks create multiple drafts.
- Fix recipe: (1) Add a `quote_discount` (manual) field to the wizard/draft_payload and have OrderService::create accept a validated manual discount sourced server-side from the quote (re-read via quote_id, never trust client). (2) On confirm, record accepted quote receipts as payments in the order ledger (or at minimum show paid_amount as credit) keyed by quote_id. (3) Add `order_id`/`converted_order_id` on vie_booking_quote (schema version bump + explicit ALTER in SchemaManager like migrateBookingQuoteCustomerId) and make orderDraft return 409 or the existing draft when already converted. Tests: discount 1,000,000 survives to order total; second call returns existing draft; paid 3,000,000 appears on the order.
- Fix area: backend-php

### BQ-5. orderDraftPayload drops customer_id, uses first item only, overwrites sales_user_id
- Verdict: ADJUSTED  · Final severity: medium
- Location: Service/BookingQuote/BookingQuoteService.php:199-247; Http/Controllers/BookingQuoteController.php:101-103; Service/Order/OrderDraftService.php:25
- Evidence: Real: preview columns adults/children/child_ages use `$first` only (233,245-247), and OrderDraftService::save forces sales_user_id=actor, so an admin converting Sale A's quote moves ownership. Mitigations: the wizard `items` array carries every room, and OrderService::create re-prices from wizard items and takes its own salesUserId, so only the draft preview/ownership is affected; customer is matched by phone, so missing customer_id is cosmetic. Status check allowing draft/expired is a UX question (expired is plausibly valid).
- Fix recipe: In orderDraftPayload aggregate adults/children/child_ages and min(checkin)/max(checkout) across all items; return `sales_user_id` from the quote and have the controller pass it to save() (add optional override to OrderDraftService::save, defaulting to actor). Optionally reject `draft` status (409) and add customer_id to draft_payload.wizard.customer. Test: 2-item quote by Sale A converted by admin -> draft has summed adults and sales_user_id=A.
- Fix area: backend-php

### BQ-6. No way to resolve payment_review; extra receipt downgrades paid status
- Verdict: ADJUSTED  · Final severity: medium
- Location: Service/BookingQuote/BookingQuotePaymentService.php:177-196; Service/BookingQuote/BookingQuotePolicy.php:25-35,64-67
- Evidence: grep shows `payment_review` is only ever set true (PaymentService:192) and preserved (209); no service/controller clears it. paymentStatus() checks review before paid>=total, so a fully paid quote flips to review_required on an extra transfer; canCheckout is blocked. No money is lost (receipts retained) but staff cannot reconcile without DB edits; severity lowered from high.
- Fix recipe: Add `BookingQuotePaymentService::resolveReview(quoteId, receiptId, action accept|dismiss, userId)` under the quote lock: accept recomputes paid via sumPaid, dismiss marks receipt `dismissed`; clear payment_review when no review receipts remain; log to ActivityLogRepository. Expose `POST /booking-quotes/{id}/payment-review/resolve` guarded by the same ownership/capability as quote write (vie_create_booking_quotes / view-all for admin). In paymentStatus() return `paid` when paid>=total even if review flag set. Tests: extra receipt on paid quote stays `paid`; resolve clears flag and re-enables checkout.
- Fix area: backend-php

### BQ-7. publicView returns brand null / unnormalized items, crashing public page
- Verdict: ADJUSTED  · Final severity: low
- Location: Service/BookingQuote/BookingQuoteService.php:146,275,281-318
- Evidence: getPublic only serves status `published` (275), and the only path to published is publish() which always writes `'brand' => $this->brandSnapshot()` (146). A published quote with null brand requires manual DB edits/import. safeItems/safeLines are array_map over lists so they stay lists. Defensive hardening only.
- Fix recipe: In publicView/adminView fall back `brand` to brandSnapshot() when not an array; in the SPA use optional chaining for brand fields.
- Fix area: backend-php

### BQ-8. ticket_count uses seatCount rather than billableSeats
- Verdict: ADJUSTED  · Final severity: low
- Location: Service/BookingQuote/BookingQuoteService.php:431,480-485; Service/Pricing/TicketCalculator.php:37-38
- Evidence: seatCount includes free under-age children, billableSeats excludes them, and ticket_subtotal uses billable. Recent commit 9751089 "show combo count in quotes" suggests showing seat count was intentional; the mismatch is a labelling/clarity issue, not a pricing error. Hardcoded quantity 1 lines is by design (per-package line).
- Fix recipe: Add `billable_seats` and `free_child_seats` to reprice() items and to the safeItems allowlist; public page shows "N vé (M trẻ em miễn phí)". Test: 2 adults + free child -> ticket_count 3, billable_seats 2.
- Fix area: backend-php

### BQ-9. pricing_snapshot stripped wholesale for vie_sales; orderDraft leaks cost/profit
- Verdict: ADJUSTED  · Final severity: low
- Location: Service/BookingQuote/BookingQuoteService.php:486-490; Http/Controllers/BookingQuoteController.php:101-104
- Evidence: Whole-snapshot removal is conservative and safe (it is a privacy-over-completeness choice). The orderDraft response is not wrapped in CostVisibility::stripOrder, but OrderDraftService::save/buildRow never writes cost_total/profit_total for drafts, so nothing sensitive is currently returned; still a hardening gap for the route (cap vie_create_orders, includes sales).
- Fix recipe: Wrap response in `CostVisibility::stripOrder($draft)`; optionally strip only CostVisibility::FIELDS recursively from pricing_snapshot instead of unsetting.
- Fix area: backend-php

### BQ-10. revoke() allows revoking paid quotes
- Verdict: CONFIRMED  · Final severity: medium
- Location: Service/BookingQuote/BookingQuoteService.php:160-176
- Evidence: Only status===published is checked (165); getPublic (275) 404s revoked quotes, orderDraftPayload blocks revoked (202), no un-revoke exists.
- Fix recipe: In revoke() under the lock, throw 409 `quote_has_payments` when paid_amount>0 or payment_review; also mark pending payment intents cancelled when revoking an unpaid quote. Test: revoke of deposit_paid quote -> 409.
- Fix area: backend-php

### BQ-11. updateDraft/duplicate always re-apply customerSnapshot
- Verdict: ADJUSTED  · Final severity: low
- Location: Service/BookingQuote/BookingQuoteService.php:115-118,179-190,328-348
- Evidence: Overwriting contact fields from the selected customer is the documented design (docblock 320-324); only drafts are edited. Real edge: duplicate()/updateDraft fail with 422 customer_not_found when the linked customer was deleted.
- Fix recipe: In duplicate(), if customer lookup fails, drop customer_id but keep snapshot strings; in updateDraft only re-snapshot when customer_id changed. Test: duplicate with deleted customer succeeds.
- Fix area: backend-php

### BQ-12. Draft ops enforce strict pricing; duplicate of expired quote can fail; stale lines when items cleared
- Verdict: CONFIRMED  · Final severity: medium
- Location: Service/BookingQuote/BookingQuoteService.php:81,118,179-190,393-398,408-413
- Evidence: duplicate() -> createDraft -> reprice() throws room_requires_quote (409-413) when old dates have no active price rows, blocking the documented "Nhân bản để sửa" flow for expired quotes. When items becomes [] reprice returns calculate($quote) using persisted lines (396-397), leaving stale totals.
- Fix recipe: In duplicate(), copy items with dates cleared/ items repriced leniently (catch room_requires_quote and keep items unpriced); add a `$strict` flag to reprice() true only in publish(); when `items` explicitly [] reset lines to []. Tests: duplicate expired quote succeeds; clearing items zeroes totals.
- Fix area: backend-php

### BQ-13. reprice ignores stock/is_active; validation misses 30-night cap, customer_phone at publish, URL checks
- Verdict: ADJUSTED  · Final severity: low
- Location: Service/BookingQuote/BookingQuoteService.php:407; Validation/Schemas/BookingQuoteValidation.php:183-190
- Evidence: Price-row is_active is enforced in PriceCalculator (Service/Pricing/PriceCalculator.php:104); skipping stock at quote time is a deliberate choice ($checkStock=false) and stock is rechecked at order creation. Genuine gaps: assertPublishable does not require customer_phone (lines 183-190) and no 30-night cap, so failures surface only at order conversion (recoverable).
- Fix recipe: Require valid customer_phone and nights<=30 in assertPublishable/normalizeItems; keep stock check out of draft/publish. Test: publish without phone -> 422.
- Fix area: backend-php

### BQ-14. processWebhook never extracts VQ code from content; findByInvoice outside try
- Verdict: CONFIRMED  · Final severity: medium
- Location: Service/BookingQuote/BookingQuotePaymentService.php:94-97,122; Service/Payment/SepayWebhook.php:115-131
- Evidence: Both dispatch and processWebhook rely solely on `$payload['code']`; if the SePay dashboard's single code-prefix is VIE (orders), VQ transfers arrive with empty code and are dropped as unknown_code. Depends on SePay config, but a content fallback is cheap. findByInvoice at 122 is indeed outside the try (a DB error would bubble to the controller). No ActivityLog writes for quote payments (orders log them).
- Fix recipe: In SepayWebhook::dispatch and processWebhook, when code is empty or lacks VIE/VQ prefix, extract `/\b(VQ[A-F0-9]{30})\b/i` (and existing VIE pattern) from `content`; move findByInvoice inside the try; add ActivityLogRepository entries on accepted/review. Test: payload code='' content='... VQ<30hex> ...' is accepted. Note FEAT-PAYMAIL may touch this file; rebase on its hooks.
- Fix area: backend-php

### BQ-15. BookingQuotePage uppercase id, CSP nonce, img-src (UNVERIFIED-LOW)
- Verdict: UNVERIFIED-LOW  · Final severity: low
- Location: Frontend/BookingQuotePage.php:59-64,92-96
- Evidence: copied unchanged (note: REST route regex in Http/RestRouter.php:392 is lowercase-only, contrary to the report's claim).
- Fix area: theme-php

| ID | final severity | verdict | fix area |
|---|---|---|---|
| BQ-1 | n/a | REJECTED | backend-php |
| BQ-2 | low | ADJUSTED | backend-php |
| BQ-3 | medium | CONFIRMED | backend-php |
| BQ-4 | high | CONFIRMED | backend-php |
| BQ-5 | medium | ADJUSTED | backend-php |
| BQ-6 | medium | ADJUSTED | backend-php |
| BQ-7 | low | ADJUSTED | backend-php |
| BQ-8 | low | ADJUSTED | backend-php |
| BQ-9 | low | ADJUSTED | backend-php |
| BQ-10 | medium | CONFIRMED | backend-php |
| BQ-11 | low | ADJUSTED | backend-php |
| BQ-12 | medium | CONFIRMED | backend-php |
| BQ-13 | low | ADJUSTED | backend-php |
| BQ-14 | medium | CONFIRMED | backend-php |
| BQ-15 | low | UNVERIFIED-LOW | theme-php |
