<?php
declare(strict_types=1);

/**
 * Unit tests for DATA-2 (restore resets schema versions & one-shot migrations),
 * DATA-3 (cross-prefix pre-restore auto-snapshot), DATA-5 (SepayWebhookEventSchema
 * two-space PRIMARY KEY), and DATA-8 (AbstractRepository::update failure surfacing
 * + duplicate-key 409 mapping while keeping 0 affected rows valid).
 */

define('DB_NAME', 'vielimousine_test');
define('VIE_API_NAMESPACE', 'vie/v1');
define('ARRAY_A', 'ARRAY_A');
define('ARRAY_N', 'ARRAY_N');

$GLOBALS['bk_options']    = [];
$GLOBALS['bk_upload_dir'] = sys_get_temp_dir() . '/vie-backup-unit-' . getmypid();

function get_option(string $name, mixed $default = false): mixed
{
    return array_key_exists($name, $GLOBALS['bk_options']) ? $GLOBALS['bk_options'][$name] : $default;
}
function update_option(string $name, mixed $value, bool|string $autoload = true): bool
{
    $GLOBALS['bk_options'][$name] = $value;
    return true;
}
function delete_option(string $name): bool
{
    unset($GLOBALS['bk_options'][$name]);
    return true;
}
function wp_upload_dir(): array
{
    return ['basedir' => $GLOBALS['bk_upload_dir']];
}
function wp_mkdir_p(string $dir): bool
{
    return is_dir($dir) || mkdir($dir, 0777, true);
}
function esc_sql(string $v): string
{
    return addslashes($v);
}
function current_time(string $type): string
{
    return '2026-11-24 12:00:00';
}
function wp_json_encode(mixed $v, int $opts = 0): string
{
    return (string) json_encode($v, $opts | JSON_UNESCAPED_UNICODE);
}
function wp_generate_uuid4(): string
{
    return '00000000-0000-4000-8000-000000000003';
}
function wp_date(string $fmt, ?int $ts = null): string
{
    return gmdate($fmt, $ts ?? 1795497600);
}
function register_rest_route(string $ns, string $route, array $args): void
{
    $GLOBALS['bk_routes'][$ns . $route] = $args;
}
function add_filter(string $tag, callable $cb, int $p = 10, int $a = 1): void {}
function __return_true(): bool { return true; }
function current_user_can(string $cap): bool { return true; }

class WP_REST_Request
{
    public function __construct(private array $params = [], private ?array $json = null) {}
    public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
    public function get_params(): array { return $this->params; }
    public function get_json_params(): ?array { return $this->json; }
}

class WP_REST_Response
{
    public function __construct(private mixed $data = null, private int $status = 200) {}
    public function get_data(): mixed { return $this->data; }
    public function get_status(): int { return $this->status; }
    public function header(string $k, string $v): void {}
}

class wpdb
{
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public mixed $dbh = null;
    public bool $errorsSuppressed = false;

    /** @var array<string,array{ddl:string,columns:array<string,bool>,rows:array<int,array<string,mixed>>}> */
    public array $tables = [];
    public array $executedSql = [];
    public int|false $nextUpdateReturn = 1;
    public string $nextUpdateError = '';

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
        $prev = $this->errorsSuppressed;
        $this->errorsSuppressed = $suppress;
        return $prev;
    }

    public function flush(): void {}

    public function prepare(string $sql, mixed ...$args): string
    {
        $i = 0;
        return (string) preg_replace_callback('/%[sd]/', static function (array $m) use (&$i, $args): string {
            $v = $args[$i++] ?? '';
            return $m[0] === '%d' ? (string) ((int) $v) : "'" . str_replace("'", "''", (string) $v) . "'";
        }, $sql);
    }

    public function get_col(string $sql): array
    {
        $this->last_error = '';
        if (str_starts_with(trim($sql), 'SHOW TABLES LIKE')) {
            return array_values(array_filter(
                array_keys($this->tables),
                fn(string $t): bool => str_starts_with($t, $this->prefix . 'vie_')
            ));
        }
        return [];
    }

    public function get_var(string $sql): mixed
    {
        $this->last_error = '';
        if (str_contains($sql, 'information_schema.COLUMNS') && str_contains($sql, "'draft_payload'")) {
            $tbl = $this->prefix . 'vie_order';
            return !empty($this->tables[$tbl]['columns']['draft_payload']) ? '1' : '0';
        }
        if (str_contains($sql, 'information_schema.COLUMNS') && str_contains($sql, "'customer_id'")) {
            $tbl = $this->prefix . 'vie_booking_quote';
            return !empty($this->tables[$tbl]['columns']['customer_id']) ? '1' : '0';
        }
        if (str_contains($sql, 'information_schema.STATISTICS')) {
            return '1';
        }
        if (str_contains($sql, 'SELECT 1 FROM')) {
            return null;
        }
        return '0';
    }

    public function get_row(string $sql, string $output = ARRAY_A): ?array
    {
        $this->last_error = '';
        if (preg_match('/^SHOW CREATE TABLE `([A-Za-z0-9_]+)`$/i', trim($sql), $m)) {
            $t = $m[1];
            if (!isset($this->tables[$t])) {
                return null;
            }
            return [$t, $this->tables[$t]['ddl']];
        }
        if (preg_match('/SELECT \* FROM ([A-Za-z0-9_]+) WHERE id = (\d+)/i', $sql, $m)) {
            $t  = $m[1];
            $id = (int) $m[2];
            return $this->tables[$t]['rows'][$id] ?? null;
        }
        return null;
    }

    public function get_results(string $sql, string $output = ARRAY_A): array
    {
        $this->last_error = '';
        if (preg_match('/^SELECT \* FROM `([A-Za-z0-9_]+)`$/i', trim($sql), $m)) {
            $t = $m[1];
            return array_values($this->tables[$t]['rows'] ?? []);
        }
        return [];
    }

    public function query(string $sql): int|bool
    {
        $this->executedSql[] = $sql;
        $this->last_error = '';

        if (preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\s+`?([A-Za-z0-9_]+)`?/i', trim($sql), $m)) {
            unset($this->tables[$m[1]]);
            return true;
        }
        if (preg_match('/^CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+`?([A-Za-z0-9_]+)`?\s*\((.*)\)/is', trim($sql), $m)) {
            $t    = $m[1];
            $body = $m[2];
            $cols = [];
            if (preg_match_all('/^\s*`?([a-zA-Z0-9_]+)`?\s+(?:BIGINT|VARCHAR|TEXT|LONGTEXT|DATETIME|DATE|TINYINT|SMALLINT|DECIMAL|CHAR|INT)/im', $body, $cm)) {
                foreach ($cm[1] as $colName) {
                    $cols[$colName] = true;
                }
            }
            $this->tables[$t] = ['ddl' => trim($sql), 'columns' => $cols, 'rows' => []];
            return true;
        }
        if (preg_match('/^ALTER\s+TABLE\s+`?([A-Za-z0-9_]+)`?\s+ADD\s+COLUMN\s+`?([A-Za-z0-9_]+)`?/i', trim($sql), $m)) {
            $this->tables[$m[1]]['columns'][$m[2]] = true;
            return true;
        }
        if (preg_match('/^INSERT\s+INTO\s+`?([A-Za-z0-9_]+)`?/i', trim($sql), $m)) {
            $this->tables[$m[1]]['rows'][] = ['raw' => $sql];
            return 1;
        }
        return 1;
    }

    public function update(string $table, array $data, array $where, mixed $format = null, mixed $whereFormat = null): int|false
    {
        if ($this->nextUpdateReturn === false) {
            $this->last_error = $this->nextUpdateError;
            return false;
        }
        $id = (int) ($where['id'] ?? 0);
        if (isset($this->tables[$table]['rows'][$id]) && $this->nextUpdateReturn > 0) {
            $this->tables[$table]['rows'][$id] = array_merge($this->tables[$table]['rows'][$id], $data);
        }
        $this->last_error = '';
        return $this->nextUpdateReturn;
    }
}

function dbDelta(string $sql): array
{
    $wpdb = $GLOBALS['wpdb'];
    if (preg_match('/^\s*CREATE\s+TABLE\s+`?([A-Za-z0-9_]+)`?\s*\((.*)\)/is', $sql, $m)) {
        $t    = $m[1];
        $body = $m[2];
        $cols = $wpdb->tables[$t]['columns'] ?? [];
        if (preg_match_all('/^\s*`?([a-zA-Z0-9_]+)`?\s+(?:BIGINT|VARCHAR|TEXT|LONGTEXT|DATETIME|DATE|TINYINT|SMALLINT|DECIMAL|CHAR|INT)/im', $body, $cm)) {
            foreach ($cm[1] as $colName) {
                $cols[$colName] = true;
            }
        }
        $wpdb->tables[$t] = [
            'ddl'     => $wpdb->tables[$t]['ddl'] ?? trim($sql),
            'columns' => $cols,
            'rows'    => $wpdb->tables[$t]['rows'] ?? [],
        ];
    }
    return [];
}

require __DIR__ . '/../../bootstrap.php';

use Vie\Container;
use Vie\Http\Controllers\BackupController;
use Vie\Http\RestRouter;
use Vie\Repository\CustomerRepository;
use Vie\Repository\RepositoryException;
use Vie\Schema\SchemaManager;
use Vie\Schema\SepayWebhookEventSchema;
use Vie\Service\Auth\AuthMiddleware;

$passed = 0;
$failed = 0;
$assert = static function (string $label, bool $cond, string $detail = '') use (&$passed, &$failed): void {
    echo '  ' . ($cond ? '✓ ' : '✗ ') . $label . ($cond || $detail === '' ? '' : " ({$detail})") . "\n";
    $cond ? $passed++ : $failed++;
};

$wpdb = new wpdb();
$GLOBALS['wpdb'] = $wpdb;

// Pre-populate local DB (prefix wp_) with existing wp_vie_order and current schema options
SchemaManager::reset();
SchemaManager::install();
$wpdb->tables['wp_vie_order'] = [
    'ddl'     => "CREATE TABLE `wp_vie_order` (\n  `id` bigint unsigned NOT NULL AUTO_INCREMENT,\n  `code` varchar(20) DEFAULT NULL,\n  `draft_payload` longtext DEFAULT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB",
    'columns' => ['id' => true, 'code' => true, 'draft_payload' => true],
    'rows'    => [
        1 => ['id' => 1, 'code' => 'VIE_LOCAL_OLD', 'draft_payload' => null],
    ],
];

// ── DATA-3 & DATA-2: Cross-prefix restore (wpte_vie_order -> wp_vie_order) + legacy schema lacking draft_payload ──
$legacyCrossPrefixDump = <<<'SQL'
-- Cross-prefix backup from wpte_ site, pre-draft_payload era
DROP TABLE IF EXISTS `wpte_vie_order`;
CREATE TABLE `wpte_vie_order` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(20) NOT NULL,
  `customer_note` TEXT DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB;
INSERT INTO `wpte_vie_order` (`id`,`code`,`customer_note`) VALUES (10,'VIE_FROM_WPTE','Literal mentioning `wpte_vie_order` stays untouched');
SQL;

$restoreResp = BackupController::restore(new WP_REST_Request([], [
    'confirm' => 'RESTORE',
    'sql'     => $legacyCrossPrefixDump,
]));
$restoreData = $restoreResp->get_data();

$assert('DATA-3/DATA-2: cross-prefix restore succeeds (HTTP 200)', $restoreResp->get_status() === 200);
$snapRel  = $restoreData['data']['snapshot_file'] ?? '';
$snapPath = $GLOBALS['bk_upload_dir'] . $snapRel;
$snapSql  = is_file($snapPath) ? (string) file_get_contents($snapPath) : '';

$assert('DATA-3: auto-snapshot before cross-prefix restore contains DROP TABLE IF EXISTS `wp_vie_order`',
    str_contains($snapSql, 'DROP TABLE IF EXISTS `wp_vie_order`;')
    && str_contains($snapSql, 'VIE_LOCAL_OLD')
);
$assert('DATA-3: string literal inside INSERT was NOT altered by prefix translation',
    str_contains($wpdb->tables['wp_vie_order']['rows'][0]['raw'] ?? '', 'Literal mentioning `wpte_vie_order` stays untouched')
);
$assert('DATA-2: restore returns schema_upgraded=true',
    ($restoreData['data']['schema_upgraded'] ?? false) === true
);
$assert('DATA-2: restored legacy vie_order now has draft_payload column and current vie_schema_versions',
    !empty($wpdb->tables['wp_vie_order']['columns']['draft_payload'])
    && is_array(get_option('vie_schema_versions'))
    && get_option('vie_order_draft_columns_v1') === 'done'
);

// Disallowed cross-prefix non-vie table (wpte_users) is NOT translated and is rejected with 422
$badResp = BackupController::restore(new WP_REST_Request([], [
    'confirm' => 'RESTORE',
    'sql'     => 'DROP TABLE IF EXISTS `wpte_users`;',
]));
$assert('DATA-3: non-vie cross-prefix table wpte_users rejected with 422', $badResp->get_status() === 422);

// Empty-table dump (no vie_* tables) rejected with 422 instead of writing empty snapshot
$emptyRefResp = BackupController::restore(new WP_REST_Request([], [
    'confirm' => 'RESTORE',
    'sql'     => 'SET NAMES utf8mb4;',
]));
$assert('DATA-3: dump with zero vie_* tables aborts with 422', $emptyRefResp->get_status() === 422);

// ── DATA-8: AbstractRepository::update contract (0 affected rows OK; false -> RepositoryException -> 409 on duplicate) ──
$wpdb->tables['wp_vie_customer'] = [
    'ddl'     => 'CREATE TABLE `wp_vie_customer` (`id` bigint unsigned NOT NULL AUTO_INCREMENT)',
    'columns' => ['id' => true, 'phone' => true, 'name' => true],
    'rows'    => [
        1 => ['id' => 1, 'phone' => '0901111222', 'name' => 'Khách 1', 'email' => null, 'booking_count' => 0],
        2 => ['id' => 2, 'phone' => '0903333444', 'name' => 'Khách 2', 'email' => null, 'booking_count' => 0],
    ],
];

$customerRepo = new CustomerRepository();

// 0 affected rows is NOT a failure
$wpdb->nextUpdateReturn = 0;
$unchangedRow = $customerRepo->update(1, ['name' => 'Khách 1']);
$assert('DATA-8: 0 affected rows returns existing row without throwing',
    ($unchangedRow['id'] ?? null) === 1 && ($unchangedRow['phone'] ?? '') === '0901111222'
);

// $wpdb->update === false throws RepositoryException and leaves DB unchanged
$wpdb->nextUpdateReturn = false;
$wpdb->nextUpdateError  = "Duplicate entry '0903333444' for key 'wp_vie_customer.uniq_phone'";
$threwRepoEx = false;
try {
    $customerRepo->update(1, ['phone' => '0903333444']);
} catch (RepositoryException $e) {
    $threwRepoEx = str_contains($e->getMessage(), 'Update failed:');
}
$assert('DATA-8: $wpdb->update() === false throws RepositoryException and leaves phone unchanged',
    $threwRepoEx && $wpdb->tables['wp_vie_customer']['rows'][1]['phone'] === '0901111222'
);

// RestRouter guardRepositoryErrors maps Duplicate entry to HTTP 409 with field='phone'
$refContainer = new ReflectionProperty(Container::class, 'instances');
$refContainer->setValue(null, [
    AuthMiddleware::class     => new class { public function authenticate(object $r): bool { return true; } },
    CustomerRepository::class => $customerRepo,
]);
$GLOBALS['bk_routes'] = [];
RestRouter::register();
$putCallback = null;
foreach ($GLOBALS['bk_routes']['vie/v1/customers/(?P<id>\\d+)'] ?? [] as $ep) {
    if ($ep['methods'] === 'PUT,PATCH') {
        $putCallback = $ep['callback'];
    }
}
$dupResp = $putCallback(new WP_REST_Request(['id' => 1], ['phone' => '0903333444', 'name' => 'Khách 1']));
$assert('DATA-8: RestRouter maps duplicate key RepositoryException on PUT /customers/{id} to 409 field=phone',
    $dupResp->get_status() === 409
    && ($dupResp->get_data()['errors'][0]['code'] ?? '') === 'duplicate_entry'
    && ($dupResp->get_data()['errors'][0]['field'] ?? '') === 'phone'
);
$wpdb->nextUpdateReturn = 1;

// ── DATA-5: SepayWebhookEventSchema two-space PRIMARY KEY  (id) ──
$wpdb->tables = [];
SepayWebhookEventSchema::install($wpdb);
$sepayDdl = $wpdb->tables['wp_vie_sepay_webhook_event']['ddl'] ?? '';
$assert('DATA-5: SepayWebhookEventSchema uses two-space PRIMARY KEY  (id)',
    str_contains($sepayDdl, 'PRIMARY KEY  (id),')
);

// Cleanup temp backup dir
foreach (glob($GLOBALS['bk_upload_dir'] . '/vie-backups/*') ?: [] as $f) {
    @unlink($f);
}
@unlink($GLOBALS['bk_upload_dir'] . '/vie-backups/.htaccess');
@rmdir($GLOBALS['bk_upload_dir'] . '/vie-backups');
@rmdir($GLOBALS['bk_upload_dir']);

echo "\n--- Backup, schema reset & repository update: {$passed} passed, {$failed} failed ---\n";
exit($failed === 0 ? 0 : 1);
