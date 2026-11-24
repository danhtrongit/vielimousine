# CHECK-PAY

| ID | verdict | note |
|---|---|---|
| PAY-1 | FIXED | PaymentLedger::record opens TX; lockOrderForUpdate (SELECT..FOR UPDATE) runs inside it before idempotency/status/balance checks and the insert+update. Webhook and OrderService::cancel both take the vie_order row first (cancel via CAS update); webhook touches no stock rows, so no deadlock cycle. Overpay, cancelled/no_show/draft -> OrderNotPayableException -> webhook maps to review reason, persists review, fires vie_payment_needs_review via notifyNeedsReview (exactly once; quote path skips duplicate). Auto-confirm via CAS. |
| PAY-4 | FIXED | created_by from get_current_user_id, paid_at normalized/defaulted (422 on bad), refund/void capped to net paid under lock, draft rejected. |
| PAY-5 (ledger) | FIXED | refunded derived only when paid<=0 and refund_total>0 (void-only -> pending); paid_at nulled when not paid. cancel()/controller clamp remains with ORD owner. |
| PAY-11 | FIXED | ORDER_COMPLETED subscribed once in OrderEmailService::register (called once in Plugin.php), queued through EmailQueue; OrderService fires hook. |
| PAY-14 (email) | FIXED | unit labels resolved per type (room -> phong unless explicit night unit; ticket -> ve); description sums quantities. |
| ORD-10 webhook | FIXED | idempotency before status; cancelled/no_show/draft -> review + notifier. |
| ADM1-19 payments | FIXED | hotel_ids validated by strict /^[1-9][0-9]*$/ (controller 422, repo throws), prepared %d IN lists, empty match -> 1=0; per-row hotel_ids attached. Frontend wiring is outside this package. |

Payment emails (payment_logged only for deposit/payment, confirmed, quote paid) still enqueued once per hook; refund/void do not email.

## New issues
- Low: SepayWebhook pre-check uses order.paid_amount snapshot (unlocked) before the locked ledger re-check; harmless since the ledger re-validates under lock.
- Low: manual deposit/payment may exceed remaining (only gateway is capped); by design.

## Edits made
None.

## Commands
- php -l on all changed/untracked PHP in inc/: clean.
- Full unit suite: all 27 files 0 failed; payment-ledger-test 23 passed (no fatal at PaymentLogController:107), payment-email-test 19 passed.
