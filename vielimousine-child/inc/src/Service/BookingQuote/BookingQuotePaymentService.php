<?php
declare(strict_types=1);

namespace Vie\Service\BookingQuote;

use Vie\Container;
use Vie\Repository\ActivityLogRepository;
use Vie\Repository\BookingQuotePaymentRepository;
use Vie\Repository\BookingQuoteRepository;
use Vie\Repository\OrderRepository;
use Vie\Repository\RepositoryException;
use Vie\Service\HookRegistry;
use Vie\Service\Order\OrderService;
use Vie\Service\Payment\BankTransferInstructions;
use Vie\Service\Settings\InvoiceSettings;

if (!class_exists(HookRegistry::class)) {
    require_once dirname(__DIR__) . '/HookRegistry.php';
}

/**
 * Creates immutable quote-payment intents and reconciles authenticated SePay
 * bank-account Webhooks. A paid quotation is still only a quotation: this
 * service deliberately never creates/confirms an order or reserves stock.
 */
final class BookingQuotePaymentService
{
    private const MAX_AMOUNT = 999999999999;

    public function __construct(
        private readonly BankTransferInstructions $transferInstructions,
        private readonly InvoiceSettings $invoiceSettings,
        private readonly BookingQuoteRepository $quoteRepo,
        private readonly BookingQuotePaymentRepository $paymentRepo,
        private readonly BookingQuotePolicy $policy,
        private readonly ?ActivityLogRepository $activityLog = null,
        private readonly ?OrderRepository $orderRepo = null,
    ) {
    }

    /**
     * @return array{amount:int,purpose:string,transfer:array}
     */
    public function checkout(string $publicId): array
    {
        if (!$this->transferInstructions->isConfigured()) {
            throw new BookingQuoteException('Thông tin nhận chuyển khoản chưa được cấu hình.', 'bank_unconfigured', 503);
        }

        global $wpdb;
        try {
            $this->beginTransaction();
            // All financial paths lock the quote before an intent.
            $quote = $this->quoteRepo->lockForUpdateByPublicId($publicId);
            if ($quote === null) {
                throw new BookingQuoteException('Không tìm thấy báo giá.', 'not_found', 404);
            }
            if (!$this->policy->canCheckout($quote)) {
                throw new BookingQuoteException(
                    'Báo giá hiện không thể thanh toán.',
                    'checkout_unavailable',
                    409,
                );
            }

            $activeOrder = $this->findActivePayableOrder((int) ($quote['id'] ?? 0));
            $amount      = $this->policy->dueAmount($quote, $activeOrder);
            if ($activeOrder !== null && $amount <= 0) {
                $orderCode = trim((string) ($activeOrder['code'] ?? ''));
                $message   = $orderCode !== ''
                    ? sprintf('Báo giá đã chuyển thành đơn hàng %s và đã hoàn tất thanh toán.', $orderCode)
                    : 'Báo giá đã chuyển thành đơn hàng và đã hoàn tất thanh toán.';
                throw new BookingQuoteException($message, 'converted_order_settled', 409);
            }
            if ($amount <= 0 || $amount > self::MAX_AMOUNT) {
                throw new BookingQuoteException('Số tiền thanh toán không hợp lệ.', 'invalid_amount', 409);
            }
            $purpose = (int) ($quote['paid_amount'] ?? 0) > 0 ? 'balance' : 'deposit';

            $intent = $this->paymentRepo->findPending((int) $quote['id'], $purpose, $amount);
            if ($intent === null) {
                $intent = $this->createIntent((int) $quote['id'], $purpose, $amount);
            }

            $transfer = $this->transferInstructions->build((int) $intent['expected_amount'], (string) $intent['invoice']);
            $this->commitTransaction();
        } catch (BookingQuoteException $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw new BookingQuoteException(
                'Không thể khởi tạo thanh toán. Vui lòng thử lại.',
                'payment_storage_error',
                500,
                null,
                $e,
            );
        }

        return [
            'amount'   => (int) $intent['expected_amount'],
            'purpose'  => (string) $intent['purpose'],
            'transfer' => $transfer,
        ];
    }

    private function findActivePayableOrder(int $quoteId): ?array
    {
        if ($quoteId <= 0) {
            return null;
        }

        $repo = $this->orderRepo;
        if ($repo === null) {
            $wpdb = $GLOBALS['wpdb'] ?? null;
            if (!is_object($wpdb) || !method_exists($wpdb, 'get_row') || !method_exists($wpdb, 'prepare')) {
                return null;
            }
            if (class_exists(Container::class)) {
                try {
                    $candidate = Container::get(OrderRepository::class);
                    if ($candidate instanceof OrderRepository) {
                        $repo = $candidate;
                    }
                } catch (\Throwable) {
                }
            }
            if ($repo === null && class_exists(OrderRepository::class)) {
                $repo = new OrderRepository();
            }
        }
        if ($repo === null) {
            return null;
        }

        $wpdb         = $GLOBALS['wpdb'] ?? null;
        $hasSuppress  = is_object($wpdb) && method_exists($wpdb, 'suppress_errors');
        $prevSuppress = $hasSuppress ? $wpdb->suppress_errors(true) : false;
        $savedError   = is_object($wpdb) && property_exists($wpdb, 'last_error') ? (string) $wpdb->last_error : '';
        try {
            if (class_exists(OrderService::class)) {
                return OrderService::findActivePayableOrderInRepo($repo, $quoteId);
            }
            $activeStatuses = ['pending', 'confirmed', 'completed'];
            $candidate      = $repo->findActiveByBookingQuoteId($quoteId);
            if ($candidate === null) {
                return null;
            }
            if (in_array((string) ($candidate['status'] ?? ''), $activeStatuses, true)) {
                return $candidate;
            }
            $excludedId = (int) ($candidate['id'] ?? 0);
            if ($excludedId > 0) {
                $next = $repo->findActiveByBookingQuoteId($quoteId, $excludedId);
                if ($next !== null && in_array((string) ($next['status'] ?? ''), $activeStatuses, true)) {
                    return $next;
                }
            }
            return null;
        } catch (\Throwable) {
            if (is_object($wpdb) && property_exists($wpdb, 'last_error')) {
                $wpdb->last_error = $savedError;
            }
            return null;
        } finally {
            if ($hasSuppress) {
                $wpdb->suppress_errors($prevSuppress);
            }
        }
    }

    /**
     * Extract a canonical VQ<30 uppercase hex> invoice code from a SePay payload.
     * Checks `code` first, then falls back to `content` and `description`
     * (case-insensitive, allowing spaces, hyphens, underscores, or dots as separators).
     */
    public static function extractInvoiceCode(array $payload): ?string
    {
        foreach (['code', 'content', 'description'] as $field) {
            $candidate = self::matchVqCode((string) ($payload[$field] ?? ''));
            if ($candidate !== null) {
                return $candidate;
            }
        }
        return null;
    }

    /** Core flat-event handler. The controller must authenticate the raw body before calling. */
    public function processWebhook(array $payload, ?string $ip = null, ?int $webhookEventId = null): array
    {
        $eventId = trim((string) ($payload['id'] ?? ''));
        $invoice = self::extractInvoiceCode($payload);
        if ($invoice === null) {
            return ['accepted' => false, 'reason' => 'invalid_invoice'];
        }
        if ($eventId === '' || strlen($eventId) > 100) {
            return ['accepted' => false, 'reason' => 'invalid_transaction_id'];
        }
        if (strtolower(trim((string) ($payload['transferType'] ?? ''))) !== 'in') {
            return ['accepted' => true, 'reason' => 'ignored_non_incoming'];
        }

        $transactionId = $eventId;
        $receivedAmount = $this->parseVndAmount($payload['transferAmount'] ?? null);
        $orderAmount = $receivedAmount;
        if ($receivedAmount === null || $receivedAmount <= 0) {
            return ['accepted' => false, 'reason' => 'invalid_amount'];
        }
        $currencyMismatch = false;
        $bank = $this->invoiceSettings->all();
        $account = preg_replace('/\s+/', '', trim((string) ($payload['accountNumber'] ?? '')));
        $configuredAccount = preg_replace('/\s+/', '', (string) $bank['bank_account']);
        if ($account === '' || $configuredAccount === '' || !hash_equals($configuredAccount, $account)) {
            return ['accepted' => true, 'reason' => 'account_mismatch'];
        }

        global $wpdb;
        $inTransaction = false;
        try {
            // Read-only prefetch lets the transaction acquire locks in the global
            // order: quote first, then intent. The row is re-read under lock below.
            $prefetchedIntent = $this->paymentRepo->findByInvoice($invoice);
            if ($prefetchedIntent === null) {
                return ['accepted' => false, 'reason' => 'unknown_invoice'];
            }

            $this->beginTransaction();
            $inTransaction = true;
            $quote = $this->quoteRepo->lockForUpdate((int) $prefetchedIntent['quote_id']);
            if ($quote === null) {
                throw new \RuntimeException('Quote for payment intent no longer exists');
            }
            $intent = $this->paymentRepo->lockByInvoice($invoice);
            if ($intent === null || (int) $intent['quote_id'] !== (int) $quote['id']) {
                throw new \RuntimeException('Payment intent changed while acquiring locks');
            }

            $transactionUsage = $this->paymentRepo->findTransactionUsage($transactionId);
            if ($transactionUsage !== null) {
                $this->commitTransaction();
                $inTransaction = false;
                if ($this->isIdenticalReplay(
                    $transactionUsage,
                    $invoice,
                    $receivedAmount,
                    $orderAmount,
                    'VND',
                )) {
                    return ['accepted' => true, 'reason' => 'duplicate_ignored'];
                }
                return ['accepted' => false, 'reason' => 'transaction_reused'];
            }

            $reviewReason = $this->reviewReason(
                $quote,
                $intent,
                $receivedAmount,
                $orderAmount,
                $currencyMismatch,
            );
            $paidAt = function_exists('current_time') ? current_time('mysql') : date('Y-m-d H:i:s');

            $receipt = $this->paymentRepo->createReceiptChecked([
                'quote_id'        => (int) $quote['id'],
                'intent_id'       => (int) $intent['id'],
                'invoice'         => $invoice,
                'transaction_id'  => $transactionId,
                'received_amount' => $receivedAmount,
                'order_amount'    => $orderAmount,
                'currency'        => 'VND',
                'outcome'         => $reviewReason === null ? 'accepted' : 'review',
                'reason'          => $reviewReason,
                'paid_at'         => $paidAt,
                'webhook_event_id' => $webhookEventId,
            ]);

            if ($reviewReason !== null) {
                // Preserve an already-paid intent when an extra receipt arrives;
                // its original transaction remains authoritative. The extra is
                // retained in the receipt ledger and the quote is flagged.
                if ((string) $intent['status'] === 'pending') {
                    $this->paymentRepo->markReviewChecked(
                        (int) $intent['id'],
                        $transactionId,
                        $receivedAmount,
                        $paidAt,
                        $reviewReason,
                    );
                }
                $updatedQuote = $this->quoteRepo->updateFinancialStateChecked((int) $quote['id'], [
                    'paid_amount'    => (int) ($quote['paid_amount'] ?? 0),
                    'payment_review' => true,
                ]);
                $this->commitTransaction();
                $inTransaction = false;

                $this->logActivity(0, (int) $quote['id'], 'booking_quote_payment_review', null, [
                    'invoice'         => $invoice,
                    'transaction_id'  => $transactionId,
                    'received_amount' => $receivedAmount,
                    'reason'          => $reviewReason,
                    'receipt_id'      => (int) ($receipt['id'] ?? 0),
                ], $ip);

                $this->fireHook(HookRegistry::PAYMENT_NEEDS_REVIEW, [
                    'source'           => 'quote',
                    'reason'           => $reviewReason,
                    'amount'           => $receivedAmount,
                    'memo'             => $this->extractMemo($payload, $invoice),
                    'reference_id'     => $this->extractReference($payload, $invoice),
                    'code'             => $invoice,
                    'matched_id'       => (int) $quote['id'],
                    'matched_code'     => (string) ($updatedQuote['code'] ?? $quote['code'] ?? ''),
                    'transaction_id'   => $transactionId,
                    'received_at'      => $paidAt,
                    'webhook_event_id' => $webhookEventId,
                ]);

                return ['accepted' => true, 'reason' => 'review_required'];
            }

            $this->paymentRepo->markPaidChecked(
                (int) $intent['id'],
                $transactionId,
                $receivedAmount,
                $paidAt,
            );
            // Never increment from payload values. Recompute exclusively from
            // authenticated accepted receipts while relevant rows stay locked.
            $paidAmount = $this->paymentRepo->sumPaid((int) $quote['id']);
            $updatedQuote = $this->quoteRepo->updateFinancialStateChecked((int) $quote['id'], [
                'paid_amount'    => $paidAmount,
                'payment_review' => (bool) ($quote['payment_review'] ?? false),
            ]);
            $this->commitTransaction();
            $inTransaction = false;

            $this->logActivity(0, (int) $quote['id'], 'booking_quote_payment_accepted', null, [
                'invoice'         => $invoice,
                'transaction_id'  => $transactionId,
                'received_amount' => $receivedAmount,
                'paid_amount'     => $paidAmount,
                'receipt_id'      => (int) ($receipt['id'] ?? 0),
            ], $ip);

            $paymentRecord = array_merge($receipt, [
                'amount'          => $receivedAmount,
                'purpose'         => (string) ($intent['purpose'] ?? ''),
                'expected_amount' => (int) ($intent['expected_amount'] ?? $receivedAmount),
                'memo'            => $this->extractMemo($payload, $invoice),
                'reference_id'    => $this->extractReference($payload, $invoice),
            ]);
            $this->fireHook(HookRegistry::QUOTE_PAYMENT_RECEIVED, (int) $quote['id'], $paymentRecord, $updatedQuote);

            return ['accepted' => true, 'reason' => null];
        } catch (\Throwable $e) {
            if ($inTransaction) {
                $wpdb->query('ROLLBACK');
            }

            // A concurrent webhook can win the unique transaction constraint.
            // Resolve that race deterministically instead of asking SePay to
            // retry a notification already stored successfully.
            try {
                $transactionUsage = $this->paymentRepo->findTransactionUsage($transactionId);
                if ($transactionUsage !== null) {
                    if ($this->isIdenticalReplay(
                        $transactionUsage,
                        $invoice,
                        $receivedAmount,
                        $orderAmount,
                        'VND',
                    )) {
                        return ['accepted' => true, 'reason' => 'duplicate_ignored'];
                    }
                    return ['accepted' => false, 'reason' => 'transaction_reused'];
                }
            } catch (\Throwable) {
                // The original storage error remains retryable.
            }

            return ['accepted' => false, 'reason' => 'storage_error', 'retryable' => true];
        }
    }

    /**
     * Reconcile a review receipt on a quote ('accept' or 'dismiss') under the quote lock.
     *
     * @throws BookingQuoteException
     */
    public function resolveReview(int $quoteId, int $receiptId, string $action, int $userId): array
    {
        if ($userId <= 0 || (function_exists('user_can') && !user_can($userId, 'vie_create_booking_quotes'))) {
            throw new BookingQuoteException('Bạn không có quyền xử lý đối soát báo giá.', 'forbidden', 403);
        }
        $normalizedAction = strtolower(trim($action));
        if (!in_array($normalizedAction, ['accept', 'dismiss'], true)) {
            throw new BookingQuoteException('Hành động xử lý đối soát phải là accept hoặc dismiss.', 'validation_error', 422, 'action');
        }
        if ($quoteId <= 0) {
            throw new BookingQuoteException('Không tìm thấy báo giá.', 'not_found', 404);
        }
        if ($receiptId < 0 || ($receiptId === 0 && $normalizedAction !== 'dismiss')) {
            throw new BookingQuoteException('Mã giao dịch đối soát không hợp lệ.', 'validation_error', 422, 'receipt_id');
        }

        global $wpdb;
        $inTransaction = false;
        try {
            $this->beginTransaction();
            $inTransaction = true;

            $quote = $this->quoteRepo->lockForUpdate($quoteId);
            if ($quote === null) {
                throw new BookingQuoteException('Không tìm thấy báo giá.', 'not_found', 404);
            }
            if (method_exists($this->quoteRepo, 'canUserAccess') && !$this->quoteRepo->canUserAccess($userId, $quote)) {
                throw new BookingQuoteException('Bạn không có quyền thao tác báo giá này.', 'forbidden', 403);
            }

            $receipt = null;
            if ($receiptId > 0) {
                $receipt = $this->paymentRepo->lockReceiptForQuote($quoteId, $receiptId);
                if ($receipt === null) {
                    throw new BookingQuoteException('Không tìm thấy giao dịch cần đối soát.', 'receipt_not_found', 404, 'receipt_id');
                }
                if ((string) ($receipt['outcome'] ?? '') !== 'review') {
                    throw new BookingQuoteException('Giao dịch này đã được xử lý trước đó.', 'receipt_already_resolved', 409, 'receipt_id');
                }
                if ($normalizedAction === 'accept') {
                    if ((string) ($quote['status'] ?? '') === 'revoked') {
                        throw new BookingQuoteException(
                            'Báo giá đã thu hồi, không thể chấp nhận thanh toán.',
                            'invalid_quote_state',
                            409,
                        );
                    }
                    $this->paymentRepo->resolveReceiptChecked($receiptId, 'accepted');
                    $this->paymentRepo->resolveIntentFromReviewChecked(
                        (int) $receipt['intent_id'],
                        (string) $receipt['transaction_id'],
                        'paid',
                    );
                } else {
                    $this->paymentRepo->resolveReceiptChecked($receiptId, 'dismissed');
                    $this->paymentRepo->resolveIntentFromReviewChecked(
                        (int) $receipt['intent_id'],
                        (string) $receipt['transaction_id'],
                        'dismissed',
                    );
                }
            } else {
                if ($this->paymentRepo->hasUnresolvedReviews($quoteId)) {
                    throw new BookingQuoteException('Vui lòng chọn giao dịch cần xử lý đối soát.', 'validation_error', 422, 'receipt_id');
                }
            }

            $paidAmount = $this->paymentRepo->sumPaid($quoteId);
            $stillNeedsReview = $this->paymentRepo->hasUnresolvedReviews($quoteId);
            $updatedQuote = $this->quoteRepo->updateFinancialStateChecked($quoteId, [
                'paid_amount'    => $paidAmount,
                'payment_review' => $stillNeedsReview,
            ]);

            $this->commitTransaction();
            $inTransaction = false;
        } catch (BookingQuoteException $e) {
            if ($inTransaction) {
                $wpdb->query('ROLLBACK');
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($inTransaction) {
                $wpdb->query('ROLLBACK');
            }
            throw new BookingQuoteException(
                'Không thể xử lý đối soát lúc này. Vui lòng thử lại.',
                'payment_storage_error',
                500,
                null,
                $e,
            );
        }

        $this->logActivity(
            $userId,
            $quoteId,
            $normalizedAction === 'accept'
                ? 'booking_quote_payment_review_accepted'
                : 'booking_quote_payment_review_dismissed',
            [
                'paid_amount'    => (int) ($quote['paid_amount'] ?? 0),
                'payment_review' => (bool) ($quote['payment_review'] ?? false),
                'receipt_id'     => $receiptId > 0 ? $receiptId : null,
            ],
            [
                'paid_amount'     => (int) ($updatedQuote['paid_amount'] ?? $paidAmount),
                'payment_review'  => (bool) ($updatedQuote['payment_review'] ?? $stillNeedsReview),
                'receipt_id'      => $receiptId > 0 ? $receiptId : null,
                'outcome'         => $normalizedAction === 'accept' ? 'accepted' : 'dismissed',
                'transaction_id'  => $receipt['transaction_id'] ?? null,
                'received_amount' => isset($receipt['received_amount']) ? (int) $receipt['received_amount'] : null,
            ],
            $_SERVER['REMOTE_ADDR'] ?? null,
        );

        // NEW-9: a receipt accepted through review must also be credited to an order already
        // converted from this quote. Call the sync directly (after commit) instead of re-firing
        // QUOTE_PAYMENT_RECEIVED so quote-paid emails are not sent again. The sync is idempotent
        // per receipt and never throws (failures raise an admin review alert).
        if ($normalizedAction === 'accept' && $receipt !== null
            && class_exists(\Vie\Service\Order\QuotePaymentOrderSync::class)
        ) {
            \Vie\Service\Order\QuotePaymentOrderSync::handleQuotePaymentReceived($quoteId, $receipt, $updatedQuote);
        }

        return $updatedQuote;
    }

    /**
     * Caller must already have passed the quote ownership/capability guard.
     */
    public function history(int $quoteId): array
    {
        return $this->paymentRepo->history($quoteId);
    }

    private function createIntent(int $quoteId, string $purpose, int $amount): array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return $this->paymentRepo->createIntentChecked([
                    'quote_id'        => $quoteId,
                    'invoice'         => 'VQ' . strtoupper(bin2hex(random_bytes(15))),
                    'purpose'         => $purpose,
                    'expected_amount' => $amount,
                    'currency'        => 'VND',
                    'status'          => 'pending',
                ]);
            } catch (RepositoryException $e) {
                $isDuplicate = stripos($e->getMessage(), 'Duplicate') !== false
                    || stripos($e->getMessage(), 'UNIQUE') !== false;
                if (!$isDuplicate || $attempt === 2) {
                    throw $e;
                }
            }
        }
        throw new \RuntimeException('Could not allocate unique quote payment invoice');
    }

    private static function matchVqCode(string $text): ?string
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/(?<![A-Z0-9])(VQ(?:[\s._-]?[A-F0-9]){30})(?![A-Z0-9])/i', $trimmed, $m)) {
            $normalized = strtoupper((string) preg_replace('/[\s._-]+/', '', $m[1]));
            return preg_match('/^VQ[A-F0-9]{30}$/', $normalized) === 1 ? $normalized : null;
        }
        if (preg_match('/(VQ[A-F0-9]{30})(?![A-F0-9])/i', $trimmed, $m)) {
            return strtoupper($m[1]);
        }
        return null;
    }

    private function logActivity(
        int $actorUserId,
        int $quoteId,
        string $action,
        ?array $before,
        array $after,
        ?string $ip = null,
    ): void {
        if ($this->activityLog === null) {
            return;
        }
        try {
            $this->activityLog->create([
                'actor_user_id' => $actorUserId,
                'entity_type'   => 'booking_quote',
                'entity_id'     => $quoteId,
                'action'        => $action,
                'before_json'   => $before,
                'after_json'    => $after,
                'ip'            => $ip,
                'user_agent'    => isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null,
            ]);
        } catch (\Throwable) {
            // Audit logging must never roll back or fail an already committed payment state.
        }
    }

    private function isIdenticalReplay(
        array $usage,
        string $invoice,
        int $receivedAmount,
        int $orderAmount,
        string $currency,
    ): bool {
        return (string) ($usage['source'] ?? '') === 'quote'
            && (string) ($usage['invoice'] ?? '') === $invoice
            && (int) ($usage['received_amount'] ?? -1) === $receivedAmount
            && (int) ($usage['order_amount'] ?? -1) === $orderAmount
            && strtoupper((string) ($usage['currency'] ?? '')) === strtoupper($currency);
    }

    private function reviewReason(
        array $quote,
        array $intent,
        int $receivedAmount,
        int $orderAmount,
        bool $currencyMismatch,
    ): ?string {
        if ((string) ($intent['status'] ?? '') !== 'pending') {
            return 'extra_receipt';
        }
        if ((string) ($quote['status'] ?? '') === 'revoked') {
            return 'quote_revoked';
        }
        if ($this->policy->effectiveStatus($quote) === 'expired') {
            return 'quote_expired';
        }
        if ((string) ($quote['status'] ?? '') !== 'published') {
            return 'quote_unavailable';
        }
        if (!empty($quote['payment_review'])) {
            return 'existing_review';
        }
        if ($currencyMismatch) {
            return 'currency_mismatch';
        }
        if ($receivedAmount !== $orderAmount || $receivedAmount !== (int) $intent['expected_amount']) {
            return 'amount_mismatch';
        }
        // Same capped due as checkout(): a converted quote's intent is limited to the
        // active order's remaining balance. Plain read (no FOR UPDATE on vie_order, NEW-7);
        // the quote row is already locked by this webhook transaction.
        $activeOrder = $this->findActivePayableOrder((int) ($quote['id'] ?? 0));
        if ($this->policy->dueAmount($quote, $activeOrder) !== (int) $intent['expected_amount']) {
            return 'current_due_mismatch';
        }
        return null;
    }

    private function parseVndAmount(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 && $value <= self::MAX_AMOUNT ? $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $raw = trim((string) $value);
        if (!preg_match('/^(0|[1-9][0-9]*)(?:\.0+)?$/', $raw)) {
            return null;
        }
        $integer = explode('.', $raw, 2)[0];
        if (strlen($integer) > 12) {
            return null;
        }
        $amount = (int) $integer;
        return $amount <= self::MAX_AMOUNT ? $amount : null;
    }

    private function beginTransaction(): void
    {
        global $wpdb;
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new \RuntimeException('Could not start quote payment transaction');
        }
    }

    private function commitTransaction(): void
    {
        global $wpdb;
        if ($wpdb->query('COMMIT') === false) {
            throw new \RuntimeException('Could not commit quote payment transaction');
        }
    }

    private function extractMemo(array $payload, string $fallback = ''): string
    {
        foreach (['content', 'description'] as $field) {
            $val = trim((string) ($payload[$field] ?? ''));
            if ($val !== '') {
                return $val;
            }
        }
        return $fallback;
    }

    private function extractReference(array $payload, string $fallback = ''): string
    {
        $ref = trim((string) ($payload['referenceCode'] ?? ''));
        return $ref !== '' ? $ref : $fallback;
    }

    private function fireHook(string $hook, mixed ...$args): void
    {
        if (!function_exists('do_action')) {
            return;
        }
        // The payment is already committed: a failing listener must not turn the
        // outcome into a rollback/duplicate path or change the inbox status.
        try {
            do_action($hook, ...$args);
        } catch (\Throwable) {
        }
    }
}
