<?php
declare(strict_types=1);

/**
 * Deterministic, offline regression tests for booking quotation payments.
 *
 * The production payment service is loaded unchanged. The
 * repositories and the tiny WordPress/transaction surface are in-memory test
 * doubles so this suite never needs WordPress, MySQL, or a gateway connection.
 */

namespace {
    const ARRAY_A = 'ARRAY_A';

    /** @var array<string,mixed> */
    $GLOBALS['booking_quote_payment_options'] = [];

    function get_option(string $key, mixed $default = false): mixed
    {
        return $GLOBALS['booking_quote_payment_options'][$key] ?? $default;
    }

    function current_time(string $type): string
    {
        return $type === 'mysql' ? '2026-09-22 10:00:00' : '2026-09-22T10:00:00+07:00';
    }

    function wp_timezone(): \DateTimeZone
    {
        return new \DateTimeZone('Asia/Ho_Chi_Minh');
    }

    function home_url(string $path = ''): string
    {
        return 'https://vielimousine.test' . $path;
    }

    function add_query_arg(array $args, string $url): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($args);
    }

    /** @var array<int,list<string>> */
    $GLOBALS['booking_quote_payment_user_caps'] = [
        10 => ['vie_create_booking_quotes', 'vie_view_own_booking_quotes'],
        20 => ['vie_create_booking_quotes', 'vie_view_own_booking_quotes'],
        99 => ['vie_create_booking_quotes', 'vie_view_all_booking_quotes'],
    ];

    function user_can(int $userId, string $cap): bool
    {
        return in_array($cap, $GLOBALS['booking_quote_payment_user_caps'][$userId] ?? [], true);
    }

    /** @var list<array{hook:string,args:array<int,mixed>,commits:int,in_tx:bool}> */
    $GLOBALS['booking_quote_dispatched_hooks'] = [];

    function do_action(string $tag, mixed ...$args): void
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['booking_quote_dispatched_hooks'][] = [
            'hook'    => $tag,
            'args'    => $args,
            'commits' => $wpdb instanceof BookingQuotePaymentTestWpdb ? $wpdb->commits : 0,
            'in_tx'   => $wpdb instanceof BookingQuotePaymentTestWpdb ? $wpdb->inTransaction : false,
        ];
    }

    final class BookingQuotePaymentTestWpdb
    {
        /** @var list<object> */
        private array $participants = [];
        public int $starts = 0;
        public int $commits = 0;
        public int $rollbacks = 0;
        public bool $failCommit = false;
        public bool $inTransaction = false;

        public function register(object $participant): void
        {
            $this->participants[] = $participant;
        }

        public function query(string $sql): int|false
        {
            $command = strtoupper(trim($sql));
            if ($command === 'START TRANSACTION') {
                $this->starts++;
                $this->inTransaction = true;
                foreach ($this->participants as $participant) {
                    $participant->beginTestTransaction();
                }
                return 0;
            }
            if ($command === 'COMMIT') {
                if ($this->failCommit) {
                    $this->failCommit = false;
                    return false;
                }
                $this->commits++;
                $this->inTransaction = false;
                foreach ($this->participants as $participant) {
                    $participant->commitTestTransaction();
                }
                return 0;
            }
            if ($command === 'ROLLBACK') {
                $this->rollbacks++;
                $this->inTransaction = false;
                foreach ($this->participants as $participant) {
                    $participant->rollbackTestTransaction();
                }
                return 0;
            }
            throw new \RuntimeException('Unexpected SQL in offline payment test: ' . $sql);
        }
    }

    final class WP_REST_Request
    {
        public function __construct(private array $payload, private array $headers = []) {}
        public function get_json_params(): array { return $this->payload; }
        public function get_header(string $name): string { return (string) ($this->headers[strtolower($name)] ?? ''); }
    }

    final class WP_REST_Response
    {
        public function __construct(private array $data, private int $status) {}
        public function get_data(): array { return $this->data; }
        public function get_status(): int { return $this->status; }
    }
}

namespace Vie\Repository {
    class RepositoryException extends \RuntimeException {}

    final class ActivityLogRepository
    {
        /** @var list<array<string,mixed>> */
        public array $entries = [];

        public function create(array $data): array
        {
            $this->entries[] = $data;
            return $data + ['id' => count($this->entries)];
        }
    }

    final class OrderRepository
    {
        /** @var list<array<string,mixed>> */
        public array $orders = [];

        /** @param list<array<string,mixed>> $orders */
        public function __construct(array $orders = [])
        {
            $this->orders = $orders;
        }

        public function findActiveByBookingQuoteId(int $quoteId, ?int $excludeOrderId = null, bool $forUpdate = false): ?array
        {
            unset($forUpdate);
            foreach ($this->orders as $order) {
                $id = (int) ($order['id'] ?? 0);
                if ($excludeOrderId !== null && $excludeOrderId > 0 && $id === $excludeOrderId) {
                    continue;
                }
                if ((int) ($order['booking_quote_id'] ?? 0) === $quoteId && ($order['status'] ?? '') !== 'cancelled') {
                    return $order;
                }
            }
            return null;
        }
    }

    /** In-memory quote store matching the production service's repository API. */
    final class BookingQuoteRepository
    {
        /** @var array<int,array<string,mixed>> */
        public array $quotes = [];
        public bool $failNextFinancialUpdate = false;
        /** @var null|array<int,array<string,mixed>> */
        private ?array $snapshot = null;

        public function __construct(array $quote)
        {
            $this->quotes[(int) $quote['id']] = $quote;
        }

        public function canUserAccess(int $userId, array $quote): bool
        {
            if ($userId <= 0) {
                return false;
            }
            if (\user_can($userId, 'vie_view_all_booking_quotes')) {
                return true;
            }
            return \user_can($userId, 'vie_view_own_booking_quotes')
                && (int) ($quote['sales_user_id'] ?? 10) === $userId;
        }

        public function lockForUpdateByPublicId(string $publicId): ?array
        {
            foreach ($this->quotes as $quote) {
                if (($quote['public_id'] ?? null) === $publicId) {
                    return $quote;
                }
            }
            return null;
        }

        public function lockForUpdate(int $id): ?array
        {
            return $this->quotes[$id] ?? null;
        }

        public function updateFinancialStateChecked(int $id, array $patch): array
        {
            if ($this->failNextFinancialUpdate) {
                $this->failNextFinancialUpdate = false;
                throw new \RuntimeException('Simulated quote update failure');
            }
            if (!isset($this->quotes[$id])) {
                throw new \RuntimeException('Quote not found');
            }
            $this->quotes[$id] = array_merge($this->quotes[$id], $patch);
            return $this->quotes[$id];
        }

        public function beginTestTransaction(): void
        {
            $this->snapshot = $this->quotes;
        }

        public function commitTestTransaction(): void
        {
            $this->snapshot = null;
        }

        public function rollbackTestTransaction(): void
        {
            if ($this->snapshot !== null) {
                $this->quotes = $this->snapshot;
                $this->snapshot = null;
            }
        }
    }

    /** In-memory intent/receipt ledger matching the production service API. */
    final class BookingQuotePaymentRepository
    {
        /** @var array<int,array<string,mixed>> */
        public array $intents = [];
        /** @var array<int,array<string,mixed>> */
        public array $receipts = [];
        /** @var array<string,array<string,mixed>> */
        public array $externalTransactionUsages = [];
        public bool $failNextFindByInvoice = false;
        /** @var null|array{intents:array,receipts:array,next_intent:int,next_receipt:int} */
        private ?array $snapshot = null;
        private int $nextIntentId = 1;
        private int $nextReceiptId = 1;

        public function findPending(int $quoteId, string $purpose, int $amount): ?array
        {
            foreach ($this->intents as $intent) {
                if ((int) $intent['quote_id'] === $quoteId
                    && $intent['purpose'] === $purpose
                    && (int) $intent['expected_amount'] === $amount
                    && $intent['status'] === 'pending') {
                    return $intent;
                }
            }
            return null;
        }

        public function createIntentChecked(array $data): array
        {
            foreach ($this->intents as $intent) {
                if ($intent['invoice'] === $data['invoice']) {
                    throw new \RuntimeException('Duplicate invoice');
                }
            }
            $id = $this->nextIntentId++;
            $this->intents[$id] = array_merge([
                'id' => $id,
                'transaction_id' => null,
                'received_amount' => 0,
                'paid_at' => null,
                'review_reason' => null,
            ], $data);
            return $this->intents[$id];
        }

        public function findByInvoice(string $invoice): ?array
        {
            if ($this->failNextFindByInvoice) {
                $this->failNextFindByInvoice = false;
                throw new RepositoryException('Simulated findByInvoice read error');
            }
            foreach ($this->intents as $intent) {
                if ($intent['invoice'] === $invoice) {
                    return $intent;
                }
            }
            return null;
        }

        public function lockByInvoice(string $invoice): ?array
        {
            return $this->findByInvoice($invoice);
        }

        public function findReceiptByTransaction(string $transactionId): ?array
        {
            foreach ($this->receipts as $receipt) {
                if ($receipt['transaction_id'] === $transactionId) {
                    return $receipt;
                }
            }
            return null;
        }

        public function findTransactionUsage(string $transactionId): ?array
        {
            if (isset($this->externalTransactionUsages[$transactionId])) {
                return $this->externalTransactionUsages[$transactionId];
            }
            $receipt = $this->findReceiptByTransaction($transactionId);
            if ($receipt !== null) {
                return ['source' => 'quote'] + $receipt;
            }
            foreach ($this->intents as $intent) {
                if (($intent['transaction_id'] ?? null) === $transactionId) {
                    return ['source' => 'quote'] + $intent + [
                        'order_amount' => (int) $intent['expected_amount'],
                    ];
                }
            }
            return null;
        }

        public function createReceiptChecked(array $data): array
        {
            if ($this->findReceiptByTransaction((string) $data['transaction_id']) !== null) {
                throw new \RuntimeException('Duplicate transaction');
            }
            $id = $this->nextReceiptId++;
            $this->receipts[$id] = array_merge(['id' => $id], $data);
            return $this->receipts[$id];
        }

        public function markPaidChecked(int $id, string $transactionId, int $receivedAmount, string $paidAt): void
        {
            if (!isset($this->intents[$id]) || $this->intents[$id]['status'] !== 'pending') {
                throw new \RuntimeException('Intent state changed');
            }
            $this->intents[$id] = array_merge($this->intents[$id], [
                'status' => 'paid',
                'transaction_id' => $transactionId,
                'received_amount' => $receivedAmount,
                'paid_at' => $paidAt,
            ]);
        }

        public function markReviewChecked(
            int $id,
            string $transactionId,
            int $receivedAmount,
            string $paidAt,
            string $reason,
        ): void {
            if (!isset($this->intents[$id]) || $this->intents[$id]['status'] !== 'pending') {
                throw new \RuntimeException('Intent state changed');
            }
            $this->intents[$id] = array_merge($this->intents[$id], [
                'status' => 'review',
                'transaction_id' => $transactionId,
                'received_amount' => $receivedAmount,
                'paid_at' => $paidAt,
                'review_reason' => $reason,
            ]);
        }

        public function sumPaid(int $quoteId): int
        {
            $total = 0;
            foreach ($this->receipts as $receipt) {
                if ((int) $receipt['quote_id'] === $quoteId && $receipt['outcome'] === 'accepted') {
                    $total += (int) $receipt['received_amount'];
                }
            }
            return $total;
        }

        public function lockReceiptForQuote(int $quoteId, int $receiptId): ?array
        {
            $rcpt = $this->receipts[$receiptId] ?? null;
            return ($rcpt !== null && (int) $rcpt['quote_id'] === $quoteId) ? $rcpt : null;
        }

        public function resolveReceiptChecked(int $receiptId, string $outcome): array
        {
            if (!isset($this->receipts[$receiptId]) || $this->receipts[$receiptId]['outcome'] !== 'review') {
                throw new RepositoryException('Receipt not in review');
            }
            $this->receipts[$receiptId]['outcome'] = $outcome;
            return $this->receipts[$receiptId];
        }

        public function resolveIntentFromReviewChecked(int $intentId, string $transactionId, string $status): void
        {
            if (isset($this->intents[$intentId])
                && $this->intents[$intentId]['status'] === 'review'
                && ($this->intents[$intentId]['transaction_id'] ?? null) === $transactionId) {
                $this->intents[$intentId]['status'] = $status;
            }
        }

        public function hasUnresolvedReviews(int $quoteId): bool
        {
            foreach ($this->receipts as $receipt) {
                if ((int) $receipt['quote_id'] === $quoteId && $receipt['outcome'] === 'review') {
                    return true;
                }
            }
            return false;
        }

        public function history(int $quoteId): array
        {
            return array_values(array_filter(
                $this->intents,
                static fn(array $intent): bool => (int) $intent['quote_id'] === $quoteId,
            ));
        }

        public function beginTestTransaction(): void
        {
            $this->snapshot = [
                'intents' => $this->intents,
                'receipts' => $this->receipts,
                'next_intent' => $this->nextIntentId,
                'next_receipt' => $this->nextReceiptId,
            ];
        }

        public function commitTestTransaction(): void
        {
            $this->snapshot = null;
        }

        public function rollbackTestTransaction(): void
        {
            if ($this->snapshot !== null) {
                $this->intents = $this->snapshot['intents'];
                $this->receipts = $this->snapshot['receipts'];
                $this->nextIntentId = $this->snapshot['next_intent'];
                $this->nextReceiptId = $this->snapshot['next_receipt'];
                $this->snapshot = null;
            }
        }
    }
}

namespace {
    require __DIR__ . '/../../src/Service/Settings/InvoiceSettings.php';
    require __DIR__ . '/../../src/Service/Payment/BankTransferInstructions.php';
    require __DIR__ . '/../../src/Service/BookingQuote/BookingQuoteException.php';
    require __DIR__ . '/../../src/Service/BookingQuote/BookingQuotePolicy.php';
    require __DIR__ . '/../../src/Service/BookingQuote/BookingQuotePaymentService.php';

    use Vie\Repository\BookingQuotePaymentRepository;
    use Vie\Repository\BookingQuoteRepository;
    use Vie\Service\BookingQuote\BookingQuoteException;
    use Vie\Service\BookingQuote\BookingQuotePaymentService;
    use Vie\Service\BookingQuote\BookingQuotePolicy;
    use Vie\Service\Payment\BankTransferInstructions;
    use Vie\Service\Settings\InvoiceSettings;

    $pass = 0;
    $fail = 0;
    $assert = static function (string $name, bool $condition, string $detail = '') use (&$pass, &$fail): void {
        if ($condition) { echo "  ✓ {$name}\n"; $pass++; return; }
        echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; $fail++;
    };

    /** @return array{0:BookingQuotePaymentService,1:BookingQuoteRepository,2:BookingQuotePaymentRepository,3:BookingQuotePaymentTestWpdb,4:\Vie\Repository\ActivityLogRepository,5:\Vie\Repository\OrderRepository} */
    $fixture = static function (array $override = [], array $orders = []): array {
        $GLOBALS['booking_quote_payment_options'] = [
            'vie_invoice_settings' => json_encode([
                'bank_name' => 'Test Bank', 'bank_code' => 'VCB',
                'bank_account' => '012345678901', 'bank_holder' => 'VIE TEST',
            ]),
        ];
        $quote = array_merge([
            'id' => 7, 'public_id' => '0123456789abcdef0123456789abcdef',
            'code' => 'VQ-2026-0001', 'sales_user_id' => 10, 'status' => 'published',
            'title' => 'Ha Long package', 'total' => 1_000_000,
            'deposit_amount' => 300_000, 'paid_amount' => 0,
            'payment_review' => false, 'valid_until' => '2099-12-31 23:59:59',
        ], $override);
        $quoteRepo = new BookingQuoteRepository($quote);
        $paymentRepo = new BookingQuotePaymentRepository();
        $activityLog = new \Vie\Repository\ActivityLogRepository();
        $orderRepo = new \Vie\Repository\OrderRepository($orders);
        $wpdb = new BookingQuotePaymentTestWpdb();
        $wpdb->register($quoteRepo); $wpdb->register($paymentRepo); $GLOBALS['wpdb'] = $wpdb;
        $service = new BookingQuotePaymentService(
            new BankTransferInstructions(new InvoiceSettings()),
            new InvoiceSettings(),
            $quoteRepo,
            $paymentRepo,
            new BookingQuotePolicy(),
            $activityLog,
            $orderRepo,
        );
        return [$service, $quoteRepo, $paymentRepo, $wpdb, $activityLog, $orderRepo];
    };

    $payload = static function (string $invoice, string $transactionId, int|string $amount = 300_000, string $account = '012345678901', string $type = 'in'): array {
        return [
            'id' => $transactionId,
            'code' => $invoice,
            'transferType' => $type,
            'transferAmount' => $amount,
            'accountNumber' => $account,
        ];
    };

    // Checkout is now a bank-transfer instruction, with server-derived amount and memo.
    [$service, $quoteRepo, $paymentRepo, $wpdb] = $fixture();
    $checkout = $service->checkout('0123456789abcdef0123456789abcdef');
    $assert('checkout computes the deposit server-side', $checkout['amount'] === 300_000 && $checkout['purpose'] === 'deposit');
    $assert('checkout returns configured transfer instructions', $checkout['transfer']['bank_account'] === '012345678901' && $checkout['transfer']['currency'] === 'VND' && $checkout['transfer']['amount'] === 300_000);
    $invoice = (string) $checkout['transfer']['memo'];
    $assert('checkout memo is the isolated VQ invoice', (bool) preg_match('/^VQ[A-F0-9]{30}$/', $invoice));
    $again = $service->checkout('0123456789abcdef0123456789abcdef');
    $assert('repeated checkout reuses pending intent', count($paymentRepo->intents) === 1 && $again['transfer']['memo'] === $invoice);

    [$balanceService] = $fixture(['paid_amount' => 300_000]);
    $balance = $balanceService->checkout('0123456789abcdef0123456789abcdef');
    $assert('checkout computes outstanding balance after deposit', $balance['amount'] === 700_000 && $balance['purpose'] === 'balance');

    // Direct flat webhook processing: authentication belongs to the controller/HMAC layer.
    [$service, $quoteRepo, $paymentRepo] = $fixture();
    $invoice = (string) $service->checkout('0123456789abcdef0123456789abcdef')['transfer']['memo'];
    $bad = $service->processWebhook($payload($invoice, 'TX-BAD', '300000.5'), '127.0.0.1', 41);
    $assert('non-integer VND amount is rejected', $bad === ['accepted' => false, 'reason' => 'invalid_amount'] && $paymentRepo->receipts === []);
    $wrongAccount = $service->processWebhook($payload($invoice, 'TX-ACCOUNT', 300_000, '999999999999'), '127.0.0.1', 42);
    $assert('wrong receiving account is ignored without mutation', $wrongAccount === ['accepted' => true, 'reason' => 'account_mismatch'] && $paymentRepo->receipts === []);
    $ignored = $service->processWebhook($payload($invoice, 'TX-OUT', 300_000, '012345678901', 'out'), null, 43);
    $assert('outgoing transfer is ignored', $ignored === ['accepted' => true, 'reason' => 'ignored_non_incoming']);

    // Exact amount, receipt event link, and idempotent replay.
    $paid = $service->processWebhook($payload($invoice, 'TX-PAID-1'), '127.0.0.1', 44);
    $assert('exact flat payment is accepted', $paid === ['accepted' => true, 'reason' => null], json_encode($paid));
    $assert('paid amount is recomputed from accepted receipts', $quoteRepo->quotes[7]['paid_amount'] === 300_000 && ($paymentRepo->receipts[1]['webhook_event_id'] ?? null) === 44);
    $duplicate = $service->processWebhook($payload($invoice, 'TX-PAID-1'), null, 45);
    $assert('duplicate transaction is acknowledged without double credit', $duplicate === ['accepted' => true, 'reason' => 'duplicate_ignored'] && count($paymentRepo->receipts) === 1 && $quoteRepo->quotes[7]['paid_amount'] === 300_000);
    $changedReplay = $service->processWebhook($payload($invoice, 'TX-PAID-1', 299_999), null, 46);
    $assert('same transaction with changed amount is rejected as reuse', $changedReplay === ['accepted' => false, 'reason' => 'transaction_reused']);

    // Deposit then balance must derive the second intent from locked quote state.
    [$service, $quoteRepo, $paymentRepo] = $fixture();
    $depositInvoice = (string) $service->checkout('0123456789abcdef0123456789abcdef')['transfer']['memo'];
    $depositPaid = $service->processWebhook($payload($depositInvoice, 'TX-DEPOSIT'), null, 50);
    $balanceCheckout = $service->checkout('0123456789abcdef0123456789abcdef');
    $balanceInvoice = (string) $balanceCheckout['transfer']['memo'];
    $balancePaid = $service->processWebhook($payload($balanceInvoice, 'TX-BALANCE', 700_000), null, 51);
    $assert('deposit then balance reaches exact total', $depositPaid['accepted'] && $balanceCheckout['purpose'] === 'balance' && $balancePaid['accepted'] && $quoteRepo->quotes[7]['paid_amount'] === 1_000_000 && count($paymentRepo->receipts) === 2);

    // Commercially unsafe but authenticated receipts are retained for review.
    foreach ([
        ['revoked', ['status' => 'revoked'], 'quote_revoked'],
        ['expired', ['valid_until' => '2020-01-01 00:00:00'], 'quote_expired'],
        ['amount mismatch', [], 'amount_mismatch'],
    ] as [$label, $override, $reason]) {
        [$svc, $repo, $payments] = $fixture();
        $inv = (string) $svc->checkout('0123456789abcdef0123456789abcdef')['transfer']['memo'];
        foreach ($override as $key => $value) { $repo->quotes[7][$key] = $value; }
        $amt = $label === 'amount mismatch' ? 299_999 : 300_000;
        $result = $svc->processWebhook($payload($inv, 'TX-' . strtoupper(str_replace(' ', '-', $label)), $amt), null, 60);
        $assert($label . ' receipt is retained for review', $result === ['accepted' => true, 'reason' => 'review_required'] && ($payments->receipts[1]['reason'] ?? null) === $reason && $repo->quotes[7]['paid_amount'] === 0 && $repo->quotes[7]['payment_review'] === true, json_encode($result));
    }

    [$service, $quoteRepo, $paymentRepo] = $fixture();
    $invoice = (string) $service->checkout('0123456789abcdef0123456789abcdef')['transfer']['memo'];
    $extra = $service->processWebhook($payload($invoice, 'TX-EXTRA'), null, 70);
    $service->processWebhook($payload($invoice, 'TX-EXTRA-2'), null, 71);
    $assert('review receipt does not credit quote', $extra === ['accepted' => true, 'reason' => null] && $quoteRepo->quotes[7]['paid_amount'] === 300_000);

    // A storage failure after receipt creation must roll back receipt, intent and quote state.
    [$service, $quoteRepo, $paymentRepo, $wpdb] = $fixture();
    $invoice = (string) $service->checkout('0123456789abcdef0123456789abcdef')['transfer']['memo'];
    $quoteRepo->failNextFinancialUpdate = true;
    $storageError = $service->processWebhook($payload($invoice, 'TX-ROLLBACK'), null, 80);
    $intent = array_values($paymentRepo->intents)[0];
    $assert('failed financial transaction is retryable and atomic', $storageError === ['accepted' => false, 'reason' => 'storage_error', 'retryable' => true] && $wpdb->rollbacks === 1 && $paymentRepo->receipts === [] && $intent['status'] === 'pending' && $quoteRepo->quotes[7]['paid_amount'] === 0);

    // Post-commit hooks: accepted payment fires vie_quote_payment_received once after commit;
    // idempotent replay fires nothing; review outcome fires vie_payment_needs_review after commit;
    // rolled-back storage failure fires nothing.
    [$service, $quoteRepo, $paymentRepo, $wpdb] = $fixture();
    $invoice = (string) $service->checkout('0123456789abcdef0123456789abcdef')['transfer']['memo'];
    $commitsBeforePay = $wpdb->commits;
    $GLOBALS['booking_quote_dispatched_hooks'] = [];
    $hookPaid = $service->processWebhook(array_merge(
        $payload($invoice, 'TX-HOOK-PAID-1', 300_000),
        ['content' => 'Khach chuyen khoan ' . $invoice, 'referenceCode' => 'REF-HOOK-1'],
    ), '127.0.0.1', 90);
    $hooks = $GLOBALS['booking_quote_dispatched_hooks'];
    $assert(
        'accepted payment fires vie_quote_payment_received exactly once after commit',
        $hookPaid === ['accepted' => true, 'reason' => null]
            && count($hooks) === 1
            && $hooks[0]['hook'] === \Vie\Service\HookRegistry::QUOTE_PAYMENT_RECEIVED
            && $hooks[0]['in_tx'] === false
            && $hooks[0]['commits'] === $commitsBeforePay + 1
            && $hooks[0]['args'][0] === 7
            && ($hooks[0]['args'][1]['received_amount'] ?? null) === 300_000
            && ($hooks[0]['args'][1]['purpose'] ?? null) === 'deposit'
            && ($hooks[0]['args'][1]['memo'] ?? null) === 'Khach chuyen khoan ' . $invoice
            && ($hooks[0]['args'][2]['paid_amount'] ?? null) === 300_000,
        json_encode($hooks),
    );

    $GLOBALS['booking_quote_dispatched_hooks'] = [];
    $hookReplay = $service->processWebhook(array_merge(
        $payload($invoice, 'TX-HOOK-PAID-1', 300_000),
        ['content' => 'Khach chuyen khoan ' . $invoice, 'referenceCode' => 'REF-HOOK-1'],
    ), '127.0.0.1', 91);
    $assert(
        'idempotent replay of accepted payment does not fire any hook',
        $hookReplay === ['accepted' => true, 'reason' => 'duplicate_ignored']
            && $GLOBALS['booking_quote_dispatched_hooks'] === [],
    );

    [$reviewSvc, $reviewQuoteRepo, $reviewPaymentRepo, $reviewWpdb] = $fixture();
    $reviewInvoice = (string) $reviewSvc->checkout('0123456789abcdef0123456789abcdef')['transfer']['memo'];
    $commitsBeforeReview = $reviewWpdb->commits;
    $GLOBALS['booking_quote_dispatched_hooks'] = [];
    $hookReview = $reviewSvc->processWebhook(array_merge(
        $payload($reviewInvoice, 'TX-HOOK-REVIEW-1', 250_000),
        ['content' => 'Chuyen thieu ' . $reviewInvoice, 'referenceCode' => 'REF-HOOK-REV-1'],
    ), '127.0.0.1', 92);
    $reviewHooks = $GLOBALS['booking_quote_dispatched_hooks'];
    $assert(
        'review outcome fires vie_payment_needs_review once after commit with context',
        $hookReview === ['accepted' => true, 'reason' => 'review_required']
            && count($reviewHooks) === 1
            && $reviewHooks[0]['hook'] === \Vie\Service\HookRegistry::PAYMENT_NEEDS_REVIEW
            && $reviewHooks[0]['in_tx'] === false
            && $reviewHooks[0]['commits'] === $commitsBeforeReview + 1
            && ($reviewHooks[0]['args'][0]['source'] ?? null) === 'quote'
            && ($reviewHooks[0]['args'][0]['reason'] ?? null) === 'amount_mismatch'
            && ($reviewHooks[0]['args'][0]['amount'] ?? null) === 250_000
            && ($reviewHooks[0]['args'][0]['matched_id'] ?? null) === 7
            && ($reviewHooks[0]['args'][0]['transaction_id'] ?? null) === 'TX-HOOK-REVIEW-1',
        json_encode($reviewHooks),
    );

    $GLOBALS['booking_quote_dispatched_hooks'] = [];
    $reviewReplay = $reviewSvc->processWebhook(array_merge(
        $payload($reviewInvoice, 'TX-HOOK-REVIEW-1', 250_000),
        ['content' => 'Chuyen thieu ' . $reviewInvoice, 'referenceCode' => 'REF-HOOK-REV-1'],
    ), '127.0.0.1', 93);
    $assert(
        'idempotent replay of review receipt does not fire vie_payment_needs_review again',
        $reviewReplay === ['accepted' => true, 'reason' => 'duplicate_ignored']
            && $GLOBALS['booking_quote_dispatched_hooks'] === [],
    );

    [$failSvc, $failQuoteRepo] = $fixture();
    $failInvoice = (string) $failSvc->checkout('0123456789abcdef0123456789abcdef')['transfer']['memo'];
    $failQuoteRepo->failNextFinancialUpdate = true;
    $GLOBALS['booking_quote_dispatched_hooks'] = [];
    $failOut = $failSvc->processWebhook($payload($failInvoice, 'TX-HOOK-FAIL', 300_000), null, 94);
    $assert(
        'rolled-back transaction fires no hooks',
        ($failOut['reason'] ?? '') === 'storage_error' && $GLOBALS['booking_quote_dispatched_hooks'] === [],
    );

    // BQ-14: VQ code extraction from transfer content (empty code, lowercase, separators) + findByInvoice inside try + ActivityLog.
    [$contentSvc, $contentQuoteRepo, $contentPaymentRepo, $contentWpdb, $contentActivity] = $fixture();
    $rawInvoice = (string) $contentSvc->checkout('0123456789abcdef0123456789abcdef')['transfer']['memo'];
    $hyphenLower = strtolower(substr($rawInvoice, 0, 2) . '-' . substr($rawInvoice, 2, 15) . '_' . substr($rawInvoice, 17));
    $contentAccepted = $contentSvc->processWebhook([
        'id' => 'TX-CONTENT-EXTRACT-1',
        'code' => '',
        'content' => 'MBVCB.8899. ' . $hyphenLower . '.CT tu NGUYEN VAN A',
        'transferType' => 'in',
        'transferAmount' => 300_000,
        'accountNumber' => '012345678901',
    ], '127.0.0.1', 95);
    $assert(
        'BQ-14: empty code extracts case-insensitive separated VQ invoice from content and logs activity',
        $contentAccepted === ['accepted' => true, 'reason' => null]
            && $contentQuoteRepo->quotes[7]['paid_amount'] === 300_000
            && count($contentActivity->entries) === 1
            && ($contentActivity->entries[0]['action'] ?? null) === 'booking_quote_payment_accepted',
    );

    $contentPaymentRepo->failNextFindByInvoice = true;
    $prefetchError = $contentSvc->processWebhook($payload($rawInvoice, 'TX-PREFETCH-FAIL', 300_000), null, 96);
    $assert(
        'BQ-14: findByInvoice read failure is caught inside try and marked retryable storage_error',
        $prefetchError === ['accepted' => false, 'reason' => 'storage_error', 'retryable' => true]
            && $contentWpdb->rollbacks === 0,
    );

    // BQ-6: extra receipt on fully paid quote keeps paymentStatus === 'paid', and resolveReview reconciles accept/dismiss.
    [$resSvc, $resQuoteRepo, $resPayRepo, $resWpdb, $resActivity] = $fixture();
    $policyCheck = new BookingQuotePolicy();
    $depInv = (string) $resSvc->checkout('0123456789abcdef0123456789abcdef')['transfer']['memo'];
    $resSvc->processWebhook($payload($depInv, 'TX-RES-DEP', 280_000), null, 97); // mismatch -> review
    $assert('BQ-6: mismatched deposit blocks checkout until resolved', $policyCheck->canCheckout($resQuoteRepo->quotes[7]) === false);

    // Non-owner sale (20) cannot resolve Sale 10's quote
    try {
        $resSvc->resolveReview(7, 1, 'accept', 20);
        $assert('BQ-6: non-owner sale cannot resolve payment review', false);
    } catch (BookingQuoteException $e) {
        $assert('BQ-6: non-owner sale cannot resolve payment review', $e->httpStatus === 403 && $e->errorCode === 'forbidden');
    }

    // Owner sale (10) accepts the review receipt -> paid_amount becomes 280_000, review flag clears, checkout re-enabled for balance!
    $resolvedAccept = $resSvc->resolveReview(7, 1, 'accept', 10);
    $assert(
        'BQ-6: resolveReview(accept) credits receipt via sumPaid, clears payment_review, re-enables checkout, and logs activity',
        $resolvedAccept['paid_amount'] === 280_000
            && $resolvedAccept['payment_review'] === false
            && $policyCheck->canCheckout($resolvedAccept) === true
            && $policyCheck->dueAmount($resolvedAccept) === 720_000
            && ($resActivity->entries[count($resActivity->entries) - 1]['action'] ?? null) === 'booking_quote_payment_review_accepted',
    );

    // Pay remaining 720_000 -> total 1_000_000 (paid), then receive extra transfer -> stays 'paid', then admin (99) dismisses extra receipt.
    $balInv = (string) $resSvc->checkout('0123456789abcdef0123456789abcdef')['transfer']['memo'];
    $resSvc->processWebhook($payload($balInv, 'TX-RES-BAL', 720_000), null, 98);
    $resSvc->processWebhook($payload($balInv, 'TX-RES-EXTRA', 100_000), null, 99);
    $assert(
        'BQ-6: extra receipt on fully paid quote sets review flag without downgrading paid status',
        $resQuoteRepo->quotes[7]['payment_review'] === true
            && $policyCheck->paymentStatus($resQuoteRepo->quotes[7]) === 'paid',
    );
    $resolvedDismiss = $resSvc->resolveReview(7, 3, 'dismiss', 99);
    $assert(
        'BQ-6: resolveReview(dismiss) clears payment_review without altering paid_amount',
        $resolvedDismiss['paid_amount'] === 1_000_000
            && $resolvedDismiss['payment_review'] === false
            && ($resPayRepo->receipts[3]['outcome'] ?? null) === 'dismissed'
            && ($resActivity->entries[count($resActivity->entries) - 1]['action'] ?? null) === 'booking_quote_payment_review_dismissed',
    );

    // R2B-7: accepting a 1M underpaid deposit against a 3M deposit on a 10M quote marks payment_status = deposit_paid,
    // dueAmount = 9M, nextPurpose = balance, and checkout returns purpose = balance with 9M.
    [$r2b7Svc, $r2b7QuoteRepo] = $fixture(['total' => 10_000_000, 'deposit_amount' => 3_000_000]);
    $r2b7DepInv = (string) $r2b7Svc->checkout('0123456789abcdef0123456789abcdef')['transfer']['memo'];
    $r2b7Svc->processWebhook($payload($r2b7DepInv, 'TX-R2B7-1M', 1_000_000), null, 100);
    $r2b7Accepted = $r2b7Svc->resolveReview(7, 1, 'accept', 10);
    $r2b7NextCheckout = $r2b7Svc->checkout('0123456789abcdef0123456789abcdef');
    $assert(
        'R2B-7: underpaid 1M deposit accepted -> deposit_paid, due 9M, next_purpose balance, checkout offers 9M balance',
        $policyCheck->paymentStatus($r2b7Accepted) === 'deposit_paid'
            && $policyCheck->dueAmount($r2b7Accepted) === 9_000_000
            && $policyCheck->nextPurpose($r2b7Accepted) === 'balance'
            && $r2b7NextCheckout['amount'] === 9_000_000
            && $r2b7NextCheckout['purpose'] === 'balance',
    );

    // R2B-2: converted quote checkout caps at active order remaining due (2M coupon -> 5M not 7M) and rejects settled order with 409.
    [$r2b2Svc, , $r2b2PayRepo, $r2b2Wpdb, , $r2b2OrderRepo] = $fixture(
        ['total' => 10_000_000, 'deposit_amount' => 3_000_000, 'paid_amount' => 3_000_000],
        [[
            'id' => 501,
            'code' => 'VIE2611240501',
            'booking_quote_id' => 7,
            'status' => 'confirmed',
            'total' => 8_000_000, // 10M quote - 2M order coupon
            'paid_amount' => 3_000_000,
        ]],
    );
    $cappedCheckout = $r2b2Svc->checkout('0123456789abcdef0123456789abcdef');
    $assert(
        'R2B-2: converted quote with 2M order coupon offers 5M balance instead of 7M',
        $cappedCheckout['amount'] === 5_000_000 && $cappedCheckout['purpose'] === 'balance',
    );

    // Customer pays 5M on the order -> order paid_amount reaches 8M -> quote checkout returns 409 converted_order_settled.
    $r2b2OrderRepo->orders[0]['paid_amount'] = 8_000_000;
    $rollbacksBeforeSettled = $r2b2Wpdb->rollbacks;
    $intentsBeforeSettled = count($r2b2PayRepo->intents);
    $settledError = null;
    try {
        $r2b2Svc->checkout('0123456789abcdef0123456789abcdef');
    } catch (BookingQuoteException $e) {
        $settledError = $e;
    }
    $assert(
        'R2B-2: quote checkout returns 409 converted_order_settled when linked order is paid in full',
        $settledError instanceof BookingQuoteException
            && $settledError->httpStatus === 409
            && $settledError->errorCode === 'converted_order_settled'
            && str_contains($settledError->getMessage(), 'VIE2611240501')
            && $r2b2Wpdb->rollbacks === $rollbacksBeforeSettled + 1
            && count($r2b2PayRepo->intents) === $intentsBeforeSettled,
    );

    // Non-payable linked rows (draft / no_show) do not block or cap quote checkout.
    [$draftLinkSvc] = $fixture(
        ['total' => 10_000_000, 'deposit_amount' => 3_000_000, 'paid_amount' => 3_000_000],
        [[
            'id' => 502,
            'code' => 'DRF-502',
            'booking_quote_id' => 7,
            'status' => 'draft',
            'total' => 0,
            'paid_amount' => 0,
        ]],
    );
    $draftLinkCheckout = $draftLinkSvc->checkout('0123456789abcdef0123456789abcdef');
    $assert(
        'R2B-2: draft order row does not cap or block quote checkout',
        $draftLinkCheckout['amount'] === 7_000_000 && $draftLinkCheckout['purpose'] === 'balance',
    );

    echo "\n--- Booking quote payments: {$pass} passed, {$fail} failed ---\n";
    exit($fail === 0 ? 0 : 1);
}
