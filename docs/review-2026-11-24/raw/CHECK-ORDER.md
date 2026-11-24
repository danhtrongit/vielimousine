# CHECK-ORDER

| ID | Verdict | Note |
|---|---|---|
| AUTH-6 | FIXED | vie_sales lacks vie_view_all_orders (RoleInstaller), so sales_user_id/partner_payment_status are stripped on update and sales_user_id is forced to the caller on store. internal_note/voucher_code stay editable. Admins keep full control, with staff-role validation of sales_user_id. DDL matches: customer_phone/name, cost_total, profit_total and partner_payment_status are NOT NULL, so dropping nullable is right. No admin-app order/customer form sends these fields as ''. OrderDetailView only sends cost_total/profit_total. customersApi is read-only. |
| AUTH-7 | FIXED (backend) | cancel() returns 403 when refund_amount>0 without vie_manage_payments. The admin-app UI still shows the refund field to sales (UX follow-up). |
| AUTH-12/PUBB-8 | FIXED | RateLimiter::check plus ClientIp on public create and admin store. RateLimiter is imported (Vie\Http). |
| ORD-1 | FIXED | Manual transition and NoShowSweep both CAS on status=pending inside a transaction, so the loser gets 0 rows or IllegalTransition. Stock is released exactly once. Cron restores only dates >= today. Manual restores the full range, which is harmless for past dates. Items are marked no_show (status is VARCHAR(20)) and booking_count excludes no_show. Coupon usage release is not done (ORD-9, out of scope). Coupon logic is untouched. |
| ORD-10 | FIXED | Lookup returns 404 for draft and gives amount_due=0 and no bank_transfer for cancelled/no_show/completed/draft/paid/refunded. Checkout returns 409 outside pending/confirmed. SepayWebhook no_show rejection is another package. |
| ORD-14 | FIXED | 84xxxxxxxxx becomes 0xxxxxxxxx. Customer delete returns 409 if the customer has orders. See NEW-1. |
| PAY-9 | FIXED | Both the SELECT and the CAS UPDATE exclude payment_status='paid' and total=0. |
| PAY-14 | FIXED | unit_label is 'phòng' to match quantity=numRooms. |
| PUBA-11 | FIXED | The response has customer_email (masked), customer_email_masked and has_customer_email. SuccessApp.vue reads `customer_email \|\| customer_email_masked`, and api/types.ts declares all three, so they are aligned. |

## New issues
- NEW-1 (medium, data): CustomerRepository.php:94-104 and OrderLookupController.php:36. Legacy rows stored as '+84…' or '84…' no longer match. Lookup compares the normalized input to the raw stored order phone, and findByPhone normalizes so it won't hit legacy customers, which creates duplicate customers. Fix: a one-off migration normalizing vie_customer.phone and vie_order.customer_phone, or a lookup that compares normalized stored values.
- NEW-2 (low): NoShowSweep.php rethrows inside the loop, so one failing order aborts the rest of the batch (it used to be per-order). Wrap in try/catch and continue.
- NEW-3 (low): the order and customer validation changes now return 422 for '' on non-nullable keys. This is fine for the current UI.

## Edits made
None.

## Commands
- php -l on all changed PHP files and the 3 new tests: clean.
- Unit suite: all pass except payment-ledger-test.php. It fatals at PaymentLogController.php:107 via ResponseEnvelope::baseMeta. That is the PAY package's file, not ORDER.
- order-auth-and-public 25/0, order-lifecycle-and-customer 23/0, order-lookup-and-checkout 20/0.
- Admin/public app builds not run (no frontend files in this package).
