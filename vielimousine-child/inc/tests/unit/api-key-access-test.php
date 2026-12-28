<?php
declare(strict_types=1);

/**
 * Khóa API, phạm vi, danh tính theo request và luồng token cho ứng dụng/hệ thống bên ngoài.
 */

require __DIR__ . '/../rest-stub.php';

use Vie\Container;
use Vie\Http\RestRouter;
use Vie\Service\Auth\ApiKey\ApiKeyGate;
use Vie\Service\Auth\ApiKey\ApiKeyPrincipal;
use Vie\Service\Auth\ApiKey\ApiKeyService;
use Vie\Service\Auth\ApiKey\ApiScopes;
use Vie\Service\Auth\AuthMiddleware;
use Vie\Service\Auth\JwtService;
use Vie\Service\Auth\RoleInstaller;
use Vie\Support\CostVisibility;
use Vie\Support\Validator;
use Vie\Validation\Schemas\ApiKeyValidation;

$pass = 0;
$fail = 0;

function check(string $label, bool $ok): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . "\n";
}

function call(string $method, string $path, array $headers = [], ?array $json = null): WP_REST_Response
{
    return RestStub::dispatch(new WP_REST_Request($method, '/vie/v1' . $path, $headers, $json));
}

function errorCode(WP_REST_Response $response): ?string
{
    return $response->get_data()['errors'][0]['code'] ?? null;
}

const ADMIN = 1;
const SALES = 2;

$adminCaps = array_fill_keys([...RoleInstaller::ALL_CAPS, 'vie_manage_users', 'vie_manage_backup', 'vie_manage_pricing', 'vie_manage_api', 'manage_options', 'read'], true);
RestStub::$users = [
    ADMIN => new WP_User(ADMIN, 'admin', $adminCaps, ['administrator'], 'admin-pass', 'admin@example.test', 'Quản trị'),
    SALES => new WP_User(SALES, 'sales', ['read' => true, 'vie_view_own_orders' => true, 'vie_create_orders' => true], ['vie_sales'], 'sales-pass', 'sales@example.test'),
];
RestStub::$options = ['vie_jwt_secret' => base64_encode(str_repeat('k', 32))];
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';

RestRouter::register();

// Route thử nghiệm: đo danh tính và quyền trong lúc callback chạy.
$probe = null;
$measure = static function () use (&$probe): WP_REST_Response {
    $probe = [
        'user'    => get_current_user_id(),
        'orders'  => current_user_can('vie_view_all_orders'),
        'pricing' => user_can(ADMIN, 'vie_manage_pricing'),
        'users'   => current_user_can('vie_manage_users'),
        'options' => current_user_can('manage_options'),
        'other'   => user_can(SALES, 'vie_create_orders'),
    ];
    return new WP_REST_Response(['success' => true]);
};
foreach (RestStub::$routes as $i => $route) {
    if ($route['route'] === '/vie/v1/orders' && $route['method'] === 'GET') {
        RestStub::$routes[$i]['callback'] = $measure;
    }
}

$service = Container::get(ApiKeyService::class);
$bearer  = static fn(int $user): array => ['Authorization' => 'Bearer ' . Container::get(JwtService::class)->issueAccess($user, [])['token']];
$keyFor  = static fn(array $scopes, ?string $expires = null, int $user = ADMIN): string => $service->create('Khóa thử', $scopes, $expires, $user)['key'];

echo "Phạm vi\n";
$registered = array_unique(array_map(static fn(array $r): string => substr($r['route'], strlen('/vie/v1')), RestStub::$routes));
check('mọi route trong ApiScopes::ROUTES đều được đăng ký', array_diff(array_keys(ApiScopes::ROUTES), $registered) === []);
$used = [];
foreach (RestStub::$routes as $r) {
    $used[] = ApiScopes::forPattern($r['method'], substr($r['route'], strlen('/vie/v1')));
}
check('mọi phạm vi đều mở ít nhất một route', array_diff(ApiScopes::keys(), array_filter($used)) === []);
foreach (['/users', '/users/(?P<id>\d+)', '/settings/general', '/settings/sepay', '/backup/export', '/backup/restore', '/api-keys', '/api-keys/scopes', '/docs/openapi', '/auth/me', '/auth/token', '/tokens', '/activity-log', '/public/orders', '/quote'] as $closed) {
    check("khóa không gọi được {$closed}", in_array($closed, $registered, true) && ApiScopes::forPattern('GET', $closed) === null && ApiScopes::forPattern('POST', $closed) === null);
}
$granted = ApiScopes::capabilities(ApiScopes::keys());
check('không phạm vi nào cấp quyền quản trị', array_intersect($granted, ['vie_manage_users', 'vie_manage_settings', 'vie_manage_backup', 'vie_manage_api', 'vie_view_audit', 'manage_options']) === []);
check('chỉ phạm vi pricing thấy được giá vốn', array_filter(ApiScopes::keys(), static fn(string $s): bool => in_array('vie_manage_pricing', ApiScopes::capabilities([$s]), true)) === array_filter(ApiScopes::keys(), static fn(string $s): bool => str_starts_with($s, 'pricing:')));
$principal = new ApiKeyPrincipal(1, ADMIN, ['hotels:read']);
check('phạm vi không cấp thêm quyền mà người tạo không có', $principal->restrict(['read' => true]) === ['read' => true]);

echo "Quản lý khóa\n";
$key = $keyFor(['orders:read']);
$row = $GLOBALS['wpdb']->tables['wp_vie_api_key'][1];
check('chỉ lưu mã băm SHA-256', $row['hash'] === hash('sha256', $key) && !str_contains(json_encode($row), $key));
check('khóa dài và có tiền tố nhận biết', strlen($key) >= 40 && str_starts_with($key, $row['prefix']));
$log = json_encode($GLOBALS['wpdb']->tables['wp_vie_activity_log']);
check('nhật ký không chứa khóa hoặc mã băm', !str_contains($log, $key) && !str_contains($log, $row['hash']));
$list = call('GET', '/api-keys', $bearer(ADMIN));
check('danh sách không lộ khóa, mã băm', $list->get_status() === 200 && !array_key_exists('hash', $list->get_data()['data'][0]) && !array_key_exists('key', $list->get_data()['data'][0]));
$created = call('POST', '/api-keys', $bearer(ADMIN), ['name' => 'Mới', 'scopes' => ['hotels:read']]);
check('tạo khóa trả 201 kèm khóa đầy đủ', $created->get_status() === 201 && str_starts_with($created->get_data()['data']['key'], 'vie_'));
check('khách không tạo được khóa', call('POST', '/api-keys', [], ['name' => 'x', 'scopes' => ['hotels:read']])->get_status() === 401);
check('nhân viên kinh doanh không xem được khóa', call('GET', '/api-keys', $bearer(SALES))->get_status() === 403);
check('khóa API không quản lý được khóa API', errorCode(call('GET', '/api-keys', ['X-API-Key' => $key])) === 'api_key_route_not_allowed');
RestStub::$currentUser = ADMIN;
check('phiên cookie không quản lý được khóa API', call('GET', '/api-keys')->get_status() >= 401);
RestStub::$currentUser = 0;
check('từ chối phạm vi lạ', Validator::validate(['name' => 'x', 'scopes' => ['users:write']], ApiKeyValidation::createRules())->fails());
check('từ chối danh sách phạm vi rỗng', Validator::validate(['name' => 'x', 'scopes' => []], ApiKeyValidation::createRules())->fails());

echo "Gọi bằng khóa\n";
$ok = call('GET', '/orders', ['X-API-Key' => $key]);
check('đúng phạm vi thì chạy dưới tên người tạo', $ok->get_status() === 200 && $probe['user'] === ADMIN && $probe['orders']);
check('quyền ngoài phạm vi bị tắt, kể cả user_can(id)', !$probe['pricing'] && !$probe['users'] && !$probe['options']);
check('không ảnh hưởng quyền của người khác', $probe['other']);
check('trả lại user cũ sau request', get_current_user_id() === 0 && Container::get(AuthMiddleware::class)->activeApiKey() === null);
check('quyền đầy đủ trở lại sau request', user_can(ADMIN, 'vie_manage_users'));
check('có header giới hạn tần suất', isset($ok->get_headers()['X-RateLimit-Limit'], $ok->get_headers()['X-RateLimit-Remaining']));
$denied = call('POST', '/orders', ['X-API-Key' => $key], []);
check('thiếu phạm vi: 403 insufficient_scope', $denied->get_status() === 403 && errorCode($denied) === 'insufficient_scope' && $denied->get_data()['errors'][0]['meta']['required_scope'] === 'orders:write');
check('route không tồn tại bị từ chối', errorCode(call('GET', '/khong-co', ['X-API-Key' => $key])) === 'api_key_route_not_allowed');
check('chữ hoa trong đường dẫn không vượt được kiểm tra', call('GET', '/USERS', ['X-API-Key' => $key])->get_status() === 403);

$cases = [
    'khóa sai'        => ['vie_' . str_repeat('0', 64), 'invalid_api_key'],
    'khóa rỗng'       => ['', 'invalid_api_key'],
    'khóa hết hạn'    => [$keyFor(['orders:read'], date('Y-m-d', time() - 86400)), 'api_key_expired'],
    'người tạo mất quyền' => [$keyFor(['orders:read'], null, SALES), 'api_key_owner_inactive'],
];
foreach ($cases as $label => [$value, $code]) {
    $probe = null;
    $res   = call('GET', '/orders', ['X-API-Key' => $value]);
    check("{$label}: 401 {$code}", $res->get_status() === 401 && errorCode($res) === $code && $probe === null);
}
check('khóa còn dùng được trong ngày hết hạn', call('GET', '/orders', ['X-API-Key' => $keyFor(['orders:read'], date('Y-m-d'))])->get_status() === 200);

$revocable = $service->create('Thu hồi', ['orders:read'], null, ADMIN);
call('POST', "/api-keys/{$revocable['id']}/revoke", $bearer(ADMIN));
check('khóa đã thu hồi: 401 ngay', errorCode(call('GET', '/orders', ['X-API-Key' => $revocable['key']])) === 'api_key_revoked');
check('thu hồi khóa không tồn tại: 404', call('POST', '/api-keys/999/revoke', $bearer(ADMIN))->get_status() === 404);

echo "Không rơi về danh tính khác\n";
RestStub::$currentUser = ADMIN;
check('khóa sai không rơi về cookie', call('GET', '/orders', ['X-API-Key' => 'sai'])->get_status() === 401);
check('khóa sai không rơi về Bearer', call('GET', '/orders', ['X-API-Key' => 'sai'] + $bearer(ADMIN))->get_status() === 401);
$probe = null;
check('Bearer sai không rơi về cookie', call('GET', '/orders', ['Authorization' => 'Bearer sai.sai.sai'])->get_status() === 401 && $probe === null);
check('phiên cookie còn nguyên sau request lỗi', get_current_user_id() === ADMIN);
check('phiên cookie vẫn dùng được khi không gửi gì', call('GET', '/orders')->get_status() === 200 && $probe['user'] === ADMIN);
call('GET', '/orders', $bearer(SALES));
check('Bearer được ưu tiên hơn cookie', $probe['user'] === SALES && !$probe['orders']);
check('trả lại phiên cookie sau khi dùng Bearer', get_current_user_id() === ADMIN);
RestStub::$currentUser = 0;

echo "Giá vốn\n";
$order = ['total' => 10, 'cost_total' => 7, 'items' => [['cost_total' => 7, 'pricing_snapshot' => ['cost_total' => 7, 'nightly' => [['price' => 5, 'cost_total' => 3]]]]]];
RestStub::$currentUser = SALES;
check('ẩn giá vốn ở mọi cấp, gồm bản chụp giá', !str_contains(json_encode(CostVisibility::stripOrder($order)), 'cost_total') && CostVisibility::stripOrder($order)['items'][0]['pricing_snapshot']['nightly'][0]['price'] === 5);
RestStub::$currentUser = ADMIN;
check('người có quyền vẫn thấy giá vốn', CostVisibility::stripOrder($order) === $order);
RestStub::$currentUser = 0;

echo "Giới hạn tần suất\n";
$limited = $keyFor(['orders:read']);
for ($i = 0; $i < ApiKeyGate::rateLimit(); $i++) {
    $last = call('GET', '/orders', ['X-API-Key' => $limited]);
}
$over = call('GET', '/orders', ['X-API-Key' => $limited]);
check('vượt giới hạn: 429 kèm Retry-After', $last->get_status() === 200 && $over->get_status() === 429 && (int) $over->get_headers()['Retry-After'] > 0);
check('giới hạn tính riêng từng khóa', call('GET', '/orders', ['X-API-Key' => $key])->get_status() === 200);

echo "Token\n";
$tokens = call('POST', '/auth/token', [], ['username' => 'admin', 'password' => 'admin-pass'])->get_data()['data'];
check('cấp đủ access token và refresh token', isset($tokens['access_token'], $tokens['refresh_token']) && $tokens['token_type'] === 'Bearer' && $tokens['refresh_expires_in'] > 0);
check('access token gọi được API', call('GET', '/orders', ['Authorization' => 'Bearer ' . $tokens['access_token']])->get_status() === 200);
$rotated = call('POST', '/auth/token/refresh', [], ['refresh_token' => $tokens['refresh_token']])->get_data()['data'];
check('làm mới trả refresh token khác', $rotated['refresh_token'] !== $tokens['refresh_token']);
$reuse = call('POST', '/auth/token/refresh', [], ['refresh_token' => $tokens['refresh_token']]);
check('dùng lại token cũ: 401 token_reuse_detected', $reuse->get_status() === 401 && errorCode($reuse) === 'token_reuse_detected');
check('dùng lại token cũ thu hồi cả phiên', call('POST', '/auth/token/refresh', [], ['refresh_token' => $rotated['refresh_token']])->get_status() === 401);
check('thiếu refresh_token: 422', call('POST', '/auth/token/refresh', [], [])->get_status() === 422);
$second = call('POST', '/auth/token', [], ['username' => 'admin', 'password' => 'admin-pass'])->get_data()['data'];
check('thu hồi token', call('POST', '/auth/token/revoke', [], ['refresh_token' => $second['refresh_token']])->get_data()['data'] === ['revoked' => true]);
check('token đã thu hồi không làm mới được', call('POST', '/auth/token/refresh', [], ['refresh_token' => $second['refresh_token']])->get_status() === 401);
check('thu hồi token lạ vẫn trả thành công', call('POST', '/auth/token/revoke', [], ['refresh_token' => 'la'])->get_status() === 200);
RestStub::$transients = [];
for ($i = 0; $i < 5; $i++) {
    // Luân phiên hai đường dẫn: bộ đếm phải dùng chung.
    $res = call('POST', $i % 2 ? '/auth/login' : '/auth/token', [], ['username' => 'admin', 'password' => 'sai']);
}
check('sai mật khẩu: 401 invalid_credentials', $res->get_status() === 401 && errorCode($res) === 'invalid_credentials');
$locked = call('POST', '/auth/token', [], ['username' => 'admin', 'password' => 'admin-pass']);
check('đăng nhập và cấp token dùng chung bộ đếm chống dò', $locked->get_status() === 429 && isset($locked->get_headers()['Retry-After']));

echo "\n--- Khóa API: {$pass} passed, {$fail} failed ---\n";
exit($fail === 0 ? 0 : 1);
