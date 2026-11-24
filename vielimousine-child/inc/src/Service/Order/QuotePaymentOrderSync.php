<?php
declare(strict_types=1);

namespace Vie\Service\Order;

use Vie\Container;
use Vie\Repository\BookingQuoteRepository;
use Vie\Repository\OrderRepository;
use Vie\Service\HookRegistry;

/**
 * Listens to post-commit booking-quote payment acceptance (`vie_quote_payment_received`)
 * and credits accepted quote receipts into the active order linked via `booking_quote_id`.
 *
 * Also exposes a lightweight lookup helper for the public quote endpoint to surface
 * `converted_order_code` when a quote has already been converted to an active order.
 */
final class QuotePaymentOrderSync
{
    public function __construct(
        private readonly OrderService $orderService,
    ) {
    }

    public static function register(): void
    {
        if (!function_exists('add_action')) {
            return;
        }
        add_action(
            HookRegistry::QUOTE_PAYMENT_RECEIVED,
            [self::class, 'handleQuotePaymentReceived'],
            10,
            3,
        );
    }

    public static function handleQuotePaymentReceived(
        mixed $quoteId = 0,
        mixed $payment = null,
        mixed $quote = null,
    ): void {
        $resolvedQuoteId = is_int($quoteId) ? $quoteId : (is_numeric($quoteId) ? (int) $quoteId : 0);
        if ($resolvedQuoteId <= 0) {
            return;
        }

        try {
            /** @var self $sync */
            $sync = Container::get(self::class);
            $sync->onQuotePaymentReceived(
                $resolvedQuoteId,
                is_array($payment) ? $payment : null,
                is_array($quote) ? $quote : null,
            );
        } catch (\Throwable $e) {
            error_log(sprintf(
                '[vie] QuotePaymentOrderSync failed for quote #%d: %s',
                $resolvedQuoteId,
                $e->getMessage(),
            ));
            // Tiền đã được báo giá ghi nhận (đã commit) nhưng chưa kết chuyển được vào đơn: không để mất dấu,
            // báo admin đối soát. Không ném lỗi để webhook response và mail quote_paid vẫn chạy bình thường.
            self::alertSyncFailure($resolvedQuoteId, is_array($payment) ? $payment : [], is_array($quote) ? $quote : []);
        }
    }

    /**
     * @param array<string,mixed> $payment
     * @param array<string,mixed> $quote
     */
    private static function alertSyncFailure(int $quoteId, array $payment, array $quote): void
    {
        if (!function_exists('do_action')) {
            return;
        }
        try {
            $receiptId = (int) ($payment['id'] ?? 0);
            $quoteCode = trim((string) ($quote['code'] ?? ''));
            do_action(HookRegistry::PAYMENT_NEEDS_REVIEW, [
                'source'           => 'quote',
                'reason'           => 'review_required',
                'amount'           => max(0, (int) ($payment['received_amount'] ?? $payment['amount'] ?? 0)),
                'memo'             => 'Báo giá đã nhận tiền nhưng chưa kết chuyển được vào đơn hàng liên kết — cần ghi nhận thủ công.',
                'reference_id'     => $receiptId > 0 ? ('quote_receipt:' . $receiptId) : ('quote_paid:' . $quoteId),
                'code'             => trim((string) ($payment['invoice'] ?? '')),
                'matched_id'       => $quoteId,
                'matched_code'     => $quoteCode,
                'transaction_id'   => trim((string) ($payment['transaction_id'] ?? '')),
                'received_at'      => (string) ($payment['paid_at'] ?? ''),
                'webhook_event_id' => isset($payment['webhook_event_id']) ? (int) $payment['webhook_event_id'] : null,
            ]);
        } catch (\Throwable $e) {
            error_log(sprintf('[vie] QuotePaymentOrderSync alert failed for quote #%d: %s', $quoteId, $e->getMessage()));
        }
    }

    /**
     * @return array{order_id:?int,credited_amount:int,credited_count:int,auto_confirmed:bool,status:?string,payment_status:?string,paid_amount:int,overflow_amount:int}
     */
    public function onQuotePaymentReceived(
        int $quoteId,
        ?array $payment = null,
        ?array $quote = null,
    ): array {
        unset($payment, $quote);
        return $this->orderService->syncQuotePaymentsForQuote($quoteId, 0);
    }

    /**
     * Return the order code of the active (non-cancelled, non-draft, non-no_show) order
     * converted from the quote identified by `$publicId`, or `null` if none exists.
     */
    public static function findConvertedOrderCodeByPublicId(string $publicId): ?string
    {
        $normalized = strtolower(trim($publicId));
        if ($normalized === '' || !isset($GLOBALS['wpdb']) || !is_object($GLOBALS['wpdb'])) {
            return null;
        }

        $wpdb         = $GLOBALS['wpdb'];
        $prevSuppress = method_exists($wpdb, 'suppress_errors') ? $wpdb->suppress_errors(true) : false;
        $savedError   = (string) ($wpdb->last_error ?? '');
        try {
            $quoteRepo = self::resolveQuoteRepository();
            $quote     = $quoteRepo->findByPublicId($normalized);
            if ($quote === null || (int) ($quote['id'] ?? 0) <= 0) {
                return null;
            }

            $orderRepo = self::resolveOrderRepository();
            $order     = OrderService::findActivePayableOrderInRepo($orderRepo, (int) $quote['id']);
            if ($order === null) {
                return null;
            }

            $code = trim((string) ($order['code'] ?? ''));
            return $code !== '' ? $code : null;
        } catch (\Throwable) {
            $wpdb->last_error = $savedError;
            return null;
        } finally {
            if (method_exists($wpdb, 'suppress_errors')) {
                $wpdb->suppress_errors($prevSuppress);
            }
        }
    }

    private static function resolveQuoteRepository(): BookingQuoteRepository
    {
        if (class_exists(Container::class)) {
            try {
                $candidate = Container::get(BookingQuoteRepository::class);
                if ($candidate instanceof BookingQuoteRepository) {
                    return $candidate;
                }
            } catch (\Throwable) {
            }
        }
        return new BookingQuoteRepository();
    }

    private static function resolveOrderRepository(): OrderRepository
    {
        if (class_exists(Container::class)) {
            try {
                $candidate = Container::get(OrderRepository::class);
                if ($candidate instanceof OrderRepository) {
                    return $candidate;
                }
            } catch (\Throwable) {
            }
        }
        return new OrderRepository();
    }
}
