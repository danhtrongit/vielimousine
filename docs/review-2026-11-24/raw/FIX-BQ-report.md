# FIX-BQ Report

## Status per Finding

- **BQ-2 (Low)**: **FIXED**
  - `vielimousine-child/inc/src/Service/BookingQuote/BookingQuoteService.php` (`createDraft`): sets `'payment_review' => 0` instead of boolean `false`.
  - `vielimousine-child/inc/src/Repository/BookingQuoteRepository.php` (`create`, `normalizeInsertFields`, `formatsForInsert`): normalizes `'bool'` cast fields to `0`/`1` and `'int'` cast fields to `int` before `$wpdb->insert()`, and passes an explicit `%d`/`%s` `$formats` array matching column order.
- **BQ-3 (Medium)**: **FIXED**
  - `vielimousine-child/inc/src/Service/BookingQuote/BookingQuotePolicy.php` (`effectiveStatus`): treats `!empty($quote['payment_review'])` like `paid_amount > 0` so published quotes with unresolved payment review remain `'published'` instead of turning `'expired'` after `valid_until`.
  - `vielimousine-child/inc/src/Repository/BookingQuoteRepository.php` (`filterConfig`, `all`): updated `expired` (`paid_amount = 0 AND payment_review = 0`) and `published` (`paid_amount > 0 OR payment_review = 1 OR ...`) SQL clauses, and added validated `payment_review` (boolean -> `%d`) and `customer_id` (positive int -> `%d`) filters exposed through `BookingQuoteController::index`.
- **BQ-4 (High)**: **PARTIAL** (owned BookingQuote payload + controller contract **FIXED**; `OrderService` / `PaymentLedger` / `admin-app` wizard parts handed off per ownership contract)
  - `vielimousine-child/inc/src/Service/BookingQuote/BookingQuoteService.php` (`orderDraftPayload`): passes `booking_quote_id`, `manual_discount` (`quote_discount`), `quote_paid_amount`, `quote_remaining_amount`, `quote_payment_status`, and `quote_receipts` (loaded via `BookingQuotePaymentRepository::acceptedReceipts`) on the draft payload and `draft_payload.wizard`, and appends formatted collected amount (`Đã thu trên báo giá: <VND>`) to `customer_note` / `wizard.customerNote`.
  - `vielimousine-child/inc/src/Http/Controllers/BookingQuoteController.php` (`orderDraft`): catches `Vie\Service\Order\OrderException` (such as HTTP 409 duplicate non-cancelled draft/order for `booking_quote_id`) and returns a structured 409 JSON `ResponseEnvelope::error` instead of 500.
- **BQ-5 (Medium)**: **FIXED** (owned BookingQuote side; `OrderDraftService::save` optional 3rd param supported automatically via reflection)
  - `vielimousine-child/inc/src/Service/BookingQuote/BookingQuoteService.php` (`orderDraftPayload`): rejects `draft`, `expired`, and `revoked` quotes with Vietnamese HTTP 409 (`invalid_quote_state`) errors; includes `customer_id`, `sales_user_id`, and `items` for **all** quote items; aggregates `adults`, `children`, `child_ages`, `min(checkin)`, `max(checkout)`, and `nights` across all quote items.
  - `vielimousine-child/inc/src/Http/Controllers/BookingQuoteController.php` (`orderDraft`): preserves the quote owner's `sales_user_id` when saving via `OrderDraftService::save()` (compatible with both 2-arg `save($payload, $ownerId)` and 3-arg `save($payload, $actorId, $ownerId)` signatures).
- **BQ-6 (Medium)**: **PARTIAL** (backend service, repository, policy, and REST endpoint **FIXED**; `admin-app` button handed off)
  - `vielimousine-child/inc/src/Service/BookingQuote/BookingQuotePolicy.php` (`paymentStatus`): checks `$total > 0 && $paid >= $total` before `payment_review`, ensuring an extra receipt on an already paid quote never downgrades `payment_status` from `'paid'` to `'review_required'`.
  - `vielimousine-child/inc/src/Repository/BookingQuotePaymentRepository.php` (`lockReceiptForQuote`, `resolveReceiptChecked`, `resolveIntentFromReviewChecked`, `hasUnresolvedReviews`, `acceptedReceipts`): added checked row-locked receipt/intent reconciliation primitives.
  - `vielimousine-child/inc/src/Service/BookingQuote/BookingQuotePaymentService.php` (`resolveReview`): reconciles a review receipt (`accept` or `dismiss`) inside a DB transaction under the quote lock, enforces `vie_create_booking_quotes` + quote ownership (`canUserAccess`), recomputes `paid_amount` via `sumPaid()`, clears `payment_review` when no `'review'` receipts remain, and logs to `ActivityLogRepository`.
  - `vielimousine-child/inc/src/Http/Controllers/BookingQuoteController.php` (`registerRoutes`, `resolvePaymentReview`) & `vielimousine-child/inc/src/Schema/BookingQuoteSchema.php`: exposes `POST /vie/v1/booking-quotes/{id}/payment-review/resolve` guarded by `AuthMiddleware::requireCap('vie_create_booking_quotes')` and returns the refreshed `BookingQuoteDetail` + `payments`.
- **BQ-7 (Low)**: **FIXED** (backend half)
  - `vielimousine-child/inc/src/Service/BookingQuote/BookingQuoteService.php` (`publicView`, `adminView`, `normalizeBrand`, `safeItems`, `safeLines`): falls back `brand` to `brandSnapshot()` with guaranteed string keys when `brand` is null/empty on published quotes (preserving `null` on drafts), and normalizes `items`/`lines`/`child_ages` as clean 0-indexed lists.
- **BQ-8 (Low)**: **PARTIAL** (backend fields **FIXED**; `public-app` copy tweak handed off)
  - `vielimousine-child/inc/src/Service/BookingQuote/BookingQuoteService.php` (`reprice`, `safeItems`): exposes `billable_seats` and `free_child_seats` alongside `ticket_count` (`seatCount`) on quote items in both admin and public views.
- **BQ-9 (Low)**: **FIXED**
  - `vielimousine-child/inc/src/Http/Controllers/BookingQuoteController.php` (`orderDraft`): wraps response in `CostVisibility::stripOrder($draft)`.
  - `vielimousine-child/inc/src/Service/BookingQuote/BookingQuoteService.php` (`safeItems`, `stripCostFieldsRecursive`): strips only `CostVisibility::FIELDS` (`cost_total`, `profit_total`) recursively from `pricing_snapshot` for users without `vie_manage_pricing` instead of unsetting the entire snapshot.
- **BQ-10 (Medium)**: **FIXED**
  - `vielimousine-child/inc/src/Service/BookingQuote/BookingQuoteService.php` (`revoke`): under the quote lock, rejects revoking quotes with `paid_amount > 0` or `payment_review` active with HTTP 409 `quote_has_payments`, and cancels pending payment intents via `BookingQuotePaymentRepository::cancelPendingForQuote()` when revoking an unpaid quote.
  - `vielimousine-child/inc/src/Repository/BookingQuotePaymentRepository.php` (`cancelPendingForQuote`): transitions `status = 'pending'` intents to `'cancelled'`.
- **BQ-11 (Low)**: **FIXED**
  - `vielimousine-child/inc/src/Service/BookingQuote/BookingQuoteService.php` (`updateDraft`, `duplicate`): in `updateDraft()`, re-applies `customerSnapshot()` only when `customer_id` changed in `$input`; in `duplicate()`, drops `customer_id` to `null` while keeping snapshot contact strings if the linked customer was deleted.
- **BQ-12 (Medium)**: **FIXED**
  - `vielimousine-child/inc/src/Service/BookingQuote/BookingQuoteService.php` (`createDraft`, `updateDraft`, `publish`, `duplicate`, `reprice`, `calculate`): added `$strict` flag (`false` for draft operations, `true` in `publish()`) so duplicating expired quotes with unpriceable past dates or discounts/fixed deposits succeeds with `requires_quote = true` and zeroed draft totals, while `publish()` strictly enforces `room_requires_quote` and discount/deposit bounds; resets `lines` to `[]` and zeroes totals when `items` is cleared to `[]`.
- **BQ-13 (Low)**: **FIXED**
  - `vielimousine-child/inc/src/Validation/Schemas/BookingQuoteValidation.php` (`assertPublishable`, `normalizeItems`, `normalizeImageUrl`, `nightsBetween`): requires a valid `customer_phone` at publish, enforces `nights <= 30` on room items, and rejects `/\`-prefixed relative `image_url` values while keeping stock checks out of draft/publish.
- **BQ-14 (Medium)**: **PARTIAL** (owned `BookingQuotePaymentService` **FIXED**; `SepayWebhook.php` dispatch fallback handed off to FIX-PAY)
  - `vielimousine-child/inc/src/Service/BookingQuote/BookingQuotePaymentService.php` (`extractInvoiceCode`, `matchVqCode`, `processWebhook`, `createIntent`, `logActivity`): extracts `VQ<30 hex>` case-insensitively with or without separators (` `, `-`, `_`, `.`) from `code`, `content`, or `description`; moved `findByInvoice()` inside `try/catch` with `$inTransaction` tracking so prefetch read errors return retryable `storage_error` without uncaught exceptions or spurious rollbacks; added duplicate-key retry in `createIntent()`; added `ActivityLogRepository` entries on accepted/review while preserving post-commit `HookRegistry::QUOTE_PAYMENT_RECEIVED` and `HookRegistry::PAYMENT_NEEDS_REVIEW` hooks.
- **BQ-15 (Low)**: **PARTIAL** (owned template **FIXED**; `Frontend/BookingQuotePage.php` handed off)
  - `vielimousine-child/inc/templates/frontend/booking-quote-page.php`: added `nonce="<?php echo esc_attr($cspNonce); ?>"` to the `<script type="module">` tag.

## Tests Added / Extended

- `vielimousine-child/inc/tests/unit/booking-quote-domain-test.php` (106 assertions): BQ-3 `effectiveStatus` with `payment_review=true` past deadline, BQ-6 `paymentStatus` preserving `'paid'` on extra receipt while flagging partial payments, BQ-7 null `brand` fallback in `publicView`, BQ-13 30-night cap, `/\` image rejection, and `customer_phone` required at publish.
- `vielimousine-child/inc/tests/unit/booking-quote-workflow-test.php` (42 assertions): BQ-2 `int 0` + `%d` format on `create()`, BQ-3 SQL `published`/`expired` classification + `payment_review`/`customer_id` filters, BQ-4/BQ-5 `orderDraftPayload` rejecting `draft`/`expired`/`revoked` and aggregating multi-item guests/dates/discounts/paid amounts/ownership, BQ-10 `revoke()` 409 `quote_has_payments` + pending intent cancellation, BQ-11 deleted-customer `duplicate()` and manual contact edit preservation in `updateDraft()`.
- `vielimousine-child/inc/tests/unit/booking-quote-pricing-test.php` (23 assertions): BQ-8 `ticket_count=3`, `billable_seats=2`, `free_child_seats=1` on free-child combo, BQ-9 recursive `cost_total`/`profit_total` stripping from `pricing_snapshot`, BQ-12 clearing `items` zeroes `lines`/totals and lenient `duplicate()` of expired quotes vs strict `publish()`.
- `vielimousine-child/inc/tests/unit/booking-quote-payment-test.php` (30 assertions): BQ-14 case-insensitive separated `VQ` extraction from `content` when `code=''`, `findByInvoice` exception handling inside `try`, `ActivityLogRepository` entries, BQ-6 `resolveReview` (`accept` & `dismiss`), ownership/capability 403 check, and extra receipt keeping `'paid'` status, while keeping all FEAT-PAYMAIL hook tests green.
- `vielimousine-child/inc/tests/unit/booking-quote-payment-storage-test.php` (19 assertions): SQLite integration coverage for `resolveReview` (`accept` & `dismiss`), content-extracted `VQ` webhook, and `cancelPendingForQuote`.
- `vielimousine-child/inc/tests/unit/booking-quote-integration-test.php` (42 assertions): BQ-6 `POST /booking-quotes/(?P<id>\d+)/payment-review/resolve` route registration & capability guard, BQ-4/BQ-5/BQ-9 `BookingQuoteController::orderDraft()` owner preservation, `CostVisibility` stripping, HTTP 409 mapping on duplicate `OrderException`, and BQ-15 module script CSP nonce.

## Verification Tails

### `php -l` on all 15 changed PHP files
```text
No syntax errors detected in vielimousine-child/inc/src/Service/BookingQuote/BookingQuotePolicy.php
No syntax errors detected in vielimousine-child/inc/src/Service/BookingQuote/BookingQuoteService.php
No syntax errors detected in vielimousine-child/inc/src/Service/BookingQuote/BookingQuotePaymentService.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/BookingQuoteController.php
No syntax errors detected in vielimousine-child/inc/src/Repository/BookingQuoteRepository.php
No syntax errors detected in vielimousine-child/inc/src/Repository/BookingQuotePaymentRepository.php
No syntax errors detected in vielimousine-child/inc/src/Schema/BookingQuoteSchema.php
No syntax errors detected in vielimousine-child/inc/src/Validation/Schemas/BookingQuoteValidation.php
No syntax errors detected in vielimousine-child/inc/templates/frontend/booking-quote-page.php
No syntax errors detected in vielimousine-child/inc/tests/unit/booking-quote-domain-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/booking-quote-integration-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/booking-quote-payment-storage-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/booking-quote-payment-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/booking-quote-pricing-test.php
No syntax errors detected in vielimousine-child/inc/tests/unit/booking-quote-workflow-test.php
```

### `cd vielimousine-child && for f in inc/tests/unit/*.php; do printf '%s: ' $(basename $f); php $f 2>&1 | tail -1; done`
```text
auth-rate-limit-and-sweep-test.php: --- Auth rate limit & SecuritySweep: 20 passed, 0 failed ---
auth-role-installer-test.php: --- Auth RoleInstaller: 10 passed, 0 failed ---
auth-session-revocation-test.php: --- Auth session & role restriction: 17 passed, 0 failed ---
backup-restore-and-repo-update-test.php: --- Backup, schema reset & repository update: 11 passed, 0 failed ---
booking-quote-domain-test.php: --- Booking quote domain: 106 passed, 0 failed ---
booking-quote-integration-test.php: --- Booking quote integration: 42 passed, 0 failed ---
booking-quote-payment-storage-test.php: --- Booking quote payment storage: 19 passed, 0 failed ---
booking-quote-payment-test.php: --- Booking quote payments: 30 passed, 0 failed ---
booking-quote-pricing-test.php: --- Booking quote pricing: 23 passed, 0 failed ---
booking-quote-workflow-test.php: --- Booking quote workflow: 42 passed, 0 failed ---
child-policy-test.php: --- ChildPolicy: 5 passed, 0 failed ---
coupon-bulk-test.php: --- Coupon bulk: 16 passed, 0 failed ---
hotel-fixes-test.php: --- Hotel & room fixes: 20 passed, 0 failed ---
invoice-numbering-and-vat-test.php: --- Invoice numbering & VAT: 23 passed, 0 failed ---
order-auth-and-public-test.php: --- Order auth & public controller: 25 passed, 0 failed ---
order-lifecycle-and-customer-test.php: --- Order lifecycle & customer: 23 passed, 0 failed ---
order-lookup-and-checkout-test.php: --- Order lookup & checkout: 20 passed, 0 failed ---
order-lookup-rate-limit-test.php: --- Order lookup rate limit: 14 passed, 0 failed ---
page-route-limo-missing-link-test.php: Page route tip link: 2 passed
payment-email-test.php: --- Payment email notifications: 19 passed, 0 failed ---
payment-ledger-test.php: --- Payment ledger & webhook fixes: 23 passed, 0 failed ---
pricing-fixes-test.php: --- Pricing fixes: 20 passed, 0 failed ---
report-scope-and-discount-test.php: --- Reports scope & discount: 10 passed, 0 failed ---
room-allocation-test.php: --- RoomAllocation: 8 passed, 0 failed ---
schema-manager-test.php: --- Schema manager: 18 passed, 0 failed ---
sepay-webhook-signature-test.php: SePay Webhook signature: 6 assertions, 0 failures
validator-test.php: --- Validator: 33 passed, 0 failed ---
```

## Blocked / Handoff

1. **BQ-14 (`vielimousine-child/inc/src/Service/Payment/SepayWebhook.php` — owned by FIX-PAY)**:
   - In `SepayWebhook::dispatch()` (L144-166) and `notifyNeedsReview()` (L298), when `$payload['code']` is empty or lacks a `VIE`/`VQ` prefix, call `\Vie\Service\BookingQuote\BookingQuotePaymentService::extractInvoiceCode($payload)` (now `public static`) so SePay events carrying `VQ<30hex>` only inside `content`/`description` route into `BookingQuotePaymentService::processWebhook()` instead of returning `unknown_code` (and similarly extract `/\b(VIE[A-Z0-9-]+)\b/i` for order transfers if desired).
2. **BQ-4 (`OrderService` / `PaymentLedger` / `OrderCreateView.vue` — owned by Order / Payment / Admin workers)**:
   - **Order ledger credit on quote-to-order confirmation**: `orderDraftPayload()` now supplies `booking_quote_id`, `manual_discount`, `quote_paid_amount`, and `draft_payload.quote_receipts` (`[{receipt_id, invoice, transaction_id, amount, paid_at}, ...]`). When `OrderService::create()` confirms an order with `booking_quote_id > 0`, to credit already-collected quote payments into `vie_payment_log` (`PaymentLedger`), note that `BookingQuotePaymentRepository::findTransactionUsage()` and `vie_payment_log` enforce unique `(gateway='sepay', transaction_id)`. Either record the transfer in `PaymentLedger` with `gateway: 'quote_transfer'` (or `transactionId: 'BQ-' . $receipt['transaction_id']`) keyed idempotently per `receipt_id` inside the order creation transaction, or call `PaymentLedger::record()` with a dedicated `quote` gateway value so SePay webhook replay checks on `gateway = 'sepay'` continue recognizing the original receipt in `vie_booking_quote_payment_receipt` without false cross-ledger `transaction_reused` conflicts.
   - **Admin wizard (`vielimousine-child/admin-app/src/views/orders/OrderCreateView.vue`)**: When loading a draft with `draft_payload.wizard.booking_quote_id`, pass `booking_quote_id` and `manual_discount` (`wizard.manual_discount`) in `ordersApi.create(body)` and display `manual_discount` / `quote_paid_amount` in Step 4 ("Xác nhận đơn").
   - **`OrderDraftService::save()` (`vielimousine-child/inc/src/Service/Order/OrderDraftService.php`)**: Optional 3rd parameter `?int $salesUserId = null` (so `created_by` stays the acting admin while `sales_user_id` stays the quote owner); `BookingQuoteController::orderDraft()` already detects 2-arg vs 3-arg `save()` via `ReflectionMethod` and preserves `sales_user_id` in both cases.
3. **BQ-6 (`admin-app` UI button & optional `RestRouter.php` consolidation)**:
   - **`vielimousine-child/admin-app/src/api/bookingQuotes.api.ts` & `views/booking-quotes/BookingQuoteDetailView.vue`**: Add `resolvePaymentReview: (id: number, body: { receipt_id: number; action: 'accept' | 'dismiss' }) => api.post<Envelope<BookingQuoteDetail>>(\`/booking-quotes/\${id}/payment-review/resolve\`, body).then((r) => r.data)` and render "Chấp nhận" (`accept`) / "Bỏ qua" (`dismiss`) buttons next to each `receipt.outcome === 'review'` row in `BookingQuoteDetailView.vue` (visible when `canMutate`), updating `quote.value = resp.data`. Also widen `BookingQuotePaymentReceipt['outcome']` in `types/bookingQuote.ts` to `'accepted' | 'review' | 'dismissed'` and `BookingQuotePayment['status']` to include `'cancelled' | 'dismissed'`.
   - **`vielimousine-child/inc/src/Http/RestRouter.php` (optional)**: `BookingQuoteSchema.php` already hooks `BookingQuoteController::registerRoutes` onto `rest_api_init` (idempotently), so `POST /vie/v1/booking-quotes/(?P<id>\d+)/payment-review/resolve` works immediately; optionally move/mirror the registration into `RestRouter::registerBookingQuotes()` for single-file route discovery.
4. **BQ-8 & BQ-15 (minor unowned frontend/theme files)**:
   - **`vielimousine-child/public-app/src/components/BookingQuoteApp.vue`**: Items now include `billable_seats` and `free_child_seats`; public UI can display `"N vé (M trẻ em miễn phí)"` when `free_child_seats > 0`.
   - **`vielimousine-child/inc/src/Frontend/BookingQuotePage.php`**: Normalize `$rawId = strtolower(trim((string) $rawId))` at L59-63 and optionally allow `https://*.vietqr.io` in CSP `img-src` at L94.
