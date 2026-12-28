<?php
declare(strict_types=1);

/**
 * API access E2E — API key, phạm vi quyền (scope), luồng token và tài liệu OpenAPI.
 *
 * Gọi HTTP thật vào site đang chạy, vì header, cookie, CORS và thứ tự xác thực
 * không kiểm được đầy đủ bằng rest_do_request().
 *
 * Chạy: wp eval-file inc/tests/api-access-e2e.php
 * Chỉ chạy trên site local. Đổi địa chỉ gọi bằng biến môi trường VIE_E2E_BASE_URL.
 */

if (!isset($GLOBALS['wpdb'])) {
    throw new RuntimeException('api-access-e2e must run inside WP context');
}

$wpdb = $GLOBALS['wpdb'];
$pass = $pass ?? 0;
$fail = $fail ?? 0;

$assert = function (string $name, bool $cond, string $detail = '') use (&$pass, &$fail): void {
    if ($cond) {
        echo "  ✓ {$name}\n";
        $pass++;
    } else {
        echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
        $fail++;
    }
};

$root = rtrim((string) (getenv('VIE_E2E_BASE_URL') ?: home_url()), '/');
$host = (string) parse_url($root, PHP_URL_HOST);
if (!in_array($host, ['127.0.0.1', 'localhost'], true) && !preg_match('/\.(local|test|localhost)$/', $host)) {
    throw new RuntimeException("api-access-e2e chỉ chạy trên site local, không chạy với {$host}");
}
$api = $root . '/wp-json/' . VIE_API_NAMESPACE;

/** Xoá bộ đếm rate limit để các nhóm test không ảnh hưởng nhau. */
$resetLimits = static function () use ($wpdb): void {
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%vie\\_%' OR option_name LIKE '\\_transient\\_timeout\\_%vie\\_%'");
    delete_option(\Vie\Cron\SecuritySweep::OPTION_BLOCKED_IPS);
};

/** @return array{status:int,headers:array<string,string[]>,body:string,json:mixed} */
$http = static function (string $method, string $url, array $headers = [], mixed $body = null): array {
    $out  = [];
    $curl = curl_init($url);
    $list = ['Accept: application/json'];
    foreach ($headers as $k => $v) {
        $list[] = $v === '' ? "{$k};" : "{$k}: {$v}";
    }
    if ($body !== null) {
        $list[] = 'Content-Type: application/json';
        curl_setopt($curl, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
    }
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_NOBODY         => $method === 'HEAD',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => $list,
        CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$out): int {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $out[strtolower(trim($k))][] = trim($v);
            }
            return strlen($line);
        },
    ]);
    $raw = curl_exec($curl);
    if ($raw === false) {
        throw new RuntimeException("{$method} {$url}: " . curl_error($curl));
    }
    return [
        'status'  => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
        'headers' => $out,
        'body'    => (string) $raw,
        'json'    => json_decode((string) $raw, true),
    ];
};
$show = static fn (array $r): string => $r['status'] . ' ' . substr($r['body'], 0, 200);

\Vie\Service\Auth\RoleInstaller::install();
$password = 'E2e!' . bin2hex(random_bytes(8));
$mkUser = static function (string $login, string $role) use ($password): int {
    $id = username_exists($login) ?: wp_insert_user([
        'user_login' => $login, 'user_pass' => $password, 'user_email' => "{$login}@example.test", 'role' => $role,
    ]);
    $id = (int) $id;
    (new WP_User($id))->set_role($role);
    wp_set_password($password, $id);
    return $id;
};
$adminId   = $mkUser('e2e_api_admin', 'administrator');
$creatorId = $mkUser('e2e_api_creator', 'administrator');
$salesId   = $mkUser('e2e_api_sales', 'vie_sales');
$hmId      = $mkUser('e2e_api_hm', 'vie_hotel_manager');
$subId     = $mkUser('e2e_api_sub', 'subscriber');
$jwtFor = static function (int $id): string {
    $caps = array_keys(array_filter((new WP_User($id))->allcaps));
    return (string) \Vie\Container::get(\Vie\Service\Auth\JwtService::class)->issueAccess($id, $caps)['token'];
};
$admin = ['Authorization' => 'Bearer ' . $jwtFor($adminId)];
$createdKeys = [];
$mkKey = static function (array $scopes, ?array $auth = null) use ($http, $api, $admin, &$createdKeys): array {
    $r = $http('POST', "{$api}/api-keys", $auth ?? $admin, ['name' => 'E2E ' . implode(',', array_slice($scopes, 0, 2)), 'scopes' => $scopes, 'expires_at' => null]);
    if ($r['status'] !== 201 || empty($r['json']['data']['key'])) {
        throw new RuntimeException('Không tạo được API key: ' . $r['status'] . ' ' . substr($r['body'], 0, 300));
    }
    $createdKeys[] = (int) $r['json']['data']['id'];
    return $r['json']['data'];
};
$resetLimits();

// --- 1. Quản lý key ---
echo "Scenario 1: Quyền vie_manage_api và quản lý key\n";
$assert('administrator có vie_manage_api', user_can($adminId, 'vie_manage_api'));
$assert('sale không có vie_manage_api', !user_can($salesId, 'vie_manage_api'));
$assert('quản lý khách sạn không có vie_manage_api', !user_can($hmId, 'vie_manage_api'));
foreach (['ẩn danh' => [], 'sale' => ['Authorization' => 'Bearer ' . $jwtFor($salesId)], 'quản lý khách sạn' => ['Authorization' => 'Bearer ' . $jwtFor($hmId)]] as $who => $auth) {
    foreach ([['GET', '/api-keys', null], ['POST', '/api-keys', ['name' => 'x', 'scopes' => ['orders:read'], 'expires_at' => null]], ['GET', '/api-keys/scopes', null], ['POST', '/api-keys/1/revoke', null], ['GET', '/docs/openapi', null]] as [$m, $p, $b]) {
        $r = $http($m, $api . $p, $auth, $b);
        $assert("{$who} bị chặn {$m} {$p}", in_array($r['status'], [401, 403], true), $show($r));
    }
}

$r = $http('GET', "{$api}/api-keys/scopes", $admin);
$scopes = is_array($r['json']['data'] ?? null) ? $r['json']['data'] : [];
$assert('GET /api-keys/scopes trả danh sách', $r['status'] === 200 && $scopes !== [], $show($r));
$allScopes = array_column($scopes, 'key');
$badShape = array_filter($scopes, static fn ($s) => array_diff(['key', 'resource', 'access', 'label', 'description', 'sensitive'], array_keys($s)) !== []
    || $s['key'] !== $s['resource'] . ':' . $s['access'] || !in_array($s['access'], ['read', 'write'], true) || !is_bool($s['sensitive']));
$assert('mỗi scope đúng cấu trúc', $badShape === [], (string) json_encode(array_values($badShape)));
$sensitive = array_column(array_filter($scopes, static fn ($s) => $s['sensitive']), 'resource');
foreach (['orders', 'customers', 'payments', 'pricing'] as $res) {
    $assert("scope {$res} được đánh dấu nhạy cảm", in_array($res, $sensitive, true), implode(',', array_unique($sensitive)));
}
$leaked = preg_grep('/^(users|settings|backup|api-keys|docs|auth|tokens)/', $allScopes);
$assert('không có scope cho tài nguyên cấm', $leaked === [], implode(',', (array) $leaked));

$k = $mkKey(['orders:read']);
$fields = ['id', 'name', 'prefix', 'scopes', 'status', 'expires_at', 'last_used_at', 'last_used_ip', 'created_at', 'created_by', 'revoked_at'];
$assert('key có tiền tố vie_ và đủ dài', str_starts_with($k['key'], 'vie_') && strlen($k['key']) >= 36);
$assert('ApiKey đủ trường khi tạo', array_diff($fields, array_keys($k)) === [], implode(',', array_diff($fields, array_keys($k))));
$assert('created_by đúng người tạo', (int) ($k['created_by']['id'] ?? 0) === $adminId);
$r = $http('GET', "{$api}/api-keys", $admin);
$row = array_values(array_filter((array) ($r['json']['data'] ?? []), static fn ($x) => (int) $x['id'] === (int) $k['id']))[0] ?? [];
$assert('key có trong danh sách, đủ trường, không có trường lạ', $row !== [] && array_diff($fields, array_keys($row)) === [] && array_diff(array_keys($row), $fields) === [], implode(',', array_keys($row)));
$assert('danh sách không lộ key và hash', !str_contains($r['body'], $k['key']) && !str_contains($r['body'], hash('sha256', $k['key'])));
$plain = 0;
foreach ($wpdb->get_col("SHOW TABLES LIKE '{$wpdb->prefix}vie\\_%'") as $table) {
    foreach ($wpdb->get_results("SELECT * FROM `{$table}`", ARRAY_A) as $dbRow) {
        $plain += str_contains((string) json_encode($dbRow), $k['key']) ? 1 : 0;
    }
}
$assert('DB và nhật ký không lưu key gốc', $plain === 0);
$bad = [
    'thiếu tên' => ['scopes' => ['orders:read']], 'tên rỗng' => ['name' => ' ', 'scopes' => ['orders:read']],
    'scope rỗng' => ['name' => 'x', 'scopes' => []], 'scope lạ' => ['name' => 'x', 'scopes' => ['orders:read', 'users:read']],
    'scope sai kiểu' => ['name' => 'x', 'scopes' => 'orders:read'], 'scope lồng mảng' => ['name' => 'x', 'scopes' => [['orders:read']]],
    'hạn quá khứ' => ['name' => 'x', 'scopes' => ['orders:read'], 'expires_at' => '2020-01-01'],
    'hạn sai định dạng' => ['name' => 'x', 'scopes' => ['orders:read'], 'expires_at' => '31/12/2099'],
    'hạn không tồn tại' => ['name' => 'x', 'scopes' => ['orders:read'], 'expires_at' => '2099-02-31'],
];
foreach ($bad as $name => $payload) {
    $r = $http('POST', "{$api}/api-keys", $admin, $payload);
    $assert("tạo key bị từ chối 422: {$name}", $r['status'] === 422 && ($r['json']['success'] ?? null) === false, $show($r));
}

// --- 2. Tài liệu OpenAPI khớp route thật ---
echo "\nScenario 2: OpenAPI khớp route đã đăng ký\n";
$r = $http('GET', "{$api}/docs/openapi", $admin);
$doc = is_array($r['json']) ? $r['json'] : [];
$assert('trả OpenAPI 3.1 nguyên bản', $r['status'] === 200 && str_starts_with((string) ($doc['openapi'] ?? ''), '3.1'), $show($r));
$assert('servers[0].url đúng', ($doc['servers'][0]['url'] ?? '') === untrailingslashit(rest_url(VIE_API_NAMESPACE)), (string) ($doc['servers'][0]['url'] ?? ''));
$operations = [];
foreach ((array) ($doc['paths'] ?? []) as $path => $item) {
    foreach ($item as $m => $op) {
        if (in_array($m, ['get', 'post', 'put', 'patch', 'delete'], true)) {
            $operations[strtoupper($m) . ' ' . $path] = $op;
        }
    }
}
$registered = [];
foreach (rest_get_server()->get_routes(VIE_API_NAMESPACE) as $route => $handlers) {
    $path = (string) preg_replace('/\(\?P<([a-z_]+)>.*?\)(?=\/|$)/', '{$1}', substr($route, strlen('/' . VIE_API_NAMESPACE)));
    if ($path === '') {
        continue;
    }
    foreach ($handlers as $handler) {
        foreach (array_keys((array) ($handler['methods'] ?? [])) as $m) {
            $registered["{$m} {$path}"] = true;
        }
    }
}
$missing = array_keys(array_diff_key($registered, $operations));
$extra   = array_keys(array_diff_key($operations, $registered));
$assert('mọi route đều có tài liệu (' . count($registered) . ')', $missing === [], implode('; ', $missing));
$assert('không có tài liệu cho route không tồn tại', $extra === [], implode('; ', $extra));

// --- 3. Ma trận scope ---
echo "\nScenario 3: Ma trận scope\n";
$allKey = $mkKey($allScopes);
$forbidden = '#^/(users|settings|backup|api-keys|docs|auth|tokens)(/|$)#';
$fill = static fn (string $path): string => (string) preg_replace(['/\{public_id\}/', '/\{[a-z_]+\}/'], [str_repeat('0', 32), '999999999'], $path);
$errors = ['denied' => [], 'forbidden' => [], 'without' => [], 'only' => [], 'method' => []];
$tested = 0;
foreach ($operations as $name => $op) {
    [$m, $path] = explode(' ', $name, 2);
    $scope = $op['x-vie-scope'] ?? null;
    $body  = $m === 'GET' ? null : '{}';
    $url   = $api . $fill($path);
    if (preg_match($forbidden, $path) && $scope !== null) {
        $errors['forbidden'][] = "{$name} có scope {$scope}";
    }
    $resetLimits();
    if ($scope === null) {
        $r = $http($m, $url, ['X-API-Key' => $allKey['key']], $body);
        if (!in_array($r['status'], [401, 403], true)) {
            $errors['denied'][] = "{$name} → {$r['status']}";
        }
        $tested++;
        continue;
    }
    if (!str_ends_with($scope, $m === 'GET' ? ':read' : ':write')) {
        $errors['method'][] = "{$name} dùng {$scope}";
    }
    $without = $scopeKeys["!{$scope}"] ??= $mkKey(array_values(array_diff($allScopes, [$scope])));
    $only    = $scopeKeys[$scope] ??= $mkKey([$scope]);
    $r = $http($m, $url, ['X-API-Key' => $without['key']], $body);
    if ($r['status'] !== 403) {
        $errors['without'][] = "{$name} thiếu {$scope} → {$r['status']}";
    }
    $r = $http($m, $url, ['X-API-Key' => $only['key']], $body);
    if (in_array($r['status'], [401, 403, 429], true) || $r['status'] >= 500) {
        $errors['only'][] = "{$name} chỉ có {$scope} → {$r['status']}";
    }
    $tested += 2;
}
$assert("đã gọi {$tested} lượt", $tested > 100);
$assert('route không có scope bị từ chối dù key đủ mọi scope', $errors['denied'] === [], implode('; ', $errors['denied']));
$assert('tài nguyên cấm không có scope trong tài liệu', $errors['forbidden'] === [], implode('; ', $errors['forbidden']));
$assert('GET dùng :read, còn lại dùng :write', $errors['method'] === [], implode('; ', $errors['method']));
$assert('thiếu đúng scope → 403', $errors['without'] === [], implode('; ', $errors['without']));
$assert('chỉ cần đúng scope là gọi được', $errors['only'] === [], implode('; ', $errors['only']));

// --- 4. Key không hợp lệ không được rơi về JWT/cookie ---
echo "\nScenario 4: Key không hợp lệ, hết hạn, thu hồi, người tạo mất quyền\n";
$resetLimits();
$expiry = time() + 3600;
$cookie = LOGGED_IN_COOKIE . '=' . rawurlencode(wp_generate_auth_cookie($adminId, $expiry, 'logged_in', $sessionToken = WP_Session_Tokens::get_instance($adminId)->create($expiry)));
$_COOKIE[LOGGED_IN_COOKIE] = rawurldecode(substr($cookie, strlen(LOGGED_IN_COOKIE) + 1));
wp_set_current_user($adminId);
$nonce = wp_create_nonce('wp_rest');
$r = $http('GET', "{$api}/orders", ['Cookie' => $cookie, 'X-WP-Nonce' => $nonce]);
$assert('đối chứng: cookie + nonce gọi được khi không có key', $r['status'] === 200, $show($r));

$revoked = $mkKey(['orders:read']);
$r1 = $http('POST', "{$api}/api-keys/{$revoked['id']}/revoke", $admin);
$r2 = $http('POST', "{$api}/api-keys/{$revoked['id']}/revoke", $admin);
$assert('thu hồi trả status revoked', $r1['status'] === 200 && ($r1['json']['data']['status'] ?? '') === 'revoked' && !empty($r1['json']['data']['revoked_at']), $show($r1));
$assert('thu hồi lần hai giữ nguyên kết quả', $r2['status'] === 200 && ($r2['json']['data']['revoked_at'] ?? '') === ($r1['json']['data']['revoked_at'] ?? null), $show($r2));
$assert('thu hồi key không tồn tại → 404', $http('POST', "{$api}/api-keys/999999999/revoke", $admin)['status'] === 404);

$expired  = $mkKey(['orders:read']);
$keyTable = (string) $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}vie\\_api\\_key%'");
$wpdb->query($wpdb->prepare("UPDATE `{$keyTable}` SET expires_at = %s WHERE id = %d", '2020-01-01 00:00:00', $expired['id']));

$creator = ['Authorization' => 'Bearer ' . $jwtFor($creatorId)];
$orphan  = $mkKey(['orders:read'], $creator);
$assert('đối chứng: key của admin thứ hai dùng được', $http('GET', "{$api}/orders", ['X-API-Key' => $orphan['key']])['status'] === 200);

$checkRejected = static function (string $label, string $key) use ($http, $api, $admin, $cookie, $nonce, $assert, $show): void {
    foreach (['chỉ key' => [], 'kèm JWT admin' => $admin, 'kèm cookie admin' => ['Cookie' => $cookie, 'X-WP-Nonce' => $nonce]] as $how => $extra) {
        $r = $http('GET', "{$api}/orders", ['X-API-Key' => $key] + $extra);
        $assert("{$label} ({$how}) → 401", $r['status'] === 401 && ($r['json']['success'] ?? null) === false, $show($r));
    }
    $r = $http('GET', "{$api}/health", ['X-API-Key' => $key]);
    $assert("{$label} bị từ chối cả ở route công khai", in_array($r['status'], [401, 403], true), $show($r));
};
$checkRejected('key sai', 'vie_' . str_repeat('0', 48));
$checkRejected('key rỗng', '');
$checkRejected('key đã thu hồi', $revoked['key']);
$checkRejected('key hết hạn', $expired['key']);
(new WP_User($creatorId))->set_role('vie_sales');
$checkRejected('key của người đã bị hạ quyền', $orphan['key']);
(new WP_User($creatorId))->set_role('administrator');
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user($creatorId);
$checkRejected('key của người đã bị xoá', $orphan['key']);

// --- 5. Key không mở REST lõi WordPress ---
echo "\nScenario 5: Key không dùng được ngoài vie/v1\n";
$resetLimits();
$h = ['X-API-Key' => $allKey['key']];
foreach (['/wp-json/wp/v2/users/me', '/wp-json/wp/v2/settings', '/wp-json/wp/v2/users?context=edit', '/?rest_route=/wp/v2/users/me', '/wp-json/wp/v2/plugins'] as $p) {
    $r = $http('GET', $root . $p, $h);
    $assert("GET {$p} không được cấp quyền", in_array($r['status'], [401, 403], true), $show($r));
}
$r = $http('POST', "{$root}/wp-json/wp/v2/posts", $h, ['title' => 'e2e', 'status' => 'publish']);
$assert('không tạo được bài viết', in_array($r['status'], [401, 403], true), $show($r));
$r = $http('POST', "{$root}/wp-json/batch/v1", $h, ['requests' => [['method' => 'POST', 'path' => '/wp/v2/posts', 'body' => ['title' => 'e2e', 'status' => 'publish']]]]);
$assert('batch/v1 không vượt quyền', !str_contains($r['body'], '"status":201'), $show($r));
$read = $mkKey(['customers:read']);
foreach ([['X-HTTP-Method-Override' => 'DELETE'], ['X-HTTP-Method-Override' => 'POST']] as $override) {
    $r = $http('GET', "{$api}/customers/999999999", ['X-API-Key' => $read['key']] + $override);
    $assert('ghi đè method bằng header không vượt scope', in_array($r['status'], [403, 404], true) && ($r['status'] === 403 || $override['X-HTTP-Method-Override'] === 'POST'), $show($r));
}
$r = $http('GET', "{$api}/customers?_method=POST", ['X-API-Key' => $read['key']]);
$assert('_method=POST bị chặn khi chỉ có :read', $r['status'] === 403, $show($r));

// --- 6. Giá vốn, lợi nhuận ---
echo "\nScenario 6: Ẩn giá vốn khi không có scope giá\n";
$costHits = static function (mixed $node) use (&$costHits): array {
    $hits = [];
    foreach (is_array($node) ? $node : [] as $key => $value) {
        if (is_string($key) && preg_match('/cost|profit/i', $key)) {
            $hits[] = $key;
        }
        $hits = array_merge($hits, $costHits($value));
    }
    return array_values(array_unique($hits));
};
$orders = \Vie\Container::get(\Vie\Repository\OrderRepository::class);
$items  = \Vie\Container::get(\Vie\Repository\OrderItemRepository::class);
$order  = $orders->create([
    'code' => 'E2E' . strtoupper(bin2hex(random_bytes(4))), 'customer_phone' => '0900000000', 'customer_name' => 'E2E', 'source' => 'admin',
    'sales_user_id' => $salesId, 'checkin' => '2026-01-01', 'checkout' => '2026-01-02', 'nights' => 1, 'adults' => 2, 'children' => 0,
    'subtotal' => 1000, 'discount' => 0, 'total' => 1000, 'cost_total' => 700, 'profit_total' => 300, 'currency' => 'VND', 'status' => 'confirmed', 'payment_status' => 'pending',
]);
$orderId = (int) $order['id'];
$itemId  = (int) $items->create([
    'order_id' => $orderId, 'hotel_id' => 0, 'name' => 'Room', 'booking_type' => 'room', 'quantity' => 1, 'checkin' => '2026-01-01',
    'checkout' => '2026-01-02', 'nights' => 1, 'adults' => 2, 'children' => 0, 'line_total' => 1000, 'cost_total' => 700, 'profit_total' => 300,
    'pricing_snapshot' => ['num_rooms' => 1, 'cost_total' => 700],
])['id'];
$noPrice   = $mkKey(array_values(array_filter($allScopes, static fn ($s) => !str_starts_with($s, 'pricing'))));
$withPrice = $mkKey($allScopes);
$range = 'from=2025-12-01&to=2026-12-31&date_from=2025-12-01&date_to=2026-12-31';
foreach (["/orders?per_page=5", "/orders/{$orderId}", "/order-items?order_id={$orderId}", "/order-items/{$itemId}", "/orders/{$orderId}/invoice/data", "/booking-quotes", "/reports/by-hotel?{$range}", "/reports/orders-export?{$range}", '/rooms', '/hotels'] as $p) {
    $resetLimits();
    $r = $http('GET', $api . $p, ['X-API-Key' => $noPrice['key']]);
    $assert("GET {$p} không lộ giá vốn", $r['status'] < 500 && $r['status'] !== 401 && $costHits($r['json']['data'] ?? []) === [], $r['status'] . ' ' . implode(',', $costHits($r['json']['data'] ?? [])));
}
$r = $http('GET', "{$api}/orders/{$orderId}", ['X-API-Key' => $withPrice['key']]);
$assert('đối chứng: có scope giá thì thấy giá vốn', in_array('cost_total', $costHits($r['json']['data'] ?? []), true), $show($r));

// --- 7. Luồng token ---
echo "\nScenario 7: Token cho hệ thống bên ngoài\n";
$resetLimits();
$login = ['username' => 'e2e_api_admin', 'password' => $password];
$r = $http('POST', "{$api}/auth/token", [], $login);
$t = $r['json']['data'] ?? [];
$assert('đổi mật khẩu lấy token', $r['status'] === 200 && array_diff(['access_token', 'refresh_token', 'token_type', 'expires_in', 'refresh_expires_in', 'user'], array_keys($t)) === [] && $t['token_type'] === 'Bearer', $show($r));
$assert('không đặt cookie khi cấp token', !isset($r['headers']['set-cookie']));
$assert('access token gọi được API', $http('GET', "{$api}/auth/me", ['Authorization' => 'Bearer ' . $t['access_token']])['status'] === 200);
$r2 = $http('POST', "{$api}/auth/token/refresh", [], ['refresh_token' => $t['refresh_token']]);
$t2 = $r2['json']['data'] ?? [];
$assert('refresh trả cặp token mới, không cookie', $r2['status'] === 200 && !empty($t2['refresh_token']) && $t2['refresh_token'] !== $t['refresh_token'] && !isset($r2['headers']['set-cookie']), $show($r2));
$r = $http('POST', "{$api}/auth/token/refresh", [], ['refresh_token' => $t['refresh_token']]);
$assert('dùng lại refresh token cũ → 401 token_reuse_detected', $r['status'] === 401 && ($r['json']['errors'][0]['code'] ?? '') === 'token_reuse_detected' && !isset($r['headers']['set-cookie']), $show($r));
$r = $http('POST', "{$api}/auth/token/refresh", [], ['refresh_token' => $t2['refresh_token']]);
$assert('cả họ token bị thu hồi sau khi dùng lại', $r['status'] === 401, $show($r));
$t3 = $http('POST', "{$api}/auth/token", [], $login)['json']['data'] ?? [];
$r = $http('POST', "{$api}/auth/token/revoke", [], ['refresh_token' => $t3['refresh_token']]);
$assert('revoke trả {revoked:true}', $r['status'] === 200 && ($r['json']['data']['revoked'] ?? null) === true, $show($r));
$assert('refresh token đã thu hồi không dùng được', $http('POST', "{$api}/auth/token/refresh", [], ['refresh_token' => $t3['refresh_token']])['status'] === 401);
foreach ([null, [], ['refresh_token' => ''], ['refresh_token' => ['a']]] as $i => $payload) {
    $r = $http('POST', "{$api}/auth/token/refresh", ['Cookie' => 'vie_refresh=' . ($t2['refresh_token'] ?? '')], $payload);
    $assert("refresh thiếu/sai token #{$i} → 4xx", $r['status'] >= 400 && $r['status'] < 500, $show($r));
}
$assert('tài khoản không phải nhân sự → 401', $http('POST', "{$api}/auth/token", [], ['username' => 'e2e_api_sub', 'password' => $password])['status'] === 401);

echo "\nScenario 8: Chống dò mật khẩu dùng chung bộ đếm với /auth/login\n";
foreach ([['/auth/token', '/auth/login'], ['/auth/login', '/auth/token']] as [$from, $to]) {
    $resetLimits();
    for ($i = 0; $i < 5; $i++) {
        $http('POST', $api . $from, [], ['username' => 'e2e_api_admin', 'password' => 'sai']);
    }
    $r = $http('POST', $api . $to, [], $login);
    $assert("5 lần sai ở {$from} khoá luôn {$to}", $r['status'] === 429 && isset($r['headers']['retry-after']), $show($r));
}
$resetLimits();
update_option(\Vie\Cron\SecuritySweep::OPTION_BLOCKED_IPS, ['127.0.0.1' => time() + 600, '::1' => time() + 600], false);
$r = $http('POST', "{$api}/auth/token", [], $login);
$assert('IP bị khoá không lấy được token', $r['status'] === 429 && ($r['json']['errors'][0]['code'] ?? '') === 'ip_blocked', $show($r));
$resetLimits();

echo "\nScenario 9: Đăng nhập dashboard không đổi\n";
$r = $http('POST', "{$api}/auth/login", [], $login);
$set = implode(' ', $r['headers']['set-cookie'] ?? []);
$assert('login vẫn đặt cookie vie_refresh HttpOnly', $r['status'] === 200 && preg_match('/vie_refresh=([a-f0-9]+)/', $set, $mm) === 1 && stripos($set, 'httponly') !== false, $show($r));
$assert('login không trả refresh token trong body', !str_contains($r['body'], 'refresh_token'));
$r = $http('POST', "{$api}/auth/refresh", ['Cookie' => 'vie_refresh=' . ($mm[1] ?? '')]);
$assert('refresh bằng cookie vẫn chạy', $r['status'] === 200 && isset($r['headers']['set-cookie']), $show($r));

// --- 10. CORS + rate limit theo key ---
echo "\nScenario 10: CORS và giới hạn tần suất\n";
$oldCors = [get_option('vie_cors_enabled', null), get_option('vie_cors_origins', null)];
update_option('vie_cors_enabled', true);
update_option('vie_cors_origins', 'https://ngoai.example.test');
$r = $http('OPTIONS', "{$api}/orders", ['Origin' => 'https://ngoai.example.test', 'Access-Control-Request-Method' => 'GET', 'Access-Control-Request-Headers' => 'x-api-key']);
$assert('preflight cho phép X-API-Key', $r['status'] === 200 && stripos(implode(',', $r['headers']['access-control-allow-headers'] ?? []), 'x-api-key') !== false && in_array('https://ngoai.example.test', $r['headers']['access-control-allow-origin'] ?? [], true), (string) json_encode($r['headers']));
foreach (['vie_cors_enabled', 'vie_cors_origins'] as $i => $option) {
    $oldCors[$i] === null ? delete_option($option) : update_option($option, $oldCors[$i]);
}
$resetLimits();
$a = $mkKey(['hotels:read']);
$b = $mkKey(['hotels:read']);
$calls = 0;
do {
    $r = $http('GET', "{$api}/hotels?per_page=1", ['X-API-Key' => $a['key']]);
    $calls++;
} while ($r['status'] === 200 && $calls < 1500);
$assert("vượt giới hạn → 429 + Retry-After (sau {$calls} lượt)", $r['status'] === 429 && (int) ($r['headers']['retry-after'][0] ?? 0) > 0, $show($r));
$r = $http('GET', "{$api}/hotels?per_page=1", ['X-API-Key' => $b['key']]);
$assert('key khác không bị ảnh hưởng', $r['status'] === 200, $show($r));

// --- Dọn dẹp ---
$resetLimits();
$items->delete($itemId);
$orders->delete($orderId);
if ($createdKeys !== [] && $keyTable !== '') {
    $wpdb->query("DELETE FROM `{$keyTable}` WHERE id IN (" . implode(',', array_map('intval', $createdKeys)) . ')');
}
foreach ([$adminId, $salesId, $hmId, $subId] as $id) {
    wp_delete_user($id);
}
unset($_COOKIE[LOGGED_IN_COOKIE]);
wp_set_current_user(0);

echo "\n--- API access: {$pass} passed, {$fail} failed ---\n";
