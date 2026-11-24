<?php
declare(strict_types=1);

namespace Vie\Service\Order;

use Vie\DTO\OrderRequest;
use Vie\DTO\PaymentRequest;
use Vie\DTO\QuoteRequest;
use Vie\Repository\ActivityLogRepository;
use Vie\Repository\BookingQuotePaymentRepository;
use Vie\Repository\BookingQuoteRepository;
use Vie\Repository\CustomerRepository;
use Vie\Repository\HotelRepository;
use Vie\Repository\OrderItemRepository;
use Vie\Repository\OrderRepository;
use Vie\Repository\PaymentLogRepository;
use Vie\Repository\RoomPriceRepository;
use Vie\Repository\RoomRepository;
use Vie\Service\Coupon\CouponException;
use Vie\Service\Coupon\CouponService;
use Vie\Service\HookRegistry;
use Vie\Service\Payment\IdempotencyConflictException;
use Vie\Service\Payment\OrderNotPayableException;
use Vie\Service\Payment\PaymentLedger;
use Vie\Service\Pricing\PriceCalculator;
use Vie\Support\Money;

final class OrderService
{
    private const ACTIVE_QUOTE_SYNC_STATUSES = ['pending', 'confirmed', 'completed'];

    public function __construct(
        private readonly OrderRepository $orderRepo,
        private readonly OrderItemRepository $itemRepo,
        private readonly CustomerRepository $customerRepo,
        private readonly RoomRepository $roomRepo,
        private readonly HotelRepository $hotelRepo,
        private readonly RoomPriceRepository $roomPriceRepo,
        private readonly PaymentLogRepository $paymentRepo,
        private readonly ActivityLogRepository $activityRepo,
        private readonly PriceCalculator $priceCalc,
        private readonly CouponService $couponService,
        private readonly OrderCodeGenerator $codeGen,
        private readonly OrderStateMachine $stateMachine,
        private readonly PaymentLedger $paymentLedger,
        private readonly ?BookingQuotePaymentRepository $quotePaymentRepo = null,
        private readonly ?BookingQuoteRepository $quoteRepo = null,
    ) {
    }

    /**
     * Tạo đơn hàng mới.
     *
     * Hỗ trợ đồng thời mọi quy ước gọi (positional, options array, named arguments camelCase/snake_case):
     * - `$enforceActive` (`options['enforce_active']` / bool tham số thứ 2): `true` cho luồng public.
     * - `$isStaff` (`options['is_staff']`): `true` cho kênh nhân viên, `false` cho checkout public.
     * - `$manualDiscount` (`options['manual_discount']` / `manual_discount`): giảm giá thủ công VND >= 0
     *   (CHỈ cho phép trên luồng nhân viên; áp dụng sau mã giảm giá, tổng đơn không bao giờ < 0).
     * - `$bookingQuoteId` (`options['booking_quote_id']` / `booking_quote_id`): liên kết báo giá gốc
     *   (CHỈ cho phép trên luồng nhân viên; chặn tạo trùng đơn/nháp chưa hủy với mã lỗi 409).
     * - `$draftId` (`options['draft_id']` / `draft_id`): ID đơn nháp đang chuyển thành đơn thật (nếu có).
     */
    public function create(
        OrderRequest $req,
        bool|array|null $options = null,
        ?bool $isStaff = null,
        int $manualDiscount = 0,
        ?int $bookingQuoteId = null,
        ?int $draftId = null,
        mixed ...$extra,
    ): array {
        $parsed = $this->resolveCreateOptions($req, $options, $isStaff, $manualDiscount, $bookingQuoteId, $draftId, $extra);
        $resolvedEnforceActive  = $parsed['enforce_active'];
        $resolvedIsStaff        = $parsed['is_staff'];
        $resolvedManualDiscount = $parsed['manual_discount'];
        $resolvedBookingQuoteId = $parsed['booking_quote_id'];
        $resolvedDraftId        = $parsed['draft_id'];
        $resolvedQuoteMeta      = $parsed['quote_meta'];

        if ($resolvedManualDiscount < 0) {
            throw new OrderException('Giảm giá thủ công không được nhỏ hơn 0');
        }
        if ($resolvedBookingQuoteId !== null && $resolvedBookingQuoteId <= 0) {
            throw new OrderException('Mã báo giá liên kết không hợp lệ');
        }
        if (!$resolvedIsStaff && ($resolvedManualDiscount > 0 || $resolvedBookingQuoteId !== null)) {
            throw new OrderException('Chỉ nhân viên mới được áp dụng giảm giá thủ công hoặc liên kết báo giá');
        }
        // NEW-6: giảm giá thủ công chỉ hợp lệ khi đơn gắn với một báo giá hợp lệ, và không vượt
        // quá giảm giá đã chốt trên chính báo giá đó (đọc từ DB, không tin số client gửi lên).
        if ($resolvedManualDiscount > 0 && $resolvedBookingQuoteId === null) {
            throw new OrderException('Giảm giá thủ công chỉ áp dụng cho đơn tạo từ báo giá');
        }
        if ($resolvedBookingQuoteId !== null) {
            $linkedQuote = $this->loadLinkableQuote($resolvedBookingQuoteId, false);
            $resolvedManualDiscount = min($resolvedManualDiscount, max(0, (int) ($linkedQuote['discount'] ?? 0)));
        }

        // 1. Idempotency check (before TX)
        if ($req->idempotencyKey !== null) {
            $existing = $this->orderRepo->findByIdempotencyKey($req->idempotencyKey);
            if ($existing !== null) {
                return $this->buildDetail((int) $existing['id']);
            }
        }

        // 1b. Pre-check duplicate order/draft for booking_quote_id (fast 409 before pricing/locks)
        if ($resolvedBookingQuoteId !== null) {
            $existingForQuote = $this->orderRepo->findActiveByBookingQuoteId($resolvedBookingQuoteId, $resolvedDraftId);
            if ($existingForQuote !== null) {
                throw new DuplicateBookingQuoteOrderException($resolvedBookingQuoteId, (int) $existingForQuote['id']);
            }
        }

        // 2. Pre-validate + price each item
        $itemQuotes = [];
        $subtotal   = 0;
        foreach ($req->items as $i => $itemInput) {
            $qr = QuoteRequest::fromArray([
                'room_id'      => (int) ($itemInput['room_id'] ?? 0),
                'checkin'      => (string) ($itemInput['checkin'] ?? ''),
                'checkout'     => (string) ($itemInput['checkout'] ?? ''),
                'adults'       => (int) ($itemInput['adults'] ?? 0),
                'child_ages'   => $itemInput['child_ages'] ?? [],
                'user_rooms'   => (int) ($itemInput['user_rooms'] ?? 0),
                'booking_type' => (string) ($itemInput['booking_type'] ?? 'room'),
            ]);
            $breakdown = $this->priceCalc->quote($qr, false, $resolvedEnforceActive);

            if ($breakdown->requiresQuote) {
                throw new RequiresQuoteException(
                    $breakdown->messages,
                    'Item #' . ($i + 1) . ' yêu cầu báo giá thủ công'
                );
            }

            $room = $this->roomRepo->findOrFail($qr->roomId);

            $itemQuotes[] = [
                'request'   => $qr,
                'breakdown' => $breakdown,
                'input'     => $itemInput,
                'room'      => $room,
            ];
            $subtotal += $breakdown->subtotal;
        }

        if ($itemQuotes === []) {
            throw new OrderException('Đơn hàng phải có ít nhất 1 sản phẩm');
        }

        $normEmail   = CouponService::normalizeEmail(isset($req->customer['email']) ? (string) $req->customer['email'] : null);
        $emailOrNull = $normEmail !== '' ? $normEmail : null;

        // 3. Multi-item coupon validation & per-eligible-item proration (ORD-11, PRC-2, PRC-3)
        $couponData         = null;
        $couponDiscount     = 0;
        $couponLineDiscount = array_fill(0, count($itemQuotes), 0);

        if ($req->couponCode !== null) {
            $itemsContext = [];
            foreach ($itemQuotes as $iq) {
                $itemsContext[] = [
                    'hotel_id'     => (int) $iq['room']['hotel_id'],
                    'room_id'      => $iq['request']->roomId,
                    'booking_type' => $iq['request']->bookingType,
                    'subtotal'     => $iq['breakdown']->subtotal,
                ];
            }

            $couponResult = $this->couponService->evaluateForOrder(
                $req->couponCode,
                $subtotal,
                $itemsContext,
                $emailOrNull,
                $resolvedIsStaff,
            );
            if (!$couponResult['valid']) {
                throw new CouponException($couponResult['messages']);
            }

            $couponData       = $couponResult['coupon'];
            $eligibleIndices  = $couponResult['eligible_indices'];
            $eligibleSubtotal = (int) $couponResult['eligible_subtotal'];
            $couponDiscount   = min($eligibleSubtotal, Money::roundVND((int) $couponResult['discount']));

            if ($couponDiscount > 0 && $eligibleIndices !== [] && $eligibleSubtotal > 0) {
                $remCoupon    = $couponDiscount;
                $lastEligible = $eligibleIndices[count($eligibleIndices) - 1];
                foreach ($eligibleIndices as $eIdx) {
                    $itemSub = $itemQuotes[$eIdx]['breakdown']->subtotal;
                    if ($eIdx === $lastEligible) {
                        $share = min($itemSub, $remCoupon);
                    } else {
                        $share = min($itemSub, (int) floor($couponDiscount * $itemSub / $eligibleSubtotal));
                    }
                    $couponLineDiscount[$eIdx] = $share;
                    $remCoupon -= $share;
                }
            }
        }

        // 3b. Manual discount applied AFTER coupon (BQ handoff contract), total never < 0, consistent with line_discount & reports
        $postCouponSubtotal = max(0, $subtotal - $couponDiscount);
        $rawManualDiscount  = min($resolvedManualDiscount, $postCouponSubtotal);
        $total              = Money::roundVND(max(0, $postCouponSubtotal - $rawManualDiscount));
        $effectiveManual    = max(0, $postCouponSubtotal - $total);
        $totalDiscount      = $couponDiscount + $effectiveManual;

        $manualLineDiscount = array_fill(0, count($itemQuotes), 0);
        if ($effectiveManual > 0 && $postCouponSubtotal > 0) {
            $positiveIndices = [];
            foreach ($itemQuotes as $idx => $iq) {
                if (($iq['breakdown']->subtotal - $couponLineDiscount[$idx]) > 0) {
                    $positiveIndices[] = $idx;
                }
            }
            if ($positiveIndices !== []) {
                $remManual    = $effectiveManual;
                $lastPositive = $positiveIndices[count($positiveIndices) - 1];
                foreach ($positiveIndices as $pIdx) {
                    $remItem = $itemQuotes[$pIdx]['breakdown']->subtotal - $couponLineDiscount[$pIdx];
                    if ($pIdx === $lastPositive) {
                        $share = min($remItem, $remManual);
                    } else {
                        $share = min($remItem, (int) floor($effectiveManual * $remItem / $postCouponSubtotal));
                    }
                    $manualLineDiscount[$pIdx] = $share;
                    $remManual -= $share;
                }
            }
        }

        global $wpdb;

        $wpdb->query('START TRANSACTION');

        try {
            // 4. NEW-7: khoá đúng dòng báo giá (FOR UPDATE theo PK) để tuần tự hoá việc chuyển báo giá
            // thành đơn, rồi kiểm tra trùng bằng đọc thường (không khoá bảng vie_order).
            if ($resolvedBookingQuoteId !== null) {
                $this->loadLinkableQuote($resolvedBookingQuoteId, true);
                $lockedForQuote = $this->orderRepo->findActiveByBookingQuoteId($resolvedBookingQuoteId, $resolvedDraftId, true);
                if ($lockedForQuote !== null) {
                    throw new DuplicateBookingQuoteOrderException($resolvedBookingQuoteId, (int) $lockedForQuote['id']);
                }
            }

            // 4b. Stock hold (FOR UPDATE)
            $stockTargets = $this->collectStockTargets($itemQuotes);
            $unavailable  = $this->checkAndLockStock($stockTargets);
            if ($unavailable !== []) {
                throw new StockUnavailableException($unavailable, 'Hết phòng các ngày: ' . implode(', ', $unavailable));
            }

            // 5. Decrement stock
            $this->decrementStock($stockTargets);

            // 6. Upsert customer
            $customer = $this->customerRepo->findOrCreateByPhone(
                (string) ($req->customer['phone'] ?? ''),
                [
                    'name'  => $req->customer['name'] ?? '',
                    'email' => $emailOrNull,
                ]
            );

            // 7. Build order header
            $firstQ       = $itemQuotes[0];
            $firstReq     = $firstQ['request'];
            $checkinMin   = $firstReq->checkin;
            $checkoutMax  = $firstReq->checkout;
            $totalAdults  = 0;
            $totalChild   = 0;
            $childAgesAll = [];
            foreach ($itemQuotes as $iq) {
                /** @var QuoteRequest $r */
                $r = $iq['request'];
                if ($r->checkin < $checkinMin)   { $checkinMin = $r->checkin; }
                if ($r->checkout > $checkoutMax) { $checkoutMax = $r->checkout; }
                $totalAdults += $r->adults;
                $totalChild  += count($r->childAges);
                $childAgesAll = array_merge($childAgesAll, $r->childAges);
            }
            $nights = (new \DateTimeImmutable($checkoutMax))->diff(new \DateTimeImmutable($checkinMin))->days;

            // 8. Generate code + INSERT order
            $code = $this->codeGen->next();

            $orderData = [
                'code'                   => $code,
                'idempotency_key'        => $req->idempotencyKey,
                'customer_id'            => (int) $customer['id'],
                'customer_phone'         => CustomerRepository::normalizePhone((string) $customer['phone']),
                'customer_name'          => (string) ($req->customer['name'] ?? $customer['name'] ?? ''),
                'customer_email'         => $emailOrNull ?? ($customer['email'] ?? null),
                'customer_vat'           => $req->customer['vat'] ?? null,
                'sales_user_id'          => $req->salesUserId ?? (get_current_user_id() ?: null),
                'source'                 => $req->source,
                'checkin'                => $checkinMin,
                'checkout'               => $checkoutMax,
                'nights'                 => $nights,
                'adults'                 => $totalAdults,
                'children'               => $totalChild,
                'child_ages'             => $childAgesAll,
                'customer_note'          => $req->customerNote,
                'pickup'                 => $req->pickup,
                'dropoff'                => $req->dropoff,
                'subtotal'               => $subtotal,
                'discount'               => $totalDiscount,
                'tax'                    => 0,
                'total'                  => $total,
                'cost_total'             => 0,
                'profit_total'           => $total,
                'currency'               => 'VND',
                'coupon_id'              => $couponData !== null ? (int) $couponData['id'] : null,
                'coupon_code'            => $couponData !== null ? (string) $couponData['code'] : null,
                'payment_status'         => $this->derivePaymentStatus(0, $total),
                'paid_amount'            => 0,
                'paid_at'                => $total <= 0 ? current_time('mysql') : null,
                'partner_payment_status' => 'not_created',
                'voucher_code'           => $req->voucherCode,
                'status'                 => 'pending',
                'created_by'             => get_current_user_id() ?: null,
                'ip'                     => $req->ip,
                'user_agent'             => $req->userAgent,
            ];

            $promotedDraft = null;
            if ($resolvedDraftId !== null) {
                $candidateDraft = $this->orderRepo->find($resolvedDraftId);
                if ($candidateDraft !== null && ($candidateDraft['status'] ?? '') === 'draft') {
                    $promotedDraft = $candidateDraft;
                }
            }

            $mergedQuoteMeta = $resolvedQuoteMeta;
            if ($promotedDraft !== null && is_array($promotedDraft['draft_payload'] ?? null)) {
                $mergedQuoteMeta = array_merge($promotedDraft['draft_payload'], $mergedQuoteMeta);
            }

            if ($resolvedBookingQuoteId !== null) {
                $orderData['booking_quote_id'] = $resolvedBookingQuoteId;
                if ($mergedQuoteMeta !== []) {
                    $orderData['draft_payload'] = array_merge($mergedQuoteMeta, [
                        'booking_quote_id' => $resolvedBookingQuoteId,
                        'quote_id'         => $resolvedBookingQuoteId,
                    ]);
                }
            }

            $order   = $this->orderRepo->create($orderData);
            $orderId = (int) $order['id'];

            // Nếu đang promote một đơn nháp cụ thể, xoá nháp trong cùng TX để không còn nháp mồ côi.
            if ($promotedDraft !== null) {
                $this->orderRepo->delete($resolvedDraftId);
            }

            // 9. INSERT order items với per-item line_discount chính xác
            foreach ($itemQuotes as $idx => $iq) {
                $bd   = $iq['breakdown'];
                $r    = $iq['request'];
                $room = $iq['room'];

                $lineDiscount = $couponLineDiscount[$idx] + $manualLineDiscount[$idx];
                $lineTotal    = max(0, $bd->subtotal - $lineDiscount);

                $itemData = [
                    'order_id'              => $orderId,
                    'hotel_id'              => (int) $room['hotel_id'],
                    'room_id'               => $r->roomId,
                    'name'                  => (string) $room['name'],
                    'booking_type'          => $r->bookingType,
                    'unit_label'            => 'phòng',
                    'quantity'              => $bd->numRooms,
                    'checkin'               => $r->checkin,
                    'checkout'              => $r->checkout,
                    'nights'                => $bd->nights,
                    'adults'                => $r->adults,
                    'children'              => count($r->childAges),
                    'child_ages'            => $r->childAges,
                    'room_subtotal'         => $bd->roomSubtotal,
                    'extra_adult_total'     => $bd->extraAdultSubtotal,
                    'child_surcharge_total' => $bd->childSurchargeTotal,
                    'ticket_count'          => $bd->seatCount,
                    'ticket_subtotal'       => $bd->ticketSubtotal,
                    'line_discount'         => $lineDiscount,
                    'line_total'            => $lineTotal,
                    'cost_total'            => 0,
                    'profit_total'          => $lineTotal,
                    'pricing_snapshot'      => $bd->toArray(),
                    'status'                => 'active',
                ];

                $this->itemRepo->create($itemData);
            }

            // 10. Record coupon usage atomically (PRC-2)
            if ($couponData !== null) {
                $this->couponService->recordUsage(
                    (int) $couponData['id'],
                    $orderId,
                    $emailOrNull,
                    $couponDiscount,
                );
            }

            // 11. Cập nhật booking_count customer (recompute từ vie_order)
            $this->customerRepo->recomputeBookingCount((int) $customer['id']);

            // 11b. BQ-4: Kết chuyển các khoản thu đã chấp nhận trên báo giá vào sổ thanh toán đơn hàng
            // (idempotent theo receipt_id, gateway='quote_transfer', chỉ ghi chú nội bộ, KHÔNG gửi lại mail paid cho khách).
            $actorUserId   = (int) (get_current_user_id() ?: 0);
            $quoteTransfer = [
                'credited_amount' => 0,
                'credited_count'  => 0,
                'auto_confirmed'  => false,
                'status'          => 'pending',
                'payment_status'  => (string) ($orderData['payment_status'] ?? 'pending'),
                'paid_amount'     => 0,
                'overflows'       => [],
            ];
            if ($resolvedBookingQuoteId !== null && $resolvedBookingQuoteId > 0) {
                $quoteTransfer = $this->creditQuotePaymentsInTx(
                    $orderId,
                    $resolvedBookingQuoteId,
                    $mergedQuoteMeta,
                    $actorUserId,
                );
            }

            // 12. Activity log
            $afterLog = [
                'status'         => $quoteTransfer['status'],
                'total'          => $total,
                'discount'       => $totalDiscount,
                'code'           => $code,
                'coupon_code'    => $couponData['code'] ?? null,
                'payment_method' => $req->paymentMethod,
            ];
            if ($effectiveManual > 0) {
                $afterLog['manual_discount'] = $effectiveManual;
            }
            if ($resolvedBookingQuoteId !== null) {
                $afterLog['booking_quote_id'] = $resolvedBookingQuoteId;
            }
            if ($quoteTransfer['credited_amount'] > 0) {
                $afterLog['paid_amount']              = $quoteTransfer['paid_amount'];
                $afterLog['payment_status']           = $quoteTransfer['payment_status'];
                $afterLog['quote_transferred_amount'] = $quoteTransfer['credited_amount'];
                $afterLog['quote_transferred_count']  = $quoteTransfer['credited_count'];
            }

            $this->activityRepo->create([
                'actor_user_id' => $actorUserId,
                'entity_type'   => 'order',
                'entity_id'     => $orderId,
                'action'        => 'create',
                'before_json'   => null,
                'after_json'    => $afterLog,
                'ip'            => $req->ip,
                'user_agent'    => $req->userAgent,
            ]);

            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        // 13. Fire hooks after commit (NOTE: do NOT fire PAYMENT_LOGGED for internal quote_transfer)
        // Overflow alert first: its key is never re-alerted, so a throwing ORDER_* listener must not swallow it.
        $this->fireQuoteOverflowAlerts($orderId, $quoteTransfer['overflows']);
        $createdOrder = $this->orderRepo->find($orderId);
        do_action(HookRegistry::ORDER_CREATED, $orderId, $createdOrder);
        if (!empty($quoteTransfer['auto_confirmed'])) {
            do_action(HookRegistry::ORDER_CONFIRMED, $orderId, $createdOrder);
        }

        // 14. Return detail
        return $this->buildDetail($orderId);
    }

    public function cancel(int $orderId, string $reason, int $actorUserId = 0, int $refundAmount = 0): array
    {
        if ($refundAmount < 0) {
            throw new OrderNotPayableException('invalid_refund_amount', 'Số tiền hoàn không hợp lệ');
        }

        $order = $this->orderRepo->find($orderId);
        if ($order === null) {
            throw new OrderNotFoundException("Đơn hàng #{$orderId} không tồn tại");
        }

        $this->stateMachine->assertTransition((string) $order['status'], 'cancelled');

        global $wpdb;
        $wpdb->query('START TRANSACTION');

        try {
            $locked = $this->orderRepo->findForUpdate($orderId);
            if ($locked === null) {
                throw new OrderNotFoundException("Đơn hàng #{$orderId} không tồn tại");
            }

            $currentStatus = (string) $locked['status'];
            $this->stateMachine->assertTransition($currentStatus, 'cancelled');

            $paidBefore = max(0, (int) ($locked['paid_amount'] ?? 0));
            if ($refundAmount > $paidBefore) {
                throw new OrderNotPayableException(
                    'exceeds_refundable_amount',
                    'Số tiền hoàn vượt quá số tiền khách đã thanh toán'
                );
            }

            $items = $this->loadItems($orderId);

            // Restore stock for each active item
            $this->restoreStock($items);

            // Compare-and-swap: chỉ cancel khi status hiện tại == status vừa khoá.
            if (!$this->orderRepo->updateIfStatus($orderId, $currentStatus, [
                'status'        => 'cancelled',
                'cancelled_at'  => current_time('mysql'),
                'cancel_reason' => $reason,
            ])) {
                throw new IllegalTransitionException(
                    'Đơn đã được chuyển sang trạng thái khác trong lúc bạn thao tác. Vui lòng tải lại.'
                );
            }

            // Giải phóng lượt dùng coupon đúng 1 lần (ORD-9)
            if (!empty($locked['coupon_id'])) {
                $this->couponService->releaseUsage($orderId);
            }

            // Recompute booking_count cho customer (đơn vừa cancel sẽ bị loại)
            if (!empty($locked['customer_id'])) {
                $this->customerRepo->recomputeBookingCount((int) $locked['customer_id']);
            }

            // Update each item
            foreach ($items as $item) {
                if (($item['status'] ?? 'active') !== 'active') {
                    continue;
                }
                $this->itemRepo->update((int) $item['id'], [
                    'status'        => 'cancelled',
                    'cancelled_at'  => current_time('mysql'),
                    'cancel_reason' => $reason,
                ]);
            }

            // Refund via PaymentLedger (single source of truth; sets 'refunded' + paid_at=null on full refund)
            $ledgerResult = null;
            if ($refundAmount > 0) {
                $paymentReq = new PaymentRequest(
                    orderId:       $orderId,
                    type:          'refund',
                    amount:        $refundAmount,
                    method:        'manual',
                    gateway:       null,
                    transactionId: null,
                    note:          'Hoàn tiền thủ công khi hủy đơn: ' . $reason,
                    paidAt:        current_time('mysql'),
                    createdBy:     $actorUserId ?: null,
                    rawPayload:    null,
                );
                $ledgerResult = $this->paymentLedger->recordInTx($paymentReq, true);
            }

            $paidAfter = $ledgerResult !== null
                ? (int) $ledgerResult['paid_amount']
                : $paidBefore;
            $paymentStatusAfter = $ledgerResult !== null
                ? (string) $ledgerResult['payment_status']
                : (string) ($locked['payment_status'] ?? 'pending');

            // Activity log (ghi nhận đúng paid_amount & payment_status sau hoàn tiền)
            $this->activityRepo->create([
                'actor_user_id' => $actorUserId,
                'entity_type'   => 'order',
                'entity_id'     => $orderId,
                'action'        => 'cancel',
                'before_json'   => [
                    'status'         => $currentStatus,
                    'paid_amount'    => $paidBefore,
                    'payment_status' => (string) ($locked['payment_status'] ?? 'pending'),
                ],
                'after_json'    => [
                    'status'         => 'cancelled',
                    'cancel_reason'  => $reason,
                    'refund_amount'  => $refundAmount,
                    'paid_amount'    => $paidAfter,
                    'payment_status' => $paymentStatusAfter,
                ],
            ]);

            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        // Fire ledger hooks AFTER outer commit
        if ($ledgerResult !== null) {
            $this->paymentLedger->fireHooksAfterCommit($ledgerResult);
        }

        $refundCtx = [
            'paid_amount'    => $paidBefore,
            'refund_amount'  => $refundAmount,
            'remaining_held' => $paidAfter,
            'penalty_amount' => max(0, $paidBefore - $refundAmount),
            'payment_status' => $paymentStatusAfter,
            'reason'         => $reason,
        ];
        $cancelledOrder = $this->orderRepo->find($orderId);
        do_action(HookRegistry::ORDER_CANCELLED, $orderId, $cancelledOrder, $refundCtx);

        $detail = $this->buildDetail($orderId);
        $detail['refund'] = $refundCtx;
        return $detail;
    }

    /**
     * Generic status transition for orders (non-cancel paths).
     * Allowed: pending → confirmed | no_show
     *          confirmed → completed
     * Use cancel() for cancellation (it handles refund + stock restore separately).
     */
    public function transition(int $orderId, string $newStatus, int $actorUserId = 0): array
    {
        $order = $this->orderRepo->find($orderId);
        if ($order === null) {
            throw new OrderNotFoundException("Đơn hàng #{$orderId} không tồn tại");
        }

        $current = (string) $order['status'];
        $this->stateMachine->assertTransition($current, $newStatus);

        if ($newStatus === 'cancelled') {
            throw new \LogicException('Use cancel() instead of transition() for cancellations');
        }

        global $wpdb;
        $quoteOverflows = [];
        $wpdb->query('START TRANSACTION');
        try {
            $patch = ['status' => $newStatus];
            if ($newStatus === 'confirmed') {
                $patch['confirmed_at'] = current_time('mysql');
            } elseif ($newStatus === 'completed') {
                $patch['completed_at'] = current_time('mysql');
            }
            // Compare-and-swap: chỉ update khi status hiện tại == $current.
            if (!$this->orderRepo->updateIfStatus($orderId, $current, $patch)) {
                throw new IllegalTransitionException(
                    'Đơn đã được chuyển sang trạng thái khác trong lúc bạn thao tác. Vui lòng tải lại.'
                );
            }

            // BQ-4: Khi xác nhận đơn gắn với báo giá, kết chuyển mọi biên nhận đã thu còn thiếu (idempotent theo receipt_id).
            if ($newStatus === 'confirmed' && (int) ($order['booking_quote_id'] ?? 0) > 0) {
                $quoteOverflows = $this->creditQuotePaymentsInTx(
                    $orderId,
                    (int) $order['booking_quote_id'],
                    is_array($order['draft_payload'] ?? null) ? $order['draft_payload'] : [],
                    $actorUserId,
                )['overflows'];
            }

            if ($newStatus === 'no_show' && $current === 'pending') {
                $items = $this->loadItems($orderId);
                $this->restoreStock($items);

                foreach ($items as $item) {
                    if (($item['status'] ?? 'active') !== 'active') {
                        continue;
                    }
                    $this->itemRepo->update((int) $item['id'], [
                        'status' => 'no_show',
                    ]);
                }

                // Giải phóng lượt dùng coupon đúng 1 lần (ORD-9)
                if (!empty($order['coupon_id'])) {
                    $this->couponService->releaseUsage($orderId);
                }

                if (!empty($order['customer_id'])) {
                    $this->customerRepo->recomputeBookingCount((int) $order['customer_id']);
                }
            }

            $this->activityRepo->create([
                'actor_user_id' => $actorUserId,
                'entity_type'   => 'order',
                'entity_id'     => $orderId,
                'action'        => 'transition',
                'before_json'   => ['status' => $current],
                'after_json'    => ['status' => $newStatus],
            ]);

            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        // Overflow alert first (never re-alerted): a throwing ORDER_* listener must not swallow it.
        $this->fireQuoteOverflowAlerts($orderId, $quoteOverflows);
        $updated = $this->orderRepo->find($orderId);
        $hookMap = [
            'confirmed' => HookRegistry::ORDER_CONFIRMED,
            'completed' => HookRegistry::ORDER_COMPLETED,
            'no_show'   => HookRegistry::ORDER_NO_SHOW,
        ];
        if (isset($hookMap[$newStatus])) {
            do_action($hookMap[$newStatus], $orderId, $updated);
        }

        return $this->buildDetail($orderId);
    }

    public function buildDetail(int $orderId): array
    {
        $order = $this->orderRepo->find($orderId);
        if ($order === null) {
            throw new OrderNotFoundException("Đơn hàng #{$orderId} không tồn tại");
        }
        $order = $this->orderRepo->attachItemAggregates([$order])[0];
        $order['items']    = $this->loadItems($orderId);
        $order['payments'] = $this->loadPayments($orderId);
        $order['customer'] = $this->customerRepo->find((int) $order['customer_id']);
        return $order;
    }

    /**
     * @return array{enforce_active: bool, is_staff: bool, manual_discount: int, booking_quote_id: ?int, draft_id: ?int}
     */
    private function resolveCreateOptions(
        OrderRequest $req,
        bool|array|null $options,
        ?bool $isStaff,
        int $manualDiscount,
        ?int $bookingQuoteId,
        ?int $draftId,
        array $extra,
    ): array {
        $optEnforceActive = is_bool($options) ? $options : null;
        $optArray         = is_array($options) ? $options : [];

        if (array_key_exists('enforce_active', $optArray)) {
            $optEnforceActive = (bool) $optArray['enforce_active'];
        } elseif (array_key_exists('enforceActive', $optArray)) {
            $optEnforceActive = (bool) $optArray['enforceActive'];
        } elseif (array_key_exists('enforce_active', $extra)) {
            $optEnforceActive = (bool) $extra['enforce_active'];
        } elseif (array_key_exists('enforceActive', $extra)) {
            $optEnforceActive = (bool) $extra['enforceActive'];
        }

        if ($isStaff === null) {
            if (array_key_exists('is_staff', $optArray)) {
                $isStaff = (bool) $optArray['is_staff'];
            } elseif (array_key_exists('isStaff', $optArray)) {
                $isStaff = (bool) $optArray['isStaff'];
            } elseif (array_key_exists('is_staff', $extra)) {
                $isStaff = (bool) $extra['is_staff'];
            } elseif (array_key_exists('isStaff', $extra)) {
                $isStaff = (bool) $extra['isStaff'];
            }
        }

        if ($manualDiscount === 0) {
            if (array_key_exists('manual_discount', $optArray) && $optArray['manual_discount'] !== null) {
                $manualDiscount = (int) $optArray['manual_discount'];
            } elseif (array_key_exists('manualDiscount', $optArray) && $optArray['manualDiscount'] !== null) {
                $manualDiscount = (int) $optArray['manualDiscount'];
            } elseif (array_key_exists('manual_discount', $extra) && $extra['manual_discount'] !== null) {
                $manualDiscount = (int) $extra['manual_discount'];
            } elseif (property_exists($req, 'manualDiscount') && $req->manualDiscount !== null) {
                $manualDiscount = (int) $req->manualDiscount;
            }
        }

        if ($bookingQuoteId === null) {
            $rawBq = $optArray['booking_quote_id']
                ?? $optArray['bookingQuoteId']
                ?? $extra['booking_quote_id']
                ?? (property_exists($req, 'bookingQuoteId') ? $req->bookingQuoteId : null);
            if ($rawBq !== null && $rawBq !== '') {
                $bookingQuoteId = (int) $rawBq;
            }
        }

        if ($draftId === null) {
            $rawDraft = $optArray['draft_id']
                ?? $optArray['draftId']
                ?? $extra['draft_id']
                ?? (property_exists($req, 'draftId') ? $req->draftId : null);
            if ($rawDraft !== null && $rawDraft !== '') {
                $draftId = (int) $rawDraft;
            }
        }

        $resolvedIsStaff = $isStaff ?? (
            function_exists('current_user_can')
            && current_user_can('vie_create_orders')
            && $req->source !== 'website'
        );
        $resolvedEnforceActive = $optEnforceActive ?? !$resolvedIsStaff;

        $quoteMeta = [];
        if (is_array($optArray['draft_payload'] ?? null)) {
            $quoteMeta = $optArray['draft_payload'];
        } elseif (is_array($extra['draft_payload'] ?? null)) {
            $quoteMeta = $extra['draft_payload'];
        }
        foreach (['quote_receipts', 'quote_paid_amount', 'quote_code'] as $metaKey) {
            if (array_key_exists($metaKey, $optArray)) {
                $quoteMeta[$metaKey] = $optArray[$metaKey];
            } elseif (array_key_exists($metaKey, $extra)) {
                $quoteMeta[$metaKey] = $extra[$metaKey];
            }
        }

        return [
            'enforce_active'   => $resolvedEnforceActive,
            'is_staff'         => $resolvedIsStaff,
            'manual_discount'  => $manualDiscount,
            'booking_quote_id' => $bookingQuoteId,
            'draft_id'         => $draftId,
            'quote_meta'       => $quoteMeta,
        ];
    }

    public static function isActiveQuoteSyncStatus(string $status): bool
    {
        return in_array($status, self::ACTIVE_QUOTE_SYNC_STATUSES, true);
    }

    /**
     * Find the active (non-cancelled, non-draft, non-no_show) order linked to `$quoteId`.
     */
    public static function findActivePayableOrderInRepo(OrderRepository $orderRepo, int $quoteId): ?array
    {
        if ($quoteId <= 0) {
            return null;
        }

        $candidate = $orderRepo->findActiveByBookingQuoteId($quoteId);
        if ($candidate === null) {
            return null;
        }
        if (self::isActiveQuoteSyncStatus((string) ($candidate['status'] ?? ''))) {
            return $candidate;
        }

        $excludedId = (int) ($candidate['id'] ?? 0);
        if ($excludedId > 0) {
            $next = $orderRepo->findActiveByBookingQuoteId($quoteId, $excludedId);
            if ($next !== null && self::isActiveQuoteSyncStatus((string) ($next['status'] ?? ''))) {
                return $next;
            }
        }

        return null;
    }

    /**
     * Credit accepted quote receipts to the active (non-cancelled, non-draft, non-no_show) order
     * linked to `$quoteId` in its own transaction. Idempotent per receipt and capped per order.
     * No linked active order -> no-op.
     *
     * @return array{order_id:?int,credited_amount:int,credited_count:int,auto_confirmed:bool,status:?string,payment_status:?string,paid_amount:int,overflow_amount:int}
     */
    public function syncQuotePaymentsForQuote(int $quoteId, int $actorUserId = 0): array
    {
        $noop = [
            'order_id'        => null,
            'credited_amount' => 0,
            'credited_count'  => 0,
            'auto_confirmed'  => false,
            'status'          => null,
            'payment_status'  => null,
            'paid_amount'     => 0,
            'overflow_amount' => 0,
        ];
        if ($quoteId <= 0) {
            return $noop;
        }

        $candidate = self::findActivePayableOrderInRepo($this->orderRepo, $quoteId);
        if ($candidate === null) {
            return $noop;
        }
        $orderId = (int) ($candidate['id'] ?? 0);
        if ($orderId <= 0) {
            return $noop;
        }

        global $wpdb;
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new \RuntimeException('Could not start quote payment sync transaction');
        }

        try {
            $locked = $this->orderRepo->findForUpdate($orderId);
            if (
                $locked === null
                || (int) ($locked['booking_quote_id'] ?? 0) !== $quoteId
                || !self::isActiveQuoteSyncStatus((string) ($locked['status'] ?? ''))
            ) {
                $wpdb->query('COMMIT');
                return $noop;
            }

            $beforeStatus    = (string) ($locked['status'] ?? 'pending');
            $beforePaid      = max(0, (int) ($locked['paid_amount'] ?? 0));
            $beforePayStatus = (string) ($locked['payment_status'] ?? 'pending');
            $draftMeta       = is_array($locked['draft_payload'] ?? null) ? $locked['draft_payload'] : [];

            $transfer = $this->creditQuotePaymentsInTx(
                $orderId,
                $quoteId,
                $draftMeta,
                $actorUserId,
            );

            if ($transfer['credited_amount'] > 0) {
                $this->activityRepo->create([
                    'actor_user_id' => $actorUserId,
                    'entity_type'   => 'order',
                    'entity_id'     => $orderId,
                    'action'        => 'quote_payment_synced',
                    'before_json'   => [
                        'status'         => $beforeStatus,
                        'paid_amount'    => $beforePaid,
                        'payment_status' => $beforePayStatus,
                    ],
                    'after_json'    => [
                        'status'                   => $transfer['status'],
                        'paid_amount'              => $transfer['paid_amount'],
                        'payment_status'           => $transfer['payment_status'],
                        'booking_quote_id'         => $quoteId,
                        'quote_transferred_amount' => $transfer['credited_amount'],
                        'quote_transferred_count'  => $transfer['credited_count'],
                    ],
                ]);
            }

            if ($wpdb->query('COMMIT') === false) {
                throw new \RuntimeException('Could not commit quote payment sync transaction');
            }
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        // Sau commit: tiền đã ghi sổ — lỗi của listener phía sau không được làm caller tưởng sync thất bại.
        if (!empty($transfer['auto_confirmed']) && function_exists('do_action')) {
            try {
                $updatedOrder = $this->orderRepo->find($orderId);
                do_action(HookRegistry::ORDER_CONFIRMED, $orderId, $updatedOrder);
            } catch (\Throwable $e) {
                error_log(sprintf('[vie] ORDER_CONFIRMED listener failed after quote sync for order #%d: %s', $orderId, $e->getMessage()));
            }
        }
        $this->fireQuoteOverflowAlerts($orderId, $transfer['overflows']);

        return [
            'order_id'        => $orderId,
            'credited_amount' => $transfer['credited_amount'],
            'credited_count'  => $transfer['credited_count'],
            'auto_confirmed'  => $transfer['auto_confirmed'],
            'status'          => $transfer['status'],
            'payment_status'  => $transfer['payment_status'],
            'paid_amount'     => $transfer['paid_amount'],
            'overflow_amount' => array_sum(array_map(
                static fn(array $ov): int => (int) ($ov['overflow_amount'] ?? 0),
                $transfer['overflows'],
            )),
        ];
    }

    /**
     * Credit accepted receipts from a linked booking quote into the order payment ledger inside an active TX.
     *
     * - Idempotent per `receipt_id` via `(gateway = 'quote_transfer', transaction_id = 'quote_receipt:<id>')`
     *   (or `'quote_paid:<quote_id>'` when only aggregate `quote_paid_amount` exists).
     * - Never collides with SePay replay checks on `gateway = 'sepay'`.
     * - Appends an internal admin note on `vie_order.internal_note` and does NOT fire `PAYMENT_LOGGED`
     *   so customers are never re-sent "paid" emails for internal quote-to-order transfers.
     *
     * - Money the quote received beyond the order's remaining due is NOT credited: it is logged once per
     *   ledger key (`quote_payment_overflow` activity + internal note) and returned in `overflows` so the
     *   caller fires `PAYMENT_NEEDS_REVIEW` after commit (admin alert, manual refund/reconciliation).
     *
     * @return array{credited_amount:int,credited_count:int,auto_confirmed:bool,status:string,payment_status:string,paid_amount:int,overflows:list<array<string,mixed>>}
     */
    private function creditQuotePaymentsInTx(
        int $orderId,
        int $quoteId,
        array $draftMeta,
        int $actorUserId,
    ): array {
        $currentOrder = $this->orderRepo->find($orderId) ?? [];
        $summary = [
            'credited_amount' => 0,
            'credited_count'  => 0,
            'auto_confirmed'  => false,
            'status'          => (string) ($currentOrder['status'] ?? 'pending'),
            'payment_status'  => (string) ($currentOrder['payment_status'] ?? 'pending'),
            'paid_amount'     => max(0, (int) ($currentOrder['paid_amount'] ?? 0)),
            // Tiền báo giá đã thu nhưng KHÔNG ghi được vào sổ đơn vì đơn đã đủ tiền / tổng đơn thấp hơn
            // (chuyển sang đối soát thủ công; caller fire PAYMENT_NEEDS_REVIEW sau commit).
            'overflows'       => [],
        ];

        if ($quoteId <= 0) {
            return $summary;
        }

        $quoteRow   = $this->findBookingQuoteSafe($quoteId);
        $dbReceipts = $this->loadAcceptedQuoteReceiptsSafe($quoteId);
        $quoteCode  = trim((string) ($quoteRow['code'] ?? $draftMeta['quote_code'] ?? ''));

        // Chỉ tin dữ liệu server (biên nhận accepted trong DB, hoặc paid_amount của báo giá).
        // draft_payload do client gửi (quote_receipts / quote_paid_amount) KHÔNG được dùng để ghi tiền.
        $receiptsToCredit = [];
        $dbReceiptSum     = 0;
        foreach ($dbReceipts as $rcpt) {
            $amt = (int) ($rcpt['received_amount'] ?? 0);
            if ($amt <= 0) {
                continue;
            }
            $dbReceiptSum      += $amt;
            $receiptsToCredit[] = [
                'receipt_id'     => (int) ($rcpt['id'] ?? 0),
                'transaction_id' => trim((string) ($rcpt['transaction_id'] ?? '')),
                'invoice'        => trim((string) ($rcpt['invoice'] ?? '')),
                'amount'         => $amt,
                'paid_at'        => $this->normalizeReceiptPaidAt($rcpt['paid_at'] ?? null),
            ];
        }
        $quotePaid = $quoteRow !== null ? max(0, (int) ($quoteRow['paid_amount'] ?? 0)) : 0;
        if ($receiptsToCredit === [] && $quotePaid > 0) {
            $receiptsToCredit[] = [
                'receipt_id'     => 0,
                'transaction_id' => '',
                'invoice'        => '',
                'amount'         => $quotePaid,
                'paid_at'        => $this->normalizeReceiptPaidAt($quoteRow['updated_at'] ?? null),
            ];
        }

        if ($receiptsToCredit === []) {
            return $summary;
        }

        // Trần kết chuyển: tổng đã ghi 'quote_transfer' cho đơn không bao giờ vượt số tiền báo giá đã thu
        // (chặn cộng trùng khi lần trước kết chuyển gộp 'quote_paid:<id>' rồi lần sau đọc được biên nhận lẻ).
        $creditCap       = max($quotePaid, $dbReceiptSum);
        $alreadyCredited = $this->sumQuoteTransferCredits($orderId);

        $quoteLabel   = $quoteCode !== '' ? $quoteCode : ('#' . $quoteId);
        $orderTotal   = max(0, (int) ($currentOrder['total'] ?? 0));
        $runningPaid  = $summary['paid_amount'];
        $flaggedKeys  = null; // lazy: ledger keys đã chuyển đối soát (vượt số phải thu) của đơn này
        $overflowNote = [];

        foreach ($receiptsToCredit as $rcpt) {
            $rawAmount = (int) $rcpt['amount'];
            $receiptId = (int) $rcpt['receipt_id'];
            if ($rawAmount <= 0) {
                continue;
            }

            $ledgerTxId = $receiptId > 0
                ? ('quote_receipt:' . $receiptId)
                : ('quote_paid:' . $quoteId);

            if ($this->hasQuoteTransferTransaction($ledgerTxId)) {
                // Biên nhận này đã được kết chuyển vào sổ thanh toán → bỏ qua (idempotent).
                continue;
            }

            $flaggedKeys ??= $this->loadQuoteOverflowKeys($orderId);
            if (isset($flaggedKeys[$ledgerTxId])) {
                // Biên nhận đã chuyển đối soát thủ công vì vượt số phải thu → không tự ghi lại (tránh ghi trùng
                // nếu admin đã xử lý tay), không báo lại.
                continue;
            }

            $remainingQuoteCap = max(0, $creditCap - $alreadyCredited);
            $remainingOrderDue = max(0, $orderTotal - $runningPaid);
            $quoteCapped       = min($rawAmount, $remainingQuoteCap);
            $amount            = min($quoteCapped, $remainingOrderDue);
            $overflow          = max(0, $quoteCapped - max(0, $amount));
            if ($overflow > 0) {
                // Khách trả qua báo giá nhiều hơn số đơn còn phải thu (đơn đã đủ tiền / tổng đơn thấp hơn báo giá):
                // KHÔNG im lặng bỏ qua — ghi nhật ký + ghi chú nội bộ trong TX, caller báo admin sau commit.
                $overflowEntry = [
                    'ledger_key'       => $ledgerTxId,
                    'receipt_id'       => $receiptId > 0 ? $receiptId : null,
                    'booking_quote_id' => $quoteId,
                    'quote_code'       => $quoteCode !== '' ? $quoteCode : null,
                    'received_amount'  => $rawAmount,
                    'credited_amount'  => max(0, $amount),
                    'overflow_amount'  => $overflow,
                    'order_total'      => $orderTotal,
                    'paid_before'      => $runningPaid,
                    'transaction_id'   => $rcpt['transaction_id'] !== '' ? $rcpt['transaction_id'] : null,
                    'invoice'          => $rcpt['invoice'] !== '' ? $rcpt['invoice'] : null,
                    'paid_at'          => $rcpt['paid_at'],
                ];
                $this->activityRepo->create([
                    'actor_user_id' => $actorUserId,
                    'entity_type'   => 'order',
                    'entity_id'     => $orderId,
                    'action'        => 'quote_payment_overflow',
                    'before_json'   => null,
                    'after_json'    => $overflowEntry,
                ]);
                $flaggedKeys[$ledgerTxId] = true;
                $summary['overflows'][]   = $overflowEntry;
                $overflowNote[]           = sprintf(
                    '[Cần đối soát] Báo giá %s đã thu %s%s nhưng đơn chỉ còn phải thu %s: %s CHƯA ghi vào sổ đơn — kiểm tra hoàn tiền/xử lý thủ công.',
                    $quoteLabel,
                    Money::vnd($rawAmount),
                    $receiptId > 0 ? ' (biên nhận #' . $receiptId . ')' : '',
                    Money::vnd($remainingOrderDue),
                    Money::vnd($overflow)
                );
            }
            if ($amount <= 0) {
                // Đã chạm trần kết chuyển của báo giá hoặc số tiền còn phải thu của đơn → không ghi sổ.
                continue;
            }

            $type    = ($orderTotal > 0 && ($runningPaid + $amount) < $orderTotal) ? 'deposit' : 'payment';
            $details = [];
            if ($receiptId > 0) {
                $details[] = 'biên nhận #' . $receiptId;
            }
            if ($rcpt['transaction_id'] !== '') {
                $details[] = 'GD SePay ' . $rcpt['transaction_id'];
            }
            if ($rcpt['invoice'] !== '') {
                $details[] = 'mã ' . $rcpt['invoice'];
            }
            if ($amount < $rawAmount) {
                $details[] = 'giới hạn kết chuyển ' . Money::vnd($amount) . '/' . Money::vnd($rawAmount);
            }
            $note = sprintf(
                '[Nội bộ] Kết chuyển từ báo giá %s%s',
                $quoteLabel,
                $details !== [] ? ' (' . implode(', ', $details) . ')' : ''
            );

            $paymentReq = new PaymentRequest(
                orderId:        $orderId,
                type:           $type,
                amount:         $amount,
                method:         'bank_transfer',
                gateway:        'quote_transfer',
                transactionId:  $ledgerTxId,
                note:           $note,
                paidAt:         $rcpt['paid_at'] ?? current_time('mysql'),
                createdBy:      $actorUserId > 0 ? $actorUserId : null,
                rawPayload:     [
                    'source'               => 'booking_quote',
                    'booking_quote_id'     => $quoteId,
                    'quote_code'           => $quoteCode !== '' ? $quoteCode : null,
                    'receipt_id'           => $receiptId > 0 ? $receiptId : null,
                    'sepay_transaction_id' => $rcpt['transaction_id'] !== '' ? $rcpt['transaction_id'] : null,
                    'invoice'              => $rcpt['invoice'] !== '' ? $rcpt['invoice'] : null,
                ],
                webhookEventId: null,
            );

            try {
                $res = $this->paymentLedger->recordInTx($paymentReq, true);
            } catch (IdempotencyConflictException) {
                // Receipt already credited to ledger — idempotent no-op.
                continue;
            }

            $alreadyCredited             += $amount;
            $runningPaid                  = (int) ($res['paid_amount'] ?? ($runningPaid + $amount));
            $summary['credited_amount']  += $amount;
            $summary['credited_count']++;
            $summary['paid_amount']       = $runningPaid;
            $summary['payment_status']    = (string) ($res['payment_status'] ?? $summary['payment_status']);
            $summary['status']            = (string) ($res['order']['status'] ?? $summary['status']);
            if (!empty($res['auto_confirmed'])) {
                $summary['auto_confirmed'] = true;
            }
        }

        if ($summary['credited_amount'] > 0 || $overflowNote !== []) {
            $latestOrder = $this->orderRepo->find($orderId);
            if ($latestOrder !== null) {
                $existingInternal = trim((string) ($latestOrder['internal_note'] ?? ''));
                $noteLines        = [];
                if ($summary['credited_amount'] > 0) {
                    $noteLines[] = sprintf(
                        '[Hệ thống] Đã kết chuyển %s (%d biên nhận) từ báo giá %s vào sổ thanh toán đơn hàng.',
                        Money::vnd($summary['credited_amount']),
                        $summary['credited_count'],
                        $quoteLabel
                    );
                }
                $adminNoteLine    = implode("\n", array_merge($noteLines, $overflowNote));
                $updatedInternal  = $existingInternal !== ''
                    ? ($existingInternal . "\n" . $adminNoteLine)
                    : $adminNoteLine;
                $patched          = $this->orderRepo->update($orderId, ['internal_note' => $updatedInternal]);
                $summary['status']         = (string) ($patched['status'] ?? $summary['status']);
                $summary['payment_status'] = (string) ($patched['payment_status'] ?? $summary['payment_status']);
                $summary['paid_amount']    = max(0, (int) ($patched['paid_amount'] ?? $summary['paid_amount']));
            }
        }

        return $summary;
    }

    /**
     * Ledger keys (`quote_receipt:<id>` / `quote_paid:<quoteId>`) đã được chuyển đối soát thủ công vì vượt
     * số tiền còn phải thu của đơn (activity log append-only `quote_payment_overflow`).
     *
     * @return array<string,true>
     */
    private function loadQuoteOverflowKeys(int $orderId): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'vie_activity_log';
        $rows  = $wpdb->get_results($wpdb->prepare(
            "SELECT after_json FROM {$table} WHERE entity_type = %s AND entity_id = %d AND action = %s",
            'order',
            $orderId,
            'quote_payment_overflow'
        ), ARRAY_A);
        $keys = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $json    = is_array($row) ? ($row['after_json'] ?? null) : null;
            $decoded = is_string($json) ? json_decode($json, true) : (is_array($json) ? $json : null);
            $key     = is_array($decoded) ? trim((string) ($decoded['ledger_key'] ?? '')) : '';
            if ($key !== '') {
                $keys[$key] = true;
            }
        }
        return $keys;
    }

    /**
     * Báo admin (sau commit) các khoản tiền báo giá vượt số phải thu của đơn — đã ghi nhật ký trong TX.
     *
     * @param list<array<string,mixed>> $overflows
     */
    private function fireQuoteOverflowAlerts(int $orderId, array $overflows): void
    {
        if ($overflows === [] || !function_exists('do_action')) {
            return;
        }
        $order     = $this->orderRepo->find($orderId) ?? [];
        $orderCode = trim((string) ($order['code'] ?? ''));
        foreach ($overflows as $ov) {
            $quoteLabel = (string) ($ov['quote_code'] ?? '') !== ''
                ? (string) $ov['quote_code']
                : ('#' . (int) ($ov['booking_quote_id'] ?? 0));
            try {
                do_action(HookRegistry::PAYMENT_NEEDS_REVIEW, [
                    'source'           => 'order',
                    'reason'           => 'amount_mismatch',
                    'amount'           => (int) ($ov['overflow_amount'] ?? 0),
                    'memo'             => sprintf(
                        'Báo giá %s thu %s, đơn chỉ còn phải thu %s; %s chưa ghi vào sổ đơn (cần hoàn tiền/xử lý thủ công).',
                        $quoteLabel,
                        Money::vnd((int) ($ov['received_amount'] ?? 0)),
                        Money::vnd(max(0, (int) ($ov['order_total'] ?? 0) - (int) ($ov['paid_before'] ?? 0))),
                        Money::vnd((int) ($ov['overflow_amount'] ?? 0))
                    ),
                    'reference_id'     => (string) ($ov['ledger_key'] ?? ''),
                    'code'             => $orderCode,
                    'matched_id'       => $orderId,
                    'matched_code'     => $orderCode,
                    'transaction_id'   => (string) ($ov['transaction_id'] ?? ''),
                    'received_at'      => (string) ($ov['paid_at'] ?? current_time('mysql')),
                    'webhook_event_id' => null,
                ]);
            } catch (\Throwable $e) {
                error_log(sprintf('[vie] quote overflow alert failed for order #%d: %s', $orderId, $e->getMessage()));
            }
        }
    }

    /** Tổng tiền đã kết chuyển từ báo giá vào sổ của đơn (gateway = 'quote_transfer'). */
    private function sumQuoteTransferCredits(int $orderId): int
    {
        global $wpdb;
        $table = $wpdb->prefix . 'vie_payment_log';
        $sum   = $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM {$table}
              WHERE order_id = %d AND gateway = %s AND type IN ('deposit','payment')",
            $orderId,
            'quote_transfer'
        ));
        return max(0, (int) $sum);
    }

    private function hasQuoteTransferTransaction(string $ledgerTxId): bool
    {
        global $wpdb;
        $table = $wpdb->prefix . 'vie_payment_log';
        $found = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE gateway = %s AND transaction_id = %s LIMIT 1",
            'quote_transfer',
            $ledgerTxId
        ));
        return $found !== null;
    }

    private function normalizeReceiptPaidAt(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $trimmed) === 1) {
            return $trimmed;
        }
        return null;
    }

    /**
     * Báo giá được phép liên kết với đơn: tồn tại, đang ở trạng thái `published` và người tạo đơn
     * có quyền xem báo giá đó (cùng điều kiện với endpoint order-draft).
     *
     * @throws OrderException
     */
    private function loadLinkableQuote(int $quoteId, bool $forUpdate): array
    {
        $repo  = $this->quoteRepo ?? new BookingQuoteRepository();
        $quote = $forUpdate ? $repo->lockForUpdate($quoteId) : $repo->find($quoteId);
        if ($quote === null) {
            throw new OrderException('Báo giá liên kết không tồn tại');
        }
        if ((string) ($quote['status'] ?? '') !== 'published') {
            throw new OrderException('Báo giá liên kết chưa phát hành hoặc đã bị thu hồi, không thể tạo đơn');
        }
        $actorId = (int) (get_current_user_id() ?: 0);
        if ($actorId > 0 && !$repo->canUserAccess($actorId, $quote)) {
            throw new OrderException('Bạn không có quyền tạo đơn từ báo giá này');
        }
        return $quote;
    }

    private function findBookingQuoteSafe(int $quoteId): ?array
    {
        if ($quoteId <= 0) {
            return null;
        }
        global $wpdb;
        $prevSuppress = method_exists($wpdb, 'suppress_errors') ? $wpdb->suppress_errors(true) : false;
        $savedError   = (string) ($wpdb->last_error ?? '');
        try {
            $repo = $this->quoteRepo ?? (class_exists(BookingQuoteRepository::class) ? new BookingQuoteRepository() : null);
            if ($repo === null) {
                return null;
            }
            $row = $repo->find($quoteId);
            if ((string) ($wpdb->last_error ?? '') !== '') {
                $wpdb->last_error = $savedError;
                return null;
            }
            return is_array($row) ? $row : null;
        } catch (\Throwable) {
            $wpdb->last_error = $savedError;
            return null;
        } finally {
            if (method_exists($wpdb, 'suppress_errors')) {
                $wpdb->suppress_errors($prevSuppress);
            }
        }
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function loadAcceptedQuoteReceiptsSafe(int $quoteId): array
    {
        if ($quoteId <= 0) {
            return [];
        }
        global $wpdb;
        $prevSuppress = method_exists($wpdb, 'suppress_errors') ? $wpdb->suppress_errors(true) : false;
        $savedError   = (string) ($wpdb->last_error ?? '');
        try {
            $repo = $this->quotePaymentRepo ?? (class_exists(BookingQuotePaymentRepository::class) ? new BookingQuotePaymentRepository() : null);
            if ($repo === null) {
                return [];
            }
            $rows = $repo->acceptedReceipts($quoteId);
            return is_array($rows) ? $rows : [];
        } catch (\Throwable) {
            $wpdb->last_error = $savedError;
            return [];
        } finally {
            if (method_exists($wpdb, 'suppress_errors')) {
                $wpdb->suppress_errors($prevSuppress);
            }
        }
    }

    private function loadItems(int $orderId): array
    {
        $result = $this->itemRepo->all([
            'order_id' => $orderId,
            'per_page' => 100,
        ]);
        $items = $result['data'] ?? [];

        $hotelNames = [];
        foreach ($items as &$item) {
            $hotelId = (int) ($item['hotel_id'] ?? 0);
            if ($hotelId > 0 && !array_key_exists($hotelId, $hotelNames)) {
                $hotel = $this->hotelRepo->find($hotelId);
                $hotelNames[$hotelId] = (string) ($hotel['name'] ?? '');
            }
            $item['hotel_name'] = $hotelNames[$hotelId] ?? '';
            $item['name'] = html_entity_decode((string) ($item['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        unset($item);

        return $items;
    }

    private function loadPayments(int $orderId): array
    {
        $result = $this->paymentRepo->all([
            'order_id' => $orderId,
            'per_page' => 100,
        ]);
        return $result['data'] ?? [];
    }

    /**
     * Returns: [room_id => [date => numRoomsNeeded]]
     */
    private function collectStockTargets(array $itemQuotes): array
    {
        $targets = [];
        foreach ($itemQuotes as $iq) {
            $r     = $iq['request'];
            $bd    = $iq['breakdown'];
            $dates = $this->dateRange($r->checkin, $r->checkout);
            foreach ($dates as $d) {
                $targets[$r->roomId][$d] = ($targets[$r->roomId][$d] ?? 0) + $bd->numRooms;
            }
        }
        return $targets;
    }

    /**
     * @return string[] unavailable dates
     */
    private function checkAndLockStock(array $targets): array
    {
        if ($targets === []) {
            return [];
        }

        global $wpdb;
        $table = $wpdb->prefix . 'vie_room_price';

        $unavailable = [];
        foreach ($targets as $roomId => $dateMap) {
            $dates        = array_keys($dateMap);
            $placeholders = implode(',', array_fill(0, count($dates), '%s'));
            $params       = array_merge([(int) $roomId], $dates);
            $sql = $wpdb->prepare(
                "SELECT date, stock, is_active FROM {$table} WHERE room_id = %d AND date IN ({$placeholders}) FOR UPDATE",
                ...$params
            );
            $rows = $wpdb->get_results($sql, ARRAY_A) ?: [];
            $found = [];
            foreach ($rows as $row) {
                $found[$row['date']] = $row;
            }
            foreach ($dateMap as $date => $needed) {
                $row = $found[$date] ?? null;
                if ($row === null || (int) $row['is_active'] !== 1 || (int) $row['stock'] < $needed) {
                    $unavailable[] = (string) $date;
                }
            }
        }

        return array_values(array_unique($unavailable));
    }

    /**
     * @throws StockUnavailableException
     */
    private function decrementStock(array $targets): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'vie_room_price';

        foreach ($targets as $roomId => $dateMap) {
            foreach ($dateMap as $date => $needed) {
                $needed   = (int) $needed;
                $rid      = (int) $roomId;
                $d        = (string) $date;
                $affected = $wpdb->query($wpdb->prepare(
                    "UPDATE {$table}
                        SET stock = stock - %d, updated_at = %s
                      WHERE room_id = %d
                        AND date = %s
                        AND is_active = 1
                        AND stock >= %d",
                    $needed,
                    current_time('mysql'),
                    $rid,
                    $d,
                    $needed
                ));
                if ($affected === false) {
                    throw new \RuntimeException('Stock decrement SQL failed: ' . $wpdb->last_error);
                }
                if ((int) $affected !== 1) {
                    throw new StockUnavailableException(
                        [$d],
                        sprintf('Phòng không đủ tồn kho cho ngày %s.', $d)
                    );
                }
            }
        }
    }

    private function restoreStock(array $items, ?string $minDate = null): void
    {
        global $wpdb;
        $tablePrice = $wpdb->prefix . 'vie_room_price';

        foreach ($items as $item) {
            if (($item['status'] ?? 'active') !== 'active') {
                continue;
            }
            $snapshot       = is_array($item['pricing_snapshot'] ?? null) ? $item['pricing_snapshot'] : [];
            $roomsAllocated = max(1, (int) ($snapshot['num_rooms'] ?? $item['quantity'] ?? 1));
            $nights         = $this->dateRange((string) $item['checkin'], (string) $item['checkout']);
            if ($minDate !== null) {
                $nights = array_values(array_filter($nights, static fn(string $d): bool => $d >= $minDate));
            }
            if ($nights === []) {
                continue;
            }

            $placeholders = implode(',', array_fill(0, count($nights), '%s'));
            $params       = array_merge([$roomsAllocated, (int) $item['room_id']], $nights);
            $sql          = $wpdb->prepare(
                "UPDATE {$tablePrice} SET stock = stock + %d WHERE room_id = %d AND date IN ({$placeholders})",
                ...$params
            );
            $wpdb->query($sql);
        }
    }

    /**
     * @return string[] dates in [checkin, checkout)
     */
    private function dateRange(string $checkin, string $checkout): array
    {
        $dates  = [];
        $cursor = new \DateTimeImmutable($checkin);
        $end    = new \DateTimeImmutable($checkout);
        while ($cursor < $end) {
            $dates[] = $cursor->format('Y-m-d');
            $cursor  = $cursor->modify('+1 day');
        }
        return $dates;
    }

    private function derivePaymentStatus(int $paid, int $total): string
    {
        if ($total <= 0)     { return 'paid'; }
        if ($paid <= 0)      { return 'pending'; }
        if ($paid >= $total) { return 'paid'; }
        return 'partial';
    }
}
