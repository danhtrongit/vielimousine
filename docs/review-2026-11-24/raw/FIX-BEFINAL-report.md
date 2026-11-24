# FIX-BEFINAL Report

## Status per Finding

- **BQ-14**: **FIXED**
  - `vielimousine-child/inc/src/Service/Payment/SepayWebhook.php::resolveCode`, `matchVieOrderCode`, `dispatch`, `notifyNeedsReview` (L19-L21, L143-L194, L347): When `$payload['code']` is empty or lacks a `VIE`/`VQ` prefix, calls `BookingQuotePaymentService::extractInvoiceCode($payload)` to extract a canonical `VQ<30hex>` invoice from `code`/`content`/`description` and routes to `BookingQuotePaymentService::processWebhook()`. When `$payload['code']` is empty and no `VQ` code is present, extracts `VIE...` order codes (requiring at least one digit so tokens like `VIELIMOUSINE`/`VIETQR` never false-match) from `content` (with `description` fallback). Uses `resolveCode()` in `notifyNeedsReview()` as well so `source` (`'quote'` vs `'order'`) and `code` are populated accurately on review notifications.
- **BQ-6 (route consolidation)**: **FIXED**
  - `vielimousine-child/inc/src/Http/RestRouter.php::registerBookingQuotes` (L386-L390): Registered `POST /vie/v1/booking-quotes/(?P<id>\d+)/payment-review/resolve` pointing to `[BookingQuoteController::class, 'resolvePaymentReview']` with the same `$write` (`AuthMiddleware::requireCap('vie_create_booking_quotes')`) permission callback alongside all existing booking-quote routes.
  - `vielimousine-child/inc/src/Schema/BookingQuoteSchema.php` (L62-L64): Removed the bottom-of-file `add_action('rest_api_init', ...)` side effect so routes are discovered solely via `RestRouter::register()` without double registration.
- **BQ-4 (order payment ledger credit)**: **FIXED**
  - `vielimousine-child/inc/src/Service/Order/OrderService.php::__construct`, `create`, `transition`, `resolveCreateOptions`, `creditQuotePaymentsInTx`, `normalizeDraftQuoteReceipts`, `findBookingQuoteSafe`, `loadAcceptedQuoteReceiptsSafe` (L39-L43, L71, L316-L341, L396-L459, L641-L650, L798-L1105): When an order linked to a booking quote (`booking_quote_id > 0`) is created or confirmed, credits accepted quote receipts (`BookingQuotePaymentRepository::acceptedReceipts($quoteId)` with safe fallback to `draft_payload.quote_receipts` / `quote_paid_amount`) into `vie_payment_log` via `PaymentLedger::recordInTx($req, true)` inside the transaction. Keyed idempotently per `receipt_id` via `(gateway = 'quote_transfer', transaction_id = 'quote_receipt:<id>')` (or `'quote_paid:<quote_id>'` when only aggregate paid amount exists) so `gateway = 'sepay'` webhook replay checks in `SepayWebhook` and `BookingQuotePaymentRepository::findTransactionUsage()` remain unaffected. Updates `paid_amount`, `payment_status`, and `paid_at`, appends a Vietnamese internal admin note to `vie_order.internal_note`, and suppresses `HookRegistry::PAYMENT_LOGGED` so customer `"paid"`/`"partial"` emails are never re-sent for internal transfers.
  - `vielimousine-child/inc/src/Service/Payment/PaymentLedger.php::fireHooksAfterCommit` (L214-L230): Added a defensive guard skipping `HookRegistry::PAYMENT_LOGGED` whenever `payment.gateway === 'quote_transfer'`.
- **ADM1-19 (backend)**: **FIXED**
  - `vielimousine-child/inc/src/Repository/OrderRepository.php::parseHotelIds`, `applyFilters`, `findOrderIdsByHotelIds`, `attachItemAggregates` (L6, L113-L253): Attached sorted distinct `hotel_ids` (`list<int>`) per order row via a single batched prepared query on `vie_order_item` (no N+1), and added validated `hotel_ids` filter support (CSV string or `int[]`, prepared `SELECT DISTINCT order_id FROM vie_order_item WHERE hotel_id IN (%d, ...)`, throwing `RepositoryException` on malformed inputs).
- **NEW-1 (backend)**: **FIXED**
  - `vielimousine-child/inc/src/Repository/PaymentLogRepository.php::availableSorts`, `filterConfig`, `parseDateBound`, `all`, `applyFilters`, `attachOrderContext` (L59-L80, L144-L246, L309-L368) & `vielimousine-child/inc/src/Http/Controllers/PaymentLogController.php::index` (L23-L72):
    - **Documented date filter parameter contract**:
      - `date_from` / `date_to`: kept unchanged on `created_at` for 100% backward compatibility with existing callers.
      - `paid_at_from` / `paid_at_to` (with `paid_from` / `paid_to` supported as aliases): filter by effective payment timestamp `COALESCE(NULLIF(paid_at, ''), created_at)` using prepared SQL (`YYYY-MM-DD` expands to `00:00:00`..`23:59:59`, `YYYY-MM-DD HH:MM:SS` matches exact timestamp; invalid dates rejected with `RepositoryException` / HTTP `422` in `PaymentLogController::index`).
      - Added `'paid_at'` to `availableSorts()`.
    - **Order context fields on payment rows**: `PaymentLogRepository::all()` attaches `sales_user_id` (`?int`), `source` (`?string`), and `order_created_at` (`?string`) from `vie_order` in one batched prepared query alongside `hotel_ids` (no N+1).
- **AUTH-14**: **FIXED**
  - Grepped and audited every `getMessage()` call across `vielimousine-child/inc/src/Http/Controllers/**` and `Service/Payment/PaymentLedger.php`:
    - `Http/Controllers/QuoteInquiryController.php::create` (L73-L84): Public endpoint now logs `[vie][cid:<uuid>]` via `error_log` and returns generic Vietnamese `500` message (`"Không thể ghi nhận yêu cầu báo giá lúc này, vui lòng thử lại."`) + `meta.correlation_id`.
    - `Http/Controllers/CouponBulkController.php::generate` (L38-L78): Sanitizes both `\Throwable` and infrastructure-wrapped `CouponBulkException` (`"Tạo mã hàng loạt thất bại: <sql>"`) with `error_log` + correlation ID (`409` on duplicate key, `500` otherwise), while preserving `422` Vietnamese domain code-exhaustion messages.
    - `Http/Controllers/PricingCellsController.php::save` (L32-L42), `RoomPriceBulkController.php::bulk` (L39-L49), `SurchargePriceBulkController.php::bulk` (L36-L46), `TicketPriceBulkController.php::bulk` (L36-L46), `SettingsController.php::runHotelSync` (L226-L236), `SurchargeController.php::destroy` (L95-L107): Replaced raw `$e->getMessage()` / uncaught rethrows with `error_log` (`[vie][cid:<uuid>]`) + generic Vietnamese `500` messages.
    - `Http/Controllers/MediaController.php::store`, `destroy`, `isSafeUploadMessage` (L49-L77, L109-L155): Preserved explicit Vietnamese validation/in-use messages (`422`/`409`) and hid raw WP/filesystem/SQL errors behind `error_log` + correlation ID.
    - `Http/Controllers/BackupController.php::export`, `restore` (L26-L39, L85-L116): Wrapped `export()` and sanitized non-allowlist `\RuntimeException`/`\Throwable` in `restore()` while keeping `422` Vietnamese table/statement allowlist errors.
    - `Http/Controllers/InvoiceController.php::data`, `pdf` (L101-L112, L165-L194), `BookingQuoteController.php::internalError` (L222-L233), `PublicBookingQuoteController.php::internalError` (L75-L86), `PaymentLogController.php::index`, `store` (L61-L72, L135-L162), `Http/RestRouter.php::crudWithCaps`, `guardRepositoryErrors` (L462-L505), and `Service/Payment/PaymentLedger.php::recordInTx` (L134-L136): Added correlation ID logging and prevented `PaymentLedger` from concatenating raw `$wpdb->last_error` into `PaymentException`.

## Tests Added

- `vielimousine-child/inc/tests/unit/fix-befinal-test.php` (37 assertions): Covers BQ-6 route consolidation & zero `rest_api_init` side effects in `BookingQuoteSchema`, BQ-14 `VQ` and `VIE` content/description extraction in `SepayWebhook::dispatch()` & `notifyNeedsReview()`, BQ-4 idempotent `quote_transfer` ledger credits on `OrderService::create()` and `OrderService::transition('confirmed')` + `PAYMENT_LOGGED` suppression + SePay replay isolation, ADM1-19 `OrderRepository` `hotel_ids` field & filter without N+1, NEW-1 `PaymentLogRepository` `paid_at_from`/`paid_at_to` (`paid_from`/`paid_to`) & order context enrichment (`sales_user_id`, `source`, `order_created_at`) + backward-compatible `date_from`/`date_to`, and AUTH-14 exception sanitization + correlation ID logging across controllers.

## Verification Tails

### `php -l` (22 changed/added PHP files)
```text
No syntax errors detected in vielimousine-child/inc/src/Service/Payment/SepayWebhook.php
No syntax errors detected in vielimousine-child/inc/src/Service/Payment/PaymentLedger.php
No syntax errors detected in vielimousine-child/inc/src/Http/RestRouter.php
No syntax errors detected in vielimousine-child/inc/src/Schema/BookingQuoteSchema.php
No syntax errors detected in vielimousine-child/inc/src/Service/Order/OrderService.php
No syntax errors detected in vielimousine-child/inc/src/Repository/OrderRepository.php
No syntax errors detected in vielimousine-child/inc/src/Repository/PaymentLogRepository.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/QuoteInquiryController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/CouponBulkController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/PricingCellsController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/RoomPriceBulkController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/SurchargePriceBulkController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/TicketPriceBulkController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/SettingsController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/MediaController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/BackupController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/InvoiceController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/PaymentLogController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/SurchargeController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/BookingQuoteController.php
No syntax errors detected in vielimousine-child/inc/src/Http/Controllers/PublicBookingQuoteController.php
No syntax errors detected in vielimousine-child/inc/tests/unit/fix-befinal-test.php
```

### Unit Test Suite (`inc/tests/unit/*.php` — 31 files, 0 failures)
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
coupon-fixes-test.php: --- Coupon fixes: 33 passed, 0 failed ---
fix-befinal-test.php: --- FIX-BEFINAL unit suite: 37 passed, 0 failed ---
hotel-fixes-test.php: --- Hotel & room fixes: 20 passed, 0 failed ---
invoice-numbering-and-vat-test.php: --- Invoice numbering & VAT: 23 passed, 0 failed ---
order-auth-and-public-test.php: --- Order auth & public controller: 25 passed, 0 failed ---
order-bq-and-cancel-test.php: --- Order BQ & cancel fixes: 19 passed, 0 failed ---
order-lifecycle-and-customer-test.php: --- Order lifecycle & customer: 23 passed, 0 failed ---
order-lookup-and-checkout-test.php: --- Order lookup & checkout: 20 passed, 0 failed ---
order-lookup-rate-limit-test.php: --- Order lookup rate limit: 14 passed, 0 failed ---
page-route-limo-missing-link-test.php: Page route tip link: 2 passed
payment-email-test.php: --- Payment email notifications: 19 passed, 0 failed ---
payment-ledger-test.php: --- Payment ledger & webhook fixes: 23 passed, 0 failed ---
phone-normalization-test.php: --- Phone normalization & migration: 16 passed, 0 failed ---
pricing-fixes-test.php: --- Pricing fixes: 20 passed, 0 failed ---
report-scope-and-discount-test.php: --- Reports scope & discount: 10 passed, 0 failed ---
room-allocation-test.php: --- RoomAllocation: 8 passed, 0 failed ---
schema-manager-test.php: --- Schema manager: 18 passed, 0 failed ---
sepay-webhook-signature-test.php: SePay Webhook signature: 6 assertions, 0 failures
validator-test.php: --- Validator: 33 passed, 0 failed ---
```

## Blocked / Handoff

- **Optional `admin-app` follow-up (`ReportsView.vue` — unowned `admin-app`)**:
  - `GET /vie/v1/payments` now accepts `paid_at_from` / `paid_at_to` (aliases `paid_from` / `paid_to`) and returns `sales_user_id`, `source`, `order_created_at`, and `hotel_ids` on every payment row; `GET /vie/v1/orders` now returns `hotel_ids` (`int[]`) and accepts `hotel_ids`. `ReportsView.vue` can switch `paymentParams` from `date_from`/`date_to` to `paid_at_from`/`paid_at_to` and read `p.sales_user_id` / `p.source` directly on payment rows when `ordersById.get(p.order_id)` is absent for older orders.
- **Optional `OrderController::index` `hotel_ids` 422 pre-check (`Http/Controllers/OrderController.php` — avoided per concurrent checker instruction)**:
  - `OrderRepository::all()` validates `hotel_ids` and throws `RepositoryException` on malformed values; if desired, `OrderController::index()` can mirror `PaymentLogController::index()` to map invalid `hotel_ids` query strings to HTTP `422` before calling `$repo->all()`.
