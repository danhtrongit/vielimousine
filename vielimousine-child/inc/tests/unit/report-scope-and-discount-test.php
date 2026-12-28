<?php
declare(strict_types=1);

/**
 * Unit tests for AUTH-8 / DATA-11 (/reports/orders-export permission gating vs by-hotel)
 * and DATA-13 (order-level discount proration in byHotel + non-repeated order totals in CSV export).
 */

define('VIE_API_NAMESPACE', 'vie/v1');
define('ARRAY_A', 'ARRAY_A');

$GLOBALS['rep_routes'] = [];
$GLOBALS['rep_caps']   = [];

function register_rest_route(string $ns, string $route, array $args): void
{
    $GLOBALS['rep_routes'][$ns . $route] = $args;
}
function add_filter(string $tag, callable $cb, int $prio = 10, int $args = 1): void {}
function __return_true(): bool { return true; }
function current_user_can(string $cap): bool { return !empty($GLOBALS['rep_caps'][$cap]); }
function wp_generate_uuid4(): string { return '00000000-0000-4000-8000-000000000002'; }
function wp_date(string $format, ?int $ts = null): string { return gmdate($format, $ts ?? 1795497600); }

class WP_REST_Request
{
    public function __construct(private array $params = []) {}
    public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
    public function get_params(): array { return $this->params; }
    public function get_header(string $key): ?string { return null; }
}

class WP_REST_Response
{
    public function __construct(private mixed $data = null, private int $status = 200) {}
    public function get_data(): mixed { return $this->data; }
    public function get_status(): int { return $this->status; }
    public function header(string $k, string $v): void {}
}

class ReportsTestWpdb
{
    public string $prefix = 'wp_';
    public string $users  = 'wp_users';
    /** @var array<int,array<string,mixed>> */
    public array $orders = [];
    /** @var array<int,array<string,mixed>> */
    public array $items = [];
    /** @var array<int,array<string,mixed>> */
    public array $hotels = [];
    /** @var array<int,array<string,mixed>> */
    public array $payments = [];

    public function prepare(string $sql, mixed ...$args): string
    {
        $i = 0;
        return (string) preg_replace_callback('/%[sd]/', static function (array $m) use (&$i, $args): string {
            $v = $args[$i++] ?? '';
            return $m[0] === '%d' ? (string) ((int) $v) : "'" . str_replace("'", "''", (string) $v) . "'";
        }, $sql);
    }

    public function get_results(string $sql, string $output = ARRAY_A): array
    {
        // 1) computeOrderExtraDiscounts active items query
        if (str_contains($sql, 'SELECT id, order_id, line_total, line_discount') && str_contains($sql, 'FROM wp_vie_order_item')) {
            preg_match('/order_id IN \(([\d,\s]+)\)/', $sql, $m);
            $ids = array_map('intval', explode(',', $m[1] ?? ''));
            $out = [];
            foreach ($this->items as $it) {
                if (in_array((int) $it['order_id'], $ids, true) && ($it['status'] ?? 'active') === 'active') {
                    $out[] = [
                        'id'            => $it['id'],
                        'order_id'      => $it['order_id'],
                        'line_total'    => $it['line_total'],
                        'line_discount' => $it['line_discount'],
                    ];
                }
            }
            return $out;
        }

        // 2) Payment aggregates in ordersDetailedExport
        if (str_contains($sql, 'FROM wp_vie_payment_log')) {
            preg_match('/order_id IN \(([\d,\s]+)\)/', $sql, $m);
            $ids = array_map('intval', explode(',', $m[1] ?? ''));
            $agg = [];
            foreach ($this->payments as $p) {
                $oid = (int) $p['order_id'];
                if (!in_array($oid, $ids, true)) {
                    continue;
                }
                $agg[$oid] ??= ['order_id' => $oid, 'deposit_sum' => 0, 'payment_sum' => 0, 'last_paid_at' => null, 'methods' => []];
                if ($p['type'] === 'deposit') {
                    $agg[$oid]['deposit_sum'] += (int) $p['amount'];
                } elseif ($p['type'] === 'payment') {
                    $agg[$oid]['payment_sum'] += (int) $p['amount'];
                }
                $agg[$oid]['last_paid_at'] = $p['paid_at'];
                $agg[$oid]['methods'][$p['method']] = true;
            }
            $out = [];
            foreach ($agg as $row) {
                $row['methods'] = implode(', ', array_keys($row['methods']));
                $out[] = $row;
            }
            return $out;
        }

        // Filter hotel_ids if present in SQL
        $hotelFilter = null;
        if (preg_match('/i\.hotel_id IN \(([\d,\s]+)\)/', $sql, $hm)) {
            $hotelFilter = array_map('intval', explode(',', $hm[1]));
        }

        // 3) ordersDetailedExport main join
        if (str_contains($sql, 'AS order_code')) {
            $out = [];
            foreach ($this->items as $it) {
                $o = $this->orders[(int) $it['order_id']] ?? null;
                if ($o === null || in_array($o['status'], ['cancelled', 'draft'], true) || ($it['status'] ?? 'active') !== 'active') {
                    continue;
                }
                if ($hotelFilter !== null && !in_array((int) $it['hotel_id'], $hotelFilter, true)) {
                    continue;
                }
                $h = $this->hotels[(int) $it['hotel_id']] ?? ['name' => 'Hotel #' . $it['hotel_id'], 'city' => ''];
                $out[] = [
                    'order_id'                => $o['id'],
                    'order_code'              => $o['code'],
                    'order_created_at'        => $o['created_at'],
                    'order_confirmed_at'      => $o['confirmed_at'] ?? null,
                    'customer_id'             => $o['customer_id'],
                    'customer_name'           => $o['customer_name'],
                    'customer_phone'          => $o['customer_phone'],
                    'order_source'            => $o['source'],
                    'invoice_number'          => $o['invoice_number'] ?? '',
                    'voucher_code'            => $o['voucher_code'] ?? '',
                    'coupon_code'             => $o['coupon_code'] ?? '',
                    'order_total'             => $o['total'],
                    'order_paid'              => $o['paid_amount'],
                    'order_discount'          => $o['discount'],
                    'customer_note'           => '',
                    'internal_note'           => 'Secret internal note',
                    'sales_user_id'           => $o['sales_user_id'] ?? 1,
                    'sales_name'              => 'Sales A',
                    'item_id'                 => $it['id'],
                    'item_name'               => $it['name'],
                    'item_unit'               => 'đêm',
                    'booking_type'            => 'combo',
                    'item_qty'                => 1,
                    'item_nights'             => 1,
                    'item_checkin'            => $o['checkin'],
                    'item_checkout'           => $o['checkout'],
                    'item_room_subtotal'      => $it['room_subtotal'],
                    'item_extra_adult'        => 0,
                    'item_child_surcharge'    => 0,
                    'item_ticket'             => 0,
                    'item_discount'           => $it['line_discount'],
                    'item_total'              => $it['line_total'],
                    'item_cost'               => $it['cost_total'],
                    'item_profit'             => $it['profit_total'],
                    'room_id'                 => 10,
                    'hotel_id'                => $it['hotel_id'],
                    'partner_name'            => '',
                    'hotel_area'              => '',
                    'supplier_booking_code'   => '',
                    'hotel_name'              => $h['name'],
                    'hotel_city'              => $h['city'],
                ];
            }
            return $out;
        }

        // 4) byHotel main join
        $out = [];
        foreach ($this->items as $it) {
            $o = $this->orders[(int) $it['order_id']] ?? null;
            if ($o === null || in_array($o['status'], ['cancelled', 'draft'], true) || ($it['status'] ?? 'active') !== 'active') {
                continue;
            }
            if ($hotelFilter !== null && !in_array((int) $it['hotel_id'], $hotelFilter, true)) {
                continue;
            }
            $h = $this->hotels[(int) $it['hotel_id']] ?? ['name' => 'Hotel #' . $it['hotel_id']];
            $out[] = [
                'order_id'       => $o['id'],
                'order_discount' => $o['discount'],
                'item_id'        => $it['id'],
                'hotel_id'       => $it['hotel_id'],
                'hotel_name'     => $h['name'],
                'line_total'     => $it['line_total'],
                'line_discount'  => $it['line_discount'],
                'cost_total'     => $it['cost_total'],
                'profit_total'   => $it['profit_total'],
            ];
        }
        return $out;
    }
}

require __DIR__ . '/../../bootstrap.php';

use Vie\Container;
use Vie\Http\Controllers\ReportsController;
use Vie\Http\RestRouter;
use Vie\Service\Auth\AuthMiddleware;
use Vie\Service\Auth\RoleInstaller;

// Stub AuthMiddleware inside Container so RestRouter::register() permission callbacks run cleanly.
$refContainer = new ReflectionProperty(Container::class, 'instances');
$refContainer->setValue(null, [
    AuthMiddleware::class => new class {
        public function authenticate(object $req): bool { return true; }
    },
]);
// Load lightweight AuthMiddleware stub if real one requires TokenService; check real signature first:
RestRouter::register();

$passed = 0;
$failed = 0;
$assert = static function (string $label, bool $cond, string $detail = '') use (&$passed, &$failed): void {
    echo '  ' . ($cond ? '✓ ' : '✗ ') . $label . ($cond || $detail === '' ? '' : " ({$detail})") . "\n";
    $cond ? $passed++ : $failed++;
};

$wpdb = new ReportsTestWpdb();
$GLOBALS['wpdb'] = $wpdb;
$wpdb->hotels = [
    1 => ['name' => 'Imperial Vũng Tàu', 'city' => 'Vũng Tàu'],
    2 => ['name' => 'Melia Hồ Tràm',     'city' => 'Hồ Tràm'],
];

// Order 100: 2 items x 1,500,000 at Hotel 1 with unallocated order-level 300,000 coupon -> net 2,700,000
$wpdb->orders[100] = [
    'id'             => 100,
    'code'           => 'VIE2611240100AAAA',
    'status'         => 'confirmed',
    'created_at'     => '2026-11-10 09:00:00',
    'checkin'        => '2026-11-15',
    'checkout'       => '2026-11-16',
    'customer_id'    => 1,
    'customer_name'  => 'Khách VIP',
    'customer_phone' => '0901234567',
    'source'         => 'web',
    'subtotal'       => 3_000_000,
    'discount'       => 300_000,
    'total'          => 2_700_000,
    'paid_amount'    => 1_000_000,
];
$wpdb->items[1] = [
    'id'            => 1,
    'order_id'      => 100,
    'hotel_id'      => 1,
    'name'          => 'Deluxe Room',
    'room_subtotal' => 1_500_000,
    'line_discount' => 0,
    'line_total'    => 1_500_000,
    'cost_total'    => 1_000_000,
    'profit_total'  => 500_000,
    'status'        => 'active',
];
$wpdb->items[2] = [
    'id'            => 2,
    'order_id'      => 100,
    'hotel_id'      => 1,
    'name'          => 'Suite Room',
    'room_subtotal' => 1_500_000,
    'line_discount' => 0,
    'line_total'    => 1_500_000,
    'cost_total'    => 1_000_000,
    'profit_total'  => 500_000,
    'status'        => 'active',
];
$wpdb->payments[] = [
    'order_id' => 100,
    'type'     => 'deposit',
    'amount'   => 1_000_000,
    'method'   => 'sepay',
    'paid_at'  => '2026-11-10 09:05:00',
];

// ── AUTH-8 / DATA-11: vie_hotel_manager denied on orders-export, allowed on by-hotel ──
$GLOBALS['rep_caps'] = array_fill_keys(RoleInstaller::ROLE_HOTEL_MANAGER_CAPS, true);
$exportRoutePerm  = $GLOBALS['rep_routes']['vie/v1/reports/orders-export']['permission_callback'];
$byHotelRoutePerm = $GLOBALS['rep_routes']['vie/v1/reports/by-hotel']['permission_callback'];
$req = new WP_REST_Request(['date_from' => '2026-11-01', 'date_to' => '2026-11-30']);

$assert('AUTH-8: hotel_manager denied by RestRouter permission_callback on /reports/orders-export',
    $exportRoutePerm($req) === false
);
$assert('AUTH-8: hotel_manager also gets 403 forbidden directly from ReportsController::ordersDetailedExport',
    ReportsController::ordersDetailedExport($req)->get_status() === 403
);
$assert('AUTH-8: hotel_manager allowed on /reports/by-hotel',
    $byHotelRoutePerm($req) === true
);
$hmByHotel = ReportsController::byHotel($req);
$hmRow     = $hmByHotel->get_data()['data'][0] ?? [];
$assert('AUTH-8: hotel_manager by-hotel returns 200 without cost/profit',
    $hmByHotel->get_status() === 200 && !array_key_exists('cost', $hmRow) && !array_key_exists('profit', $hmRow)
);

// Administrator caps
$GLOBALS['rep_caps'] = array_fill_keys(
    array_merge(RoleInstaller::ALL_CAPS, [RoleInstaller::CAP_MANAGE_PRICING]),
    true
);
$assert('AUTH-8: administrator allowed on /reports/orders-export', $exportRoutePerm($req) === true);

// ── DATA-13: Revenue net of order-level discount + non-repeated order amounts in export ──
$adminByHotel = ReportsController::byHotel($req)->get_data()['data'][0] ?? [];
$assert('DATA-13: 2x1,500,000 with 300,000 coupon -> by-hotel revenue=2,700,000, revenue_gross=3,000,000, profit=700,000',
    ($adminByHotel['revenue'] ?? null) === 2_700_000
    && ($adminByHotel['revenue_net'] ?? null) === 2_700_000
    && ($adminByHotel['revenue_gross'] ?? null) === 3_000_000
    && ($adminByHotel['profit'] ?? null) === 700_000
);

$exportResp = ReportsController::ordersDetailedExport($req);
$exportRows = $exportResp->get_data()['data'] ?? [];
$sumOrderTotal   = array_sum(array_map(static fn($r) => (int) ($r['order_total'] ?? 0), $exportRows));
$sumOrderPaid    = array_sum(array_map(static fn($r) => (int) ($r['order_paid'] ?? 0), $exportRows));
$sumOutstanding  = array_sum(array_map(static fn($r) => (int) ($r['order_outstanding'] ?? 0), $exportRows));
$sumDeposit      = array_sum(array_map(static fn($r) => (int) ($r['pay_deposit_sum'] ?? 0), $exportRows));
$sumItemTotal    = array_sum(array_map(static fn($r) => (int) ($r['item_total'] ?? 0), $exportRows));

$assert('DATA-13: export returns 2 item rows for 2-item order', count($exportRows) === 2);
$assert('DATA-13: row 0 is_first_item_of_order=true with order_total=2,700,000; row 1 blanks order_total to null',
    ($exportRows[0]['is_first_item_of_order'] ?? null) === true
    && ($exportRows[0]['order_total'] ?? null) === 2_700_000
    && ($exportRows[1]['is_first_item_of_order'] ?? null) === false
    && array_key_exists('order_total', $exportRows[1])
    && $exportRows[1]['order_total'] === null
);
$assert('DATA-13: summed CSV order_total=2,700,000, order_paid=1,000,000, outstanding=1,700,000, deposit=1,000,000, item_total=2,700,000',
    $sumOrderTotal === 2_700_000
    && $sumOrderPaid === 1_000_000
    && $sumOutstanding === 1_700_000
    && $sumDeposit === 1_000_000
    && $sumItemTotal === 2_700_000
);

// Verify OrderService-style pre-prorated items (line_discount already set) are NOT double-discounted!
$wpdb->orders[200] = [
    'id'             => 200,
    'code'           => 'VIE2611240200BBBB',
    'status'         => 'confirmed',
    'created_at'     => '2026-11-12 09:00:00',
    'checkin'        => '2026-11-18',
    'checkout'       => '2026-11-19',
    'customer_id'    => 2,
    'customer_name'  => 'Khách B',
    'customer_phone' => '0909999888',
    'source'         => 'web',
    'subtotal'       => 2_000_000,
    'discount'       => 200_000,
    'total'          => 1_800_000,
    'paid_amount'    => 1_800_000,
];
$wpdb->items[3] = [
    'id'            => 3,
    'order_id'      => 200,
    'hotel_id'      => 2,
    'name'          => 'Ocean Villa',
    'room_subtotal' => 2_000_000,
    'line_discount' => 200_000,
    'line_total'    => 1_800_000,
    'cost_total'    => 1_200_000,
    'profit_total'  => 600_000,
    'status'        => 'active',
];
$byHotel2 = ReportsController::byHotel(new WP_REST_Request([
    'date_from' => '2026-11-01',
    'date_to'   => '2026-11-30',
    'hotel_ids' => [2],
]))->get_data()['data'][0] ?? [];
$assert('DATA-13: pre-prorated OrderService items keep revenue_gross=2,000,000 and revenue=1,800,000 (not double-discounted)',
    ($byHotel2['revenue_gross'] ?? null) === 2_000_000
    && ($byHotel2['revenue'] ?? null) === 1_800_000
    && ($byHotel2['profit'] ?? null) === 600_000
);

echo "\n--- Reports scope & discount: {$passed} passed, {$failed} failed ---\n";
exit($failed === 0 ? 0 : 1);
