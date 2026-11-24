<?php
declare(strict_types=1);

/**
 * Offline SQLite-backed unit tests for FIX-PAY:
 * - PAY-1: Row lock (SELECT ... FOR UPDATE) in PaymentLedger, concurrent overpayment & cancelled-order races -> review, CAS auto-confirm
 * - PAY-4: Manual payment created_by, paid_at default/validation, refund/void cap at refundable amount, reject draft
 * - PAY-5: PaymentLedger derives 'refunded' on full refund and clears stale paid_at when payment_status != 'paid'
 * - PAY-11: OrderEmailService subscribes to ORDER_COMPLETED and sends completed.php via EmailQueue
 * - PAY-14: Email quantity unit labels ("đêm" only when unit is nights; "phòng" for room/combo; per item type) & summed order_description counts
 * - ORD-10: SepayWebhook routes no_show and draft orders to manual review exactly like cancelled (while replays stay duplicate_ignored)
 * - ADM1-19: PaymentLogRepository list supports validated `hotel_ids` CSV filter and returns per-row `hotel_ids`
 */

namespace {
    const ARRAY_A = 'ARRAY_A';
    define('VIE_CHILD_PATH', dirname(__DIR__, 3));

    if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
        echo "--- Payment ledger & webhook fixes: SKIP (pdo_sqlite unavailable) ---\n";
        exit(0);
    }

    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'Vie\\')) {
            $rel  = str_replace('\\', '/', substr($class, 4));
            $file = __DIR__ . '/../../src/' . $rel . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    });

    final class FixPayTestEnv
    {
        public static int $currentUserId = 17;
        public static string $mysqlNow = '2026-11-24 14:30:00';
        public static string $utcNow   = '2026-11-24 07:30:00';
        /** @var array<string,mixed> */
        public static array $options = [];
        /** @var list<array{hook:string,args:array<int,mixed>}> */
        public static array $firedHooks = [];
        /** @var array<string,list<callable>> */
        public static array $listeners = [];
        /** @var list<array{timestamp:int,hook:string,args:array<int,mixed>}> */
        public static array $scheduled = [];
        /** @var list<array{to:list<string>,subject:string,body:string,headers:array<int,string>,ok:bool}> */
        public static array $sentMails = [];
        /** @var list<bool> */
        public static array $mailResults = [];
        public static int $cronSpawns = 0;

        public static function reset(): void
        {
            self::$currentUserId = 17;
            self::$mysqlNow = '2026-11-24 14:30:00';
            self::$utcNow   = '2026-11-24 07:30:00';
            self::$firedHooks = [];
            self::$listeners = [];
            self::$scheduled = [];
            self::$sentMails = [];
            self::$mailResults = [];
            self::$cronSpawns = 0;
            self::$options = [
                'blogname'                 => 'Vielimousine',
                'admin_email'              => 'owner@vielimousine.test',
                'vie_sepay_webhook_secret' => 'fix-pay-secret',
                'vie_sepay_auto_confirm'   => true,
                'vie_invoice_settings'     => json_encode([
                    'bank_name'    => 'VCB',
                    'bank_code'    => 'VCB',
                    'bank_account' => '0123456789',
                    'bank_holder'  => 'VIE LIMOUSINE',
                ]),
                'vie_email_settings'       => json_encode([
                    'from_name'        => 'Vielimousine',
                    'from_email'       => 'noreply@vielimousine.test',
                    'admin_recipients' => ['owner@vielimousine.test'],
                ]),
            ];
        }
    }

    final class WP_REST_Response
    {
        /** @var array<string,string> */
        private array $headers = [];

        public function __construct(private mixed $data = [], private int $status = 200)
        {
        }

        public function header(string $key, string $value): void
        {
            $this->headers[$key] = $value;
        }

        public function get_data(): mixed
        {
            return $this->data;
        }

        public function get_status(): int
        {
            return $this->status;
        }
    }

    final class WP_REST_Request
    {
        /** @var array<string,mixed> */
        private array $params = [];
        private mixed $jsonParams = null;

        public function __construct(string $method = 'GET', string $route = '')
        {
            unset($method, $route);
        }

        public function set_param(string $key, mixed $val): void
        {
            $this->params[$key] = $val;
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }

        /** @param array<string,mixed> $params */
        public function set_params(array $params): void
        {
            $this->params = $params;
        }

        /** @return array<string,mixed> */
        public function get_params(): array
        {
            return $this->params;
        }

        public function set_json_params(mixed $data): void
        {
            $this->jsonParams = $data;
        }

        public function get_json_params(): mixed
        {
            return $this->jsonParams;
        }
    }

    function wp_generate_uuid4(): string
    {
        return 'fix-pay-uuid';
    }

    function wp_date(string $format, ?int $timestamp = null): string
    {
        $dt = new \DateTimeImmutable(
            $timestamp !== null ? '@' . $timestamp : FixPayTestEnv::$mysqlNow,
            new \DateTimeZone('Asia/Ho_Chi_Minh')
        );
        return $dt->setTimezone(new \DateTimeZone('Asia/Ho_Chi_Minh'))->format($format);
    }

    function wp_timezone(): \DateTimeZone
    {
        return new \DateTimeZone('Asia/Ho_Chi_Minh');
    }

    function current_time(string $type, bool $gmt = false): string
    {
        if ($type === 'mysql') {
            return $gmt ? FixPayTestEnv::$utcNow : FixPayTestEnv::$mysqlNow;
        }
        return '2026-11-24T14:30:00+07:00';
    }

    function get_current_user_id(): int
    {
        return FixPayTestEnv::$currentUserId;
    }

    function get_userdata(int $userId): ?object
    {
        return $userId > 0 ? (object) ['display_name' => 'Staff #' . $userId] : null;
    }

    function get_option(string $key, mixed $default = false): mixed
    {
        return FixPayTestEnv::$options[$key] ?? $default;
    }

    function update_option(string $key, mixed $value, bool $autoload = true): bool
    {
        unset($autoload);
        FixPayTestEnv::$options[$key] = $value;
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
        FixPayTestEnv::$listeners[$tag][] = $cb;
    }

    function do_action(string $tag, mixed ...$args): void
    {
        FixPayTestEnv::$firedHooks[] = ['hook' => $tag, 'args' => $args];
        foreach (FixPayTestEnv::$listeners[$tag] ?? [] as $cb) {
            $cb(...$args);
        }
    }

    function wp_schedule_single_event(int $timestamp, string $hook, array $args = []): bool
    {
        FixPayTestEnv::$scheduled[] = [
            'timestamp' => $timestamp,
            'hook'      => $hook,
            'args'      => $args,
        ];
        return true;
    }

    function wp_doing_cron(): bool
    {
        return false;
    }

    function spawn_cron(): bool
    {
        FixPayTestEnv::$cronSpawns++;
        return true;
    }

    function wp_mail(mixed $to, string $subject, string $message, array $headers = []): bool
    {
        $ok = FixPayTestEnv::$mailResults !== []
            ? (bool) array_shift(FixPayTestEnv::$mailResults)
            : true;
        FixPayTestEnv::$sentMails[] = [
            'to'      => is_array($to) ? array_values($to) : [(string) $to],
            'subject' => $subject,
            'body'    => $message,
            'headers' => $headers,
            'ok'      => $ok,
        ];
        return $ok;
    }

    final class FixPaySqliteWpdb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public int $rows_affected = 0;
        public bool $inTransaction = false;
        /** @var list<array{sql:string,in_tx:bool}> */
        public array $forUpdateQueries = [];
        /** @var null|callable(FixPaySqliteWpdb):void */
        public $beforeForUpdateHook = null;

        public function __construct(public readonly \PDO $pdo)
        {
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        }

        public function prepare(string $sql, mixed ...$values): string
        {
            if (count($values) === 1 && is_array($values[0])) {
                $values = $values[0];
            }
            $index = 0;
            return (string) preg_replace_callback(
                '/%(?:\d+\$)?([dfs])/',
                function (array $match) use (&$index, $values, $sql): string {
                    if (!array_key_exists($index, $values)) {
                        throw new \RuntimeException('Missing SQL prepare value in: ' . $sql);
                    }
                    $value = $values[$index++];
                    return match ($match[1]) {
                        'd' => (string) (int) $value,
                        'f' => (string) (float) $value,
                        default => $value === null ? 'NULL' : $this->pdo->quote((string) $value),
                    };
                },
                $sql,
            );
        }

        public function insert(string $table, array $data, array|string|null $format = null): int|false
        {
            unset($format);
            $this->last_error = '';
            $this->insert_id = 0;
            $this->rows_affected = 0;
            try {
                $cols = array_keys($data);
                $phs  = array_map(static fn(string $c): string => ':' . $c, $cols);
                $stmt = $this->pdo->prepare(
                    'INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $phs) . ')'
                );
                foreach ($data as $col => $val) {
                    $type = $val === null ? \PDO::PARAM_NULL : (is_int($val) || is_bool($val) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
                    $stmt->bindValue(':' . $col, is_bool($val) ? (int) $val : $val, $type);
                }
                $stmt->execute();
                $this->rows_affected = $stmt->rowCount();
                $this->insert_id = (int) $this->pdo->lastInsertId();
                return $this->rows_affected;
            } catch (\Throwable $e) {
                $this->last_error = $e->getMessage();
                return false;
            }
        }

        public function update(string $table, array $data, array $where, array|string|null $format = null, array|string|null $whereFormat = null): int|false
        {
            unset($format, $whereFormat);
            $sets = [];
            $preds = [];
            $vals = [];
            foreach ($data as $col => $val) {
                if ($val === null) {
                    $sets[] = "{$col} = NULL";
                } else {
                    $sets[] = "{$col} = %s";
                    $vals[] = $val;
                }
            }
            foreach ($where as $col => $val) {
                $preds[] = "{$col} = %s";
                $vals[] = $val;
            }
            return $this->query($this->prepare(
                'UPDATE ' . $table . ' SET ' . implode(', ', $sets) . ' WHERE ' . implode(' AND ', $preds),
                ...$vals
            ));
        }

        public function query(string $sql): int|false
        {
            $this->last_error = '';
            $this->rows_affected = 0;
            $norm = strtoupper(trim($sql));
            if ($norm === 'START TRANSACTION') {
                $this->inTransaction = true;
                return $this->pdo->exec('BEGIN IMMEDIATE');
            }
            if ($norm === 'COMMIT') {
                $this->inTransaction = false;
                return $this->pdo->commit() ? 0 : false;
            }
            if ($norm === 'ROLLBACK') {
                $this->inTransaction = false;
                if (!$this->pdo->inTransaction()) {
                    return 0;
                }
                return $this->pdo->rollBack() ? 0 : false;
            }
            $this->rows_affected = (int) $this->pdo->exec($this->translateSql($sql));
            return $this->rows_affected;
        }

        public function get_row(string $sql, string $output = ARRAY_A): ?array
        {
            unset($output);
            $rows = $this->select($sql);
            return $rows[0] ?? null;
        }

        public function get_results(string $sql, string $output = ARRAY_A): array
        {
            unset($output);
            return $this->select($sql);
        }

        public function get_var(string $sql): mixed
        {
            $rows = $this->select($sql);
            return $rows === [] ? null : (array_values($rows[0])[0] ?? null);
        }

        private function select(string $sql): array
        {
            if (preg_match('/\bFOR\s+UPDATE\s*$/i', trim($sql))) {
                $this->forUpdateQueries[] = [
                    'sql'   => trim($sql),
                    'in_tx' => $this->inTransaction,
                ];
                if ($this->beforeForUpdateHook !== null) {
                    $hook = $this->beforeForUpdateHook;
                    $this->beforeForUpdateHook = null;
                    $hook($this);
                }
            }
            $stmt = $this->pdo->query($this->translateSql($sql));
            return $stmt === false ? [] : $stmt->fetchAll();
        }

        private function translateSql(string $sql): string
        {
            return preg_replace('/\s+FOR\s+UPDATE\s*$/i', '', trim($sql)) ?? trim($sql);
        }
    }

    use Vie\Container;
    use Vie\DTO\PaymentRequest;
    use Vie\Email\MailService;
    use Vie\Email\OrderEmailService;
    use Vie\Email\TemplateRenderer;
    use Vie\Http\Controllers\PaymentLogController;
    use Vie\Repository\ActivityLogRepository;
    use Vie\Repository\CouponRepository;
    use Vie\Repository\CouponUsageRepository;
    use Vie\Repository\CustomerRepository;
    use Vie\Repository\HotelRepository;
    use Vie\Repository\OrderItemRepository;
    use Vie\Repository\OrderRepository;
    use Vie\Repository\PaymentLogRepository;
    use Vie\Repository\RepositoryException;
    use Vie\Repository\RoomPriceRepository;
    use Vie\Repository\RoomRepository;
    use Vie\Repository\SepayWebhookEventRepository;
    use Vie\Repository\SurchargePriceRepository;
    use Vie\Repository\SurchargeRepository;
    use Vie\Repository\TicketPriceRepository;
    use Vie\Service\Coupon\CouponService;
    use Vie\Service\HookRegistry;
    use Vie\Service\Order\OrderCodeGenerator;
    use Vie\Service\Order\OrderService;
    use Vie\Service\Order\OrderStateMachine;
    use Vie\Service\Payment\PaymentLedger;
    use Vie\Service\Payment\PaymentService;
    use Vie\Service\Payment\SepayWebhook;
    use Vie\Service\Payment\SepayWebhookSignature;
    use Vie\Service\Pricing\PriceCalculator;
    use Vie\Service\Settings\EmailSettings;
    use Vie\Service\Settings\InvoiceSettings;
    use Vie\Service\Settings\SepaySettings;
    use Vie\Service\Settings\SourceSettings;

    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec("
        CREATE TABLE wp_vie_hotel (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            address TEXT DEFAULT '',
            contact_phone TEXT DEFAULT '',
            contact_email TEXT DEFAULT '',
            star_rating INTEGER DEFAULT 5,
            default_checkin TEXT DEFAULT '14:00',
            default_checkout TEXT DEFAULT '12:00',
            cancellation_policy TEXT DEFAULT NULL,
            pricing_policy TEXT DEFAULT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_room (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            hotel_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_order (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code TEXT UNIQUE,
            idempotency_key TEXT UNIQUE,
            customer_id INTEGER DEFAULT NULL,
            customer_phone TEXT NOT NULL,
            customer_name TEXT NOT NULL,
            customer_email TEXT DEFAULT NULL,
            customer_vat TEXT DEFAULT NULL,
            sales_user_id INTEGER DEFAULT NULL,
            source TEXT NOT NULL DEFAULT 'website',
            checkin TEXT DEFAULT NULL,
            checkout TEXT DEFAULT NULL,
            nights INTEGER DEFAULT 0,
            adults INTEGER NOT NULL DEFAULT 2,
            children INTEGER NOT NULL DEFAULT 0,
            child_ages TEXT DEFAULT NULL,
            customer_note TEXT DEFAULT NULL,
            internal_note TEXT DEFAULT NULL,
            pickup TEXT DEFAULT NULL,
            dropoff TEXT DEFAULT NULL,
            subtotal REAL NOT NULL DEFAULT 0,
            discount REAL NOT NULL DEFAULT 0,
            tax REAL NOT NULL DEFAULT 0,
            total REAL NOT NULL DEFAULT 0,
            cost_total REAL NOT NULL DEFAULT 0,
            profit_total REAL NOT NULL DEFAULT 0,
            currency TEXT NOT NULL DEFAULT 'VND',
            coupon_id INTEGER DEFAULT NULL,
            coupon_code TEXT DEFAULT NULL,
            payment_status TEXT NOT NULL DEFAULT 'pending',
            paid_amount REAL NOT NULL DEFAULT 0,
            paid_at TEXT DEFAULT NULL,
            partner_payment_status TEXT NOT NULL DEFAULT 'not_created',
            invoice_number TEXT DEFAULT NULL,
            voucher_code TEXT DEFAULT NULL,
            checkin_code TEXT DEFAULT NULL,
            checkin_code_sent_at TEXT DEFAULT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            confirmed_at TEXT DEFAULT NULL,
            cancelled_at TEXT DEFAULT NULL,
            cancel_reason TEXT DEFAULT NULL,
            completed_at TEXT DEFAULT NULL,
            created_by INTEGER DEFAULT NULL,
            ip TEXT DEFAULT NULL,
            user_agent TEXT DEFAULT NULL,
            draft_payload TEXT DEFAULT NULL,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_order_item (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            hotel_id INTEGER NOT NULL,
            room_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            booking_type TEXT NOT NULL,
            unit_label TEXT NOT NULL,
            quantity INTEGER NOT NULL,
            checkin TEXT NOT NULL,
            checkout TEXT NOT NULL,
            nights INTEGER NOT NULL,
            adults INTEGER NOT NULL,
            children INTEGER NOT NULL DEFAULT 0,
            child_ages TEXT DEFAULT NULL,
            room_subtotal REAL NOT NULL DEFAULT 0,
            extra_adult_total REAL NOT NULL DEFAULT 0,
            child_surcharge_total REAL NOT NULL DEFAULT 0,
            ticket_count INTEGER NOT NULL DEFAULT 0,
            ticket_subtotal REAL NOT NULL DEFAULT 0,
            line_discount REAL NOT NULL DEFAULT 0,
            line_total REAL NOT NULL DEFAULT 0,
            cost_total REAL NOT NULL DEFAULT 0,
            profit_total REAL NOT NULL DEFAULT 0,
            partner_name TEXT DEFAULT NULL,
            hotel_area TEXT DEFAULT NULL,
            supplier_booking_code TEXT DEFAULT NULL,
            pricing_snapshot TEXT NOT NULL DEFAULT '{}',
            status TEXT NOT NULL DEFAULT 'active',
            cancelled_at TEXT DEFAULT NULL,
            cancel_reason TEXT DEFAULT NULL,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_payment_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            type TEXT NOT NULL,
            amount REAL NOT NULL,
            method TEXT NOT NULL,
            gateway TEXT DEFAULT NULL,
            transaction_id TEXT DEFAULT NULL,
            note TEXT DEFAULT NULL,
            paid_at TEXT DEFAULT NULL,
            created_by INTEGER DEFAULT NULL,
            raw_payload TEXT DEFAULT NULL,
            webhook_event_id INTEGER DEFAULT NULL,
            created_at TEXT,
            UNIQUE(gateway, transaction_id)
        );
        CREATE TABLE wp_vie_sepay_webhook_event (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sepay_id TEXT NOT NULL UNIQUE,
            object_code TEXT DEFAULT NULL,
            raw_payload TEXT NOT NULL,
            payload_hash TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            review_reason TEXT DEFAULT NULL,
            error_message TEXT DEFAULT NULL,
            created_at TEXT,
            updated_at TEXT
        );
        CREATE TABLE wp_vie_activity_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            actor_user_id INTEGER NOT NULL DEFAULT 0,
            entity_type TEXT NOT NULL,
            entity_id INTEGER NOT NULL DEFAULT 0,
            action TEXT NOT NULL,
            before_json TEXT DEFAULT NULL,
            after_json TEXT DEFAULT NULL,
            ip TEXT DEFAULT NULL,
            user_agent TEXT DEFAULT NULL,
            created_at TEXT, updated_at TEXT
        );
    ");

    FixPayTestEnv::reset();
    $wpdb = new FixPaySqliteWpdb($pdo);
    $GLOBALS['wpdb'] = $wpdb;

    $hotelRepo      = new HotelRepository();
    $roomRepo       = new RoomRepository();
    $orderRepo      = new OrderRepository();
    $itemRepo       = new OrderItemRepository();
    $paymentRepo    = new PaymentLogRepository();
    $activityRepo   = new ActivityLogRepository();
    $eventRepo      = new SepayWebhookEventRepository();
    $sepaySettings  = new SepaySettings();
    $invoiceSettings = new InvoiceSettings();
    $emailSettings  = new EmailSettings();
    $sourceSettings = new SourceSettings();

    $ledger         = new PaymentLedger($orderRepo, $paymentRepo, $activityRepo, $sepaySettings);
    $paymentService = new PaymentService($ledger);
    $webhook        = new SepayWebhook(
        $sepaySettings,
        $orderRepo,
        $ledger,
        $activityRepo,
        new SepayWebhookSignature(),
        $eventRepo,
        $invoiceSettings,
    );

    $orderService = new OrderService(
        $orderRepo,
        $itemRepo,
        new CustomerRepository(),
        $roomRepo,
        $hotelRepo,
        new RoomPriceRepository(),
        $paymentRepo,
        $activityRepo,
        new PriceCalculator($roomRepo, $hotelRepo, new RoomPriceRepository(), new SurchargeRepository(), new SurchargePriceRepository(), new TicketPriceRepository()),
        new CouponService(new CouponRepository(), new CouponUsageRepository()),
        new OrderCodeGenerator($orderRepo),
        new OrderStateMachine(),
        $ledger,
    );

    $orderEmail = new OrderEmailService(
        new MailService($emailSettings, $activityRepo),
        new TemplateRenderer($emailSettings),
        $emailSettings,
        $orderService,
        $itemRepo,
        $paymentRepo,
        $hotelRepo,
        $roomRepo,
        $orderRepo,
        $sourceSettings,
    );

    $ref = new \ReflectionProperty(Container::class, 'instances');
    $ref->setValue(null, [
        PaymentLogRepository::class => $paymentRepo,
        PaymentService::class       => $paymentService,
        OrderEmailService::class    => $orderEmail,
    ]);

    $pass = 0;
    $fail = 0;
    $assert = static function (string $name, bool $cond, string $detail = '') use (&$pass, &$fail): void {
        if ($cond) {
            echo "  ✓ {$name}\n";
            $pass++;
            return;
        }
        echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
        $fail++;
    };

    $sendSignedWebhook = static function (array $payload) use ($webhook): array {
        $raw = wp_json_encode($payload);
        $ts  = (string) time();
        $sig = 'sha256=' . hash_hmac('sha256', $ts . '.' . $raw, 'fix-pay-secret');
        return $webhook->handleRaw($raw, $sig, $ts, '127.0.0.1');
    };

    // Seed hotels & rooms
    $wpdb->insert('wp_vie_hotel', ['name' => 'Imperial Hotel Vũng Tàu']);
    $hotel1 = $wpdb->insert_id;
    $wpdb->insert('wp_vie_hotel', ['name' => 'Melia Hồ Tràm']);
    $hotel2 = $wpdb->insert_id;
    $wpdb->insert('wp_vie_hotel', ['name' => 'Pullman Vũng Tàu']);
    $hotel3 = $wpdb->insert_id;
    $wpdb->insert('wp_vie_room', ['hotel_id' => $hotel1, 'name' => 'Deluxe Ocean']);
    $room1 = $wpdb->insert_id;
    $wpdb->insert('wp_vie_room', ['hotel_id' => $hotel2, 'name' => 'Garden Villa']);
    $room2 = $wpdb->insert_id;
    $wpdb->insert('wp_vie_room', ['hotel_id' => $hotel3, 'name' => 'Executive Suite']);
    $room3 = $wpdb->insert_id;

    // =========================================================================
    // 1. PAY-1: Row lock (SELECT ... FOR UPDATE) inside TX, concurrent overpayment & cancelled-order races
    // =========================================================================
    $raceOrder = $orderRepo->create([
        'code'           => 'VIE2611240001RACE',
        'customer_phone' => '0901111222',
        'customer_name'  => 'Nguyễn Văn Race',
        'source'         => 'website',
        'total'          => 3_000_000,
        'paid_amount'    => 0,
        'payment_status' => 'pending',
        'status'         => 'pending',
    ]);
    $raceOrderId = (int) $raceOrder['id'];
    $itemRepo->create([
        'order_id'         => $raceOrderId,
        'hotel_id'         => $hotel1,
        'room_id'          => $room1,
        'name'             => 'Deluxe Ocean',
        'booking_type'     => 'room',
        'unit_label'       => 'phòng',
        'quantity'         => 1,
        'checkin'          => '2026-12-01',
        'checkout'         => '2026-12-03',
        'nights'           => 2,
        'adults'           => 2,
        'line_total'       => 3_000_000,
        'pricing_snapshot' => ['num_rooms' => 1],
    ]);

    // First 2,000,000 payment succeeds and executes SELECT ... FOR UPDATE inside START TRANSACTION
    $wpdb->forUpdateQueries = [];
    $resPay1 = $sendSignedWebhook([
        'id'             => 'TX-RACE-1',
        'code'           => 'VIE2611240001RACE',
        'transferType'   => 'in',
        'transferAmount' => 2_000_000,
        'accountNumber'  => '0123456789',
    ]);
    $assert(
        'PAY-1: first 2,000,000 webhook accepted and locks vie_order with SELECT ... FOR UPDATE inside TX',
        $resPay1 === ['accepted' => true, 'reason' => 'accepted']
            && count($wpdb->forUpdateQueries) === 1
            && $wpdb->forUpdateQueries[0]['in_tx'] === true
            && str_contains($wpdb->forUpdateQueries[0]['sql'], 'FROM wp_vie_order WHERE id =')
    );

    // Simulate true concurrency race: reset order.paid_amount to 0 BEFORE SepayWebhook's unlocked pre-check,
    // then restore real committed 2,000,000 right when SELECT ... FOR UPDATE acquires the lock!
    $wpdb->update('wp_vie_order', ['paid_amount' => 0], ['id' => $raceOrderId]);
    $wpdb->beforeForUpdateHook = static function (FixPaySqliteWpdb $db) use ($raceOrderId): void {
        $db->pdo->exec("UPDATE wp_vie_order SET paid_amount = 2000000 WHERE id = {$raceOrderId}");
    };
    FixPayTestEnv::$firedHooks = [];
    $resPay2 = $sendSignedWebhook([
        'id'             => 'TX-RACE-2',
        'code'           => 'VIE2611240001RACE',
        'transferType'   => 'in',
        'transferAmount' => 2_000_000,
        'accountNumber'  => '0123456789',
    ]);
    $evRace2 = $eventRepo->findBySepayId('TX-RACE-2');
    $countLogsAfterRace = (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_vie_payment_log WHERE order_id = {$raceOrderId}");
    $reviewHooks = array_values(array_filter(
        FixPayTestEnv::$firedHooks,
        static fn(array $h): bool => $h['hook'] === HookRegistry::PAYMENT_NEEDS_REVIEW
    ));
    $assert(
        'PAY-1: concurrent 2,000,000 overpayment caught under FOR UPDATE -> review (amount_mismatch), zero extra ledger rows, notifies review',
        $resPay2 === ['accepted' => true, 'reason' => 'amount_mismatch']
            && ($evRace2['status'] ?? '') === 'review'
            && ($evRace2['review_reason'] ?? '') === 'amount_mismatch'
            && $countLogsAfterRace === 1
            && count($reviewHooks) === 1
    );

    // Simulate webhook vs concurrent cancel race: SepayWebhook unlocked read sees status='pending',
    // then concurrent cancel commits status='cancelled' before SELECT ... FOR UPDATE!
    $wpdb->beforeForUpdateHook = static function (FixPaySqliteWpdb $db) use ($raceOrderId): void {
        $db->pdo->exec("UPDATE wp_vie_order SET status = 'cancelled' WHERE id = {$raceOrderId}");
    };
    FixPayTestEnv::$firedHooks = [];
    $resCancelRace = $sendSignedWebhook([
        'id'             => 'TX-RACE-CANCEL',
        'code'           => 'VIE2611240001RACE',
        'transferType'   => 'in',
        'transferAmount' => 1_000_000,
        'accountNumber'  => '0123456789',
    ]);
    $evCancelRace = $eventRepo->findBySepayId('TX-RACE-CANCEL');
    $countLogsAfterCancelRace = (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_vie_payment_log WHERE order_id = {$raceOrderId}");
    $assert(
        'PAY-1: concurrent cancel caught under FOR UPDATE -> order_cancelled_manual_review, no ledger row',
        $resCancelRace === ['accepted' => true, 'reason' => 'order_cancelled_manual_review']
            && ($evCancelRace['status'] ?? '') === 'review'
            && $countLogsAfterCancelRace === 1
    );

    // Commit status='cancelled' on the order:
    // 1) A brand-new transfer must go to order_cancelled_manual_review
    // 2) A retry/replay of already-recorded TX-RACE-1 must return duplicate_ignored (not false review)
    $orderRepo->update($raceOrderId, ['status' => 'cancelled']);
    $resNewOnCancelled = $sendSignedWebhook([
        'id'             => 'TX-AFTER-CANCEL-NEW',
        'code'           => 'VIE2611240001RACE',
        'transferType'   => 'in',
        'transferAmount' => 500_000,
        'accountNumber'  => '0123456789',
    ]);
    $wpdb->insert('wp_vie_sepay_webhook_event', [
        'sepay_id'     => 'EVT-RETRY-EXISTING-TX',
        'object_code'  => 'VIE2611240001RACE',
        'raw_payload'  => wp_json_encode([
            'id'             => 'TX-RACE-1',
            'code'           => 'VIE2611240001RACE',
            'transferType'   => 'in',
            'transferAmount' => 2_000_000,
            'accountNumber'  => '0123456789',
        ]),
        'payload_hash' => hash('sha256', 'retry'),
        'status'       => 'failed',
        'created_at'   => '2026-11-24 00:00:00',
        'updated_at'   => '2026-11-24 00:00:00',
    ]);
    // Also verify PaymentLedger::record directly returns IdempotencyConflictException even when order is now cancelled
    $idempotentOnCancelled = false;
    try {
        $ledger->record(new PaymentRequest(
            orderId: $raceOrderId,
            type: 'payment',
            amount: 2_000_000,
            method: 'bank_transfer',
            gateway: 'sepay',
            transactionId: 'TX-RACE-1',
            note: 'Replay test',
            paidAt: '2026-11-24 14:35:00',
            createdBy: null,
            rawPayload: ['id' => 'TX-RACE-1'],
        ));
    } catch (\Vie\Service\Payment\IdempotencyConflictException) {
        $idempotentOnCancelled = true;
    }
    $assert(
        'PAY-1: brand-new transfer on cancelled order goes to review while replay of recorded tx stays idempotent',
        $resNewOnCancelled === ['accepted' => true, 'reason' => 'order_cancelled_manual_review']
            && $idempotentOnCancelled
    );

    // =========================================================================
    // 2. ORD-10: SepayWebhook routes no_show and draft orders to review like cancelled
    // =========================================================================
    $noShowOrder = $orderRepo->create([
        'code'           => 'VIE2611240002NOSW',
        'customer_phone' => '0902222333',
        'customer_name'  => 'Khách NoShow',
        'source'         => 'website',
        'total'          => 1_500_000,
        'paid_amount'    => 0,
        'payment_status' => 'pending',
        'status'         => 'no_show',
    ]);
    $draftOrder = $orderRepo->create([
        'code'           => 'VIE2611240003DRFT',
        'customer_phone' => '0903333444',
        'customer_name'  => 'Khách Draft',
        'source'         => 'admin',
        'total'          => 1_500_000,
        'paid_amount'    => 0,
        'payment_status' => 'pending',
        'status'         => 'draft',
    ]);

    FixPayTestEnv::$firedHooks = [];
    $resNoShow = $sendSignedWebhook([
        'id'             => 'TX-NOSHOW-1',
        'code'           => 'VIE2611240002NOSW',
        'transferType'   => 'in',
        'transferAmount' => 1_500_000,
        'accountNumber'  => '0123456789',
    ]);
    $resDraft = $sendSignedWebhook([
        'id'             => 'TX-DRAFT-1',
        'code'           => 'VIE2611240003DRFT',
        'transferType'   => 'in',
        'transferAmount' => 1_500_000,
        'accountNumber'  => '0123456789',
    ]);
    $assert(
        'ORD-10: SepayWebhook routes no_show and draft orders to order_cancelled_manual_review with review status & zero ledger rows',
        $resNoShow === ['accepted' => true, 'reason' => 'order_cancelled_manual_review']
            && $resDraft === ['accepted' => true, 'reason' => 'order_cancelled_manual_review']
            && ($eventRepo->findBySepayId('TX-NOSHOW-1')['status'] ?? '') === 'review'
            && ($eventRepo->findBySepayId('TX-DRAFT-1')['status'] ?? '') === 'review'
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_vie_payment_log WHERE order_id IN (' . (int) $noShowOrder['id'] . ',' . (int) $draftOrder['id'] . ')') === 0
    );

    // =========================================================================
    // 3. PAY-4 & PAY-5: Manual payment created_by, paid_at default, refund/void cap, 'refunded' status & clearing stale paid_at
    // =========================================================================
    $manOrder = $orderRepo->create([
        'code'           => 'VIE2611240004MANL',
        'customer_phone' => '0904444555',
        'customer_name'  => 'Khách Thủ Công',
        'source'         => 'admin',
        'total'          => 3_000_000,
        'paid_amount'    => 0,
        'payment_status' => 'pending',
        'status'         => 'pending',
    ]);
    $manOrderId = (int) $manOrder['id'];
    $itemRepo->create([
        'order_id'     => $manOrderId,
        'hotel_id'     => $hotel2,
        'room_id'      => $room2,
        'name'         => 'Garden Villa',
        'booking_type' => 'combo',
        'unit_label'   => 'phòng',
        'quantity'     => 1,
        'checkin'      => '2026-12-05',
        'checkout'     => '2026-12-07',
        'nights'       => 2,
        'adults'       => 2,
        'line_total'   => 3_000_000,
    ]);
    $itemRepo->create([
        'order_id'     => $manOrderId,
        'hotel_id'     => $hotel3,
        'room_id'      => $room3,
        'name'         => 'Executive Suite',
        'booking_type' => 'room',
        'unit_label'   => 'phòng',
        'quantity'     => 1,
        'checkin'      => '2026-12-07',
        'checkout'     => '2026-12-08',
        'nights'       => 1,
        'adults'       => 2,
        'line_total'   => 0,
    ]);

    // Reject manual payment on draft order -> 422
    $reqDraftPay = new WP_REST_Request('POST', '/payments');
    $reqDraftPay->set_json_params([
        'order_id' => (int) $draftOrder['id'],
        'type'     => 'payment',
        'amount'   => 500_000,
        'method'   => 'cash',
    ]);
    $assert('PAY-4: manual payment on draft order rejected with 422', PaymentLogController::store($reqDraftPay)->get_status() === 422);

    // Reject malformed paid_at -> 422
    $reqBadPaidAt = new WP_REST_Request('POST', '/payments');
    $reqBadPaidAt->set_json_params([
        'order_id' => $manOrderId,
        'type'     => 'deposit',
        'amount'   => 1_000_000,
        'method'   => 'cash',
        'paid_at'  => '2026-02-30 99:00:00',
    ]);
    $assert('PAY-4: invalid paid_at rejected with 422', PaymentLogController::store($reqBadPaidAt)->get_status() === 422);

    // Manual deposit 1,000_000 without paid_at -> stores created_by = 17 & paid_at = current_time('mysql')
    FixPayTestEnv::$currentUserId = 42;
    FixPayTestEnv::$mysqlNow = '2026-11-24 15:00:00';
    $reqDep = new WP_REST_Request('POST', '/payments');
    $reqDep->set_json_params([
        'order_id' => $manOrderId,
        'type'     => 'deposit',
        'amount'   => 1_000_000,
        'method'   => 'bank_transfer',
        'note'     => 'Khách cọc đợt 1',
    ]);
    $respDep = PaymentLogController::store($reqDep);
    $depPayment = $respDep->get_data()['data']['payment'] ?? [];
    $assert(
        'PAY-4: manual entry stores created_by = current user id (42) and defaults paid_at to current_time(mysql)',
        $respDep->get_status() === 201
            && (int) ($depPayment['created_by'] ?? 0) === 42
            && ($depPayment['paid_at'] ?? '') === '2026-11-24 15:00:00'
    );

    // Refund 5,000,000 on order with 1,000,000 paid -> 422
    $reqOverRefund = new WP_REST_Request('POST', '/payments');
    $reqOverRefund->set_json_params([
        'order_id' => $manOrderId,
        'type'     => 'refund',
        'amount'   => 5_000_000,
        'method'   => 'manual',
    ]);
    $respOverRefund = PaymentLogController::store($reqOverRefund);
    $assert(
        'PAY-4: refund 5,000,000 on order with 1,000,000 paid rejected with 422',
        $respOverRefund->get_status() === 422
    );

    // Pay remaining 2,000,000 -> order becomes paid, auto-confirmed via CAS, paid_at stamped
    $reqBal = new WP_REST_Request('POST', '/payments');
    $reqBal->set_json_params([
        'order_id' => $manOrderId,
        'type'     => 'payment',
        'amount'   => 2_000_000,
        'method'   => 'bank_transfer',
        'paid_at'  => '2026-11-24T08:15:00Z', // 15:15:00 in Asia/Ho_Chi_Minh
    ]);
    $respBal = PaymentLogController::store($reqBal);
    $paidOrder = $orderRepo->find($manOrderId);
    $assert(
        'PAY-1 & PAY-4: full payment stamps paid_at, auto-confirms via CAS, and normalizes ISO paid_at to HCM local time',
        $respBal->get_status() === 201
            && ($respBal->get_data()['data']['payment']['paid_at'] ?? '') === '2026-11-24 15:15:00'
            && ($paidOrder['payment_status'] ?? '') === 'paid'
            && ($paidOrder['status'] ?? '') === 'confirmed'
            && !empty($paidOrder['paid_at'])
    );

    // Partial refund 1,000,000 -> payment_status = 'partial', stale paid_at cleared to NULL
    $reqPartRefund = new WP_REST_Request('POST', '/payments');
    $reqPartRefund->set_json_params([
        'order_id' => $manOrderId,
        'type'     => 'refund',
        'amount'   => 1_000_000,
        'method'   => 'manual',
    ]);
    $respPartRefund = PaymentLogController::store($reqPartRefund);
    $afterPartRefund = $orderRepo->find($manOrderId);
    $assert(
        'PAY-5: partial refund sets payment_status = partial and clears stale paid_at to null',
        $respPartRefund->get_status() === 201
            && ($afterPartRefund['payment_status'] ?? '') === 'partial'
            && (int) ($afterPartRefund['paid_amount'] ?? -1) === 2_000_000
            && ($afterPartRefund['paid_at'] ?? null) === null
    );

    // Remaining refund 2,000,000 (on cancelled order, simulating cancel+full refund) -> payment_status = 'refunded', paid_at = NULL
    $orderRepo->update($manOrderId, ['status' => 'cancelled']);
    $reqFullRefund = new WP_REST_Request('POST', '/payments');
    $reqFullRefund->set_json_params([
        'order_id' => $manOrderId,
        'type'     => 'refund',
        'amount'   => 2_000_000,
        'method'   => 'manual',
    ]);
    $respFullRefund = PaymentLogController::store($reqFullRefund);
    $afterFullRefund = $orderRepo->find($manOrderId);
    $assert(
        'PAY-5: full refund on cancelled order sets payment_status = refunded, paid_amount = 0, and paid_at = null',
        $respFullRefund->get_status() === 201
            && ($afterFullRefund['payment_status'] ?? '') === 'refunded'
            && (int) ($afterFullRefund['paid_amount'] ?? -1) === 0
            && ($afterFullRefund['paid_at'] ?? null) === null
    );

    // Further refund of 1 VND after full refund -> 422
    $reqExtraRefund = new WP_REST_Request('POST', '/payments');
    $reqExtraRefund->set_json_params([
        'order_id' => $manOrderId,
        'type'     => 'refund',
        'amount'   => 1,
        'method'   => 'manual',
    ]);
    $assert('PAY-4: further refund after full refund rejected with 422', PaymentLogController::store($reqExtraRefund)->get_status() === 422);

    // Pure void (mistaken entry voided without refund) resets payment_status to 'pending' and clears paid_at
    $voidOrder = $orderRepo->create([
        'code'           => 'VIE2611240005VOID',
        'customer_phone' => '0905555666',
        'customer_name'  => 'Khách Void',
        'source'         => 'admin',
        'total'          => 1_000_000,
        'paid_amount'    => 0,
        'payment_status' => 'pending',
        'status'         => 'pending',
    ]);
    $voidOrderId = (int) $voidOrder['id'];
    $paymentService->manualEntry(new PaymentRequest($voidOrderId, 'payment', 1_000_000, 'cash', null, null, null, null, 42, null));
    $paymentService->manualEntry(new PaymentRequest($voidOrderId, 'void', 1_000_000, 'manual', null, null, null, null, 42, null));
    $afterVoid = $orderRepo->find($voidOrderId);
    $assert(
        'PAY-5: full void (no refund rows) resets payment_status to pending and clears paid_at',
        ($afterVoid['payment_status'] ?? '') === 'pending' && ($afterVoid['paid_at'] ?? null) === null
    );

    // =========================================================================
    // 4. PAY-11 & PAY-14: OrderEmailService ORDER_COMPLETED + unit labels + order_description counts
    // =========================================================================
    FixPayTestEnv::$listeners = [];
    FixPayTestEnv::$scheduled = [];
    FixPayTestEnv::$sentMails = [];
    FixPayTestEnv::$cronSpawns = 0;

    OrderEmailService::register();

    $emailOrder = $orderRepo->create([
        'code'           => 'VIE2611240006MAIL',
        'customer_phone' => '0906666777',
        'customer_name'  => 'Lê Thị Hoàn Tất',
        'customer_email' => 'completed@example.com',
        'source'         => 'website',
        'checkin'        => '2026-12-10',
        'checkout'       => '2026-12-13',
        'nights'         => 3,
        'adults'         => 4,
        'children'       => 1,
        'total'          => 6_000_000,
        'subtotal'       => 6_000_000,
        'paid_amount'    => 6_000_000,
        'payment_status' => 'paid',
        'status'         => 'completed',
    ]);
    $emailOrderId = (int) $emailOrder['id'];
    // Seed legacy item row with unit_label='đêm' and quantity=2 rooms x 3 nights!
    $itemRepo->create([
        'order_id'     => $emailOrderId,
        'hotel_id'     => $hotel1,
        'room_id'      => $room1,
        'name'         => 'Deluxe Ocean',
        'booking_type' => 'room',
        'unit_label'   => 'đêm', // legacy wrong label in DB
        'quantity'     => 2,
        'checkin'      => '2026-12-10',
        'checkout'     => '2026-12-13',
        'nights'       => 3,
        'adults'       => 4,
        'children'     => 1,
        'line_total'   => 6_000_000,
    ]);

    do_action(HookRegistry::ORDER_COMPLETED, $emailOrderId, $emailOrder);
    $assert(
        'PAY-11: ORDER_COMPLETED enqueues order_completed via EmailQueue and nudges cron',
        count(FixPayTestEnv::$scheduled) === 1
            && FixPayTestEnv::$scheduled[0]['hook'] === OrderEmailService::QUEUE_HOOK
            && FixPayTestEnv::$scheduled[0]['args'][1] === 'order_completed'
            && FixPayTestEnv::$cronSpawns === 1
    );

    $completedJob = FixPayTestEnv::$scheduled[0];
    FixPayTestEnv::$scheduled = [];
    $orderEmail->dispatchScheduled(...$completedJob['args']);

    $assert(
        'PAY-11: dispatchScheduled(order_completed) sends completed.php to customer_email',
        count(FixPayTestEnv::$sentMails) === 1
            && FixPayTestEnv::$sentMails[0]['to'] === ['completed@example.com']
            && str_contains(FixPayTestEnv::$sentMails[0]['subject'], 'Cảm ơn quý khách – #VIE2611240006MAIL')
            && str_contains(FixPayTestEnv::$sentMails[0]['body'], 'đã hoàn tất')
    );

    $completedBody = FixPayTestEnv::$sentMails[0]['body'];
    $builtCtx = $orderEmail->buildContext($emailOrderId, $emailOrder);
    $assert(
        'PAY-14: 2 rooms x 3 nights with legacy unit_label="đêm" renders "(3 đêm) × 2 phòng" and order_description "2× phòng — 3 đêm"',
        str_contains($completedBody, '(3 đêm) × 2 phòng')
            && !str_contains($completedBody, '× 2 đêm')
            && str_starts_with($builtCtx['order_description'], '2× phòng — 3 đêm — 4 người lớn + 1 trẻ em'),
        $builtCtx['order_description']
    );

    // Verify explicit night-unit and ticket-type items render their proper unit labels
    require_once __DIR__ . '/../../src/Email/Templates/_partials.php';
    $mixedHtml = vie_email_render_items([
        [
            'hotel_name'   => 'Hotel Night',
            'room_name'    => 'Standard',
            'booking_type' => 'night',
            'quantity'     => 3,
            'unit_label'   => 'đêm',
            'checkin'      => '2026-12-10',
            'checkout'     => '2026-12-13',
            'nights'       => 0,
            'adults'       => 2,
            'line_total'   => '3.000.000 ₫',
        ],
        [
            'hotel_name'   => 'Vie Limousine',
            'room_name'    => 'Ghế VIP Sài Gòn - Vũng Tàu',
            'booking_type' => 'ticket',
            'quantity'     => 4,
            'unit_label'   => '',
            'checkin'      => '2026-12-10',
            'checkout'     => '2026-12-10',
            'nights'       => 0,
            'adults'       => 4,
            'line_total'   => '1.800.000 ₫',
        ],
    ]);
    $assert(
        'PAY-14: night-unit line renders "× 3 đêm" and ticket line renders "× 4 vé"',
        str_contains($mixedHtml, '× 3 đêm') && str_contains($mixedHtml, '× 4 vé')
    );

    // =========================================================================
    // 5. ADM1-19: PaymentLogRepository `hotel_ids` filter + per-row `hotel_ids`
    // =========================================================================
    $allPayments = $paymentRepo->all(['per_page' => 50]);
    $byOrderHotels = [];
    foreach ($allPayments['data'] as $pRow) {
        $byOrderHotels[(int) $pRow['order_id']] = $pRow['hotel_ids'] ?? null;
    }
    $assert(
        'ADM1-19: PaymentLogRepository::all attaches sorted distinct per-row hotel_ids from vie_order_item',
        ($byOrderHotels[$raceOrderId] ?? null) === [$hotel1]
            && ($byOrderHotels[$manOrderId] ?? null) === [$hotel2, $hotel3]
            && ($byOrderHotels[$voidOrderId] ?? null) === []
    );

    $filteredH1 = $paymentRepo->all(['hotel_ids' => (string) $hotel1]);
    $assert(
        'ADM1-19: hotel_ids filter returns only payments of matching hotel orders',
        count($filteredH1['data']) === 1
            && (int) $filteredH1['data'][0]['order_id'] === $raceOrderId
            && $filteredH1['pagination']['total'] === 1
            && ($filteredH1['filters_applied']['hotel_ids'] ?? null) === [$hotel1]
    );

    $filteredMulti = $paymentRepo->all(['hotel_ids' => "{$hotel1}, {$hotel3}"]);
    $matchedOrderIds = array_values(array_unique(array_map(
        static fn(array $r): int => (int) $r['order_id'],
        $filteredMulti['data']
    )));
    sort($matchedOrderIds);
    $expectedOrderIds = [$raceOrderId, $manOrderId];
    sort($expectedOrderIds);
    $assert(
        'ADM1-19: comma-separated hotel_ids filter matches multi-hotel orders and excludes unrelated orders',
        $matchedOrderIds === $expectedOrderIds
    );

    // Controller 422 on invalid hotel_ids
    $badListReq = new WP_REST_Request('GET', '/payments');
    $badListReq->set_params(['hotel_ids' => '1,abc']);
    $badListResp = PaymentLogController::index($badListReq);
    $assert(
        'ADM1-19: PaymentLogController::index rejects malformed hotel_ids with 422',
        $badListResp->get_status() === 422
    );

    $threwInvalidHotelIds = false;
    try {
        $paymentRepo->all(['hotel_ids' => '0,-5']);
    } catch (RepositoryException) {
        $threwInvalidHotelIds = true;
    }
    $assert(
        'ADM1-19: PaymentLogRepository::all throws RepositoryException on non-positive hotel_ids',
        $threwInvalidHotelIds
    );

    // =========================================================================
    // 6. R2B-3: Legacy order unlogged paid_amount baseline preserved across payments, refunds & voids
    // =========================================================================
    FixPayTestEnv::$options['vie_sepay_auto_confirm'] = false;
    $legacyOrder = $orderRepo->create([
        'code'           => 'VIE2611240007LEGC',
        'customer_phone' => '0907777888',
        'customer_name'  => 'Khách Legacy Baseline',
        'source'         => 'admin',
        'total'          => 10_000_000,
        'paid_amount'    => 2_000_000, // Pre-ledger paid_amount with zero vie_payment_log rows
        'payment_status' => 'partial',
        'status'         => 'confirmed',
    ]);
    $legacyOrderId = (int) $legacyOrder['id'];

    // Pay 3M -> 5M (baseline 2M + net_paid 3M)
    $legPay1 = $ledger->record(PaymentRequest::fromArray([
        'type'           => 'payment',
        'amount'         => 3_000_000,
        'method'         => 'bank_transfer',
        'gateway'        => 'sepay',
        'transaction_id' => 'TX-LEG-3M',
        'paid_at'        => '2026-11-24 15:20:00',
    ], $legacyOrderId));
    $assert(
        'R2B-3: legacy order (10M total, 2M unlogged) + 3M logged payment -> 5M partial',
        $legPay1['paid_amount'] === 5_000_000
            && $legPay1['payment_status'] === 'partial'
            && (int) ($orderRepo->find($legacyOrderId)['paid_amount'] ?? 0) === 5_000_000
    );

    // Gateway overpayment > remaining 5M is rejected because baseline 2M is still counted
    $legacyOverpayRejected = false;
    try {
        $ledger->record(PaymentRequest::fromArray([
            'type'           => 'payment',
            'amount'         => 6_000_000,
            'method'         => 'bank_transfer',
            'gateway'        => 'sepay',
            'transaction_id' => 'TX-LEG-OVER-6M',
            'paid_at'        => '2026-11-24 15:21:00',
        ], $legacyOrderId));
    } catch (\Vie\Service\Payment\OrderNotPayableException $e) {
        $legacyOverpayRejected = $e->reasonCode === 'amount_mismatch';
    }
    $assert('R2B-3: gateway payment > remaining 5M on legacy order is rejected as amount_mismatch', $legacyOverpayRejected);

    // Pay 5M -> 10M and status 'paid' (baseline 2M does NOT drop after first logged payment!)
    $legPay2 = $ledger->record(PaymentRequest::fromArray([
        'type'           => 'payment',
        'amount'         => 5_000_000,
        'method'         => 'bank_transfer',
        'gateway'        => 'sepay',
        'transaction_id' => 'TX-LEG-5M',
        'paid_at'        => '2026-11-24 15:25:00',
    ], $legacyOrderId));
    $assert(
        'R2B-3: second logged payment of 5M reaches 10M paid (baseline 2M carried across later payments)',
        $legPay2['paid_amount'] === 10_000_000
            && $legPay2['payment_status'] === 'paid'
            && !empty($orderRepo->find($legacyOrderId)['paid_at'])
    );

    // Refund 5M -> succeeds and leaves 5M partial
    $legRefund = $paymentService->manualEntry(PaymentRequest::fromArray([
        'type'       => 'refund',
        'amount'     => 5_000_000,
        'method'     => 'manual',
        'created_by' => 42,
    ], $legacyOrderId));
    $assert(
        'R2B-3: refunding 5M on legacy order succeeds and leaves 5M partial',
        $legRefund['paid_amount'] === 5_000_000
            && $legRefund['payment_status'] === 'partial'
            && (int) ($orderRepo->find($legacyOrderId)['paid_amount'] ?? 0) === 5_000_000
    );

    // Void 3M -> succeeds and leaves the original 2M baseline
    $legVoid = $paymentService->manualEntry(PaymentRequest::fromArray([
        'type'       => 'void',
        'amount'     => 3_000_000,
        'method'     => 'manual',
        'created_by' => 42,
    ], $legacyOrderId));
    $assert(
        'R2B-3: voiding 3M on legacy order preserves original 2M baseline',
        $legVoid['paid_amount'] === 2_000_000
            && $legVoid['payment_status'] === 'partial'
    );

    // Regular order without baseline is completely unchanged
    $regularOrder = $orderRepo->create([
        'code'           => 'VIE2611240008REGU',
        'customer_phone' => '0908888999',
        'customer_name'  => 'Khách Regular',
        'source'         => 'website',
        'total'          => 10_000_000,
        'paid_amount'    => 0,
        'payment_status' => 'pending',
        'status'         => 'confirmed',
    ]);
    $regOrderId = (int) $regularOrder['id'];
    $regPay1 = $ledger->record(PaymentRequest::fromArray(['type' => 'deposit', 'amount' => 3_000_000, 'method' => 'bank_transfer', 'gateway' => 'sepay', 'transaction_id' => 'TX-REG-3M'], $regOrderId));
    $regPay2 = $ledger->record(PaymentRequest::fromArray(['type' => 'payment', 'amount' => 7_000_000, 'method' => 'bank_transfer', 'gateway' => 'sepay', 'transaction_id' => 'TX-REG-7M'], $regOrderId));
    $regRef  = $paymentService->manualEntry(PaymentRequest::fromArray(['type' => 'refund', 'amount' => 4_000_000, 'method' => 'manual', 'created_by' => 42], $regOrderId));
    $assert(
        'R2B-3: regular order without unlogged baseline is unchanged across deposit, payment, and refund',
        $regPay1['paid_amount'] === 3_000_000
            && $regPay2['paid_amount'] === 10_000_000
            && $regPay2['payment_status'] === 'paid'
            && $regRef['paid_amount'] === 6_000_000
            && $regRef['payment_status'] === 'partial'
    );

    echo "\n--- Payment ledger & webhook fixes: {$pass} passed, {$fail} failed ---\n";
    exit($fail === 0 ? 0 : 1);
}
