<?php
declare(strict_types=1);

/**
 * Unit tests for Order, Cancel/Refund, NoShowSweep, and BQ Handoff Contract:
 * - PRC-5 remaining: PublicOrderController / OrderService::create enforces active room & hotel on public path, allows staff path
 * - PAY-5 & ORD-12: OrderActionController::cancel rejects refund_amount > paid_amount (422 Vietnamese), full refund -> payment_status='refunded' & paid_at=null
 * - NEW-2: NoShowSweep catches per-order failures, logs via error_log, and continues batch
 * - Item 11 (BQ handoff contract): staff-only manual_discount (applied after coupon, total >= 0, consistent with line_discount & totals) + booking_quote_id + 409 duplicate order/draft rejection across all calling conventions + legacy schema fallback
 */

namespace {
    const ARRAY_A = 'ARRAY_A';

    if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
        echo "--- Order BQ & cancel fixes: SKIP (pdo_sqlite unavailable) ---\n";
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

    final class OrderBqCancelTestEnv
    {
        public static string $today = '2026-11-24';
        public static string $mysqlNow = '2026-11-24 15:00:00';
        public static int $currentUserId = 1;
        /** @var array<int, string[]> */
        public static array $caps = [];
        /** @var array<string, mixed> */
        public static array $transients = [];
        /** @var array<string, mixed> */
        public static array $options = [];
    }

    final class WP_REST_Response
    {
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
        private array $params = [];
        private mixed $jsonParams = null;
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
        return 'order-bq-cancel-uuid';
    }

    function wp_date(string $format): string
    {
        if ($format === 'Y-m-d') {
            return OrderBqCancelTestEnv::$today;
        }
        if ($format === 'ymd') {
            return str_replace('-', '', substr(OrderBqCancelTestEnv::$today, 2));
        }
        return OrderBqCancelTestEnv::$today . 'T15:00:00+07:00';
    }

    function current_time(string $type): string
    {
        unset($type);
        return OrderBqCancelTestEnv::$mysqlNow;
    }

    function get_current_user_id(): int
    {
        return OrderBqCancelTestEnv::$currentUserId;
    }

    function get_userdata(int $userId): object|false
    {
        if ($userId <= 0) {
            return false;
        }
        return (object) ['ID' => $userId, 'roles' => ['administrator']];
    }

    function user_can(int $userId, string $cap): bool
    {
        return in_array($cap, OrderBqCancelTestEnv::$caps[$userId] ?? [], true);
    }

    function current_user_can(string $cap): bool
    {
        return user_can(OrderBqCancelTestEnv::$currentUserId, $cap);
    }

    function is_email(string $email): bool
    {
        return filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false;
    }

    function wp_json_encode(mixed $value, int $flags = 0): string|false
    {
        return json_encode($value, $flags | JSON_UNESCAPED_UNICODE);
    }

    function get_option(string $key, mixed $default = false): mixed
    {
        return array_key_exists($key, OrderBqCancelTestEnv::$options)
            ? OrderBqCancelTestEnv::$options[$key]
            : $default;
    }

    function get_transient(string $key): mixed
    {
        return OrderBqCancelTestEnv::$transients[$key] ?? false;
    }

    function set_transient(string $key, mixed $val, int $exp = 0): bool
    {
        unset($exp);
        OrderBqCancelTestEnv::$transients[$key] = $val;
        return true;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        unset($hook, $args);
    }

    final class OrderBqSqliteWpdb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public int $rows_affected = 0;
        public ?int $failOrderItemUpdateId = null;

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
            if ($table === 'wp_vie_order_item' && $this->failOrderItemUpdateId !== null && (int) ($where['id'] ?? 0) === $this->failOrderItemUpdateId) {
                $this->last_error = 'simulated order_item update failure';
                return false;
            }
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
            $this->last_error = '';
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
            $this->sqlLog[] = $sql;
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

        public function get_col(string $sql): array
        {
            $rows = $this->select($sql);
            return array_map(static fn(array $r): mixed => array_values($r)[0] ?? null, $rows);
        }

        /** @var list<string> */
        public array $sqlLog = [];

        private function select(string $sql): array
        {
            $this->sqlLog[] = $sql;
            $stmt = $this->pdo->query($this->translateSql($sql));
            return $stmt === false ? [] : $stmt->fetchAll();
        }

        private function translateSql(string $sql): string
        {
            $sql = preg_replace('/\s+FOR\s+UPDATE\s*$/i', '', trim($sql)) ?? trim($sql);
            $sql = preg_replace('/GROUP_CONCAT\(DISTINCT\s+([a-zA-Z0-9_.]+)\s+ORDER\s+BY[^)]+\)/i', 'GROUP_CONCAT(DISTINCT $1)', $sql) ?? $sql;
            return $sql;
        }
    }

    use Vie\Container;
    use Vie\Cron\NoShowSweep;
    use Vie\DTO\OrderRequest;
    use Vie\DTO\PaymentRequest;
    use Vie\Http\Controllers\OrderActionController;
    use Vie\Http\Controllers\OrderController;
    use Vie\Http\Controllers\PublicOrderController;
    use Vie\Repository\ActivityLogRepository;
    use Vie\Repository\CouponRepository;
    use Vie\Repository\CouponUsageRepository;
    use Vie\Repository\CustomerRepository;
    use Vie\Repository\HotelRepository;
    use Vie\Repository\OrderItemRepository;
    use Vie\Repository\OrderRepository;
    use Vie\Repository\PaymentLogRepository;
    use Vie\Repository\RoomPriceRepository;
    use Vie\Repository\RoomRepository;
    use Vie\Repository\SurchargePriceRepository;
    use Vie\Repository\SurchargeRepository;
    use Vie\Repository\TicketPriceRepository;
    use Vie\Service\Auth\RoleInstaller;
    use Vie\Service\Coupon\CouponService;
    use Vie\Service\Order\DuplicateBookingQuoteOrderException;
    use Vie\Service\Order\OrderCodeGenerator;
    use Vie\Service\Order\OrderDraftService;
    use Vie\Service\Order\OrderException;
    use Vie\Service\Order\OrderService;
    use Vie\Service\Order\OrderStateMachine;
    use Vie\Service\Payment\OrderNotPayableException;
    use Vie\Service\Payment\PaymentLedger;
    use Vie\Service\Pricing\PriceCalculator;
    use Vie\Service\Settings\SepaySettings;

    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec("
        CREATE TABLE wp_vie_hotel (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            post_id INTEGER NOT NULL DEFAULT 1,
            name TEXT NOT NULL,
            slug TEXT DEFAULT '',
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
            max_adults INTEGER NOT NULL DEFAULT 2,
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
            stock INTEGER NOT NULL DEFAULT 25,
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
            source TEXT NOT NULL,
            checkin TEXT DEFAULT NULL,
            checkout TEXT DEFAULT NULL,
            nights INTEGER DEFAULT NULL,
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
            pricing_snapshot TEXT NOT NULL,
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
        CREATE TABLE wp_vie_coupon (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code TEXT NOT NULL UNIQUE,
            description TEXT DEFAULT NULL,
            type TEXT NOT NULL,
            value REAL NOT NULL,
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
            used_at TEXT,
            UNIQUE(coupon_id, order_id)
        );
        CREATE TABLE wp_vie_booking_quote (
            id INTEGER PRIMARY KEY,
            public_id TEXT NOT NULL,
            code TEXT NOT NULL,
            sales_user_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'draft',
            customer_name TEXT NOT NULL DEFAULT '',
            customer_phone TEXT NOT NULL DEFAULT '',
            lines TEXT NOT NULL DEFAULT '[]',
            items TEXT DEFAULT NULL,
            discount REAL NOT NULL DEFAULT 0,
            subtotal REAL NOT NULL DEFAULT 0,
            total REAL NOT NULL DEFAULT 0,
            paid_amount REAL NOT NULL DEFAULT 0,
            payment_review INTEGER NOT NULL DEFAULT 0,
            valid_until TEXT DEFAULT NULL,
            created_at TEXT, updated_at TEXT
        );
        INSERT INTO wp_vie_booking_quote (id, public_id, code, sales_user_id, status, discount, paid_amount, updated_at) VALUES
            (501, 'a501', 'BQ-501', 1, 'published', 500000, 0, '2026-11-20 10:00:00'),
            (502, 'a502', 'BQ-502', 1, 'published', 200000, 300000, '2026-11-20 11:00:00'),
            (503, 'a503', 'BQ-503', 1, 'revoked', 100000, 0, '2026-11-20 12:00:00'),
            (504, 'a504', 'BQ-504', 1, 'published', 100000, 0, '2026-11-20 13:00:00');
    ");

    $wpdb = new OrderBqSqliteWpdb($pdo);
    $GLOBALS['wpdb'] = $wpdb;

    OrderBqCancelTestEnv::$caps = [
        1 => array_merge(RoleInstaller::ALL_CAPS, [RoleInstaller::CAP_MANAGE_PRICING]),
    ];

    $hotelRepo          = new HotelRepository();
    $roomRepo           = new RoomRepository();
    $roomPriceRepo      = new RoomPriceRepository();
    $surchargeRepo      = new SurchargeRepository();
    $surchargePriceRepo = new SurchargePriceRepository();
    $ticketPriceRepo    = new TicketPriceRepository();
    $customerRepo       = new CustomerRepository();
    $orderRepo          = new OrderRepository();
    $itemRepo           = new OrderItemRepository();
    $paymentRepo        = new PaymentLogRepository();
    $activityRepo       = new ActivityLogRepository();
    $couponRepo         = new CouponRepository();
    $usageRepo          = new CouponUsageRepository();
    $couponService      = new CouponService($couponRepo, $usageRepo);
    $priceCalc          = new PriceCalculator($roomRepo, $hotelRepo, $roomPriceRepo, $surchargeRepo, $surchargePriceRepo, $ticketPriceRepo);
    $ledger             = new PaymentLedger($orderRepo, $paymentRepo, $activityRepo, new SepaySettings());
    $orderDraftService  = new OrderDraftService($orderRepo, $activityRepo);
    $orderService       = new OrderService(
        $orderRepo,
        $itemRepo,
        $customerRepo,
        $roomRepo,
        $hotelRepo,
        $roomPriceRepo,
        $paymentRepo,
        $activityRepo,
        $priceCalc,
        $couponService,
        new OrderCodeGenerator($orderRepo),
        new OrderStateMachine(),
        $ledger,
    );

    $ref = new \ReflectionProperty(Container::class, 'instances');
    $ref->setValue(null, [
        'Vie\\Service\\Settings\\AuthSettings' => new class {
            public function trustedProxies(): array { return []; }
        },
        HotelRepository::class        => $hotelRepo,
        RoomRepository::class         => $roomRepo,
        CustomerRepository::class     => $customerRepo,
        OrderRepository::class        => $orderRepo,
        OrderItemRepository::class    => $itemRepo,
        ActivityLogRepository::class  => $activityRepo,
        CouponRepository::class       => $couponRepo,
        CouponUsageRepository::class  => $usageRepo,
        CouponService::class          => $couponService,
        OrderDraftService::class      => $orderDraftService,
        OrderService::class           => $orderService,
    ]);

    // Seed active Hotel 1 (active Room 1 + INACTIVE Room 2) and INACTIVE Hotel 2 (active Room 3)
    $wpdb->insert('wp_vie_hotel', ['post_id' => 1, 'name' => 'Active Hotel', 'slug' => 'active-hotel', 'is_active' => 1]);
    $activeHotel = $wpdb->insert_id;
    $wpdb->insert('wp_vie_hotel', ['post_id' => 2, 'name' => 'Inactive Hotel', 'slug' => 'inactive-hotel', 'is_active' => 0]);
    $inactiveHotel = $wpdb->insert_id;

    $wpdb->insert('wp_vie_room', ['hotel_id' => $activeHotel, 'name' => 'Active Room', 'base_price' => 1_500_000, 'is_active' => 1]);
    $activeRoom = $wpdb->insert_id;
    $wpdb->insert('wp_vie_room', ['hotel_id' => $activeHotel, 'name' => 'Inactive Room', 'base_price' => 1_500_000, 'is_active' => 0]);
    $inactiveRoom = $wpdb->insert_id;
    $wpdb->insert('wp_vie_room', ['hotel_id' => $inactiveHotel, 'name' => 'Room Under Inactive Hotel', 'base_price' => 1_500_000, 'is_active' => 1]);
    $roomOfInactiveHotel = $wpdb->insert_id;

    foreach (['2026-11-22', '2026-11-23', '2026-12-10', '2026-12-11', '2026-12-12'] as $d) {
        foreach ([$activeRoom, $inactiveRoom, $roomOfInactiveHotel] as $rid) {
            $wpdb->insert('wp_vie_room_price', ['room_id' => $rid, 'date' => $d, 'price' => 1_500_000, 'stock' => 20, 'is_active' => 1]);
        }
    }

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

    // =========================================================================
    // 1. PRC-5: Public order creation enforces active room & hotel; staff order allows inactive
    // =========================================================================
    $_SERVER['REMOTE_ADDR'] = '198.51.100.88';
    foreach ([$inactiveRoom, $roomOfInactiveHotel] as $idx => $blockedRid) {
        OrderBqCancelTestEnv::$transients = [];
        $pubReq = new WP_REST_Request('POST', '/public/orders');
        $pubReq->set_json_params([
            'customer' => ['phone' => '090500000' . $idx, 'name' => 'Khách Public'],
            'items'    => [[
                'room_id' => $blockedRid, 'booking_type' => 'room',
                'checkin' => '2026-12-10', 'checkout' => '2026-12-11', 'adults' => 2,
            ]],
        ]);
        $pubResp = PublicOrderController::create($pubReq);
        $assert("PRC-5: PublicOrderController rejects inactive room/hotel #{$blockedRid} (422 requires_quote)",
            $pubResp->get_status() === 422
            && ($pubResp->get_data()['errors'][0]['code'] ?? '') === 'requires_quote'
        );
    }

    $staffInactiveReq = new WP_REST_Request('POST', '/orders');
    $staffInactiveReq->set_json_params([
        'customer' => ['phone' => '0905000010', 'name' => 'Khách Nội Bộ'],
        'source'   => 'admin',
        'items'    => [[
            'room_id' => $inactiveRoom, 'booking_type' => 'room',
            'checkin' => '2026-12-10', 'checkout' => '2026-12-11', 'adults' => 2,
        ]],
    ]);
    $assert('PRC-5: Staff OrderController::store allows booking inactive room (201)',
        OrderController::store($staffInactiveReq)->get_status() === 201
    );

    // =========================================================================
    // 2. PAY-5 & ORD-12: Cancel refund validation (no silent clamp) & 'refunded' ledger consistency
    // =========================================================================
    $paidOrder = $orderService->create(OrderRequest::fromArray([
        'customer' => ['phone' => '0906000001', 'name' => 'Khách Đã Trả'],
        'source'   => 'website',
        'items'    => [[
            'room_id' => $activeRoom, 'booking_type' => 'room',
            'checkin' => '2026-12-10', 'checkout' => '2026-12-12', 'adults' => 2, // 2 nights = 3,000,000
        ]],
    ], null, '203.0.113.20', 'Test'));
    $paidOrderId = (int) $paidOrder['id'];

    // Record full 3,000,000 payment via PaymentLedger -> status auto-confirms to 'confirmed' & payment_status='paid' with paid_at stamped
    $ledger->record(new PaymentRequest(
        orderId: $paidOrderId, type: 'payment', amount: 3_000_000,
        method: 'manual', gateway: null, transactionId: null,
        note: 'Thu đủ', paidAt: '2026-11-24 10:00:00', createdBy: 1, rawPayload: null
    ), true);
    if (($orderRepo->find($paidOrderId)['status'] ?? '') === 'pending') {
        $orderService->transition($paidOrderId, 'confirmed', 1);
    }
    $assert('PAY-5 setup: order is confirmed & paid with paid_at set',
        $orderRepo->find($paidOrderId)['status'] === 'confirmed'
        && $orderRepo->find($paidOrderId)['payment_status'] === 'paid'
        && !empty($orderRepo->find($paidOrderId)['paid_at'])
    );

    // Over-refund via OrderActionController -> 422 (NOT silently clamped!)
    $overRefundReq = new WP_REST_Request('POST', "/orders/{$paidOrderId}/cancel");
    $overRefundReq->set_param('id', $paidOrderId);
    $overRefundReq->set_json_params(['reason' => 'Hoàn lố', 'refund_amount' => 3_500_000]);
    $overRefundResp = OrderActionController::cancel($overRefundReq);
    $assert('PAY-5: OrderActionController::cancel rejects refund_amount > paid_amount with 422',
        $overRefundResp->get_status() === 422
        && ($overRefundResp->get_data()['errors'][0]['field'] ?? '') === 'refund_amount'
        && $orderRepo->find($paidOrderId)['status'] === 'confirmed'
    );

    // Non-integer refund_amount -> 422
    $floatRefundReq = new WP_REST_Request('POST', "/orders/{$paidOrderId}/cancel");
    $floatRefundReq->set_param('id', $paidOrderId);
    $floatRefundReq->set_json_params(['reason' => 'Hoàn lẻ', 'refund_amount' => 100.5]);
    $assert('PAY-5: OrderActionController::cancel rejects fractional refund_amount (422)',
        OrderActionController::cancel($floatRefundReq)->get_status() === 422
    );

    // Direct OrderService::cancel over-refund -> throws OrderNotPayableException
    $directOverThrew = false;
    try {
        $orderService->cancel($paidOrderId, 'Hoàn lố direct', 1, 3_000_001);
    } catch (OrderNotPayableException) {
        $directOverThrew = true;
    }
    $assert('PAY-5/ORD-12: Direct OrderService::cancel throws on over-refund without clamping', $directOverThrew);

    // Full refund via OrderActionController::cancel -> 200, payment_status='refunded', paid_at=null, paid_amount=0
    $fullRefundReq = new WP_REST_Request('POST', "/orders/{$paidOrderId}/cancel");
    $fullRefundReq->set_param('id', $paidOrderId);
    $fullRefundReq->set_json_params(['reason' => 'Hoàn toàn bộ', 'refund_amount' => 3_000_000]);
    $fullRefundResp = OrderActionController::cancel($fullRefundReq);
    $fullRefundData = $fullRefundResp->get_data()['data'];
    $assert('PAY-5: Full refund cancel sets payment_status="refunded", paid_amount=0, paid_at=null',
        $fullRefundResp->get_status() === 200
        && $fullRefundData['status'] === 'cancelled'
        && $fullRefundData['payment_status'] === 'refunded'
        && (int) $fullRefundData['paid_amount'] === 0
        && $fullRefundData['paid_at'] === null
    );

    $cancelLogJson = json_decode((string) $wpdb->get_var(
        $wpdb->prepare("SELECT after_json FROM wp_vie_activity_log WHERE entity_type = 'order' AND entity_id = %d AND action = 'cancel' ORDER BY id DESC LIMIT 1", $paidOrderId)
    ), true);
    $assert('ORD-12: Cancel activity log records post-refund paid_amount=0 and payment_status="refunded"',
        (int) ($cancelLogJson['paid_amount'] ?? -1) === 0
        && ($cancelLogJson['payment_status'] ?? '') === 'refunded'
    );

    // =========================================================================
    // 3. NEW-2: NoShowSweep catches per-order failures, logs, and continues batch
    // =========================================================================
    $sweepIds = [];
    $sweepItemIds = [];
    for ($k = 1; $k <= 3; $k++) {
        $so = $orderService->create(OrderRequest::fromArray([
            'customer' => ['phone' => '090700000' . $k, 'name' => 'Sweep ' . $k],
            'source'   => 'website',
            'items'    => [[
                'room_id' => $activeRoom, 'booking_type' => 'room',
                'checkin' => '2026-11-22', 'checkout' => '2026-11-23', 'adults' => 2,
            ]],
        ], null, '203.0.113.3' . $k, 'Test'));
        $sweepIds[$k]     = (int) $so['id'];
        $sweepItemIds[$k] = (int) $so['items'][0]['id'];
    }

    // Force item update on Order #2 to fail -> Order #2 rolls back, Orders #1 & #3 still become no_show!
    $logFile = tempnam(sys_get_temp_dir(), 'vie-noshow-log-');
    $prevLog = ini_set('error_log', (string) $logFile);
    $wpdb->failOrderItemUpdateId = $sweepItemIds[2];
    NoShowSweep::run();
    $wpdb->failOrderItemUpdateId = null;
    if ($prevLog !== false) {
        ini_set('error_log', $prevLog);
    }
    $loggedText = is_string($logFile) && is_file($logFile) ? (string) file_get_contents($logFile) : '';
    if (is_string($logFile) && is_file($logFile)) {
        @unlink($logFile);
    }

    $assert('NEW-2: NoShowSweep rolls back failing order #2, logs error, and completes orders #1 and #3',
        $orderRepo->find($sweepIds[1])['status'] === 'no_show'
        && $orderRepo->find($sweepIds[2])['status'] === 'pending'
        && $orderRepo->find($sweepIds[3])['status'] === 'no_show'
        && str_contains($loggedText, 'NoShowSweep failed for order #' . $sweepIds[2])
    );

    // =========================================================================
    // 4. Item 11: BQ Handoff Contract (manual_discount + booking_quote_id + 409 dedup)
    // =========================================================================
    $couponRepo->create([
        'code'      => 'COMBO10',
        'type'      => 'percentage',
        'value'     => 10,
        'is_active' => 1,
    ]);

    // 4a. Staff REST POST /orders with coupon (10% of 3,000,000 = 300,000) + manual_discount (500,000) + booking_quote_id (501)
    $bqPostReq = new WP_REST_Request('POST', '/orders');
    $bqPostReq->set_json_params([
        'customer'         => ['phone' => '0908000001', 'name' => 'Khách Báo Giá', 'email' => 'bq@test.vn'],
        'source'           => 'booking_quote',
        'coupon_code'      => 'COMBO10',
        'manual_discount'  => 500_000,
        'booking_quote_id' => 501,
        'items'            => [
            ['room_id' => $activeRoom, 'booking_type' => 'room', 'checkin' => '2026-12-10', 'checkout' => '2026-12-11', 'adults' => 2],
            ['room_id' => $activeRoom, 'booking_type' => 'room', 'checkin' => '2026-12-11', 'checkout' => '2026-12-12', 'adults' => 2],
        ],
    ]);
    $bqPostResp = OrderController::store($bqPostReq);
    $bqOrder1   = $bqPostResp->get_data()['data'] ?? [];
    $sumLineDisc  = (int) ($bqOrder1['items'][0]['line_discount'] ?? 0) + (int) ($bqOrder1['items'][1]['line_discount'] ?? 0);
    $sumLineTotal = (int) ($bqOrder1['items'][0]['line_total'] ?? 0) + (int) ($bqOrder1['items'][1]['line_total'] ?? 0);

    $assert('BQ-11: Staff create applies manual_discount after coupon and reconciles line_discount/line_total',
        $bqPostResp->get_status() === 201
        && (int) ($bqOrder1['subtotal'] ?? 0) === 3_000_000
        && (int) ($bqOrder1['discount'] ?? 0) === 800_000
        && (int) ($bqOrder1['total'] ?? 0) === 2_200_000
        && $sumLineDisc === 800_000
        && $sumLineTotal === 2_200_000
        && (int) ($bqOrder1['booking_quote_id'] ?? 0) === 501
    );

    // 4b. Second non-cancelled order for booking_quote_id=501 -> 409 Vietnamese message
    $bqDupOrderResp = OrderController::store($bqPostReq);
    $assert('BQ-11: Second POST /orders for same booking_quote_id=501 rejected with 409',
        $bqDupOrderResp->get_status() === 409
        && ($bqDupOrderResp->get_data()['errors'][0]['code'] ?? '') === 'booking_quote_already_converted'
    );

    // 4c. Second draft for booking_quote_id=501 while order is active -> 409
    $bqDupDraftReq = new WP_REST_Request('POST', '/orders/draft');
    $bqDupDraftReq->set_json_params([
        'customer_phone' => '0908000001',
        'customer_name'  => 'Khách Báo Giá',
        'draft_payload'  => ['quote_id' => 501],
    ]);
    $assert('BQ-11: POST /orders/draft for active booking_quote_id=501 rejected with 409',
        OrderController::storeDraft($bqDupDraftReq)->get_status() === 409
    );

    // 4d. After cancelling order #1, booking_quote_id=501 can be converted again (using snake_case named args!)
    $orderService->cancel((int) $bqOrder1['id'], 'Tạo lại từ báo giá', 1, 0);
    $bqReconverted = $orderService->create(
        OrderRequest::fromArray([
            'customer' => ['phone' => '0908000001', 'name' => 'Khách Báo Giá'],
            'source'   => 'booking_quote',
            'items'    => [[
                'room_id' => $activeRoom, 'booking_type' => 'room',
                'checkin' => '2026-12-10', 'checkout' => '2026-12-11', 'adults' => 2,
            ]],
        ], null, '203.0.113.40', 'Test'),
        manual_discount: 5_000_000, // NEW-6: capped at quote #501's own discount (500,000), never trusted from client
        booking_quote_id: 501,
        is_staff: true,
    );
    $assert('NEW-6: Re-conversion after cancel caps client manual_discount at quote discount; order not auto-marked paid',
        (int) $bqReconverted['booking_quote_id'] === 501
        && (int) $bqReconverted['discount'] === 500_000
        && (int) $bqReconverted['total'] === 1_000_000
        && $bqReconverted['payment_status'] === 'pending'
        && empty($bqReconverted['paid_at'])
    );

    // 4e. Options-array convention + Draft dedup & draft promotion with draft_id
    // Draft payload is client-controlled: fabricated receipts / paid amount must never reach the ledger.
    $wpdb->sqlLog = [];
    $draft502 = $orderDraftService->save([
        'customer_phone' => '0908000002',
        'customer_name'  => 'Khách Nháp BQ',
        'draft_payload'  => [
            'quote_id'          => 502,
            'quote_paid_amount' => 9_000_000,
            'quote_receipts'    => [['receipt_id' => 9999, 'amount' => 5_000_000, 'paid_at' => '2026-11-20 09:00:00']],
        ],
    ], 1);
    $draftSql = $wpdb->sqlLog;
    $assert('NEW-7: Draft save locks the booking quote row by PK and never runs FOR UPDATE on vie_order',
        (bool) array_filter($draftSql, static fn(string $q): bool => (bool) preg_match('/FROM wp_vie_booking_quote WHERE id = 502 FOR UPDATE/', $q))
        && !array_filter($draftSql, static fn(string $q): bool => (bool) preg_match('/FROM wp_vie_order\b.*FOR UPDATE/s', $q))
    );

    $dupDraftThrew = false;
    try {
        $orderDraftService->save(['customer_phone' => '0908000002', 'draft_payload' => ['quote_id' => 502]], 1);
    } catch (DuplicateBookingQuoteOrderException) {
        $dupDraftThrew = true;
    }
    $assert('BQ-11: Second draft for same quote_id=502 throws DuplicateBookingQuoteOrderException (409)', $dupDraftThrew);

    $orderWithoutDraftIdThrew = false;
    try {
        $orderService->create(
            OrderRequest::fromArray([
                'customer' => ['phone' => '0908000002', 'name' => 'Khách Nháp BQ'],
                'source'   => 'booking_quote',
                'items'    => [['room_id' => $activeRoom, 'booking_type' => 'room', 'checkin' => '2026-12-10', 'checkout' => '2026-12-11', 'adults' => 2]],
            ], null, null, null),
            ['manual_discount' => 200_000, 'booking_quote_id' => 502, 'is_staff' => true]
        );
    } catch (DuplicateBookingQuoteOrderException) {
        $orderWithoutDraftIdThrew = true;
    }
    $assert('BQ-11: Order create without draft_id while draft for quote_id=502 exists throws 409', $orderWithoutDraftIdThrew);

    $wpdb->sqlLog = [];
    $promoted502 = $orderService->create(
        OrderRequest::fromArray([
            'customer' => ['phone' => '0908000002', 'name' => 'Khách Nháp BQ'],
            'source'   => 'booking_quote',
            'items'    => [['room_id' => $activeRoom, 'booking_type' => 'room', 'checkin' => '2026-12-10', 'checkout' => '2026-12-11', 'adults' => 2]],
        ], null, null, null),
        ['manual_discount' => 200_000, 'booking_quote_id' => 502, 'draft_id' => (int) $draft502['id'], 'is_staff' => true]
    );
    $promoteSql = $wpdb->sqlLog;
    $assert('BQ-11: Promoting draft with draft_id succeeds, applies manual_discount, and deletes draft',
        (int) $promoted502['total'] === 1_300_000
        && (int) $promoted502['booking_quote_id'] === 502
        && $orderRepo->find((int) $draft502['id']) === null
    );
    $orderFor502Locks = array_values(array_filter($promoteSql, static fn(string $q): bool => (bool) preg_match('/FROM wp_vie_order\b.*FOR UPDATE/s', $q)));
    $nonPkOrderLocks  = array_filter($orderFor502Locks, static fn(string $q): bool => !preg_match('/WHERE id = \d+ FOR UPDATE$/', trim($q)));
    $assert('NEW-7: Order create locks quote row by PK; duplicate check (booking_quote_id / draft_payload LIKE) runs without FOR UPDATE on vie_order',
        (bool) array_filter($promoteSql, static fn(string $q): bool => (bool) preg_match('/FROM wp_vie_booking_quote WHERE id = 502 LIMIT 1 FOR UPDATE/', $q))
        && $nonPkOrderLocks === []
        && (bool) array_filter($promoteSql, static fn(string $q): bool => str_contains($q, 'draft_payload LIKE') && !str_contains($q, 'FOR UPDATE'))
    );
    $p502Payments = array_values(array_filter($promoted502['payments'] ?? [], static fn(array $p): bool => ($p['gateway'] ?? '') === 'quote_transfer'));
    $assert('BQ-4: Ledger credit uses server quote paid_amount (300,000) only; client draft quote_receipts/quote_paid_amount ignored',
        (int) $promoted502['paid_amount'] === 300_000
        && $promoted502['payment_status'] === 'partial'
        && count($p502Payments) === 1
        && ($p502Payments[0]['transaction_id'] ?? '') === 'quote_paid:502'
    );
    $confirmed502 = $orderService->transition((int) $promoted502['id'], 'confirmed', 1);
    $assert('BQ-4: Confirm after create does not credit quote money twice (cap = quote paid_amount)',
        (int) $confirmed502['paid_amount'] === 300_000
        && count(array_filter($confirmed502['payments'] ?? [], static fn(array $p): bool => ($p['gateway'] ?? '') === 'quote_transfer')) === 1
    );

    // 4f. Public (non-staff) path rejects manual_discount and booking_quote_id
    $pubBqRejected = false;
    try {
        $orderService->create(
            OrderRequest::fromArray([
                'customer' => ['phone' => '0908000009', 'name' => 'Hacker'],
                'source'   => 'website',
                'items'    => [['room_id' => $activeRoom, 'booking_type' => 'room', 'checkin' => '2026-12-10', 'checkout' => '2026-12-11', 'adults' => 2]],
            ], null, null, null),
            true,
            false,
            500_000,
            999
        );
    } catch (OrderException) {
        $pubBqRejected = true;
    }
    $assert('BQ-11: Non-staff path rejects manual_discount / booking_quote_id', $pubBqRejected);

    // 4f-bis. NEW-6: manual_discount is only valid with a valid, accessible booking quote
    $noQuoteReq = new WP_REST_Request('POST', '/orders');
    $noQuoteReq->set_json_params([
        'customer'        => ['phone' => '0908000011', 'name' => 'Sales tự giảm'],
        'source'          => 'zalo',
        'manual_discount' => 1_500_000,
        'items'           => [['room_id' => $activeRoom, 'booking_type' => 'room', 'checkin' => '2026-12-10', 'checkout' => '2026-12-11', 'adults' => 2]],
    ]);
    $noQuoteResp = OrderController::store($noQuoteReq);
    $assert('NEW-6: Staff POST /orders with manual_discount but no booking_quote_id rejected 422 (no 0đ auto-paid order)',
        $noQuoteResp->get_status() === 422
        && ($noQuoteResp->get_data()['errors'][0]['code'] ?? '') === 'order_invalid'
    );

    $newSixThrows = static function (callable $fn): string {
        try {
            $fn();
        } catch (OrderException $e) {
            return $e->getMessage();
        }
        return '';
    };
    $bqItem = [['room_id' => $activeRoom, 'booking_type' => 'room', 'checkin' => '2026-12-10', 'checkout' => '2026-12-11', 'adults' => 2]];
    $missingMsg = $newSixThrows(fn() => $orderService->create(
        OrderRequest::fromArray(['customer' => ['phone' => '0908000012', 'name' => 'X'], 'source' => 'zalo', 'items' => $bqItem], null, null, null),
        ['manual_discount' => 100_000, 'booking_quote_id' => 999_999, 'is_staff' => true]
    ));
    $revokedMsg = $newSixThrows(fn() => $orderService->create(
        OrderRequest::fromArray(['customer' => ['phone' => '0908000013', 'name' => 'X'], 'source' => 'zalo', 'items' => $bqItem], null, null, null),
        ['manual_discount' => 100_000, 'booking_quote_id' => 503, 'is_staff' => true]
    ));
    OrderBqCancelTestEnv::$caps[7] = ['vie_create_orders', 'vie_view_own_booking_quotes'];
    OrderBqCancelTestEnv::$currentUserId = 7;
    $foreignMsg = $newSixThrows(fn() => $orderService->create(
        OrderRequest::fromArray(['customer' => ['phone' => '0908000014', 'name' => 'X'], 'source' => 'zalo', 'items' => $bqItem], null, null, null),
        ['manual_discount' => 100_000, 'booking_quote_id' => 504, 'is_staff' => true]
    ));
    OrderBqCancelTestEnv::$currentUserId = 1;
    $assert('NEW-6: Unknown, revoked, or other-salesperson booking quote rejected with Vietnamese OrderException',
        $missingMsg === 'Báo giá liên kết không tồn tại'
        && str_contains($revokedMsg, 'thu hồi')
        && $foreignMsg === 'Bạn không có quyền tạo đơn từ báo giá này'
        && $orderRepo->findActiveByBookingQuoteId(503) === null
        && $orderRepo->findActiveByBookingQuoteId(504) === null
    );

    // 4g. Partial refund on cancel keeps remaining_held, sets payment_status='partial' & paid_at=null
    $partialPaidOrder = $orderService->create(OrderRequest::fromArray([
        'customer' => ['phone' => '0906000099', 'name' => 'Khách Hoàn 1 Phần'],
        'source'   => 'website',
        'items'    => [[
            'room_id' => $activeRoom, 'booking_type' => 'room',
            'checkin' => '2026-12-10', 'checkout' => '2026-12-12', 'adults' => 2, // 3,000,000
        ]],
    ], null, '203.0.113.21', 'Test'));
    $partialOrderId = (int) $partialPaidOrder['id'];
    $ledger->record(new PaymentRequest(
        orderId: $partialOrderId, type: 'payment', amount: 3_000_000,
        method: 'manual', gateway: null, transactionId: null,
        note: 'Thu đủ', paidAt: '2026-11-24 11:00:00', createdBy: 1, rawPayload: null
    ), true);
    $partialCancelled = $orderService->cancel($partialOrderId, 'Phạt hủy 1 triệu', 1, 2_000_000);
    $assert('PAY-5: Partial refund on cancel sets payment_status="partial", paid_amount=1,000,000, paid_at=null, penalty=1,000,000',
        $partialCancelled['payment_status'] === 'partial'
        && (int) $partialCancelled['paid_amount'] === 1_000_000
        && $partialCancelled['paid_at'] === null
        && (int) ($partialCancelled['refund']['penalty_amount'] ?? -1) === 1_000_000
    );

    // R2B-2 perf: findActiveByBookingQuoteId only runs the full-table draft_payload LIKE scan while the
    // booking_quote_id column lookup fails or the one-shot backfill flag is not 'done'.
    $backfillFlag = \Vie\Schema\SchemaManager::ORDER_BOOKING_QUOTE_BACKFILL_OPTION;
    $likeQueries  = static fn(array $log): int => count(array_filter(
        $log,
        static fn(string $q): bool => str_contains($q, 'draft_payload LIKE')
    ));
    $pdo->exec("INSERT INTO wp_vie_order (customer_phone, customer_name, source, status, draft_payload)
                VALUES ('0909000901', 'Nháp cũ', 'admin', 'draft', '{\"quote_id\":9101}')");
    $legacyOrderId = (int) $pdo->lastInsertId();

    OrderBqCancelTestEnv::$options = [];
    $wpdb->sqlLog   = [];
    $legacyFound    = $orderRepo->findActiveByBookingQuoteId(9101);
    $likeBeforeDone = $likeQueries($wpdb->sqlLog);

    // As SchemaManager::backfillOrderBookingQuoteId would: column set, flag 'done'.
    $pdo->exec("UPDATE wp_vie_order SET booking_quote_id = 9101 WHERE id = {$legacyOrderId}");
    OrderBqCancelTestEnv::$options[$backfillFlag] = 'done';
    $wpdb->sqlLog  = [];
    $columnFound   = $orderRepo->findActiveByBookingQuoteId(9101);
    $unconverted   = $orderRepo->findActiveByBookingQuoteId(9102);
    $excludedOnly  = $orderRepo->findActiveByBookingQuoteId(9101, $legacyOrderId);
    $likeAfterDone = $likeQueries($wpdb->sqlLog);

    // Column missing (legacy table without booking_quote_id): fallback still runs even when flagged done.
    $pdo->exec("CREATE TABLE legacy_vie_order (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        status TEXT NOT NULL DEFAULT 'pending',
        total REAL NOT NULL DEFAULT 0,
        paid_amount REAL NOT NULL DEFAULT 0,
        draft_payload TEXT DEFAULT NULL
    )");
    $pdo->exec("INSERT INTO legacy_vie_order (status, draft_payload) VALUES ('draft', '{\"booking_quote_id\":9103}')");
    $wpdb->prefix = 'legacy_';
    $wpdb->sqlLog = [];
    try {
        $noColumnFound = $orderRepo->findActiveByBookingQuoteId(9103);
    } finally {
        $wpdb->prefix = 'wp_';
    }
    $likeNoColumn = $likeQueries($wpdb->sqlLog);

    // Real wpdb reports a failed column lookup as null + last_error (no exception): still falls back,
    // and the expected error does not leak to the caller.
    $realWpdbLike = new class {
        public string $prefix = 'wp_';
        public string $last_error = 'earlier error';
        /** @var list<string> */
        public array $log = [];
        public function prepare(string $sql, mixed ...$args): string
        {
            return vsprintf(str_replace(['%d', '%s'], ['%d', "'%s'"], $sql), $args);
        }
        public function suppress_errors(bool $s = true): bool
        {
            unset($s);
            return false;
        }
        public function get_row(string $sql, string $output = ARRAY_A): ?array
        {
            unset($output);
            $this->log[] = $sql;
            $this->last_error = "Unknown column 'booking_quote_id' in 'where clause'";
            return null;
        }
        public function get_results(string $sql, string $output = ARRAY_A): array
        {
            unset($output);
            $this->log[] = $sql;
            return [['id' => 77, 'status' => 'draft', 'draft_payload' => '{"booking_quote_id":9104}']];
        }
    };
    $sqliteWpdb      = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = $realWpdbLike;
    try {
        $lastErrorFound = $orderRepo->findActiveByBookingQuoteId(9104);
    } finally {
        $GLOBALS['wpdb'] = $sqliteWpdb;
    }
    OrderBqCancelTestEnv::$options = [];

    $assert('R2B-2 perf: before the backfill flag, a payload-only link is found through the draft_payload LIKE fallback',
        (int) ($legacyFound['id'] ?? 0) === $legacyOrderId && $likeBeforeDone === 1
    );
    $assert('R2B-2 perf: once backfilled, hits and misses use only the indexed column (no LIKE query, no FOR UPDATE)',
        (int) ($columnFound['id'] ?? 0) === $legacyOrderId
            && $unconverted === null
            && $excludedOnly === null
            && $likeAfterDone === 0
            && !array_filter($wpdb->sqlLog, static fn(string $q): bool => stripos($q, 'FOR UPDATE') !== false)
    );
    $assert('R2B-2 perf: a missing booking_quote_id column still falls back to LIKE even when the flag is done',
        (int) ($noColumnFound['id'] ?? 0) === 1 && $likeNoColumn === 1
    );
    $assert('R2B-2 perf: wpdb-style column error (null + last_error) falls back and restores the previous last_error',
        (int) ($lastErrorFound['id'] ?? 0) === 77
            && $likeQueries($realWpdbLike->log) === 1
            && $realWpdbLike->last_error === 'earlier error'
    );

    echo "\n--- Order BQ & cancel fixes: {$pass} passed, {$fail} failed ---\n";
    exit($fail === 0 ? 0 : 1);
}
