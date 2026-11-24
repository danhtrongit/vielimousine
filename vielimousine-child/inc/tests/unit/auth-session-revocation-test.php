<?php
declare(strict_types=1);

/**
 * Unit tests for AUTH-10:
 * - Login/refresh/me restricted to users holding a vie_* capability or administrator.
 * - Refresh tokens revoked on password_reset, profile_update (password change only),
 *   set_user_role, delete_user, and UserController::update / destroy.
 */

if (!defined('VIE_API_NAMESPACE')) {
    define('VIE_API_NAMESPACE', 'vie/v1');
}

class WP_User
{
    public int $ID;
    public string $user_login;
    public string $user_pass;
    public string $user_email;
    public string $display_name;
    public string $user_registered = '2026-01-01 00:00:00';
    public array $roles;
    public array $allcaps;

    public function __construct(
        int $id,
        string $login,
        string $passHash,
        string $email,
        string $displayName,
        array $roles,
        array $allcaps,
    ) {
        $this->ID           = $id;
        $this->user_login   = $login;
        $this->user_pass    = $passHash;
        $this->user_email   = $email;
        $this->display_name = $displayName;
        $this->roles        = $roles;
        $this->allcaps      = $allcaps;
    }
}

final class WP_REST_Response
{
    private array $headers = [];

    public function __construct(private mixed $data = null, private int $status = 200)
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
    private ?array $json  = null;

    public function __construct(string $method = 'GET', string $route = '')
    {
    }

    public function set_param(string $k, mixed $v): void
    {
        $this->params[$k] = $v;
    }

    public function get_param(string $k): mixed
    {
        return $this->params[$k] ?? null;
    }

    public function set_json_params(?array $json): void
    {
        $this->json = $json;
    }

    public function get_json_params(): ?array
    {
        return $this->json;
    }
}

$GLOBALS['auth10_options']      = [
    'vie_jwt_secret'       => base64_encode(str_repeat('k', 32)),
    'vie_auth_access_ttl'  => 900,
    'vie_auth_refresh_ttl' => 2592000,
];
$GLOBALS['auth10_users']        = [];
$GLOBALS['auth10_hooks']        = [];
$GLOBALS['auth10_current_user'] = 0;
$GLOBALS['auth10_uuid_seq']     = 0;

function get_option(string $name, mixed $default = false): mixed
{
    return $GLOBALS['auth10_options'][$name] ?? $default;
}

function update_option(string $name, mixed $value, bool $autoload = true): bool
{
    $GLOBALS['auth10_options'][$name] = $value;
    return true;
}

function wp_generate_uuid4(): string
{
    return 'uuid-' . (++$GLOBALS['auth10_uuid_seq']);
}

function wp_json_encode(mixed $data): string|false
{
    return json_encode($data);
}

function wp_date(string $format, ?int $timestamp = null): string
{
    return gmdate($format, $timestamp ?? time());
}

function current_time(string $type): string
{
    return gmdate('Y-m-d H:i:s');
}

function is_email(string $email): string|false
{
    return filter_var($email, FILTER_VALIDATE_EMAIL);
}

function get_user_meta(int $userId, string $key, bool $single = false): mixed
{
    return [];
}

function get_current_user_id(): int
{
    return (int) $GLOBALS['auth10_current_user'];
}

function get_userdata(int $userId): WP_User|false
{
    return $GLOBALS['auth10_users'][$userId] ?? false;
}

function get_user_by(string $field, int|string $value): WP_User|false
{
    if ($field === 'id' || $field === 'ID') {
        return $GLOBALS['auth10_users'][(int) $value] ?? false;
    }
    foreach ($GLOBALS['auth10_users'] as $u) {
        if ($field === 'login' && $u->user_login === $value) {
            return $u;
        }
        if ($field === 'email' && $u->user_email === $value) {
            return $u;
        }
    }
    return false;
}

function email_exists(string $email): int|false
{
    $u = get_user_by('email', $email);
    return $u ? $u->ID : false;
}

function wp_check_password(string $password, string $hash, int $userId = 0): bool
{
    return 'hash:' . $password === $hash;
}

function is_wp_error(mixed $thing): bool
{
    return false;
}

function add_action(string $tag, callable|array $callback, int $priority = 10, int $acceptedArgs = 1): bool
{
    $GLOBALS['auth10_hooks'][$tag][] = ['cb' => $callback, 'args' => $acceptedArgs];
    return true;
}

function has_action(string $tag, callable|array|false $callback = false): bool|int
{
    if (empty($GLOBALS['auth10_hooks'][$tag])) {
        return false;
    }
    if ($callback === false) {
        return true;
    }
    foreach ($GLOBALS['auth10_hooks'][$tag] as $entry) {
        if ($entry['cb'] === $callback) {
            return 10;
        }
    }
    return false;
}

function do_action(string $tag, mixed ...$args): void
{
    foreach ($GLOBALS['auth10_hooks'][$tag] ?? [] as $entry) {
        $slice = array_slice($args, 0, $entry['args']);
        ($entry['cb'])(...$slice);
    }
}

function wp_update_user(array $userdata): int
{
    $id  = (int) $userdata['ID'];
    $old = clone $GLOBALS['auth10_users'][$id];
    $cur = $GLOBALS['auth10_users'][$id];

    if (isset($userdata['user_email'])) {
        $cur->user_email = (string) $userdata['user_email'];
    }
    if (isset($userdata['display_name'])) {
        $cur->display_name = (string) $userdata['display_name'];
    }
    if (isset($userdata['user_pass'])) {
        $cur->user_pass = 'hash:' . $userdata['user_pass'];
    }
    if (isset($userdata['role'])) {
        $oldRoles   = $cur->roles;
        $cur->roles = [(string) $userdata['role']];
        do_action('set_user_role', $id, (string) $userdata['role'], $oldRoles);
    }

    $merged = [
        'ID'           => $id,
        'user_pass'    => $cur->user_pass,
        'user_email'   => $cur->user_email,
        'display_name' => $cur->display_name,
    ];
    do_action('profile_update', $id, $old, $merged);

    return $id;
}

function wp_delete_user(int $id): bool
{
    if (!isset($GLOBALS['auth10_users'][$id])) {
        return false;
    }
    do_action('delete_user', $id, null, $GLOBALS['auth10_users'][$id]);
    unset($GLOBALS['auth10_users'][$id]);
    return true;
}

/**
 * Minimal in-memory wpdb stub backing TokenRepository and ActivityLogRepository.
 */
final class Auth10WpdbStub
{
    public string $prefix     = 'wp_';
    public string $last_error = '';
    public int $insert_id     = 0;
    private int $autoId       = 0;
    public array $tokens      = [];
    public array $logs        = [];

    public function insert(string $table, array $data): int|false
    {
        $id              = ++$this->autoId;
        $this->insert_id = $id;
        $row             = array_merge(['id' => $id], $data);
        if (str_ends_with($table, 'vie_token')) {
            $this->tokens[$id] = $row;
        } else {
            $this->logs[$id] = $row;
        }
        return 1;
    }

    public function update(string $table, array $data, array $where, ?array $format = null, ?array $whereFormat = null): int|false
    {
        if (!str_ends_with($table, 'vie_token')) {
            return 0;
        }
        $updated = 0;
        foreach ($this->tokens as &$row) {
            $match = true;
            foreach ($where as $k => $v) {
                if (($row[$k] ?? null) != $v) {
                    $match = false;
                    break;
                }
            }
            if ($match) {
                foreach ($data as $k => $v) {
                    $row[$k] = $v;
                }
                $updated++;
            }
        }
        return $updated;
    }

    public function prepare(string $sql, mixed ...$args): array
    {
        return ['sql' => $sql, 'args' => $args];
    }

    public function get_row(mixed $prepared, string $output = 'OBJECT'): ?array
    {
        $sql  = $prepared['sql'];
        $args = $prepared['args'];
        $store = str_contains($sql, 'vie_token') ? $this->tokens : $this->logs;

        if (str_contains($sql, 'WHERE id = %d')) {
            return $store[(int) $args[0]] ?? null;
        }
        if (str_contains($sql, 'WHERE hash = %s')) {
            foreach ($this->tokens as $row) {
                if ($row['hash'] === $args[0]) {
                    return $row;
                }
            }
        }
        return null;
    }

    public function get_results(mixed $prepared, string $output = 'OBJECT'): array
    {
        $sql  = $prepared['sql'];
        $args = $prepared['args'];
        if (str_contains($sql, 'WHERE user_id = %d AND revoked_at IS NULL')) {
            $uid = (int) $args[0];
            $now = (string) $args[1];
            return array_values(array_filter(
                $this->tokens,
                static fn($r) => (int) $r['user_id'] === $uid && empty($r['revoked_at']) && $r['expires_at'] > $now
            ));
        }
        return [];
    }

    public function query(mixed $prepared): int
    {
        $sql  = $prepared['sql'];
        $args = $prepared['args'];
        if (str_contains($sql, 'SET revoked_at = %s WHERE family = %s')) {
            $ts     = (string) $args[0];
            $family = (string) $args[1];
            $cnt    = 0;
            foreach ($this->tokens as &$r) {
                if ($r['family'] === $family && empty($r['revoked_at'])) {
                    $r['revoked_at'] = $ts;
                    $cnt++;
                }
            }
            return $cnt;
        }
        return 0;
    }
}

define('ARRAY_A', 'ARRAY_A');
$GLOBALS['wpdb'] = new Auth10WpdbStub();

require __DIR__ . '/../../bootstrap.php';

use Vie\Container;
use Vie\DTO\LoginRequest;
use Vie\Http\Controllers\UserController;
use Vie\Repository\TokenRepository;
use Vie\Service\Auth\AuthService;
use Vie\Service\Auth\InvalidCredentialsException;
use Vie\Service\Auth\InvalidTokenException;
use Vie\Service\Auth\RoleInstaller;
use Vie\Service\Auth\TokenReuseException;
use Vie\Service\Auth\TokenService;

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

$GLOBALS['auth10_users'] = [
    1 => new WP_User(1, 'admin1', 'hash:AdminPass123', 'admin@test.local', 'Admin', ['administrator'], ['administrator' => true]),
    2 => new WP_User(2, 'sales1', 'hash:SalesPass123', 'sales@test.local', 'Sales 1', [RoleInstaller::ROLE_SALES], ['vie_create_orders' => true, 'vie_view_own_orders' => true]),
    3 => new WP_User(3, 'sub1', 'hash:SubPass123', 'sub@test.local', 'Subscriber', ['subscriber'], ['read' => true]),
    4 => new WP_User(4, 'sales2', 'hash:SalesPass123', 'sales2@test.local', 'Sales 2', [RoleInstaller::ROLE_SALES], ['vie_create_orders' => true]),
];
$GLOBALS['auth10_current_user'] = 1;

$authSvc   = Container::get(AuthService::class);
$tokenSvc  = Container::get(TokenService::class);
$tokenRepo = Container::get(TokenRepository::class);

// 1. Subscriber rejected on login despite valid password; administrator & vie_sales accepted.
$subDenied = false;
try {
    $authSvc->login(new LoginRequest('sub1', 'SubPass123', false, '127.0.0.1', 'unit-test'));
} catch (InvalidCredentialsException) {
    $subDenied = true;
}
$assert('subscriber login rejected with InvalidCredentialsException', $subDenied);
$assert('subscriber receives zero refresh tokens', $tokenRepo->listActiveByUser(3) === []);

$adminLogin = $authSvc->login(new LoginRequest('admin1', 'AdminPass123', false, '127.0.0.1', 'unit-test'));
$assert('administrator login allowed', !empty($adminLogin['access_token']));

$salesLogin = $authSvc->login(new LoginRequest('sales1', 'SalesPass123', false, '127.0.0.1', 'unit-test'));
$assert('vie_sales login allowed', !empty($salesLogin['refresh_token_raw']));

// 2. Direct DB role strip (no hook) still blocked on refresh() and me().
$demotedRefresh = $tokenSvc->issueRefresh(2, '127.0.0.1', 'unit-test');
$GLOBALS['auth10_users'][2]->roles   = ['subscriber'];
$GLOBALS['auth10_users'][2]->allcaps = ['read' => true];

$refreshRoleBlocked = false;
try {
    $authSvc->refresh($demotedRefresh['raw'], '127.0.0.1', 'unit-test');
} catch (InvalidTokenException $e) {
    $refreshRoleBlocked = ($e->reason === 'insufficient_role');
}
$assert('refresh rejects user stripped of vie_* caps', $refreshRoleBlocked);
$assert('refresh revokes remaining active tokens for demoted user', $tokenRepo->listActiveByUser(2) === []);

$meRoleBlocked = false;
try {
    $authSvc->me(2);
} catch (InvalidTokenException $e) {
    $meRoleBlocked = ($e->reason === 'insufficient_role');
}
$assert('me() rejects user stripped of vie_* caps', $meRoleBlocked);

// Restore sales1 caps for hook tests
$GLOBALS['auth10_users'][2]->roles   = [RoleInstaller::ROLE_SALES];
$GLOBALS['auth10_users'][2]->allcaps = ['vie_create_orders' => true, 'vie_view_own_orders' => true];

// 3. password_reset WP hook revokes all active refresh tokens.
$tokReset = $tokenSvc->issueRefresh(2, '127.0.0.1', 'unit-test');
do_action('password_reset', $GLOBALS['auth10_users'][2], 'BrandNewPass123');
$assert('password_reset hook revokes active tokens', $tokenRepo->listActiveByUser(2) === []);

$reusedAfterReset = false;
try {
    $authSvc->refresh($tokReset['raw'], '127.0.0.1', 'unit-test');
} catch (TokenReuseException) {
    $reusedAfterReset = true;
}
$assert('refresh with token revoked by password_reset fails', $reusedAfterReset);

// 4. profile_update WITHOUT password change keeps tokens active; WITH password change revokes them.
$tokProfile = $tokenSvc->issueRefresh(2, '127.0.0.1', 'unit-test');
$reqNameOnly = new WP_REST_Request('PUT', '/users/2');
$reqNameOnly->set_param('id', 2);
$reqNameOnly->set_json_params(['display_name' => 'Sales 1 Renamed']);
$respNameOnly = UserController::update($reqNameOnly);
$assert('profile update of display_name alone succeeds (200)', $respNameOnly->get_status() === 200);
$assert('profile update without password/role change preserves refresh token', count($tokenRepo->listActiveByUser(2)) === 1);

$reqPassChange = new WP_REST_Request('PUT', '/users/2');
$reqPassChange->set_param('id', 2);
$reqPassChange->set_json_params(['password' => 'ChangedPass999']);
$respPassChange = UserController::update($reqPassChange);
$assert('UserController::update password succeeds (200)', $respPassChange->get_status() === 200);
$assert('password update revokes all active refresh tokens', $tokenRepo->listActiveByUser(2) === []);

$rejectedOldCookie = false;
try {
    $authSvc->refresh($tokProfile['raw'], '127.0.0.1', 'unit-test');
} catch (TokenReuseException) {
    $rejectedOldCookie = true;
}
$assert('old refresh token rejected after PUT password', $rejectedOldCookie);

// 5. set_user_role hook revokes all active refresh tokens.
$tokRole = $tokenSvc->issueRefresh(2, '127.0.0.1', 'unit-test');
do_action('set_user_role', 2, RoleInstaller::ROLE_HOTEL_MANAGER, [RoleInstaller::ROLE_SALES]);
$assert('set_user_role hook revokes active refresh tokens', $tokenRepo->listActiveByUser(2) === []);

// 6. UserController::destroy / delete_user hook revokes all active refresh tokens.
$tokDel = $tokenSvc->issueRefresh(4, '127.0.0.1', 'unit-test');
$reqDel = new WP_REST_Request('DELETE', '/users/4');
$reqDel->set_param('id', 4);
$respDel = UserController::destroy($reqDel);
$assert('UserController::destroy returns 204', $respDel->get_status() === 204);
$assert('deleted user active refresh tokens are revoked', $tokenRepo->listActiveByUser(4) === []);

echo "\n--- Auth session & role restriction: {$pass} passed, {$fail} failed ---\n";
exit($fail === 0 ? 0 : 1);
