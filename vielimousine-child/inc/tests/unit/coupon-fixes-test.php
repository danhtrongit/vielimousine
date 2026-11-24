<?php
declare(strict_types=1);

/**
 * Unit tests for Coupon package fixes:
 * - ORD-9: cancel, manual transition(pending -> no_show), and NoShowSweep release coupon usage idempotently
 * - ORD-11: multi-item order coupon eligibility & proration only across eligible items + VND rounding
 * - PRC-2: per-email coupon limit (trim+lowercase normalization, empty email rejected, cancelled/no_show/draft excluded, atomic row lock + recheck)
 * - PRC-3 & PRC-12: restrictions (hotel/room/booking_type, null context, room->hotel resolution) + sales_only enforcement + public coupon field stripping
 * - PRC-9 backend + AUTH-17 + AUTH-1: CouponValidation / CouponBulkValidation crossValidate & NOT NULL nullable removal + server-side created_by
 * - PRC-10: CouponController::destroy returns 409 coupon_in_use when referenced by orders/usages, 204 when unused
 */

namespace {
    const ARRAY_A = 'ARRAY_A';

    if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
        echo "--- Coupon fixes: SKIP (pdo_sqlite unavailable) ---\n";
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

    final class CouponFixesTestState
    {
        public static string $today = '2026-11-24';
        public static string $mysqlNow = '2026-11-24 14:00:00';
        public static int $currentUserId = 1;
        /** @var array<int, string[]> */
        public static array $caps = [];
        /** @var array<string, mixed> */
        public static array $transients = [];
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
        return 'coupon-fixes-uuid';
    }

    function wp_date(string $format): string
    {
        if ($format === 'Y-m-d') {
            return CouponFixesTestState::$today;
        }
        if ($format === 'ymd') {
            return str_replace('-', '', substr(CouponFixesTestState::$today, 2));
        }
        return CouponFixesTestState::$today . 'T14:00:00+07:00';
    }

    function current_time(string $type): string
    {
        unset($type);
        return CouponFixesTestState::$mysqlNow;
    }

    function get_current_user_id(): int
    {
        return CouponFixesTestState::$currentUserId;
    }

    function user_can(int $userId, string $cap): bool
    {
        return in_array($cap, CouponFixesTestState::$caps[$userId] ?? [], true);
    }

    function current_user_can(string $cap): bool
    {
        return user_can(CouponFixesTestState::$currentUserId, $cap);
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
        unset($key);
        return $default;
    }

    function get_transient(string $key): mixed
    {
        return CouponFixesTestState::$transients[$key] ?? false;
    }

    function set_transient(string $key, mixed $val, int $exp = 0): bool
    {
        unset($exp);
        CouponFixesTestState::$transients[$key] = $val;
        return true;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        unset($hook, $args);
    }

    final class CouponFixesSqliteWpdb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public int $rows_affected = 0;
        /** @var string[] */
        public array $forUpdateLogs = [];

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

        private function select(string $sql): array
        {
            if (preg_match('/\bFOR\s+UPDATE\s*$/i', trim($sql))) {
                $this->forUpdateLogs[] = trim($sql);
            }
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
    use Vie\Http\Controllers\CouponActionController;
    use Vie\Http\Controllers\CouponBulkController;
    use Vie\Http\Controllers\CouponController;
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
    use Vie\Service\Coupon\CouponBulkService;
    use Vie\Service\Coupon\CouponCodeGenerator;
    use Vie\Service\Coupon\CouponException;
    use Vie\Service\Coupon\CouponService;
    use Vie\Service\Order\OrderCodeGenerator;
    use Vie\Service\Order\OrderService;
    use Vie\Service\Order\OrderStateMachine;
    use Vie\Service\Payment\PaymentLedger;
    use Vie\Service\Pricing\PriceCalculator;
    use Vie\Service\Settings\SepaySettings;
    use Vie\Support\Validator;
    use Vie\Validation\Schemas\CouponBulkValidation;
    use Vie\Validation\Schemas\CouponValidation;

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
            stock INTEGER NOT NULL DEFAULT 10,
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
    ");

    $wpdb = new CouponFixesSqliteWpdb($pdo);
    $GLOBALS['wpdb'] = $wpdb;

    CouponFixesTestState::$caps = [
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
    $couponBulkSvc      = new CouponBulkService($couponRepo, new CouponCodeGenerator(), $activityRepo);
    $priceCalc          = new PriceCalculator($roomRepo, $hotelRepo, $roomPriceRepo, $surchargeRepo, $surchargePriceRepo, $ticketPriceRepo);
    $ledger             = new PaymentLedger($orderRepo, $paymentRepo, $activityRepo, new SepaySettings());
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
        'Vie\\Service\\Auth\\AuthMiddleware' => new class {
            public function authenticate(object $req): bool { unset($req); return CouponFixesTestState::$currentUserId > 0; }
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
        CouponBulkService::class      => $couponBulkSvc,
        OrderService::class           => $orderService,
    ]);

    // Seed Hotel A (roomA: 1,500,000/night) & Hotel B (roomB: 2,000,000/night; roomOdd: 1,550,000/night)
    $wpdb->insert('wp_vie_hotel', ['post_id' => 1, 'name' => 'Hotel A Vũng Tàu', 'slug' => 'hotel-a', 'default_ticket_price' => 500_000, 'is_active' => 1]);
    $hotelA = $wpdb->insert_id;
    $wpdb->insert('wp_vie_hotel', ['post_id' => 2, 'name' => 'Hotel B Hồ Tràm', 'slug' => 'hotel-b', 'default_ticket_price' => 500_000, 'is_active' => 1]);
    $hotelB = $wpdb->insert_id;

    $wpdb->insert('wp_vie_room', ['hotel_id' => $hotelA, 'name' => 'Deluxe A', 'base_price' => 1_500_000, 'is_active' => 1]);
    $roomA = $wpdb->insert_id;
    $wpdb->insert('wp_vie_room', ['hotel_id' => $hotelB, 'name' => 'Villa B', 'base_price' => 2_000_000, 'is_active' => 1]);
    $roomB = $wpdb->insert_id;
    $wpdb->insert('wp_vie_room', ['hotel_id' => $hotelA, 'name' => 'Odd Price Room', 'base_price' => 1_550_000, 'is_active' => 1]);
    $roomOdd = $wpdb->insert_id;

    foreach (['2026-11-22', '2026-11-23', '2026-12-01', '2026-12-02'] as $d) {
        $wpdb->insert('wp_vie_room_price', ['room_id' => $roomA, 'date' => $d, 'price' => 1_500_000, 'stock' => 20, 'is_active' => 1]);
        $wpdb->insert('wp_vie_room_price', ['room_id' => $roomB, 'date' => $d, 'price' => 2_000_000, 'stock' => 20, 'is_active' => 1]);
        $wpdb->insert('wp_vie_room_price', ['room_id' => $roomOdd, 'date' => $d, 'price' => 1_550_000, 'stock' => 20, 'is_active' => 1]);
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
    // 1. ORD-9: Cancel, manual no_show transition, and NoShowSweep release coupon usage exactly once
    // =========================================================================
    $limit1 = $couponRepo->create([
        'code'                 => 'LIMIT1',
        'type'                 => 'fixed',
        'value'                => 200_000,
        'usage_limit'          => 1,
        'usage_limit_per_user' => 1,
        'is_active'            => 1,
    ]);
    $limit1Id = (int) $limit1['id'];

    $o1 = $orderService->create(OrderRequest::fromArray([
        'customer'    => ['phone' => '0901000001', 'name' => 'Khách 1', 'email' => 'khach1@test.vn'],
        'source'      => 'website',
        'coupon_code' => 'LIMIT1',
        'items'       => [[
            'room_id' => $roomA, 'booking_type' => 'room',
            'checkin' => '2026-12-01', 'checkout' => '2026-12-02', 'adults' => 2,
        ]],
    ], null, '203.0.113.1', 'Test'));

    $assert('ORD-9: after create, coupon used_count = 1 and usage row exists',
        (int) $couponRepo->find($limit1Id)['used_count'] === 1
        && count($usageRepo->findByOrderId((int) $o1['id'])) === 1
    );

    $threwExhausted = false;
    try {
        $orderService->create(OrderRequest::fromArray([
            'customer'    => ['phone' => '0901000002', 'name' => 'Khách 2', 'email' => 'khach2@test.vn'],
            'source'      => 'website',
            'coupon_code' => 'LIMIT1',
            'items'       => [[
                'room_id' => $roomA, 'booking_type' => 'room',
                'checkin' => '2026-12-01', 'checkout' => '2026-12-02', 'adults' => 2,
            ]],
        ], null, '203.0.113.2', 'Test'));
    } catch (CouponException) {
        $threwExhausted = true;
    }
    $assert('ORD-9: exhausted coupon blocks second order before cancel', $threwExhausted);

    $orderService->cancel((int) $o1['id'], 'Khách hủy', 1, 0);
    $assert('ORD-9: cancel releases coupon usage (used_count -> 0, usage row deleted)',
        (int) $couponRepo->find($limit1Id)['used_count'] === 0
        && $usageRepo->findByOrderId((int) $o1['id']) === []
    );
    $assert('ORD-9: second releaseUsage call is idempotent and does not underflow',
        $couponService->releaseUsage((int) $o1['id']) === false
        && (int) $couponRepo->find($limit1Id)['used_count'] === 0
    );

    // Re-apply same coupon by same email after cancel -> succeeds, then manual transition -> no_show releases again
    $o2 = $orderService->create(OrderRequest::fromArray([
        'customer'    => ['phone' => '0901000001', 'name' => 'Khách 1', 'email' => 'khach1@test.vn'],
        'source'      => 'website',
        'coupon_code' => 'LIMIT1',
        'items'       => [[
            'room_id' => $roomA, 'booking_type' => 'room',
            'checkin' => '2026-12-01', 'checkout' => '2026-12-02', 'adults' => 2,
        ]],
    ], null, '203.0.113.1', 'Test'));
    $assert('ORD-9: after cancel, second order re-applies coupon (used_count = 1)',
        (int) $couponRepo->find($limit1Id)['used_count'] === 1
    );

    $orderService->transition((int) $o2['id'], 'no_show', 1);
    $assert('ORD-9: manual transition(pending -> no_show) releases coupon usage',
        (int) $couponRepo->find($limit1Id)['used_count'] === 0
        && $usageRepo->findByOrderId((int) $o2['id']) === []
    );

    // Re-apply on a past-checkin pending order, then run NoShowSweep -> releases again
    $o3 = $orderService->create(OrderRequest::fromArray([
        'customer'    => ['phone' => '0901000001', 'name' => 'Khách 1', 'email' => 'khach1@test.vn'],
        'source'      => 'website',
        'coupon_code' => 'LIMIT1',
        'items'       => [[
            'room_id' => $roomA, 'booking_type' => 'room',
            'checkin' => '2026-11-22', 'checkout' => '2026-11-23', 'adults' => 2,
        ]],
    ], null, '203.0.113.1', 'Test'));
    $assert('ORD-9: past-checkin order claims coupon before sweep',
        (int) $couponRepo->find($limit1Id)['used_count'] === 1
    );
    NoShowSweep::run();
    $assert('ORD-9: NoShowSweep marks order no_show and releases coupon usage',
        $orderRepo->find((int) $o3['id'])['status'] === 'no_show'
        && (int) $couponRepo->find($limit1Id)['used_count'] === 0
        && $usageRepo->findByOrderId((int) $o3['id']) === []
    );

    // =========================================================================
    // 2. ORD-11: Multi-item coupon eligibility & proration only across eligible items + VND rounding
    // =========================================================================
    $hotelAOnly = $couponRepo->create([
        'code'      => 'HOTELA10',
        'type'      => 'percentage',
        'value'     => 10,
        'min_order' => 3_000_000,
        'hotel_ids' => [$hotelA],
        'is_active' => 1,
    ]);
    unset($hotelAOnly);

    $mixedOrder = $orderService->create(OrderRequest::fromArray([
        'customer'    => ['phone' => '0902000001', 'name' => 'Khách Đa Phòng', 'email' => 'mixed@test.vn'],
        'source'      => 'website',
        'coupon_code' => 'HOTELA10',
        'items'       => [
            // Item 0: Hotel B (ineligible, 2,000,000) — placed FIRST to prove item 1 is not the sole check!
            ['room_id' => $roomB, 'booking_type' => 'room', 'checkin' => '2026-12-01', 'checkout' => '2026-12-02', 'adults' => 2],
            // Item 1: Hotel A (eligible, 1,500,000)
            ['room_id' => $roomA, 'booking_type' => 'room', 'checkin' => '2026-12-01', 'checkout' => '2026-12-02', 'adults' => 2],
        ],
    ], null, '203.0.113.10', 'Test'));

    $assert('ORD-11: Hotel-A coupon succeeds even when Item 0 is Hotel B and Item 1 is Hotel A',
        (int) $mixedOrder['subtotal'] === 3_500_000
    );
    $assert('ORD-11: Discount applies ONLY to Hotel A item (10% of 1,500,000 = 150,000, not 350,000)',
        (int) $mixedOrder['discount'] === 150_000
        && (int) $mixedOrder['total'] === 3_350_000
        && (int) $mixedOrder['items'][0]['line_discount'] === 0
        && (int) $mixedOrder['items'][0]['line_total'] === 2_000_000
        && (int) $mixedOrder['items'][1]['line_discount'] === 150_000
        && (int) $mixedOrder['items'][1]['line_total'] === 1_350_000
    );

    // Multi-item order with ZERO eligible items -> rejected
    $noneEligibleThrew = false;
    try {
        $orderService->create(OrderRequest::fromArray([
            'customer'    => ['phone' => '0902000002', 'name' => 'Khách B', 'email' => 'b@test.vn'],
            'source'      => 'website',
            'coupon_code' => 'HOTELA10',
            'items'       => [
                ['room_id' => $roomB, 'booking_type' => 'room', 'checkin' => '2026-12-01', 'checkout' => '2026-12-02', 'adults' => 2],
                ['room_id' => $roomB, 'booking_type' => 'room', 'checkin' => '2026-12-02', 'checkout' => '2026-12-03', 'adults' => 2],
            ],
        ], null, '203.0.113.11', 'Test'));
    } catch (CouponException) {
        $noneEligibleThrew = true;
    }
    $assert('ORD-11: Multi-item order with zero eligible items throws CouponException', $noneEligibleThrew);

    // Odd percentage rounding (15% of 1,550,000 = 232,500 -> roundVND = 233,000) keeps SUM(line_total) == total
    $couponRepo->create([
        'code'      => 'ODD15',
        'type'      => 'percentage',
        'value'     => 15,
        'is_active' => 1,
    ]);
    $oddOrder = $orderService->create(OrderRequest::fromArray([
        'customer'    => ['phone' => '0902000003', 'name' => 'Khách Odd', 'email' => 'odd@test.vn'],
        'source'      => 'website',
        'coupon_code' => 'ODD15',
        'items'       => [[
            'room_id' => $roomOdd, 'booking_type' => 'room',
            'checkin' => '2026-12-01', 'checkout' => '2026-12-02', 'adults' => 2,
        ]],
    ], null, '203.0.113.12', 'Test'));
    $assert('ORD-11: Fractional-thousand coupon discount is roundVND-aligned so SUM(line_total) == total',
        (int) $oddOrder['discount'] === 233_000
        && (int) $oddOrder['total'] === 1_317_000
        && (int) $oddOrder['items'][0]['line_total'] === 1_317_000
    );

    // =========================================================================
    // 3. PRC-2: Per-email coupon limit (normalization, empty email, atomic lock, exclude cancelled/draft)
    // =========================================================================
    $perEmailCoupon = $couponRepo->create([
        'code'                 => 'EMAIL1',
        'type'                 => 'fixed',
        'value'                => 100_000,
        'usage_limit'          => null, // unlimited total, 1 per user
        'usage_limit_per_user' => 1,
        'is_active'            => 1,
    ]);
    $perEmailId = (int) $perEmailCoupon['id'];

    $emptyEmailCheck = $couponService->validate('EMAIL1', 1_500_000, $hotelA, $roomA, 'room', '   ');
    $assert('PRC-2: validate with empty email on per-user coupon is invalid ("Mã yêu cầu email")',
        $emptyEmailCheck['valid'] === false
        && in_array('Mã yêu cầu email', $emptyEmailCheck['messages'], true)
    );

    // Direct sequential recordUsage calls with mixed-case/whitespace email -> locks coupon row & blocks second call
    $dummyOrder1 = $orderRepo->create([
        'code' => 'VIE-EM-1', 'customer_phone' => '0903000001', 'customer_name' => 'A',
        'source' => 'website', 'total' => 1_400_000, 'status' => 'pending',
    ]);
    $dummyOrder2 = $orderRepo->create([
        'code' => 'VIE-EM-2', 'customer_phone' => '0903000001', 'customer_name' => 'A',
        'source' => 'website', 'total' => 1_400_000, 'status' => 'pending',
    ]);
    $wpdb->forUpdateLogs = [];
    $couponService->recordUsage($perEmailId, (int) $dummyOrder1['id'], '  Alice@Example.COM  ', 100_000);
    $assert('PRC-2: recordUsage acquires SELECT ... FOR UPDATE on vie_coupon and stores lowercase email',
        count($wpdb->forUpdateLogs) === 2
        && str_contains($wpdb->forUpdateLogs[0], 'wp_vie_coupon')
        // per-email recount is a locking read (sees concurrent commits under REPEATABLE READ)
        && str_contains($wpdb->forUpdateLogs[1], 'wp_vie_coupon_usage')
        && ($usageRepo->findByOrderId((int) $dummyOrder1['id'])[0]['user_email'] ?? '') === 'alice@example.com'
    );

    $secondSameEmailThrew = false;
    try {
        $couponService->recordUsage($perEmailId, (int) $dummyOrder2['id'], 'alice@example.com', 100_000);
    } catch (CouponException) {
        $secondSameEmailThrew = true;
    }
    $assert('PRC-2: second recordUsage with normalized-equivalent email throws CouponException', $secondSameEmailThrew);

    // Even if a legacy cancelled/draft order still had an unreleased row in vie_coupon_usage, countUsageForEmail ignores it
    $wpdb->update('wp_vie_order', ['status' => 'cancelled'], ['id' => (int) $dummyOrder1['id']]);
    $assert('PRC-2: countUsageForEmail excludes cancelled/no_show/draft orders',
        $couponService->countUsageForEmail($perEmailId, 'ALICE@EXAMPLE.COM') === 0
    );

    // =========================================================================
    // 4. PRC-3 & PRC-12: sales_only + null-context restrictions + room->hotel resolution
    // =========================================================================
    $couponRepo->create([
        'code'        => 'SALESVIP',
        'type'        => 'fixed',
        'value'       => 300_000,
        'sales_only'  => 1,
        'is_active'   => 1,
    ]);

    // Anonymous public validate -> rejected
    CouponFixesTestState::$currentUserId = 0;
    CouponFixesTestState::$transients = [];
    $_SERVER['REMOTE_ADDR'] = '198.51.100.77';
    $valPubReq = new WP_REST_Request('POST', '/coupons/validate');
    $valPubReq->set_json_params(['code' => 'SALESVIP', 'order_subtotal' => 1_500_000, 'room_id' => $roomA, 'booking_type' => 'room']);
    $valPubResp = CouponActionController::validateCoupon($valPubReq);
    $valPubData = $valPubResp->get_data()['data'];
    $assert('PRC-3: public /coupons/validate rejects sales_only coupon',
        $valPubData['valid'] === false
        && in_array('Mã chỉ dành cho kênh sales', $valPubData['messages'], true)
        && $valPubData['coupon'] === null
    );

    // PublicOrderController::create rejects sales_only EVEN IF current_user_id is an admin
    CouponFixesTestState::$currentUserId = 1;
    CouponFixesTestState::$transients = [];
    $pubOrderReq = new WP_REST_Request('POST', '/public/orders');
    $pubOrderReq->set_json_params([
        'customer'    => ['phone' => '0904000001', 'name' => 'Khách Web', 'email' => 'web@test.vn'],
        'coupon_code' => 'SALESVIP',
        'items'       => [[
            'room_id' => $roomA, 'booking_type' => 'room',
            'checkin' => '2026-12-01', 'checkout' => '2026-12-02', 'adults' => 2,
        ]],
    ]);
    $pubOrderResp = PublicOrderController::create($pubOrderReq);
    $assert('PRC-3: PublicOrderController::create rejects sales_only coupon (422)',
        $pubOrderResp->get_status() === 422
        && ($pubOrderResp->get_data()['errors'][0]['code'] ?? '') === 'coupon_invalid'
    );

    // Staff OrderController::store accepts sales_only coupon
    $staffOrderReq = new WP_REST_Request('POST', '/orders');
    $staffOrderReq->set_json_params([
        'customer'    => ['phone' => '0904000002', 'name' => 'Khách Sales', 'email' => 'sales@test.vn'],
        'source'      => 'phone',
        'coupon_code' => 'SALESVIP',
        'items'       => [[
            'room_id' => $roomA, 'booking_type' => 'room',
            'checkin' => '2026-12-01', 'checkout' => '2026-12-02', 'adults' => 2,
        ]],
    ]);
    $staffOrderResp = OrderController::store($staffOrderReq);
    $assert('PRC-3: Staff OrderController::store accepts sales_only coupon (201)',
        $staffOrderResp->get_status() === 201
        && (int) ($staffOrderResp->get_data()['data']['discount'] ?? 0) === 300_000
    );

    // Hotel-restricted coupon on /coupons/validate: room_id only resolves hotel_id; null context fails!
    CouponFixesTestState::$currentUserId = 0;
    CouponFixesTestState::$transients = [];
    $valNoCtx = new WP_REST_Request('POST', '/coupons/validate');
    $valNoCtx->set_json_params(['code' => 'HOTELA10', 'order_subtotal' => 3_500_000]);
    $assert('PRC-3: hotel-restricted coupon with null context fails validation',
        CouponActionController::validateCoupon($valNoCtx)->get_data()['data']['valid'] === false
    );

    $valRoomB = new WP_REST_Request('POST', '/coupons/validate');
    $valRoomB->set_json_params(['code' => 'HOTELA10', 'order_subtotal' => 3_500_000, 'room_id' => $roomB, 'booking_type' => 'room']);
    $assert('PRC-3: hotel-restricted coupon with room_id of Hotel B resolves hotel and rejects',
        CouponActionController::validateCoupon($valRoomB)->get_data()['data']['valid'] === false
    );

    $valRoomA = new WP_REST_Request('POST', '/coupons/validate');
    $valRoomA->set_json_params(['code' => 'HOTELA10', 'order_subtotal' => 3_500_000, 'room_id' => $roomA, 'booking_type' => 'room']);
    $valRoomAData = CouponActionController::validateCoupon($valRoomA)->get_data()['data'];
    $assert('PRC-3/PRC-12: hotel-restricted coupon with room_id of Hotel A succeeds and strips internal coupon fields',
        $valRoomAData['valid'] === true
        && !array_key_exists('used_count', $valRoomAData['coupon'])
        && !array_key_exists('hotel_ids', $valRoomAData['coupon'])
    );

    // =========================================================================
    // 5. PRC-9 backend + AUTH-17 + AUTH-1: Coupon CRUD / Bulk validation
    // =========================================================================
    CouponFixesTestState::$currentUserId = 1;

    // Percentage 0 and 150 -> 422
    foreach ([0, 150] as $badPct) {
        $reqBadPct = new WP_REST_Request('POST', '/coupons');
        $reqBadPct->set_json_params(['code' => 'BADPCT' . $badPct, 'type' => 'percentage', 'value' => $badPct]);
        $assert("PRC-9/AUTH-17: POST /coupons rejects percentage value={$badPct} (422)",
            CouponController::store($reqBadPct)->get_status() === 422
        );
    }

    // valid_to < valid_from -> 422
    $reqBadDates = new WP_REST_Request('POST', '/coupons');
    $reqBadDates->set_json_params([
        'code'       => 'BADDATE',
        'type'       => 'fixed',
        'value'      => 100_000,
        'valid_from' => '2026-12-10 00:00:00',
        'valid_to'   => '2026-12-01 00:00:00',
    ]);
    $assert('PRC-9/AUTH-17: POST /coupons rejects valid_to < valid_from (422)',
        CouponController::store($reqBadDates)->get_status() === 422
    );

    // Valid create ignores client created_by and sets current user (1)
    $reqGoodCoupon = new WP_REST_Request('POST', '/coupons');
    $reqGoodCoupon->set_json_params([
        'code'       => 'CLEANCREATE',
        'type'       => 'percentage',
        'value'      => 20,
        'valid_from' => '2026-11-01 00:00:00',
        'valid_to'   => '2026-12-31 23:59:59',
        'created_by' => 999,
    ]);
    $respGoodCoupon = CouponController::store($reqGoodCoupon);
    $goodCouponId   = (int) ($respGoodCoupon->get_data()['data']['id'] ?? 0);
    $assert('AUTH-17: POST /coupons ignores spoofed created_by and sets current user id (1)',
        $respGoodCoupon->get_status() === 201
        && (int) ($respGoodCoupon->get_data()['data']['created_by'] ?? 0) === 1
    );

    // Simulate used_count = 5, then update usage_limit = 3 -> 422 (max_uses < used)
    $wpdb->update('wp_vie_coupon', ['used_count' => 5], ['id' => $goodCouponId]);
    $reqTooLowMax = new WP_REST_Request('PUT', "/coupons/{$goodCouponId}");
    $reqTooLowMax->set_param('id', $goodCouponId);
    $reqTooLowMax->set_json_params(['usage_limit' => 3]);
    $assert('PRC-9: PUT /coupons/{id} rejects usage_limit < used_count (422)',
        CouponController::update($reqTooLowMax)->get_status() === 422
    );

    // AUTH-1: Sending null for NOT NULL fields on PUT omits them (does not write NULL), while "" for nullable clears to null
    $wpdb->update('wp_vie_coupon', ['used_count' => 0], ['id' => $goodCouponId]);
    $reqAuth1 = new WP_REST_Request('PUT', "/coupons/{$goodCouponId}");
    $reqAuth1->set_param('id', $goodCouponId);
    $reqAuth1->set_json_params([
        'is_active'  => null,
        'sales_only' => null,
        'min_order'  => null,
        'valid_to'   => '',
    ]);
    $respAuth1 = CouponController::update($reqAuth1);
    $assert('AUTH-1: PUT /coupons/{id} ignores null on NOT NULL columns and clears nullable valid_to="" to null',
        $respAuth1->get_status() === 200
        && $respAuth1->get_data()['data']['is_active'] === true
        && $respAuth1->get_data()['data']['valid_to'] === null
    );

    // AUTH-1 on CouponBulkValidation: template.is_active = null keeps default '1' instead of turning into '0'
    $bulkReq = new WP_REST_Request('POST', '/coupons/bulk-generate');
    $bulkReq->set_json_params([
        'quantity'      => 2,
        'prefix'        => 'BLK',
        'random_length' => 6,
        'template'      => [
            'type'      => 'percentage',
            'value'     => 10,
            'is_active' => null,
        ],
    ]);
    $bulkResp = CouponBulkController::generate($bulkReq);
    $assert('AUTH-1: bulk-generate with template.is_active=null defaults to active=true',
        $bulkResp->get_status() === 201
        && ($bulkResp->get_data()['data']['coupons'][0]['is_active'] ?? false) === true
    );

    $vEmptyNotNull = Validator::validate(['min_order' => '', 'is_active' => ''], CouponValidation::updateRules($goodCouponId));
    $assert('AUTH-1: empty string on NOT NULL coupon fields rejected by Validator (422)',
        $vEmptyNotNull->fails() && count($vEmptyNotNull->errors()) === 2
    );
    $assert('PRC-9: CouponBulkValidation::crossValidate rejects percentage=0',
        CouponBulkValidation::crossValidate([
            'quantity' => 5, 'prefix' => 'A', 'suffix' => '', 'random_length' => 6,
            'template' => ['type' => 'percentage', 'value' => 0],
        ]) !== []
    );

    // =========================================================================
    // 6. PRC-10: CouponController::destroy blocks referenced coupons with 409, deletes unused with 204
    // =========================================================================
    // LIMIT1 has used_count = 0 now, BUT is still referenced by cancelled/no_show orders in vie_order.coupon_id!
    $delRefReq = new WP_REST_Request('DELETE', "/coupons/{$limit1Id}");
    $delRefReq->set_param('id', $limit1Id);
    $delRefResp = CouponController::destroy($delRefReq);
    $assert('PRC-10: DELETE /coupons/{id} referenced by orders returns 409 coupon_in_use and keeps coupon',
        $delRefResp->get_status() === 409
        && ($delRefResp->get_data()['errors'][0]['code'] ?? '') === 'coupon_in_use'
        && $couponRepo->find($limit1Id) !== null
    );

    // CLEANCREATE is unreferenced -> 204 deleted
    $delUnusedReq = new WP_REST_Request('DELETE', "/coupons/{$goodCouponId}");
    $delUnusedReq->set_param('id', $goodCouponId);
    $delUnusedResp = CouponController::destroy($delUnusedReq);
    $assert('PRC-10: DELETE /coupons/{id} unreferenced returns 204 and deletes row',
        $delUnusedResp->get_status() === 204
        && $couponRepo->find($goodCouponId) === null
    );

    echo "\n--- Coupon fixes: {$pass} passed, {$fail} failed ---\n";
    exit($fail === 0 ? 0 : 1);
}
