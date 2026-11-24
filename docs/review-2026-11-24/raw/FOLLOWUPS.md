# Follow-ups queue (main agent)
- [ADMA-2] Also AUTH-7 UX: OrderDetailView hide refund input + send refund_amount=0 without vie_manage_payments. Also: ReportsView.reload() calls orders/payments list endpoints for vie_hotel_manager — check caps, handle 403 gracefully (CHECK-DATA.md). ADM1-12 remainder (preview 0 for draft with room but no pricing/lines; non-editable quotes must use server-stored deposit), ADM1-19 backend hotel_ids filter in OrderRepository + PaymentLogRepository + per-order hotel_ids field then ReportsView use it, NEW-ADMA-1 (medium): ReportsView filteredPayments drops in-range payments of orders created before range -> ReceivedCash undercount. See CHECK-ADMA.md. Run after FIX-ORDER (OrderRepository) and with PAY package (PaymentLogRepository).
- [THEME] PUBB-15 partial (low) aria-expanded toggled in parent theme — optional.
- [PRICING-2] PRC-1 (low but now relied upon): PricingCellsService::upsertRooms must preserve omitted fields instead of defaulting to 0 (frontend currently fills them). ADM2-13/ADM2-23 backend halves (see CHECK-ADMB.md).
- [COUPON] ORD-9, ORD-11, PRC-2, PRC-3, PRC-9 backend, PRC-10 coupon-delete part, AUTH-17(low). Needs OrderService -> after FIX-ORDER.
- [BQ] BQ-3,4,5,6,10,12,14 -> after FIX-ORDER (BQ-4 touches OrderService create discount).
- [ORDER-2] PRC-5: OrderService::create + PublicOrderController pass enforceActive=true for public orders (quote($qr,false,true)). PAY-5 OrderActionController/OrderService parts (handoff from FIX-PAY), AUTH-7/8 admin-app tweaks if any.
- [AUTH-14] raw exception messages in controllers — last, touches many controllers.
- [AUTH-1 rest] Customer*, Order* schema nullable->NOT NULL fixes (after FIX-ORDER), Coupon* (coupon package). See CHECK-AUTH.md.
- NEW-AUTH-1 (medium) login per-username lockout -> FIX-AUTH2 in progress.
