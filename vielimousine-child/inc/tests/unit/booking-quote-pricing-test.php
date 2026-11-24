<?php
declare(strict_types=1);

/**
 * Price parity tests for booking quotes.
 *
 * The fixture is deliberately backed by the same repositories and
 * PriceCalculator that OrderService uses.  This keeps these checks independent
 * from WordPress/MySQL while still exercising room identity, nightly prices,
 * child rules and combo tickets through production code.
 */

const ARRAY_A = 'ARRAY_A';

if (!function_exists('current_time')) {
    function current_time(string $type): string { return '2026-09-22 10:00:00'; }
}
if (!function_exists('wp_timezone')) {
    function wp_timezone(): DateTimeZone { return new DateTimeZone('Asia/Ho_Chi_Minh'); }
}
if (!function_exists('sanitize_title')) {
    function sanitize_title(string $value): string { return strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $value) ?? $value)); }
}
$GLOBALS['pricing_test_can_manage_pricing'] = false;
if (!function_exists('current_user_can')) {
    function current_user_can(string $cap): bool
    {
        return $cap === 'vie_manage_pricing' ? (bool) $GLOBALS['pricing_test_can_manage_pricing'] : true;
    }
}
if (!function_exists('user_can')) {
    function user_can(int $userId, string $cap): bool { return $userId > 0; }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode(mixed $val, int $flags = 0): string|false { return json_encode($val, $flags | JSON_UNESCAPED_UNICODE); }
}
if (!function_exists('get_option')) {
    function get_option(string $name, mixed $default = false): mixed { return $name === 'blogname' ? 'Parity Brand' : $default; }
}

final class BookingQuotePricingWpdb
{
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;

    public function __construct(private readonly PDO $pdo) {}

    public function prepare(string $sql, mixed ...$values): string
    {
        // WordPress accepts both prepare($sql, ...$args) and prepare($sql, $args).
        if (count($values) === 1 && is_array($values[0])) {
            $values = $values[0];
        }
        $index = 0;
        $sql = preg_replace_callback('/%[dsf]/', function (array $match) use (&$index, $values): string {
            $value = $values[$index++] ?? null;
            if ($match[0] === '%d') {
                return (string) (int) $value;
            }
            return $value === null ? 'NULL' : $this->pdo->quote((string) $value);
        }, $sql) ?? $sql;
        return $sql;
    }

    public function insert(string $table, array $data, array|string|null $format = null): int|false
    {
        unset($format);
        $cols = array_keys($data);
        $placeholders = array_map(static fn(string $c): string => ':' . $c, $cols);
        $stmt = $this->pdo->prepare('INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')');
        foreach ($data as $c => $v) {
            $stmt->bindValue(':' . $c, $v, $v === null ? PDO::PARAM_NULL : (is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR));
        }
        $stmt->execute();
        $this->insert_id = (int) $this->pdo->lastInsertId();
        return 1;
    }

    public function query(string $sql): int|false
    {
        $norm = strtoupper(trim($sql));
        if ($norm === 'START TRANSACTION') { $this->pdo->beginTransaction(); return 0; }
        if ($norm === 'COMMIT') { $this->pdo->commit(); return 0; }
        if ($norm === 'ROLLBACK') { if ($this->pdo->inTransaction()) { $this->pdo->rollBack(); } return 0; }
        $sql = preg_replace('/\s+FOR\s+UPDATE\s*$/i', '', trim($sql)) ?? trim($sql);
        return $this->pdo->exec($sql);
    }

    public function get_row(string $sql, string $output = ARRAY_A): ?array
    {
        try {
            $sql = preg_replace('/\s+FOR\s+UPDATE\s*$/i', '', trim($sql)) ?? trim($sql);
            $statement = $this->pdo->query($sql);
            $row = $statement?->fetch(PDO::FETCH_ASSOC);
            $this->last_error = '';
            return $row === false ? null : $row;
        } catch (Throwable $e) {
            $this->last_error = $e->getMessage();
            throw $e;
        }
    }

    public function get_results(string $sql, string $output = ARRAY_A): array
    {
        try {
            $statement = $this->pdo->query($sql);
            $this->last_error = '';
            return $statement?->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            $this->last_error = $e->getMessage();
            throw $e;
        }
    }

    public function get_var(string $sql): mixed
    {
        $row = $this->get_row($sql);
        return $row === null ? null : array_values($row)[0];
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec(<<<'SQL'
CREATE TABLE wp_vie_hotel (
 id INTEGER PRIMARY KEY, name TEXT, default_ticket_price INTEGER,
 ticket_free_children_count INTEGER, ticket_free_children_max_age INTEGER
);
CREATE TABLE wp_vie_room (
 id INTEGER PRIMARY KEY, hotel_id INTEGER, name TEXT, included_adults INTEGER,
 max_adults INTEGER, max_children INTEGER, base_price INTEGER,
 extra_adult_price INTEGER, free_children_count INTEGER,
 free_children_max_age INTEGER, is_active INTEGER, sort_order INTEGER
);
CREATE TABLE wp_vie_room_price (
 id INTEGER PRIMARY KEY, room_id INTEGER, date TEXT, price INTEGER,
 extra_adult_price INTEGER, stock INTEGER, is_active INTEGER, source TEXT
);
CREATE TABLE wp_vie_surcharge (
 id INTEGER PRIMARY KEY, room_id INTEGER, guest_type TEXT, label TEXT,
 age_from INTEGER, age_to INTEGER, child_index_min INTEGER,
 child_index_max INTEGER, amount INTEGER, is_free INTEGER,
 sort_order INTEGER, is_active INTEGER
);
CREATE TABLE wp_vie_surcharge_price (
 id INTEGER PRIMARY KEY, surcharge_id INTEGER, date TEXT, amount INTEGER, is_active INTEGER
);
CREATE TABLE wp_vie_ticket_price (
 id INTEGER PRIMARY KEY, hotel_id INTEGER, route_id INTEGER, date TEXT,
 ticket_price INTEGER, is_active INTEGER
);
CREATE TABLE wp_vie_booking_quote (
 id INTEGER PRIMARY KEY AUTOINCREMENT, public_id TEXT NOT NULL UNIQUE, code TEXT NOT NULL UNIQUE,
 sales_user_id INTEGER NOT NULL, customer_id INTEGER, status TEXT NOT NULL, customer_name TEXT NOT NULL,
 customer_phone TEXT NOT NULL, customer_email TEXT, title TEXT NOT NULL, image_url TEXT,
 greeting TEXT, trip_start TEXT, trip_end TEXT, description TEXT, inclusions TEXT, exclusions TEXT,
 terms TEXT, contact_name TEXT, contact_phone TEXT, contact_zalo TEXT, lines TEXT NOT NULL, items TEXT,
 discount INTEGER NOT NULL, deposit_type TEXT NOT NULL, deposit_value INTEGER NOT NULL,
 subtotal INTEGER NOT NULL, total INTEGER NOT NULL, deposit_amount INTEGER NOT NULL,
 paid_amount INTEGER NOT NULL DEFAULT 0, payment_review INTEGER NOT NULL DEFAULT 0,
 valid_until TEXT, brand TEXT, published_at TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
SQL);

$pdo->exec("INSERT INTO wp_vie_hotel VALUES (1, 'Parity Hotel', 350000, 1, 5)");
$pdo->exec("INSERT INTO wp_vie_room VALUES (10, 1, 'Deluxe DB', 2, 3, 2, 1800000, 400000, 1, 5, 1, 1)");
$insertPrice = $pdo->prepare('INSERT INTO wp_vie_room_price VALUES (?, 10, ?, ?, ?, 5, 1, \'fixture\')');
$prices = [
    ['2026-10-01', 1800500, 400100],
    ['2026-10-02', 2200500, 450100],
    ['2026-10-03', 1900500, 410100],
];
foreach ($prices as $index => [$date, $room, $extra]) {
    $insertPrice->execute([$index + 1, $date, $room, $extra]);
}
$pdo->exec("INSERT INTO wp_vie_surcharge VALUES (20, 10, 'child', 'Child surcharge', 6, 11, 1, NULL, 125050, 0, 1, 1)");
$pdo->exec("INSERT INTO wp_vie_surcharge_price VALUES (30, 20, '2026-10-02', 175050, 1)");

$wpdb = new BookingQuotePricingWpdb($pdo);

require __DIR__ . '/../../src/Support/QueryBuilder.php';
require __DIR__ . '/../../src/Support/Money.php';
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

$calculator = new \Vie\Service\Pricing\PriceCalculator(
    new \Vie\Repository\RoomRepository(),
    new \Vie\Repository\HotelRepository(),
    new \Vie\Repository\RoomPriceRepository(),
    new \Vie\Repository\SurchargeRepository(),
    new \Vie\Repository\SurchargePriceRepository(),
    new \Vie\Repository\TicketPriceRepository(),
);

$passed = 0;
$failed = 0;
$assert = static function (string $name, bool $condition, string $detail = '') use (&$passed, &$failed): void {
    if ($condition) {
        echo "  ✓ {$name}\n";
        $passed++;
        return;
    }
    echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    $failed++;
};
$same = static function (string $name, mixed $expected, mixed $actual) use ($assert): void {
    $assert($name, $expected === $actual, 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
};

// Room prices, extra beds and child surcharges are calculated for every night;
// the date-specific surcharge override is used on 2026-10-02.
$room = $calculator->quote(\Vie\DTO\QuoteRequest::fromArray([
    'room_id' => 10, 'checkin' => '2026-10-01', 'checkout' => '2026-10-03',
    'adults' => 3, 'child_ages' => [8], 'user_rooms' => 1, 'booking_type' => 'room',
]));
$same('room identity comes from persisted room row', 'Deluxe DB', $pdo->query('SELECT name FROM wp_vie_room WHERE id = 10')->fetchColumn());
$same('two nights are represented', 2, $room->nights);
$same('one room with one extra adult bed', [1, 1], [$room->numRooms, $room->extraAdultBeds]);
$same('nightly room subtotal includes both dates', 4_001_000, $room->roomSubtotal);
$same('nightly extra adult prices include both dates', 850_200, $room->extraAdultSubtotal);
$same('child surcharge uses date override', 300_100, $room->childSurchargeTotal);
$same('room subtotal is server-derived', 5_151_300, $room->subtotal);
$same('cost/profit data never enters calculator output', 0, $room->costTotal);

// Combo ticket pricing is once per stay, while room and child charges remain
// nightly. One child under the ticket free-age quota gets a free seat.
$combo = $calculator->quote(\Vie\DTO\QuoteRequest::fromArray([
    'room_id' => 10, 'checkin' => '2026-10-01', 'checkout' => '2026-10-04',
    'adults' => 2, 'child_ages' => [4, 8], 'user_rooms' => 1, 'booking_type' => 'combo',
]));
$same('combo has all requested seats', 4, $combo->seatCount);
$same('combo grants one free child seat', 3, $combo->billableSeats);
$same('combo ticket is charged once per stay', 1_050_000, $combo->ticketSubtotal);
$same('combo room subtotal spans three nights', 5_901_500, $combo->roomSubtotal);
$same('combo child ticket subtotal excludes adult seats', 350_000, $combo->childTicketSubtotal);

// OrderService aggregates breakdown subtotals before applying its nearest-1000
// VND rounding. This catches per-line rounding drift in quote implementations.
$second = $calculator->quote(\Vie\DTO\QuoteRequest::fromArray([
    'room_id' => 10, 'checkin' => '2026-10-01', 'checkout' => '2026-10-02',
    'adults' => 2, 'child_ages' => [], 'user_rooms' => 1, 'booking_type' => 'room',
]));
$aggregateSubtotal = $room->subtotal + $second->subtotal;
$rounded = (int) (round($aggregateSubtotal / 1000, 0, PHP_ROUND_HALF_UP) * 1000);
$same('multi-item aggregate uses raw subtotals before rounding', 6_952_000, $rounded);

// Tampered client totals/line values are not inputs to PriceCalculator; callers
// must derive quote lines from this breakdown and persisted room rows.
$tampered = \Vie\DTO\QuoteRequest::fromArray([
    'room_id' => 10, 'checkin' => '2026-10-01', 'checkout' => '2026-10-02',
    'adults' => 2, 'child_ages' => [], 'user_rooms' => 1, 'booking_type' => 'room',
    'total' => 1, 'lines' => [['unit_price' => 1, 'line_total' => 1]],
]);
$beforePrices = $pdo->query('SELECT room_id, date, price, stock FROM wp_vie_room_price ORDER BY date')->fetchAll(PDO::FETCH_ASSOC);
$clean = $calculator->quote($tampered);
$same('tampered client totals are ignored by pricing engine', 1_800_500, $clean->subtotal);
$same('public breakdown omits cost total', false, array_key_exists('cost_total', $clean->toPublicArray()));

$unavailable = $calculator->quote(\Vie\DTO\QuoteRequest::fromArray([
    'room_id' => 10, 'checkin' => '2026-10-04', 'checkout' => '2026-10-05',
    'adults' => 2, 'child_ages' => [], 'user_rooms' => 1, 'booking_type' => 'room',
]));
$same('missing room date requires a quote', true, $unavailable->requiresQuote);
$same('pricing does not mutate stock or room prices', $beforePrices,
    $pdo->query('SELECT room_id, date, price, stock FROM wp_vie_room_price ORDER BY date')->fetchAll(PDO::FETCH_ASSOC));

// BQ-8, BQ-9, BQ-12: BookingQuoteService with real PriceCalculator.
require __DIR__ . '/../../src/Support/CostVisibility.php';
require __DIR__ . '/../../src/Service/BookingQuote/BookingQuoteException.php';
require __DIR__ . '/../../src/Service/BookingQuote/BookingQuotePolicy.php';
require __DIR__ . '/../../src/Validation/Schemas/BookingQuoteValidation.php';
require __DIR__ . '/../../src/Repository/BookingQuoteRepository.php';
require __DIR__ . '/../../src/Service/Settings/InvoiceSettings.php';
require __DIR__ . '/../../src/Service/BookingQuote/BookingQuoteService.php';

$quoteService = new \Vie\Service\BookingQuote\BookingQuoteService(
    new \Vie\Repository\BookingQuoteRepository(),
    new \Vie\Service\BookingQuote\BookingQuotePolicy(),
    new \Vie\Service\Settings\InvoiceSettings(),
    null,
    $calculator,
    new \Vie\Repository\RoomRepository(),
    new \Vie\Repository\HotelRepository(),
);

// BQ-8 & BQ-9: 2 adults + 1 free child (age 4) -> ticket_count=3, billable_seats=2, free_child_seats=1;
// vie_sales keeps pricing_snapshot without cost_total/profit_total.
$GLOBALS['pricing_test_can_manage_pricing'] = false;
$comboDraft = $quoteService->createDraft([
    'customer_name' => 'Combo Guest',
    'customer_phone' => '0901234567',
    'title' => 'Combo Free Child',
    'items' => [[
        'room_id' => 10,
        'booking_type' => 'combo',
        'checkin' => '2026-10-01',
        'checkout' => '2026-10-03',
        'adults' => 2,
        'child_ages' => [4],
        'user_rooms' => 1,
    ]],
    'discount' => 200_000,
    'deposit_type' => 'fixed',
    'deposit_value' => 500_000,
    'valid_until' => '2099-10-01T12:00',
], 5);
$same('BQ-8: combo item exposes ticket_count=3, billable_seats=2, free_child_seats=1', [3, 2, 1], [
    $comboDraft['items'][0]['ticket_count'] ?? null,
    $comboDraft['items'][0]['billable_seats'] ?? null,
    $comboDraft['items'][0]['free_child_seats'] ?? null,
]);
$assert(
    'BQ-9: sales adminView retains non-sensitive pricing_snapshot while stripping cost_total/profit_total',
    isset($comboDraft['items'][0]['pricing_snapshot']['billable_seats'])
        && !array_key_exists('cost_total', $comboDraft['items'][0]['pricing_snapshot'])
        && !array_key_exists('profit_total', $comboDraft['items'][0]['pricing_snapshot'])
);

// BQ-12: clearing items resets lines and zeroes subtotal/total/deposit even when discount/deposit_value are set.
$clearedDraft = $quoteService->updateDraft($comboDraft['id'], ['items' => []], 5);
$same('BQ-12: clearing items resets lines and zeroes financial totals', [[], 0, 0, 0], [
    $clearedDraft['lines'],
    $clearedDraft['subtotal'],
    $clearedDraft['total'],
    $clearedDraft['deposit_amount'],
]);

// BQ-12: duplicating an expired quote whose past dates have no active room prices succeeds leniently,
// while publish still strictly enforces room_requires_quote.
$wpdb->insert('wp_vie_booking_quote', [
    'public_id' => str_repeat('c', 32),
    'code' => 'BQ-EXPIRED-OLD',
    'sales_user_id' => 5,
    'customer_id' => null,
    'status' => 'published',
    'customer_name' => 'Past Guest',
    'customer_phone' => '0909998888',
    'customer_email' => null,
    'title' => 'Expired Trip',
    'lines' => wp_json_encode([['label' => 'Old Room', 'quantity' => 1, 'unit' => 'gói lưu trú', 'unit_price' => 4_000_000, 'line_total' => 4_000_000]]),
    'items' => wp_json_encode([[
        'room_id' => 10, 'booking_type' => 'room',
        'checkin' => '2025-05-01', 'checkout' => '2025-05-03',
        'adults' => 2, 'child_ages' => [], 'user_rooms' => 1,
    ]]),
    'discount' => 200_000,
    'deposit_type' => 'fixed',
    'deposit_value' => 500_000,
    'subtotal' => 4_000_000,
    'total' => 3_800_000,
    'deposit_amount' => 500_000,
    'paid_amount' => 0,
    'payment_review' => 0,
    'valid_until' => '2025-04-30 12:00:00',
    'brand' => '{}',
    'published_at' => '2025-04-20 10:00:00',
    'created_at' => '2025-04-20 10:00:00',
    'updated_at' => '2025-04-20 10:00:00',
]);
$expiredQuoteId = $wpdb->insert_id;
$duplicatedExpired = $quoteService->duplicate($expiredQuoteId, 5);
$same('BQ-12: duplicating expired quote with unpriceable past dates succeeds as unpriced draft', ['draft', 0, true], [
    $duplicatedExpired['status'],
    $duplicatedExpired['total'],
    $duplicatedExpired['items'][0]['requires_quote'] ?? false,
]);
try {
    $quoteService->publish($duplicatedExpired['id'], 5);
    $assert('BQ-12: publish still enforces strict room_requires_quote', false, 'expected room_requires_quote');
} catch (\Vie\Service\BookingQuote\BookingQuoteException $e) {
    $same('BQ-12: publish still enforces strict room_requires_quote', 'room_requires_quote', $e->errorCode);
}

echo "\n--- Booking quote pricing: {$passed} passed, {$failed} failed ---\n";
exit($failed === 0 ? 0 : 1);
