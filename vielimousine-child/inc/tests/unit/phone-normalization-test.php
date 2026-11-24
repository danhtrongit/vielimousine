<?php
declare(strict_types=1);

/**
 * Unit tests for NEW-1 (CHECK-ORDER.md):
 * - Normalization equivalence on CustomerRepository::normalizePhone, findByPhone, findOrCreateByPhone
 * - Normalization equivalence on OrderLookupController::lookup and PublicOrderController::checkout against legacy +84/84/spaced DB rows
 * - One-shot idempotent migration in SchemaManager (vie_normalize_phones_v1) normalizing vie_customer.phone and vie_order.customer_phone without auto-merging duplicates, logging conflicts
 */

namespace {
    const ARRAY_A = 'ARRAY_A';
    const DB_NAME = 'vielimousine_phone_test';

    if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
        echo "--- Phone normalization & migration: SKIP (pdo_sqlite unavailable) ---\n";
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

    final class PhoneNormTestEnv
    {
        /** @var array<string, mixed> */
        public static array $options = [];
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
        return 'phone-norm-uuid';
    }

    function wp_date(string $format): string
    {
        unset($format);
        return '2026-11-24T15:00:00+07:00';
    }

    function current_time(string $type): string
    {
        unset($type);
        return '2026-11-24 15:00:00';
    }

    function get_current_user_id(): int
    {
        return 0;
    }

    function wp_json_encode(mixed $value, int $flags = 0): string|false
    {
        return json_encode($value, $flags | JSON_UNESCAPED_UNICODE);
    }

    function get_option(string $key, mixed $default = false): mixed
    {
        return array_key_exists($key, PhoneNormTestEnv::$options)
            ? PhoneNormTestEnv::$options[$key]
            : $default;
    }

    function update_option(string $key, mixed $value, bool $autoload = true): bool
    {
        unset($autoload);
        PhoneNormTestEnv::$options[$key] = $value;
        return true;
    }

    function delete_option(string $key): bool
    {
        unset(PhoneNormTestEnv::$options[$key]);
        return true;
    }

    function get_transient(string $key): mixed
    {
        return PhoneNormTestEnv::$transients[$key] ?? false;
    }

    function set_transient(string $key, mixed $val, int $exp = 0): bool
    {
        unset($exp);
        PhoneNormTestEnv::$transients[$key] = $val;
        return true;
    }

    function dbDelta(string $sql): array
    {
        unset($sql);
        return [];
    }

    class wpdb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public int $rows_affected = 0;
        public int $migrationQueryCount = 0;
        /** @var array<string, true> */
        public array $installedTables = [];

        public function __construct(public readonly \PDO $pdo)
        {
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        }

        public function get_charset_collate(): string
        {
            return 'DEFAULT CHARACTER SET utf8mb4';
        }

        public function esc_like(string $text): string
        {
            return addcslashes($text, '_%\\');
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

        public function query(string $sql): int|false
        {
            $this->last_error = '';
            $this->migrationQueryCount++;
            try {
                $this->rows_affected = (int) $this->pdo->exec($sql);
                return $this->rows_affected;
            } catch (\Throwable $e) {
                $this->last_error = $e->getMessage();
                return false;
            }
        }

        public function get_col(string $sql): array
        {
            $this->last_error = '';
            if (str_starts_with(strtoupper(trim($sql)), 'SHOW TABLES LIKE')) {
                return array_keys($this->installedTables);
            }
            $rows = $this->get_results($sql);
            return array_map(static fn(array $r): mixed => array_values($r)[0] ?? null, $rows);
        }

        public function get_row(string $sql, string $output = ARRAY_A): ?array
        {
            unset($output);
            $rows = $this->get_results($sql);
            return $rows[0] ?? null;
        }

        public function get_var(string $sql): mixed
        {
            $rows = $this->get_results($sql);
            return $rows === [] ? null : (array_values($rows[0])[0] ?? null);
        }

        public function get_results(string $sql, string $output = ARRAY_A): array
        {
            unset($output);
            $this->last_error = '';
            $this->migrationQueryCount++;
            $stmt = $this->pdo->query($sql);
            return $stmt === false ? [] : $stmt->fetchAll();
        }
    }

    use Vie\Container;
    use Vie\Http\Controllers\OrderLookupController;
    use Vie\Http\Controllers\PublicOrderController;
    use Vie\Repository\CustomerRepository;
    use Vie\Repository\HotelRepository;
    use Vie\Repository\OrderItemRepository;
    use Vie\Repository\OrderRepository;
    use Vie\Repository\RoomRepository;
    use Vie\Schema\SchemaManager;
    use Vie\Service\Payment\BankTransferInstructions;
    use Vie\Service\Settings\InvoiceSettings;

    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec("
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
            source TEXT NOT NULL DEFAULT 'website',
            checkin TEXT DEFAULT '2026-12-10',
            checkout TEXT DEFAULT '2026-12-12',
            nights INTEGER DEFAULT 2,
            adults INTEGER NOT NULL DEFAULT 2,
            children INTEGER NOT NULL DEFAULT 0,
            subtotal REAL NOT NULL DEFAULT 2000000,
            discount REAL NOT NULL DEFAULT 0,
            tax REAL NOT NULL DEFAULT 0,
            total REAL NOT NULL DEFAULT 2000000,
            cost_total REAL NOT NULL DEFAULT 0,
            profit_total REAL NOT NULL DEFAULT 2000000,
            currency TEXT NOT NULL DEFAULT 'VND',
            booking_quote_id INTEGER DEFAULT NULL,
            payment_status TEXT NOT NULL DEFAULT 'pending',
            paid_amount REAL NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'pending',
            draft_payload TEXT DEFAULT NULL,
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_order_item (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            hotel_id INTEGER NOT NULL DEFAULT 1,
            room_id INTEGER NOT NULL DEFAULT 1,
            name TEXT NOT NULL DEFAULT 'Deluxe',
            booking_type TEXT NOT NULL DEFAULT 'room',
            unit_label TEXT NOT NULL DEFAULT 'phòng',
            quantity INTEGER NOT NULL DEFAULT 1,
            checkin TEXT NOT NULL DEFAULT '2026-12-10',
            checkout TEXT NOT NULL DEFAULT '2026-12-12',
            nights INTEGER NOT NULL DEFAULT 2,
            adults INTEGER NOT NULL DEFAULT 2,
            children INTEGER NOT NULL DEFAULT 0,
            line_total REAL NOT NULL DEFAULT 2000000,
            pricing_snapshot TEXT NOT NULL DEFAULT '{}',
            status TEXT NOT NULL DEFAULT 'active',
            created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_vie_hotel (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL);
        CREATE TABLE wp_vie_room (id INTEGER PRIMARY KEY AUTOINCREMENT, hotel_id INTEGER NOT NULL, name TEXT NOT NULL);
    ");

    $wpdb = new wpdb($pdo);
    $GLOBALS['wpdb'] = $wpdb;

    $schemas = (new \ReflectionClass(SchemaManager::class))->getReflectionConstant('SCHEMAS')->getValue();
    $versions = [];
    foreach ($schemas as $tbl => $cls) {
        $versions[$tbl] = $cls::VERSION;
        $wpdb->installedTables['wp_' . $tbl] = true;
    }
    $wpdb->installedTables['wp_vie_booking_quote_payment_receipt'] = true;

    PhoneNormTestEnv::$options = [
        'vie_schema_versions' => $versions,
        'vie_drop_product_code_v1' => 'done',
        'vie_backfill_customer_booking_count_v1' => 'done',
        'vie_order_draft_columns_v1' => 'done',
        'vie_booking_quote_customer_id_v1' => 'done',
        'vie_order_booking_quote_id_v1' => 'done',
        'vie_invoice_settings' => [
            'bank_name'    => 'Vietcombank',
            'bank_code'    => 'VCB',
            'bank_account' => '0123456789',
            'bank_holder'  => 'VIE LIMOUSINE',
        ],
    ];

    $customerRepo = new CustomerRepository();
    $orderRepo    = new OrderRepository();
    $itemRepo     = new OrderItemRepository();
    $roomRepo     = new RoomRepository();
    $hotelRepo    = new HotelRepository();

    $ref = new \ReflectionProperty(Container::class, 'instances');
    $ref->setValue(null, [
        'Vie\\Service\\Settings\\AuthSettings' => new class {
            public function trustedProxies(): array { return []; }
        },
        CustomerRepository::class         => $customerRepo,
        OrderRepository::class            => $orderRepo,
        OrderItemRepository::class        => $itemRepo,
        RoomRepository::class             => $roomRepo,
        HotelRepository::class            => $hotelRepo,
        BankTransferInstructions::class   => new BankTransferInstructions(new InvoiceSettings()),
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

    // =========================================================================
    // 1. Normalization equivalence unit checks
    // =========================================================================
    $equivalentVn = [
        '0901234567',
        '090 123 4567',
        '090-123-4567',
        '(090) 123.4567',
        '+84901234567',
        '+84 90 123 4567',
        '84901234567',
        '84-90-123-4567',
    ];
    $allNormalizedToCanonical = true;
    foreach ($equivalentVn as $variant) {
        if (CustomerRepository::normalizePhone($variant) !== '0901234567') {
            $allNormalizedToCanonical = false;
        }
    }
    $assert('NEW-1: All 8 VN phone formats normalize identically to 0901234567', $allNormalizedToCanonical);
    $assert('NEW-1: International +65 number preserves + prefix while stripping spaces',
        CustomerRepository::normalizePhone('+65 9123 4567') === '+6591234567'
        && CustomerRepository::normalizePhone('65 9123 4567') === '6591234567'
    );

    // =========================================================================
    // 2. Pre-migration two-sided matching in findByPhone, findOrCreateByPhone, Lookup, Checkout
    // =========================================================================
    // Seed legacy customers BEFORE running migration
    $wpdb->insert('wp_vie_customer', ['phone' => '+84901111222', 'name' => 'Legacy Plus84']);
    $c1Id = $wpdb->insert_id;
    $wpdb->insert('wp_vie_customer', ['phone' => '84903333444', 'name' => 'Legacy 84 A']);
    $c2Id = $wpdb->insert_id;
    $wpdb->insert('wp_vie_customer', ['phone' => '+84 90 333 3444', 'name' => 'Legacy 84 B (Dup)']);
    $c3Id = $wpdb->insert_id;
    $wpdb->insert('wp_vie_customer', ['phone' => '0905555666', 'name' => 'Canonical Existing']);
    $c4Id = $wpdb->insert_id;
    $wpdb->insert('wp_vie_customer', ['phone' => '+84905555666', 'name' => 'Legacy Dup Of Canonical']);
    $c5Id = $wpdb->insert_id;
    $wpdb->insert('wp_vie_customer', ['phone' => '+84 98 765 4321', 'name' => 'Legacy Spaced Plus84']);
    $c6Id = $wpdb->insert_id;
    $wpdb->insert('wp_vie_customer', ['phone' => '+65 9123 4567', 'name' => 'Khách Singapore']);
    $c7Id = $wpdb->insert_id;

    // Seed legacy orders with raw +84 / 84 / spaced customer_phone
    $wpdb->insert('wp_vie_order', ['code' => 'VIE-LEG-PLUS84', 'customer_id' => $c1Id, 'customer_phone' => '+84901111222', 'customer_name' => 'Legacy Plus84']);
    $o1Id = $wpdb->insert_id;
    $wpdb->insert('wp_vie_order', ['code' => 'VIE-LEG-SPACED', 'customer_id' => $c6Id, 'customer_phone' => '+84 98 765 4321', 'customer_name' => 'Legacy Spaced']);
    $o2Id = $wpdb->insert_id;
    $wpdb->insert('wp_vie_order', ['code' => 'VIE-LEG-84RAW', 'customer_id' => $c2Id, 'customer_phone' => '84903333444', 'customer_name' => 'Legacy 84']);
    $o3Id = $wpdb->insert_id;

    // Two-sided findByPhone BEFORE migration
    $assert('NEW-1(a): findByPhone("0901111222") matches legacy "+84901111222" customer',
        (int) ($customerRepo->findByPhone('0901111222')['id'] ?? 0) === $c1Id
    );
    $assert('NEW-1(a): findByPhone("0987654321") matches legacy spaced "+84 98 765 4321" customer',
        (int) ($customerRepo->findByPhone('0987654321')['id'] ?? 0) === $c6Id
    );
    $assert('NEW-1(a): findByPhone prefers canonical 0xxx row when both 0xxx and +84xxx exist',
        (int) ($customerRepo->findByPhone('+84 90 555 5666')['id'] ?? 0) === $c4Id
    );
    $reused = $customerRepo->findOrCreateByPhone('090 111 1222', ['name' => 'New Name', 'email' => 'c1@test.vn']);
    $assert('NEW-1(a): findOrCreateByPhone reuses legacy +84 customer instead of creating duplicate',
        (int) $reused['id'] === $c1Id
        && (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_vie_customer') === 7
    );

    // Two-sided OrderLookupController & PublicOrderController::checkout BEFORE migration
    $_SERVER['REMOTE_ADDR'] = '203.0.113.99';
    PhoneNormTestEnv::$transients = [];
    $lk1 = new WP_REST_Request('GET', '/orders/lookup');
    $lk1->set_param('code', 'VIE-LEG-PLUS84');
    $lk1->set_param('phone', '0901111222');
    $assert('NEW-1(a): OrderLookupController matches 0901111222 against legacy +84901111222 order (200)',
        OrderLookupController::lookup($lk1)->get_status() === 200
    );

    PhoneNormTestEnv::$transients = [];
    $lk2 = new WP_REST_Request('GET', '/orders/lookup');
    $lk2->set_param('code', 'VIE-LEG-SPACED');
    $lk2->set_param('phone', '0987654321');
    $assert('NEW-1(a): OrderLookupController matches 0987654321 against legacy "+84 98 765 4321" order (200)',
        OrderLookupController::lookup($lk2)->get_status() === 200
    );

    PhoneNormTestEnv::$transients = [];
    $coReq = new WP_REST_Request('POST', '/public/orders/checkout');
    $coReq->set_json_params(['code' => 'VIE-LEG-84RAW', 'phone' => '090 333 3444']);
    $assert('NEW-1(a): PublicOrderController::checkout matches 090 333 3444 against legacy 84903333444 order (200)',
        PublicOrderController::checkout($coReq)->get_status() === 200
    );

    // =========================================================================
    // 3. One-shot idempotent SchemaManager migration (vie_normalize_phones_v1)
    // =========================================================================
    $logFile = tempnam(sys_get_temp_dir(), 'vie-phone-mig-');
    $prevLog = ini_set('error_log', (string) $logFile);

    SchemaManager::reset();
    SchemaManager::install();

    if ($prevLog !== false) {
        ini_set('error_log', $prevLog);
    }
    $migLog = is_string($logFile) && is_file($logFile) ? (string) file_get_contents($logFile) : '';
    if (is_string($logFile) && is_file($logFile)) {
        @unlink($logFile);
    }

    $assert('NEW-1(b): Migration sets vie_normalize_phones_v1 = done',
        get_option('vie_normalize_phones_v1') === 'done'
    );
    $assert('NEW-1(b): Unique legacy customers normalized in DB (+84/84/spaced/+65)',
        $customerRepo->find($c1Id)['phone'] === '0901111222'
        && $customerRepo->find($c2Id)['phone'] === '0903333444'
        && $customerRepo->find($c6Id)['phone'] === '0987654321'
        && $customerRepo->find($c7Id)['phone'] === '+6591234567'
    );
    $assert('NEW-1(b): Duplicate customers are NOT auto-merged (all 7 rows preserved, conflicts left untouched)',
        (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_vie_customer') === 7
        && $customerRepo->find($c3Id)['phone'] === '+84 90 333 3444'
        && $customerRepo->find($c4Id)['phone'] === '0905555666'
        && $customerRepo->find($c5Id)['phone'] === '+84905555666'
    );
    $assert('NEW-1(b): Duplicate customer conflicts logged via error_log',
        str_contains($migLog, "customer #{$c3Id}")
        && str_contains($migLog, "customer #{$c5Id}")
    );
    $assert('NEW-1(b): All legacy vie_order.customer_phone rows normalized to 0xxx',
        $orderRepo->find($o1Id)['customer_phone'] === '0901111222'
        && $orderRepo->find($o2Id)['customer_phone'] === '0987654321'
        && $orderRepo->find($o3Id)['customer_phone'] === '0903333444'
    );

    // Option-flag guard: second install performs 0 migration queries
    $wpdb->migrationQueryCount = 0;
    SchemaManager::reset();
    SchemaManager::install();
    $assert('NEW-1(b): Option-flag guard skips phone migration on subsequent SchemaManager::install()',
        $wpdb->migrationQueryCount === 0
    );

    // Idempotency even if option flag is cleared and migration runs again
    delete_option('vie_normalize_phones_v1');
    $logFile2 = tempnam(sys_get_temp_dir(), 'vie-phone-mig2-');
    $prevLog2 = ini_set('error_log', (string) $logFile2);
    SchemaManager::reset();
    SchemaManager::install();
    if ($prevLog2 !== false) {
        ini_set('error_log', $prevLog2);
    }
    if (is_string($logFile2) && is_file($logFile2)) {
        @unlink($logFile2);
    }
    $assert('NEW-1(b): Re-running migration after clearing option is idempotent and preserves all rows',
        get_option('vie_normalize_phones_v1') === 'done'
        && (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_vie_customer') === 7
        && $customerRepo->find($c1Id)['phone'] === '0901111222'
    );

    echo "\n--- Phone normalization & migration: {$pass} passed, {$fail} failed ---\n";
    exit($fail === 0 ? 0 : 1);
}
