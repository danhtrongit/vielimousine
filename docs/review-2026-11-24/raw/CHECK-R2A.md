# CHECK-R2A
| ID | verdict | note |
|---|---|---|
| R2A-1 | FIXED | Inactive ticket -> default price; room cells show "Đóng bán" pill; price/stock edits and range apply send is_active:true; reopenRow sends roomPricesApi.bulk({is_active:true}) (backend only updates is_active column). |
| R2A-2 | FIXED | user_email sent; watcher resets on email/code/quote; Tiếp no longer blocks (invalid coupon cleared, dropped from payload); email hint shown. |
| R2A-3 | FIXED | totals/preTax/VAT formulas identical to tax-invoice.php; gross line = line_total+line_discount; customer_vat structured, text interpolation only (no v-html). |
| R2A-4 | FIXED | sales_user_id sent only when 1 selected; payments filtered by paid_at, use payment sales_user_id/source with order fallback. |
| R2A-5 | FIXED (not deeply audited) | stale lines cleared. |
| R2A-6 | FIXED (not deeply audited) | customer_id and draft_payload merged on save. |

New issues (low):
- InvoicePreview.vue unitLabel(): shows "Phòng"/"Vé" by default, whereas tax-invoice.php shows unit_label or "Đêm" -> "ĐVT" column differs from PDF. Also total-row labels differ slightly ("Tạm tính (trước giảm giá)" vs "Tạm tính (đã gồm GTGT)"). Cosmetic; not edited.
- reopenRow bulk creates stock=0 rows for dates with no existing row (harmless, equals sold-out).

Edits made: none.
Commands: `npx vue-tsc --noEmit` clean; `npx vitest run` 26 files / 92 tests passed.
