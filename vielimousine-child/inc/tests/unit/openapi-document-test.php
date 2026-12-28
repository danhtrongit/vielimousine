<?php
declare(strict_types=1);

/**
 * Tài liệu OpenAPI phải khớp với route, quyền, phạm vi khóa và giới hạn tần suất thật.
 */

require __DIR__ . '/../rest-stub.php';

use Vie\Container;
use Vie\Docs\OpenApiDocument;
use Vie\Docs\RateLimits;
use Vie\Http\RestRouter;
use Vie\Service\Auth\ApiKey\ApiScopes;
use Vie\Service\Auth\JwtService;

$pass = 0;
$fail = 0;

/** @param string[] $problems */
function check(string $label, array $problems): void
{
    global $pass, $fail;
    $problems === [] ? $pass++ : $fail++;
    echo ($problems === [] ? '  ok   ' : '  FAIL ') . $label . "\n";
    foreach (array_slice($problems, 0, 10) as $problem) {
        echo "         - {$problem}\n";
    }
}

/** Kiểm tra dữ liệu mẫu theo phần JSON Schema mà tài liệu dùng. */
function violations(mixed $value, array $schema, string $at): array
{
    global $doc;
    if (isset($schema['$ref'])) {
        $name = substr($schema['$ref'], strlen('#/components/schemas/'));
        return isset($doc['components']['schemas'][$name]) ? violations($value, $doc['components']['schemas'][$name], $at) : ["{$at}: thiếu schema {$name}"];
    }
    if (isset($schema['anyOf'])) {
        $all = array_map(static fn(array $s): array => violations($value, $s, $at), $schema['anyOf']);
        return in_array([], $all, true) ? [] : array_merge(...$all);
    }

    $types = (array) ($schema['type'] ?? []);
    $is    = static fn(string $type): bool => match ($type) {
        'null'    => $value === null,
        'boolean' => is_bool($value),
        'integer' => is_int($value),
        'number'  => is_int($value) || is_float($value),
        'string'  => is_string($value),
        'array'   => is_array($value) && array_is_list($value),
        'object'  => is_object($value) || (is_array($value) && ($value === [] || !array_is_list($value))),
        default   => false,
    };
    if ($types !== [] && array_filter($types, $is) === []) {
        return ["{$at}: " . json_encode($value) . ' không phải ' . implode('|', $types)];
    }

    $out = [];
    if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
        $out[] = "{$at}: " . json_encode($value) . ' ngoài enum';
    }
    if (is_string($value)) {
        if (isset($schema['pattern']) && preg_match('/' . $schema['pattern'] . '/u', $value) !== 1) {
            $out[] = "{$at}: '{$value}' sai pattern";
        }
        if (mb_strlen($value) > ($schema['maxLength'] ?? PHP_INT_MAX)) {
            $out[] = "{$at}: quá dài";
        }
    }
    if ((is_int($value) || is_float($value)) && ($value < ($schema['minimum'] ?? PHP_INT_MIN) || $value > ($schema['maximum'] ?? PHP_INT_MAX))) {
        $out[] = "{$at}: {$value} ngoài khoảng";
    }
    if (is_array($value) && array_is_list($value) && isset($schema['items'])) {
        foreach ($value as $i => $item) {
            array_push($out, ...violations($item, $schema['items'], "{$at}.{$i}"));
        }
    }
    if ($is('object')) {
        $value = (array) $value;
        foreach ($schema['required'] ?? [] as $name) {
            array_key_exists($name, $value) || $out[] = "{$at}: thiếu {$name}";
        }
        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            if (array_key_exists($name, $value)) {
                array_push($out, ...violations($value[$name], $property, "{$at}.{$name}"));
            }
        }
    }
    return $out;
}

RestStub::$options   = ['vie_jwt_secret' => base64_encode(str_repeat('k', 32))];
RestStub::$users     = [7 => new WP_User(7, 'nobody', ['read' => true])];
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
RestRouter::register();

$doc    = OpenApiDocument::build('https://example.test/wp-json/vie/v1');
$bearer = ['Authorization' => 'Bearer ' . Container::get(JwtService::class)->issueAccess(7, [])['token']];

$documented = [];
foreach ($doc['paths'] as $path => $methods) {
    foreach ($methods as $method => $operation) {
        $documented[strtoupper($method) . ' ' . $path] = $operation;
    }
}
$registered = [];
foreach (RestStub::$routes as $route) {
    $path = preg_replace('/\(\?P<(\w+)>[^)]*\)/', '{$1}', substr($route['route'], strlen('/vie/v1')));
    $registered[$route['method'] . ' ' . $path] = $route;
}

check('mọi route đã đăng ký đều có tài liệu', array_keys(array_diff_key($registered, $documented)));
check('mọi API trong tài liệu đều có route', array_keys(array_diff_key($documented, $registered)));

$scopes = $caps = $auths = $security = [];
foreach (array_intersect_key($documented, $registered) as $name => $operation) {
    $route    = $registered[$name];
    $expected = ApiScopes::forPattern($route['method'], substr($route['route'], strlen('/vie/v1')));
    if ($operation['x-vie-scope'] !== $expected) {
        $scopes[] = "{$name}: tài liệu " . json_encode($operation['x-vie-scope']) . ', thực tế ' . json_encode($expected);
    }

    // Hỏi permission_callback thật bằng tài khoản không có quyền nào để biết nó kiểm tra những quyền gì.
    RestStub::$askedCaps = [];
    $request = new WP_REST_Request($route['method'], $route['route'], $bearer);
    $allowed = ($route['permission'])($request);
    $asked   = RestStub::$askedCaps;
    RestStub::$askedCaps   = null;
    RestStub::$currentUser = 0;
    if ((array) ($operation['x-vie-capability'] ?? []) !== $asked) {
        $caps[] = "{$name}: tài liệu " . json_encode($operation['x-vie-capability']) . ', thực tế ' . json_encode($asked);
    }

    $open = $route['permission'] === '__return_true';
    if ($open !== ($operation['x-vie-auth'] !== 'user') || (!$open && $asked === [] && !$allowed)) {
        $auths[] = "{$name}: {$operation['x-vie-auth']}";
    }
    $schemes = array_merge(...array_map('array_keys', $operation['security'] ?: [[]]));
    $want    = $open ? [] : ($expected !== null ? ['ApiKeyAuth', 'BearerAuth'] : ['BearerAuth']);
    if ($schemes !== $want) {
        $security[] = $name;
    }
}
check('x-vie-scope khớp bảng phạm vi', $scopes);
check('x-vie-capability khớp permission_callback', $caps);
check('x-vie-auth khớp route', $auths);
check('security khớp cách xác thực', $security);

$ids      = array_column($documented, 'operationId');
$tagNames = array_column($doc['tags'], 'name');
check('operationId duy nhất và dùng được trong URL', array_merge(array_keys(array_filter(array_count_values($ids), static fn(int $n): bool => $n > 1)), preg_grep('/^[A-Za-z][A-Za-z0-9]*$/', $ids, PREG_GREP_INVERT)));
check('tag nào cũng được dùng và được khai báo', array_merge(array_diff($tagNames, array_merge(...array_column($documented, 'tags'))), array_diff(array_merge(...array_column($documented, 'tags')), $tagNames)));

$text = $params = $examples = $errors = $danger = [];
foreach ($documented as $name => $operation) {
    if (trim($operation['summary']) === '' || trim($operation['description']) === '') {
        $text[] = $name;
    }
    preg_match_all('/\{(\w+)\}/', $name, $m);
    $inPath = array_column(array_filter($operation['parameters'] ?? [], static fn(array $p): bool => $p['in'] === 'path'), 'name');
    if ($inPath !== $m[1]) {
        $params[] = "{$name}: tham số đường dẫn";
    }
    foreach ($operation['parameters'] ?? [] as $param) {
        if ($param['description'] === '' || !isset($param['schema']['type'])) {
            $params[] = "{$name}: {$param['name']}";
        }
        if (isset($param['example'])) {
            array_push($examples, ...violations($param['example'], $param['schema'], "{$name} {$param['name']}"));
        }
    }
    foreach ([$operation['requestBody'] ?? [], ...array_values($operation['responses'])] as $part) {
        $json = $part['content']['application/json'] ?? null;
        if (isset($json['example'])) {
            array_push($examples, ...violations($json['example'], $json['schema'], $name));
        }
        foreach ($json['examples'] ?? [] as $code => $example) {
            array_push($examples, ...violations($example['value'], $json['schema'], "{$name} {$code}"));
        }
    }
    $needs = $operation['x-vie-auth'] === 'user' ? [401] : [];
    $operation['x-vie-capability'] === null || $needs[] = 403;
    str_contains($name, '{id}') && $needs[] = 404;
    isset($operation['x-vie-rate-limit']) || $operation['x-vie-scope'] !== null ? $needs[] = 429 : null;
    foreach (array_diff($needs, array_keys($operation['responses'])) as $status) {
        $errors[] = "{$name}: {$status}";
    }
    if (str_starts_with($name, 'DELETE ') && !$operation['x-vie-danger']) {
        $danger[] = $name;
    }
}
foreach (['POST /backup/restore', 'POST /orders/{id}/send-checkin-code', 'POST /settings/email/test', 'POST /settings/hotel-sync/run', 'POST /orders/{id}/cancel'] as $name) {
    $documented[$name]['x-vie-danger'] || $danger[] = $name;
}
check('API nào cũng có tiêu đề và mô tả', $text);
check('tham số có kiểu và mô tả', $params);
check('dữ liệu mẫu đúng schema', $examples);
check('có mẫu lỗi 401, 403, 404, 429 khi cần', $errors);
check('thao tác nguy hiểm được đánh dấu', $danger);

// Số trong tài liệu phải bằng số trong lời gọi RateLimiter::check().
$limits = [];
$seen   = [];
$files  = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src/Http')), '/\.php$/');
foreach ($files as $file) {
    $source = file_get_contents($file->getPathname());
    preg_match_all("/if \(\\\$denied = RateLimiter::check\('(\w+)', ([^,]+), ([^)]+)\)/", $source, $calls, PREG_SET_ORDER);
    preg_match('/^namespace (.+);/m', $source, $ns);
    foreach ($calls as [, $bucket, $max, $window]) {
        $seen[] = $bucket;
        $class  = $ns[1] . '\\' . $file->getBasename('.php');
        $number = static function (string $code) use ($class): int {
            $code = preg_replace_callback('/(self|AuthController)::(\w+)/', static fn(array $m): string => (string) constant(($m[1] === 'self' ? $class : 'Vie\Http\Controllers\AuthController') . '::' . $m[2]), $code);
            return (int) array_product(array_map(static fn(string $n): int => (int) (defined(trim($n)) ? constant(trim($n)) : trim($n)), explode('*', $code)));
        };
        $entry = RateLimits::BUCKETS[$bucket] ?? null;
        if ($entry === null || $entry[1] !== $number($max) || $entry[2] !== $number($window)) {
            $limits[] = "{$bucket}: mã nguồn {$number($max)}/{$number($window)}, tài liệu " . json_encode($entry);
        }
    }
}
check('giới hạn tần suất khớp mã nguồn', array_merge($limits, array_diff(array_keys(RateLimits::BUCKETS), $seen)));

$json = json_encode($doc);
check('xuất được JSON, có máy chủ và cách xác thực', $json !== false && $doc['servers'][0]['url'] === 'https://example.test/wp-json/vie/v1' && isset($doc['components']['securitySchemes']['ApiKeyAuth'], $doc['components']['securitySchemes']['BearerAuth']) ? [] : ['thiếu']);

echo "\n--- OpenAPI: " . count($documented) . " API, {$pass} passed, {$fail} failed ---\n";
exit($fail === 0 ? 0 : 1);
