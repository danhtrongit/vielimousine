# CHECK-ADMA2

| ID | Verdict | Note |
|---|---|---|
| ADM1-12 remainder | FIXED | BookingQuotePreview locks to server totals/lines/discount when quote is non-draft or paid, and shows "Chưa có giá, bấm Tính giá" empty state when items exist but nothing is priced. BookingQuoteDetailView already passes :amounts and :lines (line 632). |
| NEW-1 | PARTIAL | filteredPayments now uses paid_at and hotel_ids from the payments API (PaymentLogRepository::attachOrderHotelIds returns hotel_ids; field names match). Remaining gaps are listed below. |
| ADM1-19 UI | FIXED (UI) | Match by hotel_ids when present, otherwise exact-token name match (substring removed). Order rows still lack hotel_ids server-side (TODO(backend) noted). |
| Reports 403 | FIXED | Promise.allSettled with a reloadSeq guard, no global toast on 403, inline notices, ByHotelReport stays visible. |
| AUTH-7 UX | FIXED | Refund input hidden and refund forced to 0 without vie_manage_payments. |

## New issues
- medium, ReportsView.vue:129-135 vs PaymentLogRepository.php:71-72. The server date filter is on `created_at`, but the client filters on `paid_at || created_at`. A payment created before the range and paid inside it (for example a pending payment link paid later) is dropped server-side, so "Thực thu" can still undercount. Fix: filter on paid_at in the repository, or fetch with a widened date_from and let the client apply the exact paid_at range.
- medium, ReportsView.vue:244-253. Orders are fetched only for the selected created range. With a sales or source filter active, payments for older orders are not in ordersById and get dropped. This is the same NEW-1 symptom under those filters, and the report already lists it as a backend handoff. Fix: return sales_user_id and source on payment rows, or fetch orders by id.
- low, OrderDetailView.vue (not a targeted item). The same diff adds a load error state and a refund/void cap check. Both are fine and covered by tests.

## Edits I made
None.

## Command tails
- `npx vue-tsc --noEmit` -> clean, no output.
- `npx vitest run` -> Test Files 25 passed (25), Tests 79 passed (79).
