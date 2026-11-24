# CHECK-AUTH2

| ID | verdict | note |
|---|---|---|
| NEW-2 (login lockout DoS) | FIXED | Failure-only counter keyed md5(ip|normalized username), 5/60s, incremented only in catch(InvalidCredentialsException), cleared on success (submitted + resolved username); per-IP cap 10/60s kept. Attacker on another IP cannot lock admin (tested: 5 attacker IPs, admin from clean IP gets 200). 1-4 typos then success still works. Caveat: if ClientIp is '' the per-user key is null (no per-user cap; per-IP cap still applies). |
| AUTH-1/NEW-3 follow-up (9 schemas) | FIXED | Every rule compared with DDL (HotelSchema, RoomSchema, RoomPriceSchema, SurchargeSchema, SurchargePriceSchema, TicketPriceSchema): NOT NULL columns no longer carry nullable; DEFAULT NULL columns keep it (hotel description/address/city/phone/email/star_rating/policies/thumbnail/gallery; room description/area/bed_*/view/floor/amenities/thumbnail/gallery; surcharge child_index_max). Hotel create keeps post_id/slug nullable (controller autogenerates). |
| RoomPriceBulk values.price null | FIXED | Validator skips non-required non-nullable null (not copied to validated) but the parent `values` array is copied wholesale, so the new crossValidate loop rejecting null/'' per present values.* key (422 field values.price) is necessary and correct; same in SurchargePriceBulk/TicketPriceBulk. |

## Admin-app payload check
No form sends '' for a now-required-not-null field. RoomDetailView.save/saveRule/saveMedia, HotelDetailView.saveInfo/saveMedia/savePolicy send only populated values (plus nullable DEFAULT NULL fields); BulkWizardView builds payload skipping null values; QuickUpdateDialog/UnifiedMatrixView bulk send a single numeric value (QuickUpdate value<0 guarded; a cleared InputNumber null would now 422 instead of silently writing 0, which is the intended behavior). A cleared InputNumber (null) on update is silently dropped by Validator (not 422, not written); cleared name/label (''), hits min:1 -> 422 (desired).

## New issues
- None high/medium. LOW: AuthController loginFailureKey returns null when IP is '' (no per-username cap); acceptable.

## Edits made
None.

## Commands
- php -l on 9 schemas + AuthController + 2 tests: clean.
- Unit suite: all pass except two files outside this package: coupon-fixes-test.php (32 passed, 1 failed) and order-bq-and-cancel-test.php (fatal in Service/Order/OrderStateMachine.php:24) - FIX-COUPON/Order in-progress edits. auth-rate-limit-and-sweep 20/0, validator 33/0.
- admin-app: vue-tsc clean; vitest 25 files / 79 tests passed.
