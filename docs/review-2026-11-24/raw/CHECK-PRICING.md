# CHECK-PRICING

| ID | Verdict | Note |
|---|---|---|
| PRC-5 | FIXED (after my edit) | Engine fine. QuoteController now passes enforceActive = !(staff caps vie_create_orders/vie_create_booking_quotes). OrderService/PublicOrderController wiring still needed (other worker): `quote($qr, false, true)` for public order creation. Combo 0-price guard: TicketCalculator falls back to hotel default_ticket_price, so combos with a configured default are unaffected. |
| PRC-7 | FIXED | Round-robin only when numRooms>1 (single-room returns unchanged); ChildPolicy ctor untouched; child-policy-test and cases intent kept. |
| PRC-10 (non-coupon) | FIXED | RoomDeleteService transaction cascade; 409 room_in_use, Vietnamese message. Surcharge delete cascades prices. |
| PRC-11 | FIXED | |
| ORD-15 | FIXED | wp_trash_post inside runWithoutSync (restores prior flag); no trash hooks registered, so no re-entrancy. |
| AUTH-13/PRC-6 | FIXED | RateLimiter uses ClientIp::clientIp(); PriceCalendar makes 1 call per month view/navigation, 60/min is ample. SQL-side lookup, no pagination truncation. |
| PRC-1 | WAS NOT FIXED -> FIXED by me | upsertRooms defaulted omitted fields to 0 on update. Now groups rows by set of provided columns; ON DUPLICATE KEY UPDATE touches only those (new rows still get defaults). UnifiedMatrixView sends all fields, so unaffected. |

New issues: none high/medium. Low: no unit test for the PRC-1 grouping (SQL-level; needs wpdb stub).

Edits: QuoteController.php (~5 lines), PricingCellsService.php::upsertRooms (rewritten, ~45 lines, slightly over budget but self-contained).

Commands: php -l OK on all changed files; all inc/tests/unit/*.php report 0 failed (pricing-fixes 20, hotel-fixes 20, child-policy 5; page-route and sepay print different summary formats, no failures).
