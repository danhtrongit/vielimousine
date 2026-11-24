<?php
declare(strict_types=1);

/**
 * Offline SQLite unit & integration tests for FIX-NEW9:
 * 1. QuotePaymentOrderSync listens to HookRegistry::QUOTE_PAYMENT_RECEIVED (registered in Plugin::boot,
 *    zero circular DI) and credits accepted quote receipts to the active linked order in its own TX.
 * 2. Receipt accepted AFTER order creation / confirmation gets credited exactly once (`gateway='quote_transfer'`,
 *    `transaction_id='quote_receipt:<id>'`), updating `paid_amount`, `payment_status`, `paid_at`,
 *    `internal_note`, and `vie_activity_log`, while suppressing `HookRegistry::PAYMENT_LOGGED`
 *    (no duplicate customer "paid" email; `QuoteEmailService` sends `admin_quote_paid` + `quote_paid`).
 * 3. Webhook replay and direct hook replay do not double credit.
 * 4. No active linked order (unconverted, `draft`, `cancelled`, `no_show`) -> no-op.
 * 5. Per-order caps respected (aggregate `quote_paid:<id>` cap and `order.total` remaining-due cap).
 * 6. `PublicBookingQuoteController::show` exposes `converted_order_code` (`string|null`) while still
 *    allowing public quote checkout when converted.
 */

namespace {
    const ARRAY_A = 'ARRAY_A';
    const ARRAY_N = 'ARRAY_N';
    const MINUTE_IN_SECONDS = 60;
    define('VIE_API_NAMESPACE', 'vie/v1');
    define('VIE_CHILD_PATH', dirname(__DIR__, 3));

    if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
        echo "--- Quote payment -> order sync (FIX-NEW9): SKIP (pdo_sqlite unavailable) ---\n";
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

    final class QuoteOrderSyncTestEnv
    {
        public static int $currentUserId = 1;
        public static string $today      = '2026-11-24';
        public static string $mysqlNow   = '2026-11-24 16:00:00';
        /** @var array<int, list<string>> */
        public static array $caps       = [];
        /** @var array<string, mixed> */
        public static array $options    = [];
        /** @var array<string, mixed> */
        public static array $transients = [];
        /** @var array<string, array<int, list<array{cb:callable,args:int}>>> */
        public static array $actions    = [];
        /** @var list<array{hook:string,args:list<mixed>,in_tx:bool}> */
        public static array $firedHooks = [];
        /** @var list<array{timestamp:int,hook:string,args:array<int,mixed>}> */
        public static array $scheduled  = [];
        /** @var list<array{to:mixed,subject:string,message:string,headers:mixed}> */
        public static array $sentMails  = [];
        public static int $uuidCounter  = 0;

        public static function reset(): void
        {
            self::$currentUserId = 1;
            self::$today         = '2026-11-24';
            self::$mysqlNow      = '2026-11-24 16:00:00';
            self::$caps          = [
                1 => [
                    'vie_manage_orders',
                    'vie_view_all_orders',
                    'vie_view_own_orders',
                    'vie_create_orders',
                    'vie_cancel_orders',
                    'vie_manage_payments',
                    'vie_manage_coupons',
                    'vie_manage_pricing',
                    'vie_manage_settings',
                    'vie_create_booking_quotes',
                    'vie_view_all_booking_quotes',
                    'vie_view_own_booking_quotes',
                ],
            ];
            self::$transients = [];
            self::$actions    = [];
            self::$firedHooks = [];
            self::$scheduled  = [];
            self::$sentMails  = [];
            self::$options    = [
                'blogname'                       => 'Vie Limousine',
                'admin_email'                    => 'admin@vielimousine.test',
                'vie_sepay_webhook_secret'       => 'new9-webhook-secret-123456',
                'vie_sepay_auto_confirm_on_paid' => false,
                'vie_invoice_settings'           => json_encode([
                    'company_name' => 'Vie Limousine',
                    'bank_name'    => 'VCB',
                    'bank_code'    => 'VCB',
                    'bank_account' => '0123456789',
                    'bank_holder'  => 'VIE LIMOUSINE',
                ]),
                'vie_email_settings'             => json_encode([
                    'from_name'        => 'Vie Limousine',
                    'from_email'       => 'noreply@vielimousine.test',
                    'admin_recipients' => ['ops@vielimousine.test'],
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
        /** @var array<string,string> */
        private array $headers = [];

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

        public function set_header(string $key, string $val): void
        {
            $this->headers[strtolower($key)] = $val;
        }

        public function get_header(string $key): ?string
        {
            return $this->headers[strtolower($key)] ?? null;
        }
    }

    function wp_generate_uuid4(): string
    {
        QuoteOrderSyncTestEnv::$uuidCounter++;
        return sprintf('00000000-0000-4000-8000-%012d', QuoteOrderSyncTestEnv::$uuidCounter);
    }

    function wp_timezone(): \DateTimeZone
    {
        return new \DateTimeZone('Asia/Ho_Chi_Minh');
    }

    function wp_timezone_string(): string
    {
        return 'Asia/Ho_Chi_Minh';
    }

    function wp_date(string $format, ?int $timestamp = null): string
    {
        $tz = wp_timezone();
        $dt = $timestamp !== null
            ? (new \DateTimeImmutable('@' . $timestamp))->setTimezone($tz)
            : new \DateTimeImmutable(QuoteOrderSyncTestEnv::$mysqlNow, $tz);
        return $dt->format($format);
    }

    function current_time(string $type): string
    {
        return $type === 'mysql'
            ? QuoteOrderSyncTestEnv::$mysqlNow
            : QuoteOrderSyncTestEnv::$today . 'T16:00:00+07:00';
    }

    function home_url(string $path = ''): string
    {
        return 'https://vielimousine.test/' . ltrim($path, '/');
    }

    function add_query_arg(array $args, string $url): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($args);
    }

    function get_current_user_id(): int
    {
        return QuoteOrderSyncTestEnv::$currentUserId;
    }

    function get_userdata(int $userId): object|false
    {
        if ($userId <= 0) {
            return false;
        }
        return (object) ['ID' => $userId, 'display_name' => 'Staff #' . $userId, 'roles' => ['administrator']];
    }

    function user_can(int $userId, string $cap): bool
    {
        return in_array($cap, QuoteOrderSyncTestEnv::$caps[$userId] ?? [], true);
    }

    function current_user_can(string $cap): bool
    {
        return user_can(QuoteOrderSyncTestEnv::$currentUserId, $cap);
    }

    function is_email(string $email): bool
    {
        return filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false;
    }

    function sanitize_text_field(string $str): string
    {
        return trim(strip_tags($str));
    }

    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    function esc_attr(string $text): string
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

    function sanitize_email(string $email): string
    {
        return filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false ? trim($email) : '';
    }

    function add_filter(string $tag, callable $cb, int $priority = 10, int $acceptedArgs = 1): bool
    {
        unset($tag, $cb, $priority, $acceptedArgs);
        return true;
    }

    function remove_filter(string $tag, callable $cb, int $priority = 10): bool
    {
        unset($tag, $cb, $priority);
        return true;
    }

    function wp_kses_post(string $html): string
    {
        return $html;
    }

    function wp_json_encode(mixed $value, int $flags = 0): string|false
    {
        return json_encode($value, $flags | JSON_UNESCAPED_UNICODE);
    }

    function get_option(string $key, mixed $default = false): mixed
    {
        return array_key_exists($key, QuoteOrderSyncTestEnv::$options)
            ? QuoteOrderSyncTestEnv::$options[$key]
            : $default;
    }

    function update_option(string $key, mixed $val, bool $autoload = false): bool
    {
        unset($autoload);
        QuoteOrderSyncTestEnv::$options[$key] = $val;
        return true;
    }

    function get_transient(string $key): mixed
    {
        return QuoteOrderSyncTestEnv::$transients[$key] ?? false;
    }

    function set_transient(string $key, mixed $val, int $exp = 0): bool
    {
        unset($exp);
        QuoteOrderSyncTestEnv::$transients[$key] = $val;
        return true;
    }

    function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        QuoteOrderSyncTestEnv::$actions[$hook][$priority][] = [
            'cb'   => $callback,
            'args' => $acceptedArgs,
        ];
        ksort(QuoteOrderSyncTestEnv::$actions[$hook]);
        return true;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        QuoteOrderSyncTestEnv::$firedHooks[] = [
            'hook'  => $hook,
            'args'  => array_values($args),
            'in_tx' => ($wpdb instanceof QuoteOrderSyncSqliteWpdb) ? $wpdb->pdo->inTransaction() : false,
        ];

        $byPriority = QuoteOrderSyncTestEnv::$actions[$hook] ?? [];
        ksort($byPriority);
        foreach ($byPriority as $entries) {
            foreach ($entries as $entry) {
                $slice = array_slice($args, 0, max(0, $entry['args']));
                ($entry['cb'])(...$slice);
            }
        }
    }

    function wp_next_scheduled(string $hook, array $args = []): int|false
    {
        foreach (QuoteOrderSyncTestEnv::$scheduled as $ev) {
            if ($ev['hook'] === $hook && $ev['args'] === $args) {
                return $ev['timestamp'];
            }
        }
        return false;
    }

    function wp_schedule_single_event(int $timestamp, string $hook, array $args = []): bool
    {
        QuoteOrderSyncTestEnv::$scheduled[] = [
            'timestamp' => $timestamp,
            'hook'      => $hook,
            'args'      => $args,
        ];
        return true;
    }

    function wp_mail(mixed $to, string $subject, string $message, mixed $headers = ''): bool
    {
        QuoteOrderSyncTestEnv::$sentMails[] = [
            'to'      => $to,
            'subject' => $subject,
            'message' => $message,
            'headers' => $headers,
        ];
        return true;
    }

    final class QuoteOrderSyncSqliteWpdb
    {
        public string $prefix     = 'wp_';
        public string $last_error = '';
        public int $insert_id     = 0;
        public int $rows_affected = 0;
        public int $txStarts      = 0;
        public int $txCommits     = 0;
        public int $txRollbacks   = 0;

        public function __construct(public readonly \PDO $pdo)
        {
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        }

        public function suppress_errors(bool $suppress = true): bool
        {
            unset($suppress);
            return false;
        }

        public function esc_like(string $text): string
        {
            return addcslashes($text, '_%\\');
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
            $this->last_error    = '';
            $this->insert_id     = 0;
            $this->rows_affected = 0;
            try {
                $cols = array_keys($data);
                $phs  = array_map(static fn(string $c): string => ':' . $c, $cols);
                $stmt = $this->pdo->prepare(
                    'INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $phs) . ')'
                );
                foreach ($data as $col => $val) {
                    $type = $val === null
                        ? \PDO::PARAM_NULL
                        : (is_int($val) || is_bool($val) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
                    $stmt->bindValue(':' . $col, is_bool($val) ? (int) $val : $val, $type);
                }
                $stmt->execute();
                $this->rows_affected = $stmt->rowCount();
                $this->insert_id     = (int) $this->pdo->lastInsertId();
                return $this->rows_affected;
            } catch (\Throwable $e) {
                $this->last_error = $e->getMessage();
                return false;
            }
        }

        public function update(
            string $table,
            array $data,
            array $where,
            array|string|null $format = null,
            array|string|null $whereFormat = null,
        ): int|false {
            unset($format, $whereFormat);
            $sets  = [];
            $preds = [];
            $vals  = [];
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
                $vals[]  = $val;
            }
            return $this->query($this->prepare(
                'UPDATE ' . $table . ' SET ' . implode(', ', $sets) . ' WHERE ' . implode(' AND ', $preds),
                ...$vals
            ));
        }

        public function delete(string $table, array $where, array|string|null $whereFormat = null): int|false
        {
            unset($whereFormat);
            $preds = [];
            $vals  = [];
            foreach ($where as $col => $val) {
                $preds[] = "{$col} = %s";
                $vals[]  = $val;
            }
            return $this->query($this->prepare(
                'DELETE FROM ' . $table . ' WHERE ' . implode(' AND ', $preds),
                ...$vals
            ));
        }

        public function query(string $sql): int|false
        {
            $this->last_error    = '';
            $this->rows_affected = 0;
            $norm                = strtoupper(trim($sql));
            if ($norm === 'START TRANSACTION') {
                $this->txStarts++;
                return $this->pdo->exec('BEGIN IMMEDIATE');
            }
            if ($norm === 'COMMIT') {
                $this->txCommits++;
                return $this->pdo->commit() ? 0 : false;
            }
            if ($norm === 'ROLLBACK') {
                $this->txRollbacks++;
                if (!$this->pdo->inTransaction()) {
                    return 0;
                }
                return $this->pdo->rollBack() ? 0 : false;
            }
            try {
                $this->rows_affected = (int) $this->pdo->exec($this->translateSql($sql));
                return $this->rows_affected;
            } catch (\Throwable $e) {
                $this->last_error = $e->getMessage();
                return false;
            }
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
            $this->last_error = '';
            try {
                $stmt = $this->pdo->query($this->translateSql($sql));
                return $stmt === false ? [] : $stmt->fetchAll();
            } catch (\Throwable $e) {
                $this->last_error = $e->getMessage();
                return [];
            }
        }

        private function translateSql(string $sql): string
        {
            $sql = preg_replace('/\s+FOR\s+UPDATE\s*$/i', '', trim($sql)) ?? trim($sql);
            $sql = preg_replace('/GROUP_CONCAT\(DISTINCT\s+([a-zA-Z0-9_.]+)\s+ORDER\s+BY[^)]+\)/i', 'GROUP_CONCAT(DISTINCT $1)', $sql) ?? $sql;
            return $sql;
        }
    }

    use Vie\Container;
    use Vie\DTO\OrderRequest;
    use Vie\Email\OrderEmailService;
    use Vie\Email\QuoteEmailService;
    use Vie\Http\Controllers\PublicBookingQuoteController;
    use Vie\Plugin;
    use Vie\Repository\ActivityLogRepository;
    use Vie\Repository\BookingQuotePaymentRepository;
    use Vie\Repository\BookingQuoteRepository;
    use Vie\Repository\CouponRepository;
    use Vie\Repository\CouponUsageRepository;
    use Vie\Repository\CustomerRepository;
    use Vie\Repository\HotelRepository;
    use Vie\Repository\OrderItemRepository;
    use Vie\Repository\OrderRepository;
    use Vie\Repository\PaymentLogRepository;
    use Vie\Repository\RoomPriceRepository;
    use Vie\Repository\RoomRepository;
    use Vie\Service\BookingQuote\BookingQuotePaymentService;
    use Vie\Service\BookingQuote\BookingQuoteService;
    use Vie\Service\HookRegistry;
    use Vie\Service\Order\OrderDraftService;
    use Vie\Service\Order\OrderService;
    use Vie\Service\Order\QuotePaymentOrderSync;

    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec("
        CREATE TABLE wp_vie_hotel (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            post_id INTEGER NOT NULL DEFAULT 1,
            name TEXT NOT NULL,
            slug TEXT DEFAULT '',
            address TEXT DEFAULT '',
            contact_phone TEXT DEFAULT '',
            contact_email TEXT DEFAULT '',
            star_rating INTEGER DEFAULT 5,
            default_checkin TEXT DEFAULT '14:00:00',
            default_checkout TEXT DEFAULT '12:00:00',
            cancellation_policy TEXT DEFAULT NULL,
            pricing_policy TEXT DEFAULT NULL,
            default_ticket_price REAL NOT NULL DEFAULT 500000,
            ticket_free_children_count INTEGER NOT NULL DEFAULT 1,
            ticket_free_children_max_age INTEGER NOT NULL DEFAULT 5,
            is_active INTEGER NOT NULL DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 0,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_room (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            hotel_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            included_adults INTEGER NOT NULL DEFAULT 2,
            max_adults INTEGER NOT NULL DEFAULT 4,
            max_children INTEGER NOT NULL DEFAULT 2,
            base_price REAL NOT NULL DEFAULT 1500000,
            extra_adult_price REAL NOT NULL DEFAULT 0,
            free_children_count INTEGER NOT NULL DEFAULT 1,
            free_children_max_age INTEGER NOT NULL DEFAULT 5,
            is_active INTEGER NOT NULL DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 0,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_room_price (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            room_id INTEGER NOT NULL,
            date TEXT NOT NULL,
            price REAL NOT NULL DEFAULT 1500000,
            extra_adult_price REAL NOT NULL DEFAULT 0,
            stock INTEGER NOT NULL DEFAULT 30,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_surcharge (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            room_id INTEGER NOT NULL,
            guest_type TEXT NOT NULL,
            label TEXT DEFAULT '',
            age_from INTEGER DEFAULT 0,
            age_to INTEGER DEFAULT 17,
            child_index_min INTEGER NOT NULL DEFAULT 1,
            child_index_max INTEGER DEFAULT NULL,
            amount REAL NOT NULL DEFAULT 0,
            is_free INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 0,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_surcharge_price (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            surcharge_id INTEGER NOT NULL,
            date TEXT NOT NULL,
            amount REAL NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_ticket_price (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            hotel_id INTEGER NOT NULL,
            route_id INTEGER NOT NULL DEFAULT 0,
            date TEXT NOT NULL,
            ticket_price REAL NOT NULL DEFAULT 500000,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_customer (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            phone TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL,
            email TEXT DEFAULT NULL,
            note TEXT DEFAULT NULL,
            vat_company_name TEXT DEFAULT NULL,
            vat_tax_code TEXT DEFAULT NULL,
            vat_address TEXT DEFAULT NULL,
            vat_email TEXT DEFAULT NULL,
            booking_count INTEGER NOT NULL DEFAULT 0,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_coupon (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code TEXT NOT NULL UNIQUE,
            description TEXT DEFAULT NULL,
            type TEXT NOT NULL DEFAULT 'fixed',
            value REAL NOT NULL DEFAULT 0,
            min_order REAL NOT NULL DEFAULT 0,
            max_discount REAL DEFAULT NULL,
            usage_limit INTEGER DEFAULT NULL,
            usage_limit_per_user INTEGER DEFAULT NULL,
            used_count INTEGER NOT NULL DEFAULT 0,
            valid_from TEXT DEFAULT NULL,
            valid_to TEXT DEFAULT NULL,
            hotel_ids TEXT DEFAULT NULL,
            room_ids TEXT DEFAULT NULL,
            booking_types TEXT DEFAULT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            sales_only INTEGER NOT NULL DEFAULT 0,
            created_by INTEGER DEFAULT NULL,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_coupon_usage (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            coupon_id INTEGER NOT NULL,
            order_id INTEGER NOT NULL,
            user_email TEXT DEFAULT NULL,
            discount REAL NOT NULL DEFAULT 0,
            used_at TEXT DEFAULT NULL,
            UNIQUE(coupon_id, order_id)
        );
        CREATE TABLE wp_vie_booking_quote (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            public_id TEXT NOT NULL UNIQUE,
            code TEXT NOT NULL UNIQUE,
            sales_user_id INTEGER NOT NULL DEFAULT 1,
            customer_id INTEGER DEFAULT NULL,
            status TEXT NOT NULL DEFAULT 'draft',
            customer_name TEXT NOT NULL DEFAULT '',
            customer_phone TEXT NOT NULL DEFAULT '',
            customer_email TEXT DEFAULT NULL,
            title TEXT NOT NULL DEFAULT '',
            image_url TEXT DEFAULT NULL,
            greeting TEXT DEFAULT NULL,
            trip_start TEXT DEFAULT NULL,
            trip_end TEXT DEFAULT NULL,
            description TEXT DEFAULT NULL,
            inclusions TEXT DEFAULT NULL,
            exclusions TEXT DEFAULT NULL,
            terms TEXT DEFAULT NULL,
            contact_name TEXT DEFAULT NULL,
            contact_phone TEXT DEFAULT NULL,
            contact_zalo TEXT DEFAULT NULL,
            lines TEXT NOT NULL DEFAULT '[]',
            items TEXT DEFAULT NULL,
            discount REAL NOT NULL DEFAULT 0,
            deposit_type TEXT NOT NULL DEFAULT 'fixed',
            deposit_value REAL NOT NULL DEFAULT 0,
            subtotal REAL NOT NULL DEFAULT 0,
            total REAL NOT NULL DEFAULT 0,
            deposit_amount REAL NOT NULL DEFAULT 0,
            paid_amount REAL NOT NULL DEFAULT 0,
            payment_review INTEGER NOT NULL DEFAULT 0,
            valid_until TEXT DEFAULT NULL,
            brand TEXT DEFAULT NULL,
            published_at TEXT DEFAULT NULL,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_booking_quote_payment (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            quote_id INTEGER NOT NULL,
            invoice TEXT NOT NULL UNIQUE,
            purpose TEXT NOT NULL,
            expected_amount INTEGER NOT NULL,
            currency TEXT NOT NULL DEFAULT 'VND',
            status TEXT NOT NULL DEFAULT 'pending',
            transaction_id TEXT DEFAULT NULL UNIQUE,
            received_amount INTEGER NOT NULL DEFAULT 0,
            paid_at TEXT DEFAULT NULL,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_booking_quote_payment_receipt (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            quote_id INTEGER NOT NULL,
            intent_id INTEGER NOT NULL,
            invoice TEXT NOT NULL,
            transaction_id TEXT NOT NULL UNIQUE,
            received_amount INTEGER NOT NULL,
            order_amount INTEGER NOT NULL,
            currency TEXT NOT NULL DEFAULT 'VND',
            outcome TEXT NOT NULL,
            reason TEXT DEFAULT NULL,
            paid_at TEXT NOT NULL,
            webhook_event_id INTEGER DEFAULT NULL,
            created_at TEXT
        );
        CREATE TABLE wp_vie_order (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code TEXT UNIQUE,
            idempotency_key TEXT UNIQUE,
            customer_id INTEGER DEFAULT NULL,
            customer_phone TEXT NOT NULL DEFAULT '',
            customer_name TEXT NOT NULL DEFAULT '',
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
            booking_quote_id INTEGER DEFAULT NULL,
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
            unit_label TEXT NOT NULL DEFAULT 'phòng',
            quantity INTEGER NOT NULL DEFAULT 1,
            checkin TEXT NOT NULL,
            checkout TEXT NOT NULL,
            nights INTEGER NOT NULL DEFAULT 1,
            adults INTEGER NOT NULL DEFAULT 2,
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
            created_at TEXT, updated_at TEXT,
            UNIQUE(gateway, transaction_id)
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

    QuoteOrderSyncTestEnv::reset();
    $wpdb            = new QuoteOrderSyncSqliteWpdb($pdo);
    $GLOBALS['wpdb'] = $wpdb;
    $_SERVER['REMOTE_ADDR'] = '203.0.113.50';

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

    // Auto-wire full service graph via Container::get (verifies zero circular DI!)
    $syncService      = Container::get(QuotePaymentOrderSync::class);
    $orderService     = Container::get(OrderService::class);
    $draftService     = Container::get(OrderDraftService::class);
    $quoteService     = Container::get(BookingQuoteService::class);
    $quotePaymentSvc  = Container::get(BookingQuotePaymentService::class);
    $quoteRepo        = Container::get(BookingQuoteRepository::class);
    $quotePaymentRepo = Container::get(BookingQuotePaymentRepository::class);
    $orderRepo        = Container::get(OrderRepository::class);
    $paymentLogRepo   = Container::get(PaymentLogRepository::class);
    $couponRepo       = Container::get(CouponRepository::class);
    $hotelRepo        = Container::get(HotelRepository::class);
    $roomRepo         = Container::get(RoomRepository::class);
    $roomPriceRepo    = Container::get(RoomPriceRepository::class);

    // Register production listeners (OrderEmailService + QuoteEmailService + QuotePaymentOrderSync)
    OrderEmailService::register();
    QuoteEmailService::register();
    QuotePaymentOrderSync::register();

    $pluginSource = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Plugin.php');
    $assert(
        'NEW-9 DI & boot: Container auto-wires QuotePaymentOrderSync without circular dependency and Plugin::boot registers it',
        $syncService instanceof QuotePaymentOrderSync
            && class_exists(Plugin::class)
            && str_contains($pluginSource, 'Service\\Order\\QuotePaymentOrderSync::register();')
            && isset(QuoteOrderSyncTestEnv::$actions[HookRegistry::QUOTE_PAYMENT_RECEIVED][10])
    );

    // Seed hotel, room, and inventory
    $hotel = $hotelRepo->create([
        'post_id'   => 1,
        'name'      => 'Imperial Vũng Tàu',
        'slug'      => 'imperial-vung-tau',
        'is_active' => 1,
    ]);
    $room = $roomRepo->create([
        'hotel_id'   => (int) $hotel['id'],
        'name'       => 'Deluxe Ocean View',
        'base_price' => 1_500_000,
        'is_active'  => 1,
    ]);
    $roomId = (int) $room['id'];
    foreach (['2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13'] as $date) {
        $roomPriceRepo->create([
            'room_id'   => $roomId,
            'date'      => $date,
            'price'     => 1_500_000,
            'stock'     => 30,
            'is_active' => 1,
        ]);
    }

    $createPublishedQuote = static function (
        string $phone,
        int $discount = 500_000,
        int $depositFixed = 1_000_000,
        string $email = 'customer@vielimousine.test',
    ) use ($quoteService, $roomId): array {
        $draft = $quoteService->createDraft([
            'customer_name'  => 'Khách Báo Giá',
            'customer_phone' => $phone,
            'customer_email' => $email,
            'title'          => 'Combo Imperial 3N2Đ',
            'items'          => [[
                'room_id'      => $roomId,
                'booking_type' => 'room',
                'checkin'      => '2026-12-10',
                'checkout'     => '2026-12-12', // 2 nights * 1,500,000 = 3,000,000 subtotal
                'adults'       => 2,
            ]],
            'discount'       => $discount,
            'deposit_type'   => 'fixed',
            'deposit_value'  => $depositFixed,
            'valid_until'    => '2099-12-31 23:59:59',
        ], 1);
        return $quoteService->publish((int) $draft['id'], 1);
    };

    $sepayPayload = static function (string $invoice, string $txId, int $amount): array {
        return [
            'id'              => $txId,
            'code'            => $invoice,
            'content'         => 'Chuyen khoan ' . $invoice,
            'referenceCode'   => 'FT-' . $txId,
            'transferType'    => 'in',
            'transferAmount'  => $amount,
            'accountNumber'   => '0123456789',
            'transactionDate' => '2026-11-24 16:05:00',
        ];
    };

    $publicShow = static function (string $publicId): array {
        QuoteOrderSyncTestEnv::$transients = [];
        $req = new WP_REST_Request('GET', '/public/booking-quotes/' . $publicId);
        $req->set_param('public_id', $publicId);
        $resp = PublicBookingQuoteController::show($req);
        return ['status' => $resp->get_status(), 'data' => $resp->get_data()['data'] ?? null];
    };

    $publicCheckout = static function (string $publicId): array {
        QuoteOrderSyncTestEnv::$transients = [];
        $req = new WP_REST_Request('POST', '/public/booking-quotes/' . $publicId . '/checkout');
        $req->set_param('public_id', $publicId);
        $req->set_json_params([]);
        $resp = PublicBookingQuoteController::checkout($req);
        return ['status' => $resp->get_status(), 'data' => $resp->get_data()['data'] ?? null];
    };

    // =========================================================================
    // 1. No active order -> no-op (unconverted quote, draft, cancelled, no_show)
    // =========================================================================

    // 1a. Unconverted quote: receipt accepted -> quote paid_amount updated, order ledger untouched (no-op)
    $q1        = $createPublishedQuote('0911000001');
    $q1Id      = (int) $q1['id'];
    $q1Pub     = (string) $q1['public_id'];
    $showPreQ1 = $publicShow($q1Pub);
    $assert(
        'NEW-9 public API: unconverted quote exposes converted_order_code = null and can_checkout = true',
        $showPreQ1['status'] === 200
            && is_array($showPreQ1['data'])
            && array_key_exists('converted_order_code', $showPreQ1['data'])
            && $showPreQ1['data']['converted_order_code'] === null
            && $showPreQ1['data']['can_checkout'] === true
    );

    $depCheckoutQ1 = $publicCheckout($q1Pub);
    $depInvQ1      = (string) ($depCheckoutQ1['data']['transfer']['memo'] ?? '');
    $resDepQ1      = $quotePaymentSvc->processWebhook($sepayPayload($depInvQ1, 'TX-Q1-DEP-1', 1_000_000), '127.0.0.1');
    $ledgerCount1  = (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_vie_payment_log');
    $assert(
        'NEW-9 no-op (unconverted): quote deposit receipt commits cleanly with zero order ledger entries',
        $resDepQ1 === ['accepted' => true, 'reason' => null]
            && (int) $quoteRepo->find($q1Id)['paid_amount'] === 1_000_000
            && $ledgerCount1 === 0
    );

    // 1b. Quote with ONLY an order draft (`status = 'draft'`): converted_order_code remains null & sync is no-op
    $qDraft    = $createPublishedQuote('0911000002');
    $qDraftId  = (int) $qDraft['id'];
    $qDraftPub = (string) $qDraft['public_id'];
    $savedDraft = $draftService->save($quoteService->orderDraftPayload($qDraftId, 1), 1);

    $showWithDraft = $publicShow($qDraftPub);
    $depInvDraft   = (string) ($publicCheckout($qDraftPub)['data']['transfer']['memo'] ?? '');
    $resDepDraft   = $quotePaymentSvc->processWebhook($sepayPayload($depInvDraft, 'TX-QDRAFT-DEP', 1_000_000), '127.0.0.1');
    $draftRowAfter = $orderRepo->find((int) $savedDraft['id']);
    $assert(
        'NEW-9 no-op (draft): draft order is ignored by sync and exposes converted_order_code = null',
        $resDepDraft === ['accepted' => true, 'reason' => null]
            && $showWithDraft['data']['converted_order_code'] === null
            && ($draftRowAfter['status'] ?? '') === 'draft'
            && (int) ($draftRowAfter['paid_amount'] ?? -1) === 0
            && (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM wp_vie_payment_log WHERE order_id = %d', (int) $savedDraft['id'])) === 0
    );

    // Promoting that draft afterwards still credits the accepted quote receipt onto the created order
    $promotedFromDraft = $orderService->create(
        OrderRequest::fromArray([
            'customer' => ['phone' => '0911000002', 'name' => 'Khách Báo Giá'],
            'source'   => 'booking_quote',
            'items'    => [[
                'room_id' => $roomId, 'booking_type' => 'room',
                'checkin' => '2026-12-10', 'checkout' => '2026-12-12', 'adults' => 2,
            ]],
        ], null, '127.0.0.1', 'Test'),
        [
            'is_staff'         => true,
            'manual_discount'  => 500_000,
            'booking_quote_id' => $qDraftId,
            'draft_id'         => (int) $savedDraft['id'],
        ]
    );
    $assert(
        'NEW-9 draft promotion: promoting draft after quote payment credits receipt to the active order',
        (int) $promotedFromDraft['paid_amount'] === 1_000_000
            && $promotedFromDraft['payment_status'] === 'partial'
            && $publicShow($qDraftPub)['data']['converted_order_code'] === $promotedFromDraft['code']
    );

    // 1c. Cancelled order linked to quote -> converted_order_code becomes null & post-cancel quote receipt is a no-op
    $orderService->cancel((int) $promotedFromDraft['id'], 'Khách đổi lịch', 1, 1_000_000);
    $showAfterCancel = $publicShow($qDraftPub);
    $balInvCancelled = (string) ($publicCheckout($qDraftPub)['data']['transfer']['memo'] ?? '');
    $resBalCancelled = $quotePaymentSvc->processWebhook($sepayPayload($balInvCancelled, 'TX-QDRAFT-BAL-CANCELLED', 1_500_000), '127.0.0.1');
    $cancelledReload = $orderRepo->find((int) $promotedFromDraft['id']);
    $assert(
        'NEW-9 no-op (cancelled): cancelled order is NOT credited on subsequent quote payment and converted_order_code is null',
        $resBalCancelled === ['accepted' => true, 'reason' => null]
            && $showAfterCancel['data']['converted_order_code'] === null
            && ($cancelledReload['status'] ?? '') === 'cancelled'
            && (int) ($cancelledReload['paid_amount'] ?? -1) === 0
            && $cancelledReload['payment_status'] === 'refunded'
    );

    // 1d. no_show order linked to quote -> converted_order_code is null & quote payment is a no-op
    $qNoShow    = $createPublishedQuote('0911000003');
    $qNoShowId  = (int) $qNoShow['id'];
    $qNoShowPub = (string) $qNoShow['public_id'];
    $noShowOrd  = $orderService->create(
        OrderRequest::fromArray([
            'customer' => ['phone' => '0911000003', 'name' => 'Khách NoShow'],
            'source'   => 'booking_quote',
            'items'    => [[
                'room_id' => $roomId, 'booking_type' => 'room',
                'checkin' => '2026-12-10', 'checkout' => '2026-12-12', 'adults' => 2,
            ]],
        ], null, '127.0.0.1', 'Test'),
        ['is_staff' => true, 'manual_discount' => 500_000, 'booking_quote_id' => $qNoShowId]
    );
    $orderService->transition((int) $noShowOrd['id'], 'no_show', 1);
    $depInvNoShow = (string) ($publicCheckout($qNoShowPub)['data']['transfer']['memo'] ?? '');
    $resNoShowPay = $quotePaymentSvc->processWebhook($sepayPayload($depInvNoShow, 'TX-QNOSHOW-DEP', 1_000_000), '127.0.0.1');
    $assert(
        'NEW-9 no-op (no_show): no_show order is NOT credited on quote payment and converted_order_code is null',
        $resNoShowPay === ['accepted' => true, 'reason' => null]
            && $publicShow($qNoShowPub)['data']['converted_order_code'] === null
            && (int) $orderRepo->find((int) $noShowOrd['id'])['paid_amount'] === 0
    );

    // =========================================================================
    // 2. Receipt accepted AFTER confirm gets credited exactly once + notifications + public converted_order_code
    // =========================================================================
    // q1 already has 1,000,000 deposit out of 2,500,000 total. Convert to order and confirm!
    $orderQ1 = $orderService->create(
        OrderRequest::fromArray([
            'customer' => ['phone' => '0911000001', 'name' => 'Khách Báo Giá', 'email' => 'customer@vielimousine.test'],
            'source'   => 'booking_quote',
            'items'    => [[
                'room_id' => $roomId, 'booking_type' => 'room',
                'checkin' => '2026-12-10', 'checkout' => '2026-12-12', 'adults' => 2,
            ]],
        ], null, '127.0.0.1', 'Test'),
        ['is_staff' => true, 'manual_discount' => 500_000, 'booking_quote_id' => $q1Id]
    );
    $orderQ1Id   = (int) $orderQ1['id'];
    $orderQ1Code = (string) $orderQ1['code'];
    $confirmedQ1 = $orderService->transition($orderQ1Id, 'confirmed', 1);

    $assert(
        'NEW-9 setup: confirmed order starts with 1,000,000 deposit credited (payment_status = partial)',
        $confirmedQ1['status'] === 'confirmed'
            && (int) $confirmedQ1['total'] === 2_500_000
            && (int) $confirmedQ1['paid_amount'] === 1_000_000
            && $confirmedQ1['payment_status'] === 'partial'
    );

    // Public quote page/API still allows checkout AND exposes converted_order_code
    $showConvertedQ1 = $publicShow($q1Pub);
    $balCheckoutQ1   = $publicCheckout($q1Pub);
    $balInvQ1        = (string) ($balCheckoutQ1['data']['transfer']['memo'] ?? '');
    $assert(
        'NEW-9 public API: converted quote exposes converted_order_code and still allows balance checkout',
        $showConvertedQ1['status'] === 200
            && $showConvertedQ1['data']['converted_order_code'] === $orderQ1Code
            && $showConvertedQ1['data']['can_checkout'] === true
            && (int) $showConvertedQ1['data']['remaining_amount'] === 1_500_000
            && $balCheckoutQ1['status'] === 200
            && (int) ($balCheckoutQ1['data']['amount'] ?? 0) === 1_500_000
            && ($balCheckoutQ1['data']['purpose'] ?? '') === 'balance'
    );

    // Customer pays 1,500,000 balance via SePay VQ code AFTER order is already confirmed
    QuoteOrderSyncTestEnv::$firedHooks = [];
    QuoteOrderSyncTestEnv::$scheduled  = [];
    QuoteOrderSyncTestEnv::$sentMails  = [];
    $txStartsBeforeSync                = $wpdb->txStarts;
    $txCommitsBeforeSync               = $wpdb->txCommits;

    $resBalQ1 = $quotePaymentSvc->processWebhook($sepayPayload($balInvQ1, 'TX-Q1-BAL-AFTER-CONFIRM', 1_500_000), '127.0.0.1');

    // Quote payment TX (1) + QuotePaymentOrderSync TX (1) = 2 separate committed TXs
    $reloadedOrderQ1 = $orderService->buildDetail($orderQ1Id);
    $q1Receipts      = $quotePaymentRepo->acceptedReceipts($q1Id);
    $balReceiptId    = (int) $q1Receipts[1]['id'];
    $q1TransferLogs  = array_values(array_filter(
        $reloadedOrderQ1['payments'],
        static fn(array $p): bool => ($p['gateway'] ?? '') === 'quote_transfer'
    ));

    $q1TransferByTx = array_column($q1TransferLogs, null, 'transaction_id');
    $balTxKey       = 'quote_receipt:' . $balReceiptId;

    $assert(
        'NEW-9 post-confirm sync: balance receipt accepted after confirm credits linked order exactly once in its own TX',
        $resBalQ1 === ['accepted' => true, 'reason' => null]
            && ($wpdb->txStarts - $txStartsBeforeSync) === 2
            && ($wpdb->txCommits - $txCommitsBeforeSync) === 2
            && (int) $reloadedOrderQ1['paid_amount'] === 2_500_000
            && $reloadedOrderQ1['payment_status'] === 'paid'
            && !empty($reloadedOrderQ1['paid_at'])
            && count($q1TransferLogs) === 2
            && isset($q1TransferByTx[$balTxKey])
            && (int) ($q1TransferByTx[$balTxKey]['amount'] ?? 0) === 1_500_000
    );

    // Check internal admin note + order activity log + email notification path (no duplicate customer "paid" email)
    $syncActivityJson = json_decode((string) $wpdb->get_var($wpdb->prepare(
        "SELECT after_json FROM wp_vie_activity_log WHERE entity_type = 'order' AND entity_id = %d AND action = 'quote_payment_synced' ORDER BY id DESC LIMIT 1",
        $orderQ1Id
    )), true);
    $paymentLoggedFired = array_values(array_filter(
        QuoteOrderSyncTestEnv::$firedHooks,
        static fn(array $h): bool => $h['hook'] === HookRegistry::PAYMENT_LOGGED
    ));
    $orderEmailQueued = array_values(array_filter(
        QuoteOrderSyncTestEnv::$scheduled,
        static fn(array $s): bool => $s['hook'] === OrderEmailService::QUEUE_HOOK
    ));
    $quoteEmailQueued = array_values(array_filter(
        QuoteOrderSyncTestEnv::$scheduled,
        static fn(array $s): bool => $s['hook'] === QuoteEmailService::QUEUE_HOOK
    ));

    // Dispatch queued QuoteEmailService job to verify admin_quote_paid + quote_paid actually send once
    foreach ($quoteEmailQueued as $job) {
        Container::get(QuoteEmailService::class)->dispatchScheduled(...$job['args']);
    }

    $assert(
        'NEW-9 notifications: updates internal_note & activity_log, sends admin_quote_paid + quote_paid once, suppresses OrderEmailService PAYMENT_LOGGED duplicate',
        str_contains((string) ($reloadedOrderQ1['internal_note'] ?? ''), (string) $q1['code'])
            && (int) ($syncActivityJson['quote_transferred_amount'] ?? 0) === 1_500_000
            && ($syncActivityJson['payment_status'] ?? '') === 'paid'
            && $paymentLoggedFired === []
            && $orderEmailQueued === []
            && count($quoteEmailQueued) === 1
            && count(QuoteOrderSyncTestEnv::$sentMails) === 2 // 1 admin_quote_paid + 1 customer quote_paid
    );

    // =========================================================================
    // 3. Replay doesn't double credit (both webhook replay AND direct hook/listener replay)
    // =========================================================================
    $notesBeforeReplay    = (string) $reloadedOrderQ1['internal_note'];
    $syncLogsBeforeReplay = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM wp_vie_activity_log WHERE entity_type = 'order' AND entity_id = %d AND action = 'quote_payment_synced'",
        $orderQ1Id
    ));

    $webhookReplay = $quotePaymentSvc->processWebhook($sepayPayload($balInvQ1, 'TX-Q1-BAL-AFTER-CONFIRM', 1_500_000), '127.0.0.1');
    do_action(HookRegistry::QUOTE_PAYMENT_RECEIVED, $q1Id, $q1Receipts[1], $quoteRepo->find($q1Id));
    $directReplay  = $syncService->onQuotePaymentReceived($q1Id, $q1Receipts[1], $quoteRepo->find($q1Id));

    $afterReplayOrder = $orderService->buildDetail($orderQ1Id);
    $syncLogsAfter    = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM wp_vie_activity_log WHERE entity_type = 'order' AND entity_id = %d AND action = 'quote_payment_synced'",
        $orderQ1Id
    ));

    $assert(
        'NEW-9 replay idempotency: webhook replay and duplicate hook dispatch do not double credit or duplicate notes/logs',
        $webhookReplay === ['accepted' => true, 'reason' => 'duplicate_ignored']
            && $directReplay['credited_amount'] === 0
            && $directReplay['credited_count'] === 0
            && (int) $afterReplayOrder['paid_amount'] === 2_500_000
            && count($afterReplayOrder['payments']) === 2
            && (string) $afterReplayOrder['internal_note'] === $notesBeforeReplay
            && $syncLogsAfter === $syncLogsBeforeReplay
    );

    // =========================================================================
    // 4. Pending order auto-confirm when vie_sepay_auto_confirm_on_paid = true
    // =========================================================================
    QuoteOrderSyncTestEnv::$options['vie_sepay_auto_confirm_on_paid'] = true;
    $qAuto    = $createPublishedQuote('0911000004', 500_000, 2_500_000); // 100% deposit = full 2,500,000
    $qAutoId  = (int) $qAuto['id'];
    $qAutoPub = (string) $qAuto['public_id'];
    $ordAuto  = $orderService->create(
        OrderRequest::fromArray([
            'customer' => ['phone' => '0911000004', 'name' => 'Khách AutoConfirm', 'email' => 'auto@vielimousine.test'],
            'source'   => 'booking_quote',
            'items'    => [[
                'room_id' => $roomId, 'booking_type' => 'room',
                'checkin' => '2026-12-10', 'checkout' => '2026-12-12', 'adults' => 2,
            ]],
        ], null, '127.0.0.1', 'Test'),
        ['is_staff' => true, 'manual_discount' => 500_000, 'booking_quote_id' => $qAutoId]
    );
    $ordAutoId = (int) $ordAuto['id'];
    $invAuto   = (string) ($publicCheckout($qAutoPub)['data']['transfer']['memo'] ?? '');

    QuoteOrderSyncTestEnv::$firedHooks = [];
    $resAuto = $quotePaymentSvc->processWebhook($sepayPayload($invAuto, 'TX-QAUTO-FULL', 2_500_000), '127.0.0.1');
    $reloadedAuto = $orderRepo->find($ordAutoId);
    $confirmedFired = array_values(array_filter(
        QuoteOrderSyncTestEnv::$firedHooks,
        static fn(array $h): bool => $h['hook'] === HookRegistry::ORDER_CONFIRMED
    ));
    $paymentLoggedAuto = array_values(array_filter(
        QuoteOrderSyncTestEnv::$firedHooks,
        static fn(array $h): bool => $h['hook'] === HookRegistry::PAYMENT_LOGGED
    ));
    QuoteOrderSyncTestEnv::$options['vie_sepay_auto_confirm_on_paid'] = false;

    $assert(
        'NEW-9 auto-confirm: full quote payment on pending order auto-confirms and fires ORDER_CONFIRMED post-commit without PAYMENT_LOGGED',
        $resAuto === ['accepted' => true, 'reason' => null]
            && ($reloadedAuto['status'] ?? '') === 'confirmed'
            && ($reloadedAuto['payment_status'] ?? '') === 'paid'
            && (int) ($reloadedAuto['paid_amount'] ?? 0) === 2_500_000
            && count($confirmedFired) === 1
            && $confirmedFired[0]['in_tx'] === false
            && $paymentLoggedAuto === []
    );

    // =========================================================================
    // 5. Caps respected (aggregate quote_paid:<id> cap AND order payable-balance cap)
    // =========================================================================

    // 5a. Aggregate fallback cap (`max(quote.paid_amount, Σaccepted receipts)`):
    // Seed a published quote with paid_amount=300,000 and 0 receipt rows initially -> OrderService::create
    // records `quote_paid:<id>` = 300,000. Then insert Receipt #1 (300,000) and accept Receipt #2 (700,000)
    // via webhook (bringing quote paid_amount to 1,000,000 on a 2,500,000 order).
    // Total `quote_transfer` credited on the order MUST be capped at 1,000,000 (never 1,300,000)!
    $qCapA    = $createPublishedQuote('0911000005', 500_000, 300_000);
    $qCapAId  = (int) $qCapA['id'];
    $qCapAPub = (string) $qCapA['public_id'];
    $quoteRepo->updateFinancialStateChecked($qCapAId, ['paid_amount' => 300_000, 'payment_review' => false]);

    $ordCapA = $orderService->create(
        OrderRequest::fromArray([
            'customer' => ['phone' => '0911000005', 'name' => 'Khách Cap Aggregate'],
            'source'   => 'booking_quote',
            'items'    => [[
                'room_id' => $roomId, 'booking_type' => 'room',
                'checkin' => '2026-12-10', 'checkout' => '2026-12-12', 'adults' => 2,
            ]],
        ], null, '127.0.0.1', 'Test'),
        ['is_staff' => true, 'manual_discount' => 500_000, 'booking_quote_id' => $qCapAId]
    );
    $ordCapAId = (int) $ordCapA['id'];
    $orderService->transition($ordCapAId, 'confirmed', 1);

    // Backfill original 300,000 receipt row in DB, then pay 2,200,000 balance via checkout + webhook (total quote paid = 2,500,000)
    $seedIntent = $quotePaymentRepo->createIntentChecked([
        'quote_id'        => $qCapAId,
        'invoice'         => 'VQ' . str_repeat('A1B2C3', 5),
        'purpose'         => 'deposit',
        'expected_amount' => 300_000,
        'currency'        => 'VND',
        'status'          => 'pending',
    ]);
    $quotePaymentRepo->createReceiptChecked([
        'quote_id'        => $qCapAId,
        'intent_id'       => (int) $seedIntent['id'],
        'invoice'         => (string) $seedIntent['invoice'],
        'transaction_id'  => 'TX-CAPA-SEED-300K',
        'received_amount' => 300_000,
        'order_amount'    => 300_000,
        'currency'        => 'VND',
        'outcome'         => 'accepted',
        'paid_at'         => '2026-11-24 15:50:00',
    ]);
    $quotePaymentRepo->markPaidChecked((int) $seedIntent['id'], 'TX-CAPA-SEED-300K', 300_000, '2026-11-24 15:50:00');

    // Sync right now while quote paid_amount = 300,000 & Σreceipts = 300,000 -> cap = 300,000 -> 0 extra credited!
    $midSyncCapA = $syncService->onQuotePaymentReceived($qCapAId);
    $assert(
        'NEW-9 cap (aggregate 300k): existing quote_paid:<id> prevents double-crediting the 300,000 receipt',
        $midSyncCapA['credited_amount'] === 0
            && (int) $orderRepo->find($ordCapAId)['paid_amount'] === 300_000
    );

    // Now customer pays remaining 2,200,000 on quote (quote paid_amount becomes 2,500,000) -> order reaches 2,500,000 (not 2,800,000!)
    $balInvCapA = (string) ($publicCheckout($qCapAPub)['data']['transfer']['memo'] ?? '');
    $resCapABal = $quotePaymentSvc->processWebhook($sepayPayload($balInvCapA, 'TX-CAPA-BAL-2200K', 2_200_000), '127.0.0.1');
    $afterCapA  = $orderService->buildDetail($ordCapAId);
    $assert(
        'NEW-9 cap (aggregate + balance): total quote_transfer credits capped at quote paid total (2,500,000, never 2,800,000)',
        $resCapABal === ['accepted' => true, 'reason' => null]
            && (int) $afterCapA['paid_amount'] === 2_500_000
            && $afterCapA['payment_status'] === 'paid'
    );

    // 5b. Order payable-balance cap (`order.total - order.paid_amount`):
    // Quote total = 2,500,000 (deposit 1,000,000 + balance 1,500,000), but staff applies a 500,000 coupon
    // when creating the order so `order.total = 2,000,000`. After 1,000,000 deposit + 1,500,000 quote balance,
    // order credit MUST cap at 1,000,000 so `order.paid_amount === 2,000,000 === order.total`.
    $couponRepo->create([
        'code'      => 'VIP500K',
        'type'      => 'fixed',
        'value'     => 500_000,
        'is_active' => 1,
    ]);
    $qCapB    = $createPublishedQuote('0911000006', 500_000, 1_000_000);
    $qCapBId  = (int) $qCapB['id'];
    $qCapBPub = (string) $qCapB['public_id'];

    $depInvCapB = (string) ($publicCheckout($qCapBPub)['data']['transfer']['memo'] ?? '');
    $quotePaymentSvc->processWebhook($sepayPayload($depInvCapB, 'TX-CAPB-DEP-1M', 1_000_000), '127.0.0.1');
    // Issue the 1.5M balance intent BEFORE staff converts the quote with a 500k coupon (post-conversion
    // checkout now caps at 1M per R2B-2; pre-existing QR intents exercise the NEW-9 overflow path).
    $balInvCapB = (string) ($publicCheckout($qCapBPub)['data']['transfer']['memo'] ?? '');

    $ordCapB = $orderService->create(
        OrderRequest::fromArray([
            'customer'    => ['phone' => '0911000006', 'name' => 'Khách Cap OrderTotal', 'email' => 'capb@vielimousine.test'],
            'source'      => 'booking_quote',
            'coupon_code' => 'VIP500K',
            'items'       => [[
                'room_id' => $roomId, 'booking_type' => 'room',
                'checkin' => '2026-12-10', 'checkout' => '2026-12-12', 'adults' => 2,
            ]],
        ], null, '127.0.0.1', 'Test'),
        ['is_staff' => true, 'manual_discount' => 500_000, 'booking_quote_id' => $qCapBId]
    );
    $ordCapBId = (int) $ordCapB['id'];
    $orderService->transition($ordCapBId, 'confirmed', 1);

    // R2B-2 webhook: the stale 1.5M intent no longer matches the capped due (1M), so it goes to review
    // (current_due_mismatch) instead of being auto-accepted. Staff then accepts it, which drives the
    // NEW-9 overflow path through resolveReview's direct sync.
    QuoteOrderSyncTestEnv::$firedHooks = [];
    $resCapBBal = $quotePaymentSvc->processWebhook($sepayPayload($balInvCapB, 'TX-CAPB-BAL-1500K', 1_500_000), '127.0.0.1');
    $capBReviewRow = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM wp_vie_booking_quote_payment_receipt WHERE quote_id = %d AND outcome = %s",
        $qCapBId,
        'review'
    ), ARRAY_A);
    $capBQuoteReviewHooks = array_values(array_filter(
        QuoteOrderSyncTestEnv::$firedHooks,
        static fn(array $h): bool => $h['hook'] === HookRegistry::PAYMENT_NEEDS_REVIEW
    ));
    $assert(
        'R2B-2 webhook: stale pre-conversion 1.5M intent (capped due 1M) is held for review as current_due_mismatch, order not credited',
        $resCapBBal === ['accepted' => true, 'reason' => 'review_required']
            && ($capBReviewRow['reason'] ?? '') === 'current_due_mismatch'
            && (int) ($capBReviewRow['received_amount'] ?? 0) === 1_500_000
            && count($capBQuoteReviewHooks) === 1
            && ($capBQuoteReviewHooks[0]['args'][0]['source'] ?? '') === 'quote'
            && (int) $quoteRepo->find($qCapBId)['paid_amount'] === 1_000_000
            && (int) $orderRepo->find($ordCapBId)['paid_amount'] === 1_000_000
    );

    QuoteOrderSyncTestEnv::$firedHooks = [];
    QuoteOrderSyncTestEnv::$scheduled  = [];
    $quotePaymentSvc->resolveReview($qCapBId, (int) ($capBReviewRow['id'] ?? 0), 'accept', 1);
    $afterCapB  = $orderService->buildDetail($ordCapBId);

    $assert(
        'NEW-9 cap (order total): staff-accepted quote receipt exceeding order remaining due is capped at order.total (2,000,000)',
        ($quoteRepo->find($qCapBId)['payment_review'] ?? true) == false
            && (int) $quoteRepo->find($qCapBId)['paid_amount'] === 2_500_000
            && (int) $afterCapB['total'] === 2_000_000
            && (int) $afterCapB['paid_amount'] === 2_000_000
            && $afterCapB['payment_status'] === 'paid'
            && count($afterCapB['payments']) === 2
            && (int) $afterCapB['payments'][0]['amount'] === 1_000_000
    );

    $reviewHooks = static fn(): array => array_values(array_filter(
        QuoteOrderSyncTestEnv::$firedHooks,
        static fn(array $h): bool => $h['hook'] === HookRegistry::PAYMENT_NEEDS_REVIEW
    ));
    $overflowLogCount = static fn(int $orderId): int => (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM wp_vie_activity_log WHERE entity_type = 'order' AND entity_id = %d AND action = 'quote_payment_overflow'",
        $orderId
    ));

    // 5c. Overpayment is NOT silently dropped: the 500,000 the order cannot absorb goes to admin review.
    // (resolveReview syncs directly and never re-queues the quote-paid email.)
    $capBReviews   = $reviewHooks();
    $capBQuoteMail = array_values(array_filter(
        QuoteOrderSyncTestEnv::$scheduled,
        static fn(array $s): bool => $s['hook'] === QuoteEmailService::QUEUE_HOOK
    ));
    $assert(
        'NEW-9 overflow: partial-credit remainder (500,000) is logged once, noted, and alerted post-commit via PAYMENT_NEEDS_REVIEW',
        count($capBReviews) === 1
            && $capBReviews[0]['in_tx'] === false
            && ($capBReviews[0]['args'][0]['source'] ?? '') === 'order'
            && ($capBReviews[0]['args'][0]['reason'] ?? '') === 'amount_mismatch'
            && (int) ($capBReviews[0]['args'][0]['amount'] ?? 0) === 500_000
            && (int) ($capBReviews[0]['args'][0]['matched_id'] ?? 0) === $ordCapBId
            && ($capBReviews[0]['args'][0]['transaction_id'] ?? '') === 'TX-CAPB-BAL-1500K'
            && $overflowLogCount($ordCapBId) === 1
            && str_contains((string) ($afterCapB['internal_note'] ?? ''), '[Cần đối soát]')
            && $capBQuoteMail === []
    );

    // 5d. Order already fully paid + another accepted quote receipt -> 0 credited, full amount to review, once.
    $extraIntent = $quotePaymentRepo->createIntentChecked([
        'quote_id'        => $qCapBId,
        'invoice'         => 'VQ' . str_repeat('D4E5F6', 5),
        'purpose'         => 'balance',
        'expected_amount' => 200_000,
        'currency'        => 'VND',
        'status'          => 'pending',
    ]);
    $extraReceipt = $quotePaymentRepo->createReceiptChecked([
        'quote_id'        => $qCapBId,
        'intent_id'       => (int) $extraIntent['id'],
        'invoice'         => (string) $extraIntent['invoice'],
        'transaction_id'  => 'TX-CAPB-EXTRA-200K',
        'received_amount' => 200_000,
        'order_amount'    => 200_000,
        'currency'        => 'VND',
        'outcome'         => 'accepted',
        'paid_at'         => '2026-11-24 16:30:00',
    ]);
    $quotePaymentRepo->markPaidChecked((int) $extraIntent['id'], 'TX-CAPB-EXTRA-200K', 200_000, '2026-11-24 16:30:00');
    QuoteOrderSyncTestEnv::$firedHooks = [];
    do_action(HookRegistry::QUOTE_PAYMENT_RECEIVED, $qCapBId, $extraReceipt, $quoteRepo->find($qCapBId));
    $fullPaidReviews = $reviewHooks();
    QuoteOrderSyncTestEnv::$firedHooks = [];
    $fullPaidReplay  = $syncService->onQuotePaymentReceived($qCapBId);
    $orderService->transition($ordCapBId, 'completed', 1);
    $afterFullPaid   = $orderService->buildDetail($ordCapBId);
    $assert(
        'NEW-9 overflow (order fully paid): extra receipt is not credited, alerted once (200,000), never re-alerted or auto-credited on replay',
        count($fullPaidReviews) === 1
            && (int) ($fullPaidReviews[0]['args'][0]['amount'] ?? 0) === 200_000
            && ($fullPaidReviews[0]['args'][0]['reference_id'] ?? '') === 'quote_receipt:' . (int) $extraReceipt['id']
            && $reviewHooks() === []
            && $fullPaidReplay['credited_amount'] === 0
            && $fullPaidReplay['overflow_amount'] === 0
            && $overflowLogCount($ordCapBId) === 2
            && (int) $afterFullPaid['paid_amount'] === 2_000_000
            && count($afterFullPaid['payments']) === 2
    );

    // 6. Listener failure: the webhook still succeeds, quote-paid email still queued, admin alerted; a later
    //    sync (e.g. retry) credits the receipt exactly once with the same per-receipt key.
    $qFail    = $createPublishedQuote('0911000007');
    $qFailId  = (int) $qFail['id'];
    $qFailPub = (string) $qFail['public_id'];
    $quotePaymentSvc->processWebhook($sepayPayload((string) ($publicCheckout($qFailPub)['data']['transfer']['memo'] ?? ''), 'TX-FAIL-DEP', 1_000_000), '127.0.0.1');
    $ordFail = $orderService->create(
        OrderRequest::fromArray([
            'customer' => ['phone' => '0911000007', 'name' => 'Khách Lỗi Sync', 'email' => 'fail@vielimousine.test'],
            'source'   => 'booking_quote',
            'items'    => [[
                'room_id' => $roomId, 'booking_type' => 'room',
                'checkin' => '2026-12-10', 'checkout' => '2026-12-12', 'adults' => 2,
            ]],
        ], null, '127.0.0.1', 'Test'),
        ['is_staff' => true, 'manual_discount' => 500_000, 'booking_quote_id' => $qFailId]
    );
    $ordFailId = (int) $ordFail['id'];
    $orderService->transition($ordFailId, 'confirmed', 1);
    $balInvFail = (string) ($publicCheckout($qFailPub)['data']['transfer']['memo'] ?? '');

    QuoteOrderSyncTestEnv::$firedHooks = [];
    QuoteOrderSyncTestEnv::$scheduled  = [];
    // Break the order ledger only while the sync listener (priority 10) runs, after the quote TX committed.
    $breakLedger   = static function () use ($pdo): void {
        $pdo->exec('ALTER TABLE wp_vie_payment_log RENAME TO wp_vie_payment_log_off');
    };
    $restoreLedger = static function () use ($pdo): void {
        $pdo->exec('ALTER TABLE wp_vie_payment_log_off RENAME TO wp_vie_payment_log');
    };
    add_action(HookRegistry::QUOTE_PAYMENT_RECEIVED, $breakLedger, 5, 0);
    add_action(HookRegistry::QUOTE_PAYMENT_RECEIVED, $restoreLedger, 15, 0);
    $prevLogHandler = ini_set('error_log', '/dev/null');
    $resFail = $quotePaymentSvc->processWebhook($sepayPayload($balInvFail, 'TX-FAIL-BAL', 1_500_000), '127.0.0.1');
    ini_set('error_log', (string) $prevLogHandler);
    unset(QuoteOrderSyncTestEnv::$actions[HookRegistry::QUOTE_PAYMENT_RECEIVED][5], QuoteOrderSyncTestEnv::$actions[HookRegistry::QUOTE_PAYMENT_RECEIVED][15]);
    $failReviews  = $reviewHooks();
    $failMailJobs = array_values(array_filter(
        QuoteOrderSyncTestEnv::$scheduled,
        static fn(array $s): bool => $s['hook'] === QuoteEmailService::QUEUE_HOOK
    ));
    $midFail = $orderService->buildDetail($ordFailId);
    $retry   = $syncService->onQuotePaymentReceived($qFailId);
    $retry2  = $syncService->onQuotePaymentReceived($qFailId);
    $endFail = $orderService->buildDetail($ordFailId);
    $assert(
        'NEW-9 failure isolation: sync exception keeps webhook accepted + quote_paid email, alerts admin, retry credits once',
        $resFail === ['accepted' => true, 'reason' => null]
            && count($failMailJobs) === 1
            && count($failReviews) === 1
            && ($failReviews[0]['args'][0]['source'] ?? '') === 'quote'
            && (int) ($failReviews[0]['args'][0]['matched_id'] ?? 0) === $qFailId
            && (int) ($failReviews[0]['args'][0]['amount'] ?? 0) === 1_500_000
            && !$pdo->inTransaction()
            && (int) $midFail['paid_amount'] === 1_000_000
            && $retry['credited_amount'] === 1_500_000
            && $retry2['credited_amount'] === 0
            && (int) $endFail['paid_amount'] === 2_500_000
            && $endFail['payment_status'] === 'paid'
    );

    // 7. converted_order_code is scoped to the requested token: another quote's token never reveals it,
    //    and unknown tokens stay 404 without leaking anything.
    $showFail  = $publicShow($qFailPub);
    $showOther = $publicShow($q1Pub);
    $showBad   = $publicShow(str_repeat('0', strlen($qFailPub)));
    $assert(
        'NEW-9 public scope: converted_order_code only for the quote\'s own public token; unknown token -> 404',
        ($showFail['data']['converted_order_code'] ?? null) === (string) $ordFail['code']
            && ($showOther['data']['converted_order_code'] ?? null) === $orderQ1Code
            && $showBad['status'] === 404
            && $showBad['data'] === null
    );

    // 8. CHECK-NEW9: a review receipt accepted via resolveReview on a quote whose order is ALREADY confirmed
    //    is credited to that order exactly once (post-commit), without re-sending quote-paid emails; a second
    //    resolve is rejected and a repeated sync credits nothing.
    $qRev    = $createPublishedQuote('0911000008');
    $qRevId  = (int) $qRev['id'];
    $qRevPub = (string) $qRev['public_id'];
    $quotePaymentSvc->processWebhook($sepayPayload((string) ($publicCheckout($qRevPub)['data']['transfer']['memo'] ?? ''), 'TX-REV-DEP', 1_000_000), '127.0.0.1');
    $ordRev = $orderService->create(
        OrderRequest::fromArray([
            'customer' => ['phone' => '0911000008', 'name' => 'Khách Đối Soát', 'email' => 'review@vielimousine.test'],
            'source'   => 'booking_quote',
            'items'    => [[
                'room_id' => $roomId, 'booking_type' => 'room',
                'checkin' => '2026-12-10', 'checkout' => '2026-12-12', 'adults' => 2,
            ]],
        ], null, '127.0.0.1', 'Test'),
        ['is_staff' => true, 'manual_discount' => 500_000, 'booking_quote_id' => $qRevId]
    );
    $ordRevId = (int) $ordRev['id'];
    $orderService->transition($ordRevId, 'confirmed', 1);
    // Customer underpays the 1,500,000 balance (1,200,000) -> receipt goes to review, nothing credited yet.
    $balInvRev = (string) ($publicCheckout($qRevPub)['data']['transfer']['memo'] ?? '');
    $resRev    = $quotePaymentSvc->processWebhook($sepayPayload($balInvRev, 'TX-REV-BAL-SHORT', 1_200_000), '127.0.0.1');
    $revRow    = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM wp_vie_booking_quote_payment_receipt WHERE quote_id = %d AND outcome = %s",
        $qRevId,
        'review'
    ), ARRAY_A);
    $revReceiptId = (int) ($revRow['id'] ?? 0);
    $preRev       = $orderService->buildDetail($ordRevId);

    QuoteOrderSyncTestEnv::$firedHooks = [];
    QuoteOrderSyncTestEnv::$scheduled  = [];
    QuoteOrderSyncTestEnv::$sentMails  = [];
    $txStartsBeforeAccept = $wpdb->txStarts;
    $quotePaymentSvc->resolveReview($qRevId, $revReceiptId, 'accept', 1);
    $acceptTxStarts = $wpdb->txStarts - $txStartsBeforeAccept;
    $acceptHooks    = array_map(static fn(array $h): string => (string) $h['hook'], QuoteOrderSyncTestEnv::$firedHooks);
    $acceptMailJobs = array_values(array_filter(
        QuoteOrderSyncTestEnv::$scheduled,
        static fn(array $s): bool => $s['hook'] === QuoteEmailService::QUEUE_HOOK
    ));
    $afterAccept = $orderService->buildDetail($ordRevId);
    $revKeyCount = static fn(): int => (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM wp_vie_payment_log WHERE gateway = %s AND transaction_id = %s",
        'quote_transfer',
        'quote_receipt:' . $revReceiptId
    ));
    $countAfterAccept = $revKeyCount();

    // Second call: resolving the same receipt again is rejected; replaying the sync credits nothing.
    $secondResolve = null;
    try {
        $quotePaymentSvc->resolveReview($qRevId, $revReceiptId, 'accept', 1);
    } catch (\Vie\Service\BookingQuote\BookingQuoteException $e) {
        $secondResolve = $e->errorCode;
    }
    QuotePaymentOrderSync::handleQuotePaymentReceived($qRevId, $revRow, $quoteRepo->find($qRevId));
    $replayRev = $syncService->onQuotePaymentReceived($qRevId);
    $endRev    = $orderService->buildDetail($ordRevId);
    $assert(
        'CHECK-NEW9 review accept: confirmed order credited 1,200,000 exactly once post-commit, no quote-paid email/hook; second call credits nothing',
        $resRev['accepted'] === true
            && $revReceiptId > 0
            && ($preRev['status'] ?? '') === 'confirmed'
            && (int) $preRev['paid_amount'] === 1_000_000
            && $acceptTxStarts === 2 // review TX + separate sync TX (sync runs after the review commit)
            && !$pdo->inTransaction()
            && (int) $afterAccept['paid_amount'] === 2_200_000
            && $afterAccept['payment_status'] === 'partial'
            && $countAfterAccept === 1
            && !in_array(HookRegistry::QUOTE_PAYMENT_RECEIVED, $acceptHooks, true)
            && !in_array(HookRegistry::PAYMENT_NEEDS_REVIEW, $acceptHooks, true)
            && $acceptMailJobs === []
            && QuoteOrderSyncTestEnv::$sentMails === []
            && $secondResolve === 'receipt_already_resolved'
            && $replayRev['credited_amount'] === 0
            && $replayRev['overflow_amount'] === 0
            && $revKeyCount() === 1
            && (int) $endRev['paid_amount'] === 2_200_000,
        json_encode([
            'res' => $resRev, 'rid' => $revReceiptId, 'pre' => $preRev['paid_amount'] ?? null,
            'tx' => $acceptTxStarts, 'paid' => $afterAccept['paid_amount'] ?? null, 'ps' => $afterAccept['payment_status'] ?? null,
            'keys' => $countAfterAccept, 'hooks' => $acceptHooks, 'mails' => count($acceptMailJobs),
            'second' => $secondResolve, 'replay' => $replayRev, 'end' => $endRev['paid_amount'] ?? null,
        ], JSON_UNESCAPED_UNICODE) ?: ''
    );

    // =========================================================================
    // 9. R2B-2: Converted quote caps due_amount & checkout at order remaining due, and returns 409 once settled
    // =========================================================================
    $couponRepo->create([
        'code'      => 'COUPON2M',
        'type'      => 'fixed',
        'value'     => 2_000_000,
        'is_active' => 1,
    ]);
    // 4 rooms * 2 nights * 1,500,000 = 12,000,000 subtotal - 2,000,000 manual discount = 10,000,000 quote total, 3,000,000 deposit.
    $draftR2b2 = $quoteService->createDraft([
        'customer_name'  => 'Khách R2B-2',
        'customer_phone' => '0911000009',
        'customer_email' => 'r2b2@vielimousine.test',
        'title'          => 'Đoàn Imperial 10M',
        'items'          => [[
            'room_id'      => $roomId,
            'booking_type' => 'room',
            'checkin'      => '2026-12-10',
            'checkout'     => '2026-12-12',
            'adults'       => 8,
            'user_rooms'   => 4,
        ]],
        'discount'       => 2_000_000,
        'deposit_type'   => 'fixed',
        'deposit_value'  => 3_000_000,
        'valid_until'    => '2099-12-31 23:59:59',
    ], 1);
    $qR2b2    = $quoteService->publish((int) $draftR2b2['id'], 1);
    $qR2b2Id  = (int) $qR2b2['id'];
    $qR2b2Pub = (string) $qR2b2['public_id'];

    $depInvR2b2 = (string) ($publicCheckout($qR2b2Pub)['data']['transfer']['memo'] ?? '');
    $quotePaymentSvc->processWebhook($sepayPayload($depInvR2b2, 'TX-R2B2-DEP-3M', 3_000_000), '127.0.0.1');

    // Convert to order with 2M order coupon -> order.total = 8,000,000, order.paid_amount = 3,000,000 (remaining = 5,000,000).
    $ordR2b2 = $orderService->create(
        OrderRequest::fromArray([
            'customer'    => ['phone' => '0911000009', 'name' => 'Khách R2B-2', 'email' => 'r2b2@vielimousine.test'],
            'source'      => 'booking_quote',
            'coupon_code' => 'COUPON2M',
            'items'       => [[
                'room_id'      => $roomId,
                'booking_type' => 'room',
                'checkin'      => '2026-12-10',
                'checkout'     => '2026-12-12',
                'adults'       => 8,
                'user_rooms'   => 4,
            ]],
        ], null, '127.0.0.1', 'Test'),
        ['is_staff' => true, 'manual_discount' => 2_000_000, 'booking_quote_id' => $qR2b2Id]
    );
    $ordR2b2Id   = (int) $ordR2b2['id'];
    $ordR2b2Code = (string) $ordR2b2['code'];

    $showR2b2Capped  = $publicShow($qR2b2Pub);
    $adminR2b2Capped = $quoteService->adminView($quoteRepo->find($qR2b2Id));
    $coR2b2Capped    = $publicCheckout($qR2b2Pub);
    $assert(
        'R2B-2 coupon cap: 10M quote (3M paid) converted with 2M coupon exposes due_amount = 5M and checkout offers 5M (not 7M)',
        (int) $ordR2b2['total'] === 8_000_000
            && (int) $ordR2b2['paid_amount'] === 3_000_000
            && $showR2b2Capped['data']['converted_order_code'] === $ordR2b2Code
            && (int) $showR2b2Capped['data']['due_amount'] === 5_000_000
            && $showR2b2Capped['data']['can_checkout'] === true
            && $showR2b2Capped['data']['next_purpose'] === 'balance'
            && (int) $adminR2b2Capped['due_amount'] === 5_000_000
            && $adminR2b2Capped['can_checkout'] === true
            && $adminR2b2Capped['next_purpose'] === 'balance'
            && $coR2b2Capped['status'] === 200
            && (int) ($coR2b2Capped['data']['amount'] ?? 0) === 5_000_000
            && ($coR2b2Capped['data']['purpose'] ?? '') === 'balance'
    );

    // Pay remaining 5M directly on the order -> order settled (8M/8M) -> quote view disables checkout and checkout endpoint returns 409.
    Container::get(\Vie\Service\Payment\PaymentService::class)->manualEntry(\Vie\DTO\PaymentRequest::fromArray([
        'type'       => 'payment',
        'amount'     => 5_000_000,
        'method'     => 'bank_transfer',
        'created_by' => 1,
    ], $ordR2b2Id));

    $showR2b2Settled  = $publicShow($qR2b2Pub);
    $adminR2b2Settled = $quoteService->adminView($quoteRepo->find($qR2b2Id));
    QuoteOrderSyncTestEnv::$transients = [];
    $reqSettledCo = new WP_REST_Request('POST', '/public/booking-quotes/' . $qR2b2Pub . '/checkout');
    $reqSettledCo->set_param('public_id', $qR2b2Pub);
    $reqSettledCo->set_json_params([]);
    $respSettledCo = PublicBookingQuoteController::checkout($reqSettledCo);
    $settledBody   = $respSettledCo->get_data();
    $assert(
        'R2B-2 order settled: after paying 5M on the order, views set can_checkout = false, due_amount = 0, next_purpose = null, and checkout returns 409',
        $showR2b2Settled['data']['converted_order_code'] === $ordR2b2Code
            && (int) $showR2b2Settled['data']['due_amount'] === 0
            && $showR2b2Settled['data']['can_checkout'] === false
            && $showR2b2Settled['data']['next_purpose'] === null
            && (int) $adminR2b2Settled['due_amount'] === 0
            && $adminR2b2Settled['can_checkout'] === false
            && $adminR2b2Settled['next_purpose'] === null
            && $respSettledCo->get_status() === 409
            && ($settledBody['errors'][0]['code'] ?? '') === 'converted_order_settled'
    );

    // =========================================================================
    // 9b. R2B-2 webhook: paying the capped intent (5M, not 7M) on a converted quote is auto-accepted
    //     (reviewReason uses the same capped due as checkout) and credits the order exactly once.
    // =========================================================================
    $draftR2b2W = $quoteService->createDraft([
        'customer_name'  => 'Khách R2B-2 Webhook',
        'customer_phone' => '0911000019',
        'customer_email' => 'r2b2w@vielimousine.test',
        'title'          => 'Đoàn Imperial 10M (webhook)',
        'items'          => [[
            'room_id'      => $roomId,
            'booking_type' => 'room',
            'checkin'      => '2026-12-10',
            'checkout'     => '2026-12-12',
            'adults'       => 8,
            'user_rooms'   => 4,
        ]],
        'discount'       => 2_000_000,
        'deposit_type'   => 'fixed',
        'deposit_value'  => 3_000_000,
        'valid_until'    => '2099-12-31 23:59:59',
    ], 1);
    $qR2b2W    = $quoteService->publish((int) $draftR2b2W['id'], 1);
    $qR2b2WId  = (int) $qR2b2W['id'];
    $qR2b2WPub = (string) $qR2b2W['public_id'];
    $quotePaymentSvc->processWebhook(
        $sepayPayload((string) ($publicCheckout($qR2b2WPub)['data']['transfer']['memo'] ?? ''), 'TX-R2B2W-DEP-3M', 3_000_000),
        '127.0.0.1'
    );
    $ordR2b2W = $orderService->create(
        OrderRequest::fromArray([
            'customer'    => ['phone' => '0911000019', 'name' => 'Khách R2B-2 Webhook', 'email' => 'r2b2w@vielimousine.test'],
            'source'      => 'booking_quote',
            'coupon_code' => 'COUPON2M',
            'items'       => [[
                'room_id'      => $roomId,
                'booking_type' => 'room',
                'checkin'      => '2026-12-10',
                'checkout'     => '2026-12-12',
                'adults'       => 8,
                'user_rooms'   => 4,
            ]],
        ], null, '127.0.0.1', 'Test'),
        ['is_staff' => true, 'manual_discount' => 2_000_000, 'booking_quote_id' => $qR2b2WId]
    );
    $ordR2b2WId = (int) $ordR2b2W['id'];

    $coR2b2W  = $publicCheckout($qR2b2WPub);
    $invR2b2W = (string) ($coR2b2W['data']['transfer']['memo'] ?? '');
    QuoteOrderSyncTestEnv::$firedHooks = [];
    $resR2b2W    = $quotePaymentSvc->processWebhook($sepayPayload($invR2b2W, 'TX-R2B2W-BAL-5M', 5_000_000), '127.0.0.1');
    $r2b2WReview = array_values(array_filter(
        QuoteOrderSyncTestEnv::$firedHooks,
        static fn(array $h): bool => $h['hook'] === HookRegistry::PAYMENT_NEEDS_REVIEW
    ));
    $replayR2b2W  = $quotePaymentSvc->processWebhook($sepayPayload($invR2b2W, 'TX-R2B2W-BAL-5M', 5_000_000), '127.0.0.1');
    $quoteR2b2W   = $quoteRepo->find($qR2b2WId);
    $orderR2b2W   = $orderService->buildDetail($ordR2b2WId);
    $showR2b2W    = $publicShow($qR2b2WPub);
    $r2b2WReceipt = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM wp_vie_booking_quote_payment_receipt WHERE quote_id = %d AND transaction_id = %s",
        $qR2b2WId,
        'TX-R2B2W-BAL-5M'
    ), ARRAY_A);
    $assert(
        'R2B-2 webhook: capped 5M intent paid exactly is accepted (no review), quote paid 8M, order 8M/8M credited once, can_checkout = false',
        (int) ($coR2b2W['data']['amount'] ?? 0) === 5_000_000
            && $resR2b2W === ['accepted' => true, 'reason' => null]
            && ($r2b2WReceipt['outcome'] ?? '') === 'accepted'
            && ($r2b2WReceipt['reason'] ?? null) === null
            && $r2b2WReview === []
            && $replayR2b2W === ['accepted' => true, 'reason' => 'duplicate_ignored']
            && (int) $quoteR2b2W['paid_amount'] === 8_000_000
            && empty($quoteR2b2W['payment_review'])
            && (int) $orderR2b2W['total'] === 8_000_000
            && (int) $orderR2b2W['paid_amount'] === 8_000_000
            && $orderR2b2W['payment_status'] === 'paid'
            && count($orderR2b2W['payments']) === 2
            && (int) $orderR2b2W['payments'][1]['amount'] === 5_000_000
            && $overflowLogCount($ordR2b2WId) === 0
            && $showR2b2W['data']['can_checkout'] === false
            && (int) $showR2b2W['data']['due_amount'] === 0
    );

    // =========================================================================
    // 10. R2B-7: Underpaid deposit accepted via resolveReview -> deposit_paid, 9M due, balance checkout succeeds
    // =========================================================================
    $draftR2b7 = $quoteService->createDraft([
        'customer_name'  => 'Khách R2B-7',
        'customer_phone' => '0911000010',
        'customer_email' => 'r2b7@vielimousine.test',
        'title'          => 'Đoàn Imperial 10M Cọc Thiếu',
        'items'          => [[
            'room_id'      => $roomId,
            'booking_type' => 'room',
            'checkin'      => '2026-12-10',
            'checkout'     => '2026-12-12',
            'adults'       => 8,
            'user_rooms'   => 4,
        ]],
        'discount'       => 2_000_000,
        'deposit_type'   => 'fixed',
        'deposit_value'  => 3_000_000,
        'valid_until'    => '2099-12-31 23:59:59',
    ], 1);
    $qR2b7    = $quoteService->publish((int) $draftR2b7['id'], 1);
    $qR2b7Id  = (int) $qR2b7['id'];
    $qR2b7Pub = (string) $qR2b7['public_id'];

    $depInvR2b7 = (string) ($publicCheckout($qR2b7Pub)['data']['transfer']['memo'] ?? '');
    $quotePaymentSvc->processWebhook($sepayPayload($depInvR2b7, 'TX-R2B7-SHORT-1M', 1_000_000), '127.0.0.1');
    $r2b7ReceiptRow = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM wp_vie_booking_quote_payment_receipt WHERE quote_id = %d AND outcome = %s",
        $qR2b7Id,
        'review'
    ), ARRAY_A);
    $quotePaymentSvc->resolveReview($qR2b7Id, (int) ($r2b7ReceiptRow['id'] ?? 0), 'accept', 1);

    $showR2b7  = $publicShow($qR2b7Pub);
    $adminR2b7 = $quoteService->adminView($quoteRepo->find($qR2b7Id));
    $coR2b7    = $publicCheckout($qR2b7Pub);
    $assert(
        'R2B-7 integration: accepted 1M deposit on 10M/3M quote sets payment_status = deposit_paid, due = 9M, next_purpose = balance, and checkout returns 9M balance',
        $showR2b7['data']['payment_status'] === 'deposit_paid'
            && (int) $showR2b7['data']['due_amount'] === 9_000_000
            && $showR2b7['data']['can_checkout'] === true
            && $showR2b7['data']['next_purpose'] === 'balance'
            && $adminR2b7['payment_status'] === 'deposit_paid'
            && (int) $adminR2b7['due_amount'] === 9_000_000
            && $adminR2b7['next_purpose'] === 'balance'
            && $coR2b7['status'] === 200
            && (int) ($coR2b7['data']['amount'] ?? 0) === 9_000_000
            && ($coR2b7['data']['purpose'] ?? '') === 'balance'
    );

    echo "\n--- Quote payment -> order sync (FIX-NEW9): {$pass} passed, {$fail} failed ---\n";
    exit($fail === 0 ? 0 : 1);
}
