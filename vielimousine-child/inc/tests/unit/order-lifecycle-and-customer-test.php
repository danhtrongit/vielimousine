<?php
declare(strict_types=1);

/**
 * SQLite-backed unit tests for ORD-1, ORD-14, PAY-9, and PAY-14:
 * - OrderService::create saves unit_label='phòng' (PAY-14) and decrements stock
 * - OrderService::transition(pending -> no_show) restores stock, marks items no_show, and recomputes booking_count (ORD-1)
 * - NoShowSweep skips 0-VND / paid orders (PAY-9) and restores only future/today stock for unpaid past-checkin orders (ORD-1)
 * - CustomerRepository::normalizePhone (+84 canonicalization) & CustomerController phone normalization + 409 customer_in_use on destroy (ORD-14)
 */

namespace {
    const ARRAY_A = 'ARRAY_A';

    if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
        echo "--- Order lifecycle & customer: SKIP (pdo_sqlite unavailable) ---\n";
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

    final class OrderLifecycleTestClock
    {
        public static string $today = '2026-11-24';
        public static string $mysqlNow = '2026-11-24 14:00:00';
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

        public function __construct(string $method = 'GET', string $route = '')
        {
        }

        public function set_param(string $key, mixed $val): void
        {
            $this->params[$key] = $val;
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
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
        return 'lifecycle-uuid';
    }

    function wp_date(string $format): string
    {
        if ($format === 'Y-m-d') {
            return OrderLifecycleTestClock::$today;
        }
        if ($format === 'ymd') {
            return str_replace('-', '', substr(OrderLifecycleTestClock::$today, 2));
        }
        return OrderLifecycleTestClock::$today . 'T14:00:00+07:00';
    }

    function current_time(string $type): string
    {
        return OrderLifecycleTestClock::$mysqlNow;
    }

    function get_current_user_id(): int
    {
        return 1;
    }

    function user_can(int $userId, string $cap): bool
    {
        return true;
    }

    function current_user_can(string $cap): bool
    {
        return true;
    }

    function is_email(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    function wp_json_encode(mixed $value, int $flags = 0): string|false
    {
        return json_encode($value, $flags | JSON_UNESCAPED_UNICODE);
    }

    function get_option(string $key, mixed $default = false): mixed
    {
        return $default;
    }

    $GLOBALS['lifecycle_fired_hooks'] = [];
    function do_action(string $hook, mixed ...$args): void
    {
        $GLOBALS['lifecycle_fired_hooks'][] = [$hook, $args];
    }

    final class OrderLifecycleSqliteWpdb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public int $rows_affected = 0;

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
                function (array $match) use (&$index, $values): string {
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

        public function delete(string $table, array $where, array|string|null $whereFormat = null): int|false
        {
            unset($whereFormat);
            $preds = [];
            $vals = [];
            foreach ($where as $col => $val) {
                $preds[] = "{$col} = %s";
                $vals[] = $val;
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
            $sql = $this->translateSql($sql);
            $this->rows_affected = (int) $this->pdo->exec($sql);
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

        public function get_col(string $sql): array
        {
            $rows = $this->select($sql);
            return array_map(static fn(array $r): mixed => array_values($r)[0] ?? null, $rows);
        }

        private function select(string $sql): array
        {
            $stmt = $this->pdo->query($this->translateSql($sql));
            return $stmt === false ? [] : $stmt->fetchAll();
        }

        private function translateSql(string $sql): string
        {
            $sql = preg_replace('/\s+FOR\s+UPDATE\s*$/i', '', trim($sql)) ?? trim($sql);
            $sql = preg_replace('/GROUP_CONCAT\(DISTINCT\s+([a-zA-Z0-9_.]+)\s+ORDER\s+BY[^)]+\)/i', 'GROUP_CONCAT(DISTINCT $1)', $sql) ?? $sql;
            $sql = str_ireplace('SUBSTRING(', 'SUBSTR(', $sql);
            return $sql;
        }
    }

    use Vie\Container;
    use Vie\Cron\NoShowSweep;
    use Vie\DTO\OrderRequest;
    use Vie\Http\Controllers\CustomerController;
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
    use Vie\Service\Coupon\CouponService;
    use Vie\Service\Order\OrderCodeGenerator;
    use Vie\Service\Order\OrderService;
    use Vie\Service\Order\OrderStateMachine;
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
            default_ticket_price REAL NOT NULL DEFAULT 0,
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
            base_price REAL NOT NULL DEFAULT 1000000,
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
            price REAL NOT NULL DEFAULT 1000000,
            stock INTEGER NOT NULL DEFAULT 0,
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
            ticket_price REAL NOT NULL DEFAULT 0,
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
            adults INTEGER NOT NULL DEFAULT 1,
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
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_coupon_usage (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            coupon_id INTEGER NOT NULL,
            order_id INTEGER NOT NULL,
            user_email TEXT DEFAULT NULL,
            discount REAL NOT NULL DEFAULT 0,
            created_at TEXT, updated_at TEXT
        );
    ");

    $wpdb = new OrderLifecycleSqliteWpdb($pdo);
    $GLOBALS['wpdb'] = $wpdb;

    $orderRepo          = new OrderRepository();
    $itemRepo           = new OrderItemRepository();
    $customerRepo       = new CustomerRepository();
    $roomRepo           = new RoomRepository();
    $hotelRepo          = new HotelRepository();
    $roomPriceRepo      = new RoomPriceRepository();
    $surchargeRepo      = new SurchargeRepository();
    $surchargePriceRepo = new SurchargePriceRepository();
    $ticketPriceRepo    = new TicketPriceRepository();
    $paymentRepo        = new PaymentLogRepository();
    $activityRepo       = new ActivityLogRepository();
    $couponRepo         = new CouponRepository();
    $couponUsageRepo    = new CouponUsageRepository();

    $priceCalc     = new PriceCalculator($roomRepo, $hotelRepo, $roomPriceRepo, $surchargeRepo, $surchargePriceRepo, $ticketPriceRepo);
    $couponService = new CouponService($couponRepo, $couponUsageRepo);
    $codeGen       = new OrderCodeGenerator($orderRepo);
    $stateMachine  = new OrderStateMachine();
    $paymentLedger = new PaymentLedger($orderRepo, $paymentRepo, $activityRepo, new SepaySettings());

    $orderService = new OrderService(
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
        $codeGen,
        $stateMachine,
        $paymentLedger,
    );

    $ref = new \ReflectionProperty(Container::class, 'instances');
    $ref->setValue(null, [
        OrderRepository::class       => $orderRepo,
        OrderItemRepository::class   => $itemRepo,
        CustomerRepository::class    => $customerRepo,
        ActivityLogRepository::class => $activityRepo,
        OrderService::class          => $orderService,
    ]);

    // Seed 1 hotel + 1 room + room prices across past & future dates
    $wpdb->insert('wp_vie_hotel', ['post_id' => 10, 'name' => 'Imperial Vũng Tàu', 'slug' => 'imperial', 'is_active' => 1]);
    $hotelId = $wpdb->insert_id;
    $wpdb->insert('wp_vie_room', [
        'hotel_id'          => $hotelId,
        'name'              => 'Deluxe Ocean',
        'included_adults'   => 2,
        'max_adults'        => 2,
        'max_children'      => 2,
        'base_price'        => 1_500_000,
        'extra_adult_price' => 0,
        'is_active'         => 1,
    ]);
    $roomId = $wpdb->insert_id;

    foreach (['2026-11-22', '2026-11-23', '2026-11-24', '2026-11-25', '2026-12-01', '2026-12-02', '2026-12-03'] as $d) {
        $wpdb->insert('wp_vie_room_price', [
            'room_id'   => $roomId,
            'date'      => $d,
            'price'     => 1_500_000,
            'stock'     => 2,
            'is_active' => 1,
        ]);
    }

    $stockOn = static fn(string $date): int => (int) $wpdb->get_var(
        $wpdb->prepare("SELECT stock FROM wp_vie_room_price WHERE room_id = %d AND date = %s", $roomId, $date)
    );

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

    // --- PAY-14 & ORD-1: Create 2 rooms x 3 nights (takes stock 2 -> 0), then transition pending -> no_show ---
    $created = $orderService->create(OrderRequest::fromArray([
        'customer' => ['phone' => '+84 91 234 5678', 'name' => 'Trần Thị B', 'email' => 'tranb@example.com'],
        'source'   => 'website',
        'items'    => [[
            'room_id'      => $roomId,
            'booking_type' => 'room',
            'checkin'      => '2026-12-01',
            'checkout'     => '2026-12-04',
            'adults'       => 4,
            'user_rooms'   => 2,
        ]],
    ], null, '203.0.113.1', 'PHPUnit'));

    $orderId    = (int) $created['id'];
    $customerId = (int) $created['customer_id'];

    $assert('PAY-14: OrderService::create stores unit_label = "phòng" and quantity = 2',
        ($created['items'][0]['unit_label'] ?? '') === 'phòng' && (int) ($created['items'][0]['quantity'] ?? 0) === 2
    );
    $assert('ORD-14: OrderService::create normalizes +84 phone to 0912345678',
        $created['customer_phone'] === '0912345678'
    );
    $assert('Create locks stock to 0 across all 3 nights',
        $stockOn('2026-12-01') === 0 && $stockOn('2026-12-02') === 0 && $stockOn('2026-12-03') === 0
    );
    $assert('Create increments customer booking_count to 1',
        (int) ($customerRepo->find($customerId)['booking_count'] ?? -1) === 1
    );

    $afterNoShow = $orderService->transition($orderId, 'no_show', 1);
    $assert('ORD-1: transition(pending -> no_show) sets order status to no_show', $afterNoShow['status'] === 'no_show');
    $assert('ORD-1: transition(pending -> no_show) restores room stock on all 3 nights',
        $stockOn('2026-12-01') === 2 && $stockOn('2026-12-02') === 2 && $stockOn('2026-12-03') === 2
    );
    $assert('ORD-1: transition(pending -> no_show) updates item status out of active (to no_show)',
        ($afterNoShow['items'][0]['status'] ?? '') === 'no_show'
    );
    $assert('ORD-1: transition(pending -> no_show) recomputes customer booking_count to 0',
        (int) ($customerRepo->find($customerId)['booking_count'] ?? -1) === 0
    );

    // --- PAY-9 & ORD-1: NoShowSweep ---
    // 1) Seed a 0-VND (100% coupon) pending order with past checkin (2026-11-22) -> must NOT become no_show
    $zeroOrder = $orderRepo->create([
        'code'           => 'VIE2611220001ZERO',
        'customer_id'    => $customerId,
        'customer_phone' => '0912345678',
        'customer_name'  => 'Trần Thị B',
        'source'         => 'website',
        'checkin'        => '2026-11-22',
        'checkout'       => '2026-11-23',
        'nights'         => 1,
        'adults'         => 2,
        'subtotal'       => 1_500_000,
        'discount'       => 1_500_000,
        'total'          => 0,
        'payment_status' => 'paid',
        'paid_amount'    => 0,
        'status'         => 'pending',
    ]);
    $zeroItem = $itemRepo->create([
        'order_id'         => (int) $zeroOrder['id'],
        'hotel_id'         => $hotelId,
        'room_id'          => $roomId,
        'name'             => 'Deluxe Ocean',
        'booking_type'     => 'room',
        'unit_label'       => 'phòng',
        'quantity'         => 1,
        'checkin'          => '2026-11-22',
        'checkout'         => '2026-11-23',
        'nights'           => 1,
        'adults'           => 2,
        'line_total'       => 0,
        'pricing_snapshot' => ['num_rooms' => 1],
        'status'           => 'active',
    ]);

    // 2) Seed an unpaid multi-night pending order spanning yesterday -> 2026-11-26 (today = 2026-11-24)
    // Simulate 1 room held on 2026-11-23, 2026-11-24, 2026-11-25 (stock goes from 2 -> 1)
    foreach (['2026-11-23', '2026-11-24', '2026-11-25'] as $d) {
        $wpdb->query($wpdb->prepare("UPDATE wp_vie_room_price SET stock = 1 WHERE room_id = %d AND date = %s", $roomId, $d));
    }
    $unpaidPast = $orderRepo->create([
        'code'           => 'VIE2611230002UNPD',
        'customer_id'    => $customerId,
        'customer_phone' => '0912345678',
        'customer_name'  => 'Trần Thị B',
        'source'         => 'website',
        'checkin'        => '2026-11-23',
        'checkout'       => '2026-11-26',
        'nights'         => 3,
        'adults'         => 2,
        'subtotal'       => 4_500_000,
        'discount'       => 0,
        'total'          => 4_500_000,
        'payment_status' => 'pending',
        'paid_amount'    => 0,
        'status'         => 'pending',
    ]);
    $unpaidPastItem = $itemRepo->create([
        'order_id'         => (int) $unpaidPast['id'],
        'hotel_id'         => $hotelId,
        'room_id'          => $roomId,
        'name'             => 'Deluxe Ocean',
        'booking_type'     => 'room',
        'unit_label'       => 'phòng',
        'quantity'         => 1,
        'checkin'          => '2026-11-23',
        'checkout'         => '2026-11-26',
        'nights'           => 3,
        'adults'           => 2,
        'line_total'       => 4_500_000,
        'pricing_snapshot' => ['num_rooms' => 1],
        'status'           => 'active',
    ]);
    $customerRepo->recomputeBookingCount($customerId);
    $assert('Before sweep: booking_count reflects 2 pending orders', (int) $customerRepo->find($customerId)['booking_count'] === 2);

    OrderLifecycleTestClock::$today = '2026-11-24';
    NoShowSweep::run();

    $zeroAfter   = $orderRepo->find((int) $zeroOrder['id']);
    $unpaidAfter = $orderRepo->find((int) $unpaidPast['id']);
    $assert('PAY-9: 0-VND (payment_status=paid) pending order stays pending after NoShowSweep', $zeroAfter['status'] === 'pending');
    $assert('PAY-9: 0-VND order item stays active', $itemRepo->find((int) $zeroItem['id'])['status'] === 'active');
    $assert('ORD-1/PAY-9: unpaid 4,500,000 order with past checkin becomes no_show', $unpaidAfter['status'] === 'no_show');
    $assert('ORD-1: NoShowSweep marks swept order item as no_show', $itemRepo->find((int) $unpaidPastItem['id'])['status'] === 'no_show');
    $assert('ORD-1: NoShowSweep leaves past-date stock untouched (2026-11-23 stays 1) and restores dates >= today (2026-11-24 & 2026-11-25 -> 2)',
        $stockOn('2026-11-23') === 1 && $stockOn('2026-11-24') === 2 && $stockOn('2026-11-25') === 2
    );
    $assert('ORD-1: NoShowSweep recomputes booking_count (only 0-VND pending order remains = 1)',
        (int) $customerRepo->find($customerId)['booking_count'] === 1
    );

    // --- ORD-14: CustomerRepository::normalizePhone & CustomerController ---
    $assert('ORD-14: normalizePhone canonicalizes +84 / 84 / spaced local numbers',
        CustomerRepository::normalizePhone('+84 90 123 4567') === '0901234567'
        && CustomerRepository::normalizePhone('84901234567') === '0901234567'
        && CustomerRepository::normalizePhone('090 123 4567') === '0901234567'
        && CustomerRepository::normalizePhone('+65 9123 4567') === '+6591234567'
    );

    $cReq1 = new WP_REST_Request('POST', '/customers');
    $cReq1->set_json_params(['phone' => '090 123 4567', 'name' => 'Khách Một']);
    $cResp1 = CustomerController::store($cReq1);
    $c1Id   = (int) ($cResp1->get_data()['data']['id'] ?? 0);
    $assert('ORD-14: POST /customers with "090 123 4567" stores normalized "0901234567" (201)',
        $cResp1->get_status() === 201 && ($cResp1->get_data()['data']['phone'] ?? '') === '0901234567'
    );

    $cReqDup1 = new WP_REST_Request('POST', '/customers');
    $cReqDup1->set_json_params(['phone' => '0901234567', 'name' => 'Khách Trùng 1']);
    $assert('ORD-14: POST /customers with "0901234567" rejected as duplicate 422 unique',
        CustomerController::store($cReqDup1)->get_status() === 422
    );

    $cReqDup2 = new WP_REST_Request('POST', '/customers');
    $cReqDup2->set_json_params(['phone' => '+84 90 123 4567', 'name' => 'Khách Trùng 2']);
    $assert('ORD-14: POST /customers with "+84 90 123 4567" rejected as duplicate 422 unique',
        CustomerController::store($cReqDup2)->get_status() === 422
    );

    $cReqBad = new WP_REST_Request('POST', '/customers');
    $cReqBad->set_json_params(['phone' => 'abc0901234567', 'name' => 'Khách Sai SĐT']);
    $assert('ORD-14: POST /customers rejects alphabetic phone input (422)',
        CustomerController::store($cReqBad)->get_status() === 422
    );

    // Update customer phone normalization
    $cUpd = new WP_REST_Request('PUT', "/customers/{$c1Id}");
    $cUpd->set_param('id', $c1Id);
    $cUpd->set_json_params(['phone' => '+84 98 765 4321']);
    $cUpdResp = CustomerController::update($cUpd);
    $assert('ORD-14: PUT /customers/{id} normalizes +84 phone to 0987654321',
        $cUpdResp->get_status() === 200 && ($cUpdResp->get_data()['data']['phone'] ?? '') === '0987654321'
    );

    // Delete customer referenced by orders -> 409 customer_in_use
    $delInUse = new WP_REST_Request('DELETE', "/customers/{$customerId}");
    $delInUse->set_param('id', $customerId);
    $delInUseResp = CustomerController::destroy($delInUse);
    $assert('ORD-14: DELETE customer with orders returns 409 customer_in_use',
        $delInUseResp->get_status() === 409
        && ($delInUseResp->get_data()['errors'][0]['code'] ?? '') === 'customer_in_use'
        && $customerRepo->find($customerId) !== null
    );

    // Delete customer without orders -> 204
    $delUnused = new WP_REST_Request('DELETE', "/customers/{$c1Id}");
    $delUnused->set_param('id', $c1Id);
    $delUnusedResp = CustomerController::destroy($delUnused);
    $assert('ORD-14: DELETE customer without orders returns 204 and deletes row',
        $delUnusedResp->get_status() === 204 && $customerRepo->find($c1Id) === null
    );

    echo "\n--- Order lifecycle & customer: {$pass} passed, {$fail} failed ---\n";
    exit($fail === 0 ? 0 : 1);
}
