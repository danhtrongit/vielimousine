<?php
declare(strict_types=1);

/** Offline regression coverage for the production SchemaManager and schema DDL. */

$GLOBALS['schema_test_options'] = [];
$GLOBALS['schema_test_updates'] = [];

function get_option(string $name, mixed $default = false): mixed
{
    return array_key_exists($name, $GLOBALS['schema_test_options'])
        ? $GLOBALS['schema_test_options'][$name]
        : $default;
}

function update_option(string $name, mixed $value, bool $autoload = true): bool
{
    $GLOBALS['schema_test_options'][$name] = $value;
    $GLOBALS['schema_test_updates'][] = [$name, $value, $autoload];
    return true;
}

/** The small WordPress database surface used by actual schema installers. */
class wpdb
{
    public string $last_error = '';
    public array $tables = [];
    public array $ddl = [];
    public array $inventoryQueries = [];
    public array $failCreate = [];
    public bool $errorsSuppressed = false;

    public function __construct(public string $prefix = 'wp_') {}

    public function get_charset_collate(): string
    {
        return 'DEFAULT CHARACTER SET utf8mb4';
    }

    public function esc_like(string $text): string
    {
        return addcslashes($text, '_%\\');
    }

    public function prepare(string $sql, mixed ...$arguments): string
    {
        $index = 0;
        return (string) preg_replace_callback('/%s/', static function () use (&$index, $arguments): string {
            if (!array_key_exists($index, $arguments)) {
                throw new RuntimeException('Missing SQL argument');
            }
            return "'" . str_replace("'", "''", (string) $arguments[$index++]) . "'";
        }, $sql);
    }

    public function suppress_errors(bool $suppress = true): bool
    {
        $previous = $this->errorsSuppressed;
        $this->errorsSuppressed = $suppress;
        return $previous;
    }

    public function get_col(string $sql): array
    {
        $this->inventoryQueries[] = $sql;
        if (!preg_match("/^SHOW TABLES LIKE '((?:''|[^'])*)'$/i", trim($sql), $match)) {
            throw new RuntimeException('Unexpected inventory SQL: ' . $sql);
        }
        $like = str_replace("''", "'", $match[1]);
        $regex = '';
        $escaped = false;
        foreach (str_split($like) as $character) {
            if ($escaped) {
                $regex .= preg_quote($character, '/');
                $escaped = false;
            } elseif ($character === '\\') {
                $escaped = true;
            } elseif ($character === '%') {
                $regex .= '.*';
            } elseif ($character === '_') {
                $regex .= '.';
            } else {
                $regex .= preg_quote($character, '/');
            }
        }
        if ($escaped) {
            $regex .= '\\\\';
        }
        $this->last_error = '';
        return array_values(array_filter(array_keys($this->tables), static fn(string $table): bool =>
            preg_match('/^' . $regex . '$/D', $table) === 1
        ));
    }
}

/** Simulates MySQL's result of the real CREATE TABLE statement passed to dbDelta. */
function dbDelta(string $sql): array
{
    $wpdb = $GLOBALS['wpdb'];
    if (!preg_match('/^\s*CREATE TABLE\s+`?([a-zA-Z0-9_]+)`?\s*\(/i', $sql, $match)) {
        throw new RuntimeException('Unexpected dbDelta SQL');
    }
    $table = $match[1];
    $wpdb->ddl[] = $sql;
    $failure = $wpdb->failCreate[$table] ?? null;
    if ($failure === 'silent') {
        $wpdb->last_error = '';
        return [];
    }
    if ($failure === 'error') {
        $wpdb->last_error = 'simulated CREATE TABLE failure';
        return [];
    }
    $wpdb->tables[$table] = true;
    $wpdb->last_error = $failure === 'error_after_create' ? 'simulated CREATE TABLE failure' : '';
    return [$table => 'Created table ' . $table];
}

require __DIR__ . '/../../bootstrap.php';

use Vie\Schema\SchemaManager;

/** @return array<string,string> Versions from production schema classes. */
function schemaTestVersions(): array
{
    $schemas = (new ReflectionClass(SchemaManager::class))->getReflectionConstant('SCHEMAS')->getValue();
    $versions = [];
    foreach ($schemas as $key => $class) {
        $versions[$key] = $class::VERSION;
    }
    return $versions;
}

function schemaTestResetRunFlag(): void
{
    (new ReflectionClass(SchemaManager::class))->getProperty('ran')->setValue(null, false);
}

/** @return wpdb A ready database with all production tables and companion receipt. */
function schemaTestFixture(string $prefix = 'wp_'): wpdb
{
    schemaTestResetRunFlag();
    $wpdb = new wpdb($prefix);
    foreach (array_keys(schemaTestVersions()) as $table) {
        $wpdb->tables[$prefix . $table] = true;
    }
    $wpdb->tables[$prefix . 'vie_booking_quote_payment_receipt'] = true;
    $GLOBALS['wpdb'] = $wpdb;
    $GLOBALS['schema_test_options'] = [
        'vie_schema_versions' => schemaTestVersions(),
        'vie_drop_product_code_v1' => 'done',
        'vie_backfill_customer_booking_count_v1' => 'done',
        'vie_order_draft_columns_v1' => 'done',
        'vie_booking_quote_customer_id_v1' => 'done',
    ];
    $GLOBALS['schema_test_updates'] = [];
    return $wpdb;
}

function schemaTestDdlContains(wpdb $wpdb, string $table): bool
{
    foreach ($wpdb->ddl as $sql) {
        if (preg_match('/^\s*CREATE TABLE\s+`?' . preg_quote($table, '/') . '`?\s*\(/i', $sql)) {
            return true;
        }
    }
    return false;
}

$passed = 0;
$failed = 0;
$assert = static function (string $label, bool $condition) use (&$passed, &$failed): void {
    echo '  ' . ($condition ? '✓ ' : '✗ ') . $label . "\n";
    $condition ? $passed++ : $failed++;
};

$versions = schemaTestVersions();
$wpdb = schemaTestFixture();
SchemaManager::install();
$assert('matching versions with all tables perform no DDL', $wpdb->ddl === []);
$assert('matching versions leave version option untouched', $GLOBALS['schema_test_updates'] === []);
$assert('one escaped-prefix inventory query checks a healthy installation',
    count($wpdb->inventoryQueries) === 1 && str_contains($wpdb->inventoryQueries[0], "wp\\_vie\\_%"));

$wpdb = schemaTestFixture();
$GLOBALS['schema_test_options']['vie_schema_versions']['vie_hotel'] = '1.0.0';
SchemaManager::install();
$hotelDdl = implode("\\n", $wpdb->ddl);
$assert('hotel schema migration declares the breakfast default',
    str_contains($hotelDdl, "breakfast_type VARCHAR(20) NOT NULL DEFAULT 'buffet'"));
$assert('hotel schema migration stamps the new version',
    get_option('vie_schema_versions')['vie_hotel'] === $versions['vie_hotel']);

$wpdb = schemaTestFixture();
unset($wpdb->tables['wp_vie_booking_quote']);
SchemaManager::install();
$assert('missing quote table is recreated despite matching version',
    isset($wpdb->tables['wp_vie_booking_quote']) && schemaTestDdlContains($wpdb, 'wp_vie_booking_quote'));
$assert('recreated quote keeps its current version',
    get_option('vie_schema_versions')['vie_booking_quote'] === $versions['vie_booking_quote']);

$wpdb = schemaTestFixture();
unset($wpdb->tables['wp_vie_booking_quote_payment_receipt']);
SchemaManager::install();
$assert('missing payment receipt is recreated despite matching intent version',
    isset($wpdb->tables['wp_vie_booking_quote_payment_receipt'])
    && schemaTestDdlContains($wpdb, 'wp_vie_booking_quote_payment_receipt'));
$assert('payment version remains current only after both ledgers exist',
    get_option('vie_schema_versions')['vie_booking_quote_payment'] === $versions['vie_booking_quote_payment']);

$wpdb = schemaTestFixture();
unset($wpdb->tables['wp_vie_booking_quote']);
$wpdb->failCreate['wp_vie_booking_quote'] = 'silent';
SchemaManager::install();
$assert('silent failed create clears stale quote version',
    !isset(get_option('vie_schema_versions')['vie_booking_quote']) && !isset($wpdb->tables['wp_vie_booking_quote']));
$assert('failed create restores error-suppression state', $wpdb->errorsSuppressed === false);
unset($wpdb->failCreate['wp_vie_booking_quote']);
SchemaManager::install();
$assert('same-process retry installs quote and restores version',
    isset($wpdb->tables['wp_vie_booking_quote'])
    && get_option('vie_schema_versions')['vie_booking_quote'] === $versions['vie_booking_quote']
    && count($wpdb->ddl) === 2);

$wpdb = schemaTestFixture();
unset($wpdb->tables['wp_vie_booking_quote_payment_receipt']);
$wpdb->failCreate['wp_vie_booking_quote_payment_receipt'] = 'error';
SchemaManager::install();
$assert('receipt create error clears payment version even when intent exists',
    !isset(get_option('vie_schema_versions')['vie_booking_quote_payment'])
    && isset($wpdb->tables['wp_vie_booking_quote_payment'])
    && !isset($wpdb->tables['wp_vie_booking_quote_payment_receipt']));
unset($wpdb->failCreate['wp_vie_booking_quote_payment_receipt']);
SchemaManager::install();
$assert('retry restores both ledgers and payment version',
    isset($wpdb->tables['wp_vie_booking_quote_payment_receipt'])
    && get_option('vie_schema_versions')['vie_booking_quote_payment'] === $versions['vie_booking_quote_payment']);

$wpdb = schemaTestFixture();
unset($wpdb->tables['wp_vie_booking_quote']);
$wpdb->failCreate['wp_vie_booking_quote'] = 'error_after_create';
SchemaManager::install();
$assert('database error prevents version stamp even if table appeared',
    isset($wpdb->tables['wp_vie_booking_quote'])
    && !isset(get_option('vie_schema_versions')['vie_booking_quote']));

$wpdb = schemaTestFixture('tenant_7_');
unset($wpdb->tables['tenant_7_vie_hotel']);
$wpdb->tables['tenantX7_vie_hotel'] = true;
SchemaManager::install();
$assert('alternate prefix repairs its own table despite LIKE wildcard decoy',
    isset($wpdb->tables['tenant_7_vie_hotel'])
    && schemaTestDdlContains($wpdb, 'tenant_7_vie_hotel')
    && count($wpdb->ddl) === 1);
$assert('alternate prefix inventory escapes underscores',
    str_contains($wpdb->inventoryQueries[0], 'tenant\\_7\\_vie\\_%'));

$wpdb = schemaTestFixture();
$GLOBALS['schema_test_options']['vie_schema_versions'] = 'corrupt-version-map';
SchemaManager::install();
$stored = get_option('vie_schema_versions');
$assert('malformed version option is repaired from production schemas',
    is_array($stored) && $stored === $versions && count($wpdb->ddl) >= count($versions));

/** Adds a real SQLite vie_order table so the booking_quote_id backfill runs actual SQL. */
class schemaBackfillWpdb extends wpdb
{
    /** @var list<string> */
    public array $queries = [];
    /** Substring of SQL that should fail like a MySQL error (null/false + last_error). */
    public ?string $failSqlContaining = null;

    public function __construct(public PDO $pdo, string $prefix = 'wp_')
    {
        parent::__construct($prefix);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    public function prepare(string $sql, mixed ...$arguments): string
    {
        $index = 0;
        return (string) preg_replace_callback('/%([ds])/', function (array $m) use (&$index, $arguments): string {
            if (!array_key_exists($index, $arguments)) {
                throw new RuntimeException('Missing SQL argument');
            }
            $value = $arguments[$index++];
            return $m[1] === 'd' ? (string) (int) $value : $this->pdo->quote((string) $value);
        }, $sql);
    }

    public function get_results(string $sql, string $output = 'ARRAY_A'): ?array
    {
        unset($output);
        $this->queries[] = $sql;
        if ($this->failSqlContaining !== null && str_contains($sql, $this->failSqlContaining)) {
            $this->last_error = 'simulated SELECT failure';
            return null;
        }
        try {
            $this->last_error = '';
            return $this->pdo->query($sql)->fetchAll();
        } catch (Throwable $e) {
            $this->last_error = $e->getMessage();
            return null;
        }
    }

    public function query(string $sql): int|false
    {
        $this->queries[] = $sql;
        if ($this->failSqlContaining !== null && str_contains($sql, $this->failSqlContaining)) {
            $this->last_error = 'simulated UPDATE failure';
            return false;
        }
        try {
            $this->last_error = '';
            return (int) $this->pdo->exec($sql);
        } catch (Throwable $e) {
            $this->last_error = $e->getMessage();
            return false;
        }
    }
}

/** @param list<array{0:?int,1:?string}> $rows [booking_quote_id, draft_payload] */
function schemaBackfillFixture(array $rows, bool $withColumn = true): schemaBackfillWpdb
{
    $base = schemaTestFixture();
    $pdo  = new PDO('sqlite::memory:');
    $pdo->exec($withColumn
        ? 'CREATE TABLE wp_vie_order (id INTEGER PRIMARY KEY AUTOINCREMENT, booking_quote_id INTEGER DEFAULT NULL, draft_payload TEXT DEFAULT NULL)'
        : 'CREATE TABLE wp_vie_order (id INTEGER PRIMARY KEY AUTOINCREMENT, draft_payload TEXT DEFAULT NULL)');
    $pdo->beginTransaction();
    $insert = $withColumn
        ? $pdo->prepare('INSERT INTO wp_vie_order (booking_quote_id, draft_payload) VALUES (?, ?)')
        : $pdo->prepare('INSERT INTO wp_vie_order (draft_payload) VALUES (?)');
    foreach ($rows as [$quoteId, $payload]) {
        $insert->execute($withColumn ? [$quoteId, $payload] : [$payload]);
    }
    $pdo->commit();
    $wpdb = new schemaBackfillWpdb($pdo);
    $wpdb->tables = $base->tables;
    $GLOBALS['wpdb'] = $wpdb;
    $GLOBALS['schema_test_options']['vie_order_booking_quote_id_v1'] = 'done';
    $GLOBALS['schema_test_options']['vie_normalize_phones_v1'] = 'done';
    return $wpdb;
}

/** @return array<int,?int> id => booking_quote_id */
function schemaBackfillColumn(schemaBackfillWpdb $wpdb): array
{
    $out = [];
    foreach ($wpdb->pdo->query('SELECT id, booking_quote_id FROM wp_vie_order ORDER BY id')->fetchAll() as $row) {
        $out[(int) $row['id']] = $row['booking_quote_id'] === null ? null : (int) $row['booking_quote_id'];
    }
    return $out;
}

$backfillFlag = SchemaManager::ORDER_BOOKING_QUOTE_BACKFILL_OPTION;
$assert('backfill flag is registered with the one-shot migration options (reset on restore)',
    in_array($backfillFlag, SchemaManager::MIGRATION_OPTIONS, true));

$previousErrorLog = ini_set('error_log', '/dev/null');

$legacyRows = [
    [null, '{"quote_id":11,"wizard":{"step":3}}'],          // 1 -> 11
    [null, '{"booking_quote_id":"12","quote_id":99}'],      // 2 -> 12 (booking_quote_id wins)
    [null, '{"wizard":{"quote_id":13}}'],                   // 3 nested only -> stays NULL
    [null, null],                                           // 4 no payload -> NULL
    [50,   '{"quote_id":51}'],                              // 5 already linked -> unchanged
    [null, 'not json quote_id'],                            // 6 invalid JSON -> NULL
    [null, '{"quote_id":0}'],                               // 7 non-positive -> NULL
];
for ($i = 0; $i < 1100; $i++) {                            // 8..1107 -> spans three 500-row batches
    $legacyRows[] = [null, '{"quote_id":' . (1000 + $i) . '}'];
}
$wpdb = schemaBackfillFixture($legacyRows);
SchemaManager::install();
$column = schemaBackfillColumn($wpdb);
$batchedSelects = array_values(array_filter($wpdb->queries, static fn(string $q): bool =>
    str_contains($q, 'SELECT id, draft_payload') && str_contains($q, 'LIMIT 500')));
$assert('backfill copies top-level booking_quote_id / quote_id from draft_payload into the column',
    $column[1] === 11 && $column[2] === 12 && $column[5] === 50);
$assert('backfill leaves nested, empty, invalid or non-positive payload links NULL',
    $column[3] === null && $column[4] === null && $column[6] === null && $column[7] === null);
$assert('backfill pages through every legacy row in 500-row keyset batches',
    $column[8] === 1000 && $column[1107] === 2099 && count($batchedSelects) === 3
    && str_contains($batchedSelects[1], 'id > 502') && str_contains($batchedSelects[2], 'id > 1002'));
$assert('backfill uses no JSON SQL functions',
    !array_filter($wpdb->queries, static fn(string $q): bool => stripos($q, 'JSON_') !== false));
$assert('successful backfill marks its flag done (not autoloaded)',
    get_option($backfillFlag) === 'done'
    && in_array([$backfillFlag, 'done', false], $GLOBALS['schema_test_updates'], true));
$queriesAfterFirst = count($wpdb->queries);
schemaTestResetRunFlag();
SchemaManager::install();
$assert('completed backfill is not re-run', count($wpdb->queries) === $queriesAfterFirst);

$wpdb = schemaBackfillFixture([[null, '{"quote_id":21}'], [null, '{"quote_id":22}']]);
$wpdb->failSqlContaining = 'UPDATE';
SchemaManager::install();
$assert('failed UPDATE leaves the backfill flag unset',
    get_option($backfillFlag) !== 'done'
    && !in_array($backfillFlag, array_column($GLOBALS['schema_test_updates'], 0), true));
$assert('failed backfill restores error suppression', $wpdb->errorsSuppressed === false);
$wpdb->failSqlContaining = null;
schemaTestResetRunFlag();
SchemaManager::install();
$column = schemaBackfillColumn($wpdb);
$assert('backfill retries after a failure and then completes',
    $column[1] === 21 && $column[2] === 22 && get_option($backfillFlag) === 'done');

$wpdb = schemaBackfillFixture([[null, '{"quote_id":31}']]);
$wpdb->failSqlContaining = 'SELECT id, draft_payload';
SchemaManager::install();
$assert('failed batch SELECT leaves the backfill flag unset', get_option($backfillFlag) !== 'done');

$wpdb = schemaBackfillFixture([[null, '{"quote_id":41}']], false);
SchemaManager::install();
$assert('missing booking_quote_id column (SQL error) leaves the backfill flag unset',
    get_option($backfillFlag) !== 'done' && $wpdb->last_error !== '');

$wpdb = schemaBackfillFixture([[null, '{"quote_id":51}']]);
unset($GLOBALS['schema_test_options']['vie_order_booking_quote_id_v1']);
$wpdb->queries = [];
schemaTestResetRunFlag();
(new ReflectionMethod(SchemaManager::class, 'backfillOrderBookingQuoteId'))->invoke(null);
$assert('backfill waits for the booking_quote_id column migration',
    $wpdb->queries === [] && get_option($backfillFlag) !== 'done');

ini_set('error_log', $previousErrorLog === false ? '' : $previousErrorLog);

echo "\n--- Schema manager: {$passed} passed, {$failed} failed ---\n";
exit($failed === 0 ? 0 : 1);
