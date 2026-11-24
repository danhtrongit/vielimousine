# CHECK-BQ

| ID | verdict | note |
|---|---|---|
| BQ-2 | FIXED | `payment_review => 0`, repository casts bool/int and passes explicit formats. |
| BQ-3 | FIXED | Policy and SQL treat payment_review like paid. payment_review and customer_id filters added. |
| BQ-4 | PARTIAL | Payload carries booking_quote_id, manual_discount, paid amount, receipts. Dedup via OrderDraftService/OrderRepository 409. Crediting paid receipts to the order ledger is not in this package (OrderService side not verified end to end). |
| BQ-5 | FIXED | Aggregates all items, customer_id, sales_user_id preserved, draft/expired/revoked rejected. |
| BQ-6 | PARTIAL | Backend FIXED (resolveReview, route, paymentStatus order). admin-app button not done. |
| BQ-7 | FIXED | brand fallback, lists normalised. |
| BQ-8 | FIXED | billable_seats/free_child_seats exposed (public-app copy pending). |
| BQ-9 | FIXED | |
| BQ-10 | FIXED | 409 quote_has_payments, pending intents cancelled. |
| BQ-11 | FIXED | |
| BQ-12 | FIXED | strict flag only in publish; items [] resets lines. |
| BQ-13 | FIXED | phone required at publish, 30-night cap. |
| BQ-14 | PARTIAL | processWebhook extracts VQ from code/content/description and findByInvoice is inside try. SepayWebhook::dispatch (line ~156) still gates on `$payload['code']` starting VIE/VQ, so a VQ only present in content is dropped as unknown_code before reaching the service. The fallback is unreachable in production until dispatch calls BookingQuotePaymentService::extractInvoiceCode. |

## New issues
- MEDIUM Schema/BookingQuoteSchema.php:66-68 + Controllers/BookingQuoteController.php:19-43: route registration is a side effect of loading the Schema class (it is autoloaded only because SchemaManager::SCHEMAS touches `::VERSION`; if SchemaManager::install returns early on an inventory failure, or load order changes, the resolve route 404s). The get_routes() dedupe is hacky. Fix: delete the add_action and the registerRoutes method, add a `register_rest_route(.../payment-review/resolve, POST, resolvePaymentReview, requireCap('vie_create_booking_quotes'))` in RestRouter::registerBookingQuotes (RestRouter not owned; follow-up). No double registration today (RestRouter does not register it). Permission callback is correct; receipt_id/action validated in controller and service (+ user_can and canUserAccess in service).
- MEDIUM (resolved) ReflectionMethod 2-vs-3-arg hack in BookingQuoteController::orderDraft. OrderDraftService::save now has `?int $salesUserId = null`, so it was dead and fragile. Replaced with a direct 3-arg call.
- LOW Service/BookingQuote/BookingQuotePaymentService.php matchVqCode: the second fallback regex `(VQ[A-F0-9]{30})(?![A-F0-9])` has no leading boundary and the first allows a separator between every hex char, so it can match inside longer tokens ("XVQ..."). Harm is bounded (a match must equal a stored invoice, else unknown_invoice). Fix: add `(?<![A-Z0-9])` to the second regex or drop it.
- LOW resolveReview 'accept' does not fire QUOTE_PAYMENT_RECEIVED, so no paid email for a manually accepted receipt. Probably acceptable; confirm with product.
- Hooks: PAYMENT_NEEDS_REVIEW fires once (service) and SepayWebhook::notifyNeedsReview skips reason review_required; QUOTE_PAYMENT_RECEIVED once post-commit. payment-email-test passes (19/0).

## Edits made
- BookingQuoteController.php orderDraft: removed ReflectionMethod, call `save($payload, $userId, $ownerId)` (-4/+1 lines).
- tests/unit/booking-quote-integration-test.php: fake OrderDraftService::save gets 3rd param `?int $salesUserId` (+2 lines).

## Commands
- php -l on all changed/untracked PHP in inc/src, inc/tests, inc/templates: clean.
- Full unit suite: all 27 files 0 failed (booking-quote-integration 42/0 after edit, payment-email 19/0, schema-manager 18/0).
