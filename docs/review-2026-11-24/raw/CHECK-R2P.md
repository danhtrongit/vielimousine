# CHECK-R2P

| ID | verdict | note |
|---|---|---|
| R2P-1 | FIXED | orderSuccessState.ts covers status x payment_status; canPay = status in pending/confirmed, payment not paid/refunded, remaining>0 (matches PublicOrderController::checkout). SuccessApp uses it for heading/banner/QR/pay button/polling; vie-public.js mirrors it; customer name escaped in legacy banner. |
| R2P-2 | FIXED | setSelection only when quote exists; InlineCheckout shows retry state when no quote, requires_quote 422 forces inquiry mode. |
| R2P-3 | FIXED | checkout.php adds pickup_address/dropoff_address (options equal DROPOFF_OPTIONS), JS toggles/validates and sends pickup/dropoff.address, which satisfies PublicOrderValidation::crossValidate. All echoes use esc_attr. |
| R2P-4 | PARTIAL | receipt.php line_total + line_discount done. tax-invoice.php unit_label normalization (empty/'dem' -> 'Phòng') not done (not owned); low severity. |

New issues: none high/medium.
Test runner: node 24 type stripping, `cd public-app && node --test tests/orderSuccessState.test.ts` (3 pass). No vitest needed.
Edits by checker: none.
Commands: vue-tsc exit 0; node --check vie-public.js ok; php -l checkout.php/receipt.php ok; PHP unit suite all pass (0 failures).
