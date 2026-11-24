<?php
declare(strict_types=1);

/**
 * Unit tests for AUTH-16 (draft/cancelled invoice guard), DATA-9 (atomic invoice counter
 * without LOCK TABLES), and DATA-10 (exact integer VND VAT/discount math on tax-invoice.php).
 */

define('ABSPATH', __DIR__ . '/');
define('VIE_CHILD_PATH', dirname(__DIR__, 3));
define('ARRAY_A', 'ARRAY_A');
define('ARRAY_N', 'ARRAY_N');

$GLOBALS['inv_test_options'] = [];
$GLOBALS['inv_test_cache']   = [];
$GLOBALS['inv_test_caps']    = ['vie_view_all_orders' => true, 'vie_manage_pricing' => true];
$GLOBALS['inv_test_user_id'] = 1;
$GLOBALS['inv_force_update_option_fail'] = false;

function get_option(string $name, mixed $default = false): mixed
{
    return array_key_exists($name, $GLOBALS['inv_test_options'])
        ? $GLOBALS['inv_test_options'][$name]
        : $default;
}

function add_option(string $name, mixed $value = '', string $deprecated = '', bool|string $autoload = 'yes'): bool
{
    if (array_key_exists($name, $GLOBALS['inv_test_options'])) {
        return false;
    }
    $GLOBALS['inv_test_options'][$name] = $value;
    return true;
}

function update_option(string $name, mixed $value, bool|string $autoload = true): bool
{
    if (!empty($GLOBALS['inv_force_update_option_fail'])) {
        return false;
    }
    // Under MySQL LOCK TABLES vie_order WRITE, touching wp_options raises Error 1100.
    if (!empty($GLOBALS['wpdb']->inTableLock)) {
        $GLOBALS['wpdb']->last_error = "Table 'wp_options' was not locked with LOCK TABLES";
        return false;
    }
    $prev = $GLOBALS['inv_test_options'][$name] ?? null;
    if ($prev === $value) {
        return false;
    }
    $GLOBALS['inv_test_options'][$name] = $value;
    return true;
}

function wp_cache_delete(string $key, string $group = ''): bool
{
    unset($GLOBALS['inv_test_cache'][$group . ':' . $key]);
    return true;
}

function wp_json_encode(mixed $data, int $options = 0, int $depth = 512): string|false
{
    return json_encode($data, $options | JSON_UNESCAPED_UNICODE, $depth);
}

function wp_date(string $format, ?int $timestamp = null): string
{
    $dt = new DateTimeImmutable('@' . ($timestamp ?? strtotime('2026-11-24 10:00:00')));
    $dt = $dt->setTimezone(new DateTimeZone('Asia/Ho_Chi_Minh'));
    return $dt->format($format);
}

function wp_generate_uuid4(): string
{
    return '00000000-0000-4000-8000-000000000001';
}

function current_user_can(string $cap): bool
{
    return !empty($GLOBALS['inv_test_caps'][$cap]);
}

function user_can(int|object $user, string $cap): bool
{
    return current_user_can($cap);
}

function get_current_user_id(): int
{
    return (int) $GLOBALS['inv_test_user_id'];
}

function sanitize_text_field(string $str): string { return trim($str); }
function sanitize_textarea_field(string $str): string { return trim($str); }
function sanitize_email(string $email): string { return trim($email); }
function esc_url_raw(string $url): string { return trim($url); }
function is_wp_error(mixed $thing): bool { return $thing instanceof WP_Error; }

class WP_Error
{
    public function __construct(private string $code = '', private string $message = '') {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}

class WP_REST_Request implements ArrayAccess
{
    public function __construct(private array $params = []) {}
    public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
    public function get_params(): array { return $this->params; }
    public function get_json_params(): ?array { return is_array($this->params['_json'] ?? null) ? $this->params['_json'] : null; }
    public function offsetExists(mixed $offset): bool { return isset($this->params[$offset]); }
    public function offsetGet(mixed $offset): mixed { return $this->params[$offset] ?? null; }
    public function offsetSet(mixed $offset, mixed $value): void { $this->params[$offset] = $value; }
    public function offsetUnset(mixed $offset): void { unset($this->params[$offset]); }
}

class WP_REST_Response
{
    public array $headers = [];
    public function __construct(private mixed $data = null, private int $status = 200) {}
    public function get_data(): mixed { return $this->data; }
    public function get_status(): int { return $this->status; }
    public function header(string $key, string $value): void { $this->headers[$key] = $value; }
}

class InvoiceTestWpdb
{
    public string $prefix = 'wp_';
    public string $options = 'wp_options';
    public string $last_error = '';
    public bool $inTableLock = false;
    public bool $inTransaction = false;
    public bool $lockAvailable = true;
    public bool $failOrderUpdate = false;
    public array $queries = [];
    /** @var array<int,array<string,mixed>> */
    public array $orders = [];
    /** @var array<int,array<string,mixed>> */
    private array $snapshotOrders = [];

    public function prepare(string $sql, mixed ...$args): string
    {
        $i = 0;
        return (string) preg_replace_callback('/%[sd]/', static function (array $m) use (&$i, $args): string {
            $val = $args[$i++] ?? '';
            if ($m[0] === '%d') {
                return (string) ((int) $val);
            }
            return "'" . str_replace("'", "''", (string) $val) . "'";
        }, $sql);
    }

    public function get_var(string $sql): mixed
    {
        $this->queries[] = $sql;
        $this->last_error = '';

        if (str_contains($sql, 'SELECT GET_LOCK(')) {
            return $this->lockAvailable ? '1' : '0';
        }
        if (str_contains($sql, 'SELECT RELEASE_LOCK(')) {
            return '1';
        }
        if (str_contains($sql, "FROM {$this->options} WHERE option_name = 'vie_invoice_settings'")) {
            return $GLOBALS['inv_test_options']['vie_invoice_settings'] ?? null;
        }
        if (str_contains($sql, 'SELECT COUNT(*)')) {
            return '0';
        }
        return null;
    }

    public function get_row(string $sql, string $output = ARRAY_A): ?array
    {
        $this->queries[] = $sql;
        $this->last_error = '';

        if (preg_match('/FROM\s+wp_vie_order\s+WHERE\s+id\s*=\s*(\d+)/i', $sql, $m)) {
            $id = (int) $m[1];
            return $this->orders[$id] ?? null;
        }
        return null;
    }

    public function get_results(string $sql, string $output = ARRAY_A): array
    {
        $this->queries[] = $sql;
        $this->last_error = '';
        return [];
    }

    public function query(string $sql): int|bool
    {
        $this->queries[] = $sql;
        $this->last_error = '';

        if (stripos($sql, 'LOCK TABLES') === 0) {
            $this->inTableLock = true;
            return true;
        }
        if (stripos($sql, 'UNLOCK TABLES') === 0) {
            $this->inTableLock = false;
            return true;
        }
        if ($sql === 'START TRANSACTION') {
            $this->inTransaction = true;
            $this->snapshotOrders = $this->orders;
            $this->snapshotOption = $GLOBALS['inv_test_options']['vie_invoice_settings'] ?? null;
            return true;
        }
        if ($sql === 'COMMIT') {
            $this->inTransaction = false;
            return true;
        }
        if ($sql === 'ROLLBACK') {
            if ($this->inTransaction) {
                $this->orders = $this->snapshotOrders;
                if ($this->snapshotOption === null) {
                    unset($GLOBALS['inv_test_options']['vie_invoice_settings']);
                } else {
                    $GLOBALS['inv_test_options']['vie_invoice_settings'] = $this->snapshotOption;
                }
            }
            $this->inTransaction = false;
            return true;
        }
        if (preg_match("/UPDATE\s+wp_vie_order\s+SET\s+invoice_number\s*=\s*'([^']+)'\s+WHERE\s+id\s*=\s*(\d+)/i", $sql, $m)) {
            if ($this->failOrderUpdate) {
                $this->last_error = 'Simulated order update failure';
                return false;
            }
            $num = $m[1];
            $id  = (int) $m[2];
            if (!isset($this->orders[$id])) {
                return 0;
            }
            $cur = (string) ($this->orders[$id]['invoice_number'] ?? '');
            if ($cur !== '') {
                return 0;
            }
            $this->orders[$id]['invoice_number'] = $num;
            return 1;
        }
        return 1;
    }

    private mixed $snapshotOption = null;
}

require __DIR__ . '/../../bootstrap.php';

use Vie\Http\Controllers\InvoiceController;
use Vie\Service\Invoice\InvoiceService;
use Vie\Service\Settings\InvoiceSettings;
use Vie\Support\NumberToText;

$passed = 0;
$failed = 0;
$assert = static function (string $label, bool $cond, string $detail = '') use (&$passed, &$failed): void {
    echo '  ' . ($cond ? '✓ ' : '✗ ') . $label . ($cond || $detail === '' ? '' : " ({$detail})") . "\n";
    $cond ? $passed++ : $failed++;
};

// Reset fixture
$wpdb = new InvoiceTestWpdb();
$GLOBALS['wpdb'] = $wpdb;
$GLOBALS['inv_test_options'] = [
    'blogname' => 'Vie Limousine',
    'vie_invoice_settings' => wp_json_encode([
        'company_name'   => 'CÔNG TY TNHH VIE LIMOUSINE',
        'invoice_prefix' => 'HD',
        'invoice_format' => '{prefix}-{year}-{seq:5}',
        'next_seq'       => 1,
        'reset_yearly'   => true,
        'last_seq_year'  => 2026,
        'vat_rate'       => 10.0,
    ]),
];

$wpdb->orders = [
    1 => ['id' => 1, 'code' => 'VIE2611240001AAAA', 'status' => 'draft',     'invoice_number' => null,            'subtotal' => 1_000_000, 'discount' => 0, 'tax' => 0, 'total' => 1_000_000, 'sales_user_id' => 1],
    2 => ['id' => 2, 'code' => 'VIE2611240002BBBB', 'status' => 'cancelled', 'invoice_number' => '',              'subtotal' => 1_000_000, 'discount' => 0, 'tax' => 0, 'total' => 1_000_000, 'sales_user_id' => 1],
    3 => ['id' => 3, 'code' => 'VIE2611240003CCCC', 'status' => 'cancelled', 'invoice_number' => 'HD-2026-00099', 'subtotal' => 1_000_000, 'discount' => 0, 'tax' => 0, 'total' => 1_000_000, 'sales_user_id' => 1],
    4 => ['id' => 4, 'code' => 'VIE2611240004DDDD', 'status' => 'confirmed', 'invoice_number' => null,            'subtotal' => 2_000_000, 'discount' => 200_000, 'tax' => 0, 'total' => 1_800_000, 'sales_user_id' => 1],
    5 => ['id' => 5, 'code' => 'VIE2611240005EEEE', 'status' => 'confirmed', 'invoice_number' => null,            'subtotal' => 1_500_000, 'discount' => 0, 'tax' => 0, 'total' => 1_500_000, 'sales_user_id' => 1],
];

$settings = new InvoiceSettings();

// ── AUTH-16: Draft & un-numbered cancelled orders rejected with 409 ──
$respDraft = InvoiceController::data(new WP_REST_Request(['id' => 1, 'template' => 'receipt']));
$assert('AUTH-16: draft order GET invoice/data -> 409', $respDraft->get_status() === 409);
$assert('AUTH-16: draft error code is invoice_not_allowed', ($respDraft->get_data()['errors'][0]['code'] ?? '') === 'invoice_not_allowed');
$assert('AUTH-16: draft pdf() also -> 409', InvoiceController::pdf(new WP_REST_Request(['id' => 1, 'template' => 'receipt']))->get_status() === 409);
$assert('AUTH-16: invoice counter unchanged after draft rejection', $settings->all()['next_seq'] === 1);

$respCancelledEmpty = InvoiceController::data(new WP_REST_Request(['id' => 2, 'template' => 'receipt']));
$assert('AUTH-16: cancelled order without invoice_number -> 409', $respCancelledEmpty->get_status() === 409);
$assert('AUTH-16: invoice counter unchanged after cancelled rejection', $settings->all()['next_seq'] === 1);

$respCancelledExisting = InvoiceController::data(new WP_REST_Request(['id' => 3, 'template' => 'receipt']));
$assert('AUTH-16: cancelled order WITH existing invoice_number -> 200 (re-print allowed)', $respCancelledExisting->get_status() === 200);
$assert('AUTH-16: cancelled re-print keeps HD-2026-00099 and next_seq=1',
    ($respCancelledExisting->get_data()['data']['order']['invoice_number'] ?? '') === 'HD-2026-00099'
    && $settings->all()['next_seq'] === 1
);

// ── DATA-9: Sequential allocation without LOCK TABLES + error/contention safety ──
$respOrder4 = InvoiceController::data(new WP_REST_Request(['id' => 4, 'template' => 'tax_invoice']));
$respOrder5 = InvoiceController::data(new WP_REST_Request(['id' => 5, 'template' => 'receipt']));
$assert('DATA-9: first confirmed order gets HD-2026-00001',
    $respOrder4->get_status() === 200
    && ($respOrder4->get_data()['data']['order']['invoice_number'] ?? '') === 'HD-2026-00001'
);
$assert('DATA-9: second confirmed order gets HD-2026-00002 (no duplicate)',
    $respOrder5->get_status() === 200
    && ($respOrder5->get_data()['data']['order']['invoice_number'] ?? '') === 'HD-2026-00002'
);
$assert('DATA-9: next_seq persisted as 3', $settings->all()['next_seq'] === 3);

$respOrder4Again = InvoiceController::data(new WP_REST_Request(['id' => 4, 'template' => 'tax_invoice']));
$assert('DATA-9: repeated call on order 4 is idempotent (HD-2026-00001, next_seq still 3)',
    ($respOrder4Again->get_data()['data']['order']['invoice_number'] ?? '') === 'HD-2026-00001'
    && $settings->all()['next_seq'] === 3
);

$hasLockTables = array_filter($wpdb->queries, static fn(string $q): bool => stripos($q, 'LOCK TABLES') !== false);
$hasGetLock    = array_filter($wpdb->queries, static fn(string $q): bool => str_contains($q, 'GET_LOCK('));
$assert('DATA-9: never executes LOCK TABLES; uses GET_LOCK + transaction', $hasLockTables === [] && $hasGetLock !== []);

// Lock timeout -> 503
$wpdb->orders[6] = ['id' => 6, 'code' => 'VIE2611240006FFFF', 'status' => 'confirmed', 'invoice_number' => null, 'subtotal' => 900_000, 'discount' => 0, 'tax' => 0, 'total' => 900_000, 'sales_user_id' => 1];
$wpdb->lockAvailable = false;
$respBusy = InvoiceController::data(new WP_REST_Request(['id' => 6, 'template' => 'receipt']));
$wpdb->lockAvailable = true;
$assert('DATA-9: lock contention returns 503 and leaves next_seq=3',
    $respBusy->get_status() === 503 && $settings->all()['next_seq'] === 3
);

// Rollback when UPDATE vie_order fails -> next_seq not leaked/gapped
$wpdb->failOrderUpdate = true;
$respFailUpd = InvoiceController::data(new WP_REST_Request(['id' => 6, 'template' => 'receipt']));
$wpdb->failOrderUpdate = false;
$assert('DATA-9: failed order UPDATE rolls back next_seq to 3 (no gap)',
    $respFailUpd->get_status() === 500 && $settings->all()['next_seq'] === 3
);

// Failure in update_option throws and does not assign unpersisted duplicate number
$GLOBALS['inv_force_update_option_fail'] = true;
$respFailOpt = InvoiceController::data(new WP_REST_Request(['id' => 6, 'template' => 'receipt']));
$GLOBALS['inv_force_update_option_fail'] = false;
$assert('DATA-9: update_option failure aborts numbering and leaves order unnumbered',
    $respFailOpt->get_status() === 500 && empty($wpdb->orders[6]['invoice_number'])
);

// ── DATA-10: Tax invoice integer VND math & unit_label ──
$renderTaxInvoice = static function (array $order, array $items, array $cfg): string {
    $file = VIE_CHILD_PATH . '/inc/templates/invoice/tax-invoice.php';
    $ctx  = [
        'order'         => $order,
        'items'         => $items,
        'cfg'           => $cfg,
        'money'         => static fn(int|float $n): string => number_format((float) $n, 0, ',', '.') . ' ₫',
        'amountInWords' => static fn(int $n): string => NumberToText::vnd($n),
        'esc'           => static fn(?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
    ];
    ob_start();
    (static function (string $__f, array $__c): void {
        extract($__c, EXTR_SKIP);
        include $__f;
    })($file, $ctx);
    return (string) ob_get_clean();
};

$baseCfg = array_merge($settings->defaults(), [
    'company_name'   => 'CÔNG TY TNHH VIE LIMOUSINE',
    'company_tax_id' => '0312345678',
    'invoice_prefix' => 'HD',
    'vat_rate'       => 10.0,
]);

// Recipe test case: subtotal 2,000,000, discount 200,000, vat 10% -> pre-tax 1,636,364, VAT 163,636, total 1,800,000
$html10 = $renderTaxInvoice([
    'code'           => 'VIE2611240004DDDD',
    'invoice_number' => 'HD-2026-00001',
    'status'         => 'confirmed',
    'created_at'     => '2026-11-24 10:00:00',
    'customer_name'  => 'Nguyễn Văn A',
    'customer_phone' => '0909000111',
    'subtotal'       => 2_000_000,
    'discount'       => 200_000,
    'tax'            => 0,
    'total'          => 1_800_000,
    'paid_amount'    => 1_800_000,
], [
    [
        'name'          => 'Deluxe Ocean',
        'hotel_name'    => 'Melia Hồ Tràm',
        'booking_type'  => 'combo',
        'unit_label'    => 'Combo',
        'quantity'      => 1,
        'nights'        => 1,
        'checkin'       => '2026-12-01',
        'checkout'      => '2026-12-02',
        'line_discount' => 200_000,
        'line_total'    => 1_800_000,
    ],
], $baseCfg);

$assert('DATA-10: subtotal row shows 2.000.000 ₫', str_contains($html10, '2.000.000 ₫'));
$assert('DATA-10: discount row shows −200.000 ₫', str_contains($html10, '−200.000 ₫'));
$assert('DATA-10: reverse 10% pre-tax row shows 1.636.364 ₫', str_contains($html10, '1.636.364 ₫'));
$assert('DATA-10: reverse 10% VAT row shows 163.636 ₫ (not forward 180.000 ₫)',
    str_contains($html10, '163.636 ₫') && !str_contains($html10, '180.000 ₫')
);
$assert('DATA-10: grand total row shows 1.800.000 ₫ (1,636,364 + 163,636 === 1,800,000)',
    str_contains($html10, '1.800.000 ₫') && (1_636_364 + 163_636 === 1_800_000) && (2_000_000 - 200_000 === 1_800_000)
);
$assert('DATA-10: uses item unit_label ("Combo") instead of hardcoded Đêm',
    str_contains($html10, '<td class="center">Combo</td>')
);

// Odd VND rounding & fallback unit_label = Đêm at 8% VAT: total 1,000,001 -> VAT 74,074 + pre-tax 925,927 === 1,000,001
$cfg8  = array_merge($baseCfg, ['vat_rate' => 8.0]);
$html8 = $renderTaxInvoice([
    'code'           => 'VIE2611240009ZZZZ',
    'invoice_number' => 'HD-2026-00002',
    'status'         => 'confirmed',
    'created_at'     => '2026-11-24 10:00:00',
    'customer_name'  => 'Trần Thị B',
    'customer_phone' => '0909000222',
    'subtotal'       => 1_000_001,
    'discount'       => 0,
    'tax'            => 0,
    'total'          => 1_000_001,
], [
    [
        'name'         => 'Standard Room',
        'booking_type' => 'room',
        'unit_label'   => '',
        'quantity'     => 1,
        'nights'       => 1,
        'checkin'      => '2026-12-01',
        'checkout'     => '2026-12-02',
        'line_total'   => 1_000_001,
    ],
], $cfg8);

$assert('DATA-10: 8% odd VND pre-tax (925.927 ₫) + VAT (74.074 ₫) === 1.000.001 ₫ and fallback Đêm',
    str_contains($html8, '925.927 ₫')
    && str_contains($html8, '74.074 ₫')
    && str_contains($html8, '<td class="center">Đêm</td>')
);

echo "\n--- Invoice numbering & VAT: {$passed} passed, {$failed} failed ---\n";
exit($failed === 0 ? 0 : 1);
