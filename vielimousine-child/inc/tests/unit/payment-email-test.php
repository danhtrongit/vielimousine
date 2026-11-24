<?php
declare(strict_types=1);

/**
 * Offline unit tests for FEAT-PAYMAIL:
 * - QuoteEmailService (admin + customer emails, missing customer email, retry isolation, false send reschedule)
 * - PaymentReviewNotifier + SepayWebhook review hook & idempotency
 * - OrderEmailService delivery reliability & dead deposit branch removal
 * - Template override hyphen/underscore key normalization
 */

namespace {
    const ARRAY_A = 'ARRAY_A';
    define('VIE_CHILD_PATH', dirname(__DIR__, 3));

    $GLOBALS['paymail_options'] = [];
    $GLOBALS['paymail_scheduled'] = [];
    $GLOBALS['paymail_sent_mails'] = [];
    $GLOBALS['paymail_mail_queue_results'] = [];
    $GLOBALS['paymail_cron_spawns'] = 0;
    $GLOBALS['paymail_doing_cron'] = false;
    $GLOBALS['paymail_hooks'] = [];

    final class PaymailTestWpdb
    {
        public string $prefix = 'wp_';

        public function prepare(string $query, mixed ...$args): string
        {
            unset($args);
            return $query;
        }

        public function get_row(string $query, string $output = ARRAY_A): ?array
        {
            unset($query, $output);
            return null;
        }
    }
    $GLOBALS['wpdb'] = new PaymailTestWpdb();

    function get_option(string $key, mixed $default = false): mixed
    {
        return $GLOBALS['paymail_options'][$key] ?? $default;
    }

    function update_option(string $key, mixed $value, bool $autoload = true): bool
    {
        unset($autoload);
        $GLOBALS['paymail_options'][$key] = $value;
        return true;
    }

    function wp_json_encode(mixed $value, int $flags = 0): string
    {
        return (string) json_encode($value, $flags | JSON_UNESCAPED_UNICODE);
    }

    function sanitize_text_field(string $str): string
    {
        return trim(strip_tags($str));
    }

    function sanitize_email(string $email): string
    {
        $clean = trim($email);
        return filter_var($clean, FILTER_VALIDATE_EMAIL) !== false ? $clean : '';
    }

    function is_email(string $email): bool
    {
        return filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false;
    }

    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    function esc_url(string $url): string
    {
        return htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    function esc_url_raw(string $url): string
    {
        return trim($url);
    }

    function wp_kses_post(string $html): string
    {
        return $html;
    }

    function home_url(string $path = ''): string
    {
        return 'https://vielimousine.test/' . ltrim($path, '/');
    }

    function current_time(string $type, bool $gmt = false): string
    {
        unset($gmt);
        return $type === 'mysql' ? '2026-11-24 14:05:00' : '2026-11-24T14:05:00+07:00';
    }

    function get_current_user_id(): int
    {
        return 0;
    }

    function get_userdata(int $userId): ?object
    {
        return $userId > 0 ? (object) ['display_name' => 'Sales #' . $userId] : null;
    }

    function add_filter(string $tag, callable $cb, int $priority = 10, int $args = 1): void
    {
        unset($tag, $cb, $priority, $args);
    }

    function remove_filter(string $tag, callable $cb, int $priority = 10): void
    {
        unset($tag, $cb, $priority);
    }

    function add_action(string $tag, callable $cb, int $priority = 10, int $args = 1): void
    {
        unset($priority, $args);
        $GLOBALS['paymail_hooks'][$tag][] = $cb;
    }

    function do_action(string $tag, mixed ...$args): void
    {
        $GLOBALS['paymail_dispatched_actions'][] = ['hook' => $tag, 'args' => $args];
        foreach ($GLOBALS['paymail_hooks'][$tag] ?? [] as $cb) {
            $cb(...$args);
        }
    }

    function wp_schedule_single_event(int $timestamp, string $hook, array $args = []): bool
    {
        $GLOBALS['paymail_scheduled'][] = [
            'timestamp' => $timestamp,
            'hook'      => $hook,
            'args'      => $args,
        ];
        return true;
    }

    function wp_doing_cron(): bool
    {
        return (bool) $GLOBALS['paymail_doing_cron'];
    }

    function spawn_cron(): bool
    {
        $GLOBALS['paymail_cron_spawns']++;
        return true;
    }

    function wp_mail(mixed $to, string $subject, string $message, array $headers = []): bool
    {
        $nextResult = true;
        if ($GLOBALS['paymail_mail_queue_results'] !== []) {
            $nextResult = (bool) array_shift($GLOBALS['paymail_mail_queue_results']);
        }
        $GLOBALS['paymail_sent_mails'][] = [
            'to'      => is_array($to) ? array_values($to) : [$to],
            'subject' => $subject,
            'body'    => $message,
            'headers' => $headers,
            'ok'      => $nextResult,
        ];
        return $nextResult;
    }
}

namespace Vie\Repository {
    final class ActivityLogRepository
    {
        /** @var list<array<string,mixed>> */
        public array $rows = [];

        public function create(array $data): array
        {
            $this->rows[] = $data;
            return $data + ['id' => count($this->rows)];
        }
    }

    final class BookingQuoteRepository
    {
        /** @var array<int,array<string,mixed>> */
        public array $quotes = [];

        public function find(int $id): ?array
        {
            return $this->quotes[$id] ?? null;
        }
    }

    final class BookingQuotePaymentRepository
    {
        /** @var array<int,array<string,mixed>> */
        public array $intents = [];
        /** @var array<string,array<string,mixed>> */
        public array $receiptsByTx = [];

        public function find(int $id): ?array
        {
            return $this->intents[$id] ?? null;
        }

        public function findReceiptByTransaction(string $txId): ?array
        {
            return $this->receiptsByTx[$txId] ?? null;
        }
    }

    final class OrderRepository
    {
        /** @var array<int,array<string,mixed>> */
        public array $orders = [];

        public function find(int $id): ?array
        {
            return $this->orders[$id] ?? null;
        }

        public function findByCode(string $code): ?array
        {
            foreach ($this->orders as $order) {
                if (($order['code'] ?? '') === $code) {
                    return $order;
                }
            }
            return null;
        }
    }

    final class OrderItemRepository
    {
        /** @var array<int,list<array<string,mixed>>> */
        public array $itemsByOrder = [];

        public function all(array $params = []): array
        {
            $orderId = (int) ($params['order_id'] ?? 0);
            return ['data' => $this->itemsByOrder[$orderId] ?? []];
        }
    }

    final class PaymentLogRepository
    {
        /** @var array<int,array<string,mixed>> */
        public array $payments = [];

        public function find(int $id): ?array
        {
            return $this->payments[$id] ?? null;
        }
    }

    final class HotelRepository
    {
        public function find(int $id): ?array
        {
            return $id > 0 ? ['id' => $id, 'name' => 'Imperial Hotel Vũng Tàu'] : null;
        }
    }

    final class RoomRepository
    {
        public function find(int $id): ?array
        {
            return $id > 0 ? ['id' => $id, 'name' => 'Deluxe Ocean View'] : null;
        }
    }

    final class SepayWebhookEventRepository
    {
        /** @var array<string,array<string,mixed>> */
        public array $eventsBySepayId = [];
        private int $nextId = 1;

        public function create(string $sepayId, string $rawPayload, array $payload): array
        {
            if (isset($this->eventsBySepayId[$sepayId])) {
                return ['event' => $this->eventsBySepayId[$sepayId], 'duplicate' => true];
            }
            $id = $this->nextId++;
            $event = [
                'id'            => $id,
                'sepay_id'      => $sepayId,
                'object_code'   => (string) ($payload['code'] ?? ''),
                'raw_payload'   => $rawPayload,
                'payload_hash'  => hash('sha256', $rawPayload),
                'status'        => 'pending',
                'review_reason' => null,
            ];
            $this->eventsBySepayId[$sepayId] = $event;
            return ['event' => $event, 'duplicate' => false];
        }

        public function markReview(int $id, string $reason): void
        {
            foreach ($this->eventsBySepayId as $k => $ev) {
                if ($ev['id'] === $id) {
                    $this->eventsBySepayId[$k]['status'] = 'review';
                    $this->eventsBySepayId[$k]['review_reason'] = $reason;
                }
            }
        }

        public function markProcessed(int $id): void
        {
            foreach ($this->eventsBySepayId as $k => $ev) {
                if ($ev['id'] === $id) {
                    $this->eventsBySepayId[$k]['status'] = 'processed';
                }
            }
        }

        public function markFailed(int $id, string $message): void
        {
            foreach ($this->eventsBySepayId as $k => $ev) {
                if ($ev['id'] === $id) {
                    $this->eventsBySepayId[$k]['status'] = 'failed';
                    $this->eventsBySepayId[$k]['error_message'] = $message;
                }
            }
        }

        public function pending(int $limit = 50): array
        {
            unset($limit);
            return [];
        }
    }
}

namespace Vie\Service\Order {
    final class OrderService {}
}

namespace Vie\Service\Payment {
    final class PaymentLedger {}
}

namespace {
    require __DIR__ . '/../../src/Support/Money.php';
    require __DIR__ . '/../../src/Service/HookRegistry.php';
    require __DIR__ . '/../../src/Service/Settings/EmailSettings.php';
    require __DIR__ . '/../../src/Service/Settings/SourceSettings.php';
    require __DIR__ . '/../../src/Service/Settings/InvoiceSettings.php';
    require __DIR__ . '/../../src/Service/Settings/SepaySettings.php';
    require __DIR__ . '/../../src/Service/Payment/SepayWebhookSignature.php';
    require __DIR__ . '/../../src/Service/Payment/SepayWebhook.php';
    require __DIR__ . '/../../src/Email/EmailQueue.php';
    require __DIR__ . '/../../src/Email/MailService.php';
    require __DIR__ . '/../../src/Email/TemplateRenderer.php';
    require __DIR__ . '/../../src/Email/QuoteEmailService.php';
    require __DIR__ . '/../../src/Email/PaymentReviewNotifier.php';
    require __DIR__ . '/../../src/Email/OrderEmailService.php';
    require __DIR__ . '/../../src/Email/Fixtures.php';

    use Vie\Email\EmailQueue;
    use Vie\Email\Fixtures;
    use Vie\Email\MailService;
    use Vie\Email\OrderEmailService;
    use Vie\Email\PaymentReviewNotifier;
    use Vie\Email\QuoteEmailService;
    use Vie\Email\TemplateRenderer;
    use Vie\Repository\ActivityLogRepository;
    use Vie\Repository\BookingQuotePaymentRepository;
    use Vie\Repository\BookingQuoteRepository;
    use Vie\Repository\HotelRepository;
    use Vie\Repository\OrderItemRepository;
    use Vie\Repository\OrderRepository;
    use Vie\Repository\PaymentLogRepository;
    use Vie\Repository\RoomRepository;
    use Vie\Repository\SepayWebhookEventRepository;
    use Vie\Service\HookRegistry;
    use Vie\Service\Order\OrderService;
    use Vie\Service\Payment\PaymentLedger;
    use Vie\Service\Payment\SepayWebhook;
    use Vie\Service\Payment\SepayWebhookSignature;
    use Vie\Service\Settings\EmailSettings;
    use Vie\Service\Settings\InvoiceSettings;
    use Vie\Service\Settings\SepaySettings;
    use Vie\Service\Settings\SourceSettings;

    $pass = 0;
    $fail = 0;
    $assert = static function (string $name, bool $condition, string $detail = '') use (&$pass, &$fail): void {
        if ($condition) {
            echo "  ✓ {$name}\n";
            $pass++;
            return;
        }
        echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
        $fail++;
    };

    $resetState = static function (): void {
        $GLOBALS['paymail_options'] = [
            'blogname'    => 'Vielimousine',
            'admin_email' => 'owner@vielimousine.test',
            'vie_email_settings' => wp_json_encode([
                'from_name'        => 'Vielimousine',
                'from_email'       => 'noreply@vielimousine.test',
                'admin_recipients' => ['owner@vielimousine.test', 'accounting@vielimousine.test'],
            ]),
        ];
        $GLOBALS['paymail_scheduled'] = [];
        $GLOBALS['paymail_sent_mails'] = [];
        $GLOBALS['paymail_mail_queue_results'] = [];
        $GLOBALS['paymail_cron_spawns'] = 0;
        $GLOBALS['paymail_doing_cron'] = false;
        $GLOBALS['paymail_dispatched_actions'] = [];
    };

    $makeQuoteService = static function (?BookingQuoteRepository &$quoteRepo = null, ?BookingQuotePaymentRepository &$payRepo = null): QuoteEmailService {
        $settings = new EmailSettings();
        $activity = new ActivityLogRepository();
        $mail     = new MailService($settings, $activity);
        $renderer = new TemplateRenderer($settings);
        $quoteRepo = new BookingQuoteRepository();
        $payRepo   = new BookingQuotePaymentRepository();
        return new QuoteEmailService($mail, $renderer, $settings, $quoteRepo, $payRepo);
    };

    // 1. QuoteEmailService: partial payment sends admin + customer mail with exact amounts, labels, link, and no internal leaks
    $resetState();
    $quoteService = $makeQuoteService($quoteRepo, $payRepo);
    $quoteRepo->quotes[15] = [
        'id'             => 15,
        'public_id'      => 'abcdef0123456789abcdef0123456789',
        'code'           => 'BQ-261124-A1B2C3',
        'title'          => 'Combo Vũng Tàu 2N1Đ',
        'customer_name'  => 'Trần Thị Khách',
        'customer_phone' => '0912345678',
        'customer_email' => 'khach@example.com',
        'trip_start'     => '2026-12-10',
        'trip_end'       => '2026-12-12',
        'total'          => 5_000_000,
        'paid_amount'    => 1_500_000,
        'cost_total'     => 3_200_000,
        'profit_total'   => 1_800_000,
        'internal_note'  => 'MAT_KHAU_DOI_TAC_NOI_BO_BI_MAT',
        'items'          => [[
            'hotel_name'       => 'Imperial Hotel Vũng Tàu',
            'room_name'        => 'Deluxe Ocean View',
            'checkin'          => '2026-12-10',
            'checkout'         => '2026-12-12',
            'pricing_snapshot' => ['cost_total' => 3_200_000],
        ]],
    ];
    $payRepo->receiptsByTx['TX-Q-100'] = [
        'id'              => 91,
        'quote_id'        => 15,
        'intent_id'       => 31,
        'invoice'         => 'VQ0123456789ABCDEF0123456789ABCD',
        'transaction_id'  => 'TX-Q-100',
        'received_amount' => 1_500_000,
        'paid_at'         => '2026-11-24 14:05:00',
    ];
    $payRepo->intents[31] = ['id' => 31, 'purpose' => 'deposit'];

    $quoteService->onQuotePaymentReceived(15, [
        'id'              => 91,
        'intent_id'       => 31,
        'transaction_id'  => 'TX-Q-100',
        'invoice'         => 'VQ0123456789ABCDEF0123456789ABCD',
        'received_amount' => 1_500_000,
        'purpose'         => 'deposit',
        'memo'            => 'IBFT VQ0123456789ABCDEF0123456789ABCD',
        'paid_at'         => '2026-11-24 14:05:00',
    ], $quoteRepo->quotes[15]);

    $assert(
        'onQuotePaymentReceived schedules cron job and spawns cron immediately',
        count($GLOBALS['paymail_scheduled']) === 1
            && $GLOBALS['paymail_scheduled'][0]['hook'] === QuoteEmailService::QUEUE_HOOK
            && $GLOBALS['paymail_cron_spawns'] === 1,
    );

    // Verify spawn_cron is skipped when already inside wp_doing_cron()
    $GLOBALS['paymail_doing_cron'] = true;
    $quoteService->onQuotePaymentReceived(15, ['received_amount' => 1_500_000], $quoteRepo->quotes[15]);
    $assert('spawn_cron is skipped when wp_doing_cron() is true', $GLOBALS['paymail_cron_spawns'] === 1);
    $GLOBALS['paymail_doing_cron'] = false;

    $job = $GLOBALS['paymail_scheduled'][0];
    $GLOBALS['paymail_scheduled'] = [];
    $quoteService->dispatchScheduled(...$job['args']);

    $assert('partial quote payment sends both admin and customer emails', count($GLOBALS['paymail_sent_mails']) === 2);
    $adminMail = $GLOBALS['paymail_sent_mails'][0];
    $custMail  = $GLOBALS['paymail_sent_mails'][1];
    $assert(
        'admin_quote_paid has expected recipients, subject, amounts, partial label, memo, time and SPA URL',
        $adminMail['to'] === ['owner@vielimousine.test', 'accounting@vielimousine.test']
            && $adminMail['subject'] === '[THU TIỀN] Báo giá #BQ-261124-A1B2C3 +1.500.000 ₫'
            && str_contains($adminMail['body'], 'BQ-261124-A1B2C3')
            && str_contains($adminMail['body'], 'Trần Thị Khách')
            && str_contains($adminMail['body'], '0912345678')
            && str_contains($adminMail['body'], 'khach@example.com')
            && str_contains($adminMail['body'], 'Imperial Hotel Vũng Tàu')
            && str_contains($adminMail['body'], '2026-12-10')
            && str_contains($adminMail['body'], '1.500.000 ₫')
            && str_contains($adminMail['body'], '5.000.000 ₫')
            && str_contains($adminMail['body'], '3.500.000 ₫')
            && str_contains($adminMail['body'], 'Thanh toán một phần')
            && str_contains($adminMail['body'], 'IBFT VQ0123456789ABCDEF0123456789ABCD')
            && str_contains($adminMail['body'], '24/11/2026 14:05:00')
            && str_contains($adminMail['body'], 'https://vielimousine.test/vie-admin/booking-quotes/15'),
    );
    $assert(
        'customer quote_paid contains thank-you, amounts and remaining balance without cost/profit/internal notes',
        $custMail['to'] === ['khach@example.com']
            && str_contains($custMail['subject'], 'BQ-261124-A1B2C3')
            && str_contains($custMail['body'], 'Cảm ơn')
            && str_contains($custMail['body'], '1.500.000 ₫')
            && str_contains($custMail['body'], '3.500.000 ₫')
            && !str_contains($custMail['body'], '3.200.000')
            && !str_contains($custMail['body'], '1.800.000')
            && !str_contains($custMail['body'], 'MAT_KHAU_DOI_TAC_NOI_BO_BI_MAT')
            && !str_contains($custMail['body'], 'Giá vốn')
            && !str_contains($custMail['body'], 'Lợi nhuận'),
    );

    // 2. Full payment label ("Đã thanh toán") + missing customer email sends admin only
    $resetState();
    $quoteService = $makeQuoteService($quoteRepo, $payRepo);
    $quoteRepo->quotes[16] = [
        'id'             => 16,
        'public_id'      => '11112222333344445555666677778888',
        'code'           => 'BQ-261124-FULL',
        'title'          => 'Gói Hạ Long',
        'customer_name'  => 'Lê Văn Không Email',
        'customer_phone' => '0988888888',
        'customer_email' => '',
        'total'          => 2_000_000,
        'paid_amount'    => 2_000_000,
        'items'          => [],
    ];
    $quoteService->dispatchScheduled(16, 'quote_payment_received', [
        'amount'  => 2_000_000,
        'invoice' => 'VQ111122223333444455556666777788',
        'paid_at' => '2026-11-24 15:00:00',
    ], 0);
    $assert(
        'no customer mail sent and no retry scheduled when customer email is missing',
        count($GLOBALS['paymail_sent_mails']) === 1
            && $GLOBALS['paymail_sent_mails'][0]['to'] === ['owner@vielimousine.test', 'accounting@vielimousine.test']
            && str_contains($GLOBALS['paymail_sent_mails'][0]['body'], 'Đã thanh toán')
            && $GLOBALS['paymail_scheduled'] === [],
    );

    // 3. False send triggers reschedule AND retry only resends the failed audience
    $resetState();
    $quoteService = $makeQuoteService($quoteRepo, $payRepo);
    $quoteRepo->quotes[17] = [
        'id'             => 17,
        'public_id'      => 'aaaa2222333344445555666677778888',
        'code'           => 'BQ-261124-RETRY',
        'customer_name'  => 'Phạm Thị Retry',
        'customer_phone' => '0977777777',
        'customer_email' => 'retry-customer@example.com',
        'total'          => 4_000_000,
        'paid_amount'    => 4_000_000,
        'items'          => [],
    ];
    // 1st wp_mail (admin) => true, 2nd wp_mail (customer) => false
    $GLOBALS['paymail_mail_queue_results'] = [true, false];
    $quoteService->dispatchScheduled(17, 'quote_payment_received', [
        'amount'  => 4_000_000,
        'invoice' => 'VQAAAA22223333444455556666777788',
        'paid_at' => '2026-11-24 15:10:00',
    ], 0);

    $assert(
        'false result from MailService::send triggers bounded reschedule with succeeded audience recorded',
        count($GLOBALS['paymail_sent_mails']) === 2
            && $GLOBALS['paymail_sent_mails'][0]['ok'] === true
            && $GLOBALS['paymail_sent_mails'][1]['ok'] === false
            && count($GLOBALS['paymail_scheduled']) === 1
            && $GLOBALS['paymail_scheduled'][0]['args'][3] === 1
            && ($GLOBALS['paymail_scheduled'][0]['args'][2]['sent'] ?? null) === ['admin'],
        json_encode($GLOBALS['paymail_scheduled']),
    );

    // Execute retry attempt 1: wp_mail succeeds; ONLY customer should receive an email
    $retryJob = $GLOBALS['paymail_scheduled'][0];
    $GLOBALS['paymail_scheduled'] = [];
    $GLOBALS['paymail_sent_mails'] = [];
    $GLOBALS['paymail_mail_queue_results'] = [true];
    $quoteService->dispatchScheduled(...$retryJob['args']);

    $assert(
        'retry only resends failed customer audience and skips already-sent admin mail',
        count($GLOBALS['paymail_sent_mails']) === 1
            && $GLOBALS['paymail_sent_mails'][0]['to'] === ['retry-customer@example.com']
            && $GLOBALS['paymail_scheduled'] === [],
    );

    // Exhausted retries (attempt == MAX_RETRY) do not reschedule infinitely
    $GLOBALS['paymail_mail_queue_results'] = [false];
    $quoteService->dispatchScheduled(17, 'quote_payment_received', ['amount' => 4_000_000, 'sent' => ['admin']], EmailQueue::MAX_RETRY);
    $assert('exhausted attempt does not schedule further retries', $GLOBALS['paymail_scheduled'] === []);

    // 4. PaymentReviewNotifier + SepayWebhook review notification & idempotency
    $resetState();
    $GLOBALS['paymail_options']['vie_sepay_webhook_secret'] = 'test-sepay-secret';
    $GLOBALS['paymail_options']['vie_invoice_settings'] = wp_json_encode([
        'bank_name'    => 'VCB',
        'bank_code'    => 'VCB',
        'bank_account' => '0123456789',
        'bank_holder'  => 'VIE LIMOUSINE',
    ]);
    $settings = new EmailSettings();
    $activity = new ActivityLogRepository();
    $notifier = new PaymentReviewNotifier(
        new MailService($settings, $activity),
        new TemplateRenderer($settings),
        $settings,
    );
    add_action(HookRegistry::PAYMENT_NEEDS_REVIEW, [$notifier, 'onPaymentNeedsReview']);

    $orderRepo = new OrderRepository();
    $orderRepo->orders[42] = [
        'id'          => 42,
        'code'        => 'VIE2611240042',
        'status'      => 'pending',
        'total'       => 1_000_000,
        'paid_amount' => 800_000, // remaining = 200_000
    ];
    $eventRepo = new SepayWebhookEventRepository();
    $webhook = new SepayWebhook(
        new SepaySettings(),
        $orderRepo,
        new PaymentLedger(),
        $activity,
        new SepayWebhookSignature(),
        $eventRepo,
        new InvoiceSettings(),
    );

    $overpayPayload = [
        'id'              => 'SEPAY-TX-OVERPAY-1',
        'code'            => 'VIE2611240042',
        'content'         => 'CK thanh toan VIE2611240042 du tien',
        'transferType'    => 'in',
        'transferAmount'  => 500_000,
        'accountNumber'   => '0123456789',
        'referenceCode'   => 'FT263289999',
        'transactionDate' => '2026-11-24T15:30:00+07:00',
    ];
    $rawBody = wp_json_encode($overpayPayload);
    $ts      = (string) time();
    $sig     = 'sha256=' . hash_hmac('sha256', $ts . '.' . $rawBody, 'test-sepay-secret');

    $whRes1 = $webhook->handleRaw($rawBody, $sig, $ts, '127.0.0.1');
    $assert(
        'SepayWebhook amount_mismatch marks review and schedules PaymentReviewNotifier once',
        $whRes1 === ['accepted' => true, 'reason' => 'amount_mismatch']
            && count($GLOBALS['paymail_scheduled']) === 1
            && $GLOBALS['paymail_scheduled'][0]['hook'] === PaymentReviewNotifier::QUEUE_HOOK,
    );

    // Replay of identical webhook must NOT fire vie_payment_needs_review again
    $whRes2 = $webhook->handleRaw($rawBody, $sig, $ts, '127.0.0.1');
    $assert(
        'SepayWebhook idempotent replay does not fire review notification twice',
        $whRes2 === ['accepted' => true, 'reason' => 'duplicate_ignored']
            && count($GLOBALS['paymail_scheduled']) === 1,
    );

    $reviewJob = $GLOBALS['paymail_scheduled'][0];
    $GLOBALS['paymail_scheduled'] = [];
    $notifier->dispatchScheduled(...$reviewJob['args']);

    $assert('PaymentReviewNotifier sends admin alert email', count($GLOBALS['paymail_sent_mails']) === 1);
    $alertMail = $GLOBALS['paymail_sent_mails'][0];
    $assert(
        'admin_payment_review includes Vietnamese reason, amount, memo, reference, matched order and ledger link',
        $alertMail['subject'] === '[CẦN KIỂM TRA] Tiền vào chưa khớp: 500.000 ₫'
            && str_contains($alertMail['body'], 'Sai số tiền hoặc vượt số tiền còn phải thu')
            && str_contains($alertMail['body'], '500.000 ₫')
            && str_contains($alertMail['body'], 'CK thanh toan VIE2611240042 du tien')
            && str_contains($alertMail['body'], 'FT263289999')
            && str_contains($alertMail['body'], 'Đơn hàng #VIE2611240042')
            && str_contains($alertMail['body'], 'https://vielimousine.test/vie-admin/orders/42')
            && str_contains($alertMail['body'], 'https://vielimousine.test/vie-admin/payments-ledger'),
    );

    // 5. OrderEmailService reliability + dead deposit status check
    $resetState();
    $settings = new EmailSettings();
    $orderRepo = new OrderRepository();
    $payLogRepo = new PaymentLogRepository();
    $orderEmail = new OrderEmailService(
        new MailService($settings, new ActivityLogRepository()),
        new TemplateRenderer($settings),
        $settings,
        new OrderService(),
        new OrderItemRepository(),
        $payLogRepo,
        new HotelRepository(),
        new RoomRepository(),
        $orderRepo,
        new SourceSettings(),
    );
    $orderRepo->orders[88] = [
        'id'             => 88,
        'code'           => 'VIE-ORD-88',
        'customer_name'  => 'Nguyễn Đơn Hàng',
        'customer_phone' => '0909090909',
        'customer_email' => 'order-cust@example.com',
        'total'          => 3_000_000,
        'paid_amount'    => 1_000_000,
        'payment_status' => 'partial',
    ];
    $payLogRepo->payments[5] = ['id' => 5, 'type' => 'payment', 'amount' => 1_000_000, 'method' => 'bank_transfer'];
    $GLOBALS['paymail_mail_queue_results'] = [true, false];
    $orderEmail->dispatchScheduled(88, 'payment_logged', ['payment_id' => 5], 0);
    $assert(
        'OrderEmailService reschedules on false customer send without losing admin sent state',
        count($GLOBALS['paymail_sent_mails']) === 2
            && count($GLOBALS['paymail_scheduled']) === 1
            && ($GLOBALS['paymail_scheduled'][0]['args'][2]['sent'] ?? null) === ['admin'],
    );
    $orderRetry = $GLOBALS['paymail_scheduled'][0];
    $GLOBALS['paymail_scheduled'] = [];
    $GLOBALS['paymail_sent_mails'] = [];
    $GLOBALS['paymail_mail_queue_results'] = [true];
    $orderEmail->dispatchScheduled(...$orderRetry['args']);
    $assert(
        'OrderEmailService retry sends only partial email to customer',
        count($GLOBALS['paymail_sent_mails']) === 1
            && $GLOBALS['paymail_sent_mails'][0]['to'] === ['order-cust@example.com'],
    );

    // 6. Template override key normalization (hyphen vs underscore) & Fixtures preview
    $resetState();
    $settings = new EmailSettings();
    $settings->update([
        'templates' => [
            'admin_paid' => [
                'enabled' => true,
                'subject' => '[TÙY CHỈNH] Đơn #{order_code}',
                'body'    => '<p>Body tùy chỉnh cho {customer_name}: {payment_amount}</p>',
            ],
            'admin_quote_paid' => [
                'enabled' => true,
                'subject' => '[TÙY CHỈNH BG] #{quote_code}',
                'body'    => '<p>Báo giá {quote_code} đã thu {payment_amount}</p>',
            ],
        ],
    ]);
    $renderer = new TemplateRenderer($settings);
    $renderedHyphen = $renderer->render('admin-paid', [
        'customer_name'  => 'Khách <script>alert(1)</script>',
        'payment_amount' => '900.000 ₫',
        'order_code'     => 'VIE-99',
    ]);
    $renderedQuoteHyphen = $renderer->render('admin-quote-paid', [
        'quote_code'     => 'BQ-99',
        'payment_amount' => '1.200.000 ₫',
    ]);
    $subjectHyphen = $renderer->renderSubject('admin-paid', 'DEFAULT', ['order_code' => 'VIE-99']);
    $assert(
        'body and subject overrides apply even when template name is hyphenated and escape HTML placeholders',
        str_contains($renderedHyphen, 'Body tùy chỉnh cho Khách &lt;script&gt;alert(1)&lt;/script&gt;: 900.000 ₫')
            && str_contains($renderedQuoteHyphen, 'Báo giá BQ-99 đã thu 1.200.000 ₫')
            && $subjectHyphen === '[TÙY CHỈNH] Đơn #VIE-99',
    );

    $fixtures = new Fixtures();
    foreach (['admin_quote_paid', 'quote_paid', 'admin_payment_review'] as $tplKey) {
        $previewCtx = $fixtures->sampleForTemplate($tplKey);
        $html = (new TemplateRenderer(new EmailSettings()))->render(str_replace('_', '-', $tplKey), $previewCtx);
        $assert("Fixtures preview renders {$tplKey} non-empty", $html !== '' && str_contains($html, 'Vielimousine'));
    }

    echo "\n--- Payment email notifications: {$pass} passed, {$fail} failed ---\n";
    exit($fail === 0 ? 0 : 1);
}
