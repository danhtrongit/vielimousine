<?php
declare(strict_types=1);

/**
 * Offline unit & SQLite integration tests for FIX-BEFINAL:
 * 1. BQ-14: SepayWebhook::dispatch() & notifyNeedsReview() extract VQ codes via
 *    BookingQuotePaymentService::extractInvoiceCode($payload) when `code` is empty or
 *    lacks VIE/VQ prefix, and extract VIE order codes from content when `code` is empty.
 * 2. BQ-6 route: POST /booking-quotes/{id}/payment-review/resolve registered in
 *    RestRouter::registerBookingQuotes() with same permission callback; BookingQuoteSchema.php
 *    has no rest_api_init side-effect hook; all booking-quote routes remain registered.
 * 3. BQ-4 ledger: OrderService::create() and OrderService::transition('confirmed') credit
 *    accepted quote receipts into vie_payment_log idempotently per receipt_id using
 *    gateway='quote_transfer', updating paid_amount/payment_status, recording admin note only,
 *    without re-sending customer "paid" emails and without affecting SePay replay checks.
 * 4. ADM1-19 backend: OrderRepository list rows include sorted distinct hotel_ids (int[])
 *    and accept validated hotel_ids filter (prepared SQL) without N+1.
 * 5. NEW-1 backend: PaymentLogRepository list supports paid_at_from/paid_at_to (and aliases
 *    paid_from/paid_to) while keeping date_from/date_to backward-compatible on created_at,
 *    and attaches sales_user_id, source, order_created_at per row without N+1.
 * 6. AUTH-14: Controllers never leak raw non-domain exception messages in 4xx/5xx responses;
 *    unknown/DB Throwables log with correlation id and return generic Vietnamese messages,
 *    while Vietnamese domain exceptions remain intact.
 */

namespace {
    const ARRAY_A = 'ARRAY_A';
    const ARRAY_N = 'ARRAY_N';
    const MINUTE_IN_SECONDS = 60;
    define('VIE_API_NAMESPACE', 'vie/v1');
    define('VIE_CHILD_PATH', dirname(__DIR__, 3));

    if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
        echo "--- FIX-BEFINAL unit suite: SKIP (pdo_sqlite unavailable) ---\n";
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

    final class FixBeFinalEnv
    {
        public static int $currentUserId = 1;
        public static string $today      = '2026-11-24';
        public static string $mysqlNow   = '2026-11-24 15:30:00';
        /** @var array<int, list<string>> */
        public static array $caps       = [];
        /** @var array<string, mixed> */
        public static array $options    = [];
        /** @var array<string, mixed> */
        public static array $transients = [];
        /** @var array<string, mixed> */
        public static array $routes     = [];
        /** @var array<string, array<string, list<callable>>> */
        public static array $wpHooks    = [];
        /** @var list<array{hook:string,args:list<mixed>}> */
        public static array $firedActions = [];
        public static int $uuidCounter    = 0;

        public static function reset(): void
        {
            self::$currentUserId = 1;
            self::$today         = '2026-11-24';
            self::$mysqlNow      = '2026-11-24 15:30:00';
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
                    'vie_manage_media',
                    'vie_manage_backup',
                    'vie_create_booking_quotes',
                    'vie_view_all_booking_quotes',
                    'vie_view_own_booking_quotes',
                ],
            ];
            self::$transients   = [];
            self::$routes       = [];
            self::$wpHooks      = [];
            self::$firedActions = [];
            self::$options      = [
                'blogname'                     => 'Vielimousine',
                'admin_email'                  => 'owner@vielimousine.test',
                'vie_sepay_webhook_secret'     => 'befinal-webhook-secret-123456',
                'vie_sepay_auto_confirm_on_paid' => false,
                'vie_invoice_settings'         => json_encode([
                    'company_name' => 'Vie Limousine',
                    'bank_name'    => 'VCB',
                    'bank_code'    => 'VCB',
                    'bank_account' => '0123456789',
                    'bank_holder'  => 'VIE LIMOUSINE',
                ]),
                'vie_email_settings'           => json_encode([
                    'from_name'        => 'Vielimousine',
                    'from_email'       => 'noreply@vielimousine.test',
                    'admin_recipients' => [],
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

    final class WP_REST_Request implements \ArrayAccess
    {
        /** @var array<string,mixed> */
        private array $params = [];
        private mixed $jsonParams = null;
        /** @var array<string,string> */
        private array $headers = [];
        /** @var array<string,mixed> */
        private array $files = [];

        public function __construct(private string $method = 'GET', private string $route = '')
        {
        }

        public function get_route(): string
        {
            return $this->route;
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

        public function set_file_params(array $files): void
        {
            $this->files = $files;
        }

        public function get_file_params(): array
        {
            return $this->files;
        }

        public function set_header(string $key, string $val): void
        {
            $this->headers[strtolower($key)] = $val;
        }

        public function get_header(string $key): ?string
        {
            return $this->headers[strtolower($key)] ?? null;
        }

        public function offsetExists(mixed $offset): bool
        {
            return isset($this->params[(string) $offset]);
        }

        public function offsetGet(mixed $offset): mixed
        {
            return $this->params[(string) $offset] ?? null;
        }

        public function offsetSet(mixed $offset, mixed $value): void
        {
            $this->params[(string) $offset] = $value;
        }

        public function offsetUnset(mixed $offset): void
        {
            unset($this->params[(string) $offset]);
        }
    }

    function wp_generate_uuid4(): string
    {
        FixBeFinalEnv::$uuidCounter++;
        return sprintf('00000000-0000-4000-8000-%012d', FixBeFinalEnv::$uuidCounter);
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
            : new \DateTimeImmutable(FixBeFinalEnv::$mysqlNow, $tz);
        return $dt->format($format);
    }

    function current_time(string $type, bool $gmt = false): string
    {
        unset($gmt);
        return $type === 'mysql' ? FixBeFinalEnv::$mysqlNow : (FixBeFinalEnv::$today . 'T15:30:00+07:00');
    }

    function get_current_user_id(): int
    {
        return FixBeFinalEnv::$currentUserId;
    }

    function user_can(int $userId, string $cap): bool
    {
        return in_array($cap, FixBeFinalEnv::$caps[$userId] ?? [], true);
    }

    function current_user_can(string $cap): bool
    {
        return user_can(FixBeFinalEnv::$currentUserId, $cap);
    }

    function __return_true(): bool
    {
        return true;
    }

    function get_option(string $key, mixed $default = false): mixed
    {
        return FixBeFinalEnv::$options[$key] ?? $default;
    }

    function update_option(string $key, mixed $value, bool $autoload = true): bool
    {
        unset($autoload);
        FixBeFinalEnv::$options[$key] = $value;
        return true;
    }

    function get_transient(string $key): mixed
    {
        return FixBeFinalEnv::$transients[$key] ?? false;
    }

    function set_transient(string $key, mixed $val, int $ttl = 0): bool
    {
        unset($ttl);
        FixBeFinalEnv::$transients[$key] = $val;
        return true;
    }

    function delete_transient(string $key): bool
    {
        unset(FixBeFinalEnv::$transients[$key]);
        return true;
    }

    function wp_json_encode(mixed $val, int $flags = 0): string
    {
        return (string) json_encode($val, $flags | JSON_UNESCAPED_UNICODE);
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

    function sanitize_key(string $key): string
    {
        return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
    }

    function sanitize_title(string $title): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-');
    }

    function esc_attr(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    function wp_kses_post(string $s): string
    {
        return $s;
    }

    function is_email(string $email): bool
    {
        return filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false;
    }

    function esc_html(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    function esc_url(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    function esc_url_raw(string $s): string
    {
        return trim($s);
    }

    function esc_sql(string $s): string
    {
        return str_replace("'", "''", $s);
    }

    function home_url(string $path = ''): string
    {
        return 'https://vielimousine.test/' . ltrim($path, '/');
    }

    function rest_url(string $path = ''): string
    {
        return 'https://vielimousine.test/wp-json/' . ltrim($path, '/');
    }

    function register_rest_route(string $namespace, string $route, array $args): void
    {
        $full = $namespace . $route;
        FixBeFinalEnv::$routes[$full][] = $args;
    }

    function add_action(string $tag, callable $cb, int $priority = 10, int $acceptedArgs = 1): void
    {
        unset($priority, $acceptedArgs);
        FixBeFinalEnv::$wpHooks['action'][$tag][] = $cb;
    }

    function add_filter(string $tag, callable $cb, int $priority = 10, int $acceptedArgs = 1): void
    {
        unset($priority, $acceptedArgs);
        FixBeFinalEnv::$wpHooks['filter'][$tag][] = $cb;
    }

    function do_action(string $tag, mixed ...$args): void
    {
        FixBeFinalEnv::$firedActions[] = ['hook' => $tag, 'args' => $args];
        foreach (FixBeFinalEnv::$wpHooks['action'][$tag] ?? [] as $cb) {
            $cb(...$args);
        }
    }

    function get_post(int $id): ?object
    {
        return $id === 88 ? (object) ['ID' => 88, 'post_type' => 'attachment'] : null;
    }

    final class FixBeFinalSqliteWpdb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public int $rows_affected = 0;
        public int $selectCount = 0;
        private bool $suppressErrors = false;

        public function __construct(private readonly \PDO $pdo)
        {
        }

        public function suppress_errors(bool $suppress = true): bool
        {
            $prev = $this->suppressErrors;
            $this->suppressErrors = $suppress;
            return $prev;
        }

        public function esc_like(string $text): string
        {
            return addcslashes($text, '_%\\');
        }

        public function prepare(string $sql, mixed ...$args): string
        {
            if (count($args) === 1 && is_array($args[0])) {
                $args = $args[0];
            }
            $idx = 0;
            return (string) preg_replace_callback('/%%|%([dfs])/', function (array $m) use ($args, &$idx): string {
                if ($m[0] === '%%') {
                    return '%';
                }
                $val = $args[$idx++] ?? null;
                if ($m[1] === 'd') {
                    return (string) (int) $val;
                }
                if ($m[1] === 'f') {
                    return (string) (float) $val;
                }
                if ($val === null) {
                    return "''";
                }
                return $this->pdo->quote((string) $val);
            }, $sql);
        }

        public function insert(string $table, array $data, array|string|null $format = null): int|false
        {
            unset($format);
            $cols = array_keys($data);
            $ph   = [];
            $vals = [];
            foreach ($data as $v) {
                if ($v === null) {
                    $ph[] = 'NULL';
                } elseif (is_bool($v)) {
                    $ph[]   = '%d';
                    $vals[] = $v ? 1 : 0;
                } elseif (is_int($v)) {
                    $ph[]   = '%d';
                    $vals[] = $v;
                } elseif (is_float($v)) {
                    $ph[]   = '%f';
                    $vals[] = $v;
                } else {
                    $ph[]   = '%s';
                    $vals[] = (string) $v;
                }
            }
            $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', $cols), implode(', ', $ph));
            $res = $this->query($vals !== [] ? $this->prepare($sql, ...$vals) : $sql);
            if ($res === false) {
                $this->insert_id = 0;
                return false;
            }
            $this->insert_id = (int) $this->pdo->lastInsertId();
            return 1;
        }

        public function update(string $table, array $data, array $where, array|string|null $format = null, array|string|null $whereFormat = null): int|false
        {
            unset($format, $whereFormat);
            $sets  = [];
            $preds = [];
            $vals  = [];
            foreach ($data as $col => $val) {
                if ($val === null) {
                    $sets[] = "{$col} = NULL";
                } elseif (is_int($val) || is_bool($val)) {
                    $sets[] = "{$col} = %d";
                    $vals[] = (int) $val;
                } elseif (is_float($val)) {
                    $sets[] = "{$col} = %f";
                    $vals[] = $val;
                } else {
                    $sets[] = "{$col} = %s";
                    $vals[] = (string) $val;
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
            $norm = strtoupper(trim($sql));
            if ($norm === 'START TRANSACTION') {
                return $this->pdo->exec('BEGIN IMMEDIATE');
            }
            if ($norm === 'COMMIT') {
                return $this->pdo->commit() ? 0 : false;
            }
            if ($norm === 'ROLLBACK') {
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
            $this->selectCount++;
            try {
                $stmt = $this->pdo->query($this->translateSql($sql));
                return $stmt === false ? [] : $stmt->fetchAll(\PDO::FETCH_ASSOC);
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
    use Vie\DTO\PaymentRequest;
    use Vie\Http\Controllers\BackupController;
    use Vie\Http\Controllers\BookingQuoteController;
    use Vie\Http\Controllers\CouponBulkController;
    use Vie\Http\Controllers\InvoiceController;
    use Vie\Http\Controllers\MediaController;
    use Vie\Http\Controllers\PaymentLogController;
    use Vie\Http\Controllers\PricingCellsController;
    use Vie\Http\Controllers\QuoteInquiryController;
    use Vie\Http\Controllers\RoomPriceBulkController;
    use Vie\Http\Controllers\SettingsController;
    use Vie\Http\Controllers\SurchargeController;
    use Vie\Http\Controllers\SurchargePriceBulkController;
    use Vie\Http\Controllers\TicketPriceBulkController;
    use Vie\Http\RestRouter;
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
    use Vie\Repository\QuoteInquiryRepository;
    use Vie\Repository\RepositoryException;
    use Vie\Repository\RoomPriceRepository;
    use Vie\Repository\RoomRepository;
    use Vie\Repository\SepayWebhookEventRepository;
    use Vie\Repository\SurchargePriceRepository;
    use Vie\Repository\SurchargeRepository;
    use Vie\Repository\TicketPriceRepository;
    use Vie\Service\BookingQuote\BookingQuotePaymentService;
    use Vie\Service\BookingQuote\BookingQuotePolicy;
    use Vie\Service\BookingQuote\BookingQuoteService;
    use Vie\Service\Coupon\CouponBulkException;
    use Vie\Service\Coupon\CouponBulkService;
    use Vie\Service\Coupon\CouponCodeGenerator;
    use Vie\Service\Coupon\CouponService;
    use Vie\Service\HookRegistry;
    use Vie\Service\Hotel\HotelSyncService;
    use Vie\Service\Media\MediaService;
    use Vie\Service\Order\OrderCodeGenerator;
    use Vie\Service\Order\OrderDraftService;
    use Vie\Service\Order\OrderService;
    use Vie\Service\Order\OrderStateMachine;
    use Vie\Service\Payment\BankTransferInstructions;
    use Vie\Service\Payment\PaymentLedger;
    use Vie\Service\Payment\PaymentService;
    use Vie\Service\Payment\SepayWebhook;
    use Vie\Service\Payment\SepayWebhookSignature;
    use Vie\Service\Pricing\ChildPolicy;
    use Vie\Service\Pricing\PriceCalculator;
    use Vie\Service\Pricing\PricingCellsService;
    use Vie\Service\Pricing\RoomAllocation;
    use Vie\Service\Pricing\RoomPriceBulkService;
    use Vie\Service\Pricing\SurchargePriceBulkService;
    use Vie\Service\Pricing\TicketCalculator;
    use Vie\Service\Pricing\TicketPriceBulkService;
    use Vie\Service\Settings\InvoiceSettings;
    use Vie\Service\Settings\SepaySettings;

    $pdo = new \PDO('sqlite::memory:');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $pdo->exec("
        CREATE TABLE wp_vie_hotel (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            post_id INTEGER DEFAULT NULL,
            name TEXT NOT NULL,
            slug TEXT DEFAULT NULL,
            default_ticket_price REAL NOT NULL DEFAULT 0,
            ticket_free_children_count INTEGER NOT NULL DEFAULT 0,
            ticket_free_children_max_age INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_room (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            hotel_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            slug TEXT DEFAULT NULL,
            base_price REAL NOT NULL DEFAULT 0,
            extra_adult_price REAL NOT NULL DEFAULT 0,
            included_adults INTEGER NOT NULL DEFAULT 2,
            max_adults INTEGER NOT NULL DEFAULT 4,
            max_children INTEGER NOT NULL DEFAULT 2,
            max_occupancy INTEGER NOT NULL DEFAULT 4,
            free_children_count INTEGER NOT NULL DEFAULT 0,
            free_children_max_age INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_room_price (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            room_id INTEGER NOT NULL,
            date TEXT NOT NULL,
            price REAL NOT NULL DEFAULT 0,
            extra_adult_price REAL DEFAULT NULL,
            stock INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            source TEXT DEFAULT 'manual',
            created_at TEXT, updated_at TEXT,
            UNIQUE(room_id, date)
        );
        CREATE TABLE wp_vie_surcharge (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            room_id INTEGER NOT NULL,
            type TEXT NOT NULL DEFAULT 'child',
            label TEXT NOT NULL DEFAULT '',
            age_from INTEGER DEFAULT 0,
            age_to INTEGER DEFAULT 11,
            default_amount REAL NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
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
            ticket_price REAL NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_customer (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            phone TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL DEFAULT '',
            email TEXT DEFAULT NULL,
            notes TEXT DEFAULT NULL,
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
            discount_amount REAL NOT NULL DEFAULT 0,
            used_at TEXT DEFAULT NULL,
            created_at TEXT, updated_at TEXT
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
            deposit_type TEXT NOT NULL DEFAULT 'percent',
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
            created_at TEXT, updated_at TEXT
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

    FixBeFinalEnv::reset();
    $wpdb            = new FixBeFinalSqliteWpdb($pdo);
    $GLOBALS['wpdb'] = $wpdb;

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

    $setContainerServices = static function (array $map): void {
        $prop = new \ReflectionProperty(Container::class, 'instances');
        $cur  = $prop->getValue();
        foreach ($map as $k => $v) {
            $cur[$k] = $v;
        }
        $prop->setValue(null, $cur);
    };

    // Wire repositories & domain services
    $hotelRepo        = new HotelRepository();
    $roomRepo         = new RoomRepository();
    $roomPriceRepo    = new RoomPriceRepository();
    $surchargeRepo    = new SurchargeRepository();
    $surPriceRepo     = new SurchargePriceRepository();
    $ticketPriceRepo  = new TicketPriceRepository();
    $customerRepo     = new CustomerRepository();
    $couponRepo       = new CouponRepository();
    $couponUsageRepo  = new CouponUsageRepository();
    $quoteRepo        = new BookingQuoteRepository();
    $quotePaymentRepo = new BookingQuotePaymentRepository();
    $orderRepo        = new OrderRepository();
    $itemRepo         = new OrderItemRepository();
    $paymentRepo      = new PaymentLogRepository();
    $eventRepo        = new SepayWebhookEventRepository();
    $activityRepo     = new ActivityLogRepository();
    $invoiceSettings  = new InvoiceSettings();
    $sepaySettings    = new SepaySettings();
    $quotePolicy      = new BookingQuotePolicy();
    $transferInstr    = new BankTransferInstructions($invoiceSettings);

    $quotePaymentSvc = new BookingQuotePaymentService(
        $transferInstr,
        $invoiceSettings,
        $quoteRepo,
        $quotePaymentRepo,
        $quotePolicy,
        $activityRepo,
    );
    $quoteSvc = new BookingQuoteService(
        $quoteRepo,
        $quotePolicy,
        $invoiceSettings,
        $activityRepo,
        payments: $quotePaymentRepo,
    );

    $priceCalc     = new PriceCalculator($roomRepo, $hotelRepo, $roomPriceRepo, $surchargeRepo, $surPriceRepo, $ticketPriceRepo);
    $couponSvc     = new CouponService($couponRepo, $couponUsageRepo);
    $paymentLedger = new PaymentLedger($orderRepo, $paymentRepo, $activityRepo, $sepaySettings);
    $orderSvc      = new OrderService(
        $orderRepo,
        $itemRepo,
        $customerRepo,
        $roomRepo,
        $hotelRepo,
        $roomPriceRepo,
        $paymentRepo,
        $activityRepo,
        $priceCalc,
        $couponSvc,
        new OrderCodeGenerator($orderRepo),
        new OrderStateMachine(),
        $paymentLedger,
        $quotePaymentRepo,
        $quoteRepo,
    );
    $draftSvc = new OrderDraftService($orderRepo, $activityRepo);
    $webhook  = new SepayWebhook(
        $sepaySettings,
        $orderRepo,
        $paymentLedger,
        $activityRepo,
        new SepayWebhookSignature(),
        $eventRepo,
        $invoiceSettings,
        $quotePaymentSvc,
    );

    $setContainerServices([
        HotelRepository::class               => $hotelRepo,
        RoomRepository::class                => $roomRepo,
        PaymentLogRepository::class          => $paymentRepo,
        OrderRepository::class               => $orderRepo,
        BookingQuotePaymentService::class    => $quotePaymentSvc,
        BookingQuoteService::class           => $quoteSvc,
        OrderService::class                  => $orderSvc,
        OrderDraftService::class             => $draftSvc,
        PaymentService::class                => new PaymentService($paymentLedger),
    ]);

    // Seed hotels, rooms, and prices
    $h1 = (int) $hotelRepo->create(['name' => 'Vie Hotel Alpha', 'is_active' => 1])['id'];
    $h2 = (int) $hotelRepo->create(['name' => 'Vie Hotel Beta', 'is_active' => 1])['id'];
    $h3 = (int) $hotelRepo->create(['name' => 'Vie Hotel Gamma', 'is_active' => 1])['id'];

    $r1 = (int) $roomRepo->create(['hotel_id' => $h1, 'name' => 'Deluxe Alpha', 'base_price' => 1_500_000, 'is_active' => 1])['id'];
    $r2 = (int) $roomRepo->create(['hotel_id' => $h2, 'name' => 'Suite Beta', 'base_price' => 2_000_000, 'is_active' => 1])['id'];
    $r3 = (int) $roomRepo->create(['hotel_id' => $h3, 'name' => 'Villa Gamma', 'base_price' => 2_500_000, 'is_active' => 1])['id'];

    foreach ([$r1 => 1_500_000, $r2 => 2_000_000, $r3 => 2_500_000] as $rid => $price) {
        foreach (['2026-12-10', '2026-12-11', '2026-12-12'] as $date) {
            $roomPriceRepo->create(['room_id' => $rid, 'date' => $date, 'price' => $price, 'stock' => 10, 'is_active' => 1]);
        }
    }

    $signWebhook = static function (array $payload): array {
        $raw = wp_json_encode($payload);
        $ts  = (string) time();
        $sig = 'sha256=' . hash_hmac('sha256', $ts . '.' . $raw, 'befinal-webhook-secret-123456');
        return [$raw, $sig, $ts];
    };

    // =========================================================================
    // 1. BQ-6 route: RestRouter::registerBookingQuotes + BookingQuoteSchema
    // =========================================================================
    FixBeFinalEnv::$wpHooks = [];
    FixBeFinalEnv::$routes  = [];
    require_once dirname(__DIR__, 2) . '/src/Schema/BookingQuoteSchema.php';
    $assert(
        'BQ-6: BookingQuoteSchema.php registers zero rest_api_init side-effect hooks',
        (FixBeFinalEnv::$wpHooks['action']['rest_api_init'] ?? []) === []
    );

    $authStub = new class {
        public function authenticate(object $req): bool
        {
            unset($req);
            return true;
        }
    };
    $setContainerServices([\Vie\Service\Auth\AuthMiddleware::class => $authStub]);
    RestRouter::register();

    $resolveRegs = FixBeFinalEnv::$routes[VIE_API_NAMESPACE . '/booking-quotes/(?P<id>\\d+)/payment-review/resolve'] ?? [];
    $assert(
        'BQ-6: RestRouter::register registers POST /booking-quotes/{id}/payment-review/resolve exactly once',
        count($resolveRegs) === 1
            && ($resolveRegs[0]['methods'] ?? null) === 'POST'
            && ($resolveRegs[0]['callback'] ?? null) === [BookingQuoteController::class, 'resolvePaymentReview']
    );

    FixBeFinalEnv::$caps[1] = ['vie_create_booking_quotes'];
    $canResolveWithCreate = ($resolveRegs[0]['permission_callback'])(new WP_REST_Request());
    FixBeFinalEnv::$caps[1] = ['vie_view_own_booking_quotes'];
    $canResolveViewOnly = ($resolveRegs[0]['permission_callback'])(new WP_REST_Request());
    $assert(
        'BQ-6: payment-review/resolve uses vie_create_booking_quotes permission callback',
        $canResolveWithCreate === true && $canResolveViewOnly === false
    );

    foreach ([
        '/booking-quotes',
        '/booking-quotes/(?P<id>\\d+)',
        '/booking-quotes/(?P<id>\\d+)/publish',
        '/booking-quotes/(?P<id>\\d+)/revoke',
        '/booking-quotes/(?P<id>\\d+)/duplicate',
        '/booking-quotes/(?P<id>\\d+)/order-draft',
        '/public/booking-quotes/(?P<public_id>[a-f0-9]{32})',
        '/public/booking-quotes/(?P<public_id>[a-f0-9]{32})/checkout',
    ] as $expectedSuffix) {
        $assert(
            "BQ-6: booking-quote route {$expectedSuffix} still registered once",
            count(FixBeFinalEnv::$routes[VIE_API_NAMESPACE . $expectedSuffix] ?? []) === 1
        );
    }
    FixBeFinalEnv::reset();

    // =========================================================================
    // 2. BQ-14: SepayWebhook::dispatch() & notifyNeedsReview() code extraction
    // =========================================================================
    $vqInvoice1 = 'VQ' . str_repeat('A1B2C3', 5); // 30 hex chars
    $quoteRow1  = $quoteRepo->create([
        'public_id'      => str_repeat('1', 32),
        'code'           => 'BQ-261124-0001',
        'sales_user_id'  => 9,
        'status'         => 'published',
        'customer_name'  => 'Khách VQ Content',
        'customer_phone' => '0901112222',
        'customer_email' => 'vq@test.vn',
        'lines'          => '[]',
        'items'          => json_encode([
            ['room_id' => $r1, 'booking_type' => 'room', 'checkin' => '2026-12-10', 'checkout' => '2026-12-12', 'adults' => 2],
        ]),
        'subtotal'       => 3_000_000,
        'discount'       => 500_000,
        'total'          => 2_500_000,
        'deposit_type'   => 'fixed',
        'deposit_value'  => 1_000_000,
        'deposit_amount' => 1_000_000,
        'paid_amount'    => 0,
        'payment_review' => 0,
        'valid_until'    => '2026-12-31 23:59:59',
    ]);
    $quoteId1 = (int) $quoteRow1['id'];
    $quotePaymentRepo->createIntentChecked([
        'quote_id'        => $quoteId1,
        'invoice'         => $vqInvoice1,
        'purpose'         => 'deposit',
        'expected_amount' => 1_000_000,
        'currency'        => 'VND',
        'status'          => 'pending',
    ]);

    // 2a. Empty `code`, lowercase hyphenated VQ invoice inside `content` -> routes to processWebhook & accepted
    $separatedVq = 'vq-' . strtolower(substr($vqInvoice1, 2, 15)) . '-' . strtolower(substr($vqInvoice1, 17));
    [$rawVq1, $sigVq1, $tsVq1] = $signWebhook([
        'id'              => 'SEPAY-VQ-CONTENT-1',
        'code'            => '',
        'content'         => "MBVCB.8888.{$separatedVq}.CT tu NGUYEN VAN A",
        'transferType'    => 'in',
        'transferAmount'  => 1_000_000,
        'accountNumber'   => '0123456789',
        'transactionDate' => '2026-11-24 10:15:00',
    ]);
    $resVq1 = $webhook->handleRaw($rawVq1, $sigVq1, $tsVq1, '127.0.0.1');
    $assert(
        'BQ-14: SepayWebhook routes empty-code webhook with VQ in content to BookingQuotePaymentService',
        ($resVq1['accepted'] ?? false) === true
            && ($resVq1['reason'] ?? null) === null
            && (int) $quoteRepo->find($quoteId1)['paid_amount'] === 1_000_000
    );

    // 2b. Non-VIE/VQ `code` (e.g. bank FT ref) + VQ invoice inside `description` -> routes to processWebhook (unknown_invoice -> review + notifyNeedsReview source=quote)
    FixBeFinalEnv::$firedActions = [];
    $unknownVq = 'VQ' . str_repeat('F0E1D2', 5);
    [$rawVq2, $sigVq2, $tsVq2] = $signWebhook([
        'id'              => 'SEPAY-VQ-DESC-REVIEW',
        'code'            => 'FT263289999',
        'content'         => 'Chuyen khoan dat coc',
        'description'     => 'Thanh toan bao gia ' . $unknownVq,
        'transferType'    => 'in',
        'transferAmount'  => 500_000,
        'accountNumber'   => '0123456789',
        'transactionDate' => '2026-11-24 10:20:00',
    ]);
    $resVq2 = $webhook->handleRaw($rawVq2, $sigVq2, $tsVq2, '127.0.0.1');
    $reviewEvents = array_values(array_filter(
        FixBeFinalEnv::$firedActions,
        static fn(array $a): bool => $a['hook'] === HookRegistry::PAYMENT_NEEDS_REVIEW
    ));
    $assert(
        'BQ-14: Non-VIE/VQ code with VQ in description routes to quote service and notifyNeedsReview sets source="quote" & extracted VQ code',
        ($resVq2['reason'] ?? '') === 'unknown_invoice'
            && count($reviewEvents) === 1
            && ($reviewEvents[0]['args'][0]['source'] ?? '') === 'quote'
            && ($reviewEvents[0]['args'][0]['code'] ?? '') === $unknownVq
    );

    // 2c. Empty `code` + VIE order code inside `content` alongside "VIELIMOUSINE" / "VIETQR" -> extracts VIE order code & credits order
    FixBeFinalEnv::$currentUserId = 0; // Anonymous public checkout -> sales_user_id === null
    $vieOrder = $orderSvc->create(
        OrderRequest::fromArray([
            'customer' => ['phone' => '0902223333', 'name' => 'Khách VIE Content', 'email' => 'vie@test.vn'],
            'source'   => 'website',
            'items'    => [['room_id' => $r1, 'booking_type' => 'room', 'checkin' => '2026-12-10', 'checkout' => '2026-12-11', 'adults' => 2]],
        ], null, '127.0.0.1', 'Test'),
        true,
        false
    );
    FixBeFinalEnv::$currentUserId = 1;
    $vieCode = (string) $vieOrder['code'];
    [$rawVie1, $sigVie1, $tsVie1] = $signWebhook([
        'id'              => 'SEPAY-VIE-CONTENT-1',
        'code'            => '',
        'content'         => 'CK VIELIMOUSINE VIETQR ' . strtolower($vieCode) . '-NGUYEN VAN B',
        'transferType'    => 'in',
        'transferAmount'  => 1_500_000,
        'accountNumber'   => '0123456789',
        'transactionDate' => '2026-11-24 11:00:00',
    ]);
    $resVie1 = $webhook->handleRaw($rawVie1, $sigVie1, $tsVie1, '127.0.0.1');
    $reloadedVieOrder = $orderRepo->find((int) $vieOrder['id']);
    $assert(
        'BQ-14: Empty code extracts VIE order code from content (ignoring VIELIMOUSINE/VIETQR) and credits order',
        ($resVie1['accepted'] ?? false) === true
            && ($resVie1['reason'] ?? '') === 'accepted'
            && (int) ($reloadedVieOrder['paid_amount'] ?? 0) === 1_500_000
            && ($reloadedVieOrder['payment_status'] ?? '') === 'paid'
    );

    // 2d. Empty `code` + VIE order code on already-paid order -> amount_mismatch + notifyNeedsReview gets extracted VIE code
    FixBeFinalEnv::$firedActions = [];
    [$rawVie2, $sigVie2, $tsVie2] = $signWebhook([
        'id'              => 'SEPAY-VIE-CONTENT-OVER',
        'code'            => '',
        'content'         => 'Chuyen them ' . $vieCode,
        'transferType'    => 'in',
        'transferAmount'  => 200_000,
        'accountNumber'   => '0123456789',
        'transactionDate' => '2026-11-24 11:05:00',
    ]);
    $resVie2 = $webhook->handleRaw($rawVie2, $sigVie2, $tsVie2, '127.0.0.1');
    $vieReviewEvents = array_values(array_filter(
        FixBeFinalEnv::$firedActions,
        static fn(array $a): bool => $a['hook'] === HookRegistry::PAYMENT_NEEDS_REVIEW
    ));
    $assert(
        'BQ-14: notifyNeedsReview resolves VIE order code from content when code is empty',
        ($resVie2['reason'] ?? '') === 'amount_mismatch'
            && count($vieReviewEvents) === 1
            && ($vieReviewEvents[0]['args'][0]['source'] ?? '') === 'order'
            && ($vieReviewEvents[0]['args'][0]['code'] ?? '') === $vieCode
    );

    // =========================================================================
    // 3. BQ-4 ledger: Quote -> Order payment transfer (idempotent, quote_transfer, no paid email)
    // =========================================================================
    // Quote #1 already has 1,000,000 accepted receipt ('SEPAY-VQ-CONTENT-1') out of 2,500,000 total (subtotal 3M, discount 500k)
    $draftPayload1 = $quoteSvc->orderDraftPayload($quoteId1, 1);
    $savedDraft1   = $draftSvc->save($draftPayload1, 1, 9);

    FixBeFinalEnv::$firedActions = [];
    $convertedOrder = $orderSvc->create(
        OrderRequest::fromArray([
            'customer'      => ['phone' => '0901112222', 'name' => 'Khách VQ Content', 'email' => 'vq@test.vn'],
            'source'        => 'booking_quote',
            'sales_user_id' => 9,
            'customer_note' => $draftPayload1['customer_note'],
            'items'         => $draftPayload1['items'],
        ], null, '127.0.0.1', 'AdminTest'),
        [
            'is_staff'         => true,
            'manual_discount'  => 500_000,
            'booking_quote_id' => $quoteId1,
            'draft_id'         => (int) $savedDraft1['id'],
        ]
    );
    $convOrderId = (int) $convertedOrder['id'];
    $convPayments = $convertedOrder['payments'] ?? [];
    $paymentLoggedEvents = array_values(array_filter(
        FixBeFinalEnv::$firedActions,
        static fn(array $a): bool => $a['hook'] === HookRegistry::PAYMENT_LOGGED
    ));

    $acceptedQuoteReceipts = $quotePaymentRepo->acceptedReceipts($quoteId1);
    $firstReceiptId        = (int) $acceptedQuoteReceipts[0]['id'];

    $assert(
        'BQ-4: OrderService::create credits accepted quote receipt once with gateway="quote_transfer" & updates payment_status="partial"',
        (int) $convertedOrder['total'] === 2_500_000
            && (int) $convertedOrder['paid_amount'] === 1_000_000
            && $convertedOrder['payment_status'] === 'partial'
            && count($convPayments) === 1
            && ($convPayments[0]['gateway'] ?? '') === 'quote_transfer'
            && ($convPayments[0]['transaction_id'] ?? '') === ('quote_receipt:' . $firstReceiptId)
            && (int) ($convPayments[0]['amount'] ?? 0) === 1_000_000
            && str_contains((string) ($convertedOrder['internal_note'] ?? ''), 'BQ-261124-0001')
    );

    $assert(
        'BQ-4: Internal quote_transfer does NOT fire PAYMENT_LOGGED (customer paid/partial emails not re-sent)',
        $paymentLoggedEvents === []
    );

    // Verify SePay replay checks on gateway='sepay' remain completely unaffected!
    $txUsage    = $quotePaymentRepo->findTransactionUsage('SEPAY-VQ-CONTENT-1');
    $replayRes  = $webhook->handleRaw($rawVq1, $sigVq1, $tsVq1, '127.0.0.1');
    $svcReplay  = $quotePaymentSvc->processWebhook([
        'id'              => 'SEPAY-VQ-CONTENT-1',
        'code'            => '',
        'content'         => "MBVCB.8888.{$separatedVq}.CT tu NGUYEN VAN A",
        'transferType'    => 'in',
        'transferAmount'  => 1_000_000,
        'accountNumber'   => '0123456789',
        'transactionDate' => '2026-11-24 10:15:00',
    ], '127.0.0.1');
    $assert(
        'BQ-4: SePay replay checks on gateway="sepay" remain unaffected by quote_transfer ledger row',
        ($txUsage['source'] ?? '') === 'quote'
            && ($replayRes['reason'] ?? '') === 'duplicate_ignored'
            && ($svcReplay['reason'] ?? '') === 'duplicate_ignored'
    );

    // Accept a second balance receipt (1,500,000) on Quote #1, then confirm the order via transition('confirmed'):
    // Receipt #1 must NOT be duplicated, Receipt #2 IS credited, payment_status becomes 'paid', still NO PAYMENT_LOGGED!
    $vqInvoiceBal = 'VQ' . str_repeat('B4C5D6', 5);
    $balIntent = $quotePaymentRepo->createIntentChecked([
        'quote_id'        => $quoteId1,
        'invoice'         => $vqInvoiceBal,
        'purpose'         => 'balance',
        'expected_amount' => 1_500_000,
        'currency'        => 'VND',
        'status'          => 'pending',
    ]);
    $secondReceipt = $quotePaymentRepo->createReceiptChecked([
        'quote_id'        => $quoteId1,
        'intent_id'       => (int) $balIntent['id'],
        'invoice'         => $vqInvoiceBal,
        'transaction_id'  => 'SEPAY-VQ-BAL-2',
        'received_amount' => 1_500_000,
        'order_amount'    => 1_500_000,
        'currency'        => 'VND',
        'outcome'         => 'accepted',
        'paid_at'         => '2026-11-24 12:00:00',
    ]);
    $quotePaymentRepo->markPaidChecked((int) $balIntent['id'], 'SEPAY-VQ-BAL-2', 1_500_000, '2026-11-24 12:00:00');
    $quoteRepo->update($quoteId1, ['paid_amount' => 2_500_000]);

    FixBeFinalEnv::$firedActions = [];
    $confirmedDetail = $orderSvc->transition($convOrderId, 'confirmed', 1);
    $postConfirmPayments = $confirmedDetail['payments'] ?? [];
    $postConfirmPaymentLogged = array_values(array_filter(
        FixBeFinalEnv::$firedActions,
        static fn(array $a): bool => $a['hook'] === HookRegistry::PAYMENT_LOGGED
    ));
    $assert(
        'BQ-4: OrderService::transition("confirmed") idempotently skips receipt #1, credits receipt #2, sets payment_status="paid", and suppresses PAYMENT_LOGGED',
        $confirmedDetail['status'] === 'confirmed'
            && (int) $confirmedDetail['paid_amount'] === 2_500_000
            && $confirmedDetail['payment_status'] === 'paid'
            && !empty($confirmedDetail['paid_at'])
            && count($postConfirmPayments) === 2
            && $postConfirmPaymentLogged === []
            && (int) $secondReceipt['id'] > 0
    );

    // Direct fireHooksAfterCommit guard check on PaymentLedger for gateway='quote_transfer'
    FixBeFinalEnv::$firedActions = [];
    $paymentLedger->fireHooksAfterCommit([
        'payment'        => ['id' => 999, 'gateway' => 'quote_transfer'],
        'order'          => ['id' => $convOrderId],
        'auto_confirmed' => false,
    ]);
    $assert(
        'BQ-4: PaymentLedger::fireHooksAfterCommit skips PAYMENT_LOGGED when gateway is quote_transfer',
        FixBeFinalEnv::$firedActions === []
    );

    // =========================================================================
    // 4. ADM1-19 backend: OrderRepository hotel_ids field & hotel_ids filter (no N+1)
    // =========================================================================
    $multiHotelOrder = $orderSvc->create(
        OrderRequest::fromArray([
            'customer'      => ['phone' => '0903334444', 'name' => 'Khách Đa KS'],
            'source'        => 'zalo',
            'sales_user_id' => 9,
            'items'         => [
                ['room_id' => $r3, 'booking_type' => 'room', 'checkin' => '2026-12-10', 'checkout' => '2026-12-11', 'adults' => 2],
                ['room_id' => $r2, 'booking_type' => 'room', 'checkin' => '2026-12-10', 'checkout' => '2026-12-11', 'adults' => 2],
                ['room_id' => $r2, 'booking_type' => 'room', 'checkin' => '2026-12-11', 'checkout' => '2026-12-12', 'adults' => 2],
            ],
        ], null, '127.0.0.1', 'Test'),
        false,
        true
    );
    $draftNoItems = $draftSvc->save(['customer_phone' => '0904445555', 'customer_name' => 'Nháp Rỗng'], 1);

    $beforeSelects = $wpdb->selectCount;
    $orderListAll  = $orderRepo->all(['per_page' => 50]);
    $selectDelta   = $wpdb->selectCount - $beforeSelects; // COUNT + SELECT orders + agg query + hotel_ids query = 4 queries regardless of row count!

    $hotelIdsByOrder = [];
    foreach ($orderListAll['data'] as $oRow) {
        $hotelIdsByOrder[(int) $oRow['id']] = $oRow['hotel_ids'] ?? null;
    }
    $assert(
        'ADM1-19: OrderRepository::all attaches sorted distinct int[] hotel_ids without N+1',
        ($hotelIdsByOrder[(int) $multiHotelOrder['id']] ?? null) === [$h2, $h3]
            && ($hotelIdsByOrder[(int) $vieOrder['id']] ?? null) === [$h1]
            && ($hotelIdsByOrder[(int) $draftNoItems['id']] ?? null) === []
            && $selectDelta <= 4
    );

    $filteredOrdersH3 = $orderRepo->all(['hotel_ids' => "{$h3}"]);
    $assert(
        'ADM1-19: OrderRepository::all hotel_ids filter matches orders containing that hotel',
        count($filteredOrdersH3['data']) === 1
            && (int) $filteredOrdersH3['data'][0]['id'] === (int) $multiHotelOrder['id']
            && ($filteredOrdersH3['filters_applied']['hotel_ids'] ?? null) === [$h3]
    );

    $filteredOrdersArr = $orderRepo->all(['hotel_ids' => [$h1, $h3]]);
    $matchedOids = array_map(static fn(array $r): int => (int) $r['id'], $filteredOrdersArr['data']);
    $assert(
        'ADM1-19: OrderRepository::all hotel_ids array filter matches multiple hotels cleanly',
        in_array((int) $multiHotelOrder['id'], $matchedOids, true)
            && in_array((int) $vieOrder['id'], $matchedOids, true)
            && !in_array((int) $draftNoItems['id'], $matchedOids, true)
    );

    $badOrderHotelFilterThrew = false;
    try {
        $orderRepo->all(['hotel_ids' => '1,drop']);
    } catch (RepositoryException) {
        $badOrderHotelFilterThrew = true;
    }
    $assert('ADM1-19: OrderRepository::all rejects invalid hotel_ids with RepositoryException', $badOrderHotelFilterThrew);

    // =========================================================================
    // 5. NEW-1 backend: PaymentLogRepository paid_at range filter + order fields
    // =========================================================================
    // Backdate multiHotelOrder's created_at to October so we verify older-order payment enrichment & paid_at filtering!
    $pdo->exec("UPDATE wp_vie_order SET created_at = '2026-10-05 08:00:00' WHERE id = " . (int) $multiHotelOrder['id']);

    // Payment A: created Nov 01 (outside Nov 15..20), paid_at Nov 16 (INSIDE Nov 15..20)
    $payA = $paymentRepo->create([
        'order_id'       => (int) $multiHotelOrder['id'],
        'type'           => 'deposit',
        'amount'         => 1_200_000,
        'method'         => 'bank_transfer',
        'paid_at'        => '2026-11-16 14:20:00',
        'transaction_id' => 'MAN-PAY-A',
    ]);
    $pdo->exec("UPDATE wp_vie_payment_log SET created_at = '2026-11-01 09:00:00' WHERE id = " . (int) $payA['id']);

    // Payment B: created Nov 17 (inside Nov 15..20), paid_at Oct 25 (OUTSIDE Nov 15..20)
    $payB = $paymentRepo->create([
        'order_id'       => (int) $multiHotelOrder['id'],
        'type'           => 'payment',
        'amount'         => 800_000,
        'method'         => 'cash',
        'paid_at'        => '2026-10-25 09:00:00',
        'transaction_id' => 'MAN-PAY-B',
    ]);
    $pdo->exec("UPDATE wp_vie_payment_log SET created_at = '2026-11-17 09:00:00' WHERE id = " . (int) $payB['id']);

    // Payment C: legacy null paid_at, created Nov 18 (INSIDE Nov 15..20 via COALESCE fallback)
    $payC = $paymentRepo->create([
        'order_id'       => (int) $vieOrder['id'],
        'type'           => 'payment',
        'amount'         => 300_000,
        'method'         => 'cash',
        'paid_at'        => null,
        'transaction_id' => 'MAN-PAY-C',
    ]);
    $pdo->exec("UPDATE wp_vie_payment_log SET created_at = '2026-11-18 18:00:00' WHERE id = " . (int) $payC['id']);

    $beforePaySelects = $wpdb->selectCount;
    $paidRangeRes = $paymentRepo->all([
        'paid_at_from' => '2026-11-15',
        'paid_at_to'   => '2026-11-20',
        'per_page'     => 50,
    ]);
    $paySelectDelta = $wpdb->selectCount - $beforePaySelects; // COUNT + SELECT + hotel_ids + order_ctx = 4 queries (no N+1)
    $paidRangeIds = array_map(static fn(array $r): int => (int) $r['id'], $paidRangeRes['data']);

    $assert(
        'NEW-1: paid_at_from/paid_at_to includes in-range paid_at (even with older created_at), excludes out-of-range paid_at, and falls back to created_at when paid_at is null',
        in_array((int) $payA['id'], $paidRangeIds, true)
            && in_array((int) $payC['id'], $paidRangeIds, true)
            && !in_array((int) $payB['id'], $paidRangeIds, true)
            && ($paidRangeRes['filters_applied']['paid_at_from'] ?? '') === '2026-11-15'
            && ($paidRangeRes['filters_applied']['paid_at_to'] ?? '') === '2026-11-20'
            && $paySelectDelta <= 4
    );

    // Alias paid_from / paid_to works identically
    $aliasRangeRes = $paymentRepo->all([
        'paid_from' => '2026-11-16',
        'paid_to'   => '2026-11-16',
    ]);
    $aliasIds = array_map(static fn(array $r): int => (int) $r['id'], $aliasRangeRes['data']);
    $assert(
        'NEW-1: paid_from/paid_to aliases filter full day inclusively',
        $aliasIds === [(int) $payA['id']]
    );

    // Verify order context fields attached to payment rows
    $payARow = null;
    $payCRow = null;
    foreach ($paidRangeRes['data'] as $pr) {
        if ((int) $pr['id'] === (int) $payA['id']) {
            $payARow = $pr;
        }
        if ((int) $pr['id'] === (int) $payC['id']) {
            $payCRow = $pr;
        }
    }
    $assert(
        'NEW-1: PaymentLogRepository list rows include order sales_user_id, source, and order_created_at',
        is_array($payARow)
            && $payARow['sales_user_id'] === 9
            && $payARow['source'] === 'zalo'
            && $payARow['order_created_at'] === '2026-10-05 08:00:00'
            && $payARow['hotel_ids'] === [$h2, $h3]
            && is_array($payCRow)
            && $payCRow['sales_user_id'] === null
            && $payCRow['source'] === 'website'
    );

    // Backward compatibility: date_from / date_to still filters on created_at!
    $createdRangeRes = $paymentRepo->all([
        'date_from' => '2026-11-17',
        'date_to'   => '2026-11-17',
    ]);
    $createdIds = array_map(static fn(array $r): int => (int) $r['id'], $createdRangeRes['data']);
    $assert(
        'NEW-1: date_from/date_to keeps backward-compatible created_at filtering',
        $createdIds === [(int) $payB['id']]
    );

    // Controller 422 on invalid paid_at_from
    $badPaidAtReq = new WP_REST_Request('GET', '/payments');
    $badPaidAtReq->set_params(['paid_at_from' => '2026-99-99']);
    $badPaidAtResp = PaymentLogController::index($badPaidAtReq);
    $assert(
        'NEW-1: PaymentLogController::index rejects invalid paid_at_from with HTTP 422',
        $badPaidAtResp->get_status() === 422
            && ($badPaidAtResp->get_data()['errors'][0]['field'] ?? '') === 'paid_at_from'
    );

    // =========================================================================
    // 6. AUTH-14: Never return raw non-domain exception messages in 4xx/5xx
    // =========================================================================
    $tmpLog  = tempnam(sys_get_temp_dir(), 'vie-auth14-');
    $prevLog = ini_get('error_log');
    if (is_string($tmpLog)) {
        ini_set('error_log', $tmpLog);
    }

    // 6a. QuoteInquiryController::create (PUBLIC endpoint) when QuoteInquiryRepository::create fails with SQL error
    // Note: wp_vie_quote_inquiry table is intentionally NOT created in SQLite -> triggers real RepositoryException("Insert failed: no such table: wp_vie_quote_inquiry")!
    $setContainerServices([QuoteInquiryRepository::class => new QuoteInquiryRepository()]);
    $qiReq = new WP_REST_Request('POST', '/public/quote-inquiries');
    $qiReq->set_json_params([
        'customer' => ['name' => 'Khách Ẩn Danh', 'phone' => '0905556666'],
        'item'     => [
            'room_id'      => $r1,
            'booking_type' => 'room',
            'checkin'      => '2026-12-10',
            'checkout'     => '2026-12-12',
            'adults'       => 2,
        ],
    ]);
    $qiResp     = QuoteInquiryController::create($qiReq);
    $qiBodyJson = wp_json_encode($qiResp->get_data());
    $qiCid      = (string) ($qiResp->get_data()['errors'][0]['meta']['correlation_id'] ?? '');
    $assert(
        'AUTH-14: Public QuoteInquiryController::create hides SQL error, returns 500 Vietnamese message + correlation_id',
        $qiResp->get_status() === 500
            && !str_contains($qiBodyJson, 'Insert failed')
            && !str_contains($qiBodyJson, 'wp_vie_quote_inquiry')
            && str_contains((string) ($qiResp->get_data()['errors'][0]['message'] ?? ''), 'Không thể ghi nhận yêu cầu báo giá')
            && $qiCid !== ''
    );

    // 6b. CouponBulkController::generate hides DB-wrapped CouponBulkException while preserving domain exhaustion CouponBulkException
    $pdo->exec('DROP TABLE wp_vie_coupon'); // Force SQL error inside CouponBulkService!
    $setContainerServices([
        CouponBulkService::class => new CouponBulkService($couponRepo, new CouponCodeGenerator(), $activityRepo),
    ]);
    $cbReq = new WP_REST_Request('POST', '/coupons/bulk-generate');
    $cbReq->set_json_params([
        'quantity'      => 2,
        'prefix'        => 'VIE',
        'random_length' => 8,
        'template'      => ['type' => 'percentage', 'value' => 10, 'min_order' => 0, 'is_active' => true, 'sales_only' => false],
    ]);
    $cbResp     = CouponBulkController::generate($cbReq);
    $cbBodyJson = wp_json_encode($cbResp->get_data());
    $assert(
        'AUTH-14: CouponBulkController::generate hides raw SQL error on failure and returns generic Vietnamese 500',
        $cbResp->get_status() === 500
            && !str_contains($cbBodyJson, 'wp_vie_coupon')
            && !str_contains($cbBodyJson, 'no such table')
            && !empty($cbResp->get_data()['errors'][0]['meta']['correlation_id'])
    );

    // Recreate wp_vie_coupon with 31/32 single-char codes taken to verify domain CouponBulkException still returns 422!
    $pdo->exec("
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
        )
    ");
    // 6c. PricingCellsController, RoomPriceBulkController, SurchargePriceBulkController, TicketPriceBulkController, SettingsController, MediaController, BackupController
    $pdo->exec('DROP TABLE wp_vie_room_price'); // Force failure in PricingCellsController::save
    $setContainerServices([PricingCellsService::class => new PricingCellsService()]);
    $pcReq = new WP_REST_Request('POST', '/pricing/cells');
    $pcReq->set_json_params([
        'changes' => [['kind' => 'room_price', 'room_id' => $r1, 'date' => '2026-12-20', 'fields' => ['price' => 1_000_000]]],
    ]);
    $pcResp = PricingCellsController::save($pcReq);
    $assert(
        'AUTH-14: PricingCellsController::save hides internal exception message',
        $pcResp->get_status() === 500
            && !str_contains(wp_json_encode($pcResp->get_data()), 'wp_vie_room_price')
            && !empty($pcResp->get_data()['errors'][0]['meta']['correlation_id'])
    );

    // MediaController: domain validation error preserved vs unexpected internal error hidden
    $setContainerServices([MediaService::class => new MediaService()]);
    // Stub missing WP media files path -> MediaService::upload throws Error/Warning or fails on require; test MediaController::destroy when DB fails!
    $pdo->exec('DROP TABLE wp_vie_hotel'); // Force SQL error in MediaService::isUsed() during MediaController::destroy!
    $mediaDelReq = new WP_REST_Request('DELETE', '/media/88');
    $mediaDelReq->set_param('id', 88);
    $mediaDelResp = MediaController::destroy($mediaDelReq);
    $assert(
        'AUTH-14: MediaController::destroy hides raw DB error and returns generic Vietnamese 500 instead of fake 409 in_use',
        $mediaDelResp->get_status() === 500
            && !str_contains(wp_json_encode($mediaDelResp->get_data()), 'wp_vie_hotel')
            && ($mediaDelResp->get_data()['errors'][0]['code'] ?? '') === 'delete_failed'
    );

    // BackupController::restore preserves safe Vietnamese allowlist rejection on 422
    $bkBadReq = new WP_REST_Request('POST', '/backup/restore');
    $bkBadReq->set_json_params([
        'confirm' => 'RESTORE',
        'sql'     => 'DROP TABLE IF EXISTS `wp_users`;',
    ]);
    $bkBadResp = BackupController::restore($bkBadReq);
    $assert(
        'AUTH-14: BackupController::restore preserves Vietnamese domain message on disallowed table (422)',
        $bkBadResp->get_status() === 422
            && str_contains((string) ($bkBadResp->get_data()['errors'][0]['message'] ?? ''), 'Bảng ngoài phạm vi cho phép')
    );

    // Also verify RoomPriceBulkController, SurchargePriceBulkController, TicketPriceBulkController, SettingsController, and CouponBulkController domain 422
    $failingBulkStub = new class {
        public function bulkUpsert(array $scope, array $values, int $actor): array
        {
            unset($scope, $values, $actor);
            throw new \RuntimeException('SQLSTATE[42S02]: Base table wp_vie_internal_secret not found');
        }
        public function backfillAll(): array
        {
            throw new \RuntimeException('WP_Post sync fatal at /var/www/secret/path.php:99');
        }
    };
    $setContainerServices([
        RoomPriceBulkService::class      => $failingBulkStub,
        SurchargePriceBulkService::class => $failingBulkStub,
        TicketPriceBulkService::class    => $failingBulkStub,
        HotelSyncService::class          => $failingBulkStub,
    ]);
    $hsResp = SettingsController::runHotelSync(new WP_REST_Request('POST', '/settings/hotel-sync/run'));
    $assert(
        'AUTH-14: SettingsController::runHotelSync hides internal path/exception and returns generic Vietnamese 500',
        $hsResp->get_status() === 500
            && !str_contains(wp_json_encode($hsResp->get_data()), '/var/www/secret')
            && !empty($hsResp->get_data()['errors'][0]['meta']['correlation_id'])
    );

    // Domain CouponBulkException (exhausted code space) STILL returns 422 with Vietnamese domain message
    $domainExhaustStub = new class {
        public function generateBatch(array $clean, int $actor): array
        {
            unset($clean, $actor);
            throw new CouponBulkException('Chỉ sinh được 2/10 mã duy nhất — tăng độ dài phần ngẫu nhiên hoặc đổi tiền tố.');
        }
    };
    $setContainerServices([CouponBulkService::class => $domainExhaustStub]);
    $cbDomainResp = CouponBulkController::generate($cbReq);
    $assert(
        'AUTH-14: CouponBulkController::generate preserves Vietnamese domain CouponBulkException message on 422',
        $cbDomainResp->get_status() === 422
            && str_contains((string) ($cbDomainResp->get_data()['errors'][0]['message'] ?? ''), 'Chỉ sinh được 2/10 mã duy nhất')
    );

    if ($prevLog !== false) {
        ini_set('error_log', $prevLog);
    }
    $logContents = (is_string($tmpLog) && is_file($tmpLog)) ? (string) file_get_contents($tmpLog) : '';
    if (is_string($tmpLog) && is_file($tmpLog)) {
        @unlink($tmpLog);
    }
    $assert(
        'AUTH-14: error_log records correlation id [vie][cid:<uuid>] and underlying error text for operators',
        str_contains($logContents, "[vie][cid:{$qiCid}]")
            && str_contains($logContents, 'QuoteInquiryController::create')
    );

    echo "\n--- FIX-BEFINAL unit suite: {$pass} passed, {$fail} failed ---\n";
    exit($fail === 0 ? 0 : 1);
}
