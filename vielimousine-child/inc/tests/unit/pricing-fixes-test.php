<?php
declare(strict_types=1);

/**
 * Unit tests for FIX-PRICING:
 * - PRC-5: quote() enforces room/hotel is_active when requested + rejects 0 VND combo tickets
 * - PRC-7: per-room payable childIndex across multi-room quotes + requires_quote on uncovered age
 * - AUTH-13 / PRC-6: PublicRoomPriceController SQL room filter (no 500-row truncation), range/room caps, rate limit
 */

namespace {
    const ARRAY_A = 'ARRAY_A';

    final class PricingFixesTestClock
    {
        public static int $now = 10_000;
    }

    if (!class_exists('WP_REST_Response')) {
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

            public function get_headers(): array
            {
                return $this->headers;
            }
        }
    }

    if (!class_exists('WP_REST_Request')) {
        final class WP_REST_Request
        {
            private array $params = [];

            public function __construct(string $method = 'GET', string $route = '')
            {
            }

            public function set_param(string $key, mixed $value): void
            {
                $this->params[$key] = $value;
            }

            public function get_param(string $key): mixed
            {
                return $this->params[$key] ?? null;
            }
        }
    }

    if (!function_exists('current_time')) {
        function current_time(string $type): string
        {
            return '2026-10-01 10:00:00';
        }
    }
    if (!function_exists('wp_timezone')) {
        function wp_timezone(): \DateTimeZone
        {
            return new \DateTimeZone('Asia/Ho_Chi_Minh');
        }
    }
    if (!function_exists('sanitize_title')) {
        function sanitize_title(string $value): string
        {
            return strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $value) ?? $value, '-'));
        }
    }
    if (!function_exists('wp_generate_uuid4')) {
        function wp_generate_uuid4(): string
        {
            return 'test-uuid';
        }
    }
    if (!function_exists('wp_date')) {
        function wp_date(string $format): string
        {
            return '2026-10-01T10:00:00+07:00';
        }
    }

    /** @var array<string,array{value:mixed,expires:int}> */
    $GLOBALS['pricing_fixes_transients'] = [];

    if (!function_exists('get_transient')) {
        function get_transient(string $key): mixed
        {
            $store = &$GLOBALS['pricing_fixes_transients'];
            if (!isset($store[$key])) {
                return false;
            }
            if ($store[$key]['expires'] > 0 && $store[$key]['expires'] <= PricingFixesTestClock::$now) {
                unset($store[$key]);
                return false;
            }
            return $store[$key]['value'];
        }
    }

    if (!function_exists('set_transient')) {
        function set_transient(string $key, mixed $value, int $expiration = 0): bool
        {
            $GLOBALS['pricing_fixes_transients'][$key] = [
                'value'   => $value,
                'expires' => $expiration > 0 ? PricingFixesTestClock::$now + $expiration : 0,
            ];
            return true;
        }
    }

    final class PricingFixesAuthSettingsStub
    {
        public function trustedProxies(): array
        {
            return [];
        }
    }

    final class PricingFixesWpdb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;

        public function __construct(private readonly \PDO $pdo)
        {
        }

        public function prepare(string $sql, mixed ...$values): string
        {
            if (count($values) === 1 && is_array($values[0])) {
                $values = $values[0];
            }
            $index = 0;
            return preg_replace_callback('/%[dsf]/', function (array $match) use (&$index, $values): string {
                $value = $values[$index++] ?? null;
                if ($match[0] === '%d') {
                    return (string) (int) $value;
                }
                return $this->pdo->quote((string) $value);
            }, $sql) ?? $sql;
        }

        public function get_row(string $sql, string $output = ARRAY_A): ?array
        {
            $stmt = $this->pdo->query($sql);
            $row  = $stmt?->fetch(\PDO::FETCH_ASSOC);
            return $row === false ? null : $row;
        }

        public function get_results(string $sql, string $output = ARRAY_A): array
        {
            $stmt = $this->pdo->query($sql);
            return $stmt?->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        }

        public function get_var(string $sql): mixed
        {
            $row = $this->get_row($sql);
            return $row === null ? null : array_values($row)[0];
        }
    }
}

namespace Vie\Http {
    function time(): int
    {
        return \PricingFixesTestClock::$now;
    }
}

namespace {
    require __DIR__ . '/../../src/Container.php';
    require __DIR__ . '/../../src/Support/QueryBuilder.php';
    require __DIR__ . '/../../src/Support/Money.php';
    require __DIR__ . '/../../src/Support/ResponseEnvelope.php';
    require __DIR__ . '/../../src/Support/ClientIp.php';
    require __DIR__ . '/../../src/Http/RateLimiter.php';
    require __DIR__ . '/../../src/Repository/RepositoryException.php';
    require __DIR__ . '/../../src/Repository/AbstractRepository.php';
    require __DIR__ . '/../../src/Repository/RoomRepository.php';
    require __DIR__ . '/../../src/Repository/HotelRepository.php';
    require __DIR__ . '/../../src/Repository/RoomPriceRepository.php';
    require __DIR__ . '/../../src/Repository/SurchargeRepository.php';
    require __DIR__ . '/../../src/Repository/SurchargePriceRepository.php';
    require __DIR__ . '/../../src/Repository/TicketPriceRepository.php';
    require __DIR__ . '/../../src/DTO/ChildAssessment.php';
    require __DIR__ . '/../../src/DTO/PriceBreakdown.php';
    require __DIR__ . '/../../src/DTO/QuoteRequest.php';
    require __DIR__ . '/../../src/Service/Pricing/GuestComposition.php';
    require __DIR__ . '/../../src/Service/Pricing/RoomAllocation.php';
    require __DIR__ . '/../../src/Service/Pricing/ChildPolicy.php';
    require __DIR__ . '/../../src/Service/Pricing/SurchargeCalculator.php';
    require __DIR__ . '/../../src/Service/Pricing/TicketCalculator.php';
    require __DIR__ . '/../../src/Service/Pricing/PriceCalculator.php';
    require __DIR__ . '/../../src/Http/Controllers/PublicRoomPriceController.php';

    use Vie\Container;
    use Vie\DTO\QuoteRequest;
    use Vie\Http\Controllers\PublicRoomPriceController;
    use Vie\Repository\HotelRepository;
    use Vie\Repository\RoomPriceRepository;
    use Vie\Repository\RoomRepository;
    use Vie\Repository\SurchargePriceRepository;
    use Vie\Repository\SurchargeRepository;
    use Vie\Repository\TicketPriceRepository;
    use Vie\Service\Pricing\PriceCalculator;

    $pdo = new \PDO('sqlite::memory:');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $pdo->exec(<<<'SQL'
    CREATE TABLE wp_vie_hotel (
        id INTEGER PRIMARY KEY,
        name TEXT,
        default_ticket_price INTEGER,
        ticket_free_children_count INTEGER,
        ticket_free_children_max_age INTEGER,
        is_active INTEGER DEFAULT 1
    );
    CREATE TABLE wp_vie_room (
        id INTEGER PRIMARY KEY,
        hotel_id INTEGER,
        name TEXT,
        included_adults INTEGER,
        max_adults INTEGER,
        max_children INTEGER,
        base_price INTEGER,
        extra_adult_price INTEGER,
        free_children_count INTEGER,
        free_children_max_age INTEGER,
        is_active INTEGER DEFAULT 1,
        sort_order INTEGER DEFAULT 1
    );
    CREATE TABLE wp_vie_room_price (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        room_id INTEGER,
        date TEXT,
        price INTEGER,
        extra_adult_price INTEGER,
        stock INTEGER,
        is_active INTEGER,
        source TEXT
    );
    CREATE TABLE wp_vie_surcharge (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        room_id INTEGER,
        guest_type TEXT,
        label TEXT,
        age_from INTEGER,
        age_to INTEGER,
        child_index_min INTEGER,
        child_index_max INTEGER,
        amount INTEGER,
        is_free INTEGER,
        sort_order INTEGER,
        is_active INTEGER
    );
    CREATE TABLE wp_vie_surcharge_price (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        surcharge_id INTEGER,
        date TEXT,
        amount INTEGER,
        is_active INTEGER
    );
    CREATE TABLE wp_vie_ticket_price (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        hotel_id INTEGER,
        route_id INTEGER,
        date TEXT,
        ticket_price INTEGER,
        is_active INTEGER
    );
    SQL);

    // Hotels: 1=active with ticket, 2=inactive with ticket, 3=active with 0 ticket price
    $pdo->exec("INSERT INTO wp_vie_hotel VALUES (1, 'Active Hotel', 350000, 1, 5, 1)");
    $pdo->exec("INSERT INTO wp_vie_hotel VALUES (2, 'Inactive Hotel', 350000, 1, 5, 0)");
    $pdo->exec("INSERT INTO wp_vie_hotel VALUES (3, 'Zero Ticket Hotel', 0, 1, 5, 1)");

    // Rooms:
    // 101: inactive room on active hotel
    // 102: active room on inactive hotel
    // 103: active room on zero-ticket hotel
    // 104: active room for multi-room surcharge & uncovered age tests (free_children_count=0, max_adults=2, max_children=2)
    // 105: active room with NO surcharge rules (cases.php compat)
    $pdo->exec("INSERT INTO wp_vie_room VALUES (101, 1, 'Inactive Room', 2, 2, 2, 1500000, 300000, 1, 5, 0, 1)");
    $pdo->exec("INSERT INTO wp_vie_room VALUES (102, 2, 'Active Room On Inactive Hotel', 2, 2, 2, 1500000, 300000, 1, 5, 1, 1)");
    $pdo->exec("INSERT INTO wp_vie_room VALUES (103, 3, 'Combo Zero Ticket Room', 2, 2, 2, 1500000, 300000, 1, 5, 1, 1)");
    $pdo->exec("INSERT INTO wp_vie_room VALUES (104, 1, 'Multi Room Surcharge', 2, 2, 2, 2000000, 400000, 0, 5, 1, 1)");
    $pdo->exec("INSERT INTO wp_vie_room VALUES (105, 1, 'No Surcharge Rules Room', 2, 2, 2, 2000000, 400000, 0, 5, 1, 1)");

    $insRp = $pdo->prepare("INSERT INTO wp_vie_room_price (room_id, date, price, extra_adult_price, stock, is_active, source) VALUES (?, ?, ?, 300000, 5, 1, 'test')");
    foreach ([101, 102, 103, 104, 105] as $rid) {
        $insRp->execute([$rid, '2026-10-10', 2000000]);
    }

    // Surcharge rules on room 104: ages 6..9 only, idx 1..1 => 200,000, idx 2..2 => 300,000, age 4..4 => explicit free rule
    $pdo->exec("INSERT INTO wp_vie_surcharge (room_id, guest_type, label, age_from, age_to, child_index_min, child_index_max, amount, is_free, sort_order, is_active) VALUES
        (104, 'child', 'Child #1 (6-9)', 6, 9, 1, 1, 200000, 0, 1, 1),
        (104, 'child', 'Child #2 (6-9)', 6, 9, 2, 2, 300000, 0, 2, 1),
        (104, 'child', 'Infant explicit free', 4, 4, 1, 2, 0, 1, 3, 1)
    ");

    // Seed 20 active rooms (IDs 1..20) x 60 days (2026-10-01 .. 2026-11-29) = 1,200 rows (> 500)
    $insRoom = $pdo->prepare("INSERT INTO wp_vie_room VALUES (?, 1, ?, 2, 2, 2, 1200000, 250000, 1, 5, 1, ?)");
    $start   = new \DateTimeImmutable('2026-10-01');
    for ($r = 1; $r <= 20; $r++) {
        $insRoom->execute([$r, "Room #{$r}", $r]);
        for ($d = 0; $d < 60; $d++) {
            $date = $start->modify("+{$d} days")->format('Y-m-d');
            $insRp->execute([$r, $date, 1200000 + ($r * 1000) + $d]);
        }
    }
    // Extra rooms 21..22 so we can test >20 room_ids rejection
    $insRoom->execute([21, 'Room #21', 21]);
    $insRoom->execute([22, 'Room #22', 22]);

    $GLOBALS['wpdb'] = new PricingFixesWpdb($pdo);

    $ref = new \ReflectionProperty(Container::class, 'instances');
    $ref->setValue(null, [
        'Vie\\Service\\Settings\\AuthSettings' => new PricingFixesAuthSettingsStub(),
        RoomPriceRepository::class             => new RoomPriceRepository(),
    ]);

    $calc = new PriceCalculator(
        new RoomRepository(),
        new HotelRepository(),
        new RoomPriceRepository(),
        new SurchargeRepository(),
        new SurchargePriceRepository(),
        new TicketPriceRepository(),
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

    // --- PRC-5 ---
    $inactiveRoomPublic = $calc->quote(QuoteRequest::fromArray([
        'room_id' => 101, 'checkin' => '2026-10-10', 'checkout' => '2026-10-11',
        'adults' => 2, 'child_ages' => [], 'user_rooms' => 1, 'booking_type' => 'room',
    ]), true, true);
    $assert('PRC-5: inactive room with enforceActive=true requires quote', $inactiveRoomPublic->requiresQuote === true);
    $assert('PRC-5: inactive room returns "Phòng tạm ngưng bán"', $inactiveRoomPublic->messages === ['Phòng tạm ngưng bán']);
    $assert('PRC-5: inactive room total is 0', $inactiveRoomPublic->total === 0);

    $inactiveRoomStaff = $calc->quote(QuoteRequest::fromArray([
        'room_id' => 101, 'checkin' => '2026-10-10', 'checkout' => '2026-10-11',
        'adults' => 2, 'child_ages' => [], 'user_rooms' => 1, 'booking_type' => 'room',
    ]), false, false);
    $assert('PRC-5: inactive room with enforceActive=false (staff) still prices', $inactiveRoomStaff->requiresQuote === false && $inactiveRoomStaff->total === 2_000_000);

    $inactiveHotelPublic = $calc->quote(QuoteRequest::fromArray([
        'room_id' => 102, 'checkin' => '2026-10-10', 'checkout' => '2026-10-11',
        'adults' => 2, 'child_ages' => [], 'user_rooms' => 1, 'booking_type' => 'room',
    ]), true, true);
    $assert('PRC-5: inactive hotel with enforceActive=true requires quote', $inactiveHotelPublic->requiresQuote === true && $inactiveHotelPublic->messages === ['Phòng tạm ngưng bán']);

    $zeroComboStaff = $calc->quote(QuoteRequest::fromArray([
        'room_id' => 103, 'checkin' => '2026-10-10', 'checkout' => '2026-10-11',
        'adults' => 2, 'child_ages' => [], 'user_rooms' => 1, 'booking_type' => 'combo',
    ]), false, false);
    $zeroComboPublic = $calc->quote(QuoteRequest::fromArray([
        'room_id' => 103, 'checkin' => '2026-10-10', 'checkout' => '2026-10-11',
        'adults' => 2, 'child_ages' => [], 'user_rooms' => 1, 'booking_type' => 'combo',
    ]), true, true);
    $assert('PRC-5: combo with 0 ticket price requires quote on staff path', $zeroComboStaff->requiresQuote === true && $zeroComboStaff->total === 0);
    $assert('PRC-5: combo with 0 ticket price requires quote on public path', $zeroComboPublic->requiresQuote === true && $zeroComboPublic->total === 0);

    $roomOnlyOnZeroTicketHotel = $calc->quote(QuoteRequest::fromArray([
        'room_id' => 103, 'checkin' => '2026-10-10', 'checkout' => '2026-10-11',
        'adults' => 2, 'child_ages' => [], 'user_rooms' => 1, 'booking_type' => 'room',
    ]), true, true);
    $assert('PRC-5: room-only booking on zero-ticket hotel still prices', $roomOnlyOnZeroTicketHotel->requiresQuote === false && $roomOnlyOnZeroTicketHotel->total === 2_000_000);

    // --- PRC-7 ---
    $twoRoomsThreeKids = $calc->quote(QuoteRequest::fromArray([
        'room_id' => 104, 'checkin' => '2026-10-10', 'checkout' => '2026-10-11',
        'adults' => 4, 'child_ages' => [7, 8, 9], 'user_rooms' => 2, 'booking_type' => 'room',
    ]));
    $assert('PRC-7: 2 rooms with ages 7,8,9 and rules idx 1..2 succeeds', $twoRoomsThreeKids->requiresQuote === false && $twoRoomsThreeKids->numRooms === 2);
    $indices = array_map(static fn($a) => $a->childIndex, $twoRoomsThreeKids->childAssessments);
    $assert('PRC-7: payable child indices restart per room via round-robin [1,1,2]', $indices === [1, 1, 2], 'got ' . json_encode($indices));
    $assert('PRC-7: every payable child is charged (200k + 200k + 300k = 700k)', $twoRoomsThreeKids->childSurchargeTotal === 700_000, 'got ' . $twoRoomsThreeKids->childSurchargeTotal);

    $uncoveredAge = $calc->quote(QuoteRequest::fromArray([
        'room_id' => 104, 'checkin' => '2026-10-10', 'checkout' => '2026-10-11',
        'adults' => 2, 'child_ages' => [10], 'user_rooms' => 1, 'booking_type' => 'room',
    ]));
    $assert('PRC-7: uncovered payable child age flags requires_quote instead of 0 VND', $uncoveredAge->requiresQuote === true && $uncoveredAge->total === 0);

    $explicitFreeRule = $calc->quote(QuoteRequest::fromArray([
        'room_id' => 104, 'checkin' => '2026-10-10', 'checkout' => '2026-10-11',
        'adults' => 2, 'child_ages' => [4], 'user_rooms' => 1, 'booking_type' => 'room',
    ]));
    $assert('PRC-7: explicit is_free=1 rule does not trigger requires_quote', $explicitFreeRule->requiresQuote === false && $explicitFreeRule->childSurchargeTotal === 0);

    $noRulesRoom = $calc->quote(QuoteRequest::fromArray([
        'room_id' => 105, 'checkin' => '2026-10-10', 'checkout' => '2026-10-11',
        'adults' => 2, 'child_ages' => [8], 'user_rooms' => 1, 'booking_type' => 'room',
    ]));
    $assert('PRC-7: room without configured surcharge rules stays bookable', $noRulesRoom->requiresQuote === false);

    // --- AUTH-13 / PRC-6 ---
    $_SERVER['REMOTE_ADDR'] = '198.51.100.25';
    $GLOBALS['pricing_fixes_transients'] = [];

    $req15 = new WP_REST_Request('GET', '/public/room-prices');
    $req15->set_param('room_id', 15);
    $req15->set_param('date_from', '2026-10-01');
    $req15->set_param('date_to', '2026-11-29');
    $resp15 = PublicRoomPriceController::index($req15);
    $body15 = $resp15->get_data();
    $prices15 = $body15['data']['prices'] ?? [];
    $assert('AUTH-13/PRC-6: 20 rooms x 60 days returns all 60 dates for room 15', $resp15->get_status() === 200 && count($prices15) === 60, 'got ' . count($prices15));
    $assert('AUTH-13/PRC-6: all returned rows belong to room 15', array_unique(array_column($prices15, 'room_id')) === [15]);

    $reqInverted = new WP_REST_Request('GET', '/public/room-prices');
    $reqInverted->set_param('room_id', 15);
    $reqInverted->set_param('date_from', '2026-11-10');
    $reqInverted->set_param('date_to', '2026-10-01');
    $assert('AUTH-13/PRC-6: inverted date range rejected with 422', PublicRoomPriceController::index($reqInverted)->get_status() === 422);

    $reqTooMany = new WP_REST_Request('GET', '/public/room-prices');
    $reqTooMany->set_param('room_ids', range(1, 21));
    $reqTooMany->set_param('date_from', '2026-10-01');
    $reqTooMany->set_param('date_to', '2026-10-10');
    $assert('AUTH-13/PRC-6: >20 room_ids rejected with 422', PublicRoomPriceController::index($reqTooMany)->get_status() === 422);

    $reqInactive = new WP_REST_Request('GET', '/public/room-prices');
    $reqInactive->set_param('room_ids', [101, 102]);
    $reqInactive->set_param('date_from', '2026-10-10');
    $reqInactive->set_param('date_to', '2026-10-10');
    $respInactive = PublicRoomPriceController::index($reqInactive);
    $assert('AUTH-13/PRC-6: inactive room and room on inactive hotel return empty prices', $respInactive->get_status() === 200 && ($respInactive->get_data()['data']['prices'] ?? null) === []);

    $_SERVER['REMOTE_ADDR'] = '198.51.100.99';
    $GLOBALS['pricing_fixes_transients'] = [];
    for ($i = 0; $i < 60; $i++) {
        PublicRoomPriceController::index($req15);
    }
    $rateDenied = PublicRoomPriceController::index($req15);
    $assert('AUTH-13: 61st public room-price request in 60s returns 429', $rateDenied->get_status() === 429);

    echo "\n--- Pricing fixes: {$pass} passed, {$fail} failed ---\n";
    exit($fail === 0 ? 0 : 1);
}
